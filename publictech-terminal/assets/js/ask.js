/**
 * Ask the data (/ai/ page): plain-English search (free) and AI search, both via POST /publictech/v1/ask.
 * Results are rendered as plain tables; every value is escaped. The AI's explanation is shown as text, never HTML.
 */
(function () {
	'use strict';
	var cfg = window.PT_ASK || {};
	var CHART_URL = cfg.chart || '/chart-builder/';
	var nlpSections = [];

	/* "Chart this": hand rows to the chart builder (same browser) and open it. AI answers go by their server id. */
	function chartRows(rows, title, from) {
		try {
			localStorage.setItem('pt_chart_handoff', JSON.stringify({ rows: (rows || []).slice(0, 1000), title: title || '', from: from, at: Date.now() }));
		} catch (e) { return; }
		window.location.href = CHART_URL + '?from=handoff';
	}
	var $ = function (id) { return document.getElementById(id); };
	var input = $('askInput'), out = $('askOut'), status = $('askStatus'), bAi = $('askAi'), bNlp = $('askNlp');
	if (!input || !out || !cfg.rest) return;
	var busy = false;

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function cell(v) {
		if (v == null) return '<span class="dim">—</span>';
		var s = String(v);
		if (/^https:\/\/(hansard\.govdata\.ca|www\.govdata\.ca)\//.test(s)) return '<a href="' + esc(s) + '">' + esc(s.replace(/^https:\/\//, '')) + '</a>';
		return esc(s.length > 300 ? s.slice(0, 300) + '…' : s);
	}
	/*
	 * Reading format (the CSV keeps the exact values): money columns as $1,234,567, counts with separators, numbers
	 * right-aligned, and a "Total of these rows" line for money columns only. Averages, rates, shares, years, ids and
	 * counts are never added up.
	 */
	var NO_SUM = /(avg|average|mean|median|rate|pct|percent|share|ratio|per_|_per|min_|max_|^min|^max|year|fiscal|quarter|month|date|_id$|^id$|rank|number_code|code$|riding_number|postal)/i;
	var MONEY = /(^|_)(cad|usd|dollars?|amount|amt|value|spend|spent|spending|cost|costs|disbursed|disbursement|funding|budget|price|revenue|salary|wage|wages|grants?|contributions?|aid|oda|expenses?|expenditures?|paid|payments?)(_|$)/i;
	var COUNT = /(^|_)(count|n|num|number|projects|rows|votes|bills|positions|lmias|employers|agreements|recipients|claims|people|persons|admissions|permits|mps|members|speeches|statements|records)(_|$)/i;
	function isNum(v) { return v != null && v !== '' && /^-?\d+(\.\d+)?$/.test(String(v).trim()); }
	function kinds(fields, rows) {
		var k = {};
		fields.forEach(function (f) {
			var vals = rows.map(function (r) { return r[f]; }).filter(function (v) { return v != null && v !== ''; });
			var numeric = vals.length && vals.every(isNum);
			if (!numeric) { k[f] = 'text'; return; }
			if (NO_SUM.test(f)) { k[f] = /year|fiscal|quarter|_id$|^id$|code|postal|riding_number/i.test(f) ? 'plain' : 'number'; return; }
			if (MONEY.test(f)) { k[f] = 'money'; return; }
			k[f] = COUNT.test(f) && vals.every(function (v) { return /^-?\d+$/.test(String(v)); }) ? 'count' : 'number';
		});
		return k;
	}
	function fmt(v, kind) {
		if (v == null || v === '') return null;
		var n = Number(v);
		if (kind === 'money') return (n < 0 ? '-$' : '$') + Math.abs(n).toLocaleString('en-CA', { maximumFractionDigits: Math.abs(n) >= 1000 ? 0 : 2, minimumFractionDigits: 0 });
		if (kind === 'count') return n.toLocaleString('en-CA');
		if (kind === 'number') return n.toLocaleString('en-CA', { maximumFractionDigits: 4 });
		return String(v);
	}
	function table(fields, rows) {
		if (!rows || !rows.length) return '<p class="dim">No rows.</p>';
		fields = fields && fields.length ? fields : Object.keys(rows[0]);
		var k = kinds(fields, rows);
		var num = function (f) { return k[f] === 'money' || k[f] === 'count' || k[f] === 'number'; };
		var th = 'padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2);font-weight:normal;white-space:nowrap';
		var td = 'padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);vertical-align:top';
		var align = function (f) { return num(f) ? ';text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap' : ';text-align:left'; };
		var show = function (v, f) { var s = num(f) ? fmt(v, k[f]) : v; return cell(s); };
		// Only money is added up: counts can overlap between rows (a project active in several years is counted in each).
		var sums = fields.filter(function (f) { return k[f] === 'money'; });
		var total = '';
		// The query already returned a total (a "Total" row, or a ROLLUP row with an empty label): do not add another.
		var hasTotal = rows.some(function (r) {
			return fields.some(function (f) { return k[f] === 'text' && /^(grand\s+)?totals?\b|^all\b/i.test(String(r[f] == null ? '' : r[f]).trim()); }) ||
				fields.filter(function (f) { return !num(f); }).every(function (f) { return r[f] == null; });
		});
		if (rows.length > 1 && sums.length && !hasTotal) {
			var labelAt = fields.findIndex(function (f) { return !num(f); });
			total = '<tr style="font-weight:600">' + fields.map(function (f, i) {
				var t = '';
				if (sums.indexOf(f) >= 0) t = esc(fmt(rows.reduce(function (a, r) { return a + (isNum(r[f]) ? Number(r[f]) : 0); }, 0), k[f]));
				else if (i === (labelAt < 0 ? 0 : labelAt)) t = 'Total of these rows';
				return '<td style="' + td + align(f) + ';border-top:1px solid var(--ink-2)">' + t + '</td>';
			}).join('') + '</tr>';
		}
		return '<div style="overflow-x:auto"><table class="pt-data-table" style="width:100%;border-collapse:collapse;font-size:11px"><thead><tr>' +
			fields.map(function (f) { return '<th style="' + th + align(f) + '">' + esc(f) + '</th>'; }).join('') + '</tr></thead><tbody>' +
			rows.map(function (r) { return '<tr>' + fields.map(function (f) { return '<td style="' + td + align(f) + '">' + show(r[f], f) + '</td>'; }).join('') + '</tr>'; }).join('') +
			total + '</tbody></table></div>';
	}
	function csvLink(fields, rows) {
		fields = fields && fields.length ? fields : (rows[0] ? Object.keys(rows[0]) : []);
		var q = function (v) { v = v == null ? '' : String(v); return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
		var csv = [fields.map(q).join(',')].concat(rows.map(function (r) { return fields.map(function (f) { return q(r[f]); }).join(','); })).join('\n');
		return '<a download="govdata-answer.csv" href="data:text/csv;charset=utf-8,' + encodeURIComponent(csv) + '">Download CSV</a>';
	}

	/* Trials: after every AI answer, a deliberately interrupting popup with the countdown and a prompt to pay. */
	/* The product tour (tour.js) withholds every popup while it runs; the latest one is shown when the tour ends. */
	var heldTrial = null;
	document.addEventListener('pt:tour-end', function () { var t = heldTrial; heldTrial = null; if (t) trialPopup(t); });
	function trialPopup(t) {
		if (!t || !t.message) return;
		if (window.PT_TOUR_ACTIVE) { heldTrial = t; return; }
		var old = document.getElementById('askTrial');
		if (old) old.remove();
		var wrap = document.createElement('div');
		wrap.id = 'askTrial';
		wrap.setAttribute('role', 'dialog');
		wrap.setAttribute('aria-modal', 'true');
		wrap.setAttribute('aria-labelledby', 'askTrialTitle');
		wrap.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.55);display:flex;align-items:center;justify-content:center;padding:16px';
		var left = Number(t.remaining || 0);
		wrap.innerHTML = '<div style="background:var(--bg-1,#fff);color:var(--ink-0,#111);max-width:440px;width:100%;padding:22px;border:1px solid var(--accent);box-shadow:0 10px 40px rgba(0,0,0,.4)">' +
			'<div id="askTrialTitle" class="mono uc" style="font-size:11px;letter-spacing:.18em;color:var(--accent);margin:0 0 8px">◇ Free trial · ' + esc(t.tier) + '</div>' +
			'<div style="font-size:34px;font-weight:700;line-height:1;margin:0 0 6px">' + left + '<span style="font-size:14px;font-weight:normal;color:var(--ink-2,#666)"> of ' + esc(t.limit) + ' AI questions left today</span></div>' +
			'<p style="margin:10px 0 16px;line-height:1.6;font-size:14px">' + esc(t.message) + '</p>' +
			'<div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn btn-primary" id="askTrialPay" href="' + esc(t.pricing || cfg.pricing || '/profile/') + '">Subscribe</a>' +
			'<button type="button" class="btn" id="askTrialClose">' + (left > 0 ? 'Not now' : 'Close') + '</button></div></div>';
		document.body.appendChild(wrap);
		var close = function () { wrap.remove(); document.removeEventListener('keydown', onKey); bAi.focus(); };
		var onKey = function (e) { if (e.key === 'Escape') close(); };
		document.getElementById('askTrialClose').addEventListener('click', close);
		wrap.addEventListener('click', function (e) { if (e.target === wrap) close(); });
		document.addEventListener('keydown', onKey);
		document.getElementById('askTrialPay').focus();
	}

	function refreshStatus() {
		fetch(cfg.rest + '/ask/status', { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) { return r.json(); }).then(function (s) {
				if (!s.ai) status.textContent = (s.message || '') + (s.nc_note ? ' ' + s.nc_note : '');
				else if (s.remaining == null) status.textContent = 'AI questions: unlimited';
				else if (s.trial) status.textContent = 'Trial: ' + s.trial.remaining + ' of ' + s.trial.limit + ' AI questions left today';
				else status.textContent = s.free ? 'You have one free AI question' : 'AI questions left today: ' + s.remaining;
			}).catch(function () {});
	}

	function renderAi(d) {
		var h = '';
		if (d.cache && d.cache.note) h += '<p class="dim" style="font-size:11px;margin:0 0 8px">' + esc(d.cache.note) + '</p>';
		if (d.nc_note) h += '<p class="pt-nc-note" role="note" style="margin:0 0 8px">' + esc(d.nc_note) + '</p>';
		if (d.title) h += '<h3 style="margin:0 0 6px;font-size:15px">' + esc(d.title) + '</h3>';
		if (d.explanation) h += '<p style="margin:0 0 8px;line-height:1.6">' + esc(d.explanation) + '</p>';
		if (d.columns_explained && d.columns_explained.length) {
			h += '<details style="margin:0 0 8px"><summary class="dim" style="cursor:pointer">What each column means</summary><ul style="margin:6px 0 0;padding-left:18px;font-size:12px">' +
				d.columns_explained.map(function (c) { return '<li><b>' + esc(c.name) + '</b>: ' + esc(c.meaning) + '</li>'; }).join('') + '</ul></details>';
		}
		if (d.caveats && d.caveats.length) h += '<p class="dim" style="font-size:11px;margin:0 0 8px">Limits: ' + d.caveats.map(esc).join(' · ') + '</p>';
		if (d.error) h += '<p style="color:var(--warn)">' + esc(d.message) + '</p>';
		if (d.withheld) h += '<p style="padding:8px 10px;border:1px solid var(--warn);line-height:1.6">' + esc(d.message) +
			' <span class="dim">(The query matched ' + esc(d.withheld_rows) + '+ rows.)</span></p>';
		if (d.rows && !d.withheld) {
			h += '<p class="dim mono" style="font-size:11px;margin:8px 0 4px">' + d.rows.length + ' row' + (d.rows.length === 1 ? '' : 's') +
				(d.rows.length >= (d.row_limit || 100) ? ' (the limit; the query may have more)' : '') + ' · amounts formatted for reading; the CSV has the exact values' +
				(d.rows.length ? ' · ' + csvLink(d.fields, d.rows) : '') + '</p>' + table(d.fields, d.rows);
		}
		if (d.query_id && d.rows && d.rows.length && !d.withheld) {
			h += '<p style="margin:8px 0 0"><a class="btn ghost pt-chart-this" href="' + esc(CHART_URL + '?fromAI=' + encodeURIComponent(d.query_id)) + '">Chart this →</a>' +
				(window.PT_Q ? ' <button type="button" class="btn ghost" data-pt-q-share="1" data-source="ai" data-query-id="' + esc(d.query_id) + '">Share</button>' : '') + '</p>';
		}
		if (d.search_url) h += '<p style="margin:8px 0 0"><a href="' + esc(d.search_url) + '">Open this search in Hansard →</a></p>';
		if (d.query) h += '<details style="margin:10px 0 0"><summary class="dim" style="cursor:pointer">The query</summary><pre style="white-space:pre-wrap;font-size:11px;margin:6px 0 0">' + esc(d.query) + '</pre></details>';
		if (d.next) h += '<p style="margin:12px 0 0;padding:8px 10px;border:1px solid var(--accent)">' + esc(d.next) + ' <a href="' + esc(cfg.pricing || '/profile/') + '">See plans →</a></p>';
		return h;
	}

	function renderNlp(d, question, tableName) {
		var h = '';
		if (d.cache && d.cache.note) h += '<p class="dim" style="font-size:11px;margin:0 0 8px">' + esc(d.cache.note) + '</p>';
		h += '<p style="margin:0 0 8px;line-height:1.6">' + esc(d.explanation || '') + '</p>';
		nlpSections = d.sections || [];
		(d.sections || []).forEach(function (s, i) {
			if (s.answer) h += '<p style="margin:14px 0 4px;font-size:15px;line-height:1.5"><strong>' + esc(s.answer) + '</strong></p>';
			h += '<div style="margin:14px 0 0"><h4 style="margin:0 0 2px;font-size:13px">' + esc(s.title) + '</h4>' +
				(s.description ? '<div class="dim" style="font-size:11px;margin:0 0 4px">' + esc(s.description) + '</div>' : '') +
				table(s.fields, s.rows) +
				(s.more ? '<button type="button" class="btn" data-table="' + esc(s.table) + '" style="margin-top:6px">Show up to 100 rows from ' + esc(s.table) + '</button>' : '') +
				(s.rows && s.rows.length ? ' <button type="button" class="btn ghost pt-chart-this" data-chart-section="' + i + '" style="margin-top:6px">Chart this →</button>' : '') + '</div>';
		});
		if (window.PT_Q && nlpSections.length) {
			h += '<p style="margin:14px 0 0"><button type="button" class="btn ghost" data-pt-q-share="1" data-source="nlp" data-question="' + esc(question || d.question || '') + '" data-table="' + esc(tableName || d.table || '') + '">Share</button></p>';
		}
		if (d.hansard_url) h += '<p style="margin:14px 0 0"><a href="' + esc(d.hansard_url) + '">Search what was said in the House for these words →</a></p>';
		return h;
	}

	var pendingSimilar = null;

	function renderSimilar(d, q) {
		var sim = d.similar || {};
		pendingSimilar = { cacheId: sim.cache_id, question: q };
		var meta = [];
		if (sim.asked_at) meta.push('Asked ' + sim.asked_at);
		if (sim.data_as_of) meta.push('Data as of ' + sim.data_as_of);
		return '<div style="padding:10px 12px;border:1px solid var(--accent)">' +
			'<p style="margin:0 0 8px;line-height:1.6">' + esc(d.message || '') + '</p>' +
			(meta.length ? '<p class="dim" style="font-size:11px;margin:0 0 10px">' + esc(meta.join('. ')) + '.</p>' : '') +
			'<div style="display:flex;gap:8px;flex-wrap:wrap">' +
			'<button type="button" class="btn btn-primary" data-use-cached="' + esc(sim.cache_id || '') + '">Use that answer</button>' +
			'<button type="button" class="btn" data-ask-fresh="1">Ask anyway</button>' +
			'</div></div>';
	}

	function useCached(cacheId) {
		if (!cacheId || busy) return;
		busy = true;
		out.innerHTML = '<div class="dim">Loading cached answer...</div>';
		fetch(cfg.rest + '/ask/cached', {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify({ cache_id: cacheId })
		}).then(function (r) { return r.json().then(function (j) { return [r.status, j]; }); }).then(function (x) {
			var code = x[0], d = x[1];
			if (code === 409 || d.error === 'stale') {
				out.innerHTML = '<p style="color:var(--warn)">' + esc(d.message || 'The data has changed since that answer. Ask again for a fresh one.') + '</p>' +
					'<p style="margin:8px 0 0"><button type="button" class="btn" data-ask-fresh="1">Ask anyway</button></p>';
			} else if (d.error && !d.rows) {
				out.innerHTML = '<p style="color:var(--warn)">' + esc(d.message || 'That cached answer is no longer available.') + '</p>';
			} else {
				out.innerHTML = renderAi(d);
				if (d.trial) trialPopup(d.trial);
			}
		}).catch(function () {
			out.innerHTML = '<p>Search is temporarily unavailable.</p>';
		}).then(function () { busy = false; refreshStatus(); });
	}

	function ask(mode, table, fresh, overrideQ) {
		var q = (overrideQ != null ? String(overrideQ) : input.value).trim();
		if (!q || busy) return;
		if (mode === 'ai' && window.PT_TOUR_ACTIVE) {
			// The tour never spends anyone's AI question: it shows a recorded example answer instead.
			out.innerHTML = '<p class="dim">AI search is paused during the tour, so your free question is not used. Exit the tour to ask the AI.</p>';
			return;
		}
		busy = true;
		out.innerHTML = '<div class="dim">' + (mode === 'ai' ? 'The AI is designing a query…' : 'Searching every table…') + '</div>';
		var payload = { question: q, mode: mode, table: table || '' };
		if (fresh) payload.fresh = true;
		fetch(cfg.rest + '/ask', {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify(payload)
		}).then(function (r) { return r.json().then(function (j) { return [r.status, j]; }); }).then(function (x) {
			var code = x[0], d = x[1];
			if ((code === 402 || d.error === 'paywall') && window.PT_TOUR_ACTIVE) {
				out.innerHTML = '<p class="dim">AI search is paused during the tour.</p>';
				if (d.trial) trialPopup(d.trial);   // held until the tour ends
			} else if (code === 402 || d.error === 'paywall') {
				out.innerHTML = '<p style="padding:10px 12px;border:1px solid var(--accent);line-height:1.6">' + esc(d.message) +
					' <a href="' + esc(d.pricing || cfg.pricing || '/profile/') + '">See plans →</a></p><p class="dim">Plain-English search is free: try the Search button.' + (d.nc_note ? ' ' + esc(d.nc_note) : '') + '</p>';
				if (d.trial) trialPopup(d.trial);
			} else if (d.mode === 'nlp' || mode === 'nlp') {
				out.innerHTML = d.error ? '<p>' + esc(d.message) + '</p>' : renderNlp(d, q, table);
			} else if (d.action === 'similar') {
				out.innerHTML = renderSimilar(d, q);
			} else {
				out.innerHTML = d.error && !d.rows ? (d.nc_note ? '<p class="pt-nc-note" role="note" style="margin:0 0 8px">' + esc(d.nc_note) + '</p>' : '') + '<p style="color:var(--warn)">' + esc(d.message) + '</p>' + (d.query ? '<pre style="white-space:pre-wrap;font-size:11px">' + esc(d.query) + '</pre>' : '') : renderAi(d);
				if (d.trial) trialPopup(d.trial);
			}
		}).catch(function () {
			out.innerHTML = '<p>Search is temporarily unavailable.</p>';
		}).then(function () { busy = false; refreshStatus(); });
	}

	/* The tour renders its recorded example answers with the same renderer as real answers. */
	window.PT_ASK_RENDER = { renderAi: renderAi, renderNlp: renderNlp, esc: esc };

	bAi.addEventListener('click', function () { ask('ai'); });
	bNlp.addEventListener('click', function () { ask('nlp'); });
	input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask('nlp'); } });
	out.addEventListener('click', function (e) {
		var el = e.target;
		var cid = el && el.getAttribute('data-use-cached');
		if (cid) { useCached(Number(cid)); return; }
		if (el && el.getAttribute('data-ask-fresh')) { ask('ai', '', true, pendingSimilar ? pendingSimilar.question : undefined); return; }
		var t = el && el.getAttribute('data-table');
		if (t) { ask('nlp', t); return; }
		var c = el && el.getAttribute('data-chart-section');
		if (c !== null && c !== undefined && nlpSections[+c]) {
			var s = nlpSections[+c];
			var rows = (s.rows || []).map(function (r) {
				if (!Array.isArray(r)) return r;
				var o = {}; (s.fields || []).forEach(function (f, j) { o[f] = r[j]; }); return o;
			});
			chartRows(rows, s.title || input.value.trim(), 'nlp');
		}
	});
	document.querySelectorAll('[data-ask]').forEach(function (b) { b.addEventListener('click', function () { input.value = b.getAttribute('data-ask'); input.focus(); }); });
	refreshStatus();
	/* Links from elsewhere (e.g. the Data Explorer): /ai/?q=...&mode=nlp fills the box and runs the free search. */
	try {
		var qp = new URLSearchParams(location.search), qv = qp.get('q');
		if (qv && !input.value) {
			input.value = qv.slice(0, 600);
			if (qp.get('mode') === 'nlp' && !(window.PT_TOUR_ACTIVE)) ask('nlp');
		}
	} catch (e) {}
})();
