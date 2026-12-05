#!/usr/bin/env python3
"""Build the hansard.govdata.ca site from grantconts: one SQLite FTS5 search index per language and one
pre-compressed static transcript page per sitting (House) or meeting (committee) per language.

The database is the source of truth; nothing on hansard.govdata.ca ever queries it. Output layout under --out:

    site/{en,fr}/house/YYYY-MM-DD.html.gz                     House of Commons sittings (document_type D)
    site/{en,fr}/committee/<slug>/<session>-<number>.html.gz  committee evidence (document_type E)
    index/hansard-{en,fr}-archive.sqlite                      search index, sittings before the current Parliament
    index/hansard-{en,fr}-current.sqlite                      search index, the current Parliament (see SCHEMA)

The index is split so the weekly upload stays small: the archive never changes between elections and is uploaded
once; the current part is rebuilt from scratch every week (a few hundred MB). search.php queries both and merges.
At a new Parliament, rebuild the archive (--part archive) and upload it once.

Run on govdata-serving as root (unix socket, read-only queries):
    python3 build_site.py --out /var/lib/govdata-hansard/build --part archive   # once per Parliament
    python3 build_site.py --out /var/lib/govdata-hansard/build --part current   # weekly
    python3 build_site.py --out ... --part current --limit-docs 20             # smoke test
    --no-pages builds the index only; --pages-only builds the transcript pages only (the index files are not touched:
    for a template change such as the share icons, then rsync site/ to the host).

Owner rule: Hansard is always free, never behind a paywall, and needs no account. The House of Commons terms allow
non-commercial use only; every page says both at the top (T[lang]['licence'], same words as Access_Tiers::nc_notice).
"""

import argparse
import datetime as dt
import gzip
import html
import io
import json
import os
import re
import sqlite3
import sys
import time
from html.parser import HTMLParser

import pymysql
import pymysql.cursors

LANGS = ('en', 'fr')
SITE_URL = 'https://hansard.govdata.ca'
MAIN_URL = 'https://www.govdata.ca'
# Share icons on speeches (hansard-site/share.js and share.css, served from the site root; bump on a change).
ASSET_VERSION = '1'

SCHEMA = """
CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE IF NOT EXISTS doc(
  id INTEGER PRIMARY KEY, kind TEXT NOT NULL, date TEXT NOT NULL, path TEXT NOT NULL, title TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS st(
  rid INTEGER PRIMARY KEY, id INTEGER NOT NULL, doc INTEGER NOT NULL, kind TEXT NOT NULL, date TEXT NOT NULL,
  pol INTEGER, party TEXT, bill INTEGER, who TEXT, topic TEXT);
CREATE INDEX IF NOT EXISTS st_pol ON st(pol);
CREATE INDEX IF NOT EXISTS st_party ON st(party);
CREATE INDEX IF NOT EXISTS st_bill ON st(bill);
CREATE TABLE IF NOT EXISTS speaker(pol INTEGER PRIMARY KEY, name TEXT NOT NULL, slug TEXT, n INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS bill(id INTEGER PRIMARY KEY, session TEXT, number TEXT, title TEXT);
CREATE VIRTUAL TABLE IF NOT EXISTS fts USING fts5(body, tags, tokenize = 'unicode61 remove_diacritics 2');
"""
# fts.rowid = st.rid = chronological key: days since EPOCH * RID_DAY + order within that day (House first, then
# committees, each in sitting order). "Newest first" is then a reverse rowid scan that stops after one page, and a
# date range is a rowid range: no join and no sort over every match. st.id is the statement id used in page anchors.
EPOCH = dt.date(1994, 1, 1)
RID_DAY = 1_000_000


def tag(prefix, value):
    """Filter tokens in the fts 'tags' column ('xpol233', 'xpartyndp', 'xkindhouse', 'xbill4821'): a filtered
    search is then one FTS query (body:(...) AND tags:xpartyndp) instead of a join over every match.
    Must match hs_tag() in hansard-site/lib.php: lower case, letters and digits only (accents are folded by the
    tokenizer on both sides)."""
    return 'x' + prefix + re.sub(r'[^\w]+', '', str(value).lower()).replace('_', '')


def rid_base(d):
    return (d - EPOCH).days * RID_DAY

