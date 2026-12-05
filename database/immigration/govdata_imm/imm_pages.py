"""Immigration pages (grantconts.imm_report): one JSON payload per page of the site's Immigration area.

  overview        permanent residents per year (Statistics Canada, 1946 on), by category (IRCC, 2015 on), top source
                  countries in the latest complete year against 10, 20 and 30 years earlier, headline figures from
                  the other pages
  pr_countries    permanent residents by country and year, 1964 on (the series the country pages use), decade leaders
  temporary       study and work permits (TFWP, IMP, humanitarian): monthly and per year since 2015, holders on
                  31 December since 2000, by country
  refugee_claims  Immigration and Refugee Board, Refugee Protection Division, 2013 to the current year
  express_entry   every Express Entry round of invitations, and the pool's CRS distribution
  law_parliament  immigration bills (tagged by title), their recorded House votes by caucus, and the amendment history
                  of the immigration acts and regulations (Justice Laws)
  jobs            employment by immigrant status and age (Labour Force Survey, Statistics Canada 14-10-0471-01, 2006
                  on): trends, and each group's change split into population and employment-rate effects

Like report.py, everything a page shows is computed here from the loaded tables, so the site only formats numbers,
and each payload says which source and which date it rests on. Built by `run.py imm-pages`, and after every load
that changes the inputs (refresh, parl, countries / report).
"""

import json
import re
from collections import defaultdict
from datetime import date, datetime, timezone

from . import report

KEYS = ('overview', 'pr_countries', 'temporary', 'refugee_claims', 'express_entry', 'law_parliament', 'jobs')

NATIONAL = report.NATIONAL
PROGRAMS = {'study': 'Study permits', 'tfwp': 'Temporary Foreign Worker Program', 'imp': 'International Mobility Program',
            'hc': 'Humanitarian and compassionate work permits'}
FLOW_SRC = {'study': 'ircc_tr_study_citz', 'tfwp': 'ircc_tr_tfwp_citz', 'imp': 'ircc_tr_imp_citz', 'hc': 'ircc_tr_hc_citz'}
STOCK_SRC = {'study': 'ircc_tr_study_yearend', 'tfwp': 'ircc_tr_tfwp_yearend', 'imp': 'ircc_tr_imp_yearend'}
# IRCC's study-permit year-end file prints a "Total unique persons" line (people holding more than one permit in the
# year counted once); the loader stored it as a pseudo-country. It is the national figure, never a country.
UNIQUE_TOTAL_RAW = 'Total unique persons'

PAGE_SOURCES = {
    'overview': ['statcan_17100040', 'ircc_pr_citz', 'ircc_pr_pt_immcat', 'ircc_pr_citz_1980_2015', 'mp22_1966_1979'],
    'pr_countries': ['mp22_1966_1979', 'statcan_17100040', 'ircc_pr_citz_1980_2015', 'ircc_pr_citz'],
    'temporary': ['ircc_tr_study_citz', 'ircc_tr_tfwp_citz', 'ircc_tr_imp_citz', 'ircc_tr_hc_citz', 'ircc_tr_study_yearend',
                  'ircc_tr_tfwp_yearend', 'ircc_tr_imp_yearend'],
}
IRB_URL = 'https://www.irb-cisr.gc.ca/en/statistics/protection/Pages/index.aspx'
EE_URL = ('https://www.canada.ca/en/immigration-refugees-citizenship/corporate/mandate/policies-operational-instructions-'
          'agreements/ministerial-instructions/express-entry-rounds.html')

# Express Entry: IRCC's round names, grouped for the chart. The name itself is always shown as published.
EE_TYPES = [
    ('All programs', re.compile(r'^(No Program Specified|General)$', re.I)),
    ('Provincial Nominee Program', re.compile(r'^Provincial Nominee', re.I)),
    ('Canadian Experience Class', re.compile(r'^Canadian Experience', re.I)),
    ('French-language proficiency', re.compile(r'French', re.I)),
    ('Federal Skilled Worker or Trades', re.compile(r'^Federal Skilled (Worker|Trades)', re.I)),
]
EE_OTHER = 'Occupations and other categories'
# The pool distribution IRCC publishes with each round (fields dd1..dd18 of its rounds file). dd3 = dd4..dd8 and
# dd9 = dd10..dd14 are subtotals; dd18 is the total (checked: the fine bands add up to it).
EE_BANDS = [('dd17', '0–300'), ('dd16', '301–350'), ('dd15', '351–400'), ('dd14', '401–410'), ('dd13', '411–420'),
            ('dd12', '421–430'), ('dd11', '431–440'), ('dd10', '441–450'), ('dd8', '451–460'), ('dd7', '461–470'),
            ('dd6', '471–480'), ('dd5', '481–490'), ('dd4', '491–500'), ('dd2', '501–600'), ('dd1', '601–1200')]

# Justice Laws instruments: short labels for the charts (the full title is shown in the table).
LAW_SHORT = {'I-2.5': 'IRPA', 'C-29': 'Citizenship Act', 'SOR-2002-227': 'IRP Regulations', 'SOR-93-246': 'Citizenship Regulations',
             'SOR-2015-124': 'Citizenship Regulations, No. 2', 'SOR-2012-256': 'RPD Rules', 'SOR-93-22': 'Federal Courts IRP Rules'}
