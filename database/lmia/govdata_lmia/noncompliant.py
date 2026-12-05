"""Employers found non-compliant (Temporary Foreign Worker Program and International Mobility Program): run.py noncompliant.

Source: IRCC, "Employers who have been found non-compliant",
https://www.canada.ca/en/immigration-refugees-citizenship/services/work-canada/employers-non-compliant.html
The page's table is filled from /content/dam/ircc/documents/json/non_compliant.json (one object per row: operating
name, legal name, address, reason numbers, date of final decision, penalty, status). The reasons are numbered items on
the page itself (id="list1"...), with the provision of the Immigration and Refugee Protection Regulations; "*" marks
decisions on incidents before the December 1, 2015 rules, which have no reason.

Licence: canada.ca terms (https://www.canada.ca/en/transparency/terms.html): non-commercial reproduction allowed with
the title, the author and the source URL; commercial redistribution needs permission. It is not on open.canada.ca.
So the pages that show it must stay free.

History: a row is identified by its names, address and decision date. first_seen / last_seen are the fetches that
saw it; removed_at is set when a fetch no longer has it (the row is kept); a status change is appended to
status_history. Every download is kept in raw_dir/noncompliant/.

Matching to lmia_employers (match_method), never by name alone:
  exact ... name       the name, ignoring case and spacing, equals the employer's name
  normalised ... name  equal after employers.norm_key (accents, punctuation, legal endings)
  ... + city / + province   and the employer has an ESDC address in that city (or province)
The legal name is tried first (city, or province), then the operating name with the city only, because an operating
name is often a brand used by several franchise owners. Sole proprietors and unchecked employers (person_name not 0)
need the city, never the province alone.
"""
import datetime
import hashlib
import html
import json
import re
import urllib.request
from pathlib import Path

from .employers import clean_display, norm_key, split_operating

PAGE = 'https://www.canada.ca/en/immigration-refugees-citizenship/services/work-canada/employers-non-compliant.html'
DATA = 'https://www.canada.ca/content/dam/ircc/documents/json/non_compliant.json'
PROV = {'NL', 'PE', 'NS', 'NB', 'QC', 'ON', 'MB', 'SK', 'AB', 'BC', 'YT', 'NT', 'NU'}


def _get(url, ua):
    req = urllib.request.Request(url, headers={'User-Agent': ua, 'Accept-Language': 'en'})
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read()


def _text(s):
    s = re.sub(r'<br\s*/?>', ', ', s or '', flags=re.I)
    s = html.unescape(re.sub(r'<[^>]+>', ' ', s))
    return re.sub(r'\s+', ' ', s).strip(' ,')


def _plain(s):
    return re.sub(r'\s+', ' ', (s or '').strip().lower())


def reasons_from_page(page: str) -> dict:
    out = {}
    for m in re.finditer(r'<li[^>]*\bid="list(\d+)"[^>]*>(.*?)</li>', page, re.S):
        t = _text(m.group(2))
        prov = ''
        pm = re.search(r'Provision:\s*(.+)$', t)
        if pm:
            prov, t = pm.group(1).strip(), t[:pm.start()].strip()
        out[m.group(1)] = (t.strip(' ,'), prov.strip(' ,'))
    fm = re.search(r'There is no reason indicated because[^<.]*\.', _text(page))
    out['*'] = (fm.group(0) if fm else 'No reason given: the incident happened before the rules of December 1, 2015.', '')
    return out


PROV_NAMES = {'newfoundland and labrador': 'NL', 'newfoundland': 'NL', 'nfld': 'NL', 'prince edward island': 'PE', 'pei': 'PE',
              'p.e.i.': 'PE', 'nova scotia': 'NS', 'new brunswick': 'NB', 'quebec': 'QC', 'québec': 'QC', 'que': 'QC',
              'ontario': 'ON', 'ont': 'ON', 'manitoba': 'MB', 'saskatchewan': 'SK', 'sask': 'SK', 'alberta': 'AB', 'alta': 'AB',
              'british columbia': 'BC', 'yukon': 'YT', 'northwest territories': 'NT', 'nunavut': 'NU'}


