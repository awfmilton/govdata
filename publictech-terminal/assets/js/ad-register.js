/**
 * GovData Ad Services: advertiser registration form handler.
 * Posts to /govads/v1/register and shows the email confirmation notice on 202.
 */
(function () {
	'use strict';

	var R = window.GOVADS_REG;
	if ( ! R ) { return; }

	var form = document.getElementById( 'adsRegForm' );
	if ( ! form ) { return; }

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();

		var name         = val( 'regName' );
		var company      = val( 'regCompany' );
		var email        = val( 'regEmail' );
		var password     = val( 'regPassword' );
		var website      = val( 'regWebsite' );
		var acceptTerms  = isChecked( 'regTerms' );
		var attestPolicy = isChecked( 'regPolicy' );

		if ( ! name || ! email || ! password ) {
			msg( 'error', 'Please fill in all required fields.' );
			return;
		}
		if ( password.length < 10 ) {
			msg( 'error', 'Password must be at least 10 characters.' );
			return;
		}
		if ( ! acceptTerms || ! attestPolicy ) {
			msg( 'error', 'Please accept the terms of use and confirm you will follow the advertising policy.' );
			return;
		}

		var btn = document.getElementById( 'adsRegSubmit' );
		if ( btn ) { btn.disabled = true; btn.textContent = 'Creating account...'; }

		var payload = {
			name:          name,
			company:       company,
			email:         email,
			password:      password,
			website:       website,
			accept_terms:  acceptTerms,
			attest_policy: attestPolicy,
			captcha:       '',
		};

		if ( R.captchaKey && window.grecaptcha && typeof window.grecaptcha.ready === 'function' ) {
			window.grecaptcha.ready( function () {
				window.grecaptcha.execute( R.captchaKey, { action: 'advertiser_register' } ).then( function ( token ) {
					payload.captcha = token || '';
					sendRegister( payload, btn );
				}, function () {
					sendRegister( payload, btn );
				} );
			} );
		} else {
			sendRegister( payload, btn );
		}
	} );

	function sendRegister( payload, btn ) {
		fetch( R.rest + '/register', {
			method:      'POST',
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce':   R.nonce,
				'Content-Type': 'application/json',
			},
			body: JSON.stringify( payload ),
		} ).then( function ( r ) {
			return r.json().catch( function () { return {}; } ).then( function ( data ) {
				return { status: r.status, data: data };
			} );
		} ).then( function ( res ) {
			if ( res.status === 202 && res.data && res.data.ok ) {
				var done = document.createElement( 'div' );
				done.className = 'ads-notice ok';
				done.setAttribute( 'role', 'status' );
				done.textContent = res.data.message || 'Check your email. We sent a link to confirm your address.';
				if ( form.parentNode ) {
					form.parentNode.replaceChild( done, form );
				}
				return;
			}
			if ( btn ) { btn.disabled = false; btn.textContent = 'Create Account'; }
			var m = ( res.data && res.data.message ) ? res.data.message : 'Registration failed. Please try again.';
			msg( 'error', m );
		} ).catch( function () {
			if ( btn ) { btn.disabled = false; btn.textContent = 'Create Account'; }
			msg( 'error', 'Network error. Please try again.' );
		} );
	}

	function val( id ) {
		var el = document.getElementById( id );
		return el ? el.value.trim() : '';
	}

	function isChecked( id ) {
		var el = document.getElementById( id );
		return Boolean( el && el.checked );
	}

	function msg( type, text ) {
		var el = document.getElementById( 'adsRegMsg' );
		if ( ! el ) { return; }
		el.className     = 'ads-notice ' + type;
		el.textContent   = text;
		el.style.display = '';
	}
})();
