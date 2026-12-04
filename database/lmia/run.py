#!/usr/bin/env python3
"""govdata.ca LMIA pipeline.

  run.sh fetch [--all]    download new or changed ESDC employer-list files and load them (--all: reload everything)
  run.sh employers        clean employer names, assign employer ids, rebuild employer totals and locations
  run.sh status           files and row counts by outcome and period
"""
import sys
import traceback

from govdata_lmia import employers, fetch, load, parse
from govdata_lmia.config import load_config


def cmd_fetch(cfg, reload_all: bool) -> int:
    con = load.connect(cfg)
    with con.cursor() as cur:
        have = load.known(cur)
    failures = 0
    for res in sorted(fetch.resources(cfg), key=lambda r: (r['outcome'], r['name'])):
        prev = have.get(res['id'])
        if prev and not reload_all and prev[0] == res['last_modified'][:19]:
            continue
        try:
            period = parse.period_of(res['name'], res['url'])
            path, sha = fetch.download(res, cfg)
            if prev and prev[1] == sha and not reload_all:
                continue
            dup = load.duplicate_of(con, res, sha, period)
            if dup:
                load.replace_file(con, res, period, sha, [], 'duplicate',
                                  f'Byte-identical to the {dup} file; rows not loaded so they are not counted twice.')
                print(f"{res['outcome']:8} {period[0]:7} DUPLICATE of {dup}: not loaded", flush=True)
                continue
            rows, st = parse.parse_file(str(path))
            if not rows:
                raise ValueError('no rows parsed')
            n = load.replace_file(con, res, period, sha, rows)
            print(f"{res['outcome']:8} {period[0]:7} {n:7,} rows  positions {sum(r['positions'] for r in rows):8,}  {st}", flush=True)
        except Exception as e:  # one bad file must not stop the others
            failures += 1
            con.rollback()
            print(f"FAILED {res['outcome']} {res['name'][:60]}: {e}", file=sys.stderr, flush=True)
            traceback.print_exc(limit=2)
    return 1 if failures else 0


def cmd_status(cfg) -> int:
    con = load.connect(cfg)
    with con.cursor() as cur:
        cur.execute('SELECT outcome, COUNT(*), SUM(rows_loaded), MIN(period), MAX(period) FROM lmia_files GROUP BY outcome')
        for r in cur.fetchall():
            print(f'{r[0]:8} files {r[1]:3}  rows {int(r[2]):9,}  {r[3]} to {r[4]}')
    return 0


def main(argv):
    cfg = load_config()
    cmd = argv[1] if len(argv) > 1 else 'status'
    if cmd == 'fetch':
        return cmd_fetch(cfg, '--all' in argv)
    if cmd == 'status':
        return cmd_status(cfg)
    if cmd == 'employers':
        print(employers.build(load.connect(cfg)))
        return 0
    print(__doc__)
    return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv))