def _prov(s):
    s = s.strip().strip('()').strip()
    if s.upper() in PROV:
        return s.upper()
    return PROV_NAMES.get(s.lower().rstrip('.'), '')


def parse_address(a):
    """'4100 Saint-Antoine Ouest, Montréal, QC [, H4C 1A1]' -> (address, city, province, postal code). Addresses outside
    Canada (or that cannot be read) give an empty city and province."""
    t = _text(a)
    t = re.sub(r'\s+,', ',', t)
    core = re.sub(r',{2,}', ',', t)
    pc = ''
    m = re.search(r'([A-Za-z]\d[A-Za-z])\s*(\d[A-Za-z]\d)\s*$', core)
    if m:
        pc, core = (m.group(1) + m.group(2)).upper(), core[:m.start()]
    core = core.rstrip(' ,')
    parts = [x.strip() for x in core.split(',') if x.strip()]
    if len(parts) >= 2:
        last = parts[-1]
        pm = re.match(r'^(.*?)\s*\(?([A-Za-z. ]+?)\)?$', last)
        if _prov(last):                                   # ..., City, QC
            return t, parts[-2], _prov(last), pc
        pm = re.match(r'^(.+?)\s+\(?([A-Za-z.]{2,})\)?$', last)  # ..., City QC  /  ..., Edmonton (Alberta)
        if pm and _prov(pm.group(2)):
            return t, pm.group(1).strip(), _prov(pm.group(2)), pc
    return t, '', '', pc


def parse_penalty(p):
    t = _text(p)
    amt = None
    m = re.search(r'\$\s*([\d,]+(?:\.\d+)?)', t)
    if m:
        amt = float(m.group(1).replace(',', ''))
    ban = None
    if re.search(r'permanent', t, re.I):
        ban = 99
    else:
        b = re.search(r'(\d+)-year ban', t)
        ban = int(b.group(1)) if b else None
    return t, amt, ban


def parse_date(s):
    s = (s or '').strip()
    for fmt in ('%Y-%m-%d', '%m/%d/%Y'):
        try:
            return datetime.datetime.strptime(s, fmt).date().isoformat()
        except ValueError:
            pass
    return None                            # e.g. '2/29/2019', which is not a date: kept as text only


def fetch(cfg, ua):
    page = _get(PAGE, ua).decode('utf-8', 'replace')
    raw = _get(DATA, ua)
    d = json.loads(raw.decode('utf-8-sig'))
    rows = d['list'] if isinstance(d, dict) else d
    sha = hashlib.sha256(raw).hexdigest()
    arch = Path(cfg.raw_dir) / 'noncompliant'
    arch.mkdir(parents=True, exist_ok=True)
    day = datetime.date.today().strftime('%Y%m%d')
    p = arch / f'{day}-{sha[:12]}.json'
    if not p.exists():
        p.write_bytes(raw)
    return page, rows, sha


