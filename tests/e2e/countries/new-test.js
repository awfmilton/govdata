// Browser checks for the Canadian-dollar aid panels and the current-MP birthplace panel.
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
  const badText = async (where) => {
    const t = await page.locator('main').innerText();
    for (const b of ['NaN', 'undefined', 'Warning:', 'Fatal error', 'Notice:', 'Deprecated:']) if (t.includes(b)) fail(where, 'text contains ' + b);
    return t;
  };

  // /countries/: today's House panel
  await page.goto(BASE + '/countries/', { waitUntil: 'load', timeout: 90000 });
  await page.waitForTimeout(800);
  const cm = await page.$$eval('#current-mps .kv', els => els.map(e => e.innerText.replace(/\s+/g, ' ').trim()));
  console.log('current MPs:', cm.join(' | '));
  if (cm.length < 5) fail('index', 'current-MP panel missing');
  const abroadRows = await page.locator('#current-mps tbody tr').count();
  console.log('born-abroad rows', abroadRows);
  if (abroadRows < 10) fail('index', 'only ' + abroadRows + ' born-abroad rows');
  await badText('index');

  // country pages: CAD panel
  for (const slug of ['ukraine', 'haiti', 'india', 'afghanistan', 'philippines', 'united-kingdom']) {
    await page.goto(BASE + '/country/' + slug + '/', { waitUntil: 'load', timeout: 90000 });
    await page.waitForTimeout(700);
    const has = await page.locator('#aid-cad').count();
    const n = has ? await marks('ptCtyAidCad') : -2;
    const proj = has ? await page.locator('#aid-cad tbody tr').count() : 0;
    console.log(slug.padEnd(16), 'cad panel', has, 'chart marks', n, 'table rows', proj);
    if (slug !== 'united-kingdom' && (!has || n < 5)) fail(slug, 'CAD panel/chart missing');
    await badText(slug);
  }

  // /foreign-aid/: departments section
  await page.goto(BASE + '/foreign-aid/', { waitUntil: 'load', timeout: 90000 });
  await page.waitForTimeout(1000);
  const dm = await marks('ptAidCadDept');
  const drows = await page.locator('#departments tbody tr').count();
  console.log('aid departments chart marks', dm, 'rows', drows);
  if (dm < 20) fail('aid', 'department chart not drawn');
  if (drows < 40) fail('aid', 'department tables thin: ' + drows);
  await badText('aid');
  await page.screenshot({ path: path.join(__dirname, 'desk_aid2.png'), fullPage: true });
  await page.goto(BASE + '/country/ukraine/', { waitUntil: 'load' });
  await page.waitForTimeout(800);
  await page.locator('#aid-cad').screenshot({ path: path.join(process.env.SHOT_DIR || __dirname, 'ukraine_cad.png') });

  if (errors.length) fail('console', errors.join(' | '));
  await browser.close();
  console.log(failures ? `${failures} FAILURE(S)` : 'ALL CHECKS PASSED');
  process.exit(failures ? 1 : 0);
})();