MIN_DECIDED = 20             # an acceptance rate is shown only when at least this many claims were decided on the merits


def _now():
    return datetime.now(timezone.utc).replace(tzinfo=None, microsecond=0)


def _d(v):
    return None if v is None else (v.isoformat()[:10] if hasattr(v, 'isoformat') else str(v)[:10])


def _pct(a, b, nd=1):
    return round(100 * a / b, nd) if b else None


# ── shared reads ────────────────────────────────────────────────────────────

def sources(cur, keys: list) -> list:
    """[[title, publisher, landing url, date, 'published' | 'retrieved']] for the given source keys: the publisher's
    own modified date when it gives one, else the date the file was downloaded."""
    if not keys:
        return []
    ph = ','.join(['%s'] * len(keys))
    cur.execute(f"SELECT s.source_key, s.title, s.publisher, s.landing_url, MAX(e.publisher_modified), MAX(e.retrieved_at) "
                f"FROM imm_sources s LEFT JOIN imm_editions e ON e.source_key = s.source_key AND e.status = 'loaded' "
                f"WHERE s.source_key IN ({ph}) GROUP BY 1, 2, 3, 4", keys)
    got = {r[0]: [r[1], r[2], r[3], (r[4] or '')[:10] or _d(r[5]), 'published' if r[4] else 'retrieved'] for r in cur.fetchall()}
    return [got[k] for k in keys if k in got]


def latest_month(cur, key: str) -> date | None:
    cur.execute('SELECT MAX(ref_period) FROM imm_fact WHERE source_key = %s', (key,))
    return cur.fetchone()[0]


def complete_years(cur, key: str) -> set:
    cur.execute('SELECT YEAR(ref_period), COUNT(DISTINCT MONTH(ref_period)) FROM imm_fact WHERE source_key = %s GROUP BY 1', (key,))
    return {y for y, m in cur.fetchall() if m == 12}


def statcan_immigrants(cur) -> tuple[list, str | None]:
    """Calendar-year immigrants to Canada (sum of the four quarters), complete years only; and the latest quarter."""
    cur.execute("SELECT YEAR(ref_period), SUM(value), COUNT(*), MAX(ref_period) FROM imm_fact WHERE source_key='statcan_17100040' "
                "AND population='immigrants' AND province IS NULL GROUP BY 1 ORDER BY 1")
    rows, last_q = [], None
    for y, v, n, mx in cur.fetchall():
        last_q = mx
        if n == 4:
            rows.append([y, int(v)])
    q = f'{last_q.year}-Q{(last_q.month - 1) // 3 + 1}' if last_q else None
    return rows, q


def ytd(cur, key: str, extra: str = '') -> dict | None:
    """The months published so far in the newest year, and the same months a year earlier (national sum)."""
    last = latest_month(cur, key)
    if not last or last.month == 12:
        return None
    cur.execute(f"SELECT YEAR(ref_period), SUM(value) FROM imm_fact WHERE source_key=%s {extra} AND YEAR(ref_period) IN (%s, %s) "
                f"AND MONTH(ref_period) <= %s GROUP BY 1", (key, last.year, last.year - 1, last.month))
    got = {y: int(v or 0) for y, v in cur.fetchall()}
    cur_v, prev = got.get(last.year), got.get(last.year - 1)
    return {'year': last.year, 'months': last.month, 'value': cur_v, 'prev': prev,
            'change_pct': _pct((cur_v or 0) - (prev or 0), prev) if prev else None}


# ── permanent residents ─────────────────────────────────────────────────────

def pr_data(cur, C: dict) -> dict:
    """The per-country series the country pages use (report.immigration), the national totals, and rankings."""
    ids = set(C)
    value, basis, total, by_basis, last_full = report.immigration(cur, ids)
    years = list(range(1964, last_full + 1))
    _cells, check, _rows = report.mp22_cells(cur)
    nat, last_q = statcan_immigrants(cur)
    nat_map = dict(nat)
    ranks = {}
    for y in years:
        order = sorted(((cid, s[y]) for cid, s in value.items() if s.get(y)), key=lambda t: -t[1])
        ranks[y] = {cid: i + 1 for i, (cid, _) in enumerate(order)}
    return {'value': value, 'basis': basis, 'total': total, 'last_full': last_full, 'years': years, 'check': check,
            'national': nat, 'national_map': nat_map, 'last_quarter': last_q, 'ranks': ranks, 'by_basis': by_basis}


def _crow(C, cid):
    c = C[cid]
    return [c['slug'], c['name']]


def top_countries(C: dict, pr: dict, year: int, n: int = 15, back=(10, 20, 30)) -> list:
    """[[slug, name, value, share of all, rank, [[year, value, rank] for each earlier year]]]"""
    v, ranks, total = pr['value'], pr['ranks'], pr['total']
    out = []
    for cid, r in sorted(ranks.get(year, {}).items(), key=lambda t: t[1])[:n]:
        prev = []
        for b in back:
            yb = year - b
            prev.append([yb, v[cid].get(yb), ranks.get(yb, {}).get(cid)])
        out.append(_crow(C, cid) + [v[cid][year], _pct(v[cid][year], total.get(year), 2), r, prev])
    return out