def load(con, cfg) -> dict:
    now = datetime.datetime.utcnow().replace(microsecond=0)
    page, rows, sha = fetch(cfg, cfg.user_agent)
    if len(rows) < 100:
        raise ValueError(f'only {len(rows)} rows: page changed? nothing loaded')
    reasons = reasons_from_page(page)
    cur = con.cursor()
    cur.execute('DELETE FROM lmia_noncompliant_reasons')
    cur.executemany('INSERT INTO lmia_noncompliant_reasons (code, reason, provision, seen_at) VALUES (%s,%s,%s,%s)',
                    [(k, v[0][:2000], v[1][:300], now) for k, v in reasons.items()])

    # employers for matching
    cur.execute('SELECT employer_id, name_key, name_display, operating_names, person_name FROM lmia_employers')
    emp_key = {}
    for eid, key, disp, ops, person in cur.fetchall():
        emp_key[key] = (eid, _plain(disp), person)
    cur.execute('SELECT employer_id, province, city FROM lmia_locations')
    places = {}
    for eid, prov, city in cur.fetchall():
        s = places.setdefault(eid, (set(), set()))
        s[0].add(prov)
        if city:
            s[1].add(_plain(clean_display(city)))

    def match(legal_name, operating_name, city, prov):
        """Legal name first (city, or province when the employer is not a sole proprietor or unchecked); then the
        operating name, with the city only (an operating name is often a brand used by many franchise owners)."""
        for which, nm in (('legal', legal_name), ('operating', operating_name)):
            if not nm:
                continue
            legal, _ = split_operating(clean_display(nm))
            key = norm_key(legal)
            if key not in emp_key or len(key) < 4:
                continue
            eid, disp, person = emp_key[key]
            kind = ('exact ' if _plain(nm) == disp or _plain(legal) == disp else 'normalised ') + which + ' name'
            provs, cities = places.get(eid, (set(), set()))
            if city and _plain(clean_display(city)) in cities:
                return eid, kind + ' + city'
            if which == 'legal' and prov and prov in provs and person == 0:
                return eid, kind + ' + province'
        return None, None

    cur.execute('SELECT row_key, status, status_history FROM lmia_noncompliant')
    have = {r[0]: (r[1], r[2]) for r in cur.fetchall()}
    seen = set()
    n_new = n_upd = 0
    for r in rows:
        op, legal = _text(r.get('bn_operating')), _text(r.get('bn_legal'))
        addr, city, prov, pc = parse_address(r.get('bn_address_en', ''))
        dtext = (r.get('date') or '').strip()[:20]
        date = parse_date(dtext)
        codes = ','.join(c.strip() for c in re.sub(r'Footnote\s*', '', _text(r.get('reason'))).replace(' ', '').split(',') if c.strip())
        pen, amt, ban = parse_penalty(r.get('penalty_en'))
        status = _text(r.get('status_en'))
        key = hashlib.sha1('|'.join([_plain(legal), _plain(op), _plain(addr), dtext]).encode()).hexdigest()
        if key in seen:
            continue                       # the same row twice in one file
        seen.add(key)
        eid, method = match(legal, op, city, prov)
        if key in have:
            old_status, hist = have[key]
            h = json.loads(hist) if hist else []
            if old_status != status:
                h.append([now.date().isoformat(), old_status, status])
            cur.execute('UPDATE lmia_noncompliant SET operating_name=%s, legal_name=%s, address=%s, city=%s, province=%s, '
                        'reason_codes=%s, penalty=%s, penalty_amount=%s, ban_years=%s, status=%s, status_history=%s, '
                        'employer_id=%s, match_method=%s, last_seen=%s, removed_at=NULL WHERE row_key=%s',
                        (op[:400], legal[:400], addr[:500], city[:120], prov, codes[:100], pen[:300], amt, ban, status[:200],
                         json.dumps(h) if h else None, eid, method, now, key))
            n_upd += 1
        else:
            cur.execute('INSERT INTO lmia_noncompliant (row_key, operating_name, legal_name, address, city, province, reason_codes, '
                        'decision_date, decision_text, penalty, penalty_amount, ban_years, status, employer_id, match_method, first_seen, last_seen) '
                        'VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)',
                        (key, op[:400], legal[:400], addr[:500], city[:120], prov, codes[:100], date, dtext, pen[:300], amt, ban,
                         status[:200], eid, method, now, now))
            n_new += 1
    gone = [k for k in have if k not in seen]
    for i in range(0, len(gone), 1000):
        chunk = gone[i:i + 1000]
        cur.execute(f"UPDATE lmia_noncompliant SET removed_at=%s WHERE removed_at IS NULL AND row_key IN ({','.join(['%s'] * len(chunk))})",
                    [now] + chunk)
    cur.execute("REPLACE INTO lmia_report (report_key, payload, built_at) VALUES ('noncompliant_meta', %s, %s)",
                (json.dumps({'fetched_at': now.isoformat() + 'Z', 'sha256': sha, 'rows': len(seen), 'page': PAGE, 'data': DATA}), now))
    con.commit()
    cur.execute('SELECT COUNT(*), SUM(employer_id IS NOT NULL), SUM(removed_at IS NOT NULL) FROM lmia_noncompliant')
    total, matched, removed = cur.fetchone()
    return {'rows': len(seen), 'new': n_new, 'updated': n_upd, 'gone_now': len(gone), 'total': total,
            'matched': int(matched or 0), 'removed_total': int(removed or 0)}
