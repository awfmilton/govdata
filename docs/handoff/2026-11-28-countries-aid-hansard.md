# Handoff — govdata.ca: immigration, country pages, foreign aid, and the Hansard plan (2026-11-28)

For the session taking this work over on the remote machine. Everything below is merged to `main` and live unless it
is under **Planned**. The full conversation is in the trajectory file the owner shares with you
(`session-07543b99-redacted.jsonl`, Claude Code format; mcp-manager's trajectory viewer reads it) plus a readable
digest (`session-07543b99-conversation.md`).

## 0. Start here

1. **Owner rules that apply to this work**
   - Hansard text is **free for personal use, always**. Every Hansard page carries a clear note at the top that it is
     and will always be free. Every paid tier carries a note that access to Hansard text is always free. Hansard pages
     must not count toward the anonymous data-page allowance (`Access_Gate`).
   - **Storage decision:** the Hansard text lives in the database (source of truth). Search runs from DreamHost
     (`hansard.govdata.ca`, which the owner is creating), **never** against the database server. English and French.
   - **Schedules follow the publishers, not the calendar** (owner: daily calls are pointless). See §3.
   - Secrets live in the mcp-manager vault, never in plain text or in the repo. Ask before anything outward-facing or
     destructive.
2. **Access**
   - Database server: `ssh govdata-serving` (DigitalOcean droplet **govdata-serving**, id 621500445; MySQL 8, database
     `grantconts`, root by auth_socket). Disk 77 GB.
   - WordPress: `ssh -i ~/.ssh/govdata-dreamhost dh_kf9eyv@iad1-shared-b7-37.dreamhost.com` → `~/govdata.ca` (WP-CLI
     works). Themes: `~/govdata.ca/wp-content/themes/govdata/{publictech-core,publictech-terminal}`. DreamHost's SSH
     sometimes resets connections from residential/NAT64 addresses — wait a minute and retry.
   - The site reads `grantconts` remotely as `pt_read` (SELECT on `grantconts.*`). The loaders write as `imm_load`
     (table-level grants in `database/immigration/grants.sql`; password in `/etc/govdata-imm/env` and the vault,
     credential `infra_db-password_1512d6f5`).
3. **Repo:** `awfmilton/govdata`, branch `main`. GitHub Actions fail at startup account-wide (not our code), so test
   locally: `node --test tests/js/`, `php -l` on changed PHP, and the production browser checks in
   `tests/e2e/countries/` (README there).
4. **Triage hook** (`.claude/hooks/triage-enforce.sh`) blocks edits to JS/PHP unless `.claude/triage.lock` holds a
   `bypass: <reason>` line from the owner. Show the hook's block to the owner verbatim when it fires.

## 1. What was built (PRs #20–#26, all merged and deployed)

| PR | What |
|---|---|
| #20 | Site fixes (stream page, directory filters, NL year queries, riding numbers, party/region archives, 120-day homepage stats TTL) and the immigration data pipeline `database/immigration/` |
| #21 | Country pages: `/countries/` (index + cross-country analysis) and `/country/<slug>/` (243 countries) |
| #22 | `/foreign-aid/` and the **World** menu (Countries · Global Map · Foreign Aid; WP menu 3, items 1280–1283) |
| #23 | Aid in Canadian dollars (GAC Historical Project Data Set + SRIA by country) and official MP birthplaces (Library of Parliament) |
| #24 | Students, temporary workers and refugee claims by country (IRCC temporary residents + IRB) |
| #25 | Wikidata birthplace query split per chamber (a cut-off answer crashed the step) |
| #26 | Loaders scheduled by publication cycle; conditional downloads (ETag/Last-Modified) |

### Data in `grantconts` (all loaded by `database/immigration/run.py`, deployed at `/opt/govdata-imm`)

- **Immigration** `imm_*`: permanent residents by country 1964–now (MP22-1 reports 1964–79 transcribed and checked
  against printed totals; IRCC 1980–2015; IRCC open data 2015+), StatCan series, provenance (`imm_editions`), revisions.
- **Temporary residents** (in `imm_fact`, populations `study_permits`, `work_permits_tfwp|imp|hc`, `*_holders_dec31`):
  IRCC monthly 2015+ and year-end holders 2000+. **Refugee claims** `irb_rpd_claims` (IRB, 2013 → current year, by
  country of alleged persecution; printed Total kept as `country_raw='Total'`).
- **Parliament** `parl_*`: House divisions (38-1+) with every MP's vote, LEGISinfo bills (35-1+), Justice Laws amendment
  history for the immigration acts, immigration-bill tags, Express Entry rounds.
- **Countries**: `imm_country_iso` (reviewed `country_iso.csv`), `cty_oda` (OECD DAC2a), `cty_dac1` (OECD DAC1, CAD),
  `cty_law_tags` / `aid_law_tags` (laws and bills naming a country / about aid), `parl_person_birth` (Wikidata +
  Parlinfo birthplaces), `parl_person_parlinfo`, `aid_hpds` / `aid_sria*` / `aid_files` (GAC, CAD), `cty_report`
  (precomputed page payloads: `index`, `analysis`, `aid`, `country:<slug>`).
- **Hansard text** `op_hansards_statement` — **loaded 2026-11-28** (§2).

### Site code

- `publictech-core/inc/class-country-reports.php` routes `/countries/`, `/country/<slug>/`, `/foreign-aid/`, reads
  `cty_report` (6-hour transients `_transient_pt_cty_*`; purge after a manual rebuild).
- Templates `publictech-terminal/{country-index,country-report,foreign-aid}.php`, script
  `assets/js/country-report.js`, styles `assets/css/country.css`.
- Deploy = `git -c core.autocrlf=false archive` of the changed files → scp → `tar xf` into the theme dir → `php -l`.

### Findings worth knowing

- First MP born in a country vs that country's share of immigrants afterwards: no effect (76 events, −5.8%, p=0.59).
  Aid share −29.8% (41 events, p=0.04) but not confirmed by the fixed-effects check. Association only.
- Countries sending more immigrants also receive more aid (Spearman 0.55, 126 countries).
- Current House: 224 of 336 members' birthplaces known (40 born abroad), 57 asked Parlinfo not to disclose, 55 unknown.

## 2. Hansard — done so far

- **Why it was out:** the 2026-11-14 rebuild's recommendation (accepted by the owner): the site never read the text,
  and with it the serving droplet would have needed more RAM. The full pre-rebuild dump, Hansard included, is in the
  owner's Drive at `Backups/govdata/database/2026-11-14_full-build/` (`grantconts_full-build_2026-11-14.sql.zst`,
  9 parts, 1.84 GB, with SHA256SUMS) — via the `gdrive-legacy:` rclone remote on the owner's PC.
