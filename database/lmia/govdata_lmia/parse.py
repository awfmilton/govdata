"""Parse every layout of the ESDC Positive/Negative LMIA Employers List (2014 to now) into uniform rows.

Layouts seen:
  2014-2016 annual CSV (cp1252): title row; province as a section heading row; header Employer, Address, Positions
  2017-2020 quarterly CSV: header Province/Territory, Stream, Employer, Address, Occupation (NOC 2011), Positions;
                         province / stream / employer left blank when they repeat the row above
  2020Q4- XLSX: same columns; from 2024 also Incorporate Status and Approved LMIAs; NOC 2021 from 2024Q2/Q3
Rows end at a "Notes" row. Cells carry padding and non-breaking spaces.
"""
import csv
import io
import re

PROVINCES = {
    'newfoundland and labrador': 'NL', 'prince edward island': 'PE', 'nova scotia': 'NS', 'new brunswick': 'NB',
    'quebec': 'QC', 'québec': 'QC', 'ontario': 'ON', 'manitoba': 'MB', 'saskatchewan': 'SK', 'alberta': 'AB',
    'british columbia': 'BC', 'yukon': 'YT', 'northwest territories': 'NT', 'nunavut': 'NU',
}
PROV_CODES = set(PROVINCES.values())
POSTAL_RE = re.compile(r'\b([ABCEGHJ-NPRSTVXY]\d[ABCEGHJ-NPRSTV-Z])\s*(\d[ABCEGHJ-NPRSTV-Z]\d)\b', re.I)
CITY_RE = re.compile(r'(?:^|,)\s*([^,]+?)\s*,?\s+(NL|PE|NS|NB|QC|ON|MB|SK|AB|BC|YT|NT|NU)\.?\s*(?:[A-Z]\d[A-Z]\s*\d[A-Z]\d)?\s*$', re.I)

HEADER_KEYS = {
    'province': ('province',),
    'stream': ('stream',),
    'employer': ('employer',),
    'address': ('address',),
    'occupation': ('occupation', 'occupaitons', 'noc'),
    'incorporate': ('incorporat',),
    'lmias': ('approved lmia', 'lmias', 'number of lmia'),
    'positions': ('position',),
}


def clean(v) -> str:
    if v is None:
        return ''
    s = str(v).replace('\xa0', ' ').replace(' ', ' ')
    return re.sub(r'\s+', ' ', s).strip()


def read_table(path: str) -> list[list[str]]:
    """All rows of the first sheet / the CSV as lists of cleaned strings."""
    if path.lower().endswith(('.xlsx', '.xlsm')):
        import openpyxl
        wb = openpyxl.load_workbook(path, read_only=True, data_only=True)
        ws = wb.worksheets[0]
        return [[clean(c) for c in r] for r in ws.iter_rows(values_only=True)]
    if path.lower().endswith('.xls'):
        import xlrd
        ws = xlrd.open_workbook(path).sheet_by_index(0)
        return [[clean(ws.cell_value(r, c)) for c in range(ws.ncols)] for r in range(ws.nrows)]
    raw = open(path, 'rb').read()
    for enc in ('utf-8-sig', 'cp1252', 'latin-1'):
        try:
            txt = raw.decode(enc)
            break
        except UnicodeDecodeError:
            continue
    return [[clean(c) for c in r] for r in csv.reader(io.StringIO(txt))]


def find_header(rows: list[list[str]]) -> tuple[int, dict]:
    for i, r in enumerate(rows[:30]):
        low = [c.lower() for c in r]
        cols = {}
        for key, words in HEADER_KEYS.items():
            for j, c in enumerate(low):
                if c and any(w in c for w in words) and j not in cols.values():
                    # 'positions' must not grab an 'approved lmias' column and vice versa
                    if key == 'positions' and 'lmia' in c and 'position' not in c:
                        continue
                    cols[key] = j
                    break
        if 'employer' in cols and 'positions' in cols:
            return i, cols
    raise ValueError('no header row found')


