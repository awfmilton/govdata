#!/usr/bin/env python3
"""Precompute, per MP, the links between votes, Hansard and lobbying, into grantconts.mp_hansard_report
(one JSON payload per openparliament politician id, read by the MP pages on govdata.ca).

  bills      every bill the MP voted on or spoke about: each recorded vote (with whether it went against the
             majority of the MP's own caucus) and how many of their statements were on that bill
  lobbying   organisations that lobbied the MP (Commissioner of Lobbying communication reports, matched to MPs by
             database/lobbying-match-mps.py at high or medium confidence), how often and when, and how many of the
             MP's later House or committee statements name the organisation
  lobby_bills  lobbying communications whose subject names a bill ("Bill C-39"), with the MP's votes and
             statements on that bill

These are events in time order, not influence: the pages say so. Name matching misses abbreviations, so mention
counts are lower bounds.

Run on govdata-serving as root (unix socket), after build_site.py (it reads the English FTS indexes for the
organisation-name search):
    python3 mp_links.py [--index-dir /var/lib/govdata-hansard/build/index] [--only <politician id>]
"""

import argparse
import collections
import datetime as dt
import json
import os
import re
import sqlite3
import sys
import time
import unicodedata

import pymysql

EPOCH = dt.date(1994, 1, 1)
RID_DAY = 1_000_000
GENERIC_CAP = 4000          # an organisation name matching more statements than this is too generic to count
MAX_BILLS, MAX_ORGS, MAX_LOBBY_BILLS = 400, 120, 120
TABLE_DDL = """CREATE TABLE IF NOT EXISTS mp_hansard_report (
  op_politician_id INT NOT NULL PRIMARY KEY,
  payload LONGTEXT NOT NULL,
  built_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"""
LEGAL = re.compile(r'[,.]?\s*\b(inc|incorporated|ltd|limited|corporation|corp|co|llc|ulc|lp|llp|plc|s\.?a\.?|ltée|limitée)\.?$', re.I)


def log(*a):
    print(time.strftime('%H:%M:%S'), *a, flush=True)


def norm(s):
    s = unicodedata.normalize('NFKD', s or '').encode('ascii', 'ignore').decode().lower()
    return re.sub(r'[^a-z]+', ' ', s).strip()


def org_core(name):
    """'Canadian Federation of Independent Business (CFIB)' -> 'Canadian Federation of Independent Business'."""
    n = re.sub(r'\s*\([^)]*\)', '', name or '').strip(' ,.;')
    for _ in range(2):
        n = LEGAL.sub('', n).strip(' ,.;')
    n = re.sub(r'^the\s+', '', n, flags=re.I)
    return n if len(n) >= 5 and re.search(r'[A-Za-z]{3}', n) else None


def fts_phrase(s):
    return 'body:"' + re.sub(r'["*^:()]', ' ', s).strip() + '"'


def connect():
    return pymysql.connect(unix_socket='/var/run/mysqld/mysqld.sock', user='root', database='grantconts',
                           charset='utf8mb4', cursorclass=pymysql.cursors.DictCursor)


def person_to_politician(cur):
    """HoC person id (votes) -> openparliament politician id: parl_mp_id, then name within a term."""
    cur.execute("SELECT politician_id, value FROM op_core_politicianinfo WHERE `schema` = 'parl_mp_id'")
    out = {int(r['value']): r['politician_id'] for r in cur.fetchall() if str(r['value']).isdigit()}
    cur.execute('SELECT DISTINCT person_id, first_name, last_name, parliament FROM parl_division_votes')
    voters = cur.fetchall()
    cur.execute('SELECT p.id, p.name, e.start_date, e.end_date FROM op_core_politician p '
                'JOIN op_core_electedmember e ON e.politician_id = p.id')
    by_name = collections.defaultdict(set)
    for r in cur.fetchall():
        by_name[norm(r['name'])].add(r['id'])
    added = 0
    for v in voters:
        if v['person_id'] in out:
            continue
        cands = by_name.get(norm(f"{v['first_name']} {v['last_name']}"), set())
        if len(cands) == 1:
            out[v['person_id']] = next(iter(cands))
            added += 1
    log(f'vote persons mapped: {len({v["person_id"] for v in voters} & set(out))} of '
        f'{len({v["person_id"] for v in voters})} ({added} by name)')
    return out


