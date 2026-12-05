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

	/* ── jobs by immigrant status (Labour Force Survey, table 14-10-0471-01) ───────────────────────────── */
	function jobs() {
		var J = D.jobs || {};
		if (!J.windows) { return; }
		var LAB = J.labels || {}, AGES = J.ages || [], MON = J.months || [], SER = J.series || {};
		var GROUPS = ['born', 'landed', 'remainder', 'total'];
		var AGE3 = AGES.filter(function (a) { return a !== '15 years and over'; });
		var FULL = '15 years and over';
		var FMON = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
		var AGEL = { '15 years and over': '15 and over', '15 to 24 years': '15 to 24', '25 to 54 years': '25 to 54', '55 years and over': '55 and over' };
		var st = { win: D.defaultWindow || '3y', grp: 'born', age: FULL };
		var NF = d3.format(',.1f');

		function mlabel(m) { return FMON[parseInt(m.slice(5, 7), 10) - 1] + ' ' + m.slice(0, 4); }
		function k(v, sign) { if (v === null || v === undefined) { return ''; } return (v < 0 ? '-' : (sign && v > 0 ? '+' : '')) + NF(Math.abs(v)) + 'k'; }
		function pct(v) { return v === null || v === undefined ? '' : NF(v) + '%'; }
		function axk(v) { return (v < 0 ? '-' : '') + d3.format(',.0f')(Math.abs(v)) + 'k'; }
		function W() { return J.windows[st.win] || J.windows[Object.keys(J.windows)[0]]; }
		function cell(w, g, a) { return ((w.groups || {})[g] || {})[a] || null; }
		function wrap(text, n) {
			var words = String(text).split(' '), lines = [], cur = '';
			words.forEach(function (wd) {
				if (cur && (cur + ' ' + wd).length > n) { lines.push(cur); cur = wd; } else { cur = cur ? cur + ' ' + wd : wd; }
			});
			if (cur) { lines.push(cur); }
			return lines;
		}
		function labelText(g, text, x, y, lines, t, bold) {
			var el = g.append('text').attr('x', x).attr('y', y - (lines.length - 1) * 6 + 3.5).attr('text-anchor', 'end').attr('fill', bold ? t.ink1 : t.ink2).style('font-size', '10.5px');
			lines.forEach(function (ln, i) { el.append('tspan').attr('x', x).attr('dy', i ? 12 : 0).text(ln); });
		}
		function xaxis(f, x, t, ticks) {
			var tv = x.ticks(ticks), r = x.range(), pw = Math.abs(r[1] - r[0]), step = Math.max(1, Math.ceil(58 / (pw / Math.max(1, tv.length - 1)))), zi = Math.max(0, tv.indexOf(0));
			tv = tv.filter(function (_, i) { return (i - zi) % step === 0; });
			var a = f.svg.append('g').attr('transform', 'translate(0,' + (f.H - f.m.b) + ')').call(d3.axisBottom(x).tickValues(tv).tickFormat(axk));
			a.selectAll('text').attr('fill', t.ink2).style('font-size', '10px'); a.selectAll('path,line').attr('stroke', t.line);
			f.svg.append('g').attr('transform', 'translate(0,' + f.m.t + ')').call(d3.axisBottom(x).tickValues(tv).tickSize(f.H - f.m.b - f.m.t).tickFormat(''))
				.selectAll('line').attr('stroke', t.line).attr('opacity', 0.35);
			f.svg.selectAll('.domain').attr('stroke', t.line);
		}
		function describe(host, text) { var s = host.querySelector('svg'); if (s) { s.setAttribute('aria-label', text); } }

		/* Horizontal bars. cats: [{label, vals: [..], derived}], series: [{name, color}]. Labels on the left, wrapped. */
		function hbars(host, cats, series, o) {
			o = o || {};
			var t = C.theme(), narrow = host.clientWidth < 480, lw = narrow ? 104 : 190, rowH = (series.length > 1 ? 24 + series.length * 14 : 40) + (narrow ? 8 : 0);
			var legendRows = 1, legendX = 0, legendAvail = host.clientWidth - lw - 8, legendPos = series.map(function (s) {
				var wd = 28 + s.name.length * 5.8;
				if (legendX && legendX + wd > legendAvail) { legendRows++; legendX = 0; }
				var pos = [legendX, legendRows - 1]; legendX += wd; return pos;
			});
			var legendH = series.length > 1 ? 8 + legendRows * 15 : 0;
			host.style.height = (legendH + 10 + cats.length * rowH + 30) + 'px';
			var f = C.frame(host, { t: legendH + 10, r: 8, b: 30, l: lw });
			var all = []; cats.forEach(function (c) { c.vals.forEach(function (v) { all.push(v); }); });
			var lo = Math.min(0, d3.min(all)), hi = Math.max(0, d3.max(all));
			var padL = lo < 0 ? 60 : 0, padR = hi > 0 ? (cats.some(function (c) { return c.derived; }) ? 110 : 78) : 0;
			var x = d3.scaleLinear().domain([lo, hi]).nice(3).range([f.m.l + padL, f.W - f.m.r - padR]);
			var y = d3.scaleBand().domain(cats.map(function (c, i) { return i; })).range([f.m.t, f.H - f.m.b]).paddingInner(0.28).paddingOuter(0.1);
			xaxis(f, x, t, Math.max(2, Math.floor((f.W - lw) / 78)));
			var defs = f.svg.append('defs'), pid = 'ptJobsHatch' + Math.floor(Math.random() * 1e6);
			defs.append('pattern').attr('id', pid).attr('width', 6).attr('height', 6).attr('patternUnits', 'userSpaceOnUse').attr('patternTransform', 'rotate(45)')
				.append('rect').attr('width', 3).attr('height', 6).attr('fill', series[0].color);
			var sub = d3.scaleBand().domain(series.map(function (s, i) { return i; })).range([0, y.bandwidth()]).padding(0.12);
			cats.forEach(function (c, ci) {
				var gy = y(ci);
				labelText(f.svg.append('g'), c.label, f.m.l - 8, gy + y.bandwidth() / 2, wrap(c.label, Math.floor((lw - 12) / 5.6)), t, false);
				c.vals.forEach(function (v, si) {
					var by = gy + sub(si), bh = sub.bandwidth();
					var fill = c.derived ? 'url(#' + pid + ')' : series[si].color;
					var rect = f.svg.append('rect').attr('x', Math.min(x(0), x(v))).attr('y', by).attr('width', Math.max(1, Math.abs(x(v) - x(0)))).attr('height', bh).attr('fill', fill);
					if (c.derived) { rect.attr('stroke', series[0].color).attr('stroke-width', 1); }
					rect.append('title').text(c.label + (series.length > 1 ? ', ' + series[si].name : '') + ': ' + k(v, true) + (c.derived ? ' (derived)' : ''));
					f.svg.append('text').attr('x', v < 0 ? x(v) - 4 : x(v) + 4).attr('y', by + bh / 2 + 3.5).attr('text-anchor', v < 0 ? 'end' : 'start')
						.attr('fill', t.ink1).style('font-size', '10.5px').text(k(v, o.sign) + (c.derived ? ' (derived)' : ''));
				});
			});
			f.svg.append('line').attr('x1', x(0)).attr('x2', x(0)).attr('y1', f.m.t).attr('y2', f.H - f.m.b).attr('stroke', t.ink3);
			if (series.length > 1) {
				var lg = f.svg.append('g').attr('transform', 'translate(' + f.m.l + ',4)');
				series.forEach(function (s, i) {
					var g = lg.append('g').attr('transform', 'translate(' + legendPos[i][0] + ',' + legendPos[i][1] * 15 + ')');
					g.append('rect').attr('width', 10).attr('height', 10).attr('fill', s.color);
					g.append('text').attr('x', 14).attr('y', 9).attr('fill', t.ink2).style('font-size', '10.5px').text(s.name);
				});
			}
			return f;
		}

		/* 1. Waterfall (horizontal, axis starts above zero so the steps can be seen). */
		function drawWaterfall(host) {
			var w = W(), t = C.theme(), narrow = host.clientWidth < 480;
			var tot = cell(w, st.grp, FULL);
			if (!tot) { host.innerHTML = '<div class="pt-cty-empty">No data</div>'; return; }
			var steps = [{ label: 'Employment, ' + mlabel(w.from), v: tot.employment_from, kind: 'total' }];
			AGE3.forEach(function (a) {
				var c = cell(w, st.grp, a); if (!c) { return; }
				steps.push({ label: AGEL[a] + ': population change', v: c.population_effect, kind: 'step' });
				steps.push({ label: AGEL[a] + ': employment rate change', v: c.rate_effect, kind: 'step' });
			});
			steps.push({ label: 'Employment, ' + mlabel(w.to), v: tot.employment_to, kind: 'total' });
			var run = tot.employment_from, lo = run, hi = run;
			steps.forEach(function (s) {
				if (s.kind === 'total') { s.a = null; s.b = s.v; return; }
				s.a = run; run += s.v; s.b = run; lo = Math.min(lo, run); hi = Math.max(hi, run);
			});
			lo = Math.min(lo, tot.employment_to); hi = Math.max(hi, tot.employment_to);
			var span = (hi - lo) || 1, rowH = narrow ? 38 : 34;
			host.style.height = (14 + steps.length * rowH + 36) + 'px';
			var lw = narrow ? 112 : 190;
			var f = C.frame(host, { t: 14, r: 8, b: 36, l: lw });
			var x = d3.scaleLinear().domain([lo - span * 0.5, hi + span * 0.15]).nice(3).range([f.m.l, f.W - f.m.r - 64]);
			var y = d3.scaleBand().domain(steps.map(function (s, i) { return i; })).range([f.m.t, f.H - f.m.b]).paddingInner(0.25);
			xaxis(f, x, t, Math.max(2, Math.floor((f.W - lw) / 80)));
			f.svg.append('text').attr('x', f.m.l).attr('y', f.H - 3).attr('fill', t.ink3).style('font-size', '10px').text('The axis does not start at zero.');
			steps.forEach(function (s, i) {
				var by = y(i), bh = y.bandwidth(), x0, x1, col;
				if (s.kind === 'total') { x0 = x(x.domain()[0]); x1 = x(s.v); col = t.accent; }
				else { x0 = x(Math.min(s.a, s.b)); x1 = x(Math.max(s.a, s.b)); col = s.v < 0 ? t.neg : t.pos; }
				labelText(f.svg.append('g'), s.label, f.m.l - 8, by + bh / 2, wrap(s.label, Math.floor((lw - 12) / 5.6)), t, s.kind === 'total');
				f.svg.append('rect').attr('x', x0).attr('y', by).attr('width', Math.max(1.5, x1 - x0)).attr('height', bh).attr('fill', col)
					.append('title').text(s.label + ': ' + (s.kind === 'total' ? k(s.v) : k(s.v, true)));
				f.svg.append('text').attr('x', x1 + 4).attr('y', by + bh / 2 + 3.5).attr('fill', t.ink1).style('font-size', '10.5px').text(s.kind === 'total' ? k(s.v) : k(s.v, true));
				if (i < steps.length - 1) {
					var ex = x(s.b);
					f.svg.append('line').attr('x1', ex).attr('x2', ex).attr('y1', by + bh).attr('y2', y(i + 1)).attr('stroke', t.ink3).attr('stroke-dasharray', '2,2');
				}
			});
			describe(host, LAB[st.grp] + ', ages 15 and over, ' + mlabel(w.from) + ' to ' + mlabel(w.to) + '. ' + steps.map(function (s) { return s.label + ' ' + (s.kind === 'total' ? k(s.v) : k(s.v, true)); }).join('; ') + '.');
		}

		/* 2. Employment rate lines with a hover readout of all four groups. */
		function drawRate(host) {
			var p = palette(), t = C.theme(), xs = MON.map(ym);
			var series = GROUPS.map(function (g, i) {
				var r = ((SER[g] || {})[st.age] || {}).rate || [];
				return { name: LAB[g], color: p[i], values: r.map(function (v, j) { return [xs[j], v]; }) };
			});
			host.style.position = 'relative';
			C.lineChart(host, series, { yfmt: function (d) { return d3.format('.0f')(d) + '%'; }, xtip: ymLabel, tipfmt: function (d) { return NF(d) + '%'; },
				xfmt: function (v) { return Math.abs(v - Math.round(v)) < 0.02 ? String(Math.round(v)) : ymLabel(v); } });
			var svg = d3.select(host).select('svg'), Wd = host.clientWidth || 600, Hd = host.clientHeight || 320, ml = 54, mr = 14, mt = 12, mb = 26;
			var x = d3.scaleLinear().domain([xs[0], xs[xs.length - 1]]).range([ml, Wd - mr]);
			var vline = svg.append('line').attr('y1', mt).attr('y2', Hd - mb).attr('stroke', t.ink2).attr('stroke-dasharray', '3,3').style('display', 'none');
			var tip = document.createElement('div'); tip.className = 'pt-imm-tip'; tip.style.display = 'none'; host.appendChild(tip);
			var dots = series.map(function (s) { return svg.append('circle').attr('r', 3.5).attr('fill', s.color).attr('stroke', t.bg1).style('display', 'none'); });
			var pts = []; series.forEach(function (s) { s.values.forEach(function (q) { if (q[1] !== null && q[1] !== undefined) { pts.push(q[1]); } }); });
			var y = d3.scaleLinear().domain([Math.min(0, d3.min(pts)), d3.max(pts) * 1.08]).nice().range([Hd - mb, mt]);
			function show(ev) {
				var r = host.getBoundingClientRect(), px = ev.clientX - r.left;
				var i = Math.max(0, Math.min(xs.length - 1, Math.round((x.invert(px) - xs[0]) * 12)));
				var cx = x(xs[i]);
				vline.attr('x1', cx).attr('x2', cx).style('display', null);
				dots.forEach(function (d, si) { var v = series[si].values[i][1]; if (v === null || v === undefined) { d.style('display', 'none'); } else { d.attr('cx', cx).attr('cy', y(v)).style('display', null); } });
				tip.innerHTML = '<b>' + esc(mlabel(MON[i])) + '</b> <span class="pt-cty-sub">(three-month average)</span>' + series.map(function (s) {
					var v = s.values[i][1];
					return '<div><i style="background:' + s.color + '"></i>' + esc(s.name) + ': <b>' + (v === null || v === undefined ? 'n/a' : NF(v) + '%') + '</b></div>';
				}).join('');
				tip.style.display = 'block';
				var tw = tip.offsetWidth, left = cx + 12;
				if (left + tw > Wd - 4) { left = cx - tw - 12; }
				tip.style.left = Math.max(4, left) + 'px'; tip.style.top = (mt + 36) + 'px';
			}
			function hide() { vline.style('display', 'none'); tip.style.display = 'none'; dots.forEach(function (d) { d.style('display', 'none'); }); }
			svg.append('rect').attr('x', ml).attr('y', mt).attr('width', Wd - ml - mr).attr('height', Hd - mt - mb).attr('fill', 'transparent').style('touch-action', 'pan-y')
				.on('pointermove', show).on('pointerdown', show).on('pointerleave', hide);
			describe(host, 'Employment rate by group, ages ' + AGEL[st.age] + ', ' + mlabel(MON[0]) + ' to ' + mlabel(MON[MON.length - 1]) + '. Latest month: ' +
				GROUPS.map(function (g, i) { var v = series[i].values[series[i].values.length - 1][1]; return LAB[g] + ' ' + pct(v); }).join('; ') + '.');
		}

		/* 3. Population change and employment change by group. */
		function drawChange(host) {
			var w = W(), p = palette();
			var cats = GROUPS.map(function (g) { var c = cell(w, g, FULL); return c ? { label: LAB[g], vals: [c.population_change, c.employment_change], derived: false } : null; }).filter(Boolean);
			hbars(host, cats, [{ name: 'Population change', color: p[0] }, { name: 'Employment change', color: p[1] }], { sign: true });
			describe(host, 'Population change and employment change, ages 15 and over, ' + mlabel(w.from) + ' to ' + mlabel(w.to) + '. ' +
				cats.map(function (c) { return c.label + ': population ' + k(c.vals[0], true) + ', employment ' + k(c.vals[1], true); }).join('; ') + '.');
		}

		/* 4. Population by age group, start and end. */
		function drawAge(host) {
			var w = W(), p = palette();
			var cats = AGE3.map(function (a) { var c = cell(w, st.grp, a); return c ? { label: AGEL[a], vals: [c.population_from, c.population_to], derived: false } : null; }).filter(Boolean);
			hbars(host, cats, [{ name: mlabel(w.from), color: p[0] }, { name: mlabel(w.to), color: p[1] }], { sign: false });
			describe(host, 'Population of ' + LAB[st.grp] + ' by age group, ' + mlabel(w.from) + ' and ' + mlabel(w.to) + '. ' +
				cats.map(function (c) { return c.label + ': ' + k(c.vals[0]) + ' and ' + k(c.vals[1]); }).join('; ') + '.');
		}

		/* 5. Change in employment by group. */
		function drawGroups(host) {
			var w = W(), p = palette();
			var cats = GROUPS.map(function (g) { var c = cell(w, g, FULL); return c ? { label: LAB[g], vals: [c.employment_change], derived: g === 'remainder' } : null; }).filter(Boolean);
			hbars(host, cats, [{ name: 'Employment change', color: p[0] }], { sign: true });
			describe(host, 'Change in employment, ages 15 and over, ' + mlabel(w.from) + ' to ' + mlabel(w.to) + '. ' +
				cats.map(function (c) { return c.label + ': ' + k(c.vals[0], true) + (c.derived ? ' (derived)' : ''); }).join('; ') + '.');
		}

		/* Table and CSV. */
		function tableRows(w) {
			var rows = [];
			GROUPS.forEach(function (g) {
				AGES.forEach(function (a) {
					var c = cell(w, g, a); if (!c) { return; }
					rows.push([LAB[g], AGEL[a], c.employment_from, c.employment_to, c.employment_change, c.population_from, c.population_to, c.population_change,
						c.rate_from, c.rate_to, c.population_effect, c.rate_effect]);
				});
			});
			return rows;
		}
		function drawTable() {
			var tb = $('ptJobsTable'); if (!tb) { return; }
			tb.tBodies[0].innerHTML = tableRows(W()).map(function (r) {
				var c = [k(r[2]), k(r[3]), k(r[4], true), k(r[5]), k(r[6]), k(r[7], true), pct(r[8]), pct(r[9]), k(r[10], true), k(r[11], true)];
				return '<tr><td>' + esc(r[0]) + '</td><td class="mono">' + esc(r[1]) + '</td>' + c.map(function (v) { return '<td class="mono">' + esc(v) + '</td>'; }).join('') + '</tr>';
			}).join('');
		}
		function csv() {
			var w = W(), head = ['Group', 'Age', 'Employment ' + w.from + ' (thousands)', 'Employment ' + w.to + ' (thousands)', 'Employment change (thousands)',
				'Population ' + w.from + ' (thousands)', 'Population ' + w.to + ' (thousands)', 'Population change (thousands)',
				'Employment rate ' + w.from + ' (percent)', 'Employment rate ' + w.to + ' (percent)', 'Population effect (thousands)', 'Employment rate effect (thousands)'];
			var q = function (v) { return /[",\n]/.test(String(v)) ? '"' + String(v).replace(/"/g, '""') + '"' : String(v); };
			var out = [head].concat(tableRows(w)).map(function (r) { return r.map(q).join(','); }).join('\r\n') + '\r\n';
			out += '\r\n' + q('Source: Statistics Canada, table ' + ((J.source || {}).table || '14-10-0471-01') + '. Three-month moving averages, not seasonally adjusted. Others (mostly non-permanent residents) is derived: all people minus landed immigrants minus people born in Canada.') + '\r\n';
			var a = document.createElement('a');
			a.href = URL.createObjectURL(new Blob(['﻿' + out], { type: 'text/csv;charset=utf-8' }));
			a.download = 'jobs-by-immigrant-status-' + w.from + '-to-' + w.to + '.csv';
			document.body.appendChild(a); a.click();
			setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
		}

		function text(id, s) { var el = $(id); if (el) { el.textContent = s; } }
		var redraw = [['ptJobsWf', drawWaterfall], ['ptJobsRate', drawRate], ['ptJobsCh', drawChange], ['ptJobsAgeChart', drawAge], ['ptJobsGroups', drawGroups]];
		function sync(first) {
			var w = W();
			document.querySelectorAll('[data-pt-jobs-win]').forEach(function (b) {
				var on = b.getAttribute('data-pt-jobs-win') === st.win; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
			});
			document.querySelectorAll('[data-pt-jobs-grp]').forEach(function (s) { s.value = st.grp; });
			var span = mlabel(w.from) + ' to ' + mlabel(w.to);
			text('ptJobsGrpTitle', 'Change in employment by group, ' + span);
			text('ptJobsAgeTitle', 'Population by age group, ' + mlabel(w.from) + ' and ' + mlabel(w.to));
			text('ptJobsTableTitle', 'Employment, population and employment rate by group and age, ' + span);
			text('ptJobsChLine', 'The change in population and in employment for each group, people 15 and over, ' + span + '.');
			if (!first) { redraw.forEach(function (r) { var h = $(r[0]); if (h && r[0] !== 'ptJobsRate') { r[1](h); } }); }
			drawTable();
		}

		redraw.forEach(function (r) { C.mount($(r[0]), r[1]); });
		document.querySelectorAll('[data-pt-jobs-win]').forEach(function (b) {
			b.addEventListener('click', function () { st.win = b.getAttribute('data-pt-jobs-win'); sync(); });
		});
		document.querySelectorAll('[data-pt-jobs-grp]').forEach(function (s) {
			s.addEventListener('change', function () { st.grp = s.value; sync(); });
		});
		if ($('ptJobsAge')) { $('ptJobsAge').addEventListener('change', function () { st.age = this.value; drawRate($('ptJobsRate')); }); }
		if ($('ptJobsCsv')) { $('ptJobsCsv').addEventListener('click', csv); }
		sync(true);
	}

	function boot() {
		filters();
		({ overview: overview, pr_countries: prCountries, temporary: temporary, refugee_claims: refugees,
			express_entry: expressEntry, law_parliament: law, jobs: jobs }[D.page] || function () {})();
	}
	if (document.readyState === 'complete') { boot(); } else { window.addEventListener('load', boot); }
})();
