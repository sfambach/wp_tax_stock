/**
 * Stefan 30.12.2026 («beim Einlagern … nicht die Frage nach dem Druck»), Prüftor 30.12. (one question per form, not per row):
 * a row's «Put away» (booking «positioneinlagern-<id>») in a receipt form that carries the question «taxmod-stock-store-ask-<form id>»
 * opens it for this row — its confirm button takes the row's booking, the print tick starts off. Without the question (no print
 * service) or without this script the button books as before.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( e ) {
		var row = e.target.closest ? e.target.closest( 'button[name="booking"][value^="positioneinlagern-"]' ) : null;
		var form = row && ! row.disabled ? row.form : null;
		var sw = form && form.id ? document.getElementById( 'taxmod-stock-store-ask-' + form.id ) : null;
		var box = sw ? sw.closest( '.taxmod-chooser' ) : null;
		var go = box ? box.querySelector( 'button[type="submit"][name="booking"]' ) : null;

		if ( ! go || go === row ) {
			return;
		}

		e.preventDefault();
		go.value = row.value;
		box.querySelectorAll( 'input[name="print_store"]' ).forEach( function ( tick ) {
			tick.checked = false;
		} );
		sw.checked = true;
	}, true );
}() );
