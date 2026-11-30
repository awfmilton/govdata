#!/usr/bin/env python3
"""Weekly Hansard update: new sittings into grantconts, then a rebuild and upload of hansard.govdata.ca.

Runs after the Saturday govdata-imm-parl job (systemd: govdata-hansard-update.service, chained by a drop-in on
govdata-imm-parl.service). Steps:

  1. Download openparliament.ca's dump only if it changed (ETag; the publisher refreshes it on the 1st of each
     month, so most weeks this stops here with "not modified").
  2. Upsert, by id, the Hansard tables from it: sittings (hansards_document), statements (new ones, and those of
     sittings from the last --recent-days days, which openparliament sometimes corrects), the statement links, and
     the small reference tables the pages join (politicians, members, parties, sessions, bills, committees,
     meetings, ridings). Root over the unix socket, sql_log_bin=0 (no replica; see load_statements.py).
  3. Rebuild the current-Parliament index and pages (build_site.py --part current). If a new Parliament has started
     since the archive was built, rebuild the archive too (once per election).
  4. Upload with rsync over the deploy key (ssh host alias "hansard-deploy" in /root/.ssh/config, forced to
     rrsync -wo ~/hansard-deploy on DreamHost). rsync writes each file under a temporary name and renames it, and
     --delay-updates renames them all at the end, so search never sees a half-written index.
  5. Rebuild the per-MP links on govdata.ca MP pages (mp_links.py: votes beside statements, lobbying beside later
     statements naming the organisation or bill).
  6. Record the ETag and delete the downloaded dump (1.5 GB).

    python3 update.py                  # the weekly run
    python3 update.py --force          # load even if the ETag is unchanged
    python3 update.py --dump FILE      # use a dump already on disk (it is not deleted)
    python3 update.py --no-push        # build but do not upload
"""

import argparse
import bz2
import datetime as dt
import json
import os
import re
import sqlite3
import subprocess
import sys
import time
import urllib.error
import urllib.request

import pymysql

HERE = os.path.dirname(os.path.abspath(__file__))
STATE_DIR = '/var/lib/govdata-hansard'
BUILD_DIR = os.path.join(STATE_DIR, 'build')
STATE_FILE = os.path.join(STATE_DIR, 'update-state.json')
DUMP_URL = 'https://openparliament.ca/media/openparliament.public.sql.bz2'
PUSH_HOST = 'hansard-deploy'

# Reference tables: small, upserted whole. Statement tables: filtered (see load()).
REFERENCE = ['core_party', 'core_session', 'core_riding', 'core_politician', 'core_electedmember', 'bills_bill',
             'committees_committee', 'committees_committeemeeting', 'hansards_document']
LINKS = ['hansards_statement_bills', 'hansards_statement_mentioned_politicians']
STATEMENTS = 'hansards_statement'
ESC = re.compile(r'\\(.)')
UNESC = {'n': '\n', 't': '\t', 'r': '\r', '\\': '\\', 'b': '\b', 'f': '\f', 'v': '\v'}


def log(*a):
    print(time.strftime('%H:%M:%S'), *a, flush=True)


def decode(field):
    if field == '\\N':
        return None
    return ESC.sub(lambda m: UNESC.get(m.group(1), m.group(1)), field) if '\\' in field else field


def load_state():
    try:
        with open(STATE_FILE) as f:
            return json.load(f)
    except FileNotFoundError:
        return {}


def save_state(st):
    tmp = STATE_FILE + '.tmp'
    with open(tmp, 'w') as f:
        json.dump(st, f, indent=1)
    os.replace(tmp, STATE_FILE)


def download(state, force):
    """-> (path, etag) of a fresh dump, or None when the publisher says it has not changed."""
    req = urllib.request.Request(DUMP_URL, headers={'User-Agent': 'govdata.ca hansard updater (+https://www.govdata.ca)'})
    if state.get('etag') and not force:
        req.add_header('If-None-Match', state['etag'])
    os.makedirs(os.path.join(STATE_DIR, 'incoming'), exist_ok=True)
    path = os.path.join(STATE_DIR, 'incoming', 'openparliament.public.sql.bz2')
    try:
        resp = urllib.request.urlopen(req, timeout=120)
    except urllib.error.HTTPError as e:
        if e.code == 304:
            return None
        raise
    etag, size = resp.headers.get('ETag'), int(resp.headers.get('Content-Length') or 0)
    got = 0
    with open(path + '.part', 'wb') as f:
        while True:
            chunk = resp.read(1 << 20)
            if not chunk:
                break
            f.write(chunk)
            got += len(chunk)
    if size and got != size:
        raise RuntimeError(f'download incomplete: {got} of {size} bytes')
    os.replace(path + '.part', path)
    log(f'downloaded {got / 1e9:.2f} GB, ETag {etag}')
    return path, etag


