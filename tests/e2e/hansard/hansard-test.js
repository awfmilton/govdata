// Production checks for Hansard: hansard.govdata.ca (search API, search page, transcripts) and govdata.ca/hansard/,
// plus the links in from MP and country pages. Runs ANONYMOUSLY on purpose: Hansard must never be gated.
//
//   PLAYWRIGHT_PATH=<dir>/node_modules/playwright CHROME=/usr/bin/google-chrome node tests/e2e/hansard/hansard-test.js
//
// Prints ALL CHECKS PASSED or the failures; exits non-zero on a failure.
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const HS = 'https://hansard.govdata.ca';
const GD = 'https://www.govdata.ca';
const MAX_MS = Number(process.env.HANSARD_MAX_MS || 300);
let failures = 0;
const fail = (w, m) => { failures++; console.log(`FAIL ${w}: ${m}`); };
const ok = (w, m) => console.log(`ok   ${w}: ${m}`);

async function api(qs) {
  const t0 = Date.now();
  const r = await fetch(`${HS}/search.php?${qs}`, { headers: { Origin: GD } });
  const body = await r.json();
  return { status: r.status, ms: Date.now() - t0, body, cors: r.headers.get('access-control-allow-origin') };
}

(async () => {
  // 1. Search API: speed, phrase, French, prefix, filters. Each query is run twice; the second (warm) must be fast.
  const cases = [
    ['phrase', 'q=%22carbon+tax%22', d => d.total > 1000],
    ['phrase+date', 'q=%22softwood+lumber%22&from=1996&to=1999', d => d.total > 10 && d.results.every(r => r.date >= '1996' && r.date <= '1999-12-31')],
    ['french', 'lang=fr&q=%22logement+abordable%22', d => d.total > 100 && /logement/i.test(d.results[0].snippet)],
    ['french accents folded', 'lang=fr&q=election', d => /élection/i.test(d.results.map(r => r.snippet).join(' '))],
    ['prefix', 'q=immigra*&kind=house', d => d.total > 1000 && d.results.every(r => r.kind === 'house')],
    ['common word', 'q=the', d => d.total_capped && d.sort === 'newest'],
    ['speaker browse', 'speaker=233', d => d.total > 100 && d.results.every(r => r.speaker_id === 233)],
    ['bill', 'bill=44-1/C-21&sort=oldest', d => d.total > 10],
    ['party filter', 'q=pipeline&party=NDP', d => d.results.length && d.results.every(r => r.party === 'NDP')],
    ['bad syntax is not an error', 'q=%22unbalanced+(AND', d => Array.isArray(d.results)],
  ];
  for (const [name, qs, check] of cases) {
    await api(qs);
    const { status, ms, body, cors } = await api(qs);
    if (status !== 200) { fail('api ' + name, 'HTTP ' + status + ' ' + JSON.stringify(body).slice(0, 120)); continue; }
    if (!check(body)) fail('api ' + name, 'unexpected result: total=' + body.total + ' first=' + JSON.stringify(body.results[0] || null).slice(0, 160));
    if (body.ms > MAX_MS) fail('api ' + name, `server time ${body.ms} ms > ${MAX_MS} ms`);
    if (cors !== GD) fail('api ' + name, 'CORS header ' + cors);
    ok('api ' + name, `${body.total}${body.total_capped ? '+' : ''} results, server ${body.ms} ms, wall ${ms} ms`);
  }
  const meta = (await api('meta=1')).body;
  if (!(meta.statements > 3_800_000) || meta.first_date > '1994-01-31') fail('api meta', JSON.stringify(meta).slice(0, 200));
  else ok('api meta', `${meta.statements} statements, ${meta.first_date} → ${meta.last_date}, parties ${meta.parties.slice(0, 5).join(', ')}`);

  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROME || undefined });
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });   // anonymous: no cookie
  const page = await ctx.newPage();
  const errors = [];
  page.on('console', m => { if (m.type() === 'error' && !/govads|adsbygoogle|doubleclick|favicon|googletag/i.test(m.text())) errors.push(m.text().slice(0, 200)); });
  page.on('pageerror', e => errors.push('PAGEERR ' + String(e.message).slice(0, 200)));
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

  // 2. A transcript page: free note first, anchors, language switch, speaker links.
  const first = (await api('q=%22carbon+tax%22&kind=house&sort=newest')).body.results[0];
  await page.goto(first.url, { waitUntil: 'load' });
  const free = await page.locator('.free').first().innerText();
  if (!/free for personal use, always/i.test(free)) fail('transcript', 'free note missing: ' + free);
  const anchor = first.url.split('#')[1];
  if (!(await page.locator('#' + anchor).count())) fail('transcript', 'anchor #' + anchor + ' missing');
  const arts = await page.locator('article').count();
  if (arts < 20) fail('transcript', 'only ' + arts + ' statements');
  if (!(await page.locator('a[hreflang=fr]').count())) fail('transcript', 'no French link');
  ok('transcript', `${first.url} — ${arts} statements, anchor present`);
  await page.goto(first.url.replace('/en/', '/fr/').split('#')[0], { waitUntil: 'load' });
  if (!/gratuit pour un usage personnel, pour toujours/i.test(await page.locator('.free').innerText())) fail('transcript fr', 'French free note missing');
  else ok('transcript fr', 'French page and note');
  const before404 = errors.length;
  const nf = await page.goto(HS + '/en/house/1900-01-01', { waitUntil: 'load' });
  if (nf.status() !== 404) fail('transcript', 'unknown sitting returned ' + nf.status());
  errors.splice(before404);   // the browser logs the intended 404 as a console error

  // 3. hansard.govdata.ca search page (server-rendered, no JavaScript needed).
  await page.goto(HS + '/en/?q=%22carbon+tax%22&kind=house', { waitUntil: 'load' });
  const hsResults = await page.locator('.r').count();
  if (hsResults < 10) fail('hs search page', hsResults + ' results');
  else ok('hs search page', hsResults + ' results');

  // 4. govdata.ca/hansard/ — anonymous, loaded more times than the 5-page allowance: must never show the gate.
  for (let i = 0; i < 7; i++) {
    await page.goto(GD + '/hansard/?q=' + encodeURIComponent('"carbon tax"') + '&n=' + i, { waitUntil: 'load' });
    if (await page.locator('.pt-gate').count()) { fail('gate', 'sign-in prompt shown on /hansard/ visit ' + (i + 1)); break; }
  }
  await page.waitForSelector('.pt-hs-r', { timeout: 15000 }).catch(() => fail('/hansard/', 'no results rendered'));
  const gdResults = await page.locator('.pt-hs-r').count();
  const status = await page.locator('#pt-hs-status').innerText();
  if (!/always/i.test(await page.locator('.pt-hs-free').innerText())) fail('/hansard/', 'free note missing');
  ok('/hansard/', `${gdResults} results, status "${status}", no gate after 7 anonymous visits`);
  await page.goto(GD + '/hansard/?speaker=233&sort=newest', { waitUntil: 'load' });
  await page.waitForSelector('.pt-hs-r', { timeout: 15000 }).catch(() => fail('/hansard/ speaker', 'no results'));
  await page.waitForTimeout(800);
  const chip = await page.locator('.pt-hs-chip').innerText().catch(() => '');
  if (!/Poilievre/.test(chip)) fail('/hansard/ speaker', 'speaker chip: ' + chip);
  else ok('/hansard/ speaker', chip.replace(/\s+/g, ' '));

  // 5. Mobile: no horizontal overflow.
  await page.setViewportSize({ width: 375, height: 800 });
  for (const u of [GD + '/hansard/?q=pipeline', first.url.split('#')[0], HS + '/fr/?q=logement']) {
    await page.goto(u, { waitUntil: 'load' });
    await page.waitForTimeout(600);
    const o = await overflow();
    if (o > 0) fail('mobile', `${u} overflows by ${o}px`);
    else ok('mobile', u);
  }
  await page.setViewportSize({ width: 1366, height: 900 });

  // 6. Links in: a fresh anonymous context, so MP and country pages stay inside the allowance.
  const ctx2 = await browser.newContext({ viewport: { width: 1366, height: 900 } });
  const p2 = await ctx2.newPage();
  await p2.goto(GD + '/country/haiti/', { waitUntil: 'load' });
  const mention = await p2.locator('.pt-cty-hansard a').getAttribute('href').catch(() => null);
  if (!mention || !/\/hansard\/\?q=/.test(mention)) fail('country link', 'Mentioned in the House link: ' + mention);
  else {
    await p2.goto(mention, { waitUntil: 'load' });
    await p2.waitForSelector('.pt-hs-r', { timeout: 15000 }).catch(() => fail('country link', 'no results for ' + mention));
    ok('country link', mention + ' → ' + (await p2.locator('.pt-hs-r').count()) + ' results');
  }
  await p2.goto(GD + '/directory/', { waitUntil: 'load' });
  const mpHref = await p2.locator('a[href*="/mp/"]').first().getAttribute('href').catch(() => null);
  if (mpHref) {
    await p2.goto(mpHref, { waitUntil: 'load' });
    const sp = await p2.locator('.pt-mp-hansard a').getAttribute('href').catch(() => null);
    if (!sp || !/speaker=\d+/.test(sp)) fail('MP link', 'Speeches in the House link missing on ' + mpHref);
    else {
      const id = sp.match(/speaker=(\d+)/)[1];
      const r = (await api('speaker=' + id)).body;
      if (!(r.total > 0)) fail('MP link', `${mpHref}: speaker ${id} has no statements`);
      else ok('MP link', `${mpHref} → speaker ${id}, ${r.total} statements`);
    }
    await p2.waitForTimeout(2500);   // the bills table is filled by script
    const debate = await p2.locator('#pt-bills-body a[href*="/hansard/?bill="]').first().getAttribute('href').catch(() => null);
    if (debate) {
      const bill = decodeURIComponent(debate.match(/bill=([^&]+)/)[1]);
      const r = (await api('bill=' + encodeURIComponent(bill))).body;
      ok('bill link', `${debate} → ${r.total} statements`);
    } else console.log('note bill link: this MP has no sponsored bills with a Hansard link');
  } else fail('MP link', 'no MP link on /directory/');

  if (errors.length) fail('console', errors.slice(0, 5).join(' | '));
  await browser.close();
  console.log(failures ? `${failures} FAILURE(S)` : 'ALL CHECKS PASSED');
  process.exit(failures ? 1 : 0);
})().catch(e => { console.error(e); process.exit(2); });
