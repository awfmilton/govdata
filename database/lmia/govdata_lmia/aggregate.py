"""Summary tables and page payloads for the public LMIA pages (run.py aggregate). Runs after `employers`.

Builds, from lmia_rows (files with status 'loaded' only, so the skipped duplicate file never counts):

  lmia_agg_riding    riding (2023 boundaries) x year x stream: approved and refused positions and employers
  lmia_agg_area      Canada, each province, and employers outside Canada x period (quarter, year, all) x stream
  lmia_agg_noc       occupation (NOC code and version) x year: approved and refused positions and employers
  lmia_employer_report  one JSON payload per employer: totals by year, stream and occupation, and locations
  lmia_report        JSON payloads: 'summary' (map page), 'ridings' (map shading), 'riding:<number>' (snapshots)

and writes the files the map tiles are built from (out_dir/tiles): employers.geojsonl (one point per employer and
place) and ridings.csv (riding number, name, population, totals).

Rules carried into every number:
  - Foreign addresses (ESDC lists them under the last province heading) are never counted in a province or riding.
    They are area 'XX' and are included in the Canada total, as in ESDC's own totals.
  - A row's riding comes from its postal code (pcbfr, or point-in-polygon), or from its postal area (first 3
    characters) when ESDC cut the code short. Rows with neither are counted in Canada and the province only.
  - Sole proprietors (lmia_employers.person_name = 1, and employers not yet checked: NULL) are placed at the centre
    of their postal area, never at their postal code, and their pages show the postal area only.
  - Positions, not workers: an approval lets an employer apply to hire; it is not a count of people who arrived.
"""
import collections
import csv
import datetime
import json
import os
import re
import unicodedata
from pathlib import Path

STREAMS = {'High Wage': 'hw', 'Low Wage': 'lw', 'Primary Agriculture': 'ag', 'Global Talent': 'gt',
           'Permanent Resident only': 'pr'}
STREAM_LABELS = {'hw': 'High-wage', 'lw': 'Low-wage', 'ag': 'Primary agriculture', 'gt': 'Global Talent',
                 'pr': 'Permanent residence only', 'na': 'Not given (2014 to 2016 files)', 'ot': 'Other or not stated'}
PROVINCES = ['NL', 'PE', 'NS', 'NB', 'QC', 'ON', 'MB', 'SK', 'AB', 'BC', 'YT', 'NT', 'NU']
RIDINGS_CSV = Path(__file__).resolve().parent.parent / 'ridings_2023.csv'


def stream_code(s):
    if s is None:
        return 'na'
    return STREAMS.get(s, 'ot')


def period_of(year, quarter, span):
    if quarter == 0:
        return str(year)
    return f'{year}H1' if span == 2 else f'{year}Q{quarter}'


def slugify(s, n=70):
    s = unicodedata.normalize('NFKD', (s or '').lower())
    s = ''.join(c for c in s if not unicodedata.combining(c))
    s = re.sub(r'[^a-z0-9]+', '-', s).strip('-')
    return s[:n].rstrip('-') or 'employer'


def _new():
    return [0, 0, set(), set(), 0]       # approved positions, refused positions, approved employers, refused employers, approved LMIAs


def _add(acc, outcome, pos, lmias, eid):
    if outcome == 'positive':
        acc[0] += pos
        acc[2].add(eid)
        acc[4] += lmias or 0
    else:
        acc[1] += pos
        acc[3].add(eid)


def ridings():
    with open(RIDINGS_CSV, encoding='utf-8') as f:
        return {r['fed_num']: {'name': r['name_en'], 'prov': r['province'], 'pop': int(r['population_2021'])}
                for r in csv.DictReader(f)}