def column_types(cur, table):
    cur.execute('SELECT column_name, data_type, column_type FROM information_schema.columns '
                'WHERE table_schema = DATABASE() AND table_name = %s', (table,))
    return {r[0]: (r[1], r[2]) for r in cur.fetchall()}


def converter(types):
    def conv(col, v):
        if v is None:
            return None
        data_type, column_type = types[col]
        if column_type.startswith('tinyint(1)'):
            return 1 if v in ('t', 'true', '1') else 0
        if data_type in ('int', 'bigint', 'smallint', 'mediumint', 'tinyint'):
            return int(v)
        if data_type in ('datetime', 'timestamp'):
            return v[:19]
        if data_type == 'date':
            return v[:10]
        return v
    return conv


def load(dump, recent_days):
    """Single pass over the dump; upsert the wanted COPY blocks. Returns {table: rows upserted}."""
    conn = pymysql.connect(unix_socket='/var/run/mysqld/mysqld.sock', user='root', database='grantconts',
                           charset='utf8mb4', autocommit=False)
    cur = conn.cursor()
    cur.execute('SET SESSION sql_log_bin = 0')
    cur.execute('SELECT COALESCE(MAX(id), 0) FROM op_hansards_statement')
    max_stmt = cur.fetchone()[0]
    since = dt.date.today() - dt.timedelta(days=recent_days)
    cur.execute('SELECT id FROM op_hansards_document WHERE date >= %s', (since,))
    recent_docs = {r[0] for r in cur.fetchall()}
    log(f'statements: new ones (id > {max_stmt}) and those of {len(recent_docs)} sittings since {since}')

    wanted = set(REFERENCE) | set(LINKS) | {STATEMENTS}
    counts, table, cols, keep, conv, batch, filt = {}, None, None, None, None, [], None

    def flush():
        nonlocal batch
        if batch:
            names = ','.join(f'`{c}`' for c in keep)
            upd = ','.join(f'`{c}`=VALUES(`{c}`)' for c in keep if c != 'id')
            cur.executemany(f'INSERT INTO `op_{table}` ({names}) VALUES ({",".join(["%s"] * len(keep))}) '
                            f'ON DUPLICATE KEY UPDATE {upd}', batch)
            conn.commit()
            batch = []

    with bz2.open(dump, 'rt', encoding='utf-8', errors='strict') as f:
        for line in f:
            if table is None:
                m = re.match(r'COPY public\.(\w+) \((.*)\) FROM stdin;', line)
                if m and m.group(1) in wanted:
                    table = m.group(1)
                    cols = [c.strip().strip('"') for c in m.group(2).split(',')]
                    types = column_types(cur, f'op_{table}')
                    if not types:
                        sys.exit(f'op_{table} does not exist')
                    extra = [c for c in cols if c not in types]
                    if extra and table == STATEMENTS:
                        sys.exit(f'dump has statement columns the table lacks: {extra}')
                    if extra:
                        log(f'op_{table}: ignoring new columns {extra}')
                    keep = [c for c in cols if c in types]
                    idx = [cols.index(c) for c in keep]
                    conv = converter(types)
                    counts[table] = 0
                    if table == STATEMENTS:
                        i_id, i_doc = cols.index('id'), cols.index('document_id')
                        filt = lambda r: int(r[i_id]) > max_stmt or int(r[i_doc]) in recent_docs
                    else:
                        filt = None
                continue
            if line.startswith('\\.'):
                flush()
                log(f'op_{table}: {counts[table]:,} rows upserted')
                table = None
                if not (wanted - set(counts)):
                    break                                  # every wanted block seen: stop reading
                continue
            raw = line.rstrip('\n').split('\t')
            if len(raw) != len(cols):
                sys.exit(f'op_{table}: a row has {len(raw)} fields, expected {len(cols)}')
            if filt and not filt(raw):
                continue
            batch.append(tuple(conv(c, decode(raw[i])) for c, i in zip(keep, idx)))
            counts[table] += 1
            if len(batch) >= 400:
                flush()
    missing = wanted - set(counts)
    if missing:
        sys.exit(f'dump lacks COPY blocks for {sorted(missing)}')
    cur.execute('SELECT COUNT(*), MAX(date) FROM op_hansards_document')
    log('sittings now:', cur.fetchone())
    conn.close()
    return counts