def bill_keys(cur):
    """legisinfo id -> key '45-1/C-5', and openparliament bill id -> key; titles by key."""
    cur.execute('SELECT legisinfo_id, parliament, session, number_code, short_title_en, long_title_en FROM parl_bills')
    leg, titles = {}, {}
    for r in cur.fetchall():
        k = f"{r['parliament']}-{r['session']}/{(r['number_code'] or '').upper()}"
        leg[r['legisinfo_id']] = k
        titles[k] = r['short_title_en'] or r['long_title_en']
    cur.execute('SELECT id, session_id, number, short_title_en, name_en FROM op_bills_bill')
    opb = {}
    for r in cur.fetchall():
        k = f"{r['session_id']}/{(r['number'] or '').upper()}"
        opb[r['id']] = k
        titles.setdefault(k, r['short_title_en'] or r['name_en'])
    return leg, opb, titles


def votes(cur, p2p, leg):
    """politician -> key -> [vote dicts]; with the MP's caucus majority for each division."""
    cur.execute('SELECT parliament, session, division_no, held_at, result, legisinfo_id, subject FROM parl_divisions '
                'WHERE legisinfo_id IS NOT NULL')
    divs = {(r['parliament'], r['session'], r['division_no']): r for r in cur.fetchall()}
    cur.execute('SELECT parliament, session, division_no, caucus, SUM(is_yea) y, SUM(is_nay) n FROM parl_division_votes '
                'GROUP BY parliament, session, division_no, caucus')
    caucus = {(r['parliament'], r['session'], r['division_no'], r['caucus']): ('Yea' if r['y'] > r['n'] else 'Nay' if r['n'] > r['y'] else None)
              for r in cur.fetchall()}
    out = collections.defaultdict(lambda: collections.defaultdict(list))
    cur.execute('SELECT parliament, session, division_no, person_id, vote, caucus FROM parl_division_votes')
    for r in cur.fetchall():
        d = divs.get((r['parliament'], r['session'], r['division_no']))
        pol = p2p.get(r['person_id'])
        if not d or not pol or d['legisinfo_id'] not in leg:
            continue
        maj = caucus.get((r['parliament'], r['session'], r['division_no'], r['caucus']))
        # Compact (the payload is cached on the web host): [date, vote Y/N/P, result A(greed)/N(egatived)/?,
        # 1 if against the majority of the member's own caucus].
        res = (d['result'] or '').lower()
        out[pol][leg[d['legisinfo_id']]].append([
            str(d['held_at'])[:10], {'Yea': 'Y', 'Nay': 'N', 'Paired': 'P'}.get(r['vote'], '?'),
            'A' if res.startswith('agreed') else 'N' if res.startswith('negatived') else '?',
            1 if (maj and r['vote'] in ('Yea', 'Nay') and r['vote'] != maj) else 0])
    return out


def statements_on_bills(cur, opb):
    """politician -> key -> [count, first date, last date]: statements debating the bill or linked to it."""
    out = collections.defaultdict(dict)
    cur.execute("""SELECT s.politician_id pol, b.bill_id bill, COUNT(*) n, MIN(DATE(s.time)) f, MAX(DATE(s.time)) l FROM (
                     SELECT id, bill_debated_id AS bill_id FROM op_hansards_statement WHERE bill_debated_id IS NOT NULL
                     UNION SELECT statement_id, bill_id FROM op_hansards_statement_bills) b
                   JOIN op_hansards_statement s ON s.id = b.id
                   WHERE s.politician_id IS NOT NULL AND s.procedural = 0
                   GROUP BY s.politician_id, b.bill_id""")
    for r in cur.fetchall():
        k = opb.get(r['bill'])
        if k:
            n0, f0, l0 = out[r['pol']].get(k, (0, None, None))
            out[r['pol']][k] = (n0 + r['n'], min(filter(None, [f0, str(r['f'])])), max(filter(None, [l0, str(r['l'])])))
    return out