def decades(C: dict, pr: dict, n: int = 10) -> list:
    out = []
    last = pr['last_full']
    for d0 in range(1960, last + 1, 10):
        a, b = max(d0, 1964), min(d0 + 9, last)
        tot = sum(pr['total'].get(y, 0) for y in range(a, b + 1))
        sums = {cid: sum(s.get(y) or 0 for y in range(a, b + 1)) for cid, s in pr['value'].items()}
        top = sorted(((cid, x) for cid, x in sums.items() if x > 0), key=lambda t: -t[1])[:n]
        out.append({'label': f'{a}–{b}', 'from': a, 'to': b, 'partial': (b - a) < 9, 'total': tot,
                    'top': [_crow(C, cid) + [x, _pct(x, tot, 1)] for cid, x in top]})
    return out


def categories(cur) -> dict:
    """IRCC permanent residents by immigration category (province x category file summed over provinces): the four
    main classes per complete year since 2015, and every published component for the latest complete year."""
    full = complete_years(cur, 'ircc_pr_pt_immcat')
    cur.execute("SELECT YEAR(ref_period), cat_main, cat_group, cat_component, SUM(value) FROM imm_fact "
                "WHERE source_key='ircc_pr_pt_immcat' GROUP BY 1, 2, 3, 4")
    main = defaultdict(lambda: defaultdict(int))
    comp = defaultdict(lambda: defaultdict(int))
    for y, m, g, c, v in cur.fetchall():
        main[m or 'Not stated'][y] += int(v or 0)
        comp[(m or 'Not stated', g or '', c or '')][y] += int(v or 0)
    years = sorted(full)
    last = years[-1] if years else None
    order = sorted(main, key=lambda m: -main[m].get(last, 0))
    yt = ytd(cur, 'ircc_pr_pt_immcat')
    tot_last = sum(main[m].get(last, 0) for m in main)
    comps = []
    for (m, g, c), s in comp.items():
        if s.get(last) or s.get(last - 1 if last else 0):
            comps.append([m, g, c, s.get(last, 0), _pct(s.get(last, 0), tot_last, 1), s.get(last - 1, 0) if last else None,
                          s.get(years[0], 0) if years else None])
    comps.sort(key=lambda r: (order.index(r[0]) if r[0] in order else 99, -r[3]))
    return {'years': years, 'last': last, 'order': order,
            'main': {m: [[y, main[m].get(y, 0)] for y in years] for m in order},
            'main_last': [[m, main[m].get(last, 0), _pct(main[m].get(last, 0), tot_last, 1)] for m in order],
            'total_last': tot_last, 'components': comps, 'first': years[0] if years else None, 'ytd': yt}


def pr_countries_payload(cur, C: dict, pr: dict) -> dict:
    years = pr['years']
    rows = []
    for cid in sorted(pr['value'], key=lambda c: C[c]['name']):
        s = pr['value'][cid]
        if not any(s.get(y) for y in years):
            continue
        c = C[cid]
        rows.append([c['slug'], c['name'], 1 if c['historical'] else 0, [s.get(y) for y in years]])
    sum_c = {y: sum(s.get(y) or 0 for s in pr['value'].values()) for y in years}
    # [year, all permanent residents in the per-country source, sum of the countries with a page, not attributed to
    #  a country (stateless, not stated, regional "n.e.s." lines, small places with no page), basis, StatCan total]
    totals = [[y, pr['total'].get(y), sum_c[y], (pr['total'].get(y) or 0) - sum_c[y], pr['basis'].get(y),
               pr['national_map'].get(y)] for y in years]
    birth_missing = [y for y in range(1964, 1980) if not pr['check'].get((y, 'birth'))]
    unusable = [[y, b, s, t] for (y, b), (s, t) in sorted(pr['check'].items()) if s != t]
    return {'years': years, 'last_full_year': pr['last_full'], 'countries': rows, 'totals': totals,
            'decades': decades(C, pr), 'mp22_birth_missing': birth_missing, 'mp22_unbalanced': unusable,
            'sources': sources(cur, PAGE_SOURCES['pr_countries'])}


# ── temporary residents ─────────────────────────────────────────────────────