T = {
    'en': {
        'licence': 'Hansard on govdata.ca is <strong>always free</strong>, on every plan, and never behind a paywall. '
                   'No account or subscription is needed, and that will not change. Hansard comes from the '
                   '<a href="https://www.ourcommons.ca/en/important-notices">House of Commons</a>, whose terms allow '
                   'non-commercial use only.',
        'house': 'House of Commons Debates', 'committee': 'Committee evidence', 'meeting': 'Meeting',
        'search': 'Search Hansard', 'other': 'Français', 'top': 'Top',
        'source': 'Source: House of Commons of Canada (ourcommons.ca), via openparliament.ca. '
                  'Reproduced for non-commercial use with attribution.',
        'bill': 'Bill', 'speeches': 'speeches', 'back': 'govdata.ca',
        'maker': 'govdata.ca is a product made by tbay.tk LLC, based in Helena, Montana.',
    },
    'fr': {
        'licence': 'Le hansard sur govdata.ca est <strong>toujours gratuit</strong>, quel que soit le forfait, et '
                   'jamais derrière un mur payant. Aucun compte ni abonnement n\'est nécessaire, et cela ne changera pas. '
                   'Le hansard provient de la <a href="https://www.noscommunes.ca/fr/avis-importants">Chambre des '
                   'communes</a>, dont les conditions n\'autorisent que l\'usage non commercial.',
        'house': 'Débats de la Chambre des communes', 'committee': 'Témoignages en comité', 'meeting': 'Réunion',
        'search': 'Chercher dans le hansard', 'other': 'English', 'top': 'Haut',
        'source': 'Source : Chambre des communes du Canada (noscommunes.ca), par openparliament.ca. '
                  'Reproduit à des fins non commerciales, avec mention de la source.',
        'bill': 'Projet de loi', 'speeches': 'interventions', 'back': 'govdata.ca',
        'maker': 'govdata.ca est un produit de tbay.tk LLC, établie à Helena, au Montana.',
    },
}
MONTHS_FR = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre',
             'novembre', 'décembre']

CSS = """:root{--bg:#fff;--fg:#1b1f24;--mut:#5b6470;--line:#e3e6ea;--acc:#0b5cad;--note:#eef6ee;--noteb:#9cc79c}
@media (prefers-color-scheme:dark){:root{--bg:#111418;--fg:#e6e9ed;--mut:#9aa4af;--line:#2a3038;--acc:#6aa9ec;--note:#16261a;--noteb:#36603e}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:17px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif}
.w{max-width:46rem;margin:0 auto;padding:0 16px 4rem}a{color:var(--acc)}
.free{background:var(--note);border-bottom:1px solid var(--noteb);padding:.6rem 16px;font-size:.95rem;text-align:center}
nav{display:flex;gap:1rem;flex-wrap:wrap;padding:.8rem 0;border-bottom:1px solid var(--line);font-size:.95rem}
nav .sp{flex:1}h1{font-size:1.5rem;line-height:1.3;margin:1.2rem 0 .2rem}.sub{color:var(--mut);margin:0 0 1.5rem}
h2{font-size:1.15rem;margin:2.2rem 0 .4rem;border-top:1px solid var(--line);padding-top:1rem}h3{font-size:1rem;margin:1.4rem 0 .2rem;color:var(--mut)}
article{margin:1.1rem 0;scroll-margin-top:1rem}article:target{outline:2px solid var(--acc);outline-offset:6px;border-radius:2px}
.who{font-weight:600}.ctx{color:var(--mut);font-size:.9rem}.who a{text-decoration:none}.t{color:var(--mut);font-size:.85rem;text-decoration:none}
article p{margin:.35rem 0}.proc{color:var(--mut);font-style:italic}footer{margin-top:3rem;color:var(--mut);font-size:.85rem;border-top:1px solid var(--line);padding-top:1rem}
blockquote{margin:.5rem 0 .5rem 1rem;padding-left:.8rem;border-left:3px solid var(--line)}table{border-collapse:collapse;display:block;overflow-x:auto}td,th{border:1px solid var(--line);padding:.2rem .4rem}
"""

