#!/usr/bin/env python3
"""Build the plain-English search dictionary (grantconts.nlp_dictionary): every distinct name, title, organisation,
supplier, place, party, institution and subject value in every table, with the table and column it came from and
how many rows carry it. Plain-English search (publictech-core/inc/class-nlp-search.php) looks words up here with
one indexed query, then reads the matching rows from the source table.

What is left out on purpose: free text (descriptions, Hansard content, notes, JSON), contact details (email, phone,
fax, street address, URL, postal code), internal tables (staging, audit, ai_, cached page payloads, correction
history, backups). Hansard text is searched on hansard.govdata.ca instead.

Run on govdata-serving as root (unix socket), weekly after the loads; builds nlp_dictionary_new and swaps it in:
    python3 database/ai/build_nlp_dictionary.py
"""

import re
import sys
import time
import unicodedata

import pymysql

DB = 'grantconts'
INCLUDE = re.compile(r'(name|_nm|nm_|title|subject|program|prog_|riding|district|org|supplier|vendor|payee|city|ville|'
                     r'country|pays|province|party|caucus|institution|department|dept|owner|recipient|client|registrant|'
                     r'purpose|role|position|poste|committee|bill|number_code|slug|category|sector|topic|destination|'
                     r'beneficiar|lbbyst|firm|employer|label|kind|population|basis|traveller|member|sponsor|status)', re.I)
EXCLUDE = re.compile(r'(email|phone|tel_|_tel|fax|address|adresse|street|rue_|url|postal|post_code|raw|json|content|'
                     r'notes|password|hash|token|^description|_description|desc_|_desc$)', re.I)
SKIP_TABLES = re.compile(r'^(ai_|audit_|staging|cty_report|mp_hansard_report|corrections|nlp_dictionary|'
                         r'op_hansards_statement$|.*_backup$|.*_bak$)')
TEXT_TYPES = ('char', 'varchar', 'text', 'tinytext', 'mediumtext', 'longtext', 'enum')
MAX_PER_COLUMN = 3_000_000


def fold(s):
    s = unicodedata.normalize('NFKD', s).encode('ascii', 'ignore').decode().lower()
    return re.sub(r'\s+', ' ', re.sub(r'[^a-z0-9&\'\- ]+', ' ', s)).strip()


def main():
    t0 = time.time()
    db = pymysql.connect(unix_socket='/var/run/mysqld/mysqld.sock', user='root', database=DB, charset='utf8mb4')
    cur = db.cursor()
    cur.execute('SET SESSION sql_log_bin = 0')
    cur.execute("SELECT c.table_name, c.column_name, c.data_type FROM information_schema.columns c "
                "JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name "
                "WHERE c.table_schema = %s AND t.table_type = 'BASE TABLE' ORDER BY c.table_name, c.ordinal_position", (DB,))
    targets = [(t, c) for t, c, dt in cur.fetchall()
               if dt in TEXT_TYPES and not SKIP_TABLES.match(t) and INCLUDE.search(c) and not EXCLUDE.search(c)]
    print(f'{len(targets)} columns in {len({t for t, _ in targets})} tables', flush=True)
    cur.execute('DROP TABLE IF EXISTS nlp_dictionary_new')
    cur.execute("""CREATE TABLE nlp_dictionary_new (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        term VARCHAR(255) NOT NULL, display VARCHAR(255) NOT NULL,
        tbl VARCHAR(64) NOT NULL, col VARCHAR(64) NOT NULL, n INT UNSIGNED NOT NULL
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci""")
    db.commit()
    total = 0
    rdb = pymysql.connect(unix_socket='/var/run/mysqld/mysqld.sock', user='root', database=DB, charset='utf8mb4')
    rdb.cursor().execute('SET SESSION MAX_EXECUTION_TIME = 600000')
    read = rdb.cursor(pymysql.cursors.SSCursor)      # streaming reads need their own connection
    for i, (t, c) in enumerate(targets, 1):
        tc = time.time()
        try:
            read.execute(f"SELECT LEFT(TRIM(`{c}`), 255) v, COUNT(*) n FROM `{t}` WHERE `{c}` IS NOT NULL AND TRIM(`{c}`) <> '' "
                         f"GROUP BY v LIMIT {MAX_PER_COLUMN}")
            batch, n = [], 0
            for v, cnt in read:
                v = str(v)
                term = fold(v)
                if len(term) < 2 or term in ('null', 'none', 'n a', 'na'):
                    continue
                batch.append((term[:255], v[:255], t, c, int(cnt)))
                if len(batch) >= 5000:
                    cur.executemany('INSERT INTO nlp_dictionary_new (term, display, tbl, col, n) VALUES (%s,%s,%s,%s,%s)', batch)
                    n += len(batch)
                    batch = []
            if batch:
                cur.executemany('INSERT INTO nlp_dictionary_new (term, display, tbl, col, n) VALUES (%s,%s,%s,%s,%s)', batch)
                n += len(batch)
            db.commit()
            total += n
            if n or time.time() - tc > 5:
                print(f'  [{i}/{len(targets)}] {t}.{c}: {n:,} values ({time.time() - tc:.0f}s)', flush=True)
        except pymysql.MySQLError as e:
            db.rollback()
            try:
                read.close()
            except Exception:
                pass
            read = rdb.cursor(pymysql.cursors.SSCursor)
            print(f'  [{i}/{len(targets)}] {t}.{c}: skipped ({e.args[-1]})', flush=True)
    print(f'{total:,} values; indexing', flush=True)
    cur.execute('ALTER TABLE nlp_dictionary_new ADD KEY term (term(48)), ADD KEY tbl (tbl, col), ADD FULLTEXT KEY ft (term)')
    cur.execute('DROP TABLE IF EXISTS nlp_dictionary_old')
    cur.execute("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = 'nlp_dictionary'", (DB,))
    if cur.fetchone()[0]:
        cur.execute('RENAME TABLE nlp_dictionary TO nlp_dictionary_old, nlp_dictionary_new TO nlp_dictionary')
        cur.execute('DROP TABLE nlp_dictionary_old')
    else:
        cur.execute('RENAME TABLE nlp_dictionary_new TO nlp_dictionary')
    db.commit()
    cur.execute('SELECT COUNT(*), COUNT(DISTINCT tbl) FROM nlp_dictionary')
    n_vals, n_tbls = cur.fetchone()
    cur.execute("SELECT ROUND((data_length + index_length) / 1e6) FROM information_schema.tables "
                "WHERE table_schema = %s AND table_name = 'nlp_dictionary'", (DB,))
    print('dictionary: %s values from %s tables, %s MB; %.1f min' % (n_vals, n_tbls, cur.fetchone()[0], (time.time() - t0) / 60), flush=True)
    return 0


if __name__ == '__main__':
    sys.exit(main())
