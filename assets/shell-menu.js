/**
 * Stefan 31.12.2026 (tablet): the logistics menu folds away with the button in its head box (LogisticsShell::toggle) and the page
 * takes the width. The mark sits on <html>, so it outlives a page drawn anew without reloading (live.js morphs the menu by id).
 * Loaded in the head: a folded menu is folded before the page shows. Tablet and desktop keep the choice per device; a phone
 * starts folded on every page, because there the menu stands above the page.
 */
( function () {
	var KEY    = 'taxmodShellMenu';
	var CLOSED = 'taxmod-menu-closed';
	var root   = document.documentElement;
	var phone  = window.matchMedia ? window.matchMedia( '(max-width: 782px)' ) : null;
	var narrow = window.matchMedia ? window.matchMedia( '(max-width: 999px)' ) : null;

	function stored() {
		try {
			return window.localStorage.getItem( KEY );
		} catch ( e ) {
			return null;
		}
	}

	function remember( closed ) {
		try {
			window.localStorage.setItem( KEY, closed ? 'closed' : 'open' );
		} catch ( e ) {
			// *Without storage the choice holds for this page only.*
		}
	}

	function startsClosed() {
		if ( phone && phone.matches ) {
			return true;
		}

		var choice = stored();

		return choice === null ? !! ( narrow && narrow.matches ) : choice === 'closed';
	}

	function mark() {
		var closed = root.classList.contains( CLOSED );

		document.querySelectorAll( '.taxmod-shell-toggle' ).forEach( function ( button ) {
			button.setAttribute( 'aria-expanded', closed ? 'false' : 'true' );
		} );
	}

	root.classList.toggle( CLOSED, startsClosed() );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( '.taxmod-shell-toggle' ) : null;

		if ( ! button ) {
			return;
		}

		event.preventDefault();

		var closed = root.classList.toggle( CLOSED );

		if ( ! ( phone && phone.matches ) ) {
			remember( closed );
		}

		mark();
	} );

	document.addEventListener( 'DOMContentLoaded', mark );
}() );