def lobbying(cur):
    """politician -> org name -> sorted list of communication dates; plus comlog ids for the bill step."""
    cur.execute("""SELECT p.op_politician_id pol, c.comlog_id, c.en_client_org_corp_nm_an org, c.comm_date d
                   FROM lob_dpoh_mp_match m
                   JOIN lob_communication_primary c ON c.comlog_id = m.comlog_id
                   JOIN mp_persons p ON p.id = m.mp_person_id
                   WHERE m.confidence IN ('high', 'medium') AND p.op_politician_id IS NOT NULL""")
    by = collections.defaultdict(lambda: collections.defaultdict(set))
    comlogs = collections.defaultdict(set)
    for r in cur.fetchall():
        if r['org'] and r['d'] and r['org'].strip().lower() not in ('null', 'none', 'n/a', '-'):
            by[r['pol']][r['org'].strip()].add(str(r['d'])[:10])
            comlogs[r['comlog_id']].add(r['pol'])
    return by, comlogs


def org_mentions(index_dir, orgs_by_pol):
    """(pol, org) -> (count, first date) of the MP's statements naming the org on or after its first lobbying date."""
    parts = [sqlite3.connect(f'file:{os.path.join(index_dir, f"hansard-en-{p}.sqlite")}?mode=ro', uri=True)
             for p in ('archive', 'current') if os.path.exists(os.path.join(index_dir, f'hansard-en-{p}.sqlite'))]
    wanted = collections.defaultdict(dict)                 # core name -> {pol: first lobbying date}
    for pol, orgs in orgs_by_pol.items():
        for org, dates in orgs.items():
            core = org_core(org)
            if core:
                wanted[core][pol] = min(min(dates), wanted[core].get(pol, '9999'))
    log(f'organisation names to look up: {len(wanted)}')
    out, generic = {}, 0
    for i, (core, pols) in enumerate(wanted.items(), 1):
        q = fts_phrase(core)
        rows = []
        try:
            for con in parts:
                rows += con.execute(f'SELECT s.pol, s.date FROM fts JOIN st s ON s.rid = fts.rowid WHERE fts MATCH ? '
                                    f'LIMIT {GENERIC_CAP + 1}', (q,)).fetchall()
        except sqlite3.OperationalError:
            continue
        if len(rows) > GENERIC_CAP:
            generic += 1
            continue
        for pol, date in rows:
            first = pols.get(pol)
            if first and date >= first:
                n, f = out.get((pol, core), (0, None))
                out[(pol, core)] = (n + 1, min(filter(None, [f, date])))
        if i % 2000 == 0:
            log(f'  {i}/{len(wanted)} names')
    log(f'(MP, organisation) pairs with later mentions: {len(out)}; names skipped as too generic: {generic}')
    return out