KEEP_TAGS = {'p', 'br', 'em', 'i', 'strong', 'b', 'blockquote', 'ul', 'ol', 'li', 'sup', 'sub',
             'table', 'thead', 'tbody', 'tr', 'td', 'th'}
VOID = {'br'}
BLOCK = {'p', 'br', 'blockquote', 'li', 'tr', 'td', 'th'}


class Clean(HTMLParser):
    """Whitelist sanitiser: keeps simple formatting tags (no attributes), and the plain text for the index."""

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.out, self.txt, self.stack = [], [], []

    def handle_starttag(self, tag, attrs):
        if tag in KEEP_TAGS:
            self.out.append(f'<{tag}>')
            if tag not in VOID:
                self.stack.append(tag)
        if tag in BLOCK:
            self.txt.append(' ')

    def handle_endtag(self, tag):
        if tag in KEEP_TAGS and tag not in VOID and tag in self.stack:
            while self.stack:
                t = self.stack.pop()
                self.out.append(f'</{t}>')
                if t == tag:
                    break
        if tag in BLOCK:
            self.txt.append(' ')

    def handle_data(self, data):
        self.out.append(html.escape(data, quote=False))
        self.txt.append(data)

    def result(self):
        while self.stack:
            self.out.append(f'</{self.stack.pop()}>')
        return ''.join(self.out), re.sub(r'\s+', ' ', ''.join(self.txt)).strip()


def clean(fragment):
    if not fragment:
        return '', ''
    c = Clean()
    c.feed(fragment)
    c.close()
    return c.result()


def esc(s):
    return html.escape(s or '', quote=True)


def fmt_date(d, lang):
    if lang == 'fr':
        return f'{d.day}{"er" if d.day == 1 else ""} {MONTHS_FR[d.month - 1]} {d.year}'
    return d.strftime('%A, %B ') + str(d.day) + d.strftime(', %Y')


def ordinal(n):
    n = int(n)
    return f"{n}{'th' if 10 <= n % 100 <= 20 else {1: 'st', 2: 'nd', 3: 'rd'}.get(n % 10, 'th')}"


def slugify(s):
    return re.sub(r'[^a-z0-9]+', '-', (s or '').lower()).strip('-') or 'committee'


def connect():
    return pymysql.connect(unix_socket='/var/run/mysqld/mysqld.sock', user='root', database='grantconts',
                           charset='utf8mb4', cursorclass=pymysql.cursors.DictCursor)


def latest_parliament_start(cur):
    """First day of the current Parliament: the earliest session start whose number matches the latest session's."""
    cur.execute("SELECT MIN(start) AS s FROM op_core_session WHERE SUBSTRING_INDEX(id, '-', 1) = "
                "(SELECT SUBSTRING_INDEX(id, '-', 1) FROM op_core_session ORDER BY start DESC LIMIT 1)")
    return cur.fetchone()['s'].isoformat()


def load_lookups(db):
    cur = db.cursor()
    cur.execute('SELECT id, name, slug FROM op_core_politician')
    pols = {r['id']: r for r in cur.fetchall()}
    cur.execute('SELECT id, short_name_en, short_name_fr FROM op_core_party')
    parties = {r['id']: r for r in cur.fetchall()}
    cur.execute('SELECT id, party_id FROM op_core_electedmember')
    member_party = {r['id']: r['party_id'] for r in cur.fetchall()}
    cur.execute('SELECT id, session_id, number, short_title_en, short_title_fr, name_en, name_fr FROM op_bills_bill')
    bills = {r['id']: r for r in cur.fetchall()}
    cur.execute('SELECT id, slug, name_en, name_fr, short_name_en, short_name_fr FROM op_committees_committee')
    committees = {r['id']: r for r in cur.fetchall()}
    cur.execute('SELECT evidence_id, committee_id, number, session_id FROM op_committees_committeemeeting '
                'WHERE evidence_id IS NOT NULL')
    meetings = {r['evidence_id']: r for r in cur.fetchall()}
    return pols, parties, member_party, bills, committees, meetings


