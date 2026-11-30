# Production checks: Hansard (hansard.govdata.ca and govdata.ca/hansard/)

Runs **signed out** on purpose: Hansard text is free for personal use, always, so nothing here may hit the access
gate. No test account is needed.

```bash
# Playwright without its bundled browser, using the system Chrome:
mkdir -p /tmp/pw && (cd /tmp/pw && npm init -y >/dev/null && PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm i playwright@1.49.1)
PLAYWRIGHT_PATH=/tmp/pw/node_modules/playwright CHROME=/usr/bin/google-chrome node tests/e2e/hansard/hansard-test.js
```

What it checks:

- `search.php`: phrase, phrase + date range, French, accent folding, prefix, a very common word (falls back to newest
  first), speaker, bill, party; every query under `HANSARD_MAX_MS` (default 300 ms server time) on a warm run; CORS
  for www.govdata.ca; the index covers 3.8 M+ statements from January 1994.
- Transcript pages: the free-use note at the top (English and French), the `#s<id>` anchor a result links to, the
  language switch, a 404 for an unknown sitting.
- The server-rendered search page on hansard.govdata.ca.
- govdata.ca/hansard/: seven anonymous visits (more than the five-page allowance) with no sign-in prompt, results drawn
  by `hansard.js`, the speaker chip from `?speaker=`.
- Links in: "Mentioned in the House" on a country page, "Speeches in the House" on an MP page (its speaker id has
  statements), "Debate" on the MP's bill rows when there are any.
- No horizontal overflow at 375 px; no console errors.

Prints `ALL CHECKS PASSED` or the failures; exits non-zero on a failure.
