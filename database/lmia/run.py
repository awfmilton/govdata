#!/usr/bin/env python3
"""govdata.ca LMIA pipeline.

  run.sh fetch [--all]    download new or changed ESDC employer-list files and load them (--all: reload everything)
  run.sh employers        clean employer names, assign employer ids, rebuild employer totals and locations
  run.sh aggregate        summary tables, page payloads and map tile inputs (after employers)
  run.sh refresh          fetch, then employers, persons (rule pass) and aggregate when anything new was loaded (the timer runs this)
  run.sh persons [--apply F]  sole-proprietor flag: rule pass for unchecked employers, or apply the name check's answers
  run.sh registry [--names|--corpcan|--orgbook]  names as ESDC lists them, and open registry records with those names
  run.sh noncompliant     IRCC's list of employers found non-compliant (also run by refresh)
  run.sh status           files and row counts by outcome and period
"""
import sys
import traceback

from govdata_lmia import aggregate, employers, fetch, links, load, noncompliant, parse, persons, registry
from govdata_lmia.config import load_config


def cmd_fetch(cfg, reload_all: bool) -> tuple[int, int]:
    """Returns (exit code, files loaded or changed)."""
    con = load.connect(cfg)
    changed = 0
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
                changed += 1
                continue
            rows, st = parse.parse_file(str(path))
            if not rows:
                raise ValueError('no rows parsed')
            n = load.replace_file(con, res, period, sha, rows)
            changed += 1
            print(f"{res['outcome']:8} {period[0]:7} {n:7,} rows  positions {sum(r['positions'] for r in rows):8,}  {st}", flush=True)
        except Exception as e:  # one bad file must not stop the others
            failures += 1
            con.rollback()
            print(f"FAILED {res['outcome']} {res['name'][:60]}: {e}", file=sys.stderr, flush=True)
            traceback.print_exc(limit=2)
    return (1 if failures else 0), changed


def cmd_aggregate(cfg) -> int:
    print(aggregate.build(load.connect(cfg), cfg.out_dir, load.connect(cfg)), flush=True)
    print('links', links.build(load.connect(cfg)), flush=True)
    return 0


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
        return cmd_fetch(cfg, '--all' in argv)[0]
    if cmd == 'aggregate':
        return cmd_aggregate(cfg)
    if cmd == 'refresh':
        rc, changed = cmd_fetch(cfg, False)
        if changed or '--force' in argv:
            print(employers.build(load.connect(cfg)), flush=True)
            print('persons', persons.rules(load.connect(cfg), cfg.out_dir), flush=True)
            cmd_aggregate(cfg)
        else:
            print('nothing new: summaries unchanged', flush=True)
        # Registry records (Corporations Canada files change daily; OrgBook BC a batch of names a week).
        try:
            print('registry', registry.build(load.connect(cfg), cfg), flush=True)
        except Exception as e:
            print(f'FAILED registry: {e}', file=sys.stderr, flush=True)
            rc = 1
        # IRCC's non-compliant employers list changes on its own schedule: checked every week.
        try:
            print('noncompliant', noncompliant.load(load.connect(cfg), cfg), flush=True)
        except Exception as e:
            print(f'FAILED noncompliant: {e}', file=sys.stderr, flush=True)
            rc = 1
        return rc
    if cmd == 'status':
        return cmd_status(cfg)
    if cmd == 'persons':
        if '--apply' in argv:
            print(persons.apply(load.connect(cfg), argv[argv.index('--apply') + 1]))
        else:
            print(persons.rules(load.connect(cfg), cfg.out_dir))
        return 0
    if cmd == 'registry':
        con = load.connect(cfg)
        if '--names' in argv:
            print(registry.names(con))
        elif '--orgbook' in argv:
            print(registry.orgbook(con, cfg))
        elif '--corpcan' in argv:
            print(registry.corpcan(con, cfg))
        else:
            print(registry.build(con, cfg))
        return 0
    if cmd == 'noncompliant':
        print(noncompliant.load(load.connect(cfg), cfg))
        return 0
    if cmd == 'links':
        print(links.build(load.connect(cfg)))
        return 0
    if cmd == 'employers':
        print(employers.build(load.connect(cfg)))
        return 0
    print(__doc__)
    return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv))
