// Browser checks for the temporary-residents / refugee-claims panel and the new /countries/ columns.
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const fs = require('fs');
const path = require('path');
const BASE = 'https://www.govdata.ca';
let failures = 0;
const fail = (w, m) => { failures++; console.log(`FAIL ${w}: ${m}`); };

(async () => {
  const browser = await chromium.launch({ headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
  const line = fs.readFileSync(process.env.QA_COOKIE_FILE || path.join(__dirname, 'qa-cookie.txt'), 'utf8').trim().split(/\r?\n/).pop().trim();
  const i = line.indexOf('=');
  await ctx.addCookies([{ name: line.slice(0, i), value: decodeURIComponent(line.slice(i + 1)), domain: 'www.govdata.ca', path: '/', secure: true, httpOnly: true }]);
  const page = await ctx.newPage();
  const errors = [];
  page.on('console', m => { if (m.type() === 'error' && !/govads|adsbygoogle|doubleclick|favicon/i.test(m.text())) errors.push(m.text().slice(0, 200)); });
  page.on('pageerror', e => errors.push('PAGEERR ' + String(e.message).slice(0, 200)));
  const marks = id => page.evaluate((id) => { const s = document.querySelector('#' + id + ' svg'); return s ? s.querySelectorAll('path[d],rect,circle').length : -1; }, id);

  await page.goto(BASE + '/countries/', { waitUntil: 'load', timeout: 90000 });
  await page.waitForTimeout(800);
  const heads = await page.$$eval('#ptCtyTable thead th', ths => ths.map(t => t.textContent.trim()));
  console.log('index columns', heads.join(' | '));
  if (!heads.some(h => /Study permits/.test(h)) || !heads.some(h => /Refugee claims/.test(h))) fail('index', 'new columns missing');
  await page.click('#ptCtyTable th:nth-child(4)');                      // study permits, descending
  const topStudy = await page.locator('#ptCtyTable tbody tr:first-child td:first-child').innerText();
  console.log('top by study permits', topStudy);
  if (!/India/.test(topStudy)) fail('index', 'study sort top is ' + topStudy);

  for (const slug of ['india', 'mexico', 'haiti', 'ukraine', 'nigeria', 'philippines', 'iran', 'soviet-union']) {
    await page.goto(BASE + '/country/' + slug + '/', { waitUntil: 'load', timeout: 90000 });
    await page.waitForTimeout(700);
    const has = await page.locator('#temporary').count();
    const a = has ? await marks('ptCtyTemp') : -2, b = has ? await marks('ptCtyHolders') : -2;
    const rows = has ? await page.locator('#temporary tbody tr').count() : 0;
    const kv = has ? await page.$$eval('#temporary .kv', e => e.map(x => x.innerText.replace(/\s+/g, ' ').trim())) : [];
    console.log(slug.padEnd(13), 'panel', has, 'arrivals marks', a, 'holders marks', b, 'claim rows', rows);
    if (slug === 'india') console.log('   ', kv.join(' | '));
    if (slug !== 'soviet-union' && (!has || a < 10 || b < 5)) fail(slug, 'temporary panel/charts missing');
    const t = await page.locator('main').innerText();
    for (const bad of ['NaN', 'undefined', 'Warning:', 'Fatal error', 'Notice:', 'Deprecated:']) if (t.includes(bad)) fail(slug, 'text contains ' + bad);
    if (slug === 'india') await page.locator('#temporary').screenshot({ path: path.join(process.env.SHOT_DIR || __dirname, 'india_temp.png') });
  }
  if (errors.length) fail('console', errors.join(' | '));
  await browser.close();
  console.log(failures ? `${failures} FAILURE(S)` : 'ALL CHECKS PASSED');
  process.exit(failures ? 1 : 0);
})();