def to_int(v: str):
    v = v.replace(',', '').strip()
    if not v:
        return None
    try:
        return int(float(v))
    except ValueError:
        return None


FSA_RE = re.compile(r'\b([ABCEGHJ-NPRSTVXY]\d[ABCEGHJ-NPRSTV-Z])(?:\s*\d[ABCEGHJ-NPRSTV-Z]?\d?)?\s*$', re.I)
PROV_TOKEN_RE = re.compile(r'(?:^|[\s,])(NL|PE|NS|NB|QC|ON|MB|SK|AB|BC|YT|NT|NU)\.?(?=[\s,]|$)')
FOREIGN_RE = re.compile(r'\b(usa|u\.s\.a|united states|united kingdom|england|scotland|wales|ireland|germany|deutschland|france|'
                        r'switzerland|netherlands|norway|denmark|sweden|finland|italy|spain|portugal|croatia|poland|singapore|'
                        r'india|china|japan|korea|philippines|mexico|brazil|australia|new zealand|south africa|uae|dubai|'
                        r'seattle|london|zurich|zagreb|houston|new york|singapore)\b', re.I)


def split_address(addr: str, province: str):
    """(city, postal_code, fsa, foreign). postal_code only when all 6 characters are there; fsa (first 3) also when
    ESDC cut the code short ("J0G 1W"). foreign = the address has no Canadian postal area or province and looks foreign."""
    addr = addr or ''
    m = POSTAL_RE.search(addr)
    postal = (m.group(1) + m.group(2)).upper() if m else None
    f = FSA_RE.search(addr)
    fsa = postal[:3] if postal else (f.group(1).upper() if f else None)
    city = None
    c = CITY_RE.search(addr)
    if c:
        city = c.group(1).strip(' ,.')
    else:
        # "yamaska, J0G1W0" or "Vimont Laval,, J0G 1W": the part before the postal code
        rest = addr[:f.start()] if f else addr
        rest = PROV_TOKEN_RE.sub(' ', rest)
        parts = [p.strip(' ,.') for p in rest.split(',') if p.strip(' ,.')]
        # a foreign postal code at the end ("Seattle, 98109", "Bathgate, EH48 2HR") is not the city
        while parts and re.fullmatch(r'\d{3,6}|[A-Z]{1,2}\d{1,2}[A-Z]?\s*\d[A-Z]{2}', parts[-1], re.I):
            parts.pop()
        city = parts[-1] if parts else None
    if city:
        # drop a street part when the city chunk still holds one ("Suite 511, St. John's")
        city = re.sub(r'^.*\b(?:box|suite|unit|po box|rr\s*\d+)\b[^,]*,\s*', '', city, flags=re.I) or None
    foreign = bool(addr.strip()) and not fsa and not PROV_TOKEN_RE.search(addr) and (
        bool(FOREIGN_RE.search(addr)) or bool(re.search(r'\b\d{4,5}\s*$|\b[A-Z]{1,2}\d{1,2}[A-Z]?\s*\d[A-Z]{2}\b', addr)))
    return city, postal, fsa, foreign


def split_noc(occ: str):
    m = re.match(r'^\s*(\d{4,5})\s*[-–]\s*(.+)$', occ)
    if not m:
        return None, None, occ or None
    code = m.group(1)
    return (2021 if len(code) == 5 else 2011), code, m.group(2).strip()


def norm_stream(s: str):
    s = clean(s)
    if not s:
        return None
    low = s.lower()
    for key, label in (('global talent', 'Global Talent'), ('talent mondial', 'Global Talent'), ('high', 'High Wage'),
                       ('low', 'Low Wage'), ('agricultur', 'Primary Agriculture'), ('permanent', 'Permanent Resident only'),
                       ('caregiver', 'Caregiver'), ('in-home', 'Caregiver')):
        if key in low:
            return label
    return s[:40]


