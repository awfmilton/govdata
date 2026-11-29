#!/usr/bin/env python3
"""Load the Hansard statements (full text, English and French) from the openparliament.ca dump into
grantconts.op_hansards_statement.

The statements were left out of the November 2026 rebuild (the site did not read them). They are back so the
debates can be read and searched: the database is the source of truth; search runs from an index built from it on
the hansard.govdata.ca DreamHost site, never against this server (docs/handoff/2026-11-28-countries-aid-hansard.md).

Run on govdata-serving as root (unix socket):
    python3 database/hansard/load_statements.py --dump /var/lib/govdata-hansard/openparliament.public.sql.bz2
Idempotent: INSERT ... ON DUPLICATE KEY UPDATE by statement id, so a newer dump updates and adds rows.

The session writes no binary log (sql_log_bin=0): the server has no replica, its binlogs are kept 30 days, and a
12 GB load would double the disk it uses. Secondary indexes are added after the load (faster than maintaining
them row by row).
"""

import argparse
import bz2
import re
import sys
import time

import pymysql

TABLE = 'op_hansards_statement'
DDL = f"""CREATE TABLE IF NOT EXISTS `{TABLE}` (
  `id` INT NOT NULL,
  `document_id` INT NOT NULL,
  `time` DATETIME NULL,
  `h1_en` VARCHAR(500) NULL, `h2_en` VARCHAR(500) NULL, `h3_en` VARCHAR(500) NULL,
  `h1_fr` VARCHAR(500) NULL, `h2_fr` VARCHAR(500) NULL, `h3_fr` VARCHAR(500) NULL,
  `member_id` INT NULL,
  `politician_id` INT NULL,
  `who_hocid` INT NULL,
  `who_en` VARCHAR(500) NULL, `who_fr` VARCHAR(500) NULL,
  `who_context_en` VARCHAR(500) NULL, `who_context_fr` VARCHAR(500) NULL,
  `content_en` LONGTEXT NULL,
  `content_fr` LONGTEXT NULL,
  `sequence` INT NULL,
  `wordcount` INT NULL,
  `wordcount_en` INT NULL,
  `procedural` TINYINT(1) NULL,
  `statement_type` VARCHAR(50) NULL,
  `written_question` VARCHAR(10) NULL,
  `source_id` VARCHAR(64) NULL,
  `slug` VARCHAR(150) NULL,
  `urlcache` VARCHAR(300) NULL,
  `bill_debate_stage` VARCHAR(20) NULL,
  `bill_debated_id` INT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC"""
INDEXES = [('idx_document_id', 'document_id'), ('idx_politician_id', 'politician_id'), ('idx_member_id', 'member_id'),
           ('idx_bill_debated_id', 'bill_debated_id'), ('idx_time', 'time'), ('idx_slug', 'slug'), ('idx_source_id', 'source_id')]
INT_COLS = {'id', 'document_id', 'member_id', 'politician_id', 'who_hocid', 'sequence', 'wordcount', 'wordcount_en',
            'bill_debated_id'}
BOOL_COLS = {'procedural'}
ESC = re.compile(r'\\(.)')
UNESC = {'n': '\n', 't': '\t', 'r': '\r', '\\': '\\', 'b': '\b', 'f': '\f', 'v': '\v'}


def decode(field: str):
    """PostgreSQL COPY text format: \\N is NULL; backslash escapes."""
    if field == '\\N':
        return None
    return ESC.sub(lambda m: UNESC.get(m.group(1), m.group(1)), field) if '\\' in field else field


def convert(col: str, v):
    if v is None:
        return None
    if col in INT_COLS:
        return int(v)
    if col in BOOL_COLS:
        return 1 if v in ('t', 'true', '1') else 0
    if col == 'time':
        return v[:19]                                  # '2006-04-04 10:00:00[+00]' -> DATETIME
    return v


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--dump', required=True)
    ap.add_argument('--batch', type=int, default=400)
    a = ap.parse_args()
    conn = pymysql.connect(unix_socket='/var/run/mysqld/mysqld.sock', user='root', database='grantconts',
                           charset='utf8mb4', autocommit=False)
    cur = conn.cursor()
    cur.execute('SET SESSION sql_log_bin = 0')
    cur.execute(DDL)
    cur.execute(f'SHOW COLUMNS FROM `{TABLE}`')
    have = {r[0] for r in cur.fetchall()}
    cols = keep = None
    n = 0
    t0 = time.time()
    batch = []

    def flush():
        nonlocal batch
        if not batch:
            return
        names = ','.join(f'`{c}`' for c in keep)
        upd = ','.join(f'`{c}`=VALUES(`{c}`)' for c in keep if c != 'id')
        cur.executemany(f'INSERT INTO `{TABLE}` ({names}) VALUES ({",".join(["%s"] * len(keep))}) ON DUPLICATE KEY UPDATE {upd}', batch)
        conn.commit()
        batch = []

    with bz2.open(a.dump, 'rt', encoding='utf-8', errors='strict') as f:
        for line in f:
            if cols is None:
                m = re.match(r'COPY public\.hansards_statement \((.*)\) FROM stdin;', line)
                if m:
                    cols = [c.strip().strip('"') for c in m.group(1).split(',')]
                    missing = [c for c in cols if c not in have]
                    if missing:
                        sys.exit(f'dump has columns the table lacks: {missing}')
                    keep = cols
                    print('columns:', cols, flush=True)
                continue
            if line.startswith('\\.'):
                break
            fields = line.rstrip('\n').split('\t')
            if len(fields) != len(cols):
                sys.exit(f'row {n + 1}: {len(fields)} fields, expected {len(cols)}')
            batch.append(tuple(convert(c, decode(v)) for c, v in zip(cols, fields)))
            n += 1
            if len(batch) >= a.batch:
                flush()
            if n % 100000 == 0:
                print(f'{n:,} rows  {time.time() - t0:,.0f}s', flush=True)
    flush()
    if cols is None:
        sys.exit('no hansards_statement COPY block in the dump')
    print(f'loaded {n:,} rows in {time.time() - t0:,.0f}s; adding indexes', flush=True)
    cur.execute(f'SHOW INDEX FROM `{TABLE}`')
    existing = {r[2] for r in cur.fetchall()}
    add = [f'ADD INDEX `{name}` (`{col}`)' for name, col in INDEXES if name not in existing]
    if add:
        cur.execute(f'ALTER TABLE `{TABLE}` ' + ', '.join(add))
    cur.execute(f'SELECT COUNT(*), MIN(`time`), MAX(`time`), SUM(content_en IS NOT NULL), SUM(content_fr IS NOT NULL) FROM `{TABLE}`')
    print('table:', cur.fetchone(), f'({time.time() - t0:,.0f}s)', flush=True)
    print('DONE', flush=True)


if __name__ == '__main__':
    main()
