/**
 * Foreign worker approvals (LMIA) pages: the map (lmia-map.php), the riding and employer charts (lmia-riding.php,
 * lmia-employer.php), table sorting, filters and CSV downloads. Data comes from the JSON each template embeds
 * (#ptLmiaData, from grantconts.lmia_report / lmia_employer_report) and, for the map, from the REST routes
 * /publictech/v1/lmia/{ridings,riding/N,search} and the PMTiles in /tiles/.
 *
 * Map: MapLibre GL 5 with the pmtiles protocol. Ridings are shaded with feature-state (value per 1,000 residents or
 * positions, for the year, stream and decision chosen); employer dots read the matching tile property:
 *   a / r                 approved / refused, all years, all streams
 *   a2023 / r2023         one year
 *   a_lw / r_lw           one stream, all years
 *   a2023lw / r2023lw     one year and stream
 *
 * Data: govdata.ca, Foreign worker approvals (ESDC LMIA Employers Lists), see /attribution/.
 */
(function () {
	'use strict';

	var node = document.getElementById('ptLmiaData');
	if (!node) { return; }
	var D = JSON.parse(node.textContent || '{}');
	var C = window.PT_CTY;

	function $(id) { return document.getElementById(id); }
	function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function fmt(v) { return v === null || v === undefined ? '-' : Math.round(v).toLocaleString('en-CA'); }
	function rate(v) { return v === null || v === undefined || !isFinite(v) ? '-' : v.toLocaleString('en-CA', { minimumFractionDigits: 1, maximumFractionDigits: 1 }); }
	function light() { return document.documentElement.getAttribute('data-theme') === 'light'; }
	function yearLabel(y) { return y === 0 ? 'all years' : ((D.fullYears || []).indexOf(y) === -1 ? y + ' (so far)' : String(y)); }

	/* Categorical order for streams (validated with the Immigration pages): accent, warn, pos, violet, neg, grey. */
	function palette() {
		var t = C.theme();
		return [t.accent, t.warn, t.pos, light() ? '#7a5cd6' : '#9b7bff', t.neg, t.ink2, t.ink3];
	}
	var STREAM_ORDER = ['hw', 'lw', 'ag', 'gt', 'pr', 'na', 'ot'];

	/* ── generic: tables, filters, CSV ─────────────────────────────────── */
	function tableCsv(table) {
		var rows = Array.prototype.map.call(table.querySelectorAll('tr'), function (tr) {
			if (tr.style.display === 'none') { return null; }
			return Array.prototype.map.call(tr.children, function (c) {
				var v = c.textContent.trim().replace(/\s+/g, ' ');
				if (/^-?[\d,]+(\.\d+)?$/.test(v)) { v = v.replace(/,/g, ''); }
				return /[",\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
			}).join(',');
		}).filter(Boolean);
		return rows.join('\n') + '\n';
	}
	function download(name, text) {
		var a = document.createElement('a');
		a.href = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' }));
		a.download = name;
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
	}
	function credit() { return '# Source: govdata.ca, Foreign worker approvals (LMIA), from ESDC Positive and Negative LMIA Employers Lists (Open Government Licence - Canada)\n'; }
	document.querySelectorAll('[data-pt-lmia-csv]').forEach(function (b) {
		b.addEventListener('click', function () {
			var t = document.querySelector(b.getAttribute('data-pt-lmia-csv'));
			if (t) { download((document.title.split(':')[0] || 'lmia').toLowerCase().replace(/[^a-z0-9]+/g, '-') + '.csv', credit() + tableCsv(t)); }
		});
	});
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
	if (C) { document.querySelectorAll('table.sortable').forEach(C.sortable); }

	/* ── charts ────────────────────────────────────────────────────────── */
	function legend(el, names, colors) {
		if (!el) { return; }
		el.innerHTML = names.map(function (n, i) { return '<span class="pt-imm-key"><i style="background:' + colors[i] + '"></i>' + esc(n) + '</span>'; }).join('');
	}

	/* Stacked vertical bars: rows [[label, [v0, v1, ...]]], names, colors; 2px surface gap between segments. */
	function stacked(host, rows, names, colors) {
		var t = C.theme(), f = C.frame(host, { t: 10, r: 8, b: 22, l: 46 });
		if (!rows.length) { host.innerHTML = '<div class="pt-cty-empty">No data</div>'; return; }
		var x = d3.scaleBand().domain(rows.map(function (r) { return r[0]; })).range([f.m.l, f.W - f.m.r]).padding(0.2);
		var max = d3.max(rows, function (r) { return d3.sum(r[1]); }) || 1;
		var y = d3.scaleLinear().domain([0, max]).nice().range([f.H - f.m.b, f.m.t]);
		var every = Math.ceil(rows.length / Math.max(2, Math.floor((f.W - f.m.l) / 48)));
		var gx = f.svg.append('g').attr('transform', 'translate(0,' + (f.H - f.m.b) + ')')
			.call(d3.axisBottom(x).tickValues(x.domain().filter(function (_, i) { return i % every === 0; })));
		var gy = f.svg.append('g').attr('transform', 'translate(' + f.m.l + ',0)').call(d3.axisLeft(y).ticks(4).tickFormat(C.fmtShort));
		[gx, gy].forEach(function (a) { a.selectAll('text').attr('fill', t.ink2).style('font-size', '10px'); a.selectAll('path,line').attr('stroke', t.line); });
		f.svg.append('g').attr('transform', 'translate(' + f.m.l + ',0)').call(d3.axisLeft(y).ticks(4).tickSize(-(f.W - f.m.l - f.m.r)).tickFormat(''))
			.selectAll('line').attr('stroke', t.line).attr('opacity', 0.35);
		f.svg.selectAll('.domain').attr('stroke', t.line);
		rows.forEach(function (r) {
			var acc = 0, total = d3.sum(r[1]);
			var tip = r[0] + ': ' + C.fmtInt(total) + r[1].map(function (v, i) { return v ? '\n' + names[i] + ': ' + C.fmtInt(v) : ''; }).join('');
			r[1].forEach(function (v, i) {
				if (!v) { return; }
				var y0 = y(acc), y1 = y(acc + v);
				acc += v;
				f.svg.append('rect').attr('x', x(r[0])).attr('width', x.bandwidth()).attr('y', y1).attr('height', Math.max(0.5, y0 - y1 - (acc < total ? 0 : 0) - 1))
					.attr('fill', colors[i]).append('title').text(tip);
			});
		});
	}

	function ridingPage() {
		var years = D.years || [], streams = STREAM_ORDER.filter(function (s) { return (D.byYS || []).some(function (r) { return r[1] === s && r[2] > 0; }); });
		C.mount($('ptLmiaRidYears'), function (host) {
			var p = palette(), by = {};
			(D.byYS || []).forEach(function (r) { (by[r[0]] = by[r[0]] || {})[r[1]] = r[2]; });
			stacked(host, years.map(function (y) { return [yearLabel(y).replace(' (so far)', '*'), streams.map(function (s) { return (by[y] || {})[s] || 0; })]; }),
				streams.map(function (s) { return D.streams[s]; }), streams.map(function (s) { return p[STREAM_ORDER.indexOf(s)]; }));
			legend($('ptLmiaRidYearsKey'), streams.map(function (s) { return D.streams[s]; }), streams.map(function (s) { return p[STREAM_ORDER.indexOf(s)]; }));
		});
		C.mount($('ptLmiaRidRate'), function (host) {
			var t = C.theme();
			var full = years.filter(function (y) { return (D.fullYears || []).indexOf(y) !== -1; });
			C.lineChart(host, [
				{ name: D.name, color: t.accent, values: full.map(function (y) { return [y, D.pop ? ((D.byYear[y] || [0])[0]) * 1000 / D.pop : null]; }) },
				{ name: 'Canada', color: t.ink2, values: full.map(function (y) { return [y, D.canadaPop ? (D.canada[y] || 0) * 1000 / D.canadaPop : null]; }) }
			], { tipfmt: function (v) { return rate(v); }, yfmt: function (v) { return d3.format('~g')(v); }, xfmt: function (v) { return Number.isInteger(v) ? String(v) : ''; } });
		});
	}

	function employerPage() {
		C.mount($('ptLmiaEmpYears'), function (host) {
			var t = C.theme(), rows = (D.years || []).map(function (r) { return [yearLabel(r[0]).replace(' (so far)', '*'), [r[1], r[2]]]; });
			stacked(host, rows, ['Approved', 'Refused'], [t.accent, t.neg]);
			legend($('ptLmiaEmpYearsKey'), ['Approved positions', 'Refused positions'], [t.accent, t.neg]);
		});
	}

	/* ── map page ──────────────────────────────────────────────────────── */
	function mapPage() {
		var state = { year: D.year || 0, stream: 'all', m: 'a', u: 'rate', rid: true, emp: true };
		var RID = null, YIDX = [0];
		var map = null, selected = null, breaks = [];
		var params = new URLSearchParams(location.search);

		function ridValue(r, s, m, yi) {
			var v = r.v[s];
			return v ? v[m === 'a' ? 0 : 1][yi] : 0;
		}
		function current(r) {
			var yi = YIDX.indexOf(state.year), n = ridValue(r, state.stream, state.m, yi);
			return state.u === 'rate' ? (r.pop ? n * 1000 / r.pop : 0) : n;
		}
		function empKey() {
			var y = state.year ? String(state.year) : '', s = state.stream === 'all' ? '' : state.stream;
			if (!y && !s) { return state.m; }
			if (!y) { return state.m + '_' + s; }
			return state.m + y + s;
		}

		/* KPI row and table follow the year, stream and decision. */
		function updateText() {
			var y = state.year, key = y ? String(y) : 'all', ca = (D.byPeriod.CA || {})[key] || [0, 0, 0, 0];
			var lab = yearLabel(y), q = function (s) { return document.querySelector('#ptLmiaKpis [data-k="' + s + '"]'); };
			if (q('lab-a')) {
				q('lab-a').textContent = 'Positions approved, ' + lab;
				q('lab-r').textContent = 'Positions refused, ' + lab;
				q('lab-e').textContent = 'Employers approved, ' + lab;
				q('lab-p').textContent = 'Per 1,000 residents, ' + lab;
				q('a').textContent = fmt(ca[0]); q('r').textContent = fmt(ca[1]); q('e').textContent = fmt(ca[2]);
				q('p').textContent = rate(D.canadaPop ? (D.inRidings[String(y)] || 0) * 1000 / D.canadaPop : null);
				q('a-sub').textContent = q('r-sub').textContent = 'Canada, all streams';
			}
			var what = (state.m === 'a' ? 'Approved' : 'Refused') + ' positions' + (state.u === 'rate' ? ' per 1,000 residents' : '');
			$('ptLmiaMapTitle').textContent = what + ' by riding, ' + lab + (state.stream !== 'all' ? ', ' + D.streams[state.stream].toLowerCase() : '');
			if (RID) { renderTable(); }
		}
		function renderTable() {
			var tb = $('ptLmiaRidings').tBodies[0], yi = YIDX.indexOf(state.year), s = state.stream;
			var rows = Object.keys(RID).map(function (f) {
				var r = RID[f], a = ridValue(r, s, 'a', yi);
				return [f, r, a, r.pop ? a * 1000 / r.pop : 0, ridValue(r, s, 'r', yi), s === 'all' ? r.e[yi] : null];
			});
			rows.sort(function (x, y) { return y[3] - x[3] || x[1].name.localeCompare(y[1].name); });
			tb.innerHTML = rows.map(function (x) {
				var r = x[1];
				return '<tr data-name="' + esc(r.name.toLowerCase()) + '" data-fed="' + x[0] + '"><td data-v="' + esc(r.name) + '"><a href="' + esc(D.base + 'riding/' + x[0] + '-' + r.slug + '/') + '">' + esc(r.name) + '</a></td>' +
					'<td class="mono">' + r.prov + '</td><td class="mono" data-v="' + x[2] + '">' + fmt(x[2]) + '</td><td class="mono" data-v="' + x[3] + '">' + rate(x[3]) + '</td>' +
					'<td class="mono" data-v="' + x[4] + '">' + fmt(x[4]) + '</td><td class="mono" data-v="' + (x[5] || 0) + '">' + (x[5] === null ? '-' : fmt(x[5])) + '</td></tr>';
			}).join('');
			$('ptLmiaTableTitle').textContent = 'Ridings, ' + yearLabel(state.year) + (s !== 'all' ? ', ' + D.streams[s].toLowerCase() : '');
			var f = document.querySelector('input[data-pt-filter="#ptLmiaRidings"]');
			if (f && f.value) { f.dispatchEvent(new Event('input')); }
			document.querySelectorAll('#ptLmiaRidings th').forEach(function (th) { th.removeAttribute('aria-sort'); });
		}
		$('ptLmiaCsv').addEventListener('click', function () {
			download('lmia-ridings-' + (state.year || 'all-years') + (state.stream !== 'all' ? '-' + state.stream : '') + '.csv', credit() + tableCsv($('ptLmiaRidings')));
		});

		/* Canada / province / outside Canada by period */
		function drawPeriods(host) {
			var t = C.theme(), area = $('ptLmiaArea').value, bp = D.byPeriod[area] || {};
			var rows = (D.periods || []).map(function (p) {
				var v = bp[p] || [0, 0];
				var lab = /Q\d$/.test(p) ? p.slice(2, 4) + ' ' + p.slice(4) : (p.length > 4 ? p.slice(2, 4) + ' H1' : p);
				return [lab, [v[0], v[1]]];
			});
			stacked(host, rows, ['Approved', 'Refused'], [t.accent, t.neg]);
			legend($('ptLmiaPeriodsKey'), ['Approved positions', 'Refused positions'], [t.accent, t.neg]);
		}
		C.mount($('ptLmiaPeriods'), drawPeriods);
		$('ptLmiaArea').addEventListener('change', function () { drawPeriods($('ptLmiaPeriods')); });

		/* ── the map ── */
		var wrap = $('ptLmiaMap');
		if (!window.maplibregl || !window.pmtiles || !window.basemaps || !D.tiles || !D.tiles.ridings) {
			wrap.innerHTML = '<p class="pt-cty-note" style="padding:12px">The map could not load. The table below has the same figures by riding.</p>';
			fetchRidings();
			return;
		}
		var protocol = new pmtiles.Protocol();
		maplibregl.addProtocol('pmtiles', protocol.tile);

		function colors() {
			// One hue (blue), light to dark on a light surface; on a dark surface the steps run dark to light.
			var lightSteps = ['#cde2fb', '#9ec5f4', '#6da7ec', '#3987e5', '#256abf', '#104281'];
			return light() ? lightSteps : lightSteps.slice().reverse();
		}
		function dotColor() { return state.m === 'a' ? (light() ? '#c2570c' : '#f59e3b') : (light() ? '#b4235a' : '#f472b6'); }

		function style() {
			var flavor = light() ? 'light' : 'dark';
			var base = basemaps.layers('protomaps', basemaps.namedFlavor(flavor), { lang: 'en' });
			var firstLabel = base.findIndex(function (l) { return l.type === 'symbol'; });
			var below = base.slice(0, firstLabel), above = base.slice(firstLabel);
			var ours = [
				{ id: 'rid-fill', type: 'fill', source: 'ridings', 'source-layer': 'ridings', layout: { visibility: state.rid ? 'visible' : 'none' },
					paint: { 'fill-color': fillExpr(), 'fill-opacity': ['case', ['boolean', ['feature-state', 'hover'], false], 0.85, 0.68] } },
				{ id: 'rid-line', type: 'line', source: 'ridings', 'source-layer': 'ridings',
					paint: { 'line-color': light() ? '#5b6472' : '#9aa4b2', 'line-width': ['interpolate', ['linear'], ['zoom'], 3, 0.3, 9, 1.2], 'line-opacity': 0.6 } },
				{ id: 'rid-sel', type: 'line', source: 'ridings', 'source-layer': 'ridings', filter: ['==', ['get', 'fed'], selected || -1],
					paint: { 'line-color': light() ? '#111' : '#fff', 'line-width': 2.5 } }
			];
			var dots = [
				{ id: 'emp', type: 'circle', source: 'employers', 'source-layer': 'employers', minzoom: 2, layout: { visibility: state.emp ? 'visible' : 'none' },
					filter: ['>', ['coalesce', ['get', empKey()], 0], 0], paint: dotPaint() }
			];
			return {
				version: 8,
				// Self-hosted copy of protomaps/basemaps-assets (tiles/basemap-assets/); the public copy only as a fallback.
				glyphs: (D.tiles.assets || 'https://protomaps.github.io/basemaps-assets/') + 'fonts/{fontstack}/{range}.pbf',
				sprite: (D.tiles.assets || 'https://protomaps.github.io/basemaps-assets/') + 'sprites/v4/' + flavor,
				sources: {
					protomaps: { type: 'vector', url: 'pmtiles://' + D.tiles.basemap, attribution: '<a href="https://protomaps.com">Protomaps</a> © <a href="https://openstreetmap.org/copyright">OpenStreetMap</a>' },
					ridings: { type: 'vector', url: 'pmtiles://' + D.tiles.ridings, promoteId: { ridings: 'fed' }, attribution: 'Elections Canada' },
					employers: { type: 'vector', url: 'pmtiles://' + D.tiles.employers, attribution: 'ESDC LMIA Employers Lists (OGL - Canada)' }
				},
				layers: below.concat(ours, above, dots)
			};
		}
		function fillExpr() {
			var c = colors(), e = ['step', ['coalesce', ['feature-state', 'v'], -1], 'rgba(0,0,0,0)', 0, c[0]];
			for (var i = 0; i < breaks.length; i++) { e.push(breaks[i], c[i + 1]); }
			return e;
		}
		function dotPaint() {
			var v = ['coalesce', ['get', empKey()], 0];
			return {
				'circle-color': dotColor(),
				'circle-opacity': 0.85,
				'circle-stroke-color': light() ? '#ffffff' : '#0d1117',
				'circle-stroke-width': 1,
				'circle-radius': ['interpolate', ['linear'], ['zoom'],
					3, ['min', 7, ['+', 1.5, ['*', 0.18, ['sqrt', v]]]],
					8, ['min', 14, ['+', 2.5, ['*', 0.4, ['sqrt', v]]]],
					13, ['min', 24, ['+', 4, ['*', 0.9, ['sqrt', v]]]]]
			};
		}
		/* Class breaks: quantiles of the non-zero values (5 breaks, 6 classes), rounded to read well. */
		function computeBreaks() {
			var vals = Object.keys(RID).map(function (f) { return current(RID[f]); }).filter(function (v) { return v > 0; }).sort(d3.ascending);
			if (!vals.length) { breaks = []; return; }
			var out = [];
			[0.2, 0.4, 0.6, 0.8, 0.95].forEach(function (q) {
				var v = d3.quantile(vals, q), p = Math.pow(10, Math.floor(Math.log10(v || 1)) - 1), r = Math.max(state.u === 'rate' ? 0.1 : 1, Math.round(v / p) * p);
				r = state.u === 'rate' ? Math.round(r * 10) / 10 : Math.round(r);
				if (!out.length || r > out[out.length - 1]) { out.push(r); }
			});
			breaks = out;
		}
		function legendHtml() {
			var c = colors(), u = state.u === 'rate' ? ' per 1,000' : '';
			var items = ['<span class="pt-lmia-lg"><i style="background:' + c[0] + '"></i>under ' + (breaks.length ? (state.u === 'rate' ? rate(breaks[0]) : fmt(breaks[0])) : '') + '</span>'];
			breaks.forEach(function (b, i) {
				items.push('<span class="pt-lmia-lg"><i style="background:' + c[i + 1] + '"></i>' + (state.u === 'rate' ? rate(b) : fmt(b)) + (i === breaks.length - 1 ? ' or more' : ' to ' + (state.u === 'rate' ? rate(breaks[i + 1]) : fmt(breaks[i + 1]))) + '</span>');
			});
			return '<div class="pt-lmia-lgt">Ridings: ' + (state.m === 'a' ? 'approved' : 'refused') + ' positions' + u + '</div>' + items.join('') +
				'<div class="pt-lmia-lgt" style="margin-top:6px"><i class="pt-lmia-dot" style="background:' + dotColor() + '"></i>Employer, sized by positions</div>';
		}
		function applyState() {
			if (!map || !RID) { return; }
			computeBreaks();
			Object.keys(RID).forEach(function (f) { map.setFeatureState({ source: 'ridings', sourceLayer: 'ridings', id: +f }, { v: current(RID[f]) }); });
			if (map.getLayer('rid-fill')) {
				map.setPaintProperty('rid-fill', 'fill-color', fillExpr());
				map.setLayoutProperty('rid-fill', 'visibility', state.rid ? 'visible' : 'none');
			}
			if (map.getLayer('emp')) {
				map.setFilter('emp', ['>', ['coalesce', ['get', empKey()], 0], 0]);
				var p = dotPaint();
				Object.keys(p).forEach(function (k) { map.setPaintProperty('emp', k, p[k]); });
				map.setLayoutProperty('emp', 'visibility', state.emp ? 'visible' : 'none');
			}
			$('ptLmiaLegend').innerHTML = legendHtml();
		}

		// The map library needs WebGL2. Without it (remote desktop sessions, hardware acceleration off, some older
		// graphics drivers) it fails silently and leaves an empty box, so say what happened instead.
		function noMap() {
			wrap.innerHTML = '<div class="pt-lmia-nomap" role="status"><strong>The map could not start in this browser.</strong>'
				+ '<p>It needs WebGL, which is turned off or not available here. This often happens over remote desktop, '
				+ 'or when the browser\'s hardware acceleration setting is off. Turning that setting on, or opening the page in '
				+ 'another browser or device, usually fixes it.</p><p>The riding table and charts below show the same numbers.</p></div>';
			fetchRidings();
		}
		var gl2 = false;
		try { gl2 = !!document.createElement('canvas').getContext('webgl2'); } catch (e) { gl2 = false; }
		if (!gl2) { noMap(); return; }
		var fit = window.innerWidth < 700 ? [[-128, 41.6], [-56, 62]] : [[-134, 41.6], [-53, 63]];
		try {
			map = new maplibregl.Map({ container: wrap, style: style(), bounds: fit, fitBoundsOptions: { padding: 12 }, maxBounds: [[-175, 30], [-30, 85]], attributionControl: { compact: true },
				cooperativeGestures: window.innerWidth < 700, dragRotate: false, pitchWithRotate: false });
		} catch (e) { noMap(); return; }
		map.touchZoomRotate.disableRotation();
		map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-left');
		map.on('load', function () { fetchRidings(); });
		map.on('error', function (e) { if (window.console) { console.warn('[lmia map]', e && e.error ? e.error.message : e); } });

		var hovered = null;
		map.on('mousemove', 'rid-fill', function (e) {
			if (!e.features.length) { return; }
			if (hovered !== null) { map.setFeatureState({ source: 'ridings', sourceLayer: 'ridings', id: hovered }, { hover: false }); }
			hovered = e.features[0].id;
			map.setFeatureState({ source: 'ridings', sourceLayer: 'ridings', id: hovered }, { hover: true });
		});
		map.on('mouseleave', 'rid-fill', function () {
			if (hovered !== null) { map.setFeatureState({ source: 'ridings', sourceLayer: 'ridings', id: hovered }, { hover: false }); }
			hovered = null;
		});
		map.on('mouseenter', 'emp', function () { map.getCanvas().style.cursor = 'pointer'; });
		map.on('mouseleave', 'emp', function () { map.getCanvas().style.cursor = ''; });

		map.on('click', function (e) {
			var pad = 6, box = [[e.point.x - pad, e.point.y - pad], [e.point.x + pad, e.point.y + pad]];
			var emps = state.emp && map.getLayer('emp') ? map.queryRenderedFeatures(box, { layers: ['emp'] }) : [];
			if (emps.length) { showEmployers(emps); return; }
			var rs = map.queryRenderedFeatures(e.point, { layers: ['rid-fill', 'rid-line'] });
			if (rs.length) { showRiding(String(rs[0].properties.fed)); }
		});

		function panel(html) {
			$('ptLmiaPanelBody').innerHTML = html;
			$('ptLmiaPanel').hidden = false;
		}
		document.querySelector('.pt-lmia-close').addEventListener('click', function () {
			$('ptLmiaPanel').hidden = true;
			selected = null;
			if (map.getLayer('rid-sel')) { map.setFilter('rid-sel', ['==', ['get', 'fed'], -1]); }
		});

		function showEmployers(feats) {
			var k = empKey(), seen = {}, list = [];
			feats.forEach(function (f) {
				var p = f.properties;
				if (seen[p.e]) { return; }
				seen[p.e] = 1;
				list.push(p);
			});
			list.sort(function (a, b) { return (b[k] || 0) - (a[k] || 0); });
			var lab = yearLabel(state.year) + (state.stream !== 'all' ? ', ' + D.streams[state.stream].toLowerCase() : '');
			var html = '<div class="pt-lmia-pt">' + (list.length === 1 ? 'Employer' : list.length + ' employers at this place') + '</div>' +
				list.slice(0, 25).map(function (p) {
					return '<div class="pt-lmia-emp"><a href="' + esc(D.base + 'employer/' + p.e + '/') + '">' + esc(p.n) + '</a>' +
						'<div class="pt-cty-sub">' + lab + ': ' + fmt(p['a' + k.slice(1)] || 0) + ' approved, ' + fmt(p['r' + k.slice(1)] || 0) + ' refused</div>' +
						'<div class="pt-cty-sub">All years: ' + fmt(p.a || 0) + ' approved, ' + fmt(p.r || 0) + ' refused</div>' +
						(p.q === 'f' ? '<div class="pt-cty-sub">Placed at the centre of its postal area</div>' : '') + '</div>';
				}).join('') + (list.length > 25 ? '<p class="pt-cty-note">Zoom in to see the others.</p>' : '');
			panel(html);
		}

		var ridCache = {};
		function showRiding(fed) {
			selected = +fed;
			if (map.getLayer('rid-sel')) { map.setFilter('rid-sel', ['==', ['get', 'fed'], selected]); }
			var r = RID && RID[fed];
			if (!r) { return; }
			var yi = YIDX.indexOf(state.year), s = state.stream, a = ridValue(r, s, 'a', yi), x = ridValue(r, s, 'r', yi);
			var caA = s === 'all' ? (D.inRidings[String(state.year)] || 0) : null;
			var url = D.base + 'riding/' + fed + '-' + r.slug + '/';
			var head = '<div class="pt-lmia-pt">' + esc(r.prov) + ' · riding ' + fed + '</div><h4 class="pt-lmia-ph"><a href="' + esc(url) + '">' + esc(r.name) + '</a></h4>' +
				'<div class="pt-cty-sub">' + esc(yearLabel(state.year)) + (s !== 'all' ? ', ' + esc(D.streams[s].toLowerCase()) : '') + '</div>' +
				'<table class="pt-cty-table compact pt-lmia-pk"><tbody>' +
				'<tr><td>Approved positions</td><td class="mono">' + fmt(a) + '</td></tr>' +
				'<tr><td>Per 1,000 residents</td><td class="mono">' + rate(r.pop ? a * 1000 / r.pop : null) + (caA !== null ? ' <span class="pt-cty-sub">(Canada ' + rate(caA * 1000 / D.canadaPop) + ')</span>' : '') + '</td></tr>' +
				'<tr><td>Refused positions</td><td class="mono">' + fmt(x) + '</td></tr>' +
				(s === 'all' ? '<tr><td>Employers approved</td><td class="mono">' + fmt(r.e[yi]) + '</td></tr>' : '') +
				'<tr><td>Population (2021)</td><td class="mono">' + fmt(r.pop) + '</td></tr></tbody></table>';
			panel(head + '<div id="ptLmiaRidTop" class="pt-cty-note">Loading the main employers…</div><p class="pt-cty-note"><a href="' + esc(url) + '">Full riding page</a></p>');
			var done = function (p) {
				var el = $('ptLmiaRidTop');
				if (!el || selected !== +fed) { return; }
				var list = (p.top_employers || []).slice(0, 8);
				el.innerHTML = list.length ? '<div class="pt-lmia-pt" style="margin-top:8px">Most approved positions, all years</div>' + list.map(function (e) {
					return '<div class="pt-lmia-row"><a href="' + esc(D.base + 'employer/' + e[0] + '-' + (e[5] || '') + '/') + '">' + esc(e[1]) + '</a><span class="mono">' + fmt(e[3]) + '</span></div>';
				}).join('') : '';
			};
			if (ridCache[fed]) { done(ridCache[fed]); return; }
			fetch(D.rest + 'riding/' + fed).then(function (res) { return res.ok ? res.json() : {}; }).then(function (p) { ridCache[fed] = p; done(p); })
				.catch(function () { var el = $('ptLmiaRidTop'); if (el) { el.textContent = ''; } });
		}

		function fetchRidings() {
			fetch(D.rest + 'ridings').then(function (r) { return r.json(); }).then(function (j) {
				RID = (j.ridings && j.ridings.ridings) || j.ridings;
				YIDX = (j.ridings && j.ridings.years) || [0].concat(D.years);
				applyState();
				updateText();
				var want = params.get('riding');
				if (want && RID[want] && map) {
					showRiding(want);
				}
			}).catch(function () { $('ptLmiaLegend').textContent = 'The riding figures could not load.'; });
		}

		var builtLight = light();
		document.addEventListener('pt:theme', function () {
			if (light() === builtLight) { return; }
			builtLight = light();
			map.setStyle(style());
			map.once('styledata', function () { setTimeout(applyState, 50); });
		});

		/* controls */
		$('ptLmiaYear').addEventListener('change', function () { state.year = +this.value; applyState(); updateText(); if (selected) { showRiding(String(selected)); } });
		$('ptLmiaStream').addEventListener('change', function () { state.stream = this.value; applyState(); updateText(); if (selected) { showRiding(String(selected)); } });
		function toggles(attr, key) {
			document.querySelectorAll('[' + attr + ']').forEach(function (b) {
				b.addEventListener('click', function () {
					state[key] = b.getAttribute(attr);
					document.querySelectorAll('[' + attr + ']').forEach(function (o) { var on = o === b; o.classList.toggle('on', on); o.setAttribute('aria-pressed', on ? 'true' : 'false'); });
					applyState(); updateText();
				});
			});
		}
		toggles('data-pt-lmia-m', 'm');
		toggles('data-pt-lmia-u', 'u');
		$('ptLmiaShowRid').addEventListener('change', function () { state.rid = this.checked; applyState(); });
		$('ptLmiaShowEmp').addEventListener('change', function () { state.emp = this.checked; applyState(); });

		/* employer search */
		var q = $('ptLmiaQ'), hits = $('ptLmiaHits'), timer = null, seq = 0;
		q.addEventListener('input', function () {
			clearTimeout(timer);
			var v = q.value.trim();
			if (v.length < 2) { hits.hidden = true; hits.innerHTML = ''; return; }
			timer = setTimeout(function () {
				var my = ++seq;
				fetch(D.rest + 'search?q=' + encodeURIComponent(v)).then(function (r) { return r.json(); }).then(function (j) {
					if (my !== seq) { return; }
					var list = j.results || [];
					hits.innerHTML = list.length ? list.map(function (h) {
						return '<li role="option"><a href="' + esc(h.url) + '"><span>' + esc(h.name) + '</span><span class="pt-cty-sub">' + esc(h.prov) + ' · ' + fmt(h.approved) + ' approved' + (h.refused ? ', ' + fmt(h.refused) + ' refused' : '') + '</span></a></li>';
					}).join('') : '<li class="pt-cty-sub" style="padding:6px 8px">No employer found with that name.</li>';
					hits.hidden = false;
				}).catch(function () { hits.innerHTML = '<li class="pt-cty-sub" style="padding:6px 8px">Search is unavailable right now.</li>'; hits.hidden = false; });
			}, 250);
		});
		q.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') { hits.hidden = true; }
			if (e.key === 'Enter') { var a = hits.querySelector('a'); if (a) { e.preventDefault(); location.href = a.href; } }
		});
		document.addEventListener('click', function (e) { if (!e.target.closest('.pt-lmia-search')) { hits.hidden = true; } });

		var y0 = parseInt(params.get('year'), 10);
		if (!isNaN(y0) && (y0 === 0 || D.years.indexOf(y0) !== -1)) { state.year = y0; $('ptLmiaYear').value = String(y0); }
	}

	function boot() {
		if (!C || !window.d3) { return; }
		if (D.page === 'map') { mapPage(); }
		if (D.page === 'riding') { ridingPage(); }
		if (D.page === 'employer') { employerPage(); }
	}
	if (document.readyState === 'complete') { boot(); } else { window.addEventListener('load', boot); }
})();
