"""The asylum system, end to end: the official tables that are not IRCC open-data files.

  ircc_rcmp         RCMP interceptions of asylum claimants between ports of entry, by province and month, January 2017
                    on (IRCC "Asylum claims" pages: one archived page per year 2017-2025, and the current page, which
                    shows the last 37 months).
  irb_volume        Immigration and Refugee Board, monthly volume report: Refugee Protection Division (RPD) claims
                    received, finalized and pending; Refugee Appeal Division (RAD) appeals filed, finalized and pending.
                    The page shows the last 25 months, so each run keeps what it saw and the history grows.
  irb_rad           RAD appeals by region and year, 2013 on (filed, outcome, finalized, pending at the end of the year).
  irb_ibc           RPD claims made by people the IRB counts as irregular border crossers (people who entered Canada
                    between official ports of entry), by quarter, February 2017 on.
  cbsa_removals     CBSA enforced removals by region and by type of inadmissibility: calendar years, and months of the
                    current year.
  pa_transfers      Public Accounts of Canada, transfer payments: IRCC's asylum-related lines (Interim Housing Assistance
                    Program, grants for asylum claimants in Quebec and Toronto, Interim Federal Health Program benefits).
  infobase_spending GC InfoBase, actual spending by program (Departmental Results Reports): IRCC Asylum (and its
                    predecessor Refugee Protection), IRB Refugee Protection and Refugee Appeal decisions, CBSA Removals.

The IRCC open-data file of asylum claimants by office type and province (ODP-Asylum-PT_OfficeType) is a normal
`refresh` source (sources.json: ircc_asylum_pt_office, imm_fact population 'asylum_claimants').

Every value is stored as published, with the page it came from. A value that changes on a later run is updated and the
old one kept in imm_asylum_revisions. Rows a page stops showing (rolling windows) are kept, never deleted. Each
changed download is archived under the raw directory (gzip, named by date and sha256).

    run.py asylum      load all of the above, then rebuild the Immigration pages' payloads
"""

import csv
import gzip
import hashlib
import html as html_mod
import io
import re
from datetime import date, datetime, timezone
from html.parser import HTMLParser
from pathlib import Path

from .parl import get

IRCC_CURRENT = ('https://www.canada.ca/en/immigration-refugees-citizenship/corporate/reports-statistics/'
                'statistics-open-data/immigration-stats/asylum-claims.html')
IRCC_YEAR = 'https://www.canada.ca/en/immigration-refugees-citizenship/services/refugees/asylum-claims/asylum-claims-{}.html'
IRCC_YEARS = range(2017, 2026)          # archived yearly pages with an "RCMP Interceptions" table
IRB_VOLUME = 'https://www.irb-cisr.gc.ca/en/statistics/Pages/volume-reports.aspx'
IRB_RAD = 'https://www.irb-cisr.gc.ca/en/statistics/appeals/Pages/index.aspx'
IRB_IBC = 'https://www.irb-cisr.gc.ca/en/statistics/Pages/Irregular-border-crosser-statistics.aspx'
CBSA_REMOVALS = 'https://www.cbsa-asfc.gc.ca/agency-agence/reports-rapports/security-securite/removals-renvois-eng.html'
PA_TRANSFERS = ('https://donnees-data.tpsgc-pwgsc.gc.ca/ba1/paiementstransfert-transferpayments/'
                'paiementstransfert-transferpayments.csv')
PA_LANDING = 'https://open.canada.ca/data/en/dataset/2c408900-c540-4a98-994e-06465b15c27a'
INFOBASE_SPENDING = ('https://open.canada.ca/data/dataset/a35cf382-690c-4221-a971-cf0fd189a46f/resource/'
                     '55934650-3380-44d5-82c1-bb68f8cc5abb/download/programs_spending.csv')
INFOBASE_LANDING = 'https://open.canada.ca/data/en/dataset/a35cf382-690c-4221-a971-cf0fd189a46f'

