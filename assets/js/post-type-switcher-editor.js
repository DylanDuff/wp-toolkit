/**
 * Post Type Switcher: a Post type row in the block editor's Summary/Status
 * panel. Saves unsaved edits first, switches over AJAX, then reloads into
 * the editor for the new type. See docs/post-type-switcher.md.
 */
( function ( wp ) {
	'use strict';

	var cfg = window.ddwptPostTypeSwitcher;
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var components = wp.components;
	var StatusInfo = ( wp.editor && wp.editor.PluginPostStatusInfo ) || wp.editPost.PluginPostStatusInfo;

	if ( ! cfg || ! StatusInfo ) {
		return;
	}

	function labelOf( name ) {
		var match = cfg.types.filter( function ( type ) {
			return type.value === name;
		} )[ 0 ];
		return match ? match.label : name;
	}

	function request( type ) {
		var data = new FormData();
		data.append( 'action', cfg.action );
		data.append( 'nonce', cfg.nonce );
		data.append( 'post_id', cfg.postId );
		data.append( 'post_type', type );
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( body ) {
				if ( ! body || ! body.success ) {
					throw new Error( ( body && body.data && body.data.message ) || 'The post type could not be changed.' );
				}
				return body.data.url;
			} );
	}

	/** Save pending edits so the switch doesn't throw them away. */
	function saveFirst() {
		var editor = wp.data.select( 'core/editor' );
		if ( ! editor.isEditedPostDirty() ) {
			return Promise.resolve();
		}
		return wp.data.dispatch( 'core/editor' ).savePost().then( function () {
			if ( editor.didPostSaveRequestFail() ) {
				throw new Error( 'Your changes could not be saved, so the post type was not changed.' );
			}
		} );
	}

	function notify( message ) {
		wp.data.dispatch( 'core/notices' ).createErrorNotice( message, { id: 'ddwpt-pts-error' } );
	}

	function Switcher() {
		var busyState = useState( false );
		var busy = busyState[ 0 ];
		var setBusy = busyState[ 1 ];
		// Anchor the popover to the whole row, as core's Summary rows do, so it opens beside the sidebar.
		var anchorState = useState( null );

		function choose( type, close ) {
			if ( type === cfg.current ) {
				return;
			}
			var message = 'Change this ' + labelOf( cfg.current ) + ' to a ' + labelOf( type ) + '? Unsaved changes are saved first, then the editor reloads.';
			if ( ! window.confirm( message ) ) {
				return;
			}
			setBusy( true );
			saveFirst()
				.then( function () {
					return request( type );
				} )
				.then( function ( url ) {
					window.location.href = url;
				} )
				.catch( function ( error ) {
					setBusy( false );
					close();
					notify( error.message );
				} );
		}

		return el(
			StatusInfo,
			{},
			el(
				'div',
				{ className: 'ddwpt-pts-row', ref: anchorState[ 1 ] },
				el( 'div', { className: 'editor-post-panel__row-label' }, 'Post type' ),
			el(
				'div',
				{ className: 'editor-post-panel__row-control' },
				el( components.Dropdown, {
					popoverProps: { anchor: anchorState[ 0 ], placement: 'left-start', offset: 36, shift: true },
					renderToggle: function ( toggle ) {
						return el( components.Button, {
							variant: 'tertiary',
							size: 'compact',
							className: 'ddwpt-pts-toggle',
							'aria-expanded': toggle.isOpen,
							'aria-label': 'Change post type: ' + labelOf( cfg.current ),
							onClick: toggle.onToggle,
						}, labelOf( cfg.current ) );
					},
					renderContent: function ( dropdown ) {
						return el(
							'div',
							{ className: 'ddwpt-pts-dialog' },
							el( components.RadioControl, {
								label: 'Post type',
								selected: cfg.current,
								options: cfg.types,
								disabled: busy,
								onChange: function ( type ) {
									choose( type, dropdown.onClose );
								},
							} ),
							busy ? el( 'p', { className: 'ddwpt-pts-busy' }, el( components.Spinner ), 'Switching…' ) : null
						);
					},
				} )
				)
			)
		);
	}

	wp.plugins.registerPlugin( 'ddwpt-post-type-switcher', { render: Switcher } );
}( window.wp ) );
