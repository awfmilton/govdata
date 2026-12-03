'use strict';
/*
 * govdata-shots: the screenshot API the site calls as its fallback provider (GCP_Screenshot in publictech-core).
 *
 *   GET /capture?url=…&api_key=…&type=png|jpeg&width=&height=&scaleFactor=&fullPage=&delay=&timeout=&darkMode=&hideElements=
 *   → raw image bytes, or JSON {error} with 400 / 401 / 403 / 429 / 500.
 *   GET /  → {ok:true} (health check, no key needed).
 *
 * Only pages on ALLOWED_HOSTS are captured, and the page may not load anything from localhost or private
 * addresses, so the service can't be used to look inside this server. One capture at a time (this box also runs
 * MySQL); a short queue absorbs bursts and anything beyond it gets 429.
 *
 * Nothing is written to disk: the picture is returned to the caller (the govdata.ca site on DreamHost), which saves
 * it in its own uploads folder. Chrome runs with no disk cache, each capture gets a throwaway in-memory context, and
 * the browser is shut down after SHOTS_IDLE_SEC of inactivity so it holds no memory between bursts.
 * Only govdata.ca, Google Fonts and the script CDNs the site uses are fetched; media, ads and trackers are skipped.
 *
 * Env: SHOTS_KEY (required), SHOTS_PORT (8090), SHOTS_HOSTS (comma list), SHOTS_QUEUE (6), SHOTS_IDLE_SEC (120).
 */
const http = require('http');
const crypto = require('crypto');
const net = require('net');
const puppeteer = require('puppeteer');

const KEY = process.env.SHOTS_KEY || '';
const PORT = parseInt(process.env.SHOTS_PORT || '8090', 10);
const ALLOWED_HOSTS = (process.env.SHOTS_HOSTS || 'govdata.ca,www.govdata.ca,hansard.govdata.ca').split(',').map(s => s.trim().toLowerCase()).filter(Boolean);
const QUEUE_MAX = parseInt(process.env.SHOTS_QUEUE || '6', 10);
const IDLE_MS = parseInt(process.env.SHOTS_IDLE_SEC || '120', 10) * 1000;
// Third-party hosts a page may load from (fonts, chart libraries). Everything else off-site is skipped.
const ASSET_HOSTS = ['fonts.googleapis.com', 'fonts.gstatic.com', 'cdnjs.cloudflare.com', 'cdn.jsdelivr.net', 'unpkg.com'];
const SKIP_TYPES = new Set(['media', 'websocket', 'eventsource', 'manifest', 'ping', 'texttrack', 'prefetch', 'other']);
if (KEY.length < 32) { console.error('SHOTS_KEY missing or too short'); process.exit(1); }

function keyOk(k) {
	const a = crypto.createHash('sha256').update(String(k || '')).digest();
	const b = crypto.createHash('sha256').update(KEY).digest();
	return crypto.timingSafeEqual(a, b);
}

function privateHost(host) {
	host = host.replace(/^\[|\]$/g, '').toLowerCase();
	if (host === 'localhost' || host.endsWith('.localhost') || host.endsWith('.internal') || host.endsWith('.local')) return true;
	const v = net.isIP(host);
	if (v === 4) {
		const [a, b] = host.split('.').map(Number);
		return a === 10 || a === 127 || a === 0 || (a === 169 && b === 254) || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168) || (a === 100 && b >= 64 && b <= 127);
	}
	if (v === 6) return host === '::1' || host === '::' || /^f[cd]/.test(host) || /^fe[89ab]/.test(host) || host.startsWith('::ffff:');
	return false;
}

function num(v, def, min, max) {
	const n = parseFloat(v);
	return Number.isFinite(n) ? Math.min(max, Math.max(min, n)) : def;
}
const bool = v => v === true || v === '1' || v === 'true';

let browser = null, launching = null, idleTimer = null;
async function getBrowser() {
	if (browser && browser.connected) return browser;
	if (!launching) {
		launching = puppeteer.launch({
			headless: 'shell',
			args: [
				'--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu', '--no-first-run', '--mute-audio', '--hide-scrollbars',
				'--disk-cache-size=1', '--media-cache-size=1', '--disable-extensions', '--disable-background-networking',
				'--disable-component-update', '--disable-default-apps', '--disable-sync', '--metrics-recording-only',
				'--disable-features=Translate,MediaRouter,OptimizationHints', '--renderer-process-limit=2',
				'--js-flags=--max-old-space-size=256',
			],
		}).then(b => { browser = b; b.on('disconnected', () => { browser = null; }); return b; })
			.finally(() => { launching = null; });
	}
	return launching;
}
// Close Chrome when idle so it holds no memory next to MySQL; the next capture relaunches it (about 1 s).
function armIdle() {
	clearTimeout(idleTimer);
	idleTimer = setTimeout(() => {
		if (running === 0 && waiting.length === 0 && browser) { const b = browser; browser = null; b.close().catch(() => {}); }
	}, IDLE_MS);
}

