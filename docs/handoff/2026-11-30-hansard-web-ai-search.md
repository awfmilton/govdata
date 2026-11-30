# Handoff — Hansard on the web, MP links, AI and plain-English search (2026-11-30)

Follows `2026-11-28-countries-aid-hansard.md`. Everything here is deployed unless marked open.

## Access from the Linux workstation

MCP Manager runs here (gateway `http://127.0.0.1:7329`). Infrastructure is reached by record name through
`get_connection` (short-lived ssh leases; host keys pinned): `govdata-serving`, `govdata.ca site` (dh_kf9eyv,
WordPress) and `hansard` (dh_zkgnrk, hansard.govdata.ca). The govdata vault project is `proj_fe3b8ae8db56` at
`/home/alex/src/govdata`. Never write server IPs anywhere.

## hansard.govdata.ca

- Built on govdata-serving by `database/hansard/build_site.py` (deployed at `/opt/govdata-hansard/`):
  per language an SQLite FTS5 index split into **archive** (before the current Parliament, cut 2025-05-27; uploaded
  once per Parliament) and **current** (rebuilt weekly), plus one pre-compressed page per House sitting
  (`/en/house/YYYY-MM-DD`) and committee meeting (`/en/committee/<slug>/<session>-<n>`), anchors `#s<statement id>`.
- Index key: `rid = days since 1994-01-01 × 1,000,000 + order in the day`, so newest-first and date ranges are rowid
  scans. Filters are tokens in an fts `tags` column (`xpol233`, `xpartyndp`, `xkindhouse`, `xbill4821`): a filtered
  search is one FTS query. `hs_tag()` (PHP) and `tag()` (Python) must stay identical.
- Sizes: EN archive 4.45 GB, FR 5.0 GB, current ~0.3 GB each; pages ~2 GB. 19,388 documents = 3,662 House
  sittings + 15,726 committee meetings; 3,888,727 statements.
- DreamHost (`dh_zkgnrk`): docroot `~/hansard.govdata.ca` holds `hansard-site/` (search.php JSON API with CORS for
  govdata.ca and a 60/min per-IP limit in `~/hansard-data/ratelimit.sqlite`; index.php server-rendered search page;
  .htaccess serving `.html.gz`), symlinks `en`/`fr` → `~/hansard-deploy/site/{en,fr}`; indexes in
  `~/hansard-deploy/index/` (outside the docroot).
- Deploy key: `/root/.ssh/hansard_deploy` on govdata-serving (ssh alias `hansard-deploy`), fingerprint
  `SHA256:RuJQ41uD8sRi8DfLQtBbzD/ucLg1GfB9w4Im+A2iTXM`, installed on dh_zkgnrk with
  `restrict,command="/usr/bin/rrsync -wo /home/dh_zkgnrk/hansard-deploy"` (upload only; tested). Owner to record
  the fingerprint in the vault.
- Measured (warm): phrase ~160 ms, "the" 49 ms, word + party filter 170 ms, prefix + House ~0.8 s, speaker 19 ms.

## Weekly update

`database/hansard/update.py` (+ `systemd/govdata-hansard-update.service`, chained by the drop-in
`govdata-imm-parl.service.d-hansard.conf`): conditional download of the openparliament dump (refreshed on the 1st
of each month, so new sittings arrive monthly), upsert of sittings/statements/reference tables, rebuild of the
current part, rsync, `mp_links.py`, `/opt/govdata-ai/build_catalog.py`; deletes the dump afterwards.
Installed 2026-11-30 (OnSuccess and OnFailure of govdata-imm-parl). The 1.47 GB dump was deleted; the first run
re-downloads it (no ETag stored yet) and does a full upsert.

## govdata.ca

- `/hansard/` (`Hansard` class, `hansard.php`, `assets/js/hansard.js`): never a gated data page. Menu: MP Directory →
  Hansard (item 1286). Links: MP pages "Speeches in the House", bill rows "Debate", country pages "Mentioned in the
  House". Every tier carries `Access_Tiers::hansard_note()` (tier catalog, header tooltip, profile, sign-in prompt,
  upgrade panels, Data Store).
