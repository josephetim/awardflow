/**
 * AwardFlow nomination form enhancements. The form works fully without this file.
 *
 * - Moves focus to the error summary, or the success message, after the page loads.
 * - Shows a live word count under fields that have a word limit.
 */
( function () {
	'use strict';

	var focusTarget = document.querySelector( '.awardflow-error-summary, .awardflow-notice--success' );
	if ( focusTarget ) {
		focusTarget.focus();
	}

	function countWords( text ) {
		var trimmed = text.trim();
		return trimmed === '' ? 0 : trimmed.split( /\s+/ ).length;
	}

	document.querySelectorAll( 'textarea[data-awardflow-max-words]' ).forEach( function ( field ) {
		var max = parseInt( field.getAttribute( 'data-awardflow-max-words' ), 10 );
		var output = document.createElement( 'p' );
		output.className = 'awardflow-word-count';
		output.id = field.id + '-count';
		output.setAttribute( 'aria-live', 'polite' );
		field.insertAdjacentElement( 'afterend', output );

		var describedBy = field.getAttribute( 'aria-describedby' );
		field.setAttribute( 'aria-describedby', describedBy ? describedBy + ' ' + output.id : output.id );

		var timer;
		function update() {
			var count = countWords( field.value );
			output.textContent = count + ' / ' + max;
			output.classList.toggle( 'awardflow-word-count--over', count > max );
		}

		field.addEventListener( 'input', function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( update, 400 );
		} );
		update();
	} );
}() );
