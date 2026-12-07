/**
 * Fetches a fresh timing token and fills every signup form. With Turnstile
 * on, each form's Subscribe button stays disabled until its widget has a token.
 * Licensed under the MIT License.
 */
( function () {
	'use strict';
	var forms = document.querySelectorAll( 'form[data-sesan-token-url]' );
	if ( ! forms.length ) {
		return;
	}

	// Turnstile's callbacks don't say which widget fired, so check them all.
	// Turnstile empties the response field when a token expires or fails.
	function syncButtons() {
		forms.forEach( function ( form ) {
			if ( ! form.querySelector( '.cf-turnstile' ) ) {
				return;
			}
			var response = form.querySelector( 'input[name="cf-turnstile-response"]' );
			var button = form.querySelector( 'button[type="submit"]' );
			if ( button ) {
				button.disabled = ! ( response && response.value );
			}
		} );
	}
	window.sesanTurnstileDone = function () {
		// The callback runs before Turnstile fills or empties the field.
		setTimeout( syncButtons, 0 );
	};
	// Turnstile may have finished before this script ran.
	syncButtons();

	if ( ! window.fetch ) {
		return;
	}
	var url = forms[ 0 ].getAttribute( 'data-sesan-token-url' );
	fetch( url, { credentials: 'omit', cache: 'no-store' } )
		.then( function ( r ) {
			return r.json();
		} )
		.then( function ( data ) {
			if ( ! data || ! data.token ) {
				return;
			}
			document.querySelectorAll( 'input[name="sesan_t"]' ).forEach( function ( input ) {
				input.value = data.token;
			} );
		} )
		.catch( function () {} );
}() );
