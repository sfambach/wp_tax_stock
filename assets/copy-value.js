/**
 * Stefan 01.01.2027 («Platine bei JLCPCB bestellen»): a value to type into a fab's form is copied with one click — any element
 * with `data-taxmod-copy` (drawn by a module through `taxmod_board_order_line`).
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target instanceof Element ? event.target.closest( '[data-taxmod-copy]' ) : null;

		if ( button === null || ! navigator.clipboard ) {
			return;
		}

		event.preventDefault();
		navigator.clipboard.writeText( button.getAttribute( 'data-taxmod-copy' ) ).then( function () {
			button.classList.add( 'taxmod-copied' );
			window.setTimeout( function () {
				button.classList.remove( 'taxmod-copied' );
			}, 1200 );
		} );
	} );
}() );
