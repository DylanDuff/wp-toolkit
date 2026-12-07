( function () {
	'use strict';

	var cfg = window.sharePreview || {};

	function toggleDate( select ) {
		var wrap = select.closest( 'p' ).nextElementSibling;
		if ( wrap && wrap.classList.contains( 'sp-date-wrap' ) ) {
			wrap.hidden = select.value !== 'custom';
		}
	}

	function setBusy( container, busy ) {
		container.classList.toggle( 'is-busy', busy );
		container.querySelectorAll( 'button, select, input' ).forEach( function ( el ) {
			el.disabled = busy;
		} );
	}

	function showError( container, message ) {
		var old = container.querySelector( '.sp-error' );
		if ( old ) {
			old.remove();
		}
		var p = document.createElement( 'p' );
		p.className = 'sp-error';
		p.setAttribute( 'role', 'alert' );
		p.textContent = message || cfg.error;
		container.prepend( p );
	}

	function copy( box, button ) {
		var input = box.querySelector( '.sp-url' );
		if ( ! input ) {
			return;
		}
		var done = function () {
			var label = button.textContent;
			button.textContent = cfg.copied;
			setTimeout( function () {
				button.textContent = label;
			}, 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( input.value ).then( done );
		} else {
			input.select();
			document.execCommand( 'copy' );
			done();
		}
	}

	/**
	 * One AJAX call to the share_preview endpoint. Resolves with the new box
	 * HTML, rejects with an error message (or nothing, for a network error).
	 */
	function request( postId, op, fields ) {
		var data = new FormData();
		data.append( 'action', cfg.action || 'share_preview' );
		data.append( 'nonce', cfg.nonce );
		data.append( 'post_id', postId );
		data.append( 'op', op );
		Object.keys( fields || {} ).forEach( function ( key ) {
			data.append( key, fields[ key ] );
		} );

		return fetch( cfg.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( json ) {
				if ( json && json.success ) {
					return json.data.html;
				}
				throw ( json && json.data && json.data.message ) || '';
			} );
	}

	/** Run an operation for a box, then swap in the box it sends back. */
	function send( box, op, scope ) {
		var fields = {};
		var select = scope && scope.querySelector( '.sp-expiry' );
		var date = scope && scope.querySelector( '.sp-date' );
		if ( select ) {
			fields.expiry = select.value;
		}
		if ( date ) {
			fields.date = date.value;
		}

		setBusy( box, true );
		return request( box.dataset.postId, op, fields )
			.then( function ( html ) {
				setBusy( box, false );
				box.innerHTML = html;
			} )
			.catch( function ( message ) {
				setBusy( box, false );
				showError( box, typeof message === 'string' ? message : '' );
			} );
	}

	function confirmed( button ) {
		return ! button.dataset.spConfirm || window.confirm( button.dataset.spConfirm );
	}

	document.addEventListener( 'change', function ( e ) {
		if ( e.target.matches( '.sp-box .sp-expiry' ) ) {
			toggleDate( e.target );
		}
	} );

	// Editor box.
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '.sp-box [data-sp-op]' );
		if ( ! button ) {
			return;
		}
		e.preventDefault();

		var box = button.closest( '.sp-box' );
		var op = button.dataset.spOp;

		if ( op === 'copy' ) {
			copy( box, button );
			return;
		}
		if ( ! confirmed( button ) ) {
			return;
		}
		// Read the expiry from the part of the box the button sits in.
		send( box, op, button.closest( 'details' ) || box );
	} );

	// Shared previews list on the WP Toolkit settings page.
	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '.sp-links [data-sp-revoke]' );
		if ( ! button ) {
			return;
		}
		e.preventDefault();
		if ( ! confirmed( button ) ) {
			return;
		}

		var row = button.closest( 'tr' );
		setBusy( row, true );
		request( button.dataset.spRevoke, 'revoke' )
			.then( function () {
				setBusy( row, false );
				row.querySelector( '.sp-links-actions' ).textContent = cfg.revoked;
			} )
			.catch( function ( message ) {
				setBusy( row, false );
				showError( button.closest( '.sp-links' ), typeof message === 'string' ? message : '' );
			} );
	} );

	/**
	 * The block editor saves without reloading and never re-renders meta
	 * boxes, so after each save fetch the box again: a new post stops saying
	 * "Save a draft first", and a status change shows up straight away.
	 */
	function watchBlockEditor() {
		var data = window.wp && window.wp.data;
		var editor = data && data.select( 'core/editor' );
		if ( ! editor || typeof editor.isSavingPost !== 'function' ) {
			return;
		}

		var wasSaving = false;
		data.subscribe( function () {
			// Autosaves don't change the status, so they don't need a refresh.
			var saving = editor.isSavingPost() && ! editor.isAutosavingPost();
			if ( wasSaving && ! saving ) {
				document.querySelectorAll( '.sp-box' ).forEach( function ( box ) {
					send( box, 'render', null );
				} );
			}
			wasSaving = saving;
		} );
	}

	if ( document.body && document.body.classList.contains( 'block-editor-page' ) ) {
		watchBlockEditor();
	} else {
		document.addEventListener( 'DOMContentLoaded', function () {
			if ( document.body.classList.contains( 'block-editor-page' ) ) {
				watchBlockEditor();
			}
		} );
	}
} )();