def build(con, out_dir: Path, stream_con, log=print) -> dict:
    """stream_con: a second connection (unbuffered cursor) for reading lmia_rows while con writes."""
    now = datetime.datetime.utcnow().replace(microsecond=0)
    cur = con.cursor()
    rid = ridings()
    cur.execute('DELETE FROM lmia_ridings')
    cur.executemany('INSERT INTO lmia_ridings (fed_num, province, name_en, population_2021, slug) VALUES (%s,%s,%s,%s,%s)',
                    [(k, v['prov'], v['name'], v['pop'], slugify(v['name'], 90)) for k, v in rid.items()])
    con.commit()

    cur.execute('SELECT postal_code, riding_number, lat, lng, geo_precision, fsa_lat, fsa_lng FROM lmia_postal_geo')
    pgeo = {r[0]: (r[1], r[2], r[3], r[4], r[5], r[6]) for r in cur.fetchall()}
    cur.execute('SELECT fsa, riding_number, lat, lng, place FROM lmia_fsa_geo')
    fgeo = {r[0]: (r[1], r[2], r[3], r[4]) for r in cur.fetchall()}
    cur.execute('SELECT employer_id, name_display, person_name, is_numbered, operating_names FROM lmia_employers')
    emps = {r[0]: r[1:] for r in cur.fetchall()}
    cur.execute("SELECT outcome, period, status, note, rows_loaded, last_modified FROM lmia_files ORDER BY year, quarter, outcome")
    files = cur.fetchall()

    agg_r = collections.defaultdict(_new)        # (fed, year, stream)
    agg_a = collections.defaultdict(_new)        # (area, period, year, stream)
    agg_n = collections.defaultdict(_new)        # (noc_version, noc_code, year)
    noc_title = {}
    riding_emp = collections.defaultdict(lambda: collections.defaultdict(lambda: [0, 0]))      # fed -> eid -> [a, r]
    riding_emp_y = collections.defaultdict(lambda: collections.defaultdict(int))              # (fed, year) -> eid -> a
    riding_noc = collections.defaultdict(lambda: collections.defaultdict(int))                # fed -> (ver, code) -> a
    years = set()
    periods = set()
    counts = collections.Counter()

    tiles = Path(out_dir) / 'tiles'
    tiles.mkdir(parents=True, exist_ok=True)
    pts_tmp = tiles / 'employers.geojsonl.tmp'
    pts = open(pts_tmp, 'w', encoding='utf-8')

    cur.execute('DELETE FROM lmia_employer_report WHERE 0')   # privilege check before the long pass
    cur.execute('DELETE FROM lmia_map_points')                 # map points: rebuilt (the web host builds its tiles from them)
    emp_sql = ('INSERT INTO lmia_employer_report (employer_id, slug, name_display, is_person, approved_positions, refused_positions, '
               'first_year, last_year, payload, built_at) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE '
               'slug=VALUES(slug), name_display=VALUES(name_display), is_person=VALUES(is_person), approved_positions=VALUES(approved_positions), '
               'refused_positions=VALUES(refused_positions), first_year=VALUES(first_year), last_year=VALUES(last_year), '
               'payload=VALUES(payload), built_at=VALUES(built_at)')
    emp_batch = []
    pt_batch = []
    pt_sql = 'INSERT INTO lmia_map_points (employer_id, lng, lat, q, props, built_at) VALUES (%s,%s,%s,%s,%s,%s)'

    def flush_employer(eid, rows):
        name, person, numbered, ops = emps.get(eid, ('', None, 0, None))
        fsa_only = person is None or person == 1
        by_year = collections.defaultdict(lambda: [0, 0, 0])
        by_stream = collections.defaultdict(lambda: [0, 0])
        by_ys = collections.defaultdict(int)
        nocs = collections.defaultdict(lambda: [None, 0, 0])
        locs = {}
        points = {}
        for (outcome, year, quarter, span, prov, stream, city, postal, fsa, foreign, nver, ncode, ntitle, lmias, pos, fed, pt) in rows:
            s = stream_code(stream)
            a = pos if outcome == 'positive' else 0
            r = pos - a
            y = by_year[year]
            y[0] += a; y[1] += r; y[2] += (lmias or 0) if a else 0
            by_stream[s][0] += a; by_stream[s][1] += r
            if a:
                by_ys[(year, s)] += a
            if ncode:
                n = nocs[(nver, ncode)]
                n[0] = ntitle or n[0]
                n[1] += a; n[2] += r
            if foreign:
                lk = ('XX', (city or '').strip(), '')
            elif fsa_only:
                lk = (prov, (city or '').strip(), fsa or '')
            else:
                lk = (prov, (city or '').strip(), postal or fsa or '')
            per = period_of(year, quarter, span)
            l = locs.get(lk)
            if l is None:
                l = locs[lk] = [0, 0, per, per, fed]
            l[0] += a; l[1] += r
            if _sk(per) < _sk(l[2]):
                l[2] = per
            if _sk(per) > _sk(l[3]):
                l[3] = per
            if pt:
                p = points.get(pt)
                if p is None:
                    p = points[pt] = collections.Counter()
                if a:
                    p['a'] += a; p[f'a{year}'] += a; p[f'a_{s}'] += a; p[f'a{year}{s}'] += a
                else:
                    p['r'] += r; p[f'r{year}'] += r; p[f'r_{s}'] += r; p[f'r{year}{s}'] += r
        ta = sum(v[0] for v in by_year.values())
        tr = sum(v[1] for v in by_year.values())
        yrs = sorted(by_year)
        top_noc = sorted(nocs.items(), key=lambda kv: (-kv[1][1], -kv[1][2], kv[0][1]))
        payload = {
            'id': eid, 'name': name, 'operating_names': ops.split(' | ') if ops else [], 'numbered': bool(numbered),
            'person': person == 1, 'fsa_only': fsa_only,
            'approved': ta, 'refused': tr,
            'years': [[y, by_year[y][0], by_year[y][1], by_year[y][2]] for y in yrs],
            'streams': [[s, v[0], v[1]] for s, v in sorted(by_stream.items(), key=lambda kv: -kv[1][0] - kv[1][1])],
            'year_streams': [[y, s, v] for (y, s), v in sorted(by_ys.items())],
            'nocs': [[k[0], k[1], v[0], v[1], v[2]] for k, v in top_noc[:25]],
            'noc_count': len(nocs),
            'locations': [[k[0], k[1], k[2], v[0], v[1], v[2], v[3], v[4]] for k, v in
                          sorted(locs.items(), key=lambda kv: (-kv[1][0], kv[0]))[:200]],
            'location_count': len(locs),
        }
        emp_batch.append((eid, slugify(name), name[:300], int(person == 1), ta, tr, yrs[0] if yrs else None, yrs[-1] if yrs else None,
                          json.dumps(payload, separators=(',', ':'), ensure_ascii=False), now))
        for (lat, lng, prec), p in points.items():
            props = {'e': eid, 'n': name[:120], 'q': prec}
            props.update({k: v for k, v in p.items() if v})
            pj = json.dumps(props, separators=(',', ':'), ensure_ascii=False)
            pts.write('{"type":"Feature","geometry":{"type":"Point","coordinates":[%s,%s]},"properties":%s}\n' % (float(lng), float(lat), pj))
            pt_batch.append((eid, lng, lat, prec, pj, now))
            counts['points'] += 1
        if len(emp_batch) >= 1000:
            cur2 = con.cursor()
            cur2.executemany(emp_sql, emp_batch)
            emp_batch.clear()
        if len(pt_batch) >= 2000:
            con.cursor().executemany(pt_sql, pt_batch)
            pt_batch.clear()

    import pymysql.cursors
    sscur = stream_con.cursor(pymysql.cursors.SSCursor)
    sscur.execute("SELECT r.employer_id, r.outcome, r.year, r.quarter, r.span_quarters, r.province, r.stream, r.city, r.postal_code, r.fsa, "
                "r.foreign_address, r.noc_version, r.noc_code, r.noc_title, r.lmias, r.positions FROM lmia_rows r "
                "JOIN lmia_files f ON f.id = r.file_id AND f.status = 'loaded' ORDER BY r.employer_id, r.id")
    cur_eid, rows = None, []
    while True:
        batch = sscur.fetchmany(20000)
        if not batch:
            break
        for (eid, outcome, year, quarter, span, prov, stream, city, postal, fsa, foreign, nver, ncode, ntitle, lmias, pos) in batch:
            if eid != cur_eid:
                if rows:
                    flush_employer(cur_eid, rows)
                cur_eid, rows = eid, []
            counts['rows'] += 1
            s = stream_code(stream)
            per = period_of(year, quarter, span)
            years.add(year)
            periods.add((year, quarter, span, per))
            person = emps.get(eid, (None, None))[1]
            fsa_only = person is None or person == 1
            # riding and map point
            fed, pt = None, None
            if not foreign:
                g = pgeo.get(postal) if postal else None
                f = fgeo.get(fsa) if fsa else None
                fed = (g[0] if g and g[0] else None) or (f[0] if f else None)
                if fsa_only:
                    if g and g[4] is not None:
                        pt = (round(float(g[4]), 4), round(float(g[5]), 4), 'f')
                    elif f:
                        pt = (round(float(f[1]), 4), round(float(f[2]), 4), 'f')
                elif g and g[1] is not None and g[3] == 'postal':
                    pt = (round(float(g[1]), 5), round(float(g[2]), 5), 'p')
                elif f:
                    pt = (round(float(f[1]), 4), round(float(f[2]), 4), 'f')
                if fed is None:
                    counts['no_riding_rows'] += 1
                    counts['no_riding_positions_' + outcome] += pos
                if pt is None:
                    counts['no_point_rows'] += 1
            else:
                counts['foreign_rows'] += 1
                counts['foreign_positions_' + outcome] += pos
            rows.append((outcome, year, quarter, span, prov, stream, city, postal, fsa, foreign, nver, ncode, ntitle, lmias, pos, fed, pt))
            # area aggregates: Canada always; a province or 'XX' (outside Canada)
            area = 'XX' if foreign else prov
            pkeys = [(per, year), ('all', 0)] + ([(str(year), year)] if per != str(year) else [])
            for ar in ('CA', area):
                for p_, y_ in pkeys:
                    for ss in (s, 'all'):
                        _add(agg_a[(ar, p_, y_, ss)], outcome, pos, lmias, eid)
            if fed:
                for y_ in (year, 0):
                    for ss in (s, 'all'):
                        _add(agg_r[(fed, y_, ss)], outcome, pos, lmias, eid)
                if outcome == 'positive':
                    riding_emp[fed][eid][0] += pos
                    riding_emp_y[(fed, year)][eid] += pos
                    if ncode:
                        riding_noc[fed][(nver, ncode)] += pos
                else:
                    riding_emp[fed][eid][1] += pos
            if ncode:
                for y_ in (year, 0):
                    _add(agg_n[(nver, ncode, y_)], outcome, pos, lmias, eid)
                if ntitle:
                    old = noc_title.get((nver, ncode))
                    if old is None or year >= old[0]:
                        noc_title[(nver, ncode)] = (year, ntitle)
    if rows:
        flush_employer(cur_eid, rows)
    if emp_batch:
        cur.executemany(emp_sql, emp_batch)
        emp_batch.clear()
    if pt_batch:
        cur.executemany(pt_sql, pt_batch)
        pt_batch.clear()
    cur.execute('DELETE FROM lmia_employer_report WHERE built_at < %s', (now,))
    con.commit()
    pts.close()
    os.replace(pts_tmp, tiles / 'employers.geojsonl')

    def put(table, cols, vals):
        cur.execute(f'DELETE FROM {table}')
        sql = f"INSERT INTO {table} ({','.join(cols)}) VALUES ({','.join(['%s'] * len(cols))})"
        for i in range(0, len(vals), 5000):
            cur.executemany(sql, vals[i:i + 5000])

    put('lmia_agg_riding', ['fed_num', 'year', 'stream', 'approved_positions', 'refused_positions', 'approved_employers',
                            'refused_employers', 'approved_lmias'],
        [(k[0], k[1], k[2], v[0], v[1], len(v[2]), len(v[3]), v[4]) for k, v in agg_r.items()])
    put('lmia_agg_area', ['area', 'period', 'year', 'stream', 'approved_positions', 'refused_positions', 'approved_employers',
                          'refused_employers', 'approved_lmias'],
        [(k[0], k[1], k[2], k[3], v[0], v[1], len(v[2]), len(v[3]), v[4]) for k, v in agg_a.items()])
    put('lmia_agg_noc', ['noc_version', 'noc_code', 'noc_title', 'year', 'approved_positions', 'refused_positions',
                         'approved_employers', 'refused_employers'],
        [(k[0], k[1], (noc_title.get((k[0], k[1])) or (0, ''))[1][:300], k[2], v[0], v[1], len(v[2]), len(v[3])) for k, v in agg_n.items()])
    con.commit()

    # ---- payloads ----
    yrs = sorted(years)
    full_years = sorted({p[0] for p in periods if p[1] in (0, 4)} | {2017})   # years whose last quarter is out (2017: H1 + Q3 + Q4)
    latest = max(periods, key=lambda p: (p[0], p[1]))
    canada_pop = sum(v['pop'] for v in rid.values())
    ca_year = {y: [agg_a[('CA', str(y), y, 'all')][0], agg_a[('CA', str(y), y, 'all')][1]] for y in yrs}
    in_ridings = {y: sum(agg_r[(f, y, 'all')][0] for f in rid) for y in yrs + [0]}

    # map shading, compact: per riding and stream, approved and refused positions by year index (0 = all years, then
    # 'years' in order); 'e' = distinct employers with an approval, all streams. Streams with nothing are left out.
    yidx = [0] + yrs
    def col(fed, s, i):
        return [agg_r[(fed, y, s)][i] if (fed, y, s) in agg_r else 0 for y in yidx]
    ridings_payload = {'years': yidx, 'ridings': {}}
    for f in rid:
        v = {}
        for s in ['all'] + list(STREAM_LABELS):
            a, r = col(f, s, 0), col(f, s, 1)
            if any(a) or any(r):
                v[s] = [a, r]
        e = [len(agg_r[(f, y, 'all')][2]) if (f, y, 'all') in agg_r else 0 for y in yidx]
        ridings_payload['ridings'][f] = {'name': rid[f]['name'], 'prov': rid[f]['prov'], 'pop': rid[f]['pop'],
                                         'slug': slugify(rid[f]['name'], 90), 'v': v, 'e': e}

    file_notes = [{'outcome': o, 'period': p, 'status': st, 'note': n, 'rows': rl} for o, p, st, n, rl, lm in files if st != 'loaded' or n]
    summary = {
        'generated_at': now.isoformat() + 'Z',
        'years': yrs, 'full_years': full_years, 'latest_period': latest[3],
        'streams': STREAM_LABELS, 'provinces': PROVINCES,
        'canada': {'population_2021': canada_pop, 'by_year': ca_year, 'in_ridings': in_ridings},
        'periods': sorted([p[3] for p in periods], key=_sk),
        'by_period': {ar: {p: [v[0], v[1], len(v[2]), len(v[3])] for (a2, p, y, s), v in agg_a.items() if a2 == ar and s == 'all'}
                      for ar in ['CA', 'XX'] + PROVINCES},
        'counts': {'rows': counts['rows'], 'employers': len(emps), 'points': counts['points'],
                   'foreign_rows': counts['foreign_rows'], 'foreign_approved': counts['foreign_positions_positive'],
                   'foreign_refused': counts['foreign_positions_negative'], 'no_riding_rows': counts['no_riding_rows'],
                   'no_riding_approved': counts['no_riding_positions_positive'], 'no_point_rows': counts['no_point_rows'],
                   'sole_proprietors': sum(1 for e in emps.values() if e[1] == 1)},
        'files': file_notes, 'file_count': len(files),
        'top_employers': _top_employers(con, None),
    }

    reports = [('summary', summary), ('ridings', ridings_payload)]
    for fed, info in rid.items():
        by_y = {y: [agg_r[(fed, y, 'all')][0], agg_r[(fed, y, 'all')][1], len(agg_r[(fed, y, 'all')][2]), len(agg_r[(fed, y, 'all')][3])]
                for y in yrs if (fed, y, 'all') in agg_r}
        by_s = {s: [agg_r[(fed, 0, s)][0], agg_r[(fed, 0, s)][1], len(agg_r[(fed, 0, s)][2])] for s in STREAM_LABELS if (fed, 0, s) in agg_r}
        by_ys = [[y, s, agg_r[(fed, y, s)][0], agg_r[(fed, y, s)][1]] for y in yrs for s in STREAM_LABELS if (fed, y, s) in agg_r]
        tot = agg_r.get((fed, 0, 'all')) or _new()
        top = sorted(riding_emp.get(fed, {}).items(), key=lambda kv: (-kv[1][0], -kv[1][1], kv[0]))[:30]
        topy = {}
        for y in yrs[-3:]:
            ty = sorted(riding_emp_y.get((fed, y), {}).items(), key=lambda kv: (-kv[1], kv[0]))[:15]
            topy[y] = [[e, emps.get(e, ('',))[0], int(emps.get(e, ('', None))[1] == 1), a, slugify(emps.get(e, ('',))[0])] for e, a in ty]
        nocs = sorted(riding_noc.get(fed, {}).items(), key=lambda kv: -kv[1])[:15]
        reports.append((f'riding:{fed}', {
            'generated_at': now.isoformat() + 'Z', 'fed': fed, 'name': info['name'], 'prov': info['prov'], 'pop': info['pop'],
            'slug': slugify(info['name'], 90),
            'approved': tot[0], 'refused': tot[1], 'approved_employers': len(tot[2]), 'refused_employers': len(tot[3]),
            'years': yrs, 'full_years': full_years, 'by_year': by_y, 'by_stream': by_s, 'by_year_stream': by_ys,
            'canada_by_year': {y: in_ridings.get(y, 0) for y in yrs}, 'canada_pop': canada_pop,
            'top_employers': [[e, emps.get(e, ('',))[0], int(emps.get(e, ('', None))[1] == 1), v[0], v[1], slugify(emps.get(e, ('',))[0])] for e, v in top],
            'top_employers_by_year': topy,
            'top_nocs': [[k[0], k[1], (noc_title.get(k) or (0, ''))[1], a] for k, a in nocs],
            'employer_count': len(riding_emp.get(fed, {})),
        }))
    cur.execute("DELETE FROM lmia_report WHERE report_key NOT LIKE 'noncompliant%'")
    cur.executemany('INSERT INTO lmia_report (report_key, payload, built_at) VALUES (%s,%s,%s)',
                    [(k, json.dumps(v, separators=(',', ':'), ensure_ascii=False, default=str), now) for k, v in reports])
    con.commit()

    # ridings.csv for the polygon tiles (all-years totals; the page shades by year and stream from the 'ridings' payload)
    with open(tiles / 'ridings.csv.tmp', 'w', newline='', encoding='utf-8') as f:
        w = csv.writer(f)
        w.writerow(['fed', 'name', 'prov', 'pop', 'approved', 'refused', 'per1000'])
        for fed, info in sorted(rid.items()):
            t = agg_r.get((fed, 0, 'all')) or _new()
            w.writerow([fed, info['name'], info['prov'], info['pop'], t[0], t[1], round(t[0] * 1000 / info['pop'], 2) if info['pop'] else ''])
    os.replace(tiles / 'ridings.csv.tmp', tiles / 'ridings.csv')
    (tiles / 'built_at').write_text(now.isoformat() + 'Z\n')
    return {'rows': counts['rows'], 'riding_cells': len(agg_r), 'area_cells': len(agg_a), 'noc_cells': len(agg_n),
            'points': counts['points'], 'foreign_rows': counts['foreign_rows'], 'no_riding_rows': counts['no_riding_rows'],
            'reports': len(reports)}


def _sk(p):
    y = int(p[:4])
    q = 0 if len(p) == 4 else (1 if p.endswith('H1') else int(p[-1]))
    return (y, q)


def _top_employers(con, year):
    with con.cursor() as cur:
        cur.execute('SELECT employer_id, name_display, person_name, approved_positions, refused_positions FROM lmia_employers '
                    'ORDER BY approved_positions DESC LIMIT 25')
        return [[r[0], r[1], int(r[2] == 1), r[3], r[4], slugify(r[1])] for r in cur.fetchall()]
