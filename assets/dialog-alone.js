/**
 * His word 2026-11-21 «evtl umbuche vorher verstecken»: a question dialog stands alone — a dialog still open (the browser keeps
 * its tick on reload or back) closes, the question opens. The form around the question names its switch in data-taxmod-stock-alone.
 * Design-Nachtcheck 20.12. (G3, D-1068): formerly an inline script per question.
 */
( function () {
	'use strict';

	function only() {
		document.querySelectorAll( 'form[data-taxmod-stock-alone]' ).forEach( function ( form ) {
			var me = document.getElementById( form.getAttribute( 'data-taxmod-stock-alone' ) );

			if ( ! me ) {
				return;
			}

			document.querySelectorAll( '.taxmod-dialog-switch:checked' ).forEach( function ( sw ) {
				if ( sw !== me ) {
					sw.checked = false;
				}
			} );
			me.checked = true;
		} );
	}

	document.addEventListener( 'DOMContentLoaded', only );
	// *Gesamttest 1.9.2 (W4.1): an act's answer is put in place without a page load; the question then opens the same way.*
	document.addEventListener( 'taxmod:replaced', only );
	window.addEventListener( 'pageshow', only );
}() );
