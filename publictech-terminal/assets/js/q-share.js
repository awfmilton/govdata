/**
 * Share-as-a-permanent-page dialog for signed-in users.
 *
 * Delegated click listener on [data-pt-q-share] buttons. Reads source data from
 * data-* attributes or a JSON data-pt-q-payload attribute, lets the user choose
 * search-engine indexing, confirms their public display name on first share,
 * and shows the resulting /q/ link with copy and social share buttons.
 */
(function () {
	'use strict';

	var activeDialog = null;

	function el(tag, props, text) {
		var node = document.createElement(tag);
		if (props) {
			Object.keys(props).forEach(function (k) {
				if (k === 'className') node.className = props[k];
				else if (k === 'cssText') node.style.cssText = props[k];
				else node.setAttribute(k, props[k]);
			});
		}
		if (text != null) node.textContent = String(text);
		return node;
	}

	function payloadFrom(btn) {
		var data = {};
		var raw = btn.getAttribute('data-pt-q-payload');
		if (raw) {
			try {
				var parsed = JSON.parse(raw);
				if (parsed && typeof parsed === 'object') data = parsed;
			} catch (e) {}
		}
		var src = btn.getAttribute('data-source');
		if (src) data.source = src;
		var qid = btn.getAttribute('data-query-id');
		if (qid != null && qid !== '') data.query_id = qid;
		var q = btn.getAttribute('data-question');
		if (q != null && data.question == null) data.question = q;
		var tbl = btn.getAttribute('data-table');
		if (tbl != null && data.table == null) data.table = tbl;
		var cid = btn.getAttribute('data-chart-id');
		if (cid != null && cid !== '') data.chart_id = Number(cid) || cid;
		var schema = btn.getAttribute('data-schema');
		if (schema != null && data.schema == null) data.schema = schema;
		var order = btn.getAttribute('data-order');
		if (order != null && data.order == null) data.order = order;
		var lim = btn.getAttribute('data-limit');
		if (lim != null && lim !== '' && data.limit == null) data.limit = Number(lim) || lim;
		return data;
	}

	function post(path, body) {
		var cfg = window.PT_Q || {};
		var base = String(cfg.rest || '/wp-json/publictech/v1').replace(/\/+$/, '');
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
					var err = new Error((d && d.message) || 'Could not complete the request.');
					err.status = r.status;
					err.data = d;
					throw err;
				}
				return d;
			});
		});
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

	function socialTargets(url, title) {
		var eu = encodeURIComponent(url);
		var et = encodeURIComponent(title);
		return [
			{ label: 'X', href: 'https://twitter.com/intent/tweet?url=' + eu + '&text=' + et, external: true },
			{ label: 'Facebook', href: 'https://www.facebook.com/sharer/sharer.php?u=' + eu, external: true },
			{ label: 'LinkedIn', href: 'https://www.linkedin.com/sharing/share-offsite/?url=' + eu, external: true },
			{ label: 'Bluesky', href: 'https://bsky.app/intent/compose?text=' + encodeURIComponent(title + ' ' + url), external: true },
			{ label: 'Reddit', href: 'https://www.reddit.com/submit?url=' + eu + '&title=' + et, external: true },
			{ label: 'Email', href: 'mailto:?subject=' + et + '&body=' + encodeURIComponent(title + '\n\n' + url), external: false }
		];
	}

	function closeDialog() {
		if (!activeDialog) return;
		var d = activeDialog;
		activeDialog = null;
		document.removeEventListener('keydown', d.onKey);
		d.wrap.remove();
		if (d.trigger && d.trigger.isConnected) {
			d.trigger.focus();
		}
	}

	function openDialog(triggerBtn, sourcePayload) {
		closeDialog();

		var indexable = true;

		var wrap = el('div', {
			id: 'pt-q-share-dialog',
			role: 'dialog',
			'aria-modal': 'true',
			'aria-labelledby': 'pt-q-share-title',
			cssText: 'position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.55);display:flex;align-items:center;justify-content:center;padding:12px;box-sizing:border-box;overflow-y:auto'
		});

		var card = el('div', {
			cssText: 'background:var(--bg-1,#fff);color:var(--ink-0,#111);border:1px solid var(--accent,#00a0d2);box-shadow:0 10px 40px rgba(0,0,0,.4);max-width:460px;width:100%;box-sizing:border-box;padding:18px;max-height:calc(100vh - 24px);overflow-y:auto'
		});

		var head = el('div', {
			cssText: 'display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin:0 0 12px'
		});
		var titleWrap = el('div', null);
		var kicker = el('div', {
			className: 'mono uc',
			cssText: 'font-size:10px;letter-spacing:.18em;color:var(--accent,#00a0d2);margin:0 0 4px'
		}, 'Permanent page');
		var heading = el('h3', {
			id: 'pt-q-share-title',
			cssText: 'margin:0;font-size:16px;line-height:1.3'
		}, 'Share these results');
		titleWrap.appendChild(kicker);
		titleWrap.appendChild(heading);

		var closeBtn = el('button', {
			type: 'button',
			className: 'btn ghost',
			'aria-label': 'Close',
			cssText: 'padding:4px 10px;line-height:1;font-size:16px;flex-shrink:0'
		}, '×');
		closeBtn.addEventListener('click', closeDialog);
		head.appendChild(titleWrap);
		head.appendChild(closeBtn);

		var body = el('div', null);
		card.appendChild(head);
		card.appendChild(body);
		wrap.appendChild(card);

		var onKey = function (e) {
			if (e.key === 'Escape') {
				e.preventDefault();
				closeDialog();
			}
		};
		wrap.addEventListener('click', function (e) {
			if (e.target === wrap) closeDialog();
		});
		document.addEventListener('keydown', onKey);
		document.body.appendChild(wrap);
		activeDialog = { wrap: wrap, trigger: triggerBtn, onKey: onKey };

		function submitShare(statusEl, submitBtn) {
			if (submitBtn) submitBtn.disabled = true;
			if (statusEl) {
				statusEl.style.color = 'var(--ink-2)';
				statusEl.textContent = 'Creating permanent page...';
			}
			var req = {};
			Object.keys(sourcePayload).forEach(function (k) { req[k] = sourcePayload[k]; });
			req.indexable = indexable;

			post('/q', req).then(function (d) {
				if (d && d.needs_consent) {
					showConsentStep(d.display_name || '');
					return;
				}
				if (d && d.url) {
					showResultStep(d);
					return;
				}
				if (submitBtn) submitBtn.disabled = false;
				if (statusEl) {
					statusEl.style.color = 'var(--neg,var(--warn))';
					statusEl.textContent = 'Could not create the shared page.';
				}
			}).catch(function (err) {
				if (err && err.data && err.data.needs_consent) {
					showConsentStep(err.data.display_name || '');
					return;
				}
				if (submitBtn) submitBtn.disabled = false;
				if (statusEl) {
					statusEl.style.color = 'var(--neg,var(--warn))';
					statusEl.textContent = (err && err.message) || 'Could not create the shared page.';
				}
			});
		}

		function showStartStep() {
			body.textContent = '';
			heading.textContent = 'Share these results';

			var intro = el('p', {
				cssText: 'margin:0 0 12px;font-size:13px;line-height:1.5;color:var(--ink-1)'
			}, 'Creates a permanent page with this query and its snapshot of results so anyone with the link can view them.');

			var label = el('label', {
				cssText: 'display:flex;align-items:center;gap:8px;margin:0 0 14px;font-size:13px;cursor:pointer'
			});
			var cb = el('input', { type: 'checkbox' });
			cb.checked = indexable;
			cb.addEventListener('change', function () { indexable = !!cb.checked; });
			label.appendChild(cb);
			label.appendChild(el('span', null, 'Let search engines list this page'));

			var status = el('div', {
				role: 'status',
				'aria-live': 'polite',
				cssText: 'font-size:12px;min-height:18px;margin:0 0 12px;color:var(--ink-2)'
			});

			var actions = el('div', {
				cssText: 'display:flex;gap:8px;flex-wrap:wrap'
			});
			var goBtn = el('button', { type: 'button', className: 'btn btn-primary' }, 'Create shareable page');
			var cancelBtn = el('button', { type: 'button', className: 'btn ghost' }, 'Cancel');
			cancelBtn.addEventListener('click', closeDialog);
			goBtn.addEventListener('click', function () {
				submitShare(status, goBtn);
			});

			actions.appendChild(goBtn);
			actions.appendChild(cancelBtn);

			body.appendChild(intro);
			body.appendChild(label);
			body.appendChild(status);
			body.appendChild(actions);
			goBtn.focus();
		}

		function showConsentStep(currentName) {
			body.textContent = '';
			heading.textContent = 'Choose your public name';

			var preview = el('p', {
				cssText: 'margin:0 0 10px;font-size:14px;line-height:1.5'
			}, 'Your page will say: Shared by ' + (currentName || 'your name') + '.');

			var fieldLabel = el('label', {
				for: 'pt-q-display-name',
				cssText: 'display:block;font-size:12px;margin:0 0 4px;color:var(--ink-2)'
			}, 'Name shown on shared pages');

			var input = el('input', {
				id: 'pt-q-display-name',
				type: 'text',
				maxlength: '60',
				autocomplete: 'name',
				cssText: 'width:100%;box-sizing:border-box;padding:8px 10px;margin:0 0 6px;background:var(--bg-3,var(--bg-2,#f5f5f5));border:1px solid var(--line-2,var(--ink-3,#999));color:var(--ink-0,#111);font-size:14px'
			});
			input.value = currentName || '';

			input.addEventListener('input', function () {
				var v = input.value.trim();
				preview.textContent = 'Your page will say: Shared by ' + (v || 'your name') + '.';
			});

			var help = el('p', {
				cssText: 'margin:0 0 12px;font-size:11px;line-height:1.5;color:var(--ink-2)'
			}, 'Use 2 to 60 characters. Do not use your login name, email address, or a web link.');

			var status = el('div', {
				role: 'status',
				'aria-live': 'polite',
				cssText: 'font-size:12px;min-height:18px;margin:0 0 12px;color:var(--ink-2)'
			});

			var actions = el('div', {
				cssText: 'display:flex;gap:8px;flex-wrap:wrap'
			});
			var useBtn = el('button', { type: 'button', className: 'btn btn-primary' }, 'Use this name');
			var cancelBtn = el('button', { type: 'button', className: 'btn ghost' }, 'Cancel');
			cancelBtn.addEventListener('click', closeDialog);

			function confirmName() {
				var name = input.value.trim();
				if (!name) {
					status.style.color = 'var(--neg,var(--warn))';
					status.textContent = 'Enter a display name to continue.';
					input.focus();
					return;
				}
				useBtn.disabled = true;
				status.style.color = 'var(--ink-2)';
				status.textContent = 'Saving name...';
				post('/q/consent', { display_name: name }).then(function () {
					submitShare(status, useBtn);
				}).catch(function (err) {
					useBtn.disabled = false;
					status.style.color = 'var(--neg,var(--warn))';
					status.textContent = (err && err.message) || 'Could not save that name.';
					input.focus();
				});
			}

			useBtn.addEventListener('click', confirmName);
			input.addEventListener('keydown', function (e) {
				if (e.key === 'Enter') {
					e.preventDefault();
					confirmName();
				}
			});

			actions.appendChild(useBtn);
			actions.appendChild(cancelBtn);

			body.appendChild(preview);
			body.appendChild(fieldLabel);
			body.appendChild(input);
			body.appendChild(help);
			body.appendChild(status);
			body.appendChild(actions);
			input.focus();
			input.select();
		}

		function showResultStep(d) {
			body.textContent = '';
			heading.textContent = 'Your page is ready';

			var pageUrl = String(d.url || '');
			var pageTitle = String(d.title || 'Shared query on govdata.ca');

			var urlInput = el('input', {
				type: 'text',
				readonly: 'readonly',
				'aria-label': 'Permanent page link',
				cssText: 'width:100%;box-sizing:border-box;padding:8px 10px;margin:0 0 10px;background:var(--bg-3,var(--bg-2,#f5f5f5));border:1px solid var(--line-2,var(--ink-3,#999));color:var(--ink-0,#111);font-size:12px;font-family:monospace'
			});
			urlInput.value = pageUrl;

			var primaryRow = el('div', {
				cssText: 'display:flex;gap:8px;flex-wrap:wrap;margin:0 0 10px'
			});
			var copyBtn = el('button', { type: 'button', className: 'btn btn-primary' }, 'Copy link');
			var openLink = el('a', {
				className: 'btn',
				href: pageUrl,
				target: '_blank',
				rel: 'noopener noreferrer'
			}, 'Open page');

			var status = el('div', {
				role: 'status',
				'aria-live': 'polite',
				cssText: 'font-size:12px;min-height:18px;margin:0 0 10px;color:var(--ink-2)'
			});

			copyBtn.addEventListener('click', function () {
				copyText(pageUrl, function () {
					status.textContent = 'Link copied.';
				});
			});

			primaryRow.appendChild(copyBtn);
			primaryRow.appendChild(openLink);

			var socialLabel = el('div', {
				cssText: 'font-size:12px;color:var(--ink-2);margin:0 0 6px'
			}, 'Share on:');

			var socialRow = el('div', {
				cssText: 'display:flex;gap:6px;flex-wrap:wrap;margin:0 0 14px'
			});
			socialTargets(pageUrl, pageTitle).forEach(function (t) {
				var attrs = { className: 'btn ghost', href: t.href };
				if (t.external) {
					attrs.target = '_blank';
					attrs.rel = 'noopener noreferrer';
				}
				socialRow.appendChild(el('a', attrs, t.label));
			});

			var footerRow = el('div', { cssText: 'display:flex;justify-content:flex-end' });
			var doneBtn = el('button', { type: 'button', className: 'btn ghost' }, 'Close');
			doneBtn.addEventListener('click', closeDialog);
			footerRow.appendChild(doneBtn);

			body.appendChild(urlInput);
			body.appendChild(primaryRow);
			body.appendChild(status);
			body.appendChild(socialLabel);
			body.appendChild(socialRow);
			body.appendChild(footerRow);
			copyBtn.focus();
		}

		showStartStep();
	}

	document.addEventListener('click', function (e) {
		var target = e.target;
		var btn = target && target.closest ? target.closest('[data-pt-q-share]') : null;
		if (!btn || btn.disabled) return;
		if (!window.PT_Q || !window.PT_Q.rest) return;
		var data = payloadFrom(btn);
		if (!data.source) return;
		e.preventDefault();
		openDialog(btn, data);
	});
})();
