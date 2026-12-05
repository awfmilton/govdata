"""'Also appears in' for employer pages (run.py aggregate, after the payloads): the same name in federal grants and
contributions (grantconts.master_table) or in the Registry of Lobbyists (lob_reg_registration_primary).

Names only, never a guess:
  exact       the other record's name, in lower case with spaces collapsed, equals the employer's name as shown
  normalised  equal after the same cleaning as LMIA employer names (employers.norm_key: case, accents,
              punctuation, legal endings such as Inc. or Ltd., store numbers)
Skipped: sole proprietors and employers not yet checked (person_name not 0), and names whose cleaned form is under 6
characters or a single common word, which match too much to mean anything.
The ESDC list of non-compliant employers is not open data (a canada.ca web page, not an open.canada.ca dataset), so it is
not loaded.
"""
import collections
import datetime
import re

from .employers import clean_display, norm_key, split_operating

GENERIC = {'canada', 'services', 'service', 'consulting', 'construction', 'holdings', 'enterprises', 'farms', 'farm',
           'restaurant', 'group', 'management', 'solutions', 'international', 'investments', 'trucking', 'transport'}


def _plain(s):
    return re.sub(r'\s+', ' ', (s or '').strip().lower())


def _usable(key):
    return len(key) >= 6 and key not in GENERIC and len(key.replace(' ', '')) >= 5


def build(con, log=print) -> dict:
    now = datetime.datetime.utcnow().replace(microsecond=0)
    cur = con.cursor()
    cur.execute('SELECT employer_id, name_key, name_display FROM lmia_employers WHERE person_name = 0')
    by_key = {}
    for eid, key, disp in cur.fetchall():
        if _usable(key):
            by_key[key] = (eid, _plain(disp))
    out = []

    def match(source, rows):
        """rows: (name, records, value, first_year, last_year). Groups the other side's spellings by cleaned key."""
        agg = collections.defaultdict(lambda: [collections.Counter(), 0, 0.0, None, None, None])
        for name, n, val, y0, y1 in rows:
            if not name:
                continue
            legal, _ = split_operating(clean_display(name))
            key = norm_key(legal)
            if key not in by_key:
                continue
            a = agg[key]
            a[0][name.strip()] += int(n)
            a[1] += int(n)
            a[2] += float(val or 0)
            a[3] = y0 if a[3] is None or (y0 and y0 < a[3]) else a[3]
            a[4] = y1 if a[4] is None or (y1 and y1 > a[4]) else a[4]
            if _plain(name) == by_key[key][1]:
                a[5] = name.strip()
        for key, a in agg.items():
            eid = by_key[key][0]
            out.append((eid, source, 'exact' if a[5] else 'normalised', (a[5] or a[0].most_common(1)[0][0])[:300], a[1],
                        round(a[2], 2) if source == 'grants' else None, a[3], a[4], now))

    cur.execute('SELECT recipient_legal_name, COUNT(*), SUM(agreement_value), MIN(YEAR(agreement_start_date)), '
                'MAX(YEAR(agreement_start_date)) FROM master_table WHERE recipient_legal_name IS NOT NULL '
                'GROUP BY recipient_legal_name')
    match('grants', cur.fetchall())
    # Lobbying: the client of a consultant registration (type 1); the corporation or organisation itself for in-house
    # registrations (types 2 and 3). Records = distinct registration numbers.
    cur.execute("SELECT CASE WHEN reg_type_enr = '1' THEN en_client_org_corp_nm_an ELSE en_firm_nm_firme_an END AS nm, "
                "COUNT(DISTINCT reg_num_enr), 0, MIN(LEFT(effective_date_vigueur, 4)), MAX(LEFT(effective_date_vigueur, 4)) "
                "FROM lob_reg_registration_primary GROUP BY nm")
    match('lobbying', [(r[0], r[1], 0, int(r[3]) if r[3] and r[3].isdigit() else None,
                        int(r[4]) if r[4] and r[4].isdigit() else None) for r in cur.fetchall()])
    cur.execute('DELETE FROM lmia_employer_links')
    cur.executemany('INSERT INTO lmia_employer_links (employer_id, source, match_type, matched_name, records, total_value, '
                    'first_year, last_year, built_at) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)', out)
    con.commit()
    c = collections.Counter((o[1], o[2]) for o in out)
    return {f'{s}_{m}': n for (s, m), n in sorted(c.items())}