def doc_info(d, committees, meetings):
    """Kind, path (without language or extension) and the per-language title pieces of one document."""
    if d['document_type'] == 'D':
        return 'house', f"house/{d['date'].isoformat()}", None, None
    m = meetings.get(d['id'])
    c = committees.get(m['committee_id']) if m else None
    slug = slugify(c['slug'] if c else None)
    num = m['number'] if m else d['id']
    sess = (m['session_id'] if m else d['session_id']) or 'x'
    return 'committee', f'committee/{slug}/{sess}-{num}', c, num


def render(lang, d, kind, path, committee, meeting_no, rows, pols):
    t = T[lang]
    other = 'fr' if lang == 'en' else 'en'
    date_txt = fmt_date(d['date'], lang)
    if kind == 'house':
        title = f"{t['house']} — {date_txt}"
        sub = f"{int(d['session_id'][:2])}<sup>e</sup> législature, {d['session_id'][3:]}<sup>{'re' if d['session_id'][3:] == '1' else 'e'}</sup> session · nº {esc(d['number'])}" \
            if lang == 'fr' else f"{ordinal(d['session_id'][:2])} Parliament, session {d['session_id'][3:]} · No. {esc(d['number'])}"
    else:
        cname = (committee or {}).get(f'name_{lang}') or (committee or {}).get('name_en') or t['committee']
        title = f"{cname} — {t['meeting']} {meeting_no}"
        sub = f"{t['committee']} · {date_txt}"
    out = io.StringIO()
    w = out.write
    w(f'<!doctype html><html lang="{lang}"><head><meta charset="utf-8">'
      f'<meta name="viewport" content="width=device-width,initial-scale=1">'
      f'<title>{esc(title)} · Hansard · govdata.ca</title>'
      f'<link rel="canonical" href="{SITE_URL}/{lang}/{path}">'
      # Social card (a shared transcript link shows a picture on X, Facebook, LinkedIn and the like)
      f'<meta property="og:type" content="article"><meta property="og:site_name" content="govdata.ca">'
      f'<meta property="og:title" content="{esc(title)}"><meta property="og:url" content="{SITE_URL}/{lang}/{path}">'
      '<meta property="og:description" content="House of Commons Hansard on govdata.ca: always free, no account needed.">'
      f'<meta property="og:image" content="{MAIN_URL}/wp-content/themes/govdata/publictech-terminal/assets/img/share-default.png">'
      f'<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="{esc(title)}">'
      f'<meta name="twitter:image" content="{MAIN_URL}/wp-content/themes/govdata/publictech-terminal/assets/img/share-default.png">'
      f'<link rel="alternate" hreflang="{other}" href="{SITE_URL}/{other}/{path}">'
      f'<link rel="stylesheet" href="/hansard-share.css?v={ASSET_VERSION}">'
      f'<script defer src="/hansard-share.js?v={ASSET_VERSION}"></script>'
      # Theme before first paint: the visitor's choice on any govdata.ca site (cookie pt-theme), dark by default.
      '<script>document.documentElement.setAttribute("data-theme",(document.cookie.match(/(?:^|;\\s*)pt-theme=(light|dark)/)||[,"dark"])[1])</script>'
      f'<style>{CSS}</style></head><body>'
      f'<div class="free" role="note">{t["licence"]}</div><div class="w">'
      f'<nav><a href="{MAIN_URL}/">{t["back"]}</a><a href="/{lang}/">{t["search"]}</a><span class="sp"></span>'
      f'<a href="/{other}/{path}" hreflang="{other}" lang="{other}">{t["other"]}</a></nav>'
      f'<h1>{esc(title)}</h1><p class="sub">{sub}</p>')
    h1 = h2 = None
    for r in rows:
        if r['h1'] and r['h1'] != h1:
            h1, h2 = r['h1'], None
            w(f'<h2>{esc(h1)}</h2>')
        if r['h2'] and r['h2'] != h2:
            h2 = r['h2']
            w(f'<h3>{esc(h2)}</h3>')
        cls = ' class="proc"' if r['procedural'] and not r['who'] else ''
        party = f' data-party="{esc(r["party"])}"' if r.get('party') else ''
        w(f'<article id="s{r["id"]}"{cls}{party}>')
        if r['who']:
            name = esc(r['who'])
            pol = pols.get(r['politician_id']) if r['politician_id'] else None
            if pol:
                name = f'<a href="/{lang}/?speaker={r["politician_id"]}">{name}</a>'
            ctx = f' <span class="ctx">{esc(r["ctx"])}</span>' if r['ctx'] and r['ctx'] != r['who'] else ''
            tm = r['time'].strftime('%H:%M') if r['time'] else ''
            w(f'<div><span class="who">{name}</span>{ctx} <a class="t" href="#s{r["id"]}">{tm or "#"}</a></div>')
        w(r['html'])
        w('</article>')
    w(f'<footer>{t["source"]}<br>{t["maker"]}</footer></div></body></html>')
    return title, out.getvalue()