# IRCC's Public Accounts lines that name asylum claimants or the two programs for them.
PA_LINES = re.compile(r'Interim Housing Assistance|asylum|Interim Federal Health', re.I)
# GC InfoBase program codes. The program inventories changed in 2018-19, so the old and new programs are kept apart.
INFOBASE_PROGRAMS = {          # in the order the page lists them: current programs first
    ('CI', 'BGE06'): 'IRCC: Asylum',
    ('IRB', 'BGC01'): 'IRB: Refugee Protection Decisions',
    ('IRB', 'BGC02'): 'IRB: Refugee Appeal Decisions',
    ('CBSA', 'BUG04'): 'CBSA: Removals',
    ('CI', 'LJW00'): 'IRCC: Refugee Protection (program inventory to 2017-18)',
    ('IRB', 'AFU00'): 'IRB: Refugee Protection (program inventory to 2017-18)',
    ('IRB', 'HAC00'): 'IRB: Refugee Appeal (program inventory to 2017-18)',
}

SCHEMA = ["""
CREATE TABLE IF NOT EXISTS imm_asylum (
  source_key   VARCHAR(40)  NOT NULL COMMENT 'ircc_rcmp, irb_volume, irb_rad, irb_ibc, cbsa_removals, pa_transfers, infobase_spending',
  page         VARCHAR(40)  NOT NULL COMMENT 'which published page or file: a year (archived page), current, or file',
  series       VARCHAR(160) NOT NULL,
  dim          VARCHAR(160) NOT NULL DEFAULT '' COMMENT 'province, region, inadmissibility type, ... ('''' = national)',
  grain        VARCHAR(12)  NOT NULL COMMENT 'month, quarter, year, fiscal_year (ref_period = 1 April of the first year)',
  ref_period   DATE         NOT NULL,
  value        DECIMAL(16,2) NULL,
  suppressed   TINYINT      NOT NULL DEFAULT 0 COMMENT '1 = published as -- (a small count the publisher does not show)',
  note         VARCHAR(200) NULL COMMENT 'the period as the publisher words it, when partial',
  first_seen   DATETIME     NOT NULL,
  fetched_at   DATETIME     NOT NULL,
  PRIMARY KEY (source_key, page, series, dim, grain, ref_period),
  KEY k_series (source_key, series, grain, ref_period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
""", """
CREATE TABLE IF NOT EXISTS imm_asylum_revisions (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_key     VARCHAR(40)  NOT NULL,
  page           VARCHAR(40)  NOT NULL,
  series         VARCHAR(160) NOT NULL,
  dim            VARCHAR(160) NOT NULL,
  grain          VARCHAR(12)  NOT NULL,
  ref_period     DATE         NOT NULL,
  old_value      DECIMAL(16,2) NULL,
  new_value      DECIMAL(16,2) NULL,
  old_suppressed TINYINT      NOT NULL,
  new_suppressed TINYINT      NOT NULL,
  detected_at    DATETIME     NOT NULL,
  KEY k_src (source_key, series, ref_period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
"""]

