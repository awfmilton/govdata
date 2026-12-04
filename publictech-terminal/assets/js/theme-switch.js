/* Light/dark switcher. Honors:
   - localStorage:pt-theme (highest precedence: user clicked the toggle), mirrored in the cookie pt-theme on
     .govdata.ca so hansard.govdata.ca shows the same theme (and a choice made there carries back here),
   - WP customizer default (server-rendered into PT_THEME_DEFAULT),
   - prefers-color-scheme as the lowest-precedence fallback.
   Re-fires "pt:theme" so D3 charts pick up the new palette. */
(function (global) {
	'use strict';

	// Shared with every govdata.ca site (hansard.govdata.ca reads it). Only on govdata.ca hosts.
	function setCookie(mode) {
		if (!/(^|\.)govdata\.ca$/.test(location.hostname)) return;
		document.cookie = 'pt-theme=' + mode + '; Domain=.govdata.ca; Path=/; Max-Age=31536000; SameSite=Lax; Secure';
	}
	function cookieTheme() {
		const m = document.cookie.match(/(?:^|;\s*)pt-theme=(light|dark)/);
		return m ? m[1] : null;
	}

	function apply(mode, remember) {
		document.documentElement.setAttribute('data-theme', mode);
		if (remember !== false) {
			try { localStorage.setItem('pt-theme', mode); } catch (e) {}
			setCookie(mode);
		}
		const btn = document.getElementById('pt-theme-btn');
		if (btn) {
			btn.classList.toggle('on', mode === 'light');
			btn.textContent = mode === 'light' ? '◑' : '◐';
			btn.setAttribute('aria-pressed', mode === 'light' ? 'true' : 'false');
		}
		if (global.PT) { PT.refreshCSSVars && PT.refreshCSSVars(); PT.emit && PT.emit(); }
	}

	function initial() {
		const shared = cookieTheme();                     // the latest choice on any govdata.ca site
		if (shared) return shared;
		try {
			const stored = localStorage.getItem('pt-theme');
			if (stored) { setCookie(stored); return stored; }
		} catch (e) {}
		const def = (global.PT_THEME_DEFAULT && global.PT_THEME_DEFAULT.mode) || 'dark';
		if (def === 'system') {
			return matchMedia && matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
		}
		return def;
	}

	document.addEventListener('DOMContentLoaded', function () {
		const first = initial();
		apply(first, !!cookieTheme() || (function () { try { return !!localStorage.getItem('pt-theme'); } catch (_) { return false; } })());
		const btn = document.getElementById('pt-theme-btn');
		if (btn) {
			btn.addEventListener('click', function () {
				apply(document.documentElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light');
			});
		}
		if (matchMedia) {
			matchMedia('(prefers-color-scheme: light)').addEventListener('change', function (e) {
				const stored = (function () { try { return localStorage.getItem('pt-theme'); } catch (_) { return null; } })();
				if (!stored && (global.PT_THEME_DEFAULT && global.PT_THEME_DEFAULT.mode) === 'system') {
					apply(e.matches ? 'light' : 'dark', false);
				}
			});
		}
	});
})(window);