- **Size (measured):** 3,888,727 statements, Jan 1994 – Oct 2026. English 3.07 GB as stored (2.53 GB plain text),
  French 3.00 GB (2.48 GB).
- **Loaded** into `grantconts.op_hansards_statement` from openparliament.ca's dump (downloaded 2026-11-28 to
  `/var/lib/govdata-hansard/openparliament.public.sql.bz2`, 1.47 GB) by `database/hansard/load_statements.py`
  (deployed at `/opt/govdata-hansard/`; root, unix socket, `sql_log_bin=0`, upsert by id, indexes added after).
  Log: `/var/lib/govdata-hansard/load.log`.
  **Verified:** 3,888,727 rows (1994-01-17 → 2026-10-30), every row with English and French text, all 19,368
  sittings joined (0 orphans). Table 13.2 GB on disk (12.6 GB data + 0.5 GB indexes); load took 23 minutes.
  Server disk now 50 of 77 GB used (28 GB free); MySQL directory 43 GB, of which ~18 GB is binary logs (§5). Joins: `document_id` → `op_hansards_document` (sittings),
  `politician_id` → MP tables, `bill_debated_id` → bills; `op_hansards_statement_bills` and
  `_mentioned_politicians` were already in the database.
- The weekly Drive backup (Sundays 08:30 UTC, `/usr/local/sbin/govdata-backup.sh`) now includes the Hansard table:
  expect ~2 GB per weekly dump instead of 385 MB (Drive has 4.8 TB free).

## 3. Schedules (systemd timers on govdata-serving)

| Timer | When (UTC) | Does |
|---|---|---|
| `govdata-imm-refresh` | Mondays 14:30 | IRCC (monthly releases) + StatCan (quarterly) metadata checks; downloads only what changed; rebuilds `cty_report` only if something loaded |
| `govdata-imm-parl` | Saturdays 06:00 | House divisions, LEGISinfo bills, Justice Laws amendments, EE rounds; then rebuilds `cty_report` |
| `govdata-imm-countries` | 1st of month 07:30 | OECD, Wikidata/Parlinfo births, laws naming countries, IRB, GAC aid (304 when unchanged), `cty_report` |
| `govdata-backup` | Sundays 08:30 | encrypted dump to Drive (`kodexcrypt:servers/govdata-serving`) |

