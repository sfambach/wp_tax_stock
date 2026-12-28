/**
 * Stefan 28.12. «mehrfach auswahl … nur eins pro lieferant»: among the ticked hits of a position only one per supplier — ticking
 * another of the same supplier unticks the first. The server refuses two of one supplier too (StockError::onePerSupplier).
 */
( function () {
	'use strict';

	document.addEventListener( 'change', function ( event ) {
		var box  = event.target instanceof HTMLInputElement ? event.target : null;
		var shop = box && box.checked ? box.getAttribute( 'data-taxmod-one-per' ) : null;

		if ( shop === null ) {
			return;
		}

		document.querySelectorAll( 'input[data-taxmod-one-per]:checked' ).forEach( function ( other ) {
			if ( other !== box && other.getAttribute( 'data-taxmod-one-per' ) === shop && other.form === box.form ) {
				other.checked = false;
			}
		} );
	} );
} )();