def temporary_payload(cur, C: dict) -> dict:
    out = {'programs': PROGRAMS, 'monthly': {}, 'annual': {}, 'ytd': {}, 'holders': {}, 'top_flows': {}, 'top_holders': {}}
    last_full = None
    per_c = defaultdict(dict)
    for k, src in FLOW_SRC.items():
        cur.execute("SELECT DATE_FORMAT(ref_period, '%%Y-%%m'), SUM(value) FROM imm_fact WHERE source_key=%s GROUP BY 1 ORDER BY 1", (src,))
        out['monthly'][k] = [[m, int(v or 0)] for m, v in cur.fetchall()]
        full = complete_years(cur, src)
        cur.execute('SELECT YEAR(ref_period), SUM(value) FROM imm_fact WHERE source_key=%s GROUP BY 1 ORDER BY 1', (src,))
        out['annual'][k] = [[y, int(v or 0)] for y, v in cur.fetchall() if y in full]
        out['ytd'][k] = ytd(cur, src)
        ly = max(full) if full else None
        last_full = max(last_full or 0, ly or 0) or None
        cur.execute('SELECT country_id, SUM(value) FROM imm_fact WHERE source_key=%s AND YEAR(ref_period)=%s GROUP BY 1', (src, ly))
        tot = 0
        for cid, v in cur.fetchall():
            tot += int(v or 0)
            if cid in C and v:                    # SUM of suppressed cells only (1-4 each) is NULL: not shown as 0
                per_c[cid][k] = int(v)
        top = sorted(((cid, d[k]) for cid, d in per_c.items() if d.get(k)), key=lambda t: -t[1])[:15]
        out['top_flows'][k] = {'year': ly, 'total': tot, 'rows': [_crow(C, cid) + [v, _pct(v, tot, 1)] for cid, v in top]}
    out['last_full_year'] = last_full
    out['countries'] = sorted([_crow(C, cid) + [d.get('study'), d.get('tfwp'), d.get('imp'), d.get('hc')]
                               for cid, d in per_c.items()], key=lambda r: -sum(x or 0 for x in r[2:]))
    cur.execute("SELECT country_id FROM imm_fact WHERE source_key='ircc_tr_study_yearend' AND country_raw=%s LIMIT 1", (UNIQUE_TOTAL_RAW,))
    r = cur.fetchone()
    unique_id = r[0] if r else None
    for k, src in STOCK_SRC.items():
        cur.execute('SELECT YEAR(ref_period), country_id, country_raw, SUM(value) FROM imm_fact WHERE source_key=%s GROUP BY 1, 2, 3', (src,))
        by_y = defaultdict(lambda: [None, 0])
        last_rows = defaultdict(dict)
        for y, cid, raw, v in cur.fetchall():
            if raw == UNIQUE_TOTAL_RAW or (unique_id and cid == unique_id):
                by_y[y][0] = int(v or 0)
                continue
            by_y[y][1] += int(v or 0)
            if cid in C:
                last_rows[y][cid] = last_rows[y].get(cid, 0) + int(v or 0)
        out['holders'][k] = [[y, a, b] for y, (a, b) in sorted(by_y.items())]
        ly = max(by_y) if by_y else None
        if ly:
            base = by_y[ly][0] or by_y[ly][1]
            top = sorted(last_rows[ly].items(), key=lambda t: -t[1])[:15]
            out['top_holders'][k] = {'year': ly, 'total': base, 'rows': [_crow(C, cid) + [v, _pct(v, base, 1)] for cid, v in top]}
    out['latest_month'] = _d(latest_month(cur, 'ircc_tr_study_citz'))
    out['sources'] = sources(cur, PAGE_SOURCES['temporary'])
    return out


# ── refugee claims (IRB) ────────────────────────────────────────────────────

IRB_COLS = ('referred', 'accepted', 'rejected', 'abandoned', 'withdrawn', 'finalized', 'pending')


def _rate(acc, rej):
    dec = (acc or 0) + (rej or 0)
    return round(100 * (acc or 0) / dec, 1) if dec >= MIN_DECIDED else None


def refugee_payload(cur, C: dict) -> dict:
    cur.execute('SELECT year, country_raw, country_id, referred, accepted, rejected, abandoned, withdrawn_other, finalized, pending, '
                'period, fetched_at FROM irb_rpd_claims ORDER BY year')
    nat, per, fetched = {}, defaultdict(dict), None
    for y, raw, cid, *vals, period, f in cur.fetchall():
        fetched = max(fetched, f) if fetched else f
        if raw == 'Total':
            nat[y] = (vals, period)
            continue
        key = cid if cid in C else 'raw:' + raw
        prev = per[key].get(y)
        if prev:                                  # two IRB spellings for one country in a year: add them
            vals = [None if a is None and b is None else (a or 0) + (b or 0) for a, b in zip(prev, vals)]
        per[key][y] = vals
    years = sorted(nat)

    def complete(y):
        p = nat[y][1]
        return not p or 'December' in p
    full = [y for y in years if complete(y)]
    national = []
    for y in years:
        v, p = nat[y]
        national.append([y, p, *v, _rate(v[1], v[2]), _pct(v[1] or 0, v[5] or 0, 1), complete(y)])

    def name(key):
        return (C[key]['slug'], C[key]['name']) if not isinstance(key, str) else (None, key[4:])
    periods = []
    if full:
        last = full[-1]
        periods.append({'key': str(last), 'label': str(last), 'years': [last], 'partial': False})
        five = full[-5:]
        periods.append({'key': 'last5', 'label': f'{five[0]}–{five[-1]}', 'years': five, 'partial': False})
        periods.append({'key': 'all', 'label': f'{years[0]}–{years[-1]}', 'years': years, 'partial': years[-1] not in full})
    if years and years[-1] not in full:
        periods.insert(0, {'key': str(years[-1]), 'label': nat[years[-1]][1] or str(years[-1]), 'years': [years[-1]], 'partial': True})
    tables = {}
    for p in periods:
        rows = []
        for key, by_y in per.items():
            got = [by_y[y] for y in p['years'] if y in by_y]
            if not got:
                continue
            sums = [sum(r[i] or 0 for r in got) for i in range(5)]
            blanks = sum(1 for r in got for i in range(5) if r[i] is None)
            # A blank accepted or rejected cell is a count of 1-4 the IRB did not print: the rate is then approximate.
            approx = any(r[i] is None for r in got for i in (1, 2))
            pend = by_y.get(p['years'][-1], [None] * 7)[6]
            if not any(sums) and not pend:
                continue
            slug, nm = name(key)
            rows.append([slug, nm, *sums, pend, _rate(sums[1], sums[2]), approx, blanks])
        rows.sort(key=lambda r: -(r[2] or 0))
        tables[p['key']] = rows
    tot5 = defaultdict(int)
    for key, by_y in per.items():
        for y in full[-5:]:
            tot5[key] += (by_y.get(y) or [0])[0] or 0
    trend = []
    for key, _ in sorted(tot5.items(), key=lambda t: -t[1])[:8]:
        slug, nm = name(key)
        trend.append([slug, nm, [[y, (per[key].get(y) or [None])[0]] for y in years]])
    return {'national': national, 'columns': list(IRB_COLS), 'years': [years[0], years[-1]] if years else None,
            'complete_years': full, 'periods': periods, 'tables': tables, 'trend': trend, 'min_decided': MIN_DECIDED,
            'fetched_at': _d(fetched), 'sources': [['Refugee Protection Division statistics', 'Immigration and Refugee Board of Canada',
                                                    IRB_URL, _d(fetched), 'retrieved']]}


