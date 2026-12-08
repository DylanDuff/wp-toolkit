/**
 * Post Type Switcher: the classic editor's Publish box row, and the quick
 * and bulk edit fields on the posts list. See docs/post-type-switcher.md.
 */
( function () {
	'use strict';

	function initClassic( box ) {
		var fields = box.querySelector( '.ddwpt-pts-fields' );
		var edit = box.querySelector( '.ddwpt-pts-edit' );
		var select = box.querySelector( 'select' );
		var label = box.querySelector( '.ddwpt-pts-label' );
		var saved = select.value;

		function toggle( open ) {
			fields.classList.toggle( 'hide-if-js', ! open );
			edit.hidden = open;
			( open ? select : edit ).focus();
		}

		box.addEventListener( 'click', function ( event ) {
			var link = event.target.closest( 'a' );
			if ( ! link ) {
				return;
			}
			if ( link === edit ) {
				event.preventDefault();
				toggle( true );
			} else if ( link.classList.contains( 'ddwpt-pts-ok' ) ) {
				event.preventDefault();
				saved = select.value;
				label.textContent = select.options[ select.selectedIndex ].text;
				toggle( false );
			} else if ( link.classList.contains( 'ddwpt-pts-cancel' ) ) {
				event.preventDefault();
				select.value = saved;
				toggle( false );
			}
		} );
	}

	/** Move a template's field into the first right-hand column of an inline edit row. */
	function place( templateId, rowId ) {
		var template = document.getElementById( templateId );
		var column = document.querySelector( '#' + rowId + ' .inline-edit-col-right .inline-edit-col' );
		if ( template && column ) {
			column.appendChild( template.content.cloneNode( true ) );
		}
	}

	// The list templates print after footer scripts, so wait for the whole page.
	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.ddwpt-pts' ).forEach( initClassic );

		// Quick edit clones #inline-edit for each row, so the field only needs adding once.
		place( 'ddwpt-pts-quick', 'inline-edit' );
		place( 'ddwpt-pts-bulk', 'bulk-edit' );
	} );
}() );
