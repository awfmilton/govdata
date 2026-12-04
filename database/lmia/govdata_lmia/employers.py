"""Employer names: clean the display name, build a normalised key, and give each employer a stable id.

One employer id per normalised legal name, nationally (a chain is one employer with many locations). The operating
name after "o/a", "dba" or "operating as" is kept separately. Numbered companies keep their number and jurisdiction.
Ids are stable across runs: an employer keeps its id as long as its normalised key is unchanged.
"""
import re
import unicodedata

LEGAL_SUFFIXES = [
    'incorporated', 'incorporee', 'inc', 'limited', 'limitee', 'ltee', 'ltd', 'corporation', 'corp', 'company', 'co',
    'enr', 'enrg', 'senc', 'sencrl', 'srl', 'llp', 'llc', 'lp', 'ulc', 'plc', 'gp', 'cie', 'ltd liability co',
]
SUFFIX_RE = re.compile(r'(?:\s+(?:' + '|'.join(sorted(map(re.escape, LEGAL_SUFFIXES), key=len, reverse=True)) + r'))+\s*$')
OA_RE = re.compile(r'\s*(?:\bo\s*/\s*a\b|\bd\s*/\s*b\s*/\s*a\b|\bdba\b|\boperating as\b|\bfaisant affaire sous\b|\bs\.?\s*/\s*n\b)\.?\s*', re.I)
NUMBERED_RE = re.compile(r'^\s*(\d[\d\s-]{4,12}\d)\s+(.+?)\s*$')


def clean_display(name: str) -> str:
    s = unicodedata.normalize('NFC', name or '').replace('\xa0', ' ')
    s = re.sub(r'^[\s¨¿¡\-–—.,;:*_~`\'"#/\\|]+', '', s)          # junk ESDC leaves at the start
    s = re.sub(r'[\s,;:*_~`|]+$', '', s)
    s = re.sub(r'\s+', ' ', s).strip()
    if s and s == s.upper() and re.search(r'[A-Z]{4,}', s):            # ALL CAPS: title case, keep real acronyms
        s = ' '.join(_case_word(w, i == 0) for i, w in enumerate(s.split(' ')))
    return s


ACRONYMS = {'IGA', 'KFC', 'DHL', 'CBC', 'RBC', 'TD', 'BMO', 'CIBC', 'HSBC', 'IBM', 'BC', 'ON', 'AB', 'NB', 'NS', 'PEI',
            'NL', 'QC', 'SK', 'MB', 'YT', 'NT', 'NU', 'USA', 'UK', 'ULC', 'LLP', 'LP', 'IT', 'AI', 'HR', 'CPA', 'MD', 'RV',
            'GP', 'II', 'III', 'IV', 'ABC', 'ATV', 'GTA', 'YMCA', 'YWCA', 'NHL', 'CN', 'CP'}


SMALL = {'of', 'and', 'the', 'de', 'du', 'des', 'la', 'le', 'les', 'et', 'en', 'for', 'in', 'on', 'at', 'to', 'a'}
FIXED = {'LTD': 'Ltd', 'LTD.': 'Ltd.', 'INC': 'Inc', 'INC.': 'Inc.', 'CORP': 'Corp', 'CORP.': 'Corp.', 'LTEE': 'Ltée',
         'LTÉE': 'Ltée', 'CO': 'Co', 'CO.': 'Co.', 'ENR': 'Enr', 'ENR.': 'Enr.'}


def _case_word(w: str, first: bool = False) -> str:
    if w.upper() in FIXED:
        return FIXED[w.upper()]
    if not first and w.lower() in SMALL:
        return w.lower()
    core = re.sub(r'[^A-Za-z]', '', w)
    if core.upper() in ACRONYMS or (core and len(core) <= 4 and not re.search(r'[AEIOUY]', core.upper())):
        return w                                                       # KFC, DHL, BMO stay as they are
    out = re.sub(r"[^\W\d_](?:[^\W\d_]|')*", lambda m: m.group(0).capitalize(), w.lower())   # accents: Planète, not PlanèTe
    out = re.sub(r"^(O')([a-z])", lambda m: m.group(1) + m.group(2).upper(), out)              # O'Neill
    return re.sub(r'^(Mc)([a-z])', lambda m: m.group(1) + m.group(2).upper(), out) if len(core) > 4 else out


