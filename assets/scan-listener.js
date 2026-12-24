/**
 * Plan 2.0 item 80 (Bluetooth hand scanner, «Scan öffnet Material/Bestand»): a hand scanner types its code as fast keys and an
 * Enter. Anywhere on a logistics page, outside a field, such a burst opens the scan page with the code, which shows what it names;
 * keys typed by hand are far slower and pass untouched. Inside a field the scanner types into that field, as before.
 */
( function () {
	'use strict';

	var config = window.taxmodStockScan || {};
	var page   = typeof config.url === 'string' ? config.url : '';
	var gap    = 50;
	var least  = 4;
	var keys   = [];
	var last   = 0;

	if ( page === '' ) {
		return;
	}

	function typing( target ) {
		var tag = target && target.tagName ? target.tagName.toLowerCase() : '';

		return tag === 'input' || tag === 'textarea' || tag === 'select' || ( target && target.isContentEditable );
	}

	function scanned() {
		if ( keys.length < least ) {
			return false;
		}

		var spans = 0;

		for ( var i = 1; i < keys.length; i++ ) {
			spans += keys[ i ].at - keys[ i - 1 ].at;
		}

		return spans / ( keys.length - 1 ) < gap;
	}

	document.addEventListener( 'keydown', function ( event ) {
		if ( event.ctrlKey || event.altKey || event.metaKey || typing( event.target ) ) {
			keys = [];
			return;
		}

		var now = Date.now();

		if ( now - last > gap * 2 ) {
			keys = [];
		}

		last = now;

		if ( event.key === 'Enter' ) {
			if ( scanned() ) {
				event.preventDefault();
				window.location.href = page + encodeURIComponent( keys.map( function ( key ) { return key.char; } ).join( '' ) );
			}

			keys = [];
			return;
		}

		if ( event.key && event.key.length === 1 ) {
			keys.push( { char: event.key, at: now } );
		}
	}, true );
}() );
