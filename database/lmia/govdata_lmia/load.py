"""Load parsed files into grantconts.lmia_files / lmia_rows. A file is replaced inside one transaction."""
import datetime

import pymysql

from .config import Config

COLS = ['file_id', 'row_no', 'outcome', 'year', 'quarter', 'span_quarters', 'province', 'stream', 'employer_raw', 'address_raw', 'city',
        'postal_code', 'fsa', 'foreign_address', 'noc_version', 'noc_code', 'noc_title', 'incorporate_status', 'lmias', 'positions']


def connect(cfg: Config):
    return pymysql.connect(unix_socket=cfg.db_socket, user=cfg.db_user, password=cfg.db_pass, database=cfg.db_name,
                           charset='utf8mb4', autocommit=False)


def known(cur) -> dict:
    cur.execute('SELECT resource_id, last_modified, sha256 FROM lmia_files')
    return {r[0]: (str(r[1] or '')[:19].replace(' ', 'T'), r[2]) for r in cur.fetchall()}


def duplicate_of(con, res: dict, sha: str, period: tuple):
    """When ESDC re-posts an old file under a newer quarter, the EARLIER period is the original and the later one the
    copy. Returns the original's period when this file is the copy. When this file is the original and a later copy
    was loaded first, the copy is marked duplicate (its rows removed) and None is returned so this file loads."""
    with con.cursor() as cur:
        cur.execute('SELECT id, period, year, quarter FROM lmia_files WHERE sha256=%s AND outcome=%s AND resource_id<>%s',
                    (sha, res['outcome'], res['id']))
        others = cur.fetchall()
        for oid, operiod, oyear, oquarter in others:
            if (oyear, oquarter) < (period[1], period[2]):
                return operiod
        for oid, operiod, oyear, oquarter in others:
            cur.execute('DELETE FROM lmia_rows WHERE file_id=%s', (oid,))
            cur.execute("UPDATE lmia_files SET status='duplicate', rows_loaded=0, note=%s WHERE id=%s",
                        (f'Byte-identical to the {period[0]} file; rows not loaded so they are not counted twice.', oid))
    con.commit()
    return None


def replace_file(con, res: dict, period: tuple, sha: str, rows: list[dict], status: str = 'loaded', note: str = None) -> int:
    per, year, quarter, span = period
    if status != 'loaded':
        rows = []
    now = datetime.datetime.utcnow().replace(microsecond=0)
    lm = res['last_modified'].replace('T', ' ') or None
    with con.cursor() as cur:
        cur.execute('SELECT id FROM lmia_files WHERE resource_id=%s', (res['id'],))
        got = cur.fetchone()
        if got:
            fid = got[0]
            cur.execute('DELETE FROM lmia_rows WHERE file_id=%s', (fid,))
            cur.execute('UPDATE lmia_files SET outcome=%s, period=%s, year=%s, quarter=%s, span_quarters=%s, status=%s, note=%s, '
                        'url=%s, last_modified=%s, sha256=%s, title=%s, rows_loaded=%s, loaded_at=%s WHERE id=%s',
                        (res['outcome'], per, year, quarter, span, status, note, res['url'], lm, sha, res['name'][:400], len(rows), now, fid))
        else:
            cur.execute('INSERT INTO lmia_files (outcome, period, year, quarter, span_quarters, status, note, resource_id, url, '
                        'last_modified, sha256, title, rows_loaded, loaded_at) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)',
                        (res['outcome'], per, year, quarter, span, status, note, res['id'], res['url'], lm, sha, res['name'][:400], len(rows), now))
            fid = cur.lastrowid
        sql = f"INSERT INTO lmia_rows ({','.join(COLS)}) VALUES ({','.join(['%s'] * len(COLS))})"
        batch = []
        for r in rows:
            batch.append((fid, r['row_no'], res['outcome'], year, quarter, span, r['province'], r['stream'], r['employer_raw'],
                          r['address_raw'], r['city'], r['postal_code'], r['fsa'], r['foreign_address'], r['noc_version'], r['noc_code'], r['noc_title'],
                          r['incorporate_status'], r['lmias'], r['positions']))
            if len(batch) >= 2000:
                cur.executemany(sql, batch)
                batch = []
        if batch:
            cur.executemany(sql, batch)
    con.commit()
    return len(rows)