def lobby_bills(cur, comlogs):
    """comlog -> set of bill keys named in its subject details, resolved to the session in force on its date."""
    cur.execute("SELECT id, start, end FROM op_core_session")
    sessions = [(r['id'], str(r['start']), str(r['end']) if r['end'] else '9999-12-31') for r in cur.fetchall()]
    cur.execute("""SELECT d.comlog_id, d.description, c.comm_date, c.en_client_org_corp_nm_an org
                   FROM lob_communication_subjectmatterdetails d JOIN lob_communication_primary c ON c.comlog_id = d.comlog_id
                   WHERE d.description RLIKE 'Bill [CS]-[0-9]+'""")
    out = collections.defaultdict(lambda: {'bills': set()})
    for r in cur.fetchall():
        if r['comlog_id'] not in comlogs:
            continue
        date = str(r['comm_date'])[:10]
        sess = next((s for s, a, b in sessions if a <= date <= b), None)
        if not sess:
            continue
        for num in re.findall(r'Bill ([CS]-\d+[A-Z]?)', r['description']):
            out[r['comlog_id']]['bills'].add(f'{sess}/{num.upper()}')
        out[r['comlog_id']].update(date=date, org=(r['org'] or '').strip())
    return out


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--index-dir', default='/var/lib/govdata-hansard/build/index')
    ap.add_argument('--only', type=int)
    a = ap.parse_args()
    t0 = time.time()
    db = connect()
    cur = db.cursor()
    cur.execute('SET SESSION sql_log_bin = 0')          # before any statement: it cannot change inside a transaction
    p2p = person_to_politician(cur)
    leg, opb, titles = bill_keys(cur)
    v = votes(cur, p2p, leg)
    log(f'votes: {sum(len(x) for x in v.values())} (MP, bill) pairs')
    s = statements_on_bills(cur, opb)
    log(f'statements on bills: {sum(len(x) for x in s.values())} (MP, bill) pairs')
    lob, comlogs = lobbying(cur)
    log(f'lobbying: {sum(len(x) for x in lob.values())} (MP, organisation) pairs, {len(comlogs)} communications')
    mentions = org_mentions(a.index_dir, lob)
    lb = lobby_bills(cur, comlogs)
    log(f'communications naming a bill (matched to MPs): {len(lb)}')

    pols = set(v) | set(s) | set(lob)
    if a.only:
        pols &= {a.only}
    db.commit()
    cur.execute(TABLE_DDL)
    now = dt.datetime.now(dt.timezone.utc).strftime('%Y-%m-%d %H:%M:%S')
    rows = []
    for pol in pols:
        bills = []
        for k in set(v.get(pol, {})) | set(s.get(pol, {})):
            n, f, l = s.get(pol, {}).get(k, (0, None, None))
            vv = sorted(v.get(pol, {}).get(k, []), key=lambda x: x[0])
            bills.append({'key': k, 'title': (titles.get(k) or '')[:120], 'votes': vv, 'statements': n,
                          'first_statement': f, 'last_statement': l,
                          'last': max(filter(None, [l] + [x[0] for x in vv]))})
        bills.sort(key=lambda b: b['last'], reverse=True)
        orgs = []
        for org, dates in lob.get(pol, {}).items():
            ds = sorted(dates)
            core = org_core(org)
            n, f = mentions.get((pol, core), (0, None)) if core else (0, None)
            orgs.append({'org': org, 'search': core, 'communications': len(ds), 'first': ds[0], 'last': ds[-1],
                         'later_mentions': n, 'first_mention': f})
        orgs.sort(key=lambda o: (o['communications'], o['last']), reverse=True)
        lbs = collections.defaultdict(lambda: {'dates': set(), 'orgs': set()})
        for cid, info in lb.items():
            if pol in comlogs.get(cid, ()):
                for k in info['bills']:
                    lbs[k]['dates'].add(info['date'])
                    lbs[k]['orgs'].add(info['org'])
        lobby_bill_rows = []
        for k, info in lbs.items():
            n, f, l = s.get(pol, {}).get(k, (0, None, None))
            lobby_bill_rows.append({'key': k, 'title': (titles.get(k) or '')[:120], 'orgs': sorted(info['orgs'])[:12],
                                    'communications': len(info['dates']), 'first': min(info['dates']), 'last': max(info['dates']),
                                    'votes': sorted(v.get(pol, {}).get(k, []), key=lambda x: x[0]),
                                    'statements': n})
        lobby_bill_rows.sort(key=lambda r: r['last'], reverse=True)
        payload = {
            'built': now, 'politician_id': pol,
            'bills': bills[:MAX_BILLS], 'bills_total': len(bills),
            'lobbying': orgs[:MAX_ORGS], 'lobbying_orgs_total': len(orgs),
            'lobbying_communications_total': sum(o['communications'] for o in orgs),
            'lobby_bills': lobby_bill_rows[:MAX_LOBBY_BILLS],
        }
        rows.append((pol, json.dumps(payload, ensure_ascii=False, separators=(',', ':')), now))
    for i in range(0, len(rows), 200):
        cur.executemany('INSERT INTO mp_hansard_report (op_politician_id, payload, built_at) VALUES (%s, %s, %s) '
                        'ON DUPLICATE KEY UPDATE payload = VALUES(payload), built_at = VALUES(built_at)', rows[i:i + 200])
        db.commit()
    log(f'wrote {len(rows)} MP payloads in {(time.time() - t0) / 60:.1f} min')
    return 0


if __name__ == '__main__':
    sys.exit(main())