- MP pages (`parts/mp-hansard-links.php`): bill record (votes, against own caucus, statements on the bill) and
  lobbying (communications per organisation, later statements naming it, lobbying reports naming a bill), from
  `grantconts.mp_hansard_report` built by `database/hansard/mp_links.py` (1,178 MPs, ~65 KB each). Wording rule:
  events in time order, not influence. **Open:** in-house lobbyist reports with a null client name (9,707) are
  skipped; join the employer from `lob_reg_registration_primary`.
- AI and plain-English search (`AI_Search`, `NLP_Search`, `/ai/` page, `assets/js/ask.js`, REST `POST /ask`,
  `GET /ask/status`, admin Tools → AI search): see the class header for the rules. The model (`gemini-4-neon`,
  thinking budget 1024, ~10–20 s) gets the question and `grantconts.ai_schema_catalog` only, never rows; one repair
  turn sees only the (value-masked) error. Read-only: pt_read SELECT-only, `validate_sql()`, read-only transaction,
  12 s limit, 100 rows. Quotas: one free question per IP or free account, 50 free a day site-wide, Institutional
  unlimited, Newsroom 50/day, Analyst 10/day, trials of any paid tier 10/day with a countdown popup after every
  answer prompting them to subscribe (`trial_info()`, `trialPopup()` in ask.js). Usage log
  `wp_pt_ai_usage` (IP stored as an HMAC).
- Plain-English search reaches every table: `grantconts.nlp_dictionary` (built weekly by
  `database/ai/build_nlp_dictionary.py`: every distinct name/title/organisation/supplier/place/party/institution/
  subject value from 271 columns in 72 tables, with its table, column and row count; free text and contact details
  left out) is looked up in one indexed query; a match in a hub table (country, politician, riding, party,
  committee) is followed by key (`country_id`, `politician_id` + `mp_person_id`, `riding_id`, `party_id`,
  `committee_id`) into the number-only tables; topic words (`NLP_Search::TOPICS`) order results and allow scans of
  big unindexed tables (up to 2 M rows, 4 s limit).
- No bulk export (owner rule): AI search may describe tables (action `describe`, answered from the catalog) and
  query anything, but never return a whole table, a large share, pages, or batches. Enforced in code, not only in the
  prompt: `validate_sql()` rejects OFFSET/`LIMIT a,b`, unfiltered listings, and filters that only walk id ranges,
  list 10+ ids or are always true; after running, a raw (non-aggregate) result is withheld when it is ≥25% of its
  table (or ≥20 rows of a table up to 80 rows), or when the person (account or IP) has received 2,000 raw rows from
  that table in 30 days (`RAW_*` constants). Summaries (COUNT/SUM/GROUP BY/DISTINCT) are not limited.
- Key: `tools/ai/install-gemini-key.sh` (run by the owner) writes `~/govdata-private/ai-secrets.php` (mode 600,
  outside the web root) on DreamHost; `wp-config.php` includes it. **Open until the owner runs it.**
- **Open:** there is no pricing or checkout page (`/pricing/`, `/data-store/`, `/upgrade/` are 404); the paywall
  links to `/profile/` via the `publictech_pricing_url` filter.

## Tests

`vendor/bin/phpunit` (116 tests; `EntityReportTest::test_source_query_builds_fulltext_match` fails on main too),
including `AiSearchTest` (25 rejected attack queries, block list). Production: `tests/e2e/hansard/` (README).

## Mistake to remember

A quoting error in an inline `ssh '... python3 - <<EOF'` command corrupted the live `wp-config.php` for under a
minute on 2026-11-30 (restored from `~/govdata-private/wp-config.php.bak-pre-ai-20261130`). For any edit to a live
config: write the patch script to a file, copy it, lint the result as `.new`, then rename.
