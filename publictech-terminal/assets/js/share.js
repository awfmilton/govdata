/* Share any chart, table or book page.
 *
 * Every shareable element gets a small share icon inside its own frame, in the bottom-right corner (pinned to the
 * visible bottom edge on long tables and pages). The icon opens a menu (copy link, X, Facebook, LinkedIn, Reddit,
 * Bluesky, email, and the device's share sheet) for a short link https://www.govdata.ca/s/{code}/ whose preview
 * picture is that element alone (Share_Cards in publictech-core).
 *
 * Elements are named by a key that does not depend on who is looking: the element's id, or the id of the nearest
 * section around it plus its position there. The picture is taken of the page opened with ?pt_share={key}: this
 * script then hides everything but that element and frames it as a 1200x630 govdata card.
 *
 * Opening a share link lands on the page with #share-{key}: the element is scrolled into view and outlined.
 */
(function () {
	'use strict';
	var W = window, D = document;
	var CFG = W.PT_SHARE || {};
	var params = new URLSearchParams(location.search);
	var CAPTURE = params.get('pt_share');
	if (params.has('pt_raw_render')) return;

	var KINDS = {
		chart: '.chart-host, .home-chart, #ptMapWrap, [data-pt-chart-id]',
		table: 'table',
		page: 'article.sg-page[id]'
	};
	// Results that depend on what a visitor typed, private pages, and tooltip tables are not shareable.
	var EXCLUDE = 'header, nav, footer, form, .bb, .bb-tooltip-container, .chart-host table, #askOut, #de-results-area, #pt-qb-results-wrap, table.stream, .pt-share-menu, .pt-tour-tip, [data-pt-share="off"], body[class*="template-chart-gallery"], body[class*="template-profile"], body[class*="template-checkout"]';
	var SCOPE_SKIP = /^(pt-main|sg-main|main|content|page|primary|wpadminbar)$/;

	function slug(s) {
		return String(s || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '')
			.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60);
	}
	function excluded(el) {
		if (el.closest(EXCLUDE)) return true;
		// A chart inside another chart container (e.g. a map's inner layer) is part of the outer one.
		var outer = el.parentElement && el.parentElement.closest(KINDS.chart);
		return !!(outer && el.matches(KINDS.chart));
	}
	function candidates(kind, root) {
		return Array.prototype.filter.call((root || D).querySelectorAll(KINDS[kind]), function (el) { return !excluded(el); });
	}
	function scopeOf(el) {
		var a = el.parentElement;
		while (a && a !== D.body) {
			if (a.id && !SCOPE_SKIP.test(a.id) && !/^pt-share/.test(a.id)) return a;
			a = a.parentElement;
		}
		return null;
	}
	/* Key: kind + own id, or kind + section id + position in that section, or kind + position on the page. */
	function keyFor(el, kind) {
		if (el.id && !/^pt-share/.test(el.id)) return kind + '-' + slug(el.id);
		var sc = scopeOf(el);
		var list = sc ? candidates(kind, sc).filter(function (c) { return scopeOf(c) === sc && !(c.id && !/^pt-share/.test(c.id)); })
			: candidates(kind).filter(function (c) { return !scopeOf(c) && !(c.id && !/^pt-share/.test(c.id)); });
		var i = list.indexOf(el);
		return (kind + '-' + (sc ? slug(sc.id) + '-' : '') + (i < 0 ? 0 : i + 1)).slice(0, 120);
	}
	function textOf(el) { return el ? String(el.textContent || '').replace(/\s+/g, ' ').replace(/^[◇▸•·\s]+/, '').trim() : ''; }
	function headingBefore(el) {
		var panel = el.closest('.panel');
		if (panel) {
			var h = panel.querySelector('.hd h3, .hd h2, h3, h2');
			if (h && !el.contains(h)) return textOf(h);
		}
		// Nearest heading above the element in document order.
		var hs = D.querySelectorAll('main h1, main h2, main h3, article h1, article h2, article h3'), best = '';
		for (var i = 0; i < hs.length; i++) {
			if (hs[i].compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING) best = textOf(hs[i]); else break;
		}
		return best;
	}
	function pageTitle() { return String(D.title || '').replace(/\s*[–|-]\s*GOVDATA\s*$/i, '').trim(); }
	function titleFor(el, kind) {
		if (kind === 'page') {
			var head = el.querySelector('.sg-pagehead');
			var where = head ? Array.prototype.map.call(head.children.length ? head.children : [head], textOf).filter(Boolean).join(' · ').slice(0, 120) : '';
			return (pageTitle() + (where ? ' — ' + where : '')).slice(0, 200);
		}
		if (kind === 'table' && el.caption && textOf(el.caption)) return textOf(el.caption).slice(0, 200);
		return (headingBefore(el) || pageTitle()).slice(0, 200);
	}
	function frameFor(el, kind) {
		if (kind !== 'table') return el;
		// A table's own wrapper (one that holds nothing else), unless it scrolls: then a frame of our own around it,
		// so the icon stays put while the table scrolls sideways.
		var f = el;
		while (f.parentElement && f.parentElement.children.length === 1 && !f.parentElement.matches('.panel, .bd, main, article, section, body')) f = f.parentElement;
		var cs = getComputedStyle(f);
		if (f === el || cs.overflowX !== 'visible' || cs.overflowY !== 'visible' || cs.display === 'table') {
			if (f.parentElement && f.parentElement.classList.contains('pt-share-frame')) return f.parentElement;
			var wrap = D.createElement('div');
			wrap.className = 'pt-share-frame';
			f.parentNode.insertBefore(wrap, f);
			wrap.appendChild(f);
			return wrap;
		}
		return f;
	}

	/* ------------------------------------------------------------ capture surface (?pt_share=key) */

	if (CAPTURE) {
		D.documentElement.classList.add('pt-share-capturing');
		var started = Date.now();
		var findTarget = function () {
			for (var kind in KINDS) {
				var list = candidates(kind);
				for (var i = 0; i < list.length; i++) if (keyFor(list[i], kind) === CAPTURE) return { el: list[i], kind: kind };
			}
			return null;
		};
		var ready = function (t) {
			if (!t) return false;
			if (t.kind === 'chart') return !!t.el.querySelector('svg, canvas, img');
			if (t.kind === 'table') return t.el.rows && t.el.rows.length > 1;
			return true;
		};
		var build = function (t) {
			var card = D.createElement('div');
			card.className = 'pt-share-card';
			var title = t ? titleFor(t.el, t.kind) : pageTitle();
			card.innerHTML = '<div class="pt-share-card-hd"><span class="pt-share-card-mark" aria-hidden="true"><i></i></span>' +
				'<span class="pt-share-card-brand">GOVDATA</span><span class="pt-share-card-site">govdata.ca</span></div>' +
				'<div class="pt-share-card-kicker"></div><div class="pt-share-card-title"></div>' +
				'<div class="pt-share-card-ft"><span class="pt-share-card-src"></span><span>govdata.ca · Canadian public data, in one place</span></div>';
			card.querySelector('.pt-share-card-title').textContent = title;
			// The page the element comes from, above its title, unless the title already says it.
			if (t && title.toLowerCase().indexOf(pageTitle().toLowerCase()) < 0) card.querySelector('.pt-share-card-kicker').textContent = pageTitle();
			else card.classList.add('pt-share-card-nokicker');
			card.querySelector('.pt-share-card-src').textContent = 'Data retrieved ' + new Date().toLocaleDateString('en-CA', { year: 'numeric', month: 'long', day: 'numeric' }) + ' · Source: govdata.ca';
			D.body.appendChild(card);
			if (!t) { card.classList.add('pt-share-card-only'); return; }
			// Keep the element where it is (its own styles apply) and hide everything around it.
			var node = t.kind === 'table' ? frameFor(t.el, 'table') : t.el;
			node.classList.add('pt-share-subject', 'pt-share-subject-' + t.kind);
			for (var a = node; a && a !== D.body; a = a.parentElement) {
				if (a !== node) a.classList.add('pt-share-path');
				Array.prototype.forEach.call(a.parentElement ? a.parentElement.children : [], function (sib) {
					if (sib !== a && sib !== card) sib.classList.add('pt-share-hidden');
				});
			}
			if (t.kind === 'table') {
				// Rows that do not fit are dropped, with a line saying how many more there are.
				requestAnimationFrame(function () {
					var limit = node.getBoundingClientRect().top + 430, rows = t.el.tBodies.length ? t.el.tBodies[0].rows : t.el.rows, hidden = 0;
					for (var i = 0; i < rows.length; i++) if (rows[i].getBoundingClientRect().bottom > limit) { rows[i].style.display = 'none'; hidden++; }
					if (hidden) {
						var more = D.createElement('div');
						more.className = 'pt-share-more';
						more.textContent = '+ ' + hidden + ' more row' + (hidden === 1 ? '' : 's') + ' on govdata.ca';
						node.appendChild(more);
					}
				});
			}
			W.dispatchEvent(new Event('resize'));
		};
		var tick = function () {
			var t = findTarget();
			if (ready(t) || Date.now() - started > 9000) {
				build(t);
				D.documentElement.setAttribute('data-pt-share-ready', t ? '1' : '0');
				return;
			}
			setTimeout(tick, 250);
		};
		if (D.readyState === 'loading') D.addEventListener('DOMContentLoaded', tick); else tick();
		return;
	}

	/* ------------------------------------------------------------ share icons */

	// A masked span, not an inline <svg>: chart CSS (.chart-host svg{width:100%}) and chart scripts that look for an
	// <svg> in their box must not touch the icon.
	var ICON = '<span class="pt-share-ico" aria-hidden="true"></span>';

	/* Tables and pages can be taller than the screen: keep their icon at the visible bottom edge of the frame. */
	var tall = [], placing = 0;
	function place() {
		placing = 0;
		var vh = W.innerHeight;
		tall = tall.filter(function (t) { return t.frame.isConnected; });
		tall.forEach(function (t) {
			var r = t.frame.getBoundingClientRect(), off = 0;
			if (r.bottom > vh && r.top < vh) off = Math.max(vh - r.bottom, r.top + 40 - r.bottom);
			t.dock.style.transform = off ? 'translateY(' + Math.round(off) + 'px)' : '';
		});
	}
	function queuePlace() { if (!placing) placing = W.requestAnimationFrame(place); }
	W.addEventListener('scroll', queuePlace, { passive: true });
	W.addEventListener('resize', queuePlace);

	function rest(path, body) {
		var base = (CFG.rest || '/wp-json/publictech/v1').replace(/\/+$/, '');
		var headers = { 'Content-Type': 'application/json' };
		if (CFG.nonce) headers['X-WP-Nonce'] = CFG.nonce;
		return fetch(base + path, { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify(body || {}) })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok && !d.code) throw new Error(d.message || 'error'); if (!r.ok) throw new Error(d.message || 'error'); return d; }); });
	}

	function attach(el, kind) {
		// Checked every time: a chart that redraws clears its box, icon included, and gets a new one.
		var frame = frameFor(el, kind);
		if (frame.querySelector(':scope > .pt-share-dock')) return;
		var cs = getComputedStyle(frame);
		if (cs.position === 'static') frame.classList.add('pt-share-rel');
		var dock = D.createElement('div');
		dock.className = 'pt-share-dock';
		if (kind !== 'chart') { tall.push({ frame: frame, dock: dock }); queuePlace(); }
		var btn = D.createElement('button');
		btn.type = 'button';
		btn.className = 'pt-share-btn';
		btn.setAttribute('aria-label', 'Share');
		btn.setAttribute('aria-haspopup', 'true');
		btn.setAttribute('aria-expanded', 'false');
		btn.setAttribute('data-tip', 'Share');
		btn.innerHTML = ICON;
		dock.appendChild(btn);
		frame.appendChild(dock);
		btn.addEventListener('click', function (e) {
			e.preventDefault();
			e.stopPropagation();
			toggleMenu(btn, el, kind);
		});
	}

	var open = null;
	function closeMenu(focusBack) {
		if (!open) return;
		open.menu.remove();
		open.btn.setAttribute('aria-expanded', 'false');
		if (focusBack) open.btn.focus();
		open = null;
	}
	function intents(u, t) {
		var eu = encodeURIComponent(u), et = encodeURIComponent(t);
		return [
			['X', 'https://x.com/intent/post?url=' + eu + '&text=' + et],
			['Facebook', 'https://www.facebook.com/sharer/sharer.php?u=' + eu],
			['LinkedIn', 'https://www.linkedin.com/sharing/share-offsite/?url=' + eu],
			['Reddit', 'https://www.reddit.com/submit?url=' + eu + '&title=' + et],
			['Bluesky', 'https://bsky.app/intent/compose?text=' + encodeURIComponent(t + ' ' + u)],
			['Email', 'mailto:?subject=' + et + '&body=' + encodeURIComponent(t + '\n\n' + u)]
		];
	}
	function toggleMenu(btn, el, kind) {
		if (open && open.btn === btn) { closeMenu(true); return; }
		closeMenu(false);
		var title = titleFor(el, kind);
		var menu = D.createElement('div');
		menu.className = 'pt-share-menu';
		menu.setAttribute('role', 'dialog');
		menu.setAttribute('aria-label', 'Share');
		menu.innerHTML = '<div class="pt-share-menu-hd">Share</div><div class="pt-share-menu-items"></div><div class="pt-share-status" role="status" aria-live="polite">Making a link…</div>';
		btn.parentNode.appendChild(menu);
		btn.setAttribute('aria-expanded', 'true');
		open = { btn: btn, menu: menu };
		var items = menu.querySelector('.pt-share-menu-items'), status = menu.querySelector('.pt-share-status');
		var path = location.pathname, key = keyFor(el, kind);
		rest('/share', { path: path, key: key, kind: kind, title: title, page_title: pageTitle() }).then(function (d) {
			if (!open || open.menu !== menu) return;
			var u = d.url;
			var copy = D.createElement('button');
			copy.type = 'button';
			copy.textContent = 'Copy link';
			copy.addEventListener('click', function () {
				var done = function () { status.textContent = 'Link copied.'; };
				if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(u).then(done, function () { prompt('Copy this link', u); });
				else { prompt('Copy this link', u); }
			});
			items.appendChild(copy);
			var nat = null;
			if (navigator.share) {
				nat = D.createElement('button');
				nat.type = 'button';
				nat.textContent = 'Share…';
				nat.addEventListener('click', function () { navigator.share({ title: title, url: u }).catch(function () {}); });
				items.appendChild(nat);
			}
			intents(u, title).forEach(function (it) {
				var a = D.createElement('a');
				a.href = it[1];
				a.textContent = it[0];
				if (it[0] !== 'Email') { a.target = '_blank'; a.rel = 'noopener noreferrer'; }
				items.appendChild(a);
			});
			var first = items.querySelector('button, a');
			if (first) first.focus();
			if (d.image) { status.textContent = 'Preview picture ready.'; return; }
			// Social apps read the link's card once, when the post is written, and keep it: wait for the picture
			// before offering them (Copy link stays available).
			var social = [].slice.call(items.querySelectorAll('a[target="_blank"]'));
			if (nat) social.push(nat);
			var block = function (ev) { ev.preventDefault(); ev.stopPropagation(); status.textContent = 'One moment: preparing the preview picture…'; };
			var hold = function (on) {
				social.forEach(function (x) {
					x.classList.toggle('pt-share-wait', on);
					x.setAttribute('aria-disabled', on ? 'true' : 'false');
					if (on) x.addEventListener('click', block, true); else x.removeEventListener('click', block, true);
				});
			};
			hold(true);
			status.textContent = 'Preparing the preview picture…';
			rest('/share/' + d.code + '/render', {}).then(function (r) {
				hold(false);
				if (open && open.menu === menu) status.textContent = r.ready ? 'Preview picture ready.' : 'Ready to share.';
			}, function () {
				hold(false);
				if (open && open.menu === menu) status.textContent = 'Ready to share.';
			});
		}, function (e) {
			status.textContent = (e && e.message) || 'Sharing is not available right now.';
		});
	}
	D.addEventListener('click', function (e) { if (open && !open.menu.contains(e.target) && e.target !== open.btn) closeMenu(false); });
	D.addEventListener('keydown', function (e) { if (e.key === 'Escape' && open) closeMenu(true); });

	function scan() {
		for (var kind in KINDS) candidates(kind).forEach(function (el) {
			if (kind === 'table' && (!el.rows || el.rows.length < 2)) return;
			attach(el, kind);
		});
		queuePlace();
	}

	/* Arriving from a share link: bring the element into view and outline it. */
	function arrive() {
		var m = /^#share-([a-z0-9][a-z0-9_-]{0,119})$/.exec(location.hash);
		if (!m) return;
		var tries = 0;
		(function look() {
			for (var kind in KINDS) {
				var list = candidates(kind);
				for (var i = 0; i < list.length; i++) {
					if (keyFor(list[i], kind) === m[1]) {
						var f = list[i];
						f.scrollIntoView({ block: 'center', behavior: 'smooth' });
						f.classList.add('pt-share-target');
						setTimeout(function () { f.classList.remove('pt-share-target'); }, 3000);
						return;
					}
				}
			}
			if (++tries < 20) setTimeout(look, 300);
		})();
	}

	function boot() {
		scan();
		var t = 0;
		new MutationObserver(function () { clearTimeout(t); t = setTimeout(scan, 300); })
			.observe(D.body, { childList: true, subtree: true });
		D.addEventListener('toggle', function () { setTimeout(scan, 50); }, true);
		arrive();
	}
	if (D.readyState === 'loading') D.addEventListener('DOMContentLoaded', boot); else boot();
})();