def latest_parliament_start():
    conn = pymysql.connect(unix_socket='/var/run/mysqld/mysqld.sock', user='root', database='grantconts')
    cur = conn.cursor()
    cur.execute("SELECT MIN(start) FROM op_core_session WHERE SUBSTRING_INDEX(id, '-', 1) = "
                "(SELECT SUBSTRING_INDEX(id, '-', 1) FROM op_core_session ORDER BY start DESC LIMIT 1)")
    v = cur.fetchone()[0]
    conn.close()
    return v.isoformat()


def archive_cutoff():
    p = os.path.join(BUILD_DIR, 'index', 'hansard-en-archive.sqlite')
    if not os.path.exists(p):
        return None
    con = sqlite3.connect(f'file:{p}?mode=ro', uri=True)
    row = con.execute("SELECT v FROM meta WHERE k = 'cutoff'").fetchone()
    con.close()
    return row[0] if row else None


def run(cmd):
    log('$', ' '.join(cmd))
    subprocess.run(cmd, check=True)


def build_and_push(push):
    builder = [sys.executable, '-u', os.path.join(HERE, 'build_site.py'), '--out', BUILD_DIR]
    run(builder + ['--part', 'current'])
    files = ['hansard-en-current.sqlite', 'hansard-fr-current.sqlite']
    cutoff, built_with = latest_parliament_start(), archive_cutoff()
    if built_with != cutoff:
        log(f'new Parliament (archive cut at {built_with}, Parliament began {cutoff}): rebuilding the archive')
        run(builder + ['--part', 'archive', '--no-pages'])
        files += ['hansard-en-archive.sqlite', 'hansard-fr-archive.sqlite']
    if not push:
        log('--no-push: built, not uploaded')
        return
    run(['rsync', '-a', '--info=stats1', os.path.join(BUILD_DIR, 'site') + '/', f'{PUSH_HOST}:site/'])
    run(['rsync', '-a', '--delay-updates', '--info=stats1'] + [os.path.join(BUILD_DIR, 'index', f) for f in files]
        + [f'{PUSH_HOST}:index/'])


def mp_links():
    """Per-MP votes/statements/lobbying payloads for govdata.ca MP pages (grantconts.mp_hansard_report)."""
    run([sys.executable, '-u', os.path.join(HERE, 'mp_links.py'), '--index-dir', os.path.join(BUILD_DIR, 'index')])


def ai_catalog():
    """Refresh the schema catalog (AI search) and the value dictionary (plain-English search), database/ai/."""
    for script in ('build_catalog.py', 'build_nlp_dictionary.py'):   # schema catalog (AI) and value dictionary (plain-English)
        path = os.path.join('/opt/govdata-ai', script)
        if os.path.exists(path):
            run([sys.executable, '-u', path])


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--force', action='store_true')
    ap.add_argument('--dump')
    ap.add_argument('--no-push', action='store_true')
    ap.add_argument('--recent-days', type=int, default=120)
    a = ap.parse_args()
    state = load_state()
    t0 = time.time()
    if a.dump:
        got = (a.dump, None)
    else:
        got = download(state, a.force)
        if got is None:
            log('openparliament dump not modified since', state.get('loaded_at'), '- nothing new for Hansard')
            ai_catalog()                                   # the schema catalog follows every table, not just Hansard
            state['checked_at'] = dt.datetime.now(dt.timezone.utc).isoformat(timespec='seconds')
            save_state(state)
            return 0
    path, etag = got
    counts = load(path, a.recent_days)
    build_and_push(not a.no_push)
    mp_links()
    ai_catalog()
    now = dt.datetime.now(dt.timezone.utc).isoformat(timespec='seconds')
    state.update({'checked_at': now, 'loaded_at': now, 'rows': counts})
    if etag:
        state['etag'] = etag
    save_state(state)
    if not a.dump:
        os.remove(path)
        log('deleted the downloaded dump')
    log(f'done in {(time.time() - t0) / 60:.1f} min')
    return 0


if __name__ == '__main__':
    sys.exit(main())