# ── Express Entry ───────────────────────────────────────────────────────────

def _ee_type(name: str) -> str:
    for label, rx in EE_TYPES:
        if rx.search(name or ''):
            return label
    return EE_OTHER


def _num(s):
    try:
        return int(str(s).replace(',', '').strip())
    except (TypeError, ValueError):
        return None


def express_entry_payload(cur) -> dict:
    cur.execute('SELECT draw_number, draw_seq, draw_date, draw_name, invitations, crs_cutoff, instruction_url, raw_json, fetched_at '
                'FROM imm_ee_draws ORDER BY draw_date, draw_seq, draw_number')
    draws, pool_series, latest_pool, fetched = [], {}, None, None
    by_year = defaultdict(lambda: defaultdict(int))
    count_year = defaultdict(int)
    for num, seq, d, name, inv, crs, url, raw, f in cur.fetchall():
        fetched = max(fetched, f) if fetched else f
        t = _ee_type(name)
        draws.append([num, _d(d), name, t, inv, crs])
        by_year[d.year][t] += inv or 0
        count_year[d.year] += 1
        j = json.loads(raw) if isinstance(raw, str) else (raw or {})
        total = _num(j.get('dd18'))
        as_on = j.get('drawDistributionAsOn')
        if total and as_on:
            try:
                as_on_d = datetime.strptime(as_on.strip(), '%B %d, %Y').date()
            except ValueError:
                as_on_d = None
            if as_on_d:
                pool_series[as_on_d] = total
                bands = [[lab, _num(j.get(k))] for k, lab in EE_BANDS]
                if all(b[1] is not None for b in bands) and sum(b[1] for b in bands) == total:
                    latest_pool = {'as_of': _d(as_on_d), 'draw': num, 'total': total, 'bands': bands}
    types = [lab for lab, _ in EE_TYPES[:4]] + [EE_OTHER] + [lab for lab, _ in EE_TYPES[4:]]
    years = sorted(by_year)
    yr = [[y, count_year[y], sum(by_year[y].values()), [by_year[y].get(t, 0) for t in types]] for y in years]
    last = draws[-1] if draws else None
    return {'draws': list(reversed(draws)), 'types': types, 'by_year': yr, 'latest': last, 'pool': latest_pool,
            'pool_series': [[_d(k), v] for k, v in sorted(pool_series.items())],
            'first_date': draws[0][1] if draws else None, 'total_invitations': sum(d[4] or 0 for d in draws),
            'fetched_at': _d(fetched), 'round_url': EE_URL.replace('.html', '/invitations.html?q='),
            'sources': [['Express Entry rounds of invitations', 'Immigration, Refugees and Citizenship Canada', EE_URL, _d(fetched), 'retrieved']]}


# ── law and Parliament ──────────────────────────────────────────────────────

CITE_STATUTE = re.compile(r'^(\d{4}),\s*c\.\s*(\d+)')
CITE_SOR = re.compile(r'^SOR/(\d{4})-(\d+)')


def _amender(citation: str):
    """(kind, label, year, url) of the instrument named in a Justice Laws history note."""
    c = (citation or '').strip()
    m = CITE_STATUTE.match(c)
    if m:
        y, ch = int(m.group(1)), int(m.group(2))
        return 'statute', f'S.C. {y}, c. {ch}', y, (f'https://laws-lois.justice.gc.ca/eng/AnnualStatutes/{y}_{ch}/' if y >= 2001 else None)
    m = CITE_SOR.match(c)
    if m:
        return 'regulation', f'SOR/{m.group(1)}-{m.group(2)}', int(m.group(1)), None
    if c.startswith('R.S.'):
        return 'revised', c.split(', s.')[0].split(', Sch')[0], 1985, None
    m = re.match(r'^(\d{4})(?:-\d{2})*,', c)
    return 'other', c.split(', s.')[0], int(m.group(1)) if m else None, None


