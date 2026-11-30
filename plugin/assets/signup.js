/**
 * Fetches a fresh timing token and fills every signup form.
 * Licensed under the MIT License.
 */
( function () {
	'use strict';
	var forms = document.querySelectorAll( 'form[data-sesan-token-url]' );
	if ( ! forms.length || ! window.fetch ) {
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
