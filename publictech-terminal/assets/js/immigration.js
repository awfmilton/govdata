/**
 * Immigration pages (page-templates/template-immigration*.php): charts and table controls, drawn from the JSON the
 * template embeds (#ptImmData, from grantconts.imm_report). Reuses the country pages' helpers (window.PT_CTY,
 * exported by country-report.js: theme, frame, axes, mount, lineChart, barChart, sortable).
 *
 * Data: govdata.ca — Immigration pages (grantconts.imm_report), see /attribution/.
 */
(function () {
	'use strict';

	var C = window.PT_CTY;
	var node = document.getElementById('ptImmData');
	if (!C || !node || !window.d3) { return; }
	var D = JSON.parse(node.textContent || '{}');

	/* Categorical order, fixed (validated for colour-vision deficiency in both themes): accent, warn, pos, violet, neg, grey. */
	function palette() {
		var t = C.theme();
		var light = document.documentElement.getAttribute('data-theme') === 'light';
		return [t.accent, t.warn, t.pos, light ? '#7a5cd6' : '#9b7bff', t.neg, t.ink2];
	}
	var fmtInt = C.fmtInt, fmtShort = C.fmtShort;
	var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
	function ym(s) { return parseInt(s.slice(0, 4), 10) + (parseInt(s.slice(5, 7), 10) - 1) / 12; }
	function ymLabel(x) { var y = Math.floor(x + 1e-6), m = Math.round((x - y) * 12); return MONTHS[m] + ' ' + y; }
	function dayX(s) { var d = new Date(s + 'T00:00:00Z'); var y = d.getUTCFullYear(); return y + (d - Date.UTC(y, 0, 1)) / (Date.UTC(y + 1, 0, 1) - Date.UTC(y, 0, 1)); }
	function dayLabel(x) { var y = Math.floor(x), ms = Date.UTC(y, 0, 1) + (x - y) * (Date.UTC(y + 1, 0, 1) - Date.UTC(y, 0, 1)); return new Date(ms).toISOString().slice(0, 10); }
	function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function num(v) { return v === null || v === undefined ? '—' : fmtInt(v); }
	function $(id) { return document.getElementById(id); }

	/* Stacked vertical bars: rows [[label, [v0, v1, ...]]], names [..]; a 1px surface gap between segments. */
	function stacked(host, rows, names, colors) {
		var t = C.theme(), f = C.frame(host, { t: 10, r: 8, b: 22, l: 46 });
		if (!rows.length) { host.innerHTML = '<div class="pt-cty-empty">No data</div>'; return; }
		var x = d3.scaleBand().domain(rows.map(function (r) { return r[0]; })).range([f.m.l, f.W - f.m.r]).padding(0.18);
		var max = d3.max(rows, function (r) { return d3.sum(r[1]); }) || 1;
		var y = d3.scaleLinear().domain([0, max]).nice().range([f.H - f.m.b, f.m.t]);
		var every = Math.ceil(rows.length / Math.max(2, Math.floor((f.W - f.m.l) / 44)));
		var gx = f.svg.append('g').attr('transform', 'translate(0,' + (f.H - f.m.b) + ')')
			.call(d3.axisBottom(x).tickValues(x.domain().filter(function (_, i) { return i % every === 0; })));
		var gy = f.svg.append('g').attr('transform', 'translate(' + f.m.l + ',0)').call(d3.axisLeft(y).ticks(4).tickFormat(fmtShort));
		[gx, gy].forEach(function (a) { a.selectAll('text').attr('fill', t.ink2).style('font-size', '10px'); a.selectAll('path,line').attr('stroke', t.line); });
		rows.forEach(function (r) {
			var acc = 0;
			r[1].forEach(function (v, i) {
				if (!v) { return; }
				var y0 = y(acc), y1 = y(acc + v);
				acc += v;
				f.svg.append('rect').attr('x', x(r[0])).attr('width', x.bandwidth()).attr('y', y1).attr('height', Math.max(0, y0 - y1 - 1))
					.attr('fill', colors[i % colors.length])
					.append('title').text(r[0] + ' · ' + names[i] + ': ' + fmtInt(v) + ' (total ' + fmtInt(d3.sum(r[1])) + ')');
			});
		});
	}

	function legend(el, names, colors) {
		if (!el) { return; }
		el.innerHTML = names.map(function (n, i) {
			return '<span class="pt-imm-key"><i style="background:' + colors[i % colors.length] + '"></i>' + esc(n) + '</span>';
		}).join('');
	}

	/* Text filters: <input data-pt-filter="#table"> hides rows whose data-name lacks the text. */
	function filters() {
		document.querySelectorAll('input[data-pt-filter]').forEach(function (inp) {
			var tbl = document.querySelector(inp.getAttribute('data-pt-filter'));
			if (!tbl) { return; }
			inp.addEventListener('input', function () {
				var q = inp.value.trim().toLowerCase();
				Array.prototype.forEach.call(tbl.tBodies[0].rows, function (r) {
					r.style.display = !q || (r.getAttribute('data-name') || '').indexOf(q) !== -1 ? '' : 'none';
				});
			});
		});
	}
	function reapplyFilter(tableSel) {
		var inp = document.querySelector('input[data-pt-filter="' + tableSel + '"]');
		if (inp && inp.value) { inp.dispatchEvent(new Event('input')); }
	}

	/* ── overview ─────────────────────────────────────────────────────── */
	function overview() {
		C.mount($('ptImmNational'), function (host) {
			var p = palette();
			C.lineChart(host, [{ name: 'Permanent residents', color: p[0], values: D.national || [] }], { markers: [D.from || 1964] });
		});
		C.mount($('ptImmCats'), function (host) {
			var p = palette(), cats = D.cats || {};
			C.lineChart(host, (D.catOrder || Object.keys(cats)).map(function (k, i) {
				return { name: k.replace('Resettled Refugee & Protected Person in Canada', 'Refugees and protected persons'), color: p[i % p.length], values: cats[k] || [] };
			}), { yfmt: fmtShort });
		});
	}

	/* ── permanent residents by country ───────────────────────────────── */
	function prCountries() {
		var years = D.years || [], rows = D.countries || [], totals = {}, basis = {
			citizenship: 'country of citizenship', birth: 'country of birth', last_permanent_residence: 'country of last permanent residence' };
		(D.totals || []).forEach(function (t) { totals[t[0]] = t; });
		var sel = $('ptImmYear'), tbody = $('ptImmRank') && $('ptImmRank').tBodies[0], note = $('ptImmYearNote');
		function renderYear() {
			var y = parseInt(sel.value, 10), i = years.indexOf(y), t = totals[y] || [], list = [];
			rows.forEach(function (r) { var v = r[3][i]; if (v) { list.push([r, v]); } });
			list.sort(function (a, b) { return b[1] - a[1]; });
			tbody.innerHTML = list.map(function (e, k) {
				var r = e[0], v = e[1], prev = i > 0 ? r[3][i - 1] : null, sh = t[1] ? 100 * v / t[1] : null;
				return '<tr data-name="' + esc(r[1].toLowerCase()) + '"><td class="mono" data-v="' + (k + 1) + '">' + (k + 1) + '</td>' +
					'<td data-v="' + esc(r[1]) + '"><a href="' + esc(D.countryUrl + r[0] + '/') + '">' + esc(r[1]) + '</a>' + (r[2] ? ' <span class="pt-cty-sub">historical</span>' : '') + '</td>' +
					'<td class="mono" data-v="' + v + '">' + fmtInt(v) + '</td>' +
					'<td class="mono" data-v="' + (sh || 0) + '">' + (sh === null ? '—' : sh.toFixed(2) + '%') + '</td>' +
					'<td class="mono" data-v="' + (prev || 0) + '">' + num(prev) + '</td></tr>';
			}).join('');
			if (note && t.length) {
				note.textContent = y + ': ' + fmtInt(t[1]) + ' permanent residents in the per-country source, ' + fmtInt(t[2]) +
					' of them attributed to a country with a page. ' + fmtInt(t[3]) + ' were stateless, of no stated country, or listed under a regional group or a place with no page. Basis: ' +
					(basis[t[4]] || t[4]) + '.' + (y < 1980 ? ' The printed reports for these years list the larger source countries only.' : '');
			}
			document.querySelectorAll('#ptImmRank th').forEach(function (th) { th.removeAttribute('aria-sort'); });
			var f = $('ptImmRankFilter');
			if (f && f.value) { f.dispatchEvent(new Event('input')); }
		}
		if (sel && tbody) { sel.addEventListener('change', renderYear); }
		var rf = $('ptImmRankFilter');
		if (rf && tbody) {
			rf.addEventListener('input', function () {
				var q = rf.value.trim().toLowerCase();
				Array.prototype.forEach.call(tbody.rows, function (r) { r.style.display = !q || r.getAttribute('data-name').indexOf(q) !== -1 ? '' : 'none'; });
			});
		}
		var cs = $('ptImmCountry'), link = $('ptImmCountryLink'), stats = $('ptImmCountryStats'), host = $('ptImmCountryChart');
		var bySlug = {};
		rows.forEach(function (r) { bySlug[r[0]] = r; });
		function drawCountry(h) {
			var r = bySlug[cs.value];
			if (!r) { return; }
			var p = palette();
			var vals = years.map(function (y, i) { return [y, r[3][i] === null ? null : r[3][i]]; });
			C.lineChart(h, [{ name: r[1], color: p[0], values: vals }], { markers: [1980] });
		}
		function renderCountry() {
			var r = bySlug[cs.value];
			if (!r) { return; }
			if (link) { link.href = D.countryUrl + r[0] + '/'; }
			drawCountry(host);
			var tot = 0, best = null, n = 0;
			years.forEach(function (y, i) { var v = r[3][i]; if (v) { tot += v; n++; if (!best || v > best[1]) { best = [y, v]; } } });
			var lastY = years[years.length - 1], lastV = r[3][years.length - 1];
			stats.innerHTML = [
				['Permanent residents, ' + years[0] + '–' + lastY + ' (years published)', fmtInt(tot)],
				['Years with a figure', n + ' of ' + years.length],
				['Highest year', best ? best[0] + ' (' + fmtInt(best[1]) + ')' : '—'],
				[String(lastY), num(lastV)]
			].map(function (kv) { return '<div class="kv"><span class="k">' + esc(kv[0]) + '</span><span class="v">' + esc(kv[1]) + '</span></div>'; }).join('');
		}
		if (cs && host) {
			C.mount(host, drawCountry);
			renderCountry();
			cs.addEventListener('change', renderCountry);
		}
	}

	/* ── students and temporary workers ───────────────────────────────── */
	function temporary() {
		var keys = ['study', 'tfwp', 'imp', 'hc'], names = D.programs || {};
		C.mount($('ptImmMonthly'), function (host) {
			var p = palette();
			C.lineChart(host, keys.map(function (k, i) {
				return { name: names[k] || k, color: p[i], values: ((D.monthly || {})[k] || []).map(function (r) { return [ym(r[0]), r[1]]; }) };
			}), { xtip: ymLabel, yfmt: fmtShort, xfmt: function (v) { return Math.abs(v - Math.round(v)) < 0.02 ? String(Math.round(v)) : ymLabel(v); } });
		});
		C.mount($('ptImmHolders'), function (host) {
			var p = palette(), h = D.holders || {};
			C.lineChart(host, [
				{ name: 'Study permits (unique persons)', color: p[0], values: (h.study || []).map(function (r) { return [r[0], r[1] !== null ? r[1] : r[2]]; }) },
				{ name: 'TFWP', color: p[1], values: (h.tfwp || []).map(function (r) { return [r[0], r[2]]; }) },
				{ name: 'IMP', color: p[2], values: (h.imp || []).map(function (r) { return [r[0], r[2]]; }) }
			], { yfmt: fmtShort });
		});
	}

	/* ── refugee claims ───────────────────────────────────────────────── */
	function refugees() {
		var nat = (D.national || []).filter(function (r) { return r[11]; });
		C.mount($('ptImmIrb'), function (host) {
			var p = palette();
			C.lineChart(host, [
				{ name: 'Referred', color: p[0], values: nat.map(function (r) { return [r[0], r[2]]; }) },
				{ name: 'Finalized', color: p[1], values: nat.map(function (r) { return [r[0], r[7]]; }) },
				{ name: 'Pending at year end', color: p[3], values: nat.map(function (r) { return [r[0], r[8]]; }) }
			], { yfmt: fmtShort });
		});
		C.mount($('ptImmIrbRate'), function (host) {
			var p = palette(), pct = function (d) { return d3.format('.0f')(d) + '%'; };
			C.lineChart(host, [
				{ name: 'Of claims decided on the merits', color: p[2], values: nat.map(function (r) { return [r[0], r[9]]; }) },
				{ name: 'Of all finalized claims', color: p[1], values: nat.map(function (r) { return [r[0], r[10]]; }) },
				{ name: '', color: 'transparent', values: [[nat.length ? nat[0][0] : 2013, 100]] }
			], { yfmt: pct, tipfmt: function (d) { return d3.format('.1f')(d) + '%'; } });
		});
		C.mount($('ptImmIrbTop'), function (host) {
			var p = palette().concat([palette()[5]]);
			var series = (D.trend || []).slice(0, 6).map(function (r, i) {
				return { name: r[1], color: p[i % p.length], values: r[2].filter(function (v) { return v[1] !== null; }) };
			});
			C.lineChart(host, series, { yfmt: fmtShort });
		});
		var tbl = $('ptImmIrbTable');
		document.querySelectorAll('[data-pt-irb-period]').forEach(function (b) {
			b.addEventListener('click', function () {
				var key = b.getAttribute('data-pt-irb-period'), rows = (D.tables || {})[key] || [];
				document.querySelectorAll('[data-pt-irb-period]').forEach(function (o) { o.classList.toggle('on', o === b); });
				tbl.tBodies[0].innerHTML = rows.map(function (r) {
					var name = r[0] ? '<a href="' + esc(D.countryUrl + r[0] + '/') + '">' + esc(r[1]) + '</a>' : esc(r[1]);
					var cells = '';
					for (var c = 2; c <= 7; c++) { cells += '<td class="mono" data-v="' + (r[c] || 0) + '">' + num(r[c]) + '</td>'; }
					var rate = r[8] === null ? '—' : (r[9] ? '≈' : '') + r[8].toFixed(1) + '%';
					return '<tr data-name="' + esc(String(r[1]).toLowerCase()) + '"><td data-v="' + esc(r[1]) + '">' + name + '</td>' + cells +
						'<td class="mono" data-v="' + (r[8] === null ? -1 : r[8]) + '">' + rate + '</td></tr>';
				}).join('');
				tbl.querySelectorAll('th').forEach(function (th) { th.removeAttribute('aria-sort'); });
				reapplyFilter('#ptImmIrbTable');
			});
		});
	}

	/* ── Express Entry ────────────────────────────────────────────────── */
	function expressEntry() {
		var types = D.types || [];
		function colors() { return palette(); }
		C.mount($('ptImmEe'), function (host) {
			var t = C.theme(), col = colors(), f = C.frame(host, { t: 12, r: 14, b: 26, l: 44 });
			var draws = (D.draws || []).filter(function (d) { return d[5] !== null; });
			if (!draws.length) { host.innerHTML = '<div class="pt-cty-empty">No data</div>'; return; }
			var x = d3.scaleLinear().domain(d3.extent(draws, function (d) { return dayX(d[1]); })).range([f.m.l, f.W - f.m.r]);
			var y = d3.scaleLinear().domain([0, d3.max(draws, function (d) { return d[5]; }) * 1.05]).nice().range([f.H - f.m.b, f.m.t]);
			var r = d3.scaleSqrt().domain([0, d3.max(draws, function (d) { return d[4]; }) || 1]).range([2.5, 9]);
			C.axes(f, x, y, t, function (v) { return String(Math.floor(v)); }, d3.format('d'));
			f.svg.append('g').selectAll('circle').data(draws).enter().append('circle')
				.attr('cx', function (d) { return x(dayX(d[1])); }).attr('cy', function (d) { return y(d[5]); })
				.attr('r', function (d) { return r(d[4] || 0); })
				.attr('fill', function (d) { return col[Math.max(0, types.indexOf(d[3]))]; }).attr('fill-opacity', 0.75)
				.attr('stroke', t.bg1).attr('stroke-width', 1)
				.append('title').text(function (d) { return '#' + d[0] + ' · ' + d[1] + ' · ' + d[2] + ': ' + fmtInt(d[4]) + ' invitations, CRS ' + d[5]; });
		});
		legend($('ptImmEeLegend'), types, colors());
		C.mount($('ptImmEeYears'), function (host) {
			stacked(host, (D.byYear || []).map(function (r) { return [String(r[0]), r[3]]; }), types, colors());
		});
		if (D.pool) {
			C.mount($('ptImmEePool'), function (host) {
				C.barChart(host, D.pool.bands.map(function (b) { return [b[0], b[1]]; }), { color: palette()[0] });
			});
			C.mount($('ptImmEePoolSize'), function (host) {
				C.lineChart(host, [{ name: 'Candidates in the pool', color: palette()[0], values: (D.poolSeries || []).map(function (r) { return [dayX(r[0]), r[1]]; }) }],
					{ xtip: dayLabel, yfmt: fmtShort, gap: 1, xfmt: function (v) { return dayLabel(v).slice(0, 7); } });
			});
		}
	}

	/* ── law and Parliament ───────────────────────────────────────────── */
	function law() {
		var names = (D.laws || []).map(function (l) { return l[1]; });
		C.mount($('ptImmAmend'), function (host) {
			stacked(host, (D.years || []).map(function (r) { return [String(r[0]), r[1]]; }), names, palette());
		});
		legend($('ptImmAmendLegend'), names, palette());
	}

	function boot() {
		filters();
		({ overview: overview, pr_countries: prCountries, temporary: temporary, refugee_claims: refugees,
			express_entry: expressEntry, law_parliament: law }[D.page] || function () {})();
	}
	if (document.readyState === 'complete') { boot(); } else { window.addEventListener('load', boot); }
})();
