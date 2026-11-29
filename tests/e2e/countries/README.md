# Production browser checks: country pages, foreign aid, World menu

Headless Chromium (Playwright) against https://www.govdata.ca. Data pages count toward the anonymous allowance (5 per
day), so the checks sign in as a throwaway subscriber that is deleted afterwards.

```bash
# 1. Temporary subscriber + auth cookie (DreamHost, WP-CLI). The cookie file holds one line: <cookie name>=<value>.
ssh -i ~/.ssh/govdata-dreamhost dh_kf9eyv@iad1-shared-b7-37.dreamhost.com 'cd ~/govdata.ca && \
  wp user create qa-countries-tmp qa-countries-tmp@invalid.example --role=subscriber --user_pass="$(head -c 24 /dev/urandom | base64)" --porcelain >/dev/null && \
  wp eval "\$u=get_user_by(\"login\",\"qa-countries-tmp\"); echo LOGGED_IN_COOKIE, \"=\", rawurlencode(wp_generate_auth_cookie(\$u->ID, time()+3*3600, \"logged_in\"));"' > /tmp/qa-cookie.txt

# 2. Run (PLAYWRIGHT_PATH only if playwright is not resolvable from here)
export QA_COOKIE_FILE=/tmp/qa-cookie.txt SHOT_DIR=/tmp
node tests/e2e/countries/cty-test.js   # /countries/ + 18 country pages, sort/filter, links, mobile overflow
node tests/e2e/countries/aid-test.js   # /foreign-aid/ charts and toggles, World menu children
node tests/e2e/countries/new-test.js   # CAD aid panels, /foreign-aid/ departments, today's House birthplaces
node tests/e2e/countries/tr-test.js    # students / workers / refugee-claims panel, /countries/ new columns

# 3. Clean up
ssh -i ~/.ssh/govdata-dreamhost dh_kf9eyv@iad1-shared-b7-37.dreamhost.com 'cd ~/govdata.ca && wp user delete $(wp user get qa-countries-tmp --field=ID) --yes'
rm /tmp/qa-cookie.txt
```

Each script prints `ALL CHECKS PASSED` or the failures, and exits non-zero on a failure. After a data rebuild the
site caches payloads for 6 hours: purge `_transient_pt_cty_*` (see `docs/handoff/2026-11-28-countries-aid-hansard.md`).
Never commit `qa-cookie.txt` or the screenshots.