def law_payload(cur) -> dict:
    cur.execute("SELECT b.legisinfo_id, b.parliament, b.session, b.number_code, COALESCE(b.short_title_en, b.long_title_en), "
                "b.long_title_en, b.is_government, b.sponsor_name, b.house_1r, b.royal_assent, b.status_en, b.originating_chamber, "
                "t.reasons, t.review_status, b.latest_event_at FROM imm_bill_tags t JOIN parl_bills b USING (legisinfo_id) "
                "WHERE t.review_status <> 'rejected' ORDER BY b.parliament DESC, b.session DESC, b.house_1r DESC")
    bills = []
    for (lid, p, s, num, title, long_title, gov, sponsor, h1, ra, status, chamber, reasons, review, latest) in cur.fetchall():
        bills.append({'id': lid, 'session': f'{p}-{s}', 'number': num, 'title': (title or '')[:300],
                      'long_title': None if (long_title or '') == (title or '') else (long_title or '')[:600],
                      'government': bool(gov), 'sponsor': (sponsor or '').strip() or None,
                      'introduced': _d(h1), 'royal_assent': _d(ra), 'status': status, 'chamber': chamber,
                      'reasons': [r.split(':', 1)[-1] for r in (reasons or '').split(',') if r], 'review': review,
                      'latest': _d(latest) if latest and latest.year > 1900 else None, 'divisions': 0,
                      'legisinfo': f'https://www.parl.ca/legisinfo/en/bill/{p}-{s}/{num.lower()}',
                      'hansard': f'{p}-{s}/{num}'})
    by_id = {b['id']: b for b in bills}
    cur.execute("SELECT d.parliament, d.session, d.division_no, d.held_at, d.subject, d.result, d.yeas, d.nays, d.paired, "
                "d.bill_number, d.legisinfo_id FROM parl_divisions d JOIN imm_bill_tags t ON t.legisinfo_id = d.legisinfo_id "
                "AND t.review_status <> 'rejected' ORDER BY d.held_at DESC")
    divs = []
    keys = []
    for p, s, no, at, subj, res, y, n, paired, bnum, lid in cur.fetchall():
        b = by_id.get(lid)
        if b:
            b['divisions'] += 1
        divs.append({'key': [p, s, no], 'date': _d(at), 'subject': (subj or '')[:400], 'result': res, 'yeas': y, 'nays': n,
                     'paired': paired, 'bill': bnum, 'bill_id': lid, 'title': b['title'] if b else None,
                     'url': f'https://www.ourcommons.ca/Members/en/votes/{p}/{s}/{no}', 'caucus': []})
        keys.append((p, s, no))
    if keys:
        idx = {tuple(d['key']): d for d in divs}
        for i in range(0, len(keys), 200):
            chunk = keys[i:i + 200]
            cond = ' OR '.join(['(parliament=%s AND session=%s AND division_no=%s)'] * len(chunk))
            cur.execute(f'SELECT parliament, session, division_no, caucus, SUM(is_yea), SUM(is_nay), SUM(is_paired) '
                        f'FROM parl_division_votes WHERE {cond} GROUP BY 1, 2, 3, 4', [x for k in chunk for x in k])
            for p, s, no, caucus, yea, nay, pr in cur.fetchall():
                idx[(p, s, no)]['caucus'].append([caucus or 'Not stated', int(yea or 0), int(nay or 0), int(pr or 0)])
        for d in divs:
            d['caucus'].sort(key=lambda r: -(r[1] + r[2]))
    cur.execute('SELECT MIN(held_at), MAX(held_at), COUNT(*) FROM parl_divisions')
    dmin, dmax, dn = cur.fetchone()
    cur.execute('SELECT MIN(house_1r), MAX(fetched_at) FROM parl_bills')
    bmin, bfetched = cur.fetchone()

    cur.execute('SELECT unique_id, kind, title, official_number, current_to, last_amended, xml_url, fetched_at FROM law_instruments ORDER BY kind, title')
    laws, fetched = [], None
    for uid, kind, title, num, cur_to, last_am, xml, f in cur.fetchall():
        fetched = max(fetched, f) if fetched else f
        laws.append({'id': uid, 'kind': kind, 'title': title, 'number': num, 'current_to': _d(cur_to), 'last_amended': _d(last_am),
                     'url': f"https://laws-lois.justice.gc.ca/eng/{'acts' if kind == 'act' else 'regulations'}/{uid}/",
                     'short': LAW_SHORT.get(uid), 'provisions': 0, 'notes': 0, 'amenders': []})
    lidx = {l['id']: l for l in laws}
    cur.execute('SELECT unique_id, provision, citation FROM law_amendments')
    per_law = defaultdict(lambda: defaultdict(set))
    provisions = defaultdict(set)
    for uid, prov, cit in cur.fetchall():
        kind, label, y, url = _amender(cit)
        per_law[uid][(kind, label, y, url)].add(prov or '')
        provisions[uid].add(prov or '')
        if uid in lidx:
            lidx[uid]['notes'] += 1
    by_year = defaultdict(lambda: defaultdict(int))
    for uid, am in per_law.items():
        if uid not in lidx:
            continue
        lidx[uid]['provisions'] = len(provisions[uid])
        rows = sorted(([k[1], k[0], k[2], len(p), k[3]] for k, p in am.items()), key=lambda r: (-(r[2] or 0), r[0]))
        lidx[uid]['amenders'] = rows
        for label, kind, y, n, _ in rows:
            if y and kind in ('statute', 'regulation'):
                by_year[y][uid] += n
    chart_laws = [l['id'] for l in sorted(laws, key=lambda l: -l['notes']) if l['notes']][:5]
    years = sorted(by_year)
    return {'bills': bills, 'divisions': divs, 'laws': laws,
            'amend_years': [[y, [by_year[y].get(u, 0) for u in chart_laws]] for y in years],
            'amend_laws': [[u, lidx[u]['short'] or lidx[u]['title']] for u in chart_laws],
            'coverage': {'bills_from': _d(bmin), 'divisions_from': _d(dmin), 'divisions_to': _d(dmax), 'divisions_all': dn,
                         'laws_current_to': max((l['current_to'] for l in laws if l['current_to']), default=None)},
            'fetched_at': _d(max(x for x in (fetched, bfetched) if x) if (fetched or bfetched) else None),
            'sources': [['LEGISinfo', 'Library of Parliament', 'https://www.parl.ca/legisinfo/', _d(bfetched), 'retrieved'],
                        ['Votes (recorded divisions)', 'House of Commons', 'https://www.ourcommons.ca/Members/en/votes/', _d(bfetched), 'retrieved'],
                        ['Justice Laws Website (consolidated acts and regulations, XML)', 'Department of Justice Canada',
                         'https://laws-lois.justice.gc.ca/', _d(fetched), 'retrieved']]}


