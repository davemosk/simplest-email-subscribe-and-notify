/**
 * Simplest Email Subscribe and Notify: submit the confirm form for a real browser.
 *
 * Loading the confirm page never confirms, because email security scanners open
 * links. Scanners that only fetch the page don't run this, so they can't
 * confirm; people get confirmed without an extra click. The button stays as a
 * fallback and is never disabled.
 *
 * Licensed under the MIT License. See LICENSE for details.
 */
( function () {
	'use strict';

	var key = 'sesan-confirm:' + window.location.search;

	function alreadyTried() {
		try {
			return null !== window.sessionStorage.getItem( key );
		} catch ( e ) {
			return false;
		}
	}

	function remember() {
		try {
			window.sessionStorage.setItem( key, '1' );
		} catch ( e ) {}
	}

	function go() {
		var form = document.querySelector( 'form[data-sesan-autosubmit]' );
		// Coming Back to this page after confirming: show the button instead of
		// submitting again, so the Back button isn't a loop.
		if ( ! form || form.getAttribute( 'data-sesan-sent' ) || alreadyTried() ) {
			return;
		}
		form.setAttribute( 'data-sesan-sent', '1' );
		remember();
		var note = document.querySelector( '[data-sesan-confirming]' );
		if ( note ) {
			note.textContent = note.getAttribute( 'data-sesan-confirming' );
		}
		form.submit();
	}

	// Restored from the back/forward cache: leave the button usable.
	window.addEventListener( 'pageshow', function ( event ) {
		var form = document.querySelector( 'form[data-sesan-autosubmit]' );
		if ( event.persisted && form ) {
			form.removeAttribute( 'data-sesan-sent' );
		}
	} );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', go );
	} else {
		go();
	}
}() );
