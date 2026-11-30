/**
 * Product tour: coach marks for govdata.ca (self-contained, no dependencies).
 *
 * One step at a time, a dimmed backdrop isolates one interface element (the "hole") and a tooltip explains it:
 * title, short text, "Step n of N", Back / Next / Exit. Keyboard: Left/Right and Enter for Back/Next, Esc to exit;
 * focus moves into the tooltip and stays there (plus the highlighted element on steps that ask you to use it).
 *
 * Tours are registered with PT.tour.define() (see tour-steps.js):
 *   - "overview": walks across several pages; its state is kept in sessionStorage + localStorage so it resumes at the
 *     right step after each page load. Exit clears it.
 *   - one page tour per page (key = PT.tour.pageKey()).
 *
 * While a tour runs: <html class="pt-tour-active">, window.PT_TOUR_ACTIVE = true, and "pt:tour-start" / "pt:tour-end"
 * events on document, so every other popup, toast and upgrade notice on the site can stay silent.
 *
 * Step fields (all optional except title/text):
 *   page      page key the step belongs to ('*' = any page); the engine navigates to `url` when it differs.
 *   url       where to go for this step (overview only).
 *   target    CSS selector (first visible match of a comma list), {panel: 'heading text', within: 'selector'},
 *             or a function returning an element. No target = a centred step.
 *   title, text (trusted static HTML from tour-steps.js), placement ('bottom'|'top'|'right'|'left'),
 *   before()  runs before the target is looked up (may return a Promise); leave() when the step is left.
 *   timeout   ms to wait for a target that is rendered later (default 1500). Missing target: the step is skipped.
 *   demo      {type: 'type', into: selector, text: '...', then: function} : types text into a field, letter by letter.
 *   action    {event: 'click'|'submit'|'change'|'input', target: selector (default: the step target),
 *              wait: selector that must appear before moving on, auto: function run when Next is pressed instead}
 *             The highlighted element can be used; doing the action advances the tour.
 *   video     {src: 'file.webm', label: 'Watch: ...', alt: 'text alternative'}
 *   when()    the step is shown only when this returns true.
 *
 * @package PublicTech\Terminal
 */