MONTHS = {m: i for i, m in enumerate(['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], 1)}
FULL_MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october',
               'november', 'december']


class LayoutError(ValueError):
    """A page no longer has the table this loader was written for."""


def _now():
    return datetime.now(timezone.utc).replace(tzinfo=None, microsecond=0)


# ── HTML tables ─────────────────────────────────────────────────────────────

class _Tables(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.tables, self._stack, self._cell, self._cap = [], [], None, False

    def handle_starttag(self, tag, attrs):
        if tag == 'table':
            self._stack.append({'caption': '', 'rows': []})
        elif not self._stack:
            return
        elif tag == 'caption':
            self._cap = True
        elif tag == 'tr':
            self._stack[-1]['rows'].append([])
        elif tag in ('td', 'th'):
            self._cell = ''
        elif tag == 'br' and self._cell is not None:
            self._cell += ' '

    def handle_endtag(self, tag):
        if tag == 'table' and self._stack:
            self.tables.append(self._stack.pop())
        elif tag == 'caption':
            self._cap = False
        elif tag in ('td', 'th') and self._cell is not None and self._stack:
            rows = self._stack[-1]['rows']
            if not rows:
                rows.append([])
            rows[-1].append(_clean(self._cell))
            self._cell = None

    def handle_data(self, data):
        if self._cap and self._stack:
            self._stack[-1]['caption'] += data
        elif self._cell is not None:
            self._cell += data


def _clean(s: str) -> str:
    return ' '.join(html_mod.unescape(s).replace('​', '').replace('\xa0', ' ').split())


def tables(page: bytes) -> list[dict]:
    p = _Tables()
    p.feed(page.decode('utf-8', 'replace'))
    for t in p.tables:
        t['caption'] = _clean(t['caption'])
    return p.tables


def _find(tbls, pattern, n=None):
    found = [t for t in tbls if re.search(pattern, t['caption'], re.I)]
    if not found or (n is not None and len(found) != n):
        raise LayoutError(f'no table captioned {pattern!r} (captions: {[t["caption"][:60] for t in tbls]})')
    return found


def _num(cell: str):
    """(value, suppressed) or None when the cell is not a figure ('n/a', a footnote, a percentage)."""
    c = re.sub(r'\s', '', cell).replace(',', '')
    if c in ('--', '-', '–'):
        return None, 1
    if re.fullmatch(r'-?\d+(\.\d+)?', c):
        return float(c), 0
    return None


def _label(cell: str) -> str:
    """Row label without the canada.ca footnote markers ('OthersTablenote 2', 'February to March 2017Footnote 1')."""
    return re.sub(r'\s*(Table ?note|Footnote|Note)\s*\d*$', '', cell, flags=re.I).strip()


def _month(cell: str) -> int:
    m = MONTHS.get(cell.strip()[:3].lower())
    if not m:
        raise LayoutError(f'month header {cell!r}')
    return m


# ── parsers: bytes -> rows (source_key, page, series, dim, grain, ref_period, value, suppressed, note) ──

def parse_rcmp_year(page: bytes, year: int) -> list[tuple]:
    t = _find(tables(page), r'RCMP Interceptions', 1)[0]
    head, rows = t['rows'][0], t['rows'][1:]
    if not head or not head[0].lower().startswith('province') or head[-1].lower() != 'total':
        raise LayoutError(f'RCMP {year}: header {head}')
    months = [_month(h) for h in head[1:-1]]
    out = []
    for r in rows:
        if len(r) != len(head):
            continue
        dim = 'Total' if r[0].lower().startswith('total') else r[0]
        for m, cell in zip(months, r[1:-1]):
            v = _num(cell)
            if v is not None:
                out.append(('ircc_rcmp', str(year), 'interceptions', dim, 'month', date(year, m, 1), v[0], v[1], None))
        v = _num(r[-1])
        if v is not None:
            out.append(('ircc_rcmp', str(year), 'interceptions', dim, 'year', date(year, 1, 1), v[0], v[1],
                        None if len(months) == 12 else f'January to {FULL_MONTHS[months[-1] - 1].title()} {year}'))
    if not any(o[3] == 'Total' for o in out):
        raise LayoutError(f'RCMP {year}: no Total - RCMP row')
    return out


def parse_rcmp_current(page: bytes) -> list[tuple]:
    t = _find(tables(page), r'apprehended between ports of entry', 1)[0]
    head, rows = t['rows'][0], t['rows'][1:]
    if head[0].lower() != 'month' or not head[-1].lower().startswith('total'):
        raise LayoutError(f'RCMP current: header {head}')
    dims = ['Total' if h.lower().startswith('total') else h for h in head[1:]]
    out = []
    for r in rows:
        m = re.fullmatch(r'([A-Za-z]{3})[a-z]*-(\d{4})', r[0]) if r else None
        if not m or len(r) != len(head):
            continue
        ref = date(int(m.group(2)), _month(m.group(1)), 1)
        for dim, cell in zip(dims, r[1:]):
            v = _num(cell)
            if v is not None:
                out.append(('ircc_rcmp', 'current', 'interceptions', dim, 'month', ref, v[0], v[1], None))
    if len(out) < 12 * 3:
        raise LayoutError(f'RCMP current: only {len(out)} cells')
    return out


def parse_irb_volume(page: bytes) -> list[tuple]:
    tbls = tables(page)
    out = []
    for pat, prefix, cols in ((r'Refugee protection claims by month', 'rpd', ('intake', 'finalized', 'pending')),
                              (r'Refugee appeals by month', 'rad', ('filed', 'finalized', 'pending'))):
        t = _find(tbls, pat, 1)[0]
        head = [h.lower() for h in t['rows'][0]]
        if head[:2] != ['year', 'month'] or len(head) != 5 or 'pending' not in head[4]:
            raise LayoutError(f'IRB volume {prefix}: header {head}')
        year = None
        for r in t['rows'][1:]:
            if len(r) == 5:
                year, r = int(r[0]), r[1:]
            if len(r) != 4 or year is None or r[0].lower() not in FULL_MONTHS:
                continue
            ref = date(year, FULL_MONTHS.index(r[0].lower()) + 1, 1)
            for col, cell in zip(cols, r[1:]):
                v = _num(cell)
                if v is not None:
                    out.append(('irb_volume', 'current', f'{prefix}_{col}', '', 'month', ref, v[0], v[1], None))
    return out


RAD_COLS = ('filed', 'dismissed_no_jurisdiction', 'dismissed_not_perfected', 'dismissed_withdrawn_abandoned_other',
            'dismissed_confirmed_rpd', 'allowed_referred_back', 'allowed_substituted', 'finalized', 'pending')
RAD_WORDS = ('jurisdiction', 'perfected', 'withdrawn', 'confirmed', 'referred back', 'substituted')


def parse_irb_rad(page: bytes) -> list[tuple]:
    out = []
    for t in _find(tables(page), r'^Appeals by Region'):
        cap = t['caption']
        m = re.search(r'(\d{4})\s*$', cap)
        if not m:
            raise LayoutError(f'RAD caption {cap!r}')
        year = int(m.group(1))
        partial = re.search(r'January to (\w+) \d{4}', cap)
        note = None if not partial or partial.group(1).lower() == 'december' else partial.group(0)
        sub = ' '.join(t['rows'][1]).lower() if len(t['rows']) > 1 else ''
        if not all(w in sub for w in RAD_WORDS) or 'filed' not in ' '.join(t['rows'][0]).lower():
            raise LayoutError(f'RAD {year}: header {t["rows"][:2]}')
        for r in t['rows'][2:]:
            if len(r) != 10:
                continue
            dim = '' if r[0].lower() == 'national' else r[0]
            for col, cell in zip(RAD_COLS, r[1:]):
                v = _num(cell)
                if v is not None:
                    out.append(('irb_rad', 'current', col, dim, 'year', date(year, 1, 1), v[0], v[1], note))
    if len({o[5] for o in out}) < 10:
        raise LayoutError(f'RAD: only {len({o[5] for o in out})} years')
    return out


IBC_COLS = ('intake', 'accepted', 'rejected', 'abandoned', 'withdrawn_other', 'finalized', 'pending')


def parse_irb_ibc(page: bytes) -> list[tuple]:
    t = _find(tables(page), r'refugee claims made by Irregular Border Crossers', 1)[0]
    words = ' '.join(t['rows'][0] + t['rows'][1]).lower()
    for w in ('intake', 'accepted', 'rejected', 'abandoned', 'withdrawn', 'finalized', 'pending'):
        if w not in words:
            raise LayoutError(f'IBC header lacks {w!r}: {t["rows"][:2]}')
    out = []
    for r in t['rows'][2:]:
        label = _label(r[0]) if r else ''
        m = re.fullmatch(r'(\w+) to (\w+) (\d{4})', label)
        if not m or len(r) != 8:
            continue
        first, last = FULL_MONTHS.index(m.group(1).lower()) + 1, FULL_MONTHS.index(m.group(2).lower()) + 1
        ref = date(int(m.group(3)), (first - 1) // 3 * 3 + 1, 1)
        note = label if last - first != 2 else None
        for col, cell in zip(IBC_COLS, r[1:]):
            v = _num(cell)
            if v is not None:
                out.append(('irb_ibc', 'current', col, '', 'quarter', ref, v[0], v[1], note))
    if len({o[5] for o in out}) < 20:
        raise LayoutError(f'IBC: only {len({o[5] for o in out})} quarters')
    return out


def parse_cbsa_removals(page: bytes) -> list[tuple]:
    tbls = tables(page)
    out = []
    for num, series in (('1', 'by_region'), ('2', 'by_inadmissibility')):
        for t in _find(tbls, rf'^Table {num}\.[12]\b'):
            head = t['rows'][0]
            monthly = re.search(r'calendar year (\d{4}): monthly', t['caption'], re.I)
            if monthly:
                year = int(monthly.group(1))
                cols = [(date(year, _month(h), 1), 'month') if h[:3].lower() in MONTHS else None for h in head[1:]]
            else:
                if not re.search(r'calendar year: \d{4} to \d{4}', t['caption'], re.I):
                    raise LayoutError(f'CBSA caption {t["caption"]!r}')
                cols = [(date(int(h), 1, 1), 'year') if re.fullmatch(r'\d{4}', h) else None for h in head[1:]]
            if sum(1 for c in cols if c) < 3:
                raise LayoutError(f'CBSA {t["caption"]!r}: header {head}')
            for r in t['rows'][1:]:
                if len(r) != len(head):
                    continue
                dim = _label(r[0])
                dim = 'Grand total' if dim.lower() == 'grand total' else dim
                for col, cell in zip(cols, r[1:]):
                    v = _num(cell) if col else None
                    if v is not None:
                        out.append(('cbsa_removals', 'current', series, dim, col[1], col[0], v[0], v[1], None))
    return out


def parse_pa_transfers(data: bytes) -> list[tuple]:
    rd = csv.DictReader(io.StringIO(data.decode('utf-8-sig')))
    # The file's column names are shifted from their contents: 'Pymt-desc' holds the kind of payment (Grant,
    # Contribution, Other Transfer Payment) and 'Xfr-pymt' the payment's description (checked 2026-12-05 against the
    # printed Public Accounts: FY 2019-20 IHAP grant 342,520,000).
    need = ('Fscl-yr_Ex-fin', 'Dept-name_Nom-min_eng', 'Pymt-desc_Desc-paimt_eng', 'Xfr-pymt_Paimt-trnsf_eng',
            'Net-exp-curr-yr_Dep-nettes-ex-en-cours')
    missing = [c for c in need if c not in (rd.fieldnames or [])]
    if missing:
        raise LayoutError(f'Public Accounts transfer payments: missing columns {missing}')
    out, years = [], set()
    for r in rd:
        fy = r['Fscl-yr_Ex-fin'].strip()
        years.add(fy)
        if r['Dept-name_Nom-min_eng'].strip() != 'Department of Citizenship and Immigration':
            continue
        desc = r['Xfr-pymt_Paimt-trnsf_eng'].strip()
        if not PA_LINES.search(desc):
            continue
        y = int(fy[:4])
        v = _num(r['Net-exp-curr-yr_Dep-nettes-ex-en-cours'])
        kind = r['Pymt-desc_Desc-paimt_eng'].strip()
        if v is not None:
            out.append(('pa_transfers', 'file', desc, kind, 'fiscal_year', date(y, 4, 1), v[0], v[1], fy))
    if len(years) < 5:
        raise LayoutError(f'Public Accounts transfer payments: only {len(years)} fiscal years')
    return out


def parse_infobase_spending(data: bytes) -> list[tuple]:
    rd = csv.DictReader(io.StringIO(data.decode('utf-8-sig')))
    if not {'year', 'dept_code', 'program_code', 'expenditure'} <= set(rd.fieldnames or []):
        raise LayoutError(f'GC InfoBase programs_spending: columns {rd.fieldnames}')
    out = []
    for r in rd:
        name = INFOBASE_PROGRAMS.get((r['dept_code'], r['program_code']))
        if not name or not r['expenditure'].strip():
            continue
        y = int(r['year'])
        v = _num(r['expenditure'])
        if v is not None:
            out.append(('infobase_spending', 'file', name, f"{r['dept_code']} {r['program_code']}", 'fiscal_year',
                        date(y, 4, 1), v[0], v[1], f'{y}-{(y + 1) % 100:02d}'))
    if len({o[2] for o in out}) < 4:
        raise LayoutError(f'GC InfoBase: found only {sorted({o[2] for o in out})}')
    return out


# ── load ────────────────────────────────────────────────────────────────────

def _archive(raw_dir: Path | None, key: str, page: str, url: str, data: bytes) -> bool:
    """Keep the exact bytes of each changed download (gzip). True when these bytes are new."""
    if raw_dir is None:
        return True
    sha = hashlib.sha256(data).hexdigest()
    d = raw_dir / f'asylum_{key}'
    d.mkdir(parents=True, exist_ok=True)
    ext = Path(url.split('?')[0]).suffix or '.html'
    if any(d.glob(f'*-{page}-{sha[:12]}{ext}.gz')):
        return False
    p = d / f'{_now():%Y%m%dT%H%M%SZ}-{page}-{sha[:12]}{ext}.gz'
    tmp = p.with_suffix(p.suffix + '.tmp')
    with gzip.open(tmp, 'wb', compresslevel=6) as f:
        f.write(data)
    tmp.replace(p)
    return True


def _apply(cur, rows: list[tuple]) -> dict:
    """Insert new rows, update changed ones (logging the old value). Rows missing from this download are kept."""
    if not rows:
        return {'rows': 0, 'inserted': 0, 'revised': 0}
    seen = {}
    for r in rows:
        k = r[:6]
        if k in seen and seen[k][6:8] != r[6:8]:
            raise LayoutError(f'two values for {k}: {seen[k][6]} and {r[6]}')
        seen[k] = r
    key, page = rows[0][0], {r[1] for r in rows}
    ph = ','.join(['%s'] * len(page))
    cur.execute(f'SELECT source_key, page, series, dim, grain, ref_period, value, suppressed FROM imm_asylum '
                f'WHERE source_key = %s AND page IN ({ph})', (key, *page))
    have = {tuple(r[:6]): (None if r[6] is None else float(r[6]), int(r[7])) for r in cur.fetchall()}
    now, ins, upd, rev = _now(), [], [], []
    for k, r in seen.items():
        old = have.get(k)
        new = (None if r[6] is None else round(float(r[6]), 2), int(r[7]))
        if old is None:
            ins.append(r + (now, now))
        elif old != new:
            upd.append((new[0], new[1], r[8], now) + k)
            rev.append(k + (old[0], new[0], old[1], new[1], now))
    if ins:
        cur.executemany('INSERT INTO imm_asylum (source_key, page, series, dim, grain, ref_period, value, suppressed, note, '
                        'first_seen, fetched_at) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)', ins)
    if upd:
        cur.executemany('UPDATE imm_asylum SET value=%s, suppressed=%s, note=%s, fetched_at=%s WHERE source_key=%s AND '
                        'page=%s AND series=%s AND dim=%s AND grain=%s AND ref_period=%s', upd)
        cur.executemany('INSERT INTO imm_asylum_revisions (source_key, page, series, dim, grain, ref_period, old_value, '
                        'new_value, old_suppressed, new_suppressed, detected_at) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)', rev)
    # Unchanged rows: record that this run saw them.
    cur.execute(f'UPDATE imm_asylum SET fetched_at = %s WHERE source_key = %s AND page IN ({ph})', (now, key, *page))
    return {'rows': len(seen), 'inserted': len(ins), 'revised': len(upd)}


def ensure_tables(cur):
    for name, ddl in zip(('imm_asylum', 'imm_asylum_revisions'), SCHEMA):
        cur.execute('SHOW TABLES LIKE %s', (name,))
        if not cur.fetchone():
            cur.execute(ddl)          # needs CREATE; on the loader host the tables are made by root (see README)


def jobs(ua: str):
    """(source_key, page, url, parser). The archived IRCC year pages never change; they are cheap to re-check."""
    out = [('ircc_rcmp', str(y), IRCC_YEAR.format(y), lambda b, y=y: parse_rcmp_year(b, y)) for y in IRCC_YEARS]
    out += [('ircc_rcmp', 'current', IRCC_CURRENT, parse_rcmp_current),
            ('irb_volume', 'current', IRB_VOLUME, parse_irb_volume),
            ('irb_rad', 'current', IRB_RAD, parse_irb_rad),
            ('irb_ibc', 'current', IRB_IBC, parse_irb_ibc),
            ('cbsa_removals', 'current', CBSA_REMOVALS, parse_cbsa_removals),
            ('pa_transfers', 'file', PA_TRANSFERS, parse_pa_transfers),
            ('infobase_spending', 'file', INFOBASE_SPENDING, parse_infobase_spending)]
    return out


def load(conn, ua: str, raw_dir: Path | None = None) -> dict:
    """Fetch and apply every source; each is committed on its own, and one failing does not stop the others."""
    with conn.cursor() as cur:
        ensure_tables(cur)
    conn.commit()
    done, failed = {}, {}
    for key, page, url, parse in jobs(ua):
        try:
            data = get(url, ua, timeout=180)
            rows = parse(data)
            with conn.cursor() as cur:
                stats = _apply(cur, rows)
            _archive(raw_dir, key, page, url, data)
            conn.commit()
            done[f'{key}:{page}'] = stats
        except Exception as e:  # noqa: BLE001 -- reported; the caller exits non-zero
            conn.rollback()
            failed[f'{key}:{page}'] = repr(e)[:300]
    return {'loaded': done, 'failed': failed}
