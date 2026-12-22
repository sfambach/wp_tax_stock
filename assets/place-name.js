/**
 * Stefan 22.12.2026 «wenn ich einen neuen Platz anlege und der Name ist noch leer und ich wähle ein Projekt, soll der Name mit dem
 * Projektnamen vorgefüllt werden, ansonsten nicht»: a project chosen in «New storage place» fills an empty name with its name;
 * a name already there stays untouched. The form marks its project field with data-taxmod-stock-name-from-project.
 */
( function () {
	'use strict';

	function chosenWord( field, radio ) {
		var shown = field.querySelector( '.taxmod-record-word' );
		var word  = shown && ! shown.hidden ? shown.textContent.trim() : '';
		var label = radio.closest( 'label' );

		return word !== '' ? word : ( label ? label.textContent.trim() : '' );
	}

	function prefill( event ) {
		var radio = event.target;
		var form  = radio && radio.form;
		var field = form ? form.querySelector( '[data-taxmod-stock-name-from-project]' ) : null;
		var name  = form ? form.querySelector( 'input[name="name"]' ) : null;

		if ( ! field || ! name || radio.name !== 'project' || ! radio.checked || radio.value === '' ) {
			return;
		}

		// The chooser writes the chosen word into the field after the same event; read it once it stands.
		window.setTimeout( function () {
			var word = chosenWord( field, radio );

			if ( name.value.trim() !== '' || word === '' ) {
				return;
			}

			name.value = word;
			name.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			name.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}, 0 );
	}

	document.addEventListener( 'change', prefill );
	document.addEventListener( 'taxmod-record-picked', prefill );
}() );
