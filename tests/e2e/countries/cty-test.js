// Browser checks for the govdata.ca country pages. usage: node cty-test.js [ANON=1]
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const fs = require('fs');
const path = require('path');
const BASE = 'https://www.govdata.ca';
const SLUGS = ['india', 'united-kingdom', 'united-states', 'china', 'philippines', 'syria', 'ukraine', 'haiti', 'croatia',
  'soviet-union', 'north-korea', 'nigeria', 'france', 'holy-see', 'pitcairn-islands', 'iran', 'south-korea', 'yugoslavia'];

let failures = 0;
const fail = (where, msg) => { failures++; console.log(`FAIL ${where}: ${msg}`); };

async function newPage(browser, viewport) {
  const ctx = await browser.newContext({ viewport });
  if (!process.env.ANON) {
    const line = fs.readFileSync(process.env.QA_COOKIE_FILE || path.join(__dirname, 'qa-cookie.txt'), 'utf8').trim().split(/\r?\n/).pop().trim();
    const i = line.indexOf('=');
    await ctx.addCookies([{ name: line.slice(0, i), value: decodeURIComponent(line.slice(i + 1)), domain: 'www.govdata.ca', path: '/', secure: true, httpOnly: true }]);
  }
  const page = await ctx.newPage();
  page.errors = [];
  page.on('console', m => { if (m.type() === 'error' && !/govads|adsbygoogle|doubleclick|favicon/i.test(m.text())) page.errors.push(m.text().slice(0, 200)); });
  page.on('pageerror', e => page.errors.push('PAGEERR ' + String(e.message).slice(0, 200)));
  return page;
}