async function capture(o) {
	const b = await getBrowser();
	const ctx = await b.createBrowserContext();
	try {
		const page = await ctx.newPage();
		await page.setViewport({ width: o.width, height: o.height, deviceScaleFactor: o.scale });
		if (o.dark) await page.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'dark' }]);
		await page.setRequestInterception(true);
		page.on('request', req => {
			let u;
			try { u = new URL(req.url()); } catch (e) { return req.abort(); }
			if (u.protocol === 'data:' || u.protocol === 'blob:') return req.continue();
			if (!/^https?:$/.test(u.protocol) || privateHost(u.hostname)) return req.abort();
			const host = u.hostname.toLowerCase();
			const own = ALLOWED_HOSTS.includes(host);
			// The top document (and any redirect of it) must stay on the allowed hosts.
			if (req.isNavigationRequest() && req.frame() === page.mainFrame() && !own) return req.abort();
			if (SKIP_TYPES.has(req.resourceType())) return req.abort();
			if (!own && !ASSET_HOSTS.includes(host)) return req.abort();
			req.continue();
		});
		await page.goto(o.url, { waitUntil: 'networkidle2', timeout: o.timeout });
		if (o.hide) await page.addStyleTag({ content: o.hide + '{display:none !important}' }).catch(() => {});
		if (o.delay) await new Promise(r => setTimeout(r, o.delay));
		return await page.screenshot({ type: o.type, fullPage: o.full, quality: o.type === 'jpeg' ? 85 : undefined, optimizeForSpeed: true });
	} finally {
		await ctx.close().catch(() => {});
	}
}

let running = 0;
const waiting = [];
function run(job) {
	return new Promise((resolve, reject) => {
		const go = () => {
			running++;
			job().then(resolve, reject).finally(() => { running--; const next = waiting.shift(); if (next) next(); else armIdle(); });
		};
		if (running < 1) go(); else waiting.push(go);
	});
}

function send(res, code, obj) {
	res.writeHead(code, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
	res.end(JSON.stringify(obj));
}

http.createServer(async (req, res) => {
	let q;
	try { q = new URL(req.url, 'http://x'); } catch (e) { return send(res, 400, { error: 'bad request' }); }
	if (req.method !== 'GET') return send(res, 405, { error: 'GET only' });
	if (q.pathname === '/') return send(res, 200, { ok: true, service: 'govdata-shots' });
	if (q.pathname !== '/capture') return send(res, 404, { error: 'not found' });
	const p = q.searchParams;
	if (!keyOk(p.get('api_key'))) return send(res, 401, { error: 'bad api key' });

	let target;
	try { target = new URL(p.get('url') || ''); } catch (e) { return send(res, 400, { error: 'url is required' }); }
	if (!/^https?:$/.test(target.protocol) || !ALLOWED_HOSTS.includes(target.hostname.toLowerCase())) return send(res, 403, { error: 'url not allowed' });
	if (waiting.length >= QUEUE_MAX) return send(res, 429, { error: 'queue full, retry later' });

	const type = p.get('type') === 'jpeg' || p.get('type') === 'jpg' ? 'jpeg' : 'png';
	const o = {
		url: target.href, type,
		width: Math.round(num(p.get('width'), 1200, 200, 2400)),
		height: Math.round(num(p.get('height'), 630, 200, 2400)),
		scale: num(p.get('scaleFactor'), 1, 1, 3),
		full: bool(p.get('fullPage')),
		delay: Math.round(num(p.get('delay'), 0, 0, 15) * 1000),
		timeout: Math.round(num(p.get('timeout'), 45, 5, 80) * 1000),
		dark: bool(p.get('darkMode')),
		hide: (p.get('hideElements') || '').replace(/[{}<>]/g, '').slice(0, 500),
	};
	const t0 = Date.now();
	try {
		const img = await run(() => capture(o));
		res.writeHead(200, { 'Content-Type': 'image/' + type, 'Content-Length': img.length, 'Cache-Control': 'no-store' });
		res.end(img);
		console.log(`200 ${target.pathname} ${Date.now() - t0}ms ${img.length}b`);
	} catch (e) {
		console.error(`500 ${target.pathname} ${Date.now() - t0}ms ${e && e.message}`);
		if (!res.headersSent) send(res, 500, { error: 'capture failed' });
	}
}).listen(PORT, '127.0.0.1', () => console.log(`govdata-shots on 127.0.0.1:${PORT}, hosts ${ALLOWED_HOSTS.join(' ')}`));