def write_gz(path, text):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    tmp = path + '.tmp'
    with open(tmp, 'wb') as f:
        with gzip.GzipFile(fileobj=f, mode='wb', compresslevel=9, mtime=0) as gz:
            gz.write(text.encode('utf-8'))
    os.replace(tmp, path)


def open_index(path):
    con = sqlite3.connect(path)
    con.execute('PRAGMA journal_mode=OFF')
    con.execute('PRAGMA synchronous=OFF')
    con.execute('PRAGMA cache_size=-200000')
    con.executescript(SCHEMA)
    return con


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--out', required=True)
    ap.add_argument('--part', choices=('archive', 'current'), required=True)
    ap.add_argument('--cutoff', help='first date of the current part (default: start of the latest Parliament)')
    ap.add_argument('--no-pages', action='store_true', help='build the index only')
    ap.add_argument('--pages-only', action='store_true', help='build the pages only (leave the index files alone)')
    ap.add_argument('--limit-docs', type=int)
    ap.add_argument('--langs', default='en,fr')
    a = ap.parse_args()
    langs = [l for l in a.langs.split(',') if l in LANGS]
    started = time.time()

    db = connect()
    pols, parties, member_party, bills, committees, meetings = load_lookups(db)
    cur = db.cursor()
    cutoff = a.cutoff or latest_parliament_start(cur)
    where, params = ('WHERE date < %s', [cutoff]) if a.part == 'archive' else ('WHERE date >= %s', [cutoff])
    print(f'{a.part}: documents {"before" if a.part == "archive" else "from"} {cutoff}', flush=True)
    cur.execute(f'SELECT id, date, number, session_id, document_type FROM op_hansards_document {where} '
                f'ORDER BY date, id' + (f' LIMIT {int(a.limit_docs)}' if a.limit_docs else ''), params)
    docs = cur.fetchall()

    os.makedirs(os.path.join(a.out, 'index'), exist_ok=True)
    paths = {l: os.path.join(a.out, 'index', f'hansard-{l}-{a.part}.sqlite') for l in langs}
    if not a.pages_only:
        for p in paths.values():                   # always a fresh file: built as .tmp, renamed when complete
            if os.path.exists(p + '.tmp'):
                os.remove(p + '.tmp')
    idx = {} if a.pages_only else {l: open_index(p + '.tmp') for l, p in paths.items()}
    for con in idx.values():
        con.execute('BEGIN')

    n_st = 0
    day, n_day = None, 0
    docs.sort(key=lambda d: (d['date'], d['document_type'] != 'D', d['id']))
    for i, d in enumerate(docs, 1):
        if d['date'] != day:
            day, n_day = d['date'], 0
        kind, path, committee, meeting_no = doc_info(d, committees, meetings)
        cur.execute('SELECT id, time, politician_id, member_id, bill_debated_id, procedural, '
                    'h1_en, h2_en, h1_fr, h2_fr, who_en, who_fr, who_context_en, who_context_fr, content_en, content_fr '
                    'FROM op_hansards_statement WHERE document_id = %s ORDER BY sequence, id', [d['id']])
        stmts = cur.fetchall()
        n_st += len(stmts)
        for l in langs:
            con = idx.get(l)
            rows = []
            n = n_day
            for s in stmts:
                n += 1
                rid = rid_base(d['date']) + n
                body_html, body_txt = clean(s[f'content_{l}'] or s[f'content_{"en" if l == "fr" else "fr"}'])
                party = None
                if s['member_id'] and member_party.get(s['member_id']):
                    p = parties.get(member_party[s['member_id']])
                    party = p and (p[f'short_name_{l}'] or p['short_name_en'])
                who = s[f'who_{l}'] or s['who_en']
                rows.append({'id': s['id'], 'time': s['time'], 'politician_id': s['politician_id'], 'who': who,
                             'ctx': s[f'who_context_{l}'] or s['who_context_en'], 'procedural': s['procedural'],
                             'party': party,
                             'h1': s[f'h1_{l}'] or s['h1_en'], 'h2': s[f'h2_{l}'] or s['h2_en'], 'html': body_html})
                if con is None:
                    continue
                con.execute('INSERT INTO st(rid, id, doc, kind, date, pol, party, bill, who, topic) '
                            'VALUES (?,?,?,?,?,?,?,?,?,?)',
                            (rid, s['id'], d['id'], kind, d['date'].isoformat(), s['politician_id'], party,
                             s['bill_debated_id'], who, s[f'h2_{l}'] or s[f'h1_{l}'] or s['h2_en'] or s['h1_en']))
                tags = [tag('kind', kind)]
                if s['politician_id']:
                    tags.append(tag('pol', s['politician_id']))
                if party:
                    tags.append(tag('party', party))
                if s['bill_debated_id']:
                    tags.append(tag('bill', s['bill_debated_id']))
                con.execute('INSERT INTO fts(rowid, body, tags) VALUES (?, ?, ?)', (rid, body_txt, ' '.join(tags)))
            if l == langs[-1]:
                n_day += len(stmts)
            title, page = render(l, d, kind, path, committee, meeting_no, rows, pols)
            if con is not None:
                con.execute('INSERT OR REPLACE INTO doc(id, kind, date, path, title) VALUES (?,?,?,?,?)',
                            (d['id'], kind, d['date'].isoformat(), path, title))
            if not a.no_pages:
                write_gz(os.path.join(a.out, 'site', l, path + '.html.gz'), page)
        if i % 200 == 0:
            for con in idx.values():
                con.execute('COMMIT')
                con.execute('BEGIN')
            el = time.time() - started
            print(f'{i}/{len(docs)} documents, {n_st} statements, {el / 60:.1f} min', flush=True)

    for l, con in idx.items():
        con.execute('COMMIT')
        con.execute('DELETE FROM speaker')
        con.execute('INSERT INTO speaker(pol, name, slug, n) SELECT pol, "", NULL, COUNT(*) FROM st '
                    'WHERE pol IS NOT NULL GROUP BY pol')
        con.executemany('UPDATE speaker SET name = ?, slug = ? WHERE pol = ?',
                        [(p['name'], p['slug'], pid) for pid, p in pols.items()])
        con.execute('DELETE FROM bill')
        used = {r[0] for r in con.execute('SELECT DISTINCT bill FROM st WHERE bill IS NOT NULL')}
        con.executemany('INSERT INTO bill(id, session, number, title) VALUES (?,?,?,?)',
                        [(b, bills[b]['session_id'], bills[b]['number'],
                          bills[b][f'short_title_{l}'] or bills[b][f'name_{l}'] or bills[b]['name_en'])
                         for b in used if b in bills])
        rng = con.execute('SELECT MIN(date), MAX(date), COUNT(*) FROM st').fetchone()
        parties = con.execute('SELECT party, COUNT(*) FROM st WHERE party IS NOT NULL GROUP BY party').fetchall()
        con.executemany('INSERT OR REPLACE INTO meta(k, v) VALUES (?, ?)', [
            ('built', dt.datetime.now(dt.timezone.utc).isoformat(timespec='seconds')), ('lang', l),
            ('part', a.part), ('cutoff', cutoff),
            ('first_date', rng[0]), ('last_date', rng[1]), ('statements', str(rng[2])),
            ('parties', json.dumps(dict(parties), ensure_ascii=False)), ('rid_epoch', EPOCH.isoformat()),
            ('rid_day', str(RID_DAY))])
        con.commit()
        print(f'{l}: optimising the index', flush=True)
        con.execute("INSERT INTO fts(fts) VALUES('optimize')")
        con.commit()
        con.execute('VACUUM')
        con.close()
        os.replace(paths[l] + '.tmp', paths[l])
    print(f'done: {len(docs)} documents, {n_st} statements, {(time.time() - started) / 60:.1f} min', flush=True)


if __name__ == '__main__':
    sys.exit(main())