def parse_file(path: str) -> tuple[list[dict], dict]:
    rows = read_table(path)
    h, cols = find_header(rows)
    out = []
    prov = stream = employer = address = ''
    for r in rows[:h]:                      # a province heading can sit above the column headers (2014-2016)
        if r and r[0].lower() in PROVINCES:
            prov = PROVINCES[r[0].lower()]
    stats = {'header_row': h + 1, 'columns': sorted(cols), 'skipped': 0, 'province_from_address': 0}
    for i in range(h + 1, len(rows)):
        r = rows[i] + [''] * 10
        first = r[0].lower()
        # The notes block: "Notes:" / "Note" / "Source:" alone in the first cell (employer names can start with "Source")
        if re.match(r'^(notes?|sources?)\s*:?$', first) or (re.match(r'^(notes?|sources?)\s*:', first) and not any(r[1:8])):
            break
        get = lambda k: r[cols[k]] if k in cols else ''
        # Province section heading (2014-2016) or province column
        p = get('province') if 'province' in cols else ''
        if not p and r[0] and all(not c for c in r[1:len(cols) + 1]) and r[0].lower() in PROVINCES:
            prov = PROVINCES[r[0].lower()]
            continue
        if p:
            code = PROVINCES.get(p.lower(), p.upper() if p.upper() in PROV_CODES else None)
            if code:
                prov = code
            elif p.lower().startswith(('total', 'grand')):
                continue
        if get('stream'):
            stream = get('stream')
        emp = get('employer')
        pos = to_int(get('positions'))
        if pos is None:
            stats['skipped'] += 1
            continue
        # Summary rows ESDC puts inside some lists ("Total", "Other employers", "Grand total"): not employers
        if re.match(r'^(grand\s+)?totals?\b|^other employers?\b|^sub-?total\b', (emp or '').strip(), re.I):
            stats['skipped'] += 1
            employer = ''
            continue
        if emp:
            employer = emp
            address = get('address')
        elif get('address'):
            address = get('address')
        row_prov = prov
        c = CITY_RE.search(address or '')
        if c and c.group(2).upper() != prov:      # the address says otherwise: trust the address
            row_prov = c.group(2).upper()
            stats['province_from_address'] += 1
        if not employer or not row_prov:
            stats['skipped'] += 1
            continue
        city, postal, fsa, foreign = split_address(address, row_prov)
        noc_v, noc_code, noc_title = split_noc(get('occupation')) if 'occupation' in cols else (None, None, None)
        out.append({
            'row_no': i + 1, 'province': row_prov, 'stream': norm_stream(stream), 'employer_raw': employer[:400],
            'address_raw': address[:400] or None, 'city': city[:120] if city else None, 'postal_code': postal,
            'fsa': fsa, 'foreign_address': int(foreign),
            'noc_version': noc_v, 'noc_code': noc_code, 'noc_title': (noc_title or '')[:300] or None,
            'incorporate_status': (get('incorporate') or None) and get('incorporate')[:60],
            'lmias': to_int(get('lmias')) if 'lmias' in cols else None, 'positions': pos,
        })
    stats['rows'] = len(out)
    return out, stats


def period_of(name: str, url: str):
    """(period, year, quarter, span_quarters) from a resource name like '2018Q4-Employers...', '2017Q1Q2-...'
    (January to June 2017 in one file) or '2015-Employers...' (annual)."""
    m = re.match(r'^\s*(\d{4})\s*Q1\s*Q2', name, re.I) or re.search(r'(\d{4})_?q1q2', url, re.I)
    if m:
        return f'{m.group(1)}H1', int(m.group(1)), 1, 2
    m = re.match(r'^\s*(\d{4})\s*Q([1-4])', name, re.I) or re.search(r'(\d{4})_?q([1-4])', url, re.I)
    if m:
        return f'{m.group(1)}Q{m.group(2)}', int(m.group(1)), int(m.group(2)), 1
    m = re.match(r'^\s*(\d{4})\b', name)
    if m:
        return m.group(1), int(m.group(1)), 0, 4
    raise ValueError(f'no period in {name!r}')
