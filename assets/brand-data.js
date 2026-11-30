/**
 * Brand Data admin behaviour.
 *
 * The module is self-contained: it binds its own Save, reset and media controls.
 *
 * Everything here is scoped to the Brand Data panel and no-ops when that panel is absent.
 *
 * @package V4STUDIO
 */
( function ( $ ) {
	'use strict';

	if ( ! $ ) {
		return;
	}

	var FIELD_SELECTOR = '[data-v4studio-dynamic-field]';
	var LABEL_SELECTOR = '[data-v4studio-dynamic-label]';
	var LABEL_TEXT_SELECTOR = '[data-v4studio-dynamic-label-text]';
	var LABEL_INPUT_SELECTOR = '.v4studio-dynamic-label-input';
	var LABEL_EDIT_SELECTOR = '[data-v4studio-dynamic-label-edit]';
	var MESSAGE_SELECTOR = '[data-v4studio-dynamic-message]';

	function config() {
		return window.v4studioAdmin || {};
	}

	function text( key, fallback ) {
		var cfg = config();

		return ( cfg.i18n && cfg.i18n[ key ] ) || fallback;
	}

	function hasPanel() {
		return $( '.v4studio-dynamic' ).length > 0;
	}

	/* ---------------------------------------------------------------- *
	 * Dirty state
	 * ---------------------------------------------------------------- */

	function statusEl() {
		return $( '.v4studio-panel[data-panel="dynamic-data"] .v4studio-action-status' ).first();
	}

	function ensureStatusEl() {
		$( '.v4studio-dynamic-save' ).each( function () {
			var $save = $( this );

			if ( ! $save.find( '.v4studio-action-status' ).length ) {
				$save.append( '<span class="v4studio-action-status" aria-live="polite"></span>' );
			}
		} );
	}

	/*
	 * A page that marks the panel [data-v4studio-save-when-changed] (V4 Studio's admin page) shows
	 * Save Details only while the fields differ from what was last saved: typing a value back, or
	 * removing and re-choosing the same logo, hides it again. Without the attribute the panel
	 * behaves as before. A focused Save Details that hides hands focus to the control before it.
	 */
	var savedValues = null;

	function savesWhenChanged() {
		return $( '.v4studio-panel[data-panel="dynamic-data"]' ).is( '[data-v4studio-save-when-changed]' );
	}

	function saveButton() {
		return $( '[data-v4studio-action="save_dynamic_data"]' );
	}

	function previousFocusable( element ) {
		var all = $( 'a[href], button, input, select, textarea, [tabindex]' ).get().filter( function ( candidate ) {
			return candidate === element || ( ! candidate.disabled && '-1' !== candidate.getAttribute( 'tabindex' )
				&& 'hidden' !== candidate.type && ! $( candidate ).closest( '[hidden], [aria-hidden="true"]' ).length );
		} );
		var index = all.indexOf( element );

		return index > 0 ? all[ index - 1 ] : null;
	}

	function showSave( show ) {
		var $button = saveButton();
		var target;

		if ( ! savesWhenChanged() ) {
			return;
		}

		if ( ! show && $button[ 0 ] && $button[ 0 ] === document.activeElement ) {
			target = previousFocusable( $button[ 0 ] );

			if ( target ) {
				target.focus();
			}
		}

		$button.prop( 'hidden', ! show );
	}

	function markDirty() {
		if ( savesWhenChanged() && null !== savedValues && JSON.stringify( collect() ) === savedValues ) {
			markClean();
			return;
		}

		statusEl().text( text( 'unsaved', 'Unsaved changes' ) ).addClass( 'is-dirty' );
		showSave( true );
	}

	function markClean() {
		statusEl().text( '' ).removeClass( 'is-dirty' );
		savedValues = JSON.stringify( collect() );
		showSave( false );
	}

	/* ---------------------------------------------------------------- *
	 * Values
	 * ---------------------------------------------------------------- */

	function collect() {
		var data = {};

		$( FIELD_SELECTOR ).each( function () {
			data[ $( this ).data( 'v4studioDynamicField' ) ] = $( this ).val();
		} );

		return data;
	}

	function applySaved( data ) {
		data = data || {};

		$( FIELD_SELECTOR ).each( function () {
			var $field = $( this );
			var key = $field.data( 'v4studioDynamicField' );

			if ( Object.prototype.hasOwnProperty.call( data, key ) ) {
				$field.val( data[ key ] );
			}
		} );

		$( LABEL_INPUT_SELECTOR ).each( function () {
			commitLabelEdit( $( this ) );
		} );
	}

	/* ---------------------------------------------------------------- *
	 * Editable labels
	 * ---------------------------------------------------------------- */

	function startLabelEdit( $label ) {
		var $input = $label.find( LABEL_INPUT_SELECTOR );

		if ( ! $input.length ) {
			return;
		}

		$label.addClass( 'is-editing' );
		$input.data( 'previousValue', $input.val() || '' );
		window.setTimeout( function () {
			$input.trigger( 'focus' ).trigger( 'select' );
		}, 0 );
	}

	function commitLabelEdit( $input ) {
		var $label = $input.closest( LABEL_SELECTOR );
		var value = String( $input.val() || '' ).trim();

		// An empty label falls back to the field's shipped default rather than rendering
		// a nameless control.
		if ( ! value ) {
			value = String( $input.data( 'fallbackLabel' ) || '' );
			$input.val( value );
		}

		$label.find( LABEL_TEXT_SELECTOR ).text( value );
		$label.removeClass( 'is-editing' );
	}

	function cancelLabelEdit( $input ) {
		var previous = $input.data( 'previousValue' );

		if ( undefined !== previous ) {
			$input.val( previous );
		}

		commitLabelEdit( $input );
	}

	/* ---------------------------------------------------------------- *
	 * Media (logo) controls
	 * ---------------------------------------------------------------- */

	function setMedia( target, id, url ) {
		$( '[data-v4studio-dynamic-field="' + target + '"]' ).val( id );
		$( '[data-media-preview="' + target + '"]' ).attr( 'src', url || '' ).toggleClass( 'has-image', !! url );
		$( '[data-media-remove="' + target + '"]' ).toggleClass( 'has-image', !! url );
	}

	function openMediaFrame( $button ) {
		var target = $button.data( 'mediaTarget' );

		// The page enqueues the media library up front (wp_enqueue_media()), so wp.media is already there.
		if ( ! window.wp || ! window.wp.media ) {
			return false;
		}

		var frame = window.wp.media( {
			title: text( 'chooseMedia', 'Choose Media' ),
			button: { text: text( 'useMedia', 'Use This Media' ) },
			multiple: false
		} );

		frame.on( 'select', function () {
			var attachment = frame.state().get( 'selection' ).first().toJSON();
			var url = attachment.sizes && attachment.sizes.medium ? attachment.sizes.medium.url : attachment.url;

			setMedia( target, attachment.id, url );
			markDirty();
		} );

		frame.open();

		return true;
	}

	/* ---------------------------------------------------------------- *
	 * Save
	 * ---------------------------------------------------------------- */

	function setLoading( $button, loading ) {
		if ( loading ) {
			if ( undefined === $button.data( 'originalText' ) ) {
				$button.data( 'originalText', $button.text() );
			}
			$button.prop( 'disabled', true ).addClass( 'is-busy' );
		} else {
			$button.prop( 'disabled', false ).removeClass( 'is-busy' );
			if ( undefined !== $button.data( 'originalText' ) ) {
				$button.text( $button.data( 'originalText' ) );
			}
		}
	}

	function message( text ) {
		$( MESSAGE_SELECTOR ).text( text || '' );
	}

	/*
	 * The sample-values icon beside the reset: shown only while a field holds a shipped sample. Its tooltip
	 * lists them on hover and focus; a tap or Enter opens the same text under it, Escape or a click elsewhere
	 * closes it. A save or a reset answers with the current sentence ('' when none remain).
	 */
	function setSamplesOpen( open ) {
		$( '[data-v4studio-brand-samples-toggle]' ).attr( 'aria-expanded', open ? 'true' : 'false' );
		$( '[data-v4studio-brand-samples-text]' ).prop( 'hidden', ! open );
	}

	function updateSamples( text ) {
		var $wrap = $( '[data-v4studio-brand-samples]' );

		if ( 'string' !== typeof text ) {
			return;
		}

		$wrap.find( '[data-v4studio-brand-samples-toggle]' ).attr( 'data-tooltip', text );
		$wrap.find( '[data-v4studio-brand-samples-text]' ).text( text );
		$wrap.prop( 'hidden', '' === text );

		if ( '' === text ) {
			setSamplesOpen( false );
		}
	}

	/*
	 * Save revisions (save-revision.js): the save carries the revision of the record this page loaded, and adopts
	 * the new one from the answer. A save the server refuses as stale -- another tab saved, an import, a reset or a
	 * plugin update in between -- writes nothing; Save stays disabled and one notice offers a reload. Saves from this
	 * tab run one after another, each with the revision the previous one returned, so quick saves are never refused.
	 */
	var REVISION_SCOPE = 'brand_data';
	var saveInFlight = null;

	function revisions() {
		return window.v4studioSaveRevision || null;
	}

	function refuse( text ) {
		var helper = revisions();

		if ( helper ) {
			helper.refused( REVISION_SCOPE, text );
		}

		message( text );
		saveButton().prop( 'disabled', true );
	}

	function send( $button ) {
		var cfg = config();
		var helper = revisions();
		var body = {
			action: 'v4studio_save_dynamic_data',
			nonce: cfg.nonces.save_dynamic_data,
			dynamic_data: collect()
		};

		if ( helper && helper.blocked( REVISION_SCOPE ) ) {
			return $.Deferred().resolve().promise();
		}

		if ( helper ) {
			helper.attach( body, REVISION_SCOPE );
		}

		setLoading( $button, true );
		message( '' );

		return $.post( cfg.ajaxUrl, body )
			.done( function ( response ) {
				if ( helper ) {
					helper.adopt( response );
				}

				if ( ! response || ! response.success ) {
					var failure = response && response.data && response.data.message
						? response.data.message
						: text( 'requestFailed', 'Request failed.' );

					if ( helper && helper.isStale( response ) ) {
						refuse( failure );
						return;
					}

					message( failure );
					return;
				}

				applySaved( response.data && response.data.data ? response.data.data : {} );
				updateSamples( response.data ? response.data.samples : undefined );
				message( ( response.data && response.data.message ) || ( cfg.i18n && cfg.i18n.saved ) || 'Saved.' );
				markClean();
			} )
			.fail( function ( xhr ) {
				if ( helper && helper.isStale( xhr ) ) {
					refuse( xhr.responseJSON.data.message );
					return;
				}

				message( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ? xhr.responseJSON.data.message : text( 'requestFailed', 'Request failed.' ) );
			} )
			.always( function () {
				setLoading( $button, false );

				// A refused save leaves Save disabled until the page is reloaded.
				if ( helper && helper.blocked( REVISION_SCOPE ) ) {
					saveButton().prop( 'disabled', true );
				}
			} );
	}

	function save( $button ) {
		var previous = saveInFlight;
		var next = $.Deferred();

		// One at a time: the next save waits for the previous answer, so it sends the revision that answer returned.
		saveInFlight = next.promise();
		( previous || $.Deferred().resolve().promise() ).always( function () {
			send( $button ).always( next.resolve );
		} );

		return saveInFlight;
	}

	/*
	 * Show a record the server has just stored (a reset, an import): every field and label, both logo thumbnails from
	 * the returned preview URLs, and the sample note; the panel saves over it from now on (the answer's revision).
	 */
	function showStored( response, data ) {
		var record = data.data || {};

		if ( revisions() ) {
			revisions().adopt( response );
		}

		applySaved( record );
		updateSamples( data.samples );

		Object.keys( data.previews || {} ).forEach( function ( key ) {
			setMedia( key, record[ key ] || '', data.previews[ key ] || '' );
		} );

		markClean();
	}

	/*
	 * Restore the V4 Studio defaults.
	 *
	 * Posts the EXISTING reset action -- reset_design_system with field=dynamic_data -- which
	 * restores from the same canonical seed the installer uses. There is no second reset here.
	 *
	 * On success the screen is refreshed in place: every field and label from the returned
	 * record, and both logo thumbnails from the returned preview URLs. Nothing is deleted from
	 * the media library: a logo the user had chosen stays there, it is simply no longer the one
	 * Brand Data points at.
	 */
	function resetToDefaults( $button ) {
		var cfg = config();
		var $confirmation = $button.closest( '[data-v4studio-reset-confirmation]' );

		// Not setLoading(): it restores the button's text afterwards, which would wipe an icon-only
		// button's glyph. The request icon is disabled too, so a second reset cannot start mid-flight.
		var $buttons = $confirmation.find( 'button' );

		$confirmation.removeClass( 'is-confirming' );
		$buttons.prop( 'disabled', true ).addClass( 'is-busy' );
		message( '' );

		return $.post( cfg.ajaxUrl, {
			action: 'v4studio_reset_design_system',
			nonce: cfg.nonces.reset_design_system,
			field: 'dynamic_data'
		} )
			.done( function ( response ) {
				var data = response && response.data ? response.data : {};

				if ( ! response || ! response.success ) {
					message( data.message || text( 'brandResetFailed', 'Brand Data could not be reset.' ) );
					return;
				}

				showStored( response, data );
				message( data.message || text( 'brandReset', 'Brand Data restored to the V4 Studio defaults.' ) );
			} )
			.fail( function () {
				message( text( 'brandResetFailed', 'Brand Data could not be reset.' ) );
			} )
			.always( function () {
				$buttons.prop( 'disabled', false ).removeClass( 'is-busy' );
			} );
	}

	/* ---------------------------------------------------------------- *
	 * Bindings
	 * ---------------------------------------------------------------- */

	function bind() {
		var $doc = $( document );

		$doc.on( 'input change', FIELD_SELECTOR, function () {
			markDirty();
		} );

		$doc.on( 'click', '[data-v4studio-brand-samples-toggle]', function ( event ) {
			event.preventDefault();
			setSamplesOpen( 'true' !== $( this ).attr( 'aria-expanded' ) );
		} );

		$doc.on( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && 'true' === $( '[data-v4studio-brand-samples-toggle]' ).attr( 'aria-expanded' ) ) {
				setSamplesOpen( false );
				$( '[data-v4studio-brand-samples-toggle]' ).trigger( 'focus' );
			}
		} );

		$doc.on( 'click', function ( event ) {
			if ( ! $( event.target ).closest( '[data-v4studio-brand-samples]' ).length ) {
				setSamplesOpen( false );
			}
		} );

		$doc.on( 'dblclick keydown', LABEL_TEXT_SELECTOR, function ( event ) {
			if ( 'keydown' === event.type && 'Enter' !== event.key && ' ' !== event.key ) {
				return;
			}

			event.preventDefault();
			startLabelEdit( $( this ).closest( LABEL_SELECTOR ) );
		} );

		/*
		 * The pencil is decorative (aria-hidden, not focusable), so it only has to answer
		 * the mouse: keyboard users reach the same editor through the label text, which is
		 * already a tab stop. It opens the SAME editor rather than duplicating any of it.
		 */
		$doc.on( 'click', LABEL_EDIT_SELECTOR, function ( event ) {
			event.preventDefault();
			event.stopPropagation();
			startLabelEdit( $( this ).closest( LABEL_SELECTOR ) );
		} );

		$doc.on( 'keydown', LABEL_INPUT_SELECTOR, function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				commitLabelEdit( $( this ) );
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				cancelLabelEdit( $( this ) );
			}
		} );

		$doc.on( 'blur', LABEL_INPUT_SELECTOR, function () {
			var $input = $( this );

			if ( ! String( $input.val() || '' ).trim() ) {
				$input.val( $input.data( 'fallbackLabel' ) || '' );
			}

			commitLabelEdit( $input );
		} );

		$doc.on( 'click', '.v4studio-media-button', function ( event ) {
			event.preventDefault();
			openMediaFrame( $( this ) );
		} );

		$doc.on( 'click', '.v4studio-media-remove', function ( event ) {
			event.preventDefault();
			var target = $( this ).data( 'mediaRemove' );

			setMedia( target, '', '' );
			markDirty();
		} );

		$doc.on( 'click', '[data-v4studio-action="save_dynamic_data"]', function ( event ) {
			event.preventDefault();
			save( $( this ) );
		} );

		// The reset asks first: the request icon reveals Confirm and Cancel, and focus follows.
		function closeBrandReset( $wrap, refocus ) {
			if ( ! $wrap.hasClass( 'is-confirming' ) ) {
				return;
			}

			$wrap.removeClass( 'is-confirming' );

			if ( refocus ) {
				$wrap.find( '[data-v4studio-request-reset]' ).trigger( 'focus' );
			}
		}

		$doc.on( 'click', '.v4studio-brand-reset [data-v4studio-request-reset]', function ( event ) {
			event.preventDefault();
			$( this ).closest( '.v4studio-brand-reset' ).addClass( 'is-confirming' ).find( '[data-v4studio-confirm-brand-reset]' ).trigger( 'focus' );
		} );

		$doc.on( 'click', '.v4studio-brand-reset [data-v4studio-cancel-reset]', function ( event ) {
			event.preventDefault();
			closeBrandReset( $( this ).closest( '.v4studio-brand-reset' ), true );
		} );

		$doc.on( 'keydown', '.v4studio-brand-reset', function ( event ) {
			if ( 'Escape' === event.key && $( this ).hasClass( 'is-confirming' ) ) {
				event.preventDefault();
				closeBrandReset( $( this ), true );
			}
		} );

		// A click anywhere else closes it without moving focus.
		$doc.on( 'click', function ( event ) {
			$( '.v4studio-brand-reset.is-confirming' ).each( function () {
				if ( ! $.contains( this, event.target ) ) {
					closeBrandReset( $( this ), false );
				}
			} );
		} );

		$doc.on( 'click', '[data-v4studio-confirm-brand-reset]', function ( event ) {
			event.preventDefault();
			event.stopPropagation();
			resetToDefaults( $( this ) );
		} );

		// An import that applied Brand Data answers with the stored record: the panel shows it now, without a reload.
		// Only V4 Studio's own import request counts: this site's admin-ajax.php URL, the import action, a success answer.
		$doc.on( 'ajaxSuccess', function ( event, xhr, settings ) {
			var response = xhr && xhr.responseJSON;
			var brand = response && response.success && response.data ? response.data.brand_data : null;
			var ajaxUrl = String( config().ajaxUrl || '' );

			if ( brand && '' !== ajaxUrl && settings && String( settings.url || '' ) === ajaxUrl && /(^|&)action=v4studio_import_bundle(&|$)/.test( String( settings.data || '' ) ) ) {
				showStored( response, brand );
				message( '' );
			}
		} );
	}

	var api = {
		hasPanel: hasPanel,
		collect: collect,
		applySaved: applySaved,
		markDirty: markDirty,
		markClean: markClean,
		startLabelEdit: startLabelEdit,
		commitLabelEdit: commitLabelEdit,
		cancelLabelEdit: cancelLabelEdit,
		setMedia: setMedia,
		save: save,
		resetToDefaults: resetToDefaults,
		init: function () {
			if ( ! hasPanel() ) {
				return false;
			}

			ensureStatusEl();
			savedValues = JSON.stringify( collect() );
			showSave( false );
			bind();

			return true;
		}
	};

	$( function () {
		api.init();
	} );
}( window.jQuery ) );