**Manual step:** Parlinfo refuses the server's address. To refresh birthplaces, run
`database/immigration/tools/parlinfo_fetch.js` from a workstation and scp the JSONL to
`/var/lib/govdata-imm/raw/parlinfo-import.jsonl`; the monthly run imports it.

## 4. Planned — Hansard on the web (the next session's job)

**Goal:** every speech viewable and searchable, English and French, fast, without touching the database server at
request time.

1. **Owner creates `hansard.govdata.ca` on DreamHost** (in progress on the owner's side). Confirm the docroot path.
2. **Build on govdata-serving** (new `database/hansard/build_site.py`):
   - From `op_hansards_statement` + `op_hansards_document` (+ MP and bill tables for names/links), per language:
     - an **SQLite FTS5** index (`hansard-en.sqlite`, `hansard-fr.sqlite`): one row per statement with plain text
       (HTML stripped), speaker, party at the time, date, sitting, bill; `unicode61 remove_diacritics 2` tokenizer;
       store only what search results need (snippet source, ids) — the text itself is in the pages. Estimate
       1.5–2 GB per language. Build with `PRAGMA journal_mode=OFF`, then `INSERT INTO t(t) VALUES('optimize')`.
     - **static transcript pages**, one per sitting per language (19,388 sittings), pre-compressed `.html.gz`
       (~0.9 GB per language), with stable anchors per statement (`#s<id>`).
   - DreamHost PHP has SQLite 3.45 with FTS5 (checked); its disk is local RAID with 7.2 TB free.
3. **Publish** with `rsync` over SSH from govdata-serving to DreamHost (create a dedicated deploy key; the server can
   reach DreamHost's port 22). Swap index files atomically (upload as `*.new`, then rename).
4. **`hansard.govdata.ca`**: a small PHP endpoint `search.php` (q, lang, speaker, party, date range, bill; JSON with
   snippets; `Cache-Control` for a few minutes; per-IP rate limit), the static pages (long cache), and a search page.
   Top-of-page note: free for personal use, always.
5. **govdata.ca**: `/hansard/` (search UI calling `search.php` from the browser), and links in: MP pages ("speeches in
   the House"), bill pages ("debate on this bill"), country pages ("mentioned in the House" = search for the country
   name). Exempt Hansard from `Access_Gate`. Add the "Hansard text is always free" note to every paid tier (tiers:
   `publictech-core/inc/class-access-tiers.php`, Data Store / pricing templates).
6. **Weekly update**: new sittings into `op_hansards_statement` (ourcommons.ca Hansard XML, or the monthly
   openparliament dump), then an incremental index/page rebuild and rsync. Add to the Saturday `govdata-imm-parl` run.
7. **Tests**: extend `tests/e2e/` — search returns in < 300 ms, a phrase query works, a French query works, a sitting
   page renders, links from MP/bill/country pages resolve, no gate on Hansard pages, mobile overflow 0.
8. **Clean up** `/var/lib/govdata-hansard/openparliament.public.sql.bz2` once the site is built (or archive it to the
   Drive raw-data folder first).

## 5. Other open items

- **MySQL binary logs** take ~18 GB of the 31 GB MySQL directory (30-day retention, no replica). Owner decision:
  shorten `binlog_expire_logs_seconds` (e.g. 3 days) to reclaim the space.
- Event study still uses permanent residents only (temporary data starts 2015 / 2000).
- Known data gaps: per-country immigration 1960–1963; 1967 by country of birth; a few IRCC territories (Aruba,
  Saint-Martin, Isle of Man…) have no country page.
- House votes now arrive weekly (owner may want daily during sittings — one-line timer change).
- PR #19 (external, Longplay analyst access) is open and unrelated.

## 6. Gotchas we hit

- Git Bash heredocs containing quotes/backslashes broke repeatedly — write patch scripts to files and run them.
- Files in the repo are CRLF in the index for some paths; deploy with `git -c core.autocrlf=false archive`.
- `pgrep -f <pattern>` inside an `ssh '...'` matches its own command line — wait on `systemctl is-active <unit>`.
- Publisher quirks handled in code: GAC 2022-23 HPDS is an XLSX named `.csv`; 2013-14 has a total row; SRIA 2014-15
  header `#N/A`; IRB 2013 has a cell `v`; IRB pages change on every request (fingerprint the parsed table).
- Wikidata SPARQL can return a truncated CSV (even mid-row) — retried; Parlinfo blocks datacenter IPs.
