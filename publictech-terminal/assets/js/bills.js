/**
 * Federal bills pages: party breakdown charts (horizontal stacked bars per vote), table sorting,
 * table row filters and client-side CSV downloads. Reads #ptBillsData when present and reuses
 * window.PT_CTY from country-report.js (mount, frame, theme, sortable, fmtInt, fmtShort).
 */
(function () {
	'use strict';

	function esc(s) {
		return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function parseData() {
		var node = document.getElementById('ptBillsData');
		if (!node) { return {}; }
		try {
			return JSON.parse(node.textContent || '{}') || {};
		} catch (e) {
			return {};
		}
	}

	/* === CSV export and table filters (work without d3) === */
	function tableCsv(table) {
		var rows = Array.prototype.map.call(table.querySelectorAll('tr'), function (tr) {
			if (tr.style.display === 'none') { return null; }
			return Array.prototype.map.call(tr.children, function (c) {
				var v = c.textContent.trim().replace(/\s+/g, ' ');
				if (/^-?[\d,]+(\.\d+)?$/.test(v)) { v = v.replace(/,/g, ''); }
				return /[",\r\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
			}).join(',');
		}).filter(Boolean);
		return rows.join('\n') + '\n';
	}

	function csvFilename() {
		var raw = (document.title || 'bills').split('|')[0].trim().toLowerCase();
		var slug = raw.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 80);
		return (slug || 'bills') + '.csv';
	}

	function download(name, text) {
		var a = document.createElement('a');
		a.href = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' }));
		a.download = name;
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
	}

	function csvCredit() {
		return '# Source: govdata.ca, from LEGISinfo and House of Commons data (non-commercial use only)\n';
	}

	function bindCsvAndFilters() {
		document.querySelectorAll('[data-pt-bills-csv]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var tbl = document.querySelector(btn.getAttribute('data-pt-bills-csv'));
				if (tbl) {
					download(csvFilename(), csvCredit() + tableCsv(tbl));
				}
			});
		});

		document.querySelectorAll('input[data-pt-filter]').forEach(function (inp) {
			var tbl = document.querySelector(inp.getAttribute('data-pt-filter'));
			if (!tbl || !tbl.tBodies || !tbl.tBodies[0]) { return; }
			inp.addEventListener('input', function () {
				var q = inp.value.trim().toLowerCase();
				Array.prototype.forEach.call(tbl.tBodies[0].rows, function (r) {
					var hay = (r.getAttribute('data-name') || r.textContent || '').toLowerCase();
					r.style.display = !q || hay.indexOf(q) !== -1 ? '' : 'none';
				});
			});
		});
	}

	/* === Party vote chart (horizontal stacked bars) === */
	function renderLegend(el, items) {
		if (!el) { return; }
		el.innerHTML = items.map(function (it) {
			return '<span class="pt-imm-key"><i style="background:' + esc(it[1]) + '"></i>' + esc(it[0]) + '</span>';
		}).join('');
	}

	function truncate(label, maxChars) {
		var s = String(label || '');
		return s.length > maxChars ? s.slice(0, Math.max(3, maxChars - 1)) + '...' : s;
	}

	function drawVoteChart(host, keyEl, parties, C) {
		var t = C.theme();
		var rows = (parties || []).filter(function (p) { return p && p.length >= 4; });
		if (!rows.length) {
			host.innerHTML = '<div class="pt-cty-empty">No party totals recorded</div>';
			return;
		}
		var maxTotal = d3.max(rows, function (p) { return (p[1] || 0) + (p[2] || 0) + (p[3] || 0); }) || 0;
		if (!maxTotal) {
			host.innerHTML = '<div class="pt-cty-empty">No votes recorded</div>';
			return;
		}

		var hostW = host.clientWidth || 600;
		var longest = d3.max(rows, function (p) { return String(p[0] || '').length; }) || 6;
		var left = Math.min(Math.max(76, Math.round(longest * 6.4) + 12), Math.max(84, Math.floor(hostW * 0.38)));
		var maxChars = Math.max(8, Math.floor((left - 12) / 6.2));
		var f = C.frame(host, { t: 6, r: 44, b: 24, l: left });

		var x = d3.scaleLinear().domain([0, maxTotal]).nice().range([f.m.l, f.W - f.m.r]);
		var y = d3.scaleBand()
			.domain(rows.map(function (p) { return p[0]; }))
			.range([f.m.t, f.H - f.m.b])
			.padding(0.28);

		var tickCount = Math.max(2, Math.min(5, Math.floor((f.W - f.m.l - f.m.r) / 64)));
		var ax = d3.axisBottom(x)
			.ticks(Math.min(tickCount, maxTotal))
			.tickFormat(function (v) { return Number.isInteger(v) ? C.fmtShort(v) : ''; });

		f.svg.append('g')
			.attr('transform', 'translate(0,' + (f.H - f.m.b) + ')')
			.call(d3.axisBottom(x).ticks(Math.min(tickCount, maxTotal)).tickSize(-(f.H - f.m.t - f.m.b)).tickFormat(''))
			.selectAll('line')
			.attr('stroke', t.line)
			.attr('opacity', 0.35);

		var gx = f.svg.append('g')
			.attr('transform', 'translate(0,' + (f.H - f.m.b) + ')')
			.call(ax);
		gx.selectAll('text').attr('fill', t.ink2).style('font-size', '10px');
		gx.selectAll('path,line').attr('stroke', t.line);

		var gy = f.svg.append('g')
			.attr('transform', 'translate(' + f.m.l + ',0)')
			.call(d3.axisLeft(y).tickSize(0).tickFormat(function (d) { return truncate(d, maxChars); }));
		gy.selectAll('text').attr('fill', t.ink1).style('font-size', '11px');
		gy.selectAll('path').attr('stroke', t.line);
		f.svg.selectAll('.domain').attr('stroke', t.line);

		var segColors = [t.accent, t.warn, t.ink3];
		var segNames = ['Yea', 'Nay', 'Paired'];

		rows.forEach(function (p) {
			var name = String(p[0] || '');
			var vals = [p[1] || 0, p[2] || 0, p[3] || 0];
			var total = vals[0] + vals[1] + vals[2];
			var tip = name + ': ' + C.fmtInt(vals[0]) + ' yea, ' + C.fmtInt(vals[1]) + ' nay, ' + C.fmtInt(vals[2]) + ' paired';
			var acc = 0;

			vals.forEach(function (v, idx) {
				if (!v) { return; }
				var x0 = x(acc);
				var x1 = x(acc + v);
				acc += v;
				var w = Math.max(1, x1 - x0 - (acc < total ? 1 : 0));
				f.svg.append('rect')
					.attr('x', x0)
					.attr('y', y(name))
					.attr('width', w)
					.attr('height', y.bandwidth())
					.attr('fill', segColors[idx])
					.append('title')
					.text(tip);
			});

			f.svg.append('text')
				.attr('x', x(total) + 5)
				.attr('y', y(name) + y.bandwidth() / 2 + 3.5)
				.attr('fill', t.ink2)
				.style('font-size', '10px')
				.text(C.fmtInt(total));
		});

		renderLegend(keyEl, [
			[segNames[0], segColors[0]],
			[segNames[1], segColors[1]],
			[segNames[2], segColors[2]]
		]);
	}

	function boot() {
		bindCsvAndFilters();

		var C = window.PT_CTY;
		if (!C) { return; }
		if (C.sortable) {
			document.querySelectorAll('table.sortable').forEach(C.sortable);
		}
		if (!window.d3) { return; }

		var D = parseData();
		var votes = Array.isArray(D.votes) ? D.votes : [];
		votes.forEach(function (v) {
			if (!v || !v.id) { return; }
			var host = document.getElementById('ptBillVote-' + v.id);
			if (!host) { return; }
			var keyEl = document.getElementById('ptBillVoteKey-' + v.id);
			if (!keyEl) {
				keyEl = document.createElement('div');
				keyEl.className = 'pt-imm-legend';
				host.insertAdjacentElement('afterend', keyEl);
			}
			C.mount(host, function (el) {
				drawVoteChart(el, keyEl, v.parties || [], C);
			});
		});
	}

	if (document.readyState === 'complete') {
		boot();
	} else {
		window.addEventListener('load', boot);
	}
})();