# ── overview ────────────────────────────────────────────────────────────────

def overview_payload(cur, C: dict, pr: dict, temp: dict, refugee: dict, ee: dict, law: dict) -> dict:
    last = pr['last_full']
    nat = [r for r in pr['national'] if r[0] <= last]
    cats = categories(cur)
    peak = max(nat, key=lambda r: r[1]) if nat else None
    temp_head = {k: {'year': v['year'], 'value': v['total']} for k, v in temp['top_flows'].items()}
    hold_head = {k: (v[-1] if v else None) for k, v in temp['holders'].items()}
    full_irb = [r for r in refugee['national'] if r[-1]]
    irb_last = full_irb[-1] if full_irb else None
    irb_now = refugee['national'][-1] if refugee['national'] and not refugee['national'][-1][-1] else None
    return {
        'last_full_year': last, 'national': nat, 'national_last_quarter': pr['last_quarter'],
        'national_last': nat[-1] if nat else None, 'national_prev': nat[-2] if len(nat) > 1 else None,
        'national_change_pct': _pct(nat[-1][1] - nat[-2][1], nat[-2][1]) if len(nat) > 1 else None,
        'national_peak': peak, 'per_country_from': 1964,
        'country_total': [[y, pr['total'].get(y)] for y in pr['years']],
        'ytd': ytd(cur, 'ircc_pr_citz'), 'latest_month': _d(latest_month(cur, 'ircc_pr_citz')),
        'categories': cats,
        'top': top_countries(C, pr, last), 'top_back': [last - 10, last - 20, last - 30],
        'temporary': {'flows': temp_head, 'holders': hold_head, 'ytd': temp['ytd'], 'last_full_year': temp['last_full_year']},
        'refugee': {'last': irb_last, 'current': irb_now, 'columns': ['year', 'period'] + list(IRB_COLS) + ['rate_merits', 'rate_finalized', 'complete']},
        'express_entry': {'latest': ee['latest'], 'total': ee['total_invitations'], 'first_date': ee['first_date'],
                          'rounds': len(ee['draws']),
                          'year': ee['by_year'][-1] if ee['by_year'] else None},
        'law': {'bills': len(law['bills']), 'with_royal_assent': sum(1 for b in law['bills'] if b['royal_assent']),
                'divisions': len(law['divisions'])},
        'sources': sources(cur, PAGE_SOURCES['overview']),
    }


# ── jobs (Labour Force Survey by immigrant status) ───────────────────────────

