"""Names as ESDC lists them, and open corporate registry records with the same name (run.py registry).

  lmia_names     one row per employer and distinct name as ESDC wrote it: the listed name, its legal part and its
                 operating part ("Tim Hortons o/a 1827359 Alberta Ltd." -> legal "Tim Hortons", operating
                 "1827359 Alberta Ltd."; ESDC is not consistent about which side is which), and the cleaned key of
                 each part. Sole proprietors and unchecked employers (person_name not 0) get rows (the page lists
                 their records) but are never looked up in a registry.
  lmia_registry  registry records whose name has the same cleaned key (employers.norm_key) as a listed name:
    corpcan      Corporations Canada, federal corporations (open.canada.ca dataset 0032ce54-c5dd-4b66-99a0-320a7b5e99f2,
                 Open Government Licence - Canada): bulk CSV files, all four (active and inactive, CBCA and others).
                 Fields: corporation number, name, status, status detail, anniversary date (incorporation or
                 amalgamation), registered office city and province, business number. No directors (not in the files).
    orgbook      OrgBook BC (orgbook.gov.bc.ca API, Open Government Licence - British Columbia), for names listed with
                 a British Columbia address only. At most ORGBOOK_PER_RUN names a run, one request a second; a name is
                 looked up again after 180 days.
  match_type: exact (same name ignoring case and spacing) or normalised (same after removing accents, punctuation,
  legal endings). The page shows every record found and never says which one applied: several companies can share a
  name. Quebec's REQ is open data only under CC BY-NC-SA 4.0, so it is not used.
"""
import csv
import datetime
import json
import os
import re
import time
import urllib.parse
import urllib.request
from pathlib import Path

from .employers import clean_display, norm_key, split_operating

CORPCAN = ['corporations-active-cbca-en.csv', 'corporations-active-non-cbca-en.csv',
           'corporations-inactive-or-dissolved-cbca-en.csv', 'corporations-inactive-or-dissolved-non-cbca-en.csv']
CORPCAN_BASE = 'https://d4bf66bykfyaf.cloudfront.net/'
ORGBOOK = 'https://orgbook.gov.bc.ca/api/v4/search/topic'
ORGBOOK_PER_RUN = 1500


def _plain(s):
    return re.sub(r'\s+', ' ', (s or '').strip().lower())


def _usable(key):
    return len(key) >= 4 and len(key.replace(' ', '')) >= 4


def names(con) -> dict:
    """Rebuild lmia_names from lmia_rows (loaded files only)."""
    cur = con.cursor()
    cur.execute("SELECT r.employer_id, r.employer_raw, r.province, r.year, COUNT(*) FROM lmia_rows r "
                "JOIN lmia_files f ON f.id = r.file_id AND f.status = 'loaded' GROUP BY r.employer_id, r.employer_raw, r.province, r.year")
    agg = {}
    for eid, raw, prov, year, n in cur.fetchall():
        listed = clean_display(raw)
        k = (eid, listed[:300])
        a = agg.get(k)
        if a is None:
            legal, op = split_operating(listed)
            a = agg[k] = {'legal': legal, 'op': op or '', 'rows': 0, 'provs': set(), 'y0': year, 'y1': year}
        a['rows'] += n
        a['provs'].add(prov)
        a['y0'] = min(a['y0'], year)
        a['y1'] = max(a['y1'], year)
    cur.execute('DELETE FROM lmia_names')
    vals = [(eid, listed, a['legal'][:300], a['op'][:300], norm_key(a['legal'])[:300], norm_key(a['op'])[:300] if a['op'] else '',
             a['rows'], ','.join(sorted(a['provs'])), a['y0'], a['y1']) for (eid, listed), a in agg.items()]
    for i in range(0, len(vals), 5000):
        cur.executemany('INSERT INTO lmia_names (employer_id, listed_name, legal_part, operating_part, legal_key, operating_key, '
                        'source_rows, provinces, first_year, last_year) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)', vals[i:i + 5000])
    con.commit()
    return {'names': len(vals)}


def _targets(con):
    """name key -> (a display spelling, set of provinces), for employers that are not (or may be) sole proprietors."""
    cur = con.cursor()
    cur.execute('SELECT n.legal_key, n.operating_key, n.legal_part, n.operating_part, n.provinces FROM lmia_names n '
                'JOIN lmia_employers e ON e.employer_id = n.employer_id WHERE e.person_name = 0')
    out = {}
    for lk, ok, lp, op, provs in cur.fetchall():
        for key, disp in ((lk, lp), (ok, op)):
            if key and _usable(key):
                t = out.setdefault(key, [set(), set()])
                t[0].add(_plain(disp))
                t[1].update(provs.split(','))
    return out


def _download(url, dest: Path, ua):
    """Conditional GET: re-downloads only when the server's Last-Modified changed."""
    stamp = dest.with_suffix(dest.suffix + '.lastmod')
    req = urllib.request.Request(url, headers={'User-Agent': ua})
    if dest.exists() and stamp.exists():
        req.add_header('If-Modified-Since', stamp.read_text().strip())
    try:
        with urllib.request.urlopen(req, timeout=300) as r:
            tmp = dest.with_suffix('.tmp')
            with open(tmp, 'wb') as f:
                while True:
                    b = r.read(1 << 20)
                    if not b:
                        break
                    f.write(b)
            os.replace(tmp, dest)
            if r.headers.get('Last-Modified'):
                stamp.write_text(r.headers['Last-Modified'])
            return True
    except urllib.error.HTTPError as e:
        if e.code == 304:
            return False
        raise


