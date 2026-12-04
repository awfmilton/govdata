/* Site chrome shared with www.govdata.ca: the visitor's theme (cookie pt-theme on .govdata.ca, dark by default like
 * www) and the main site's header with its menu (GET www.govdata.ca/wp-json/publictech/v1/site-nav, cached for an hour
 * in sessionStorage). A menu edit in WordPress shows here without rebuilding any page. */
(function () {
	'use strict';
	var D = document, H = D.documentElement;
	var FR = H.lang === 'fr';
	function cookieTheme() { var m = D.cookie.match(/(?:^|;\s*)pt-theme=(light|dark)/); return m ? m[1] : null; }
	function setTheme(mode, remember) {
		H.setAttribute('data-theme', mode);
		if (remember) D.cookie = 'pt-theme=' + mode + '; Domain=.govdata.ca; Path=/; Max-Age=31536000; SameSite=Lax; Secure';
		var b = D.getElementById('gd-theme');
		if (b) { b.textContent = mode === 'light' ? '◑' : '◐'; b.setAttribute('aria-pressed', mode === 'light' ? 'true' : 'false'); }
	}
	setTheme(cookieTheme() || 'dark', false);
	if (/[?&]pt_share=/.test(location.search)) return;            // the share card layout has no header

	function el(tag, attrs, text) {
		var e = D.createElement(tag);
		for (var k in attrs) if (attrs.hasOwnProperty(k)) e.setAttribute(k, attrs[k]);
		if (text != null) e.textContent = text;
		return e;
	}
	function build(items) {
		if (D.querySelector('.gd-top')) return;
		var top = el('header', { 'class': 'gd-top' });
		var brand = el('a', { 'class': 'gd-brand', href: 'https://www.govdata.ca/' });
		brand.appendChild(el('span', { 'class': 'gd-mark', 'aria-hidden': 'true' }));
		brand.appendChild(D.createTextNode('GOVDATA'));
		top.appendChild(brand);
		// A div with the navigation role: the page's own nav{} rule (its small link bar) must not style the menu
		var menu = el('div', { 'class': 'gd-menu', role: 'navigation', 'aria-label': FR ? 'Menu principal' : 'Main menu' });
		(items || []).forEach(function (it) {
			if (!it || !it.url || !/^https:\/\/(www\.)?govdata\.ca\//.test(it.url)) return;
			var li = el('div', { 'class': 'gd-item' });
			li.appendChild(el('a', { href: it.url }, it.title));
			if (it.children && it.children.length) {
				var sub = el('div', { 'class': 'gd-sub' });
				it.children.forEach(function (c) { if (c && /^https:\/\/(www\.)?govdata\.ca\//.test(c.url)) sub.appendChild(el('a', { href: c.url }, c.title)); });
				li.appendChild(sub);
			}
			menu.appendChild(li);
		});
		var tools = el('span', { 'class': 'gd-tools' });
		var burger = el('button', { 'class': 'gd-btn gd-burger', type: 'button', 'aria-expanded': 'false' }, FR ? 'Menu' : 'Menu');
		burger.addEventListener('click', function () { var o = top.classList.toggle('open'); burger.setAttribute('aria-expanded', o ? 'true' : 'false'); });
		var theme = el('button', { 'class': 'gd-btn', id: 'gd-theme', type: 'button', title: FR ? 'Thème clair ou sombre' : 'Light or dark theme' });
		theme.addEventListener('click', function () { setTheme(H.getAttribute('data-theme') === 'light' ? 'dark' : 'light', true); });
		tools.appendChild(burger);
		tools.appendChild(theme);
		top.appendChild(tools);
		top.appendChild(menu);
		D.body.insertBefore(top, D.body.firstChild);
		setTheme(H.getAttribute('data-theme') || 'dark', false);
	}
	function start() {
		var key = 'gd-site-nav', cached = null;
		try { cached = JSON.parse(sessionStorage.getItem(key) || 'null'); } catch (e) {}
		if (cached && cached.t > Date.now() - 3600e3) { build(cached.items); return; }
		build([]);                                                 // brand and theme at once; the menu fills in
		fetch('https://www.govdata.ca/wp-json/publictech/v1/site-nav', { credentials: 'omit' })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (d) {
				if (!d || !d.items) return;
				try { sessionStorage.setItem(key, JSON.stringify({ t: Date.now(), items: d.items })); } catch (e) {}
				var old = D.querySelector('.gd-top'); if (old) old.remove();
				build(d.items);
			})
			.catch(function () {});
	}
	if (D.readyState === 'loading') D.addEventListener('DOMContentLoaded', start); else start();
})();

/* Share a speech on hansard.govdata.ca: a small share icon inside each speech, a menu (copy link, device share
 * sheet, X, Facebook, LinkedIn, Reddit, Bluesky, email) for a short link https://www.govdata.ca/s/{code}/ whose
 * preview picture is that speech as a govdata card (Share_Cards in publictech-core on www.govdata.ca).
 *
 *  - icons: article[id^=s], top-right corner of each speech
 *  - capture (?pt_share=s{id}): lays the page out as one 1200x630 card of that speech; the screenshot service opens this
 *  - arriving at #s{id} (a share link): scrolls to the speech and flashes it
 * No dependencies. The REST calls go cross-origin to www.govdata.ca (CORS allows exactly this origin).
 */
(function () {
	'use strict';
	var W = window, D = document;
	var REST = 'https://www.govdata.ca/wp-json/publictech/v1';
	var LANG = D.documentElement.lang === 'fr' ? 'fr' : 'en';
	var L = {
		en: { share: 'Share', making: 'Making a link…', copy: 'Copy link', copied: 'Link copied.', native: 'Share…', prep: 'Preparing the preview picture…',
			ready: 'Preview picture ready.', later: 'The link works; its preview picture will follow.', fail: 'Sharing is not available right now.',
			more: 'Read more on govdata.ca', src: 'Source: House of Commons Hansard, via govdata.ca', tag: 'Canadian public data, in one place',
			kicker: 'House of Commons Hansard', copyprompt: 'Copy this link', one: 'a speech' },
		fr: { share: 'Partager', making: 'Création du lien…', copy: 'Copier le lien', copied: 'Lien copié.', native: 'Partager…', prep: "Préparation de l'aperçu…",
			ready: "Aperçu prêt.", later: "Le lien fonctionne; son aperçu suivra.", fail: "Le partage n'est pas disponible pour le moment.",
			more: 'Lire la suite sur govdata.ca', src: 'Source : Hansard de la Chambre des communes, via govdata.ca', tag: 'Données publiques canadiennes, en un seul endroit',
			kicker: 'Hansard de la Chambre des communes', copyprompt: 'Copiez ce lien', one: 'une intervention' }
	}[LANG];

	var CAPTURE = new URLSearchParams(location.search).get('pt_share');
	var STATEMENT = /^s[0-9]{1,10}$/;

	function text(el) { return el ? String(el.textContent || '').replace(/\s+/g, ' ').trim() : ''; }
	function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

	/* What one speech says about itself: speaker, party, riding, time, and its words. */
	function facts(art) {
		var who = art.querySelector('.who'), ctx = text(art.querySelector('.ctx'));
		var name = text(who);
		var party = art.getAttribute('data-party') || '';
		// The context reads "Riding, PARTY" for members and is a title ("Minister of Finance") for others.
		var riding = ctx;
		if (/,\s*[^,]+$/.test(ctx)) {
			if (!party) party = ctx.replace(/^.*,\s*/, '');
			riding = ctx.replace(/,\s*[^,]+$/, '');
		}
		// The link text repeats the riding and party in brackets: "Jenny Kwan (Vancouver East, NDP)".
		name = name.replace(/\s*\([^)]*\)\s*$/, '');
		var paras = [];
		Array.prototype.forEach.call(art.children, function (c) { if (c.tagName !== 'DIV' || !c.querySelector('.who')) paras.push(text(c)); });
		return { name: name, party: party, riding: riding, time: text(art.querySelector('.t')), body: paras.join(' ').trim() };
	}
	function sitting() {
		var h1 = D.querySelector('h1'), sub = D.querySelector('.sub');
		return { title: text(h1), sub: text(sub) };
	}
	function dateLine() {
		var t = sitting().title.split(/\s[—-]\s/);
		return t.length > 1 && /\d{4}/.test(t[t.length - 1]) ? t[t.length - 1] : (sitting().sub.split(' · ').pop() || '');
	}
	function shareTitle(f) {
		var who = f.name ? f.name + (f.party ? ' (' + f.party + ')' : '') : L.one;
		var snip = f.body.length > 110 ? f.body.slice(0, 107).replace(/\s+\S*$/, '') + '…' : f.body;
		return (f.name ? who + (snip ? ': ' + snip : '') : (snip || sitting().title)).slice(0, 200);
	}

	/* ------------------------------------------------------------ capture surface (?pt_share=s{id}) */
	if (CAPTURE) {
		if (!STATEMENT.test(CAPTURE)) return;
		D.documentElement.classList.add('hs-cap');
		var build = function () {
			var art = D.getElementById(CAPTURE), st = sitting();
			var card = D.createElement('div');
			card.className = 'hs-card';
			var f = art ? facts(art) : { name: '', party: '', riding: '', time: '', body: '' };
			var meta = [f.party, f.riding].filter(Boolean).join(' · ');
			var when = [dateLine(), f.time && /\d/.test(f.time) ? f.time : ''].filter(Boolean).join(' · ');
			card.innerHTML = '<div class="hs-card-hd"><span class="hs-card-mark" aria-hidden="true"><i></i></span><span class="hs-card-brand">GOVDATA</span>' +
				'<span class="hs-card-site">govdata.ca</span></div>' +
				'<div class="hs-card-kicker">' + esc(L.kicker) + '</div>' +
				'<div class="hs-card-who">' + esc(f.name || st.title) + '</div>' +
				'<div class="hs-card-meta">' + esc(meta) + '</div>' +
				'<div class="hs-card-where">' + esc(st.title.replace(/\s[—-]\s\w+,? .*\d{4}$/, '') + (when ? ' · ' + when : '')) + '</div>' +
				'<div class="hs-card-main"><div class="hs-card-box"><div class="hs-card-text"></div></div>' +
				'<div class="hs-card-more">' + esc(L.more) + ' →</div></div>' +
				'<div class="hs-card-ft"><span>' + esc(L.src) + '</span><span>' + esc(L.tag) + '</span></div>';
			var tx = card.querySelector('.hs-card-text');
			tx.textContent = f.body;
			D.body.appendChild(card);
			// Biggest type that keeps most of the speech in view, then trim with an ellipsis to the lines that fit.
			var main = card.querySelector('.hs-card-main'), more = card.querySelector('.hs-card-more'), n = f.body.length;
			var size = n < 200 ? 32 : n < 420 ? 28 : n < 800 ? 24 : 21;
			tx.style.fontSize = size + 'px';
			tx.style.lineHeight = '1.4';
			var lines = Math.max(1, Math.floor((main.clientHeight - more.offsetHeight - 22) / (size * 1.4)));
			tx.style.webkitLineClamp = String(lines);
			D.documentElement.setAttribute('data-pt-share-ready', art ? '1' : '0');
		};
		if (D.readyState === 'loading') D.addEventListener('DOMContentLoaded', build); else build();
		return;
	}

	/* ------------------------------------------------------------ share icons */
	var open = null;
	function closeMenu(focusBack) {
		if (!open) return;
		open.menu.remove();
		open.btn.setAttribute('aria-expanded', 'false');
		open.btn.parentNode.classList.remove('hs-open');
		if (focusBack) open.btn.focus();
		open = null;
	}
	function post(path, body) {
		return fetch(REST + path, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.message || 'error'); return d; }); });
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
	function toggleMenu(btn, art) {
		if (open && open.btn === btn) { closeMenu(true); return; }
		closeMenu(false);
		var f = facts(art), title = shareTitle(f);
		var menu = D.createElement('div');
		menu.className = 'hs-menu';
		menu.setAttribute('role', 'dialog');
		menu.setAttribute('aria-label', L.share);
		menu.innerHTML = '<div class="hs-menu-hd">' + esc(L.share) + '</div><div class="hs-menu-items"></div><div class="hs-status" role="status" aria-live="polite">' + esc(L.making) + '</div>';
		btn.parentNode.appendChild(menu);
		btn.setAttribute('aria-expanded', 'true');
		btn.parentNode.classList.add('hs-open');
		open = { btn: btn, menu: menu };
		var items = menu.querySelector('.hs-menu-items'), status = menu.querySelector('.hs-status');
		post('/share', { site: 'hansard.govdata.ca', path: location.pathname.replace(/\/+$/, ''), key: art.id, kind: 'speech', title: title, page_title: sitting().title }).then(function (d) {
			if (!open || open.menu !== menu) return;
			var u = d.url;
			var copy = D.createElement('button');
			copy.type = 'button';
			copy.textContent = L.copy;
			copy.addEventListener('click', function () {
				var done = function () { status.textContent = L.copied; };
				if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(u).then(done, function () { prompt(L.copyprompt, u); });
				else prompt(L.copyprompt, u);
			});
			items.appendChild(copy);
			if (navigator.share) {
				var nat = D.createElement('button');
				nat.type = 'button';
				nat.textContent = L.native;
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
			if (d.image) { status.textContent = L.ready; return; }
			status.textContent = L.prep;
			post('/share/' + d.code + '/render', {}).then(function (r) {
				if (open && open.menu === menu) status.textContent = r.ready ? L.ready : L.later;
			}, function () { if (open && open.menu === menu) status.textContent = L.later; });
		}, function (e) { status.textContent = (e && e.message) || L.fail; });
	}
	D.addEventListener('click', function (e) { if (open && !open.menu.contains(e.target) && e.target !== open.btn) closeMenu(false); });
	D.addEventListener('keydown', function (e) { if (e.key === 'Escape' && open) closeMenu(true); });

	function attach(art) {
		var dock = D.createElement('div');
		dock.className = 'hs-dock';
		var btn = D.createElement('button');
		btn.type = 'button';
		btn.className = 'hs-btn';
		btn.setAttribute('aria-label', L.share);
		btn.setAttribute('aria-haspopup', 'true');
		btn.setAttribute('aria-expanded', 'false');
		btn.setAttribute('data-tip', L.share);
		btn.innerHTML = '<span class="hs-ico" aria-hidden="true"></span>';
		btn.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); toggleMenu(btn, art); });
		dock.appendChild(btn);
		art.classList.add('hs-sh');
		art.appendChild(dock);
	}
	function arrive() {
		if (!STATEMENT.test(location.hash.slice(1))) return;
		var art = D.getElementById(location.hash.slice(1));
		if (!art) return;
		art.scrollIntoView({ block: 'center' });
		art.classList.add('hs-flash');
		setTimeout(function () { art.classList.remove('hs-flash'); }, 3200);
	}
	function boot() {
		Array.prototype.forEach.call(D.querySelectorAll('article[id^=s]'), function (a) { if (STATEMENT.test(a.id)) attach(a); });
		arrive();
	}
	W.addEventListener('hashchange', arrive);
	// The browser's own jump to #s{id} happens after the page loads; centre the speech once it has.
	W.addEventListener('load', function () { setTimeout(arrive, 50); });
	if (D.readyState === 'loading') D.addEventListener('DOMContentLoaded', boot); else boot();
})();