def split_operating(display: str) -> tuple[str, str | None]:
    parts = OA_RE.split(display, maxsplit=1)
    if len(parts) != 2:
        parts = re.split(r'\s+/\s+', display, maxsplit=1)               # bilingual "Les Serres X Inc. / X Greenhouses"
    if len(parts) == 2 and parts[0].strip() and parts[1].strip():
        right = parts[1].strip(' ,')
        if norm_key(right) == '' or len(re.sub(r'[^a-z]', '', right.lower())) <= 4:   # "s.e.c. / l.p.": a legal form
            return display, None
        return parts[0].strip(' ,'), right
    return display, None


def norm_key(legal: str) -> str:
    s = unicodedata.normalize('NFKD', legal.lower())
    s = ''.join(c for c in s if not unicodedata.combining(c))
    s = s.replace('&', ' and ').replace('+', ' and ')
    s = re.sub(r"[’'`]", '', s)
    s = re.sub(r'\s*(?:#|no\.?\s*|store\s+|location\s+|unit\s+|succursale\s+)\d+\b', ' ', s)   # "Tim Hortons #1234"
    s = re.sub(r'[^a-z0-9]+', ' ', s).strip()
    s = re.sub(r'^the\s+', '', s)
    prev = None
    while prev != s:                                                   # "Foo Canada Ltd. Inc." -> "foo canada"
        prev = s
        s = SUFFIX_RE.sub('', s).strip()
    m = NUMBERED_RE.match(s)
    if m:                                                              # "1234567 ontario" / "9221 6043 quebec"
        s = re.sub(r'[\s-]', '', m.group(1)) + ' ' + m.group(2)
    return s


def is_numbered(key: str) -> bool:
    return bool(re.match(r'^\d{5,}\s', key))


def _period(year: int, quarter: int, span: int) -> str:
    if quarter == 0:
        return str(year)
    return f'{year}H1' if span == 2 else f'{year}Q{quarter}'


def _sortable(p: str) -> tuple:
    y = int(p[:4])
    q = 0 if len(p) == 4 else (1 if p.endswith('H1') else int(p[-1]))
    return (y, q)