def corpcan(con, cfg) -> dict:
    targets = _targets(con)
    d = Path(cfg.raw_dir) / 'corpcan'
    d.mkdir(parents=True, exist_ok=True)
    now = datetime.datetime.utcnow().replace(microsecond=0)
    recs = []
    for fn in CORPCAN:
        _download(CORPCAN_BASE + fn, d / fn, cfg.user_agent)
        with open(d / fn, encoding='utf-8-sig', newline='') as f:
            for r in csv.DictReader(f):
                for col in ('Corporate name - form 1', 'Corporate name - form 2'):
                    nm = (r.get(col) or '').strip()
                    if not nm:
                        continue
                    key = norm_key(split_operating(clean_display(nm))[0])
                    if key not in targets:
                        continue
                    num = (r.get('Corporation number') or '').strip()
                    recs.append((key, 'corpcan', num, nm[:300], (r.get('Status') or '')[:60], (r.get('Status Detail') or '')[:120],
                                 (r.get('Anniversary date') or None) or None, (r.get('City/town') or '')[:120],
                                 (r.get('Province/territory') or '')[:10], (r.get('Postal code') or '')[:10],
                                 (r.get('Business number (BN)') or '')[:9], (r.get('Governing legislation') or '')[:120],
                                 'exact' if _plain(nm) in targets[key][0] else 'normalised',
                                 f'https://ised-isde.canada.ca/cc/lgcy/fdrlCrpDtls.html?corpId={urllib.parse.quote(num)}',
                                 now))
    _store(con, 'corpcan', recs)
    return {'corpcan_records': len(recs), 'names_with_record': len({r[0] for r in recs})}


def _store(con, source, recs, keys=None):
    cur = con.cursor()
    if keys is None:
        cur.execute('DELETE FROM lmia_registry WHERE source = %s', (source,))
    else:
        for i in range(0, len(keys), 1000):
            chunk = keys[i:i + 1000]
            cur.execute(f"DELETE FROM lmia_registry WHERE source = %s AND name_key IN ({','.join(['%s'] * len(chunk))})", [source] + chunk)
    sql = ('INSERT IGNORE INTO lmia_registry (name_key, source, record_id, name, status, status_detail, registered_date, '
           'office_city, office_province, office_postal, business_number, entity_type, match_type, url, fetched_at) '
           'VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)')
    for i in range(0, len(recs), 2000):
        cur.executemany(sql, recs[i:i + 2000])
    con.commit()


def orgbook(con, cfg, limit=ORGBOOK_PER_RUN) -> dict:
    targets = _targets(con)
    cur = con.cursor()
    cur.execute("SELECT name_key FROM lmia_registry_lookups WHERE source = 'orgbook' AND looked_up_at > NOW() - INTERVAL 180 DAY")
    done = {r[0] for r in cur.fetchall()}
    todo = [k for k, t in targets.items() if 'BC' in t[1] and k not in done]
    todo.sort()
    now = datetime.datetime.utcnow().replace(microsecond=0)
    recs, looked = [], []
    for key in todo[:limit]:
        disp = sorted(targets[key][0])[0]
        q = urllib.parse.urlencode({'q': disp, 'inactive': 'any', 'page_size': 20})
        req = urllib.request.Request(f'{ORGBOOK}?{q}', headers={'User-Agent': cfg.user_agent, 'Accept': 'application/json'})
        try:
            with urllib.request.urlopen(req, timeout=60) as r:
                data = json.loads(r.read().decode('utf-8'))
        except Exception as e:                         # one failure must not stop the run; retried next time
            print(f'orgbook {disp[:40]}: {e}', flush=True)
            time.sleep(5)
            continue
        hits = 0
        for res in data.get('results', []):
            names_ = [n['text'] for n in res.get('names', []) if n.get('type') == 'entity_name']
            attrs = {a['type']: a['value'] for a in res.get('attributes', [])}
            for nm in names_:
                if norm_key(split_operating(clean_display(nm))[0]) != key:
                    continue
                sid = res.get('source_id', '')
                status = {'ACT': 'Active', 'HIS': 'Historical'}.get(attrs.get('entity_status', ''), attrs.get('entity_status', ''))
                bn = next((n['text'] for n in res.get('names', []) if n.get('type') != 'entity_name' and re.match(r'^\d{9}$', n.get('text', ''))), '')
                recs.append((key, 'orgbook', sid[:40], nm[:300], status[:60], '', (attrs.get('registration_date') or '')[:10] or None,
                             '', attrs.get('home_jurisdiction', '')[:10], '', bn[:9], attrs.get('entity_type', '')[:120],
                             'exact' if _plain(nm) in targets[key][0] else 'normalised', f'https://orgbook.gov.bc.ca/entity/{sid}', now))
                hits += 1
                break
        looked.append((key, 'orgbook', now, hits))
        time.sleep(1)
    _store(con, 'orgbook', recs, keys=[l[0] for l in looked])
    cur.executemany('REPLACE INTO lmia_registry_lookups (name_key, source, looked_up_at, hits) VALUES (%s,%s,%s,%s)', looked)
    con.commit()
    return {'orgbook_looked_up': len(looked), 'orgbook_records': len(recs), 'orgbook_left': max(0, len(todo) - len(looked))}


def build(con, cfg) -> dict:
    out = names(con)
    out.update(corpcan(con, cfg))
    out.update(orgbook(con, cfg))
    return out
