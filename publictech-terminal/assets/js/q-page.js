/**
 * Permanent shareable query page (/q/{code}/) behaviour:
 * - Renders embedded charts with PT.billboard.render
 * - Re-runs the query against current data and toggles back to the shared snapshot
 * - Owner controls: unshare, search-engine indexable toggle
 * - Staff control: remove with moderation reason
 * - Copy link button with accessible status message
 */
(function () {
	'use strict';

	var dataNode = document.getElementById('q-data');
	if (!dataNode) return;

	var payload;
	try {
		payload = JSON.parse(dataNode.textContent || '{}');
	} catch (e) {
		return;
	}
	if (!payload || !payload.code) return;

	var NO_SUM = /(avg|average|mean|median|rate|pct|percent|share|ratio|per_|_per|min_|max_|^min|^max|year|fiscal|quarter|month|date|_id$|^id$|rank|number_code|code$|riding_number|postal)/i;
	var PLAIN = /year|fiscal|quarter|_id$|^id$|code|postal|riding_number/i;
	var MONEY = /(^|_)(cad|usd|dollars?|amount|amt|value|spend|spent|spending|cost|costs|disbursed|disbursement|funding|budget|price|revenue|salary|wage|wages|grants?|contributions?|aid|oda|expenses?|expenditures?|paid|payments?)(_|$)/i;
	var COUNT = /(^|_)(count|n|num|number|projects|rows|votes|bills|positions|lmias|employers|agreements|recipients|claims|people|persons|admissions|permits|mps|members|speeches|statements|records)(_|$)/i;
	var SAFE_LINK = /^https:\/\/(hansard\.govdata\.ca|www\.govdata\.ca)\//;

	var snapshot = {
		fields: Array.isArray(payload.fields) ? payload.fields : [],
		rows: normaliseRows(payload.fields, payload.rows),
		rowCount: Number(payload.row_count || 0)
	};
	var charts = Array.isArray(payload.charts) ? payload.charts : [];

	function isNumString(v) {
		return v != null && v !== '' && /^-?\d+(\.\d+)?$/.test(String(v).trim());
	}

	function normaliseRows(fields, rows) {
		if (!Array.isArray(rows)) return [];
		var fs = Array.isArray(fields) ? fields : [];
		return rows.map(function (r) {
			if (Array.isArray(r) && fs.length) {
				var o = {};
				fs.forEach(function (f, i) { o[f] = r[i]; });
				return o;
			}
			return r && typeof r === 'object' ? r : {};
		});
	}

	function columnKinds(fields, rows) {
		var k = {};
		fields.forEach(function (f) {
			var vals = [];
			for (var i = 0; i < rows.length; i++) {
				var v = rows[i][f];
				if (v != null && v !== '') vals.push(v);
			}
			var numeric = vals.length > 0 && vals.every(isNumString);
			if (!numeric) {
				k[f] = 'text';
				return;
			}
			if (NO_SUM.test(f)) {
				k[f] = PLAIN.test(f) ? 'plain' : 'number';
				return;
			}
			if (MONEY.test(f)) {
				k[f] = 'money';
				return;
			}
			k[f] = COUNT.test(f) && vals.every(function (v) { return /^-?\d+$/.test(String(v).trim()); }) ? 'count' : 'number';
		});
		return k;
	}

	function isNumericKind(kind) {
		return kind === 'money' || kind === 'count' || kind === 'number';
	}

	function formatValue(v, kind) {
		if (v == null || v === '') return null;
		var n = Number(v);
		if (kind === 'money') {
			return (n < 0 ? '-$' : '$') + Math.abs(n).toLocaleString('en-CA', {
				maximumFractionDigits: Math.abs(n) >= 1000 ? 0 : 2,
				minimumFractionDigits: 0
			});
		}
		if (kind === 'count') {
			return n.toLocaleString('en-CA');
		}
		if (kind === 'number') {
			return n.toLocaleString('en-CA', { maximumFractionDigits: 4 });
		}
		return String(v);
	}

	/* Convert numeric string values to JS numbers so Billboard picks up value series,
	 * while preserving category or timeseries X columns as strings. */
	function rowsForChart(spec, rows) {
		if (!Array.isArray(rows) || !rows.length) return [];
		var sample = rows[0] || {};
		var keys = Object.keys(sample);
		var xType = spec && spec.axis && spec.axis.x ? spec.axis.x.type : 'category';
		var keepAsString = {};
		if (xType === 'category' || xType === 'timeseries') {
			var firstStr = keys.find(function (k) { return typeof sample[k] !== 'number' && !isNumString(sample[k]); });
			keepAsString[firstStr || keys[0]] = true;
		}
		var numericCols = {};
		keys.forEach(function (k) {
			if (keepAsString[k]) return;
			var hasVal = false;
			var allNum = true;
			for (var i = 0; i < rows.length; i++) {
				var v = rows[i][k];
				if (v == null || v === '') continue;
				hasVal = true;
				if (typeof v !== 'number' && !isNumString(v)) {
					allNum = false;
					break;
				}
			}
			if (hasVal && allNum) numericCols[k] = true;
		});
		return rows.map(function (r) {
			var out = {};
			keys.forEach(function (k) {
				var v = r[k];
				if (numericCols[k] && v != null && v !== '' && typeof v !== 'number') {
					out[k] = Number(v);
				} else {
					out[k] = v;
				}
			});
			return out;
		});
	}

	function renderCharts(rows) {
		if (!charts.length) return;
		if (!window.PT || !window.PT.billboard || typeof window.PT.billboard.render !== 'function') return;
		var nodes = document.querySelectorAll('[data-q-chart-index]');
		Array.prototype.forEach.call(nodes, function (el) {
			var idx = parseInt(el.getAttribute('data-q-chart-index'), 10);
			var item = charts[idx];
			if (!item) return;
			var spec = (item && typeof item === 'object' && item.spec && !item.data) ? item.spec : item;
			window.PT.billboard.render(el, spec, rowsForChart(spec, rows));
		});
	}

	function renderTable(fields, rows, rowCount) {
		var table = document.getElementById('q-table');
		if (!table) return;
		var fs = (Array.isArray(fields) && fields.length) ? fields : (rows[0] ? Object.keys(rows[0]) : []);
		var kinds = columnKinds(fs, rows);
		var thBase = 'padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2);font-weight:normal;white-space:nowrap';
		var tdBase = 'padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);vertical-align:top';

		var thead = table.querySelector('thead');
		if (!thead) {
			thead = document.createElement('thead');
			table.appendChild(thead);
		}
		thead.textContent = '';
		var htr = document.createElement('tr');
		fs.forEach(function (f) {
			var th = document.createElement('th');
			var align = isNumericKind(kinds[f]) ? ';text-align:right;font-variant-numeric:tabular-nums' : ';text-align:left';
			th.style.cssText = thBase + align;
			th.textContent = f;
			htr.appendChild(th);
		});
		thead.appendChild(htr);

		var tbody = table.querySelector('tbody');
		if (!tbody) {
			tbody = document.createElement('tbody');
			table.appendChild(tbody);
		}
		tbody.textContent = '';

		rows.forEach(function (r) {
			var tr = document.createElement('tr');
			fs.forEach(function (f) {
				var td = document.createElement('td');
				var kind = kinds[f] || 'text';
				var align = isNumericKind(kind) ? ';text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap' : ';text-align:left';
				td.style.cssText = tdBase + align;
				var raw = r[f];
				if (raw == null || raw === '') {
					var empty = document.createElement('span');
					empty.className = 'dim';
					empty.textContent = '-';
					td.appendChild(empty);
				} else if (isNumericKind(kind)) {
					td.textContent = formatValue(raw, kind);
				} else {
					var s = String(raw);
					if (SAFE_LINK.test(s)) {
						var a = document.createElement('a');
						a.href = s;
						a.style.color = 'var(--accent)';
						a.textContent = s.replace(/^https:\/\//, '');
						td.appendChild(a);
					} else {
						td.textContent = s.length > 300 ? s.slice(0, 300) + '...' : s;
					}
				}
				tr.appendChild(td);
			});
			tbody.appendChild(tr);
		});

		var emptyNote = document.getElementById('q-empty-note');
		if (emptyNote) emptyNote.hidden = rows.length > 0;

		var meta = document.getElementById('q-row-meta');
		if (meta) {
			var count = typeof rowCount === 'number' ? rowCount : rows.length;
			meta.textContent = count.toLocaleString('en-CA') + (count === 1 ? ' ROW' : ' ROWS');
		}
	}

	function post(path, body) {
		var cfg = window.PT_Q || {};
		var base = String(cfg.rest || payload.rest || '/wp-json/publictech/v1').replace(/\/+$/, '');
		var headers = { 'Content-Type': 'application/json' };
		if (cfg.nonce) headers['X-WP-Nonce'] = cfg.nonce;
		return fetch(base + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers,
			body: JSON.stringify(body || {})
		}).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) {
				if (!r.ok) {
					throw new Error((d && d.message) || 'Request failed.');
				}
				return d;
			});
		});
	}

	function formatLocalTime(iso) {
		var dt = iso ? new Date(iso) : new Date();
		if (isNaN(dt.getTime())) dt = new Date();
		try {
			return dt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
		} catch (e) {
			return dt.toTimeString().slice(0, 5);
		}
	}

	function copyText(text, onDone) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(onDone, function () {
				fallbackCopy(text, onDone);
			});
		} else {
			fallbackCopy(text, onDone);
		}
	}

	function fallbackCopy(text, onDone) {
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.setAttribute('readonly', '');
		ta.style.cssText = 'position:fixed;left:-9999px;top:0';
		document.body.appendChild(ta);
		ta.select();
		var ok = false;
		try {
			ok = document.execCommand('copy');
		} catch (e) {
			ok = false;
		}
		ta.remove();
		if (ok) onDone();
		else window.prompt('Copy this link:', text);
	}

	function init() {
		renderCharts(snapshot.rows);

		var codePath = '/q/' + encodeURIComponent(payload.code);

		// Copy link
		var copyBtn = document.getElementById('q-copy-link');
		var copyStatus = document.getElementById('q-copy-status');
		if (copyBtn) {
			copyBtn.addEventListener('click', function () {
				var url = copyBtn.getAttribute('data-url') || payload.url || window.location.href;
				copyText(url, function () {
					if (copyStatus) copyStatus.textContent = 'Link copied.';
				});
			});
		}

		// Rerun with current data
		var rerunBtn = document.getElementById('q-rerun');
		var rerunStatus = document.getElementById('q-rerun-status');
		var banner = document.getElementById('q-rerun-banner');
		var bannerText = document.getElementById('q-rerun-banner-text');
		var showSnapBtn = document.getElementById('q-show-snapshot');

		if (rerunBtn) {
			rerunBtn.addEventListener('click', function () {
				rerunBtn.disabled = true;
				if (rerunStatus) rerunStatus.textContent = 'Running query with current data...';
				post(codePath + '/rerun', {}).then(function (d) {
					var newFields = Array.isArray(d.fields) && d.fields.length ? d.fields : snapshot.fields;
					var newRows = normaliseRows(newFields, d.rows);
					renderTable(newFields, newRows, newRows.length);
					renderCharts(newRows);
					if (bannerText) {
						bannerText.textContent = 'Current data, run ' + formatLocalTime(d.ran_at) + '. The shared snapshot is unchanged.';
					}
					if (banner) { banner.hidden = false; banner.style.display = 'flex'; }
					if (rerunStatus) rerunStatus.textContent = '';
				}).catch(function (err) {
					if (rerunStatus) rerunStatus.textContent = (err && err.message) || 'Could not run the query again.';
				}).then(function () {
					rerunBtn.disabled = false;
				});
			});
		}

		if (showSnapBtn) {
			showSnapBtn.addEventListener('click', function () {
				renderTable(snapshot.fields, snapshot.rows, snapshot.rowCount);
				renderCharts(snapshot.rows);
				if (banner) { banner.hidden = true; banner.style.display = ''; }
				if (rerunStatus) rerunStatus.textContent = '';
			});
		}

		var actionStatus = document.getElementById('q-action-status');

		// Owner: search-engine indexable toggle
		var indexableCb = document.getElementById('q-indexable');
		if (indexableCb) {
			indexableCb.addEventListener('change', function () {
				var next = !!indexableCb.checked;
				indexableCb.disabled = true;
				if (actionStatus) actionStatus.textContent = 'Saving...';
				post(codePath + '/indexable', { indexable: next }).then(function () {
					if (actionStatus) {
						actionStatus.textContent = next
							? 'Search engines can list this page.'
							: 'Search engines will not list this page.';
					}
				}).catch(function (err) {
					indexableCb.checked = !next;
					if (actionStatus) actionStatus.textContent = (err && err.message) || 'Could not update listing setting.';
				}).then(function () {
					indexableCb.disabled = false;
				});
			});
		}

		// Owner: unshare
		var unshareBtn = document.getElementById('q-unshare');
		if (unshareBtn) {
			unshareBtn.addEventListener('click', function () {
				if (!window.confirm('Remove this shared page? Visitors will see a message that you removed it.')) {
					return;
				}
				unshareBtn.disabled = true;
				if (actionStatus) actionStatus.textContent = 'Removing shared page...';
				post(codePath + '/unshare', {}).then(function () {
					window.location.reload();
				}).catch(function (err) {
					unshareBtn.disabled = false;
					if (actionStatus) actionStatus.textContent = (err && err.message) || 'Could not unshare this page.';
				});
			});
		}

		// Staff: remove with reason
		var removeBtn = document.getElementById('q-remove');
		if (removeBtn) {
			removeBtn.addEventListener('click', function () {
				var reason = window.prompt('Reason for removing this page:');
				if (reason === null) return;
				reason = String(reason).trim();
				if (!reason) {
					if (actionStatus) actionStatus.textContent = 'A reason is required to remove this page.';
					return;
				}
				removeBtn.disabled = true;
				if (actionStatus) actionStatus.textContent = 'Removing page...';
				post(codePath + '/remove', { reason: reason }).then(function () {
					window.location.reload();
				}).catch(function (err) {
					removeBtn.disabled = false;
					if (actionStatus) actionStatus.textContent = (err && err.message) || 'Could not remove this page.';
				});
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