def build(con, log=print) -> dict:
    """Assign employer ids to every lmia_rows row and rebuild lmia_employers totals and lmia_locations."""
    import collections
    import datetime
    now = datetime.datetime.utcnow().replace(microsecond=0)
    cur = con.cursor()
    cur.execute('SELECT employer_id, name_key FROM lmia_employers')
    ids = {k: i for i, k in cur.fetchall()}
    emp = collections.defaultdict(lambda: {'disp': collections.Counter(), 'ops': collections.Counter(), 'prov': set(),
                                           'first': None, 'last': None, 'pos': 0, 'lmias': 0, 'has_lmias': False, 'ref': 0, 'rows': 0})
    loc = collections.defaultdict(lambda: {'pos': 0, 'ref': 0, 'first': None, 'last': None})
    row_key = {}
    last_id = 0
    while True:
        cur.execute('SELECT id, employer_raw, outcome, year, quarter, span_quarters, province, city, postal_code, positions, lmias '
                    'FROM lmia_rows WHERE id > %s ORDER BY id LIMIT 20000', (last_id,))
        batch = cur.fetchall()
        if not batch:
            break
        for rid, raw, outcome, year, quarter, span, prov, city, postal, pos, lmias in batch:
            disp = clean_display(raw)
            legal, op = split_operating(disp)
            key = norm_key(legal) or norm_key(disp) or disp.lower()
            row_key[rid] = key
            per = _period(year, quarter, span)
            e = emp[key]
            e['disp'][legal] += 1
            if op:
                e['ops'][op] += 1
            e['prov'].add(prov)
            e['rows'] += 1
            for k in ('first', 'last'):
                if e[k] is None or (k == 'first' and _sortable(per) < _sortable(e[k])) or (k == 'last' and _sortable(per) > _sortable(e[k])):
                    e[k] = per
            lk = (key, prov, (city or '').strip()[:120], postal or '')
            l = loc[lk]
            if outcome == 'positive':
                e['pos'] += pos
                l['pos'] += pos
                if lmias is not None:
                    e['lmias'] += lmias
                    e['has_lmias'] = True
            else:
                e['ref'] += pos
                l['ref'] += pos
            for k in ('first', 'last'):
                if l[k] is None or (k == 'first' and _sortable(per) < _sortable(l[k])) or (k == 'last' and _sortable(per) > _sortable(l[k])):
                    l[k] = per
        last_id = batch[-1][0]
    # upsert employers (ids kept for known keys)
    sql = ('INSERT INTO lmia_employers (name_key, name_display, operating_names, is_numbered, provinces, first_period, last_period, '
           'approved_positions, approved_lmias, refused_positions, source_rows, updated_at) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s) '
           'ON DUPLICATE KEY UPDATE name_display=VALUES(name_display), operating_names=VALUES(operating_names), is_numbered=VALUES(is_numbered), '
           'provinces=VALUES(provinces), first_period=VALUES(first_period), last_period=VALUES(last_period), '
           'approved_positions=VALUES(approved_positions), approved_lmias=VALUES(approved_lmias), refused_positions=VALUES(refused_positions), '
           'source_rows=VALUES(source_rows), updated_at=VALUES(updated_at)')
    vals = []
    for key, e in emp.items():
        ops = ' | '.join(o for o, _ in e['ops'].most_common(5))[:1000] or None
        vals.append((key[:300], e['disp'].most_common(1)[0][0][:300], ops, int(is_numbered(key)), ','.join(sorted(e['prov'])),
                     e['first'], e['last'], e['pos'], e['lmias'] if e['has_lmias'] else None, e['ref'], e['rows'], now))
    for i in range(0, len(vals), 2000):
        cur.executemany(sql, vals[i:i + 2000])
    con.commit()
    cur.execute('SELECT employer_id, name_key FROM lmia_employers')
    ids = {k: i for i, k in cur.fetchall()}
    gone = set(ids) - set(emp)
    # employer id on every row
    by_emp = collections.defaultdict(list)
    for rid, key in row_key.items():
        by_emp[ids[key[:300]]].append(rid)
    n = 0
    for eid, rids in by_emp.items():
        for i in range(0, len(rids), 5000):
            chunk = rids[i:i + 5000]
            cur.execute(f"UPDATE lmia_rows SET employer_id=%s WHERE id IN ({','.join(['%s'] * len(chunk))})", [eid] + chunk)
            n += cur.rowcount
    con.commit()
    # locations: rebuilt
    cur.execute('DELETE FROM lmia_locations')
    lv = [(ids[k[0][:300]], k[1], k[2], k[3], l['pos'], l['ref'], l['first'], l['last']) for k, l in loc.items()]
    for i in range(0, len(lv), 5000):
        cur.executemany('INSERT INTO lmia_locations (employer_id, province, city, postal_code, approved_positions, refused_positions, '
                        'first_period, last_period) VALUES (%s,%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE '
                        'approved_positions=approved_positions+VALUES(approved_positions), refused_positions=refused_positions+VALUES(refused_positions)',
                        lv[i:i + 5000])
    if gone:   # employers whose spelling changed: remove the empty shells
        cur.execute(f"DELETE FROM lmia_employers WHERE name_key IN ({','.join(['%s'] * len(gone))})", list(gone))
    con.commit()
    return {'employers': len(emp), 'rows_tagged': len(row_key), 'locations': len(lv), 'removed_empty': len(gone)}