async function chartState(page, id) {
  return page.evaluate((id) => {
    const h = document.getElementById(id);
    if (!h) return 'absent';
    if (h.offsetParent === null) return 'hidden';
    const svg = h.querySelector('svg');
    if (!svg) return h.querySelector('.pt-cty-empty') ? 'empty' : 'no-svg';
    const marks = svg.querySelectorAll('path[d],rect,circle').length;
    return marks ? `ok(${marks})` : 'svg-without-marks';
  }, id);
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await newPage(browser, { width: 1366, height: 900 });

  // ── index ──
  let r = await page.goto(BASE + '/countries/', { waitUntil: 'load', timeout: 90000 });
  if (r.status() !== 200) fail('index', 'status ' + r.status());
  await page.waitForTimeout(1500);
  const rows = await page.locator('#ptCtyTable tbody tr').count();
  console.log('index rows', rows, 'scatter', await chartState(page, 'ptCtyScatter'));
  if (rows < 200) fail('index', 'only ' + rows + ' rows');
  if (!/ok/.test(await chartState(page, 'ptCtyScatter'))) fail('index', 'scatter not drawn');
  const text = await page.locator('main').innerText();
  for (const bad of ['NaN', 'undefined', 'Warning:', 'Fatal error', 'Notice:']) if (text.includes(bad)) fail('index', 'text contains ' + bad);
  if (!/No clear effect|was [-+]/.test(text)) fail('index', 'verdict text missing');
  // filter
  await page.fill('#ptCtyFilter', 'kor');
  const vis = await page.locator('#ptCtyTable tbody tr:visible').count();
  console.log('filter "kor" visible rows', vis);
  if (vis < 1 || vis > 4) fail('index', 'filter shows ' + vis);
  await page.fill('#ptCtyFilter', '');
  // sort by immigrants (10 yrs) descending
  await page.click('#ptCtyTable th:nth-child(2)');          // first click on a number column sorts descending
  const top = await page.locator('#ptCtyTable tbody tr:first-child td:first-child').innerText();
  console.log('top by immigrants after sort', top);
  if (!/India/.test(top)) fail('index', 'sort top is ' + top);
  // every row links to a page that exists (HEAD a sample of 40 via fetch in page)
  const links = await page.$$eval('#ptCtyTable tbody a', as => as.map(a => a.href));
  const sample = links.filter((_, i) => i % Math.ceil(links.length / 40) === 0);
  const statuses = await page.evaluate(async (urls) => Promise.all(urls.map(u => fetch(u, { credentials: 'include' }).then(r => [u, r.status]))), sample);
  const bad = statuses.filter(s => s[1] !== 200);
  console.log('linked pages checked', statuses.length, 'non-200', bad.length);
  bad.forEach(b => fail('index link', b.join(' ')));
  if (page.errors.length) fail('index', 'console: ' + page.errors.join(' | '));

  // ── country pages ──
  for (const slug of SLUGS) {
    page.errors = [];
    r = await page.goto(BASE + '/country/' + slug + '/', { waitUntil: 'load', timeout: 90000 });
    const where = slug;
    if (r.status() !== 200) { fail(where, 'status ' + r.status()); continue; }
    await page.waitForTimeout(800);
    const st = {};
    for (const id of ['ptCtyImmChart', 'ptCtyAidChart', 'ptCtySitting', 'ptCtyMonthly', 'ptCtyBases', 'ptCtySparkImm', 'ptCtySparkAid']) st[id] = await chartState(page, id);
    const t = await page.locator('main').innerText();
    const kpis = await page.$$eval('.kpi .val', els => els.map(e => e.textContent.trim()));
    console.log(slug.padEnd(18), JSON.stringify(st), 'kpis', kpis.join(' | '));
    for (const b of ['NaN', 'undefined', 'Warning:', 'Fatal error', 'Notice:', 'Deprecated:']) if (t.includes(b)) fail(where, 'text contains ' + b);
    if (st.ptCtyImmChart !== 'absent' && !/ok|empty/.test(st.ptCtyImmChart)) fail(where, 'immigration chart ' + st.ptCtyImmChart);
    if (st.ptCtyAidChart !== 'absent' && !/ok/.test(st.ptCtyAidChart)) fail(where, 'aid chart ' + st.ptCtyAidChart);
    const mm = /ok\((\d+)\)/.exec(st.ptCtyMonthly);
    if (mm && +mm[1] < 20) fail(where, 'monthly chart has only ' + mm[1] + ' marks');
    if (/US\$0\.0M/.test(t)) fail(where, 'shows US$0.0M');
    if (page.errors.length) fail(where, 'console: ' + page.errors.join(' | '));
    // the share toggle redraws the immigration chart
    if (/ok/.test(st.ptCtyImmChart)) {
      const before = await page.$eval('#ptCtyImmChart svg', s => s.innerHTML.length);
      await page.click('[data-pt-imm="share"]');
      const after = await page.$eval('#ptCtyImmChart svg', s => s.innerHTML);
      if (!after.includes('%') || after.length === before) fail(where, 'share toggle did not redraw');
      await page.click('[data-pt-imm="count"]');
    }
  }

  // ── mobile: no horizontal overflow ──
  const m = await newPage(browser, { width: 390, height: 844 });
  for (const u of ['/countries/', '/country/india/', '/country/united-kingdom/']) {
    await m.goto(BASE + u, { waitUntil: 'load', timeout: 90000 });
    await m.waitForTimeout(800);
    const ov = await m.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    console.log('mobile', u, 'overflow px', ov);
    if (ov > 2) fail('mobile ' + u, 'horizontal overflow ' + ov + 'px');
    await m.screenshot({ path: path.join(__dirname, 'mobile' + u.replace(/\//g, '_') + '.png'), fullPage: false });
  }
  await page.goto(BASE + '/country/india/', { waitUntil: 'load' });
  await page.waitForTimeout(800);
  await page.screenshot({ path: path.join(process.env.SHOT_DIR || __dirname, 'desk_india.png'), fullPage: true });
  await page.goto(BASE + '/countries/', { waitUntil: 'load' });
  await page.waitForTimeout(1200);
  await page.screenshot({ path: path.join(process.env.SHOT_DIR || __dirname, 'desk_index.png'), fullPage: true });

  await browser.close();
  console.log(failures ? `${failures} FAILURE(S)` : 'ALL CHECKS PASSED');
  process.exit(failures ? 1 : 0);
})();
