/**
 * F37 (Stefan 18.12. «Namensregel gewinnt»): in a group that composes the «Bezeichnung» the dialog «Neues Material» asks for
 * none — the row hides and is no longer required as soon as such a group is chosen. The note #taxmod-stock-label-rule carries
 * the answer at load (data-composed), the address to ask (data-url) and the text shown when asking fails (data-failed).
 */
( function () {
	'use strict';

	var name = document.getElementById( 'taxmod-stock-new-name' );
	var note = document.getElementById( 'taxmod-stock-label-rule' );

	if ( ! name || ! note ) {
		return;
	}

	var form = name.form;
	var row = name.closest( '.taxmod-form-row' );

	function show( composed ) {
		name.required = ! composed;
		if ( composed ) {
			name.value = '';
		}
		if ( row ) {
			row.hidden = composed;
		}
		note.hidden = ! composed;
	}

	function failed() {
		show( false );
		if ( window.taxmodMessage ) {
			window.taxmodMessage( note.dataset.failed || '', 'bad' );
		}
	}

	show( note.dataset.composed === '1' );

	document.addEventListener( 'change', function ( e ) {
		var t = e.target;

		if ( t.name !== 'group' || ! t.value || ( t.form !== form && ! ( form && form.contains( t ) ) ) ) {
			return;
		}

		fetch( note.dataset.url + '&group=' + encodeURIComponent( t.value ), { credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( a ) {
				if ( a && a.success ) {
					show( !! a.data.composed );
				} else {
					failed();
				}
			} )
			.catch( failed );
	} );
} )();
