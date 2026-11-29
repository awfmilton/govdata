// Browser checks for /foreign-aid/ and the World menu.
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const fs = require('fs');
const path = require('path');
const BASE = 'https://www.govdata.ca';
let failures = 0;
const fail = (w, m) => { failures++; console.log(`FAIL ${w}: ${m}`); };

async function newPage(browser, viewport) {
  const ctx = await browser.newContext({ viewport });
  const line = fs.readFileSync(process.env.QA_COOKIE_FILE || path.join(__dirname, 'qa-cookie.txt'), 'utf8').trim().split(/\r?\n/).pop().trim();
  const i = line.indexOf('=');
  await ctx.addCookies([{ name: line.slice(0, i), value: decodeURIComponent(line.slice(i + 1)), domain: 'www.govdata.ca', path: '/', secure: true, httpOnly: true }]);
  const page = await ctx.newPage();
  page.errors = [];
  page.on('console', m => { if (m.type() === 'error' && !/govads|adsbygoogle|doubleclick|favicon/i.test(m.text())) page.errors.push(m.text().slice(0, 200)); });
  page.on('pageerror', e => page.errors.push('PAGEERR ' + String(e.message).slice(0, 200)));
  return page;
}
const chartState = (page, id) => page.evaluate((id) => {
  const h = document.getElementById(id);
  if (!h) return 'absent';
  const svg = h.querySelector('svg');
  if (!svg) return h.querySelector('.pt-cty-empty') ? 'empty' : 'no-svg';
  const n = svg.querySelectorAll('path[d],rect,circle').length;
  return n ? `ok(${n})` : 'svg-without-marks';
}, id);

(async () => {
  const browser = await chromium.launch({ headless: true });
  const page = await newPage(browser, { width: 1366, height: 900 });
  const r = await page.goto(BASE + '/foreign-aid/', { waitUntil: 'load', timeout: 90000 });
  if (r.status() !== 200) fail('aid', 'status ' + r.status());
  await page.waitForTimeout(1200);
  const st = {};
  for (const id of ['ptAidTotal', 'ptAidChannels', 'ptAidRefugees', 'ptAidRegions', 'ptAidGac']) {
    st[id] = await chartState(page, id);
    if (!/ok/.test(st[id])) fail('aid', id + ' ' + st[id]);
  }
  console.log('charts', JSON.stringify(st));
  console.log('kpis', (await page.$$eval('.kpi .val', e => e.map(x => x.textContent.trim()))).join(' | '));
  const text = await page.locator('main').innerText();
  for (const b of ['NaN', 'undefined', 'Warning:', 'Fatal error', 'Notice:', 'Deprecated:', 'US$0.0M', 'C$0M']) if (text.includes(b)) fail('aid', 'text contains ' + b);
  for (const mode of ['real', 'gni', 'cad']) {
    const before = await page.$eval('#ptAidTotal svg', s => s.innerHTML);
    await page.click(`[data-pt-aid="${mode}"]`);
    const after = await page.$eval('#ptAidTotal svg', s => s.innerHTML);
    if (after === before) fail('aid', 'toggle ' + mode + ' did not redraw');
    if (mode === 'gni' && !after.includes('0.7%')) fail('aid', 'GNI view lacks the 0.7% target line');
  }
  const rows = await page.locator('table.pt-cty-table tbody tr').count();
  console.log('table rows', rows);
  if (rows < 60) fail('aid', 'only ' + rows + ' table rows');
  const links = await page.$$eval('main a[href*="/country/"]', as => [...new Set(as.map(a => a.href))]);
  const res = await page.evaluate(async (u) => Promise.all(u.slice(0, 25).map(x => fetch(x, { credentials: 'include' }).then(r => [x, r.status]))), links);
  res.filter(x => x[1] !== 200).forEach(x => fail('aid link', x.join(' ')));
  console.log('country links checked', res.length);
  if (page.errors.length) fail('aid', 'console: ' + page.errors.join(' | '));
  await page.screenshot({ path: path.join(process.env.SHOT_DIR || __dirname, 'desk_aid.png'), fullPage: true });

  // World menu: the item exists, its children point at the three pages, and each loads.
  await page.goto(BASE + '/', { waitUntil: 'load', timeout: 90000 });
  const world = page.locator('nav#tabs a', { hasText: /^\s*(\d+\s*)?World\s*$/ }).first();
  if (!(await world.count())) fail('menu', 'no World item');
  else {
    await world.hover();
    await page.waitForTimeout(400);
    const kids = await page.evaluate(() => {
      const a = [...document.querySelectorAll('nav#tabs a')].find(x => /World/.test(x.textContent));
      const li = a && a.closest('li');
      return li ? [...li.querySelectorAll(':scope ul a')].map(x => [x.textContent.trim(), x.href, x.offsetParent !== null]) : [];
    });
    console.log('World children', JSON.stringify(kids));
    if (kids.length !== 3) fail('menu', 'expected 3 children, got ' + kids.length);
    if (kids.some(k => !k[2])) fail('menu', 'a child is not visible on hover');
    for (const k of kids) {
      const s = await page.evaluate(async (u) => (await fetch(u, { credentials: 'include' })).status, k[1]);
      if (s !== 200) fail('menu', k[0] + ' -> ' + s);
    }
    await page.screenshot({ path: path.join(process.env.SHOT_DIR || __dirname, 'menu_world.png'), clip: { x: 0, y: 0, width: 1366, height: 320 } });
  }

  const m = await newPage(browser, { width: 390, height: 844 });
  await m.goto(BASE + '/foreign-aid/', { waitUntil: 'load', timeout: 90000 });
  await m.waitForTimeout(800);
  const ov = await m.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  console.log('mobile overflow', ov);
  if (ov > 2) fail('mobile', 'overflow ' + ov);
  await browser.close();
  console.log(failures ? `${failures} FAILURE(S)` : 'ALL CHECKS PASSED');
  process.exit(failures ? 1 : 0);
})();