(function () {
	'use strict';

	var W = window, D = document, HTML = D.documentElement;
	var CFG = W.PT_TOUR || {};
	var NAV_KEY = 'pt_tour_nav';   // the path the tour itself is navigating to (set by go(), read once by boot())
	var typed = [];                // fields the demo typed into: [field, original value], restored when the tour ends
	var STATE_KEY = 'pt_tour_state', SEEN_KEY = 'pt_tour_seen', SEEN_COOKIE = 'pt_tour_seen', PASS_COOKIE = 'pt_tour_pass';
	var STATE_TTL = 30 * 60 * 1000;           // matches the 30-minute tour pass
	var TOURS = {};
	var cur = null;                           // { id, tour, idx, el, token }
	var ui = null;                            // DOM nodes
	var token = 0, seq = 0, loopId = 0, lastRect = '', cleanups = [], stopFns = [], lastFocus = null, passPromise = null;
	var reduced = W.matchMedia && W.matchMedia('(prefers-reduced-motion: reduce)').matches;

	/* ---------------------------------------------------------------- helpers */

	function ls(k, v) { try { if (v === undefined) return W.localStorage.getItem(k); if (v === null) W.localStorage.removeItem(k); else W.localStorage.setItem(k, v); } catch (e) {} return null; }
	function ss(k, v) { try { if (v === undefined) return W.sessionStorage.getItem(k); if (v === null) W.sessionStorage.removeItem(k); else W.sessionStorage.setItem(k, v); } catch (e) {} return null; }
	function cookie(name) { var m = D.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)')); return m ? decodeURIComponent(m[1]) : null; }
	function setCookie(name, val, maxAge) {
		D.cookie = name + '=' + encodeURIComponent(val) + '; Max-Age=' + maxAge + '; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
	}
	function el(tag, cls, attrs) {
		var n = D.createElement(tag);
		if (cls) n.className = cls;
		if (attrs) Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
		return n;
	}
	function fire(node, type) {
		var ev;
		try { ev = new Event(type, { bubbles: true }); } catch (e) { ev = D.createEvent('Event'); ev.initEvent(type, true, true); }
		node.dispatchEvent(ev);
	}
	function visible(n) {
		if (!n || !n.isConnected || !n.getClientRects().length) return false;
		var r = n.getBoundingClientRect();
		if (r.width < 1 || r.height < 1) return false;
		var cs = W.getComputedStyle(n);
		return cs.visibility !== 'hidden' && cs.display !== 'none' && Number(cs.opacity) > 0.05;
	}
	function isField(n) {
		return !!(n && n.closest && n.closest('input,textarea,select,[contenteditable=""],[contenteditable="true"]'));
	}
	function vw() { return HTML.clientWidth || W.innerWidth; }
	function vh() { return HTML.clientHeight || W.innerHeight; }

	/* ------------------------------------------------------------------ pages */

	var PAGES = [
		['home', /^\/$/], ['explorer', /^\/data-explorer\/?$/], ['ai', /^\/ai\/?$/], ['stream', /^\/stream\/?$/],
		['groups', /^\/groups\/?$/], ['group', /^\/groups\/[^/]+\/?$/], ['countries', /^\/countries\/?$/],
		['country', /^\/country\/[^/]+\/?$/], ['map', /^\/spending-map\/?$/], ['aid', /^\/foreign-aid\/?$/],
		['chartbuilder', /^\/chart-builder\/?$/], ['charts', /^\/charts\/?$/], ['forum', /^\/forum(\/|$)/],
		['profile', /^\/profile\/?$/], ['directory', /^\/(directory|party|region|mp-party|mp-region)(\/|$)/],
		['mp', /^\/mp\/[^/]+\/?$/], ['hansard', /^\/hansard\/?$/], ['advertise', /^\/advertise\/?$/]
	];
	function pageKey() {
		if (D.querySelector('main.pt-gate')) return 'gate';
		var base = (CFG.base || '/').replace(/\/+$/, '');
		var path = location.pathname;
		if (base && path.indexOf(base) === 0) path = path.slice(base.length) || '/';
		for (var i = 0; i < PAGES.length; i++) if (PAGES[i][1].test(path)) return PAGES[i][0];
		// Page templates applied to Pages whose slug the owner chooses (the Immigration pages) name their tour.
		var tagged = D.querySelector('[data-pt-tour-page]');
		return tagged ? tagged.getAttribute('data-pt-tour-page') : '';
	}
	function onPage(p) { return !p || p === '*' || p === pageKey(); }
	function url(path) { return (CFG.base || '/').replace(/\/+$/, '') + path; }

	/* ------------------------------------------------------------------ state */

	function saveState() {
		if (!cur || !cur.tour.multiPage) return;
		var s = JSON.stringify({ tour: cur.id, step: cur.idx, ts: Date.now() });
		ss(STATE_KEY, s); ls(STATE_KEY, s);
	}
	function readState() {
		var raw = ss(STATE_KEY) || ls(STATE_KEY), s = null;
		try { s = raw ? JSON.parse(raw) : null; } catch (e) { s = null; }
		if (!s || !TOURS[s.tour] || typeof s.step !== 'number' || Date.now() - (s.ts || 0) > STATE_TTL) { clearState(); return null; }
		return s;
	}
	function clearState() { ss(STATE_KEY, null); ls(STATE_KEY, null); }
	function seen() { return ls(SEEN_KEY) === '1' || cookie(SEEN_COOKIE) === '1'; }
	function markSeen() { ls(SEEN_KEY, '1'); setCookie(SEEN_COOKIE, '1', 5 * 365 * 86400); }

	/* --------------------------------------------- tour pass (access gate) */

	function requestPass() {
		if (!CFG.rest || !CFG.anon) return Promise.resolve(null);
		if (cookie(PASS_COOKIE)) return Promise.resolve({ ok: true });
		passPromise = fetch(CFG.rest + '/tour/start', { method: 'POST', credentials: 'same-origin' })
			.then(function (r) { return r.json(); }).catch(function () { return null; });
		return passPromise;
	}
	function endPass() {
		if (!CFG.anon) return;
		setCookie(PASS_COOKIE, '', 0);
		if (CFG.rest) {
			try { fetch(CFG.rest + '/tour/end', { method: 'POST', credentials: 'same-origin', keepalive: true }).catch(function () {}); } catch (e) {}
		}
	}

	/* ------------------------------------------------------------------- flag */

	function setActive(on, id) {
		W.PT_TOUR_ACTIVE = on;
		HTML.classList.toggle('pt-tour-active', on);
		try { D.dispatchEvent(new CustomEvent(on ? 'pt:tour-start' : 'pt:tour-end', { detail: { tour: id } })); } catch (e) {}
	}

	/* --------------------------------------------------------------------- UI */

	function build() {
		if (ui) return ui;
		var root = el('div', 'pt-tour', { id: 'pt-tour' });
		var blocks = ['t', 'r', 'b', 'l'].map(function (s) { var b = el('div', 'pt-tour-block pt-tour-block-' + s); root.appendChild(b); return b; });
		var hole = el('div', 'pt-tour-hole', { 'aria-hidden': 'true' });
		var shield = el('div', 'pt-tour-shield', { 'aria-hidden': 'true' });
		var tip = el('div', 'pt-tour-tip', { role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'pt-tour-title', 'aria-describedby': 'pt-tour-text', tabindex: '-1' });
		tip.innerHTML =
			'<div class="pt-tour-top"><span class="pt-tour-count mono" id="pt-tour-count"></span>' +
			'<button type="button" class="pt-tour-x" data-tour="exit" aria-label="Exit the tour">×</button></div>' +
			'<h2 class="pt-tour-title" id="pt-tour-title"></h2>' +
			'<div class="pt-tour-text" id="pt-tour-text" aria-live="polite"></div>' +
			'<div class="pt-tour-media" hidden></div>' +
			'<div class="pt-tour-foot"><button type="button" class="pt-tour-btn pt-tour-exit" data-tour="exit">Exit tour</button>' +
			'<span class="pt-tour-nav"><button type="button" class="pt-tour-btn" data-tour="back">← Back</button>' +
			'<button type="button" class="pt-tour-btn pt-tour-primary" data-tour="next">Next →</button></span></div>';
		root.appendChild(hole);
		root.appendChild(shield);
		root.appendChild(tip);
		tip.addEventListener('click', function (e) {
			var b = e.target.closest('[data-tour]');
			if (!b) return;
			var a = b.getAttribute('data-tour');
			if (a === 'exit') stop('exit');
			else if (a === 'back') back();
			else if (a === 'next') next();
			else if (a === 'alt' && cur && cur.step && cur.step.alt) cur.step.alt.run();
			else if (a === 'video') toggleVideo();
		});
		ui = {
			root: root, blocks: blocks, hole: hole, shield: shield, tip: tip,
			count: tip.querySelector('.pt-tour-count'), title: tip.querySelector('.pt-tour-title'),
			text: tip.querySelector('.pt-tour-text'), media: tip.querySelector('.pt-tour-media'),
			back: tip.querySelector('[data-tour="back"]'), next: tip.querySelector('[data-tour="next"]'),
			nav: tip.querySelector('.pt-tour-nav')
		};
		return ui;
	}
	function mount() {
		build();
		if (!ui.root.isConnected) D.body.appendChild(ui.root);
		D.addEventListener('keydown', onKey, true);
		D.addEventListener('focusin', onFocusIn, true);
		W.addEventListener('resize', schedule);
		W.addEventListener('scroll', schedule, true);
	}
	function unmount() {
		D.removeEventListener('keydown', onKey, true);
		D.removeEventListener('focusin', onFocusIn, true);
		W.removeEventListener('resize', schedule);
		W.removeEventListener('scroll', schedule, true);
		if (ui && ui.root.isConnected) ui.root.remove();
		cancelAnimationFrame(loopId);
	}

	/* -------------------------------------------------------------- layout */

	function place(n, x, y, w, h) {
		n.style.left = Math.round(x) + 'px'; n.style.top = Math.round(y) + 'px';
		n.style.width = Math.max(0, Math.round(w)) + 'px'; n.style.height = Math.max(0, Math.round(h)) + 'px';
	}
	function layout() {
		if (!cur || !ui) return;
		var W0 = vw(), H0 = vh(), M = 8, G = 12, PAD = 6;
		var hx, hy, hw, hh, has = !!(cur.el && cur.el.isConnected);
		if (has) {
			var r = cur.el.getBoundingClientRect();
			hx = Math.max(2, r.left - PAD); hy = Math.max(2, r.top - PAD);
			hw = Math.min(W0 - 2, r.right + PAD) - hx; hh = Math.min(H0 - 2, r.bottom + PAD) - hy;
			if (hw < 4 || hh < 4) { hw = Math.max(hw, 0); hh = Math.max(hh, 0); }
		} else {
			hx = W0 / 2; hy = H0 / 2; hw = 0; hh = 0;
		}
		ui.root.classList.toggle('pt-tour-centered', !has);
		place(ui.hole, hx, hy, hw, hh);
		place(ui.shield, hx, hy, hw, hh);
		// Click blockers around the hole (transparent; the dimming is the hole's box-shadow).
		place(ui.blocks[0], 0, 0, W0, hy);
		place(ui.blocks[1], hx + hw, hy, W0 - hx - hw, hh);
		place(ui.blocks[2], 0, hy + hh, W0, H0 - hy - hh);
		place(ui.blocks[3], 0, hy, hx, hh);

		var tip = ui.tip;
		tip.style.maxHeight = (H0 - 2 * M) + 'px';
		var tw = tip.offsetWidth, th = tip.offsetHeight, x, y, pos = '';
		if (!has) {
			x = (W0 - tw) / 2; y = Math.max(M, (H0 - th) / 2); pos = 'center';
		} else {
			var fits = {
				bottom: hy + hh + G + th <= H0 - M,
				top: hy - G - th >= M,
				right: hx + hw + G + tw <= W0 - M && th <= H0 - 2 * M,
				left: hx - G - tw >= M && th <= H0 - 2 * M
			};
			var order = [cur.step.placement, 'bottom', 'top', 'right', 'left'];
			for (var i = 0; i < order.length; i++) if (order[i] && fits[order[i]]) { pos = order[i]; break; }
			var cx = hx + hw / 2, cy = hy + hh / 2;
			if (pos === 'bottom' || pos === 'top') {
				x = cx - tw / 2; y = pos === 'bottom' ? hy + hh + G : hy - G - th;
			} else if (pos === 'right' || pos === 'left') {
				x = pos === 'right' ? hx + hw + G : hx - G - tw; y = cy - th / 2;
			} else {
				// Nothing fits beside the element (it fills the screen): dock the tooltip to the bottom edge.
				pos = 'dock'; x = (W0 - tw) / 2; y = H0 - th - M;
			}
		}
		x = Math.max(M, Math.min(x, W0 - tw - M));
		y = Math.max(M, Math.min(y, H0 - th - M));
		tip.style.left = Math.round(x) + 'px';
		tip.style.top = Math.round(y) + 'px';
		tip.setAttribute('data-pos', pos);
	}
	function schedule() {
		cancelAnimationFrame(loopId);
		loopId = requestAnimationFrame(loop);
	}
	/* Re-position whenever the target moves (charts and tables load after the page; the page scrolls). */
	function loop() {
		if (!cur) return;
		if (cur.el && !cur.el.isConnected && cur.step.target) {
			var again = resolve(cur.step);
			if (again) cur.el = again;
		}
		var key = vw() + 'x' + vh() + '|' + ui.tip.offsetWidth + 'x' + ui.tip.offsetHeight;
		if (cur.el && cur.el.isConnected) {
			var r = cur.el.getBoundingClientRect();
			key += '|' + Math.round(r.left) + ',' + Math.round(r.top) + ',' + Math.round(r.width) + ',' + Math.round(r.height);
		}
		if (key !== lastRect) { lastRect = key; layout(); }
		loopId = requestAnimationFrame(loop);
	}

	/* ----------------------------------------------------------- targets */

	function findPanel(spec) {
		var scope = spec.within ? D.querySelector(spec.within) : D;
		if (!scope) return null;
		var needle = String(spec.panel).toLowerCase();
		var list = scope.querySelectorAll(spec.sel || '.panel');
		for (var i = 0; i < list.length; i++) {
			var h = list[i].querySelector('.hd h2, .hd h3, h2, h3');
			if (h && h.textContent.toLowerCase().indexOf(needle) !== -1 && visible(list[i])) return list[i];
		}
		return null;
	}
	function resolve(step) {
		var t = step.target;
		if (!t) return null;
		try {
			if (typeof t === 'function') { var f = t(); return visible(f) ? f : null; }
			if (typeof t === 'object') return findPanel(t);
			var list = D.querySelectorAll(t);
			for (var i = 0; i < list.length; i++) if (visible(list[i]) && !(ui && ui.root.contains(list[i]))) return list[i];
		} catch (e) { /* bad selector: treat as missing */ }
		return null;
	}
	function waitFor(fn, ms) {
		return new Promise(function (res) {
			var t0 = Date.now();
			(function poll() {
				var v = fn();
				if (v || Date.now() - t0 >= ms) return res(v || null);
				setTimeout(poll, 100);
			})();
		});
	}

	/* --------------------------------------------------------------- steps */

	function clearStep() {
		cleanups.splice(0).forEach(function (f) { try { f(); } catch (e) {} });
		if (cur && cur.step && cur.step.leave) { try { cur.step.leave(); } catch (e) {} }
		if (ui) { ui.media.hidden = true; ui.media.innerHTML = ''; }
	}
	function steps() { return cur ? cur.tour.steps : []; }

	function show(i, dir) {
		dir = dir || 1;
		var list = steps();
		var my = ++token;
		clearStep();
		if (i < 0) { i = 0; dir = 1; }
		if (i >= list.length) { stop('done'); return; }
		var step = list[i];
		if (step.when && !safe(step.when)) { show(i + dir, dir); return; }
		if (!onPage(step.page)) {
			if (step.url) { cur.idx = i; cur.pending = null; saveState(); go(step.url); return; }
			show(i + dir, dir);
			return;
		}
		// The previous step stays on screen, untouched, until this one is ready (its target may render later).
		cur.pending = i;
		Promise.resolve(step.before ? safe(step.before) : null).then(function () {
			if (my !== token) return null;
			return step.target ? waitFor(function () { return resolve(step); }, step.timeout || 1500) : null;
		}).then(function (target) {
			if (my !== token) return;
			if (step.target && !target) {
				if (step.fallback === 'center') { present(step, null, i); return; }
				show(i + dir, dir);   // missing target: skip the step quietly
				return;
			}
			present(step, target, i);
		});
	}
	function safe(fn) { try { return fn(cur); } catch (e) { return null; } }

	function present(step, target, i) {
		mount();
		if (i != null) cur.idx = i;
		cur.pending = null;
		cur.step = step;
		saveState();
		var list = steps(), total = list.length, n = cur.idx + 1;
		cur.el = target;
		ui.count.textContent = (cur.tour.label ? cur.tour.label + ' · ' : '') + 'Step ' + n + ' of ' + total;
		ui.title.textContent = step.title || '';
		ui.text.innerHTML = step.text || '';
		ui.back.disabled = cur.idx === 0;
		var nxt = list[cur.idx + 1];
		ui.next.textContent = !nxt ? 'Finish' : (step.nextLabel || (nxt.page && nxt.page !== '*' && !onPage(nxt.page) && nxt.pageName ? 'Next: ' + nxt.pageName + ' →' : 'Next →'));
		var oldAlt = ui.nav.querySelector('[data-tour="alt"]');
		if (oldAlt) oldAlt.remove();
		if (step.alt && (!step.alt.when || step.alt.when())) {
			var a = el('button', 'pt-tour-btn', { type: 'button', 'data-tour': 'alt' });
			a.textContent = step.alt.label;
			ui.nav.insertBefore(a, ui.back);
		}
		if (step.video && CFG.video) {
			ui.media.hidden = false;
			ui.media.innerHTML = '<button type="button" class="pt-tour-btn pt-tour-vbtn" data-tour="video" aria-expanded="false">▶ ' +
				escapeText(step.video.label || 'Watch a short video') + '</button>';
		}
		var interactive = !!step.action;
		ui.root.classList.toggle('pt-tour-interactive', interactive);
		ui.root.setAttribute('data-step', step.id || String(cur.idx));
		ui.root.setAttribute('data-seq', String(++seq));
		if (target) scrollToTarget(target);
		lastRect = '';
		layout();
		schedule();
		focusTip();
		if (step.demo) runDemo(step);
		if (step.action) bindAction(step, target);
		if (step.shown) safe(step.shown);
	}
	function escapeText(s) { var d = D.createElement('div'); d.textContent = s; return d.innerHTML; }

	function scrollToTarget(t) {
		var r = t.getBoundingClientRect(), H0 = vh();
		var top = 70;                                  // leave room for the sticky header
		if (r.top >= top && r.bottom <= H0 - 8) return;
		var y = W.pageYOffset + r.top - (r.height < H0 * 0.55 ? (H0 - r.height) / 3 : top);
		W.scrollTo({ top: Math.max(0, y), behavior: reduced ? 'auto' : 'smooth' });
	}
	function focusTip() {
		if (!ui) return;
		try { ui.tip.focus({ preventScroll: true }); } catch (e) { ui.tip.focus(); }
	}

	/* Type example text into a field, letter by letter (all at once when the visitor prefers reduced motion). */
	function runDemo(step) {
		var d = step.demo, field = D.querySelector(d.into);
		if (!field) return;
		var text = String(d.text || ''), i = 0, timer = 0, my = token;
		if (!typed.some(function (t) { return t[0] === field; })) typed.push([field, field.value]);
		var finish = function () {
			field.value = text; fire(field, 'input');
			if (d.then && my === token) setTimeout(function () { if (my === token) safe(d.then); }, 250);
		};
		field.value = ''; fire(field, 'input');
		if (reduced) { finish(); return; }
		timer = setInterval(function () {
			if (my !== token) { clearInterval(timer); return; }
			i++;
			field.value = text.slice(0, i);
			fire(field, 'input');
			if (i >= text.length) { clearInterval(timer); finish(); }
		}, d.speed || 45);
		cleanups.push(function () { clearInterval(timer); if (field.value !== text && my === token) field.value = text; });
	}

	/* "Do it" steps: using the highlighted element moves the tour on. Next does it for you (action.auto). */
	function bindAction(step, target) {
		var a = step.action, node = a.target ? D.querySelector(a.target) : target, my = token;
		if (!node) return;
		var done = false;
		var go2 = function () {
			if (done || my !== token) return;
			done = true;
			var w = a.wait ? waitFor(function () { return D.querySelector(a.wait); }, a.timeout || 8000) : Promise.resolve(true);
			w.then(function () { if (my === token) show(cur.idx + 1, 1); });
		};
		node.addEventListener(a.event || 'click', go2);
		cleanups.push(function () { node.removeEventListener(a.event || 'click', go2); });
		cur.action = { run: function () { if (a.auto) safe(a.auto); else if ((a.event || 'click') === 'click') node.click(); go2(); } };
		cleanups.push(function () { cur.action = null; });
	}

	function toggleVideo() {
		var v = cur && cur.step && cur.step.video;
		if (!v) return;
		var btn = ui.media.querySelector('[data-tour="video"]');
		var box = ui.media.querySelector('.pt-tour-vbox');
		if (box) { box.remove(); btn.setAttribute('aria-expanded', 'false'); schedule(); return; }
		box = el('div', 'pt-tour-vbox');
		var id = 'pt-tour-vt-' + token;
		var video = el('video', 'pt-tour-video', { controls: '', muted: '', playsinline: '', preload: 'metadata', 'aria-describedby': id });
		video.muted = true;
		video.src = CFG.video + v.src;
		var alt = el('p', 'pt-tour-valt', { id: id });
		alt.textContent = 'What the video shows: ' + (v.alt || '');
		box.appendChild(video);
		box.appendChild(alt);
		ui.media.appendChild(box);
		btn.setAttribute('aria-expanded', 'true');
		video.addEventListener('loadedmetadata', schedule);
		schedule();
	}

	/* ------------------------------------------------------------- control */

	function at() { return cur.pending != null ? cur.pending : cur.idx; }
	function next() {
		if (!cur) return;
		if (cur.action && cur.pending == null) { cur.action.run(); return; }
		show(at() + 1, 1);
	}
	function back() {
		if (!cur || at() === 0) return;
		show(at() - 1, -1);
	}
	function go(path) {
		var target = url(path);
		try { ss(NAV_KEY, new URL(target, location.href).pathname); } catch (e) {}
		var leave = function () { location.href = target; };
		// Wait (briefly) for the tour pass so the next page is not counted toward the anonymous allowance.
		if (passPromise) {
			var t = setTimeout(leave, 3000);
			passPromise.then(function () { clearTimeout(t); leave(); });
		} else leave();
	}

	function start(id, opts) {
		opts = opts || {};
		if (id === 'page') id = pageTourId();
		var t = TOURS[id];
		if (!t) return false;
		if (cur) stop('restart', true);
		lastFocus = D.activeElement;
		markSeen();
		cur = { id: id, tour: t, idx: 0 };
		setActive(true, id);
		if (t.multiPage && !opts.resume) requestPass();
		show(opts.at || 0, 1);
		return true;
	}
	function stop(reason, quiet) {
		if (!cur) return;
		var id = cur.id, multi = cur.tour.multiPage;
		token++;
		clearStep();
		unmount();
		stopFns.splice(0).forEach(function (f) { try { f(reason); } catch (e) {} });
		clearState();
		if (multi) endPass();
		cur = null;
		setActive(false, id);
		// Give back the visitor's own search boxes: the demo's example text goes, what was there before returns.
		typed.splice(0).forEach(function (t) { try { if (t[0].isConnected) { t[0].value = t[1]; fire(t[0], 'input'); } } catch (e) {} });
		if (!quiet) {
			var back2 = lastFocus && lastFocus !== D.body && visible(lastFocus) ? lastFocus : D.getElementById('pt-tour-btn');
			if (back2 && back2.focus) { try { back2.focus({ preventScroll: true }); } catch (e) {} }
		}
	}
	/* The visitor left the tour's route (followed a link): offer to continue where they were, or exit. */
	function paused(i) {
		var list = steps(), dest = list[i];
		token++;
		cur.idx = i;
		if (pageKey() === 'gate') {
			// The server asked for a sign-in (no tour pass could be issued): skip to the next page of the tour.
			var j = i;
			while (j < list.length && list[j].page === dest.page) j++;
			cur.step = {
				id: 'gate', title: 'This page needs a free sign-in',
				text: '<p>The tour could not open this page without counting it, and today’s free data pages are used up. You can skip to the next part of the tour, or exit.</p>',
				nextLabel: j < list.length ? 'Skip ahead →' : 'Finish'
			};
			present(cur.step, null);
			cur.action = { run: function () { if (j < list.length && list[j].url) { cur.idx = j; saveState(); go(list[j].url); } else stop('done'); } };
			return;
		}
		cur.step = {
			id: 'paused', title: 'The tour is paused',
			text: '<p>This page is not part of the overview tour. Continue where you left off, or exit the tour and look around.</p>',
			nextLabel: 'Continue the tour →'
		};
		present(cur.step, null);
		cur.action = { run: function () { go(dest.url); } };
	}
	function pageTourId() { var k = pageKey(); return TOURS['page:' + k] ? 'page:' + k : ''; }

	/* -------------------------------------------------------------- keyboard */

	function focusables() {
		var list = Array.prototype.slice.call(ui.tip.querySelectorAll('button:not([disabled]),a[href],video[controls]'));
		if (cur && cur.step && cur.step.action && cur.el) {
			var inner = cur.el.matches('a[href],button,input,select,textarea') ? [cur.el] : [];
			inner = inner.concat(Array.prototype.slice.call(cur.el.querySelectorAll('a[href],button:not([disabled]),input:not([type="hidden"]),select,textarea')));
			list = list.concat(inner.filter(visible));
		}
		return list;
	}
	function allowed(n) {
		return ui && (ui.tip.contains(n) || (cur && cur.step && cur.step.action && cur.el && cur.el.contains(n)));
	}
	function onFocusIn(e) {
		if (!cur || !ui) return;
		if (!allowed(e.target)) focusTip();
	}
	function onKey(e) {
		if (!cur || !ui) return;
		var k = e.key;
		if (k === 'Escape' || k === 'Esc') { e.preventDefault(); e.stopPropagation(); stop('exit'); return; }
		if (k === 'Tab') {
			var f = focusables();
			if (!f.length) { e.preventDefault(); focusTip(); return; }
			var i = f.indexOf(D.activeElement);
			e.preventDefault();
			var j = e.shiftKey ? (i <= 0 ? f.length - 1 : i - 1) : (i === -1 || i === f.length - 1 ? 0 : i + 1);
			f[j].focus();
			return;
		}
		var inField = isField(e.target) && !ui.tip.contains(e.target);
		if (inField || e.altKey || e.ctrlKey || e.metaKey) return;
		if (k === 'ArrowRight') { e.preventDefault(); e.stopPropagation(); next(); }
		else if (k === 'ArrowLeft') { e.preventDefault(); e.stopPropagation(); back(); }
		else if (k === 'Enter') {
			var t = e.target;
			if (t && t.closest && t.closest('button,a[href],video') && ui.tip.contains(t)) return;   // the button handles it
			if (t && cur.el && cur.el.contains(t)) return;                                          // using the highlighted element
			e.preventDefault(); e.stopPropagation(); next();
		}
	}

	/* -------------------------------------------------------------- launcher */

	function launcher() {
		var btn = D.getElementById('pt-tour-btn');
		if (!btn) {
			var host = D.querySelector('header.shell .header-r');
			if (!host) return;
			btn = el('button', 'htool pt-tour-launch', { id: 'pt-tour-btn', type: 'button', 'aria-haspopup': 'menu', 'aria-expanded': 'false', 'aria-controls': 'pt-tour-menu' });
			btn.innerHTML = '<span aria-hidden="true">?</span> Tour';
			host.insertBefore(btn, host.firstChild);
		}
		var menu = D.getElementById('pt-tour-menu');
		if (!menu) {
			menu = el('div', 'pt-tour-menu', { id: 'pt-tour-menu', role: 'menu', hidden: '' });
			menu.innerHTML = '<button type="button" role="menuitem" data-tour-start="overview">Overview tour <span>the whole site, about 4 minutes</span></button>' +
				'<button type="button" role="menuitem" data-tour-start="page">Tour this page <span></span></button>';
			D.body.appendChild(menu);
		}
		var pageBtn = menu.querySelector('[data-tour-start="page"]');
		var pid = pageTourId();
		pageBtn.disabled = !pid;
		pageBtn.querySelector('span').textContent = pid ? (TOURS[pid].title || '') : 'no tour for this page';
		var close = function (refocus) {
			menu.hidden = true; btn.setAttribute('aria-expanded', 'false');
			if (refocus) btn.focus();
		};
		var open = function () {
			var r = btn.getBoundingClientRect();
			menu.hidden = false;
			menu.style.top = Math.round(r.bottom + 6) + 'px';
			menu.style.left = Math.round(Math.max(8, Math.min(r.right - menu.offsetWidth, vw() - menu.offsetWidth - 8))) + 'px';
			btn.setAttribute('aria-expanded', 'true');
			var first = menu.querySelector('button:not([disabled])');
			if (first) first.focus();
		};
		btn.addEventListener('click', function (e) { e.preventDefault(); if (menu.hidden) open(); else close(true); });
		menu.addEventListener('click', function (e) {
			var b = e.target.closest('[data-tour-start]');
			if (!b || b.disabled) return;
			close(false);
			start(b.getAttribute('data-tour-start'));
		});
		menu.addEventListener('keydown', function (e) {
			var items = Array.prototype.slice.call(menu.querySelectorAll('button:not([disabled])'));
			var i = items.indexOf(D.activeElement);
			if (e.key === 'Escape') { e.preventDefault(); close(true); }
			else if (e.key === 'ArrowDown') { e.preventDefault(); items[(i + 1) % items.length].focus(); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); items[(i - 1 + items.length) % items.length].focus(); }
			else if (e.key === 'Tab') close(false);
		});
		D.addEventListener('click', function (e) { if (!menu.hidden && !menu.contains(e.target) && !btn.contains(e.target)) close(false); });
		W.addEventListener('resize', function () { close(false); });
	}

	/* ---------------------------------------------------------------- boot */

	var BOT = /bot|crawl|spider|slurp|mediapartners|facebookexternalhit|embedly|preview|lighthouse|pagespeed|gtmetrix|headless|phantom|puppeteer|playwright|selenium|python|curl|wget|httpclient|screenshot|validator/i;
	function isBot() { return !!(navigator.webdriver || BOT.test(navigator.userAgent || '')); }
	function autoAllowed() {
		if (!CFG.auto || seen() || isBot()) return false;
		if (/[?&]pt_raw_render=/.test(location.search)) return false;
		if (W.matchMedia && W.matchMedia('print').matches) return false;
		if (pageKey() === 'gate' || !TOURS.overview) return false;
		return true;
	}

	function boot() {
		if (/[?&]pt_raw_render=/.test(location.search)) return;
		launcher();
		var q = new URLSearchParams(location.search).get('tour');
		if (q === 'overview' || q === 'page') {
			if (W.history && W.history.replaceState) {
				var u = new URL(location.href); u.searchParams.delete('tour');
				W.history.replaceState(W.history.state, '', u.pathname + u.search + u.hash);
			}
			clearState();
			start(q);
			return;
		}
		var s = readState();
		var expected = ss(NAV_KEY);
		ss(NAV_KEY, null);
		if (s) {
			// Continue only when the tour itself brought the visitor here (its Next button), or on a reload of the
			// page of the saved step. If the visitor went somewhere else on their own, the tour ends quietly: no
			// overlay, no example typed into their search box, no "paused" box. The Tour button restarts it.
			var norm = function (p) { return String(p || '').replace(/\/+$/, ''); };
			var savedStep = TOURS[s.tour].steps[s.step];
			if (norm(expected) !== norm(location.pathname) && !(savedStep && onPage(savedStep.page))) {
				clearState();
				if (TOURS[s.tour].multiPage) endPass();
				s = null;
				return;
			}
		}
		if (s) {
			lastFocus = null;
			cur = { id: s.tour, tour: TOURS[s.tour], idx: s.step };
			setActive(true, s.tour);
			var list = cur.tour.steps, i = s.step;
			// Arrived on another page than the saved step's (the visitor followed a link): go to this page's first step.
			if (list[i] && !onPage(list[i].page)) {
				for (var j = 0; j < list.length; j++) if (list[j].page === pageKey()) { i = j; break; }
			}
			if (list[i] && !onPage(list[i].page) && list[i].url) { paused(i); return; }
			show(i, 1);
			return;
		}
		if (autoAllowed()) {
			setTimeout(function () { if (!cur && !seen()) start('overview', { auto: true }); }, CFG.autoDelay != null ? CFG.autoDelay : 900);
		}
	}

	W.PT = W.PT || {};
	W.PT.tour = {
		define: function (id, def) { TOURS[id] = def; return def; },
		tours: TOURS,
		start: start,
		stop: stop,
		next: next,
		back: back,
		pageKey: pageKey,
		pageTourId: pageTourId,
		active: function () { return !!cur; },
		current: function () { return cur ? { tour: cur.id, step: cur.idx, id: cur.step && cur.step.id, target: cur.el, pending: cur.pending, seq: seq } : null; },
		onStop: function (fn) { stopFns.push(fn); },
		boot: boot,
		url: url,
		cfg: CFG
	};
	W.PT_TOUR_ACTIVE = false;
	/* tour-steps.js registers the tours, then calls PT.tour.boot(). */
})();