def jobs_payload(cur) -> dict:
    """Employment by immigrant status (Statistics Canada 14-10-0471-01, three-month moving averages, unadjusted).

    Groups: born in Canada, landed immigrants, the derived remainder (total minus the two; the table has no category
    for non-permanent residents, and the remainder is mostly them), and the total. For windows ending in the latest
    month (1, 3, 5 and 10 years back, same calendar month, so seasonality cancels), each group's change in employment
    is split into:
      population effect = employment rate at the start x change in population (jobs if the rate had stayed the same)
      rate effect       = change in employment rate x population at the end
    which add up exactly to the change in employment. Thousands of people; rates in percent.
    """
    from . import lfs
    cur.execute("SHOW TABLES LIKE 'imm_lfs'")
    if not cur.fetchone():
        return {'available': False}
    cur.execute("SELECT ref_month, status, characteristic, age, value FROM imm_lfs WHERE geo = 'Canada' "
                "AND status IN ('Total population', 'Landed immigrants', 'Born in Canada') "
                "AND characteristic IN ('Population', 'Employment') ORDER BY ref_month")
    raw = defaultdict(dict)
    for month, status, ch, age, v in cur.fetchall():
        raw[(status, ch, age)][month.isoformat()[:7]] = None if v is None else float(v)
    if not raw:
        return {'available': False}
    months = sorted(raw[('Total population', 'Employment', '15 years and over')])
    ages = list(lfs.AGES)
    names = {'born': 'Born in Canada', 'landed': 'Landed immigrants', 'total': 'Total population'}

    def val(group, ch, age, m):
        if group == 'remainder':
            parts = [val(g, ch, age, m) for g in ('total', 'landed', 'born')]
            return None if None in parts else round(parts[0] - parts[1] - parts[2], 1)
        return raw[(names[group], ch, age)].get(m)

    groups = ['born', 'landed', 'remainder', 'total']
    series = {g: {a: {'employment': [], 'population': [], 'rate': []} for a in ages} for g in groups}
    for m in months:
        for g in groups:
            for a in ages:
                e, p = val(g, 'Employment', a, m), val(g, 'Population', a, m)
                s_ = series[g][a]
                s_['employment'].append(e)
                s_['population'].append(p)
                s_['rate'].append(round(100 * e / p, 1) if e is not None and p else None)
    latest = months[-1]
    windows = {}
    for years in (1, 3, 5, 10):
        start = f'{int(latest[:4]) - years}{latest[4:]}'
        if start not in months:
            continue
        w = {'from': start, 'to': latest, 'groups': {}}
        for g in groups:
            w['groups'][g] = {}
            for a in ages:
                e0, e1 = val(g, 'Employment', a, start), val(g, 'Employment', a, latest)
                p0, p1 = val(g, 'Population', a, start), val(g, 'Population', a, latest)
                if None in (e0, e1, p0, p1) or not p0 or not p1:
                    continue
                r0, r1 = e0 / p0, e1 / p1
                w['groups'][g][a] = {
                    'employment_from': e0, 'employment_to': e1, 'employment_change': round(e1 - e0, 1),
                    'population_from': p0, 'population_to': p1, 'population_change': round(p1 - p0, 1),
                    'rate_from': round(100 * r0, 1), 'rate_to': round(100 * r1, 1),
                    'population_effect': round(r0 * (p1 - p0), 1), 'rate_effect': round((r1 - r0) * p1, 1),
                }
        windows[f'{years}y'] = w
    return {
        'available': True,
        'source': {'publisher': 'Statistics Canada', 'table': lfs.TABLE, 'title': lfs.TITLE, 'url': lfs.URL,
                   'latest': latest, 'first': months[0],
                   'notes': ['Three-month moving averages ending in the month shown (for example November = September to November), not seasonally adjusted.',
                             'Survey estimates: the split by immigrant status is less precise than national totals, and the table publishes no error margins.',
                             'The table has no category for non-permanent residents. "Others (mostly non-permanent residents)" is derived: total minus landed immigrants minus people born in Canada.',
                             'Change in employment = population effect + employment-rate effect. Population effect: the change if each group\'s employment rate had stayed the same. Rate effect: the change from the rate moving, at today\'s population.']},
        'labels': {'born': 'Born in Canada', 'landed': 'Landed immigrants', 'remainder': 'Others (mostly non-permanent residents)',
                   'total': 'All people 15 and over'},
        'ages': ages, 'months': months, 'series': series, 'windows': windows,
    }


# ── build ───────────────────────────────────────────────────────────────────

def build_all(cur) -> dict:
    cur.execute("SHOW TABLES LIKE 'imm_report'")
    if not cur.fetchone():
        raise RuntimeError('grantconts.imm_report is missing: create it from schema_country.sql (as root) first')
    C = report.countries(cur)
    generated = _now()
    pr = pr_data(cur, C)
    temp = temporary_payload(cur, C)
    refugee = refugee_payload(cur, C)
    ee = express_entry_payload(cur)
    law = law_payload(cur)
    payloads = {
        'overview': overview_payload(cur, C, pr, temp, refugee, ee, law),
        'pr_countries': pr_countries_payload(cur, C, pr),
        'temporary': temp, 'refugee_claims': refugee, 'express_entry': ee, 'law_parliament': law,
        'jobs': jobs_payload(cur),
    }
    sizes = {}
    for key in KEYS:
        p = payloads[key]
        p['generated_at'] = generated.isoformat() + 'Z'
        body = json.dumps(p, separators=(',', ':'), default=str)
        cur.execute('REPLACE INTO imm_report (report_key, payload, built_at) VALUES (%s, %s, %s)', (key, body, generated))
        sizes[key] = len(body)
    cur.execute('DELETE FROM imm_report WHERE built_at < %s', (generated,))
    return sizes
