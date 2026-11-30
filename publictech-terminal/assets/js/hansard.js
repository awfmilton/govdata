/**
 * /hansard/ — runs the search against hansard.govdata.ca/search.php from the browser (WordPress does no searching).
 * Keeps the query in the address bar (?q=&speaker=&bill=...) so a search can be shared or linked to.
 */
(function () {
	'use strict';
	var cfg = window.PT_HANSARD || {};
	var form = document.getElementById('pt-hs-form');
	if (!form || !cfg.api) return;

	var $ = function (id) { return document.getElementById(id); };
	var els = {
		q: $('pt-hs-q'), lang: $('pt-hs-lang'), speaker: $('pt-hs-speaker'), speakerName: $('pt-hs-speaker-name'),
		speakers: $('pt-hs-speakers'), party: $('pt-hs-party'), from: $('pt-hs-from'), to: $('pt-hs-to'),
		kind: $('pt-hs-kind'), sort: $('pt-hs-sort'), bill: $('pt-hs-bill'), chips: $('pt-hs-chips'),
		status: $('pt-hs-status'), results: $('pt-hs-results'), pager: $('pt-hs-pager')
	};
	var page = Math.max(1, parseInt(new URLSearchParams(location.search).get('page') || '1', 10) || 1);
	var speakerMap = {};
	var seq = 0;

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	/* search.php returns the snippet already escaped, with only <mark> added. Re-escape any other "<" to be safe. */
	function snippet(html) {
		return String(html || '').replace(/<(?!\/?mark>)/g, '&lt;');
	}
	function fmtN(n) { return Number(n || 0).toLocaleString(els.lang.value === 'fr' ? 'fr-CA' : 'en-CA'); }

	function params() {
		var p = new URLSearchParams();
		var add = function (k, v) { if (v) p.set(k, v); };
		add('q', els.q.value.trim());
		add('lang', els.lang.value === 'fr' ? 'fr' : '');
		add('speaker', els.speaker.value);
		add('party', els.party.value);
		add('from', els.from.value);
		add('to', els.to.value);
		add('kind', els.kind.value);
		add('sort', els.sort.value);
		add('bill', els.bill.value);
		if (page > 1) p.set('page', String(page));
		return p;
	}

	function chips() {
		var out = [];
		if (els.speaker.value) out.push(['speaker', 'Speaker: ' + (els.speakerName.value || '#' + els.speaker.value)]);
		if (els.bill.value) out.push(['bill', 'Bill ' + els.bill.value.replace('/', ' · ')]);
		els.chips.innerHTML = out.map(function (c) {
			return '<span class="pt-hs-chip">' + esc(c[1]) + ' <button type="button" data-clear="' + c[0] + '" aria-label="Remove">×</button></span>';
		}).join('');
	}

	function loadMeta() {
		var lang = els.lang.value;
		fetch(cfg.api + '?meta=1&lang=' + lang).then(function (r) { return r.json(); }).then(function (m) {
			var cur = els.party.value || new URLSearchParams(location.search).get('party') || '';
			els.party.innerHTML = '<option value="">' + (lang === 'fr' ? 'Tous' : 'Any') + '</option>' +
				(m.parties || []).map(function (p) { return '<option' + (p === cur ? ' selected' : '') + '>' + esc(p) + '</option>'; }).join('');
		}).catch(function () {});
	}

	function speakerLookup() {
		var v = els.speakerName.value.trim();
		if (speakerMap[v]) { els.speaker.value = speakerMap[v]; chips(); return; }
		if (!v) { els.speaker.value = ''; chips(); return; }
		if (v.length < 2) return;
		fetch(cfg.api + '?lang=' + els.lang.value + '&speakers=' + encodeURIComponent(v)).then(function (r) { return r.json(); }).then(function (d) {
			els.speakers.innerHTML = (d.speakers || []).map(function (s) {
				speakerMap[s.name] = s.id;
				return '<option value="' + esc(s.name) + '">' + fmtN(s.statements) + '</option>';
			}).join('');
		}).catch(function () {});
	}

	function run(push) {
		var p = params();
		var mine = ++seq;
		if (push !== false) history.replaceState(null, '', location.pathname + (p.toString() ? '?' + p : ''));
		chips();
		if (!p.get('q') && !p.get('speaker') && !p.get('bill')) {
			els.status.textContent = '';
			els.results.innerHTML = '';
			els.pager.innerHTML = '';
			return;
		}
		if (!p.get('lang')) p.set('lang', 'en');
		els.status.textContent = 'Searching…';
		var t0 = performance.now();
		fetch(cfg.api + '?' + p.toString()).then(function (r) {
			if (r.status === 429) throw new Error('Too many searches in a minute. Wait a moment and try again.');
			return r.json();
		}).then(function (d) {
			if (mine !== seq) return;
			if (d.error) { els.status.textContent = d.message || 'Search failed.'; els.results.innerHTML = ''; els.pager.innerHTML = ''; return; }
			var ms = Math.round(performance.now() - t0);
			els.status.textContent = fmtN(d.total) + (d.total_capped ? '+' : '') + ' statements · ' + ms + ' ms' +
				(d.sort_note ? ' · more than 10,000 matches, so shown newest first (narrow the search to sort by relevance)' : '');
			if (!d.results.length) { els.results.innerHTML = '<p class="pt-hs-none">No statements match.</p>'; els.pager.innerHTML = ''; return; }
			els.results.innerHTML = d.results.map(function (r) {
				var meta = [r.date, r.title, r.party, r.topic].filter(Boolean).map(esc).join(' · ');
				var url = /^https:\/\/hansard\.govdata\.ca\//.test(r.url) ? r.url : '#';
				return '<article class="pt-hs-r"><h3><a href="' + esc(url) + '">' + esc(r.speaker || r.topic || r.title) + '</a></h3>' +
					'<div class="pt-hs-m mono">' + meta + '</div><p>' + snippet(r.snippet) + '</p></article>';
			}).join('');
			var last = Math.min(50, Math.ceil(d.total / d.per_page));
			els.pager.innerHTML = (page > 1 ? '<button type="button" class="btn" data-page="' + (page - 1) + '">← Previous</button>' : '<span></span>') +
				'<span class="mono">Page ' + page + ' of ' + last + '</span>' +
				(page < last ? '<button type="button" class="btn" data-page="' + (page + 1) + '">Next →</button>' : '<span></span>');
		}).catch(function (e) {
			if (mine !== seq) return;
			els.status.textContent = e.message && e.message.indexOf('Too many') === 0 ? e.message : 'Search is temporarily unavailable.';
		});
	}

	form.addEventListener('submit', function (e) { e.preventDefault(); page = 1; run(); });
	['party', 'from', 'to', 'kind', 'sort'].forEach(function (k) { els[k].addEventListener('change', function () { page = 1; run(); }); });
	els.lang.addEventListener('change', function () { page = 1; els.party.value = ''; loadMeta(); run(); });
	els.speakerName.addEventListener('input', speakerLookup);
	els.speakerName.addEventListener('change', function () { speakerLookup(); page = 1; run(); });
	els.chips.addEventListener('click', function (e) {
		var k = e.target && e.target.getAttribute('data-clear');
		if (!k) return;
		if (k === 'speaker') { els.speaker.value = ''; els.speakerName.value = ''; }
		if (k === 'bill') els.bill.value = '';
		page = 1;
		run();
	});
	els.pager.addEventListener('click', function (e) {
		var n = e.target && e.target.getAttribute('data-page');
		if (!n) return;
		page = parseInt(n, 10);
		run();
		els.status.scrollIntoView({ behavior: 'smooth', block: 'start' });
	});

	/* A speaker id arriving from an MP page: show the name. */
	if (els.speaker.value) {
		fetch(cfg.api + '?lang=' + els.lang.value + '&speaker=' + encodeURIComponent(els.speaker.value) + '&sort=newest').then(function (r) { return r.json(); }).then(function (d) {
			var r = d.results && d.results[0];
			if (r && String(r.speaker_id) === els.speaker.value) { els.speakerName.value = String(r.speaker).replace(/\s*\(.*$/, ''); chips(); }
		}).catch(function () {});
	}
	loadMeta();
	run(false);
})();
