/**
 * V4 Studio admin screen.
 *
 * The theme toggle, tabs, the docked admin notices, the backup-stylesheet notice, Restore shipped
 * classes, and Import / Export. The Tokens screen has its own script (tokens.js), which this one
 * tells when an import changed the tokens.
 */
( function ( $ ) {
	'use strict';

	var config = window.v4studioAdmin || {};
	/*
	 * Translations through WordPress's wp.i18n; wp_set_script_translations() loads this plugin's strings for it.
	 * The fallbacks only keep the screen readable if wp.i18n is missing.
	 */
	var wpI18n = ( window.wp && window.wp.i18n ) || {};
	var __ = wpI18n.__ || function ( value ) {
		return value;
	};
	var _n = wpI18n._n || function ( one, many, count ) {
		return 1 === count ? one : many;
	};
	var sprintf = wpI18n.sprintf || function ( format ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;

		return String( format ).replace( /%(\d+\$)?[sd]/g, function ( match, position ) {
			return String( position ? args[ parseInt( position, 10 ) - 1 ] : args[ next++ ] );
		} );
	};
	var themeStorageKey = 'v4studioTheme';
	var topNavIndicatorFrame = 0;

	function nonceForAction( action ) {
		return ( config.nonces || {} )[ action ];
	}

	function text( key, fallback ) {
		return ( config.i18n && config.i18n[ key ] ) || fallback;
	}

	function escapeHtml( value ) {
		return String( value ).replace( /[&<>"']/g, function ( match ) {
			return {
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#039;'
			}[ match ];
		} );
	}

	function post( action, data ) {
		return $.post( config.ajaxUrl, $.extend( { action: 'v4studio_' + action, nonce: nonceForAction( action ) }, data || {} ) );
	}

	function responseMessage( response, fallback ) {
		var data = response && response.data ? response.data : ( response && response.responseJSON && response.responseJSON.data ) || {};

		return data.message || fallback;
	}

	function applyTheme( mode ) {
		var isDark = 'light' !== mode;
		var $root = $( '[data-v4studio-theme-root]' );
		var $toggle = $( '[data-v4studio-theme-toggle]' );
		var $logo = $root.find( '.v4studio-brand img' );

		$( document.documentElement )
			.removeClass( 'v4studio-pre-dark v4studio-pre-light' )
			.toggleClass( 'v4studio-html-dark', isDark )
			.toggleClass( 'v4studio-html-light', ! isDark );
		$root.toggleClass( 'is-dark', isDark ).toggleClass( 'is-light', ! isDark );
		$( document.body ).toggleClass( 'v4studio-admin-dark', isDark ).toggleClass( 'v4studio-admin-light', ! isDark );
		$toggle
			// A toggle keeps one name and says its state with aria-pressed; the tooltip says what a press does.
			.attr( 'aria-pressed', isDark ? 'true' : 'false' )
			.attr( 'aria-label', text( 'darkMode', 'Dark mode' ) )
			.attr( 'data-tooltip', isDark ? text( 'toLight', 'Switch to light mode' ) : text( 'toDark', 'Switch to dark mode' ) );

		if ( $logo.length ) {
			$logo.attr( 'src', isDark ? $logo.data( 'darkLogo' ) : $logo.data( 'lightLogo' ) );
		}

		document.documentElement.classList.add( 'v4studio-theme-ready' );
	}

	function initThemeToggle() {
		var savedTheme = window.localStorage ? localStorage.getItem( themeStorageKey ) : '';
		var mode = 'dark' === savedTheme || 'light' === savedTheme ? savedTheme : 'dark';

		applyTheme( mode );

		$( document ).on( 'click', '[data-v4studio-theme-toggle]', function () {
			var isDark = $( '[data-v4studio-theme-root]' ).hasClass( 'is-dark' );
			var nextMode = isDark ? 'light' : 'dark';

			if ( window.localStorage ) {
				localStorage.setItem( themeStorageKey, nextMode );
			}

			applyTheme( nextMode );
		} );
	}

	function getExternalNoticeDock() {
		var $wrap = $( '.v4studio-wrap' ).first();
		var $dock = $( '.v4studio-external-notice-dock' ).first();

		if ( $dock.length || ! $wrap.length ) {
			return $dock;
		}

		$dock = $( '<div class="v4studio-external-notice-dock"></div>' );
		$dock.insertBefore( $wrap );

		return $dock;
	}

	function moveExternalAdminNotices() {
		var $wrap = $( '.v4studio-wrap' ).first();
		var $dock = getExternalNoticeDock();
		var $notices;

		if ( ! $wrap.length || ! $dock.length ) {
			return;
		}

		$notices = $wrap.find( '.notice, .updated, .error' ).not( '.v4studio-notice, .v4studio-external-notice-dock .notice, .v4studio-external-notice-dock .updated, .v4studio-external-notice-dock .error' );

		if ( $notices.length ) {
			$dock.append( $notices.detach() );
		}

		$dock.toggle( 0 < $dock.children().length );
	}

	function initExternalAdminNoticeRelocation() {
		var observer;
		var target = document.querySelector( '.v4studio-wrap' );

		moveExternalAdminNotices();

		if ( ! target || ! window.MutationObserver ) {
			return;
		}

		observer = new MutationObserver( function () {
			moveExternalAdminNotices();
		} );

		observer.observe( target, { childList: true, subtree: true } );
	}

	function updateTopNavIndicators( animate ) {
		$( '.v4studio-tabs' ).each( function () {
			var $tabs = $( this );
			var $active = $tabs.find( '.v4studio-tab.is-active:visible' ).first();
			var position;
			var indicatorWidth;
			var indicatorY;
			var $header;
			var headerBox;
			var tabsBox;
			var borderWidth;

			if ( ! $active.length ) {
				$tabs.removeClass( 'has-animated-indicator is-indicator-ready' );
				return;
			}

			/*
			 * The row must be the indicator's positioning box BEFORE the tab is measured. position() is relative to the
			 * offset parent, and until has-animated-indicator makes the row position: relative that is an ancestor, so the
			 * first measurement on the wide header came out hundreds of pixels to the right and the next update slid the
			 * line back from there.
			 */
			$tabs.addClass( 'has-animated-indicator' );
			position = $active.position();
			if ( ! position ) {
				return;
			}

			indicatorWidth = Math.max( 12, $active.outerWidth() - 24 );
			if ( ! animate ) {
				$tabs.removeClass( 'is-indicator-ready' );
			}

			/*
			 * On the full-width header the underline sits ON the divider -- the header's own
			 * border-bottom -- rather than tucked under the label.
			 *
			 * Measured rather than nudged by a constant: the gap between the bottom of a tab
			 * and that border is whatever the header's min-height and alignment leave over,
			 * and it moves with the WordPress admin font and the tab's own padding. The
			 * indicator's bottom is aligned to the border's TOP edge, so it rests on the line
			 * instead of straddling it.
			 *
			 * Only the wide header. Below 1200px the header stacks and the row keeps its
			 * existing 10px nudge, and in compact mode the stylesheet hides this indicator
			 * altogether -- the disclosure panel is absolutely positioned and nowhere near
			 * the divider, so the measurement would be meaningless there.
			 */
			indicatorY = position.top + $active.outerHeight() - 2;
			$header = $tabs.closest( '.v4studio-header' );

			if ( window.matchMedia( '(max-width: 1200px)' ).matches ) {
				indicatorY += 10;
			} else if ( $header.length && ! $header.hasClass( 'is-compact' ) ) {
				headerBox = $header[ 0 ].getBoundingClientRect();
				tabsBox = $tabs[ 0 ].getBoundingClientRect();
				borderWidth = parseFloat( window.getComputedStyle( $header[ 0 ] ).borderBottomWidth ) || 0;
				indicatorY = headerBox.bottom - borderWidth - tabsBox.top - 2;
			}

			$tabs
				.css( {
					'--v4studio-tab-indicator-x': ( position.left + 12 ) + 'px',
					'--v4studio-tab-indicator-y': indicatorY + 'px',
					'--v4studio-tab-indicator-width': indicatorWidth + 'px',
					'--v4studio-tab-indicator-opacity': 1
				} )
				.addClass( 'has-animated-indicator' );

			if ( ! animate ) {
				window.requestAnimationFrame( function () {
					$tabs.addClass( 'is-indicator-ready' );
				} );
			}
		} );
	}

	function scheduleTopNavIndicatorUpdate() {
		window.cancelAnimationFrame( topNavIndicatorFrame );
		topNavIndicatorFrame = window.requestAnimationFrame( function () {
			updateTopNavIndicators( true );
		} );
	}

	function initTopNavIndicator() {
		var settleFrame = 0;
		var observer = null;
		var stopSettling;

		/*
		 * The header keeps settling after this first measurement (web fonts, the compact/full layout decision, late
		 * styles), and a later measurement that animated slid the underline across the row on page load. While the page
		 * settles, re-measure WITHOUT animation whenever the row changes size or the fonts arrive; stop at the first
		 * pointer or key input, so a click's slide is never cut short.
		 */
		var settle = function () {
			window.cancelAnimationFrame( settleFrame );
			settleFrame = window.requestAnimationFrame( function () {
				updateTopNavIndicators( false );
			} );
		};

		updateTopNavIndicators( false );
		$( window ).on( 'resize.v4studioTabIndicator', scheduleTopNavIndicatorUpdate );

		if ( document.fonts && document.fonts.ready ) {
			document.fonts.ready.then( settle );
		}

		if ( window.ResizeObserver ) {
			observer = new window.ResizeObserver( settle );
			$( '.v4studio-tabs' ).each( function () {
				observer.observe( this );
			} );
			stopSettling = function () {
				observer.disconnect();
				document.removeEventListener( 'pointerdown', stopSettling, true );
				document.removeEventListener( 'keydown', stopSettling, true );
			};
			document.addEventListener( 'pointerdown', stopSettling, true );
			document.addEventListener( 'keydown', stopSettling, true );
		}
	}

	/* ---------------------------------------------------------------- *
	 * Actions: Restore Shipped Classes, tabs, verify
	 * ---------------------------------------------------------------- */

	/*
	 * start runs only once the action goes ahead (after the confirm, when there is one), so a Cancel leaves the screen
	 * as it was: no "Working..." that nothing clears.
	 */
	function runButton( $button, action, data, confirmText, done, start ) {
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}

		if ( start ) {
			start();
		}

		$button.prop( 'disabled', true );

		post( action, data ).done( function ( response ) {
			done( response && response.success, responseMessage( response, '' ), response && response.data ? response.data : {} );
		} ).fail( function ( xhr ) {
			done( false, responseMessage( xhr, text( 'genericFailed', 'Something went wrong. Nothing was changed.' ) ) );
		} ).always( function () {
			$button.prop( 'disabled', false );
		} );
	}

	/*
	 * The value comparison (check_class_drift) runs after Verify, in the Classes card. Its answer is
	 * information: a class that differs is usually an edit made in Elementor. Restoring V4 Studio's
	 * version is offered for the listed classes, behind a confirmation, and changes no other class.
	 */
	function classDriftLine() {
		var $line = $( '[data-v4studio-class-drift]' );

		if ( ! $line.length ) {
			$line = $( '<p class="v4studio-classes-card-drift" data-v4studio-class-drift role="status" aria-live="polite"></p>' );
			$( '[data-v4studio-restore-classes-status]' ).after( $line );
		}

		return $line;
	}

	/*
	 * The Classes card is class-updates.js's: this page only announces the answers that change its facts.
	 */
	function announce( name, detail ) {
		var event;

		try {
			event = new window.CustomEvent( name, { detail: detail || {} } );
		} catch ( e ) {
			event = document.createEvent( 'CustomEvent' );
			event.initCustomEvent( name, false, false, detail || {} );
		}

		document.dispatchEvent( event );
	}

	/* The backup stylesheet is off: its notice leaves the screen. */
	function removeBackupNotice() {
		$( '[data-v4studio-retirement-notice]' ).slideUp( 150, function () {
			$( this ).remove();
		} );
	}

	function checkClassDrift() {
		var $line = classDriftLine().text( text( 'comparing', 'Comparing class values with V4 Studio\'s definition...' ) );

		post( 'check_class_drift' ).done( function ( response ) {
			var data = response && response.data ? response.data : {};
			var labels = Array.isArray( data.labels ) ? data.labels : [];

			$line.text( data.message || '' );

			if ( response && response.success && labels.length ) {
				$( '<button type="button" class="button v4studio-button-danger" data-v4studio-restore-class-definitions></button>' )
					.text( 1 === labels.length
						? __( 'Restore V4 Studio\'s Version', 'v4studio' )
						/* translators: %d: number of classes. */
						: sprintf( _n( 'Restore V4 Studio\'s Version of This %d', 'Restore V4 Studio\'s Version of These %d', labels.length, 'v4studio' ), labels.length ) )
					.data( 'labels', labels )
					.appendTo( $line.append( ' ' ) );
			}
		} ).fail( function ( xhr ) {
			$line.text( responseMessage( xhr, text( 'compareFailed', 'Could not compare the class values.' ) ) );
		} );
	}

	/*
	 * After a Verify that failed only because classes were changed in Elementor: one line naming them, with
	 * Keep Elementor's Version (V4 Studio's copy follows Elementor) and Restore (Elementor gets V4 Studio's back).
	 */
	function elementorRemovalsLine( removals ) {
		$( '[data-v4studio-elementor-removals]' ).remove();

		if ( ! removals || ! Array.isArray( removals.labels ) || ! removals.labels.length ) {
			return;
		}

		var $line = $( '<p class="v4studio-classes-card-removals" data-v4studio-elementor-removals></p>' ).text( removals.message || '' );

		$( '<button type="button" class="button" data-v4studio-keep-elementor-classes></button>' ).text( text( 'keepElementor', 'Keep Elementor\'s Version' ) ).data( 'labels', removals.labels ).appendTo( $line.append( ' ' ) );
		$( '<button type="button" class="button v4studio-button-danger" data-v4studio-restore-class-definitions></button>' ).text( text( 'restore', 'Restore' ) ).data( 'labels', removals.labels ).appendTo( $line.append( ' ' ) );
		$( '[data-v4studio-restore-classes-status]' ).before( $line );
	}

	/*
	 * After a Verify that found font fallbacks removed earlier (saved opt-outs) that Elementor holds again: one line
	 * naming those classes, with Keep It (V4 Studio manages the declaration again) and Remove It (it is removed from
	 * Elementor). Only those classes are changed.
	 */
	function fontOptoutsLine( optouts ) {
		$( '[data-v4studio-font-optouts]' ).remove();

		if ( ! optouts || ! Array.isArray( optouts.labels ) || ! optouts.labels.length ) {
			return;
		}

		var $line = $( '<p class="v4studio-classes-card-removals" data-v4studio-font-optouts></p>' ).text( optouts.message || '' );

		$( '<button type="button" class="button" data-v4studio-resolve-font-optouts="keep"></button>' ).text( text( 'keepIt', 'Keep It' ) ).data( 'labels', optouts.labels ).appendTo( $line.append( ' ' ) );
		$( '<button type="button" class="button v4studio-button-danger" data-v4studio-resolve-font-optouts="remove"></button>' ).text( text( 'removeIt', 'Remove It' ) ).data( 'labels', optouts.labels ).appendTo( $line.append( ' ' ) );
		$( '[data-v4studio-restore-classes-status]' ).before( $line );
	}

	function initActions() {
		$( document ).on( 'click', '[data-v4studio-resolve-font-optouts]', function () {
			var $button = $( this );
			var choice = String( $button.attr( 'data-v4studio-resolve-font-optouts' ) );
			var labels = $button.data( 'labels' ) || [];
			var $status = $( '[data-v4studio-restore-classes-status]' );
			var names = labels.map( function ( label ) {
				return '.' + label;
			} ).join( ', ' );
			var ask = 'remove' === choice
				? text( 'removeItConfirm', 'Remove the font-family declaration from %s in Elementor? The class then uses its font variable without the fallback. Every other class is left as it is.' )
				: text( 'keepItConfirm', 'Keep the font-family Elementor holds on %s? V4 Studio manages it again and stops reporting it. Every other class is left as it is.' );

			if ( ! labels.length || ! window.confirm( ask.replace( '%s', names ) ) ) {
				return;
			}

			$button.closest( '[data-v4studio-font-optouts]' ).find( 'button' ).prop( 'disabled', true );
			$status.text( text( 'loading', 'Working...' ) );

			post( 'resolve_font_optouts', { labels: labels, choice: choice } ).done( function ( response ) {
				var data = response && response.data ? response.data : {};

				$status.text( responseMessage( response, text( 'optoutsFailed', 'Could not change the font fallback. Nothing was changed.' ) ) );
				fontOptoutsLine( data.font_optouts );

				if ( response && response.success ) {
					// The handler verified again: the card's state follows that result, as after Verify.
					announce( 'v4studio-classes-verified', { ok: !! data.ok, missing: parseInt( data.missing, 10 ) || 0 } );

					if ( data.retire ) {
						removeBackupNotice();
					}
				}
			} ).fail( function ( xhr ) {
				var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : {};

				$status.text( responseMessage( xhr, text( 'optoutsFailed', 'Could not change the font fallback. Nothing was changed.' ) ) );

				if ( undefined !== data.font_optouts ) {
					fontOptoutsLine( data.font_optouts );
				} else {
					$button.closest( '[data-v4studio-font-optouts]' ).find( 'button' ).prop( 'disabled', false );
				}
			} );
		} );

		$( document ).on( 'click', '[data-v4studio-keep-elementor-classes]', function () {
			var $button = $( this );
			var labels = $button.data( 'labels' ) || [];
			var $status = $( '[data-v4studio-restore-classes-status]' );

			if ( ! labels.length || ! window.confirm( text( 'keepConfirm', 'Keep Elementor\'s version of %s? What was removed in Elementor is removed from V4 Studio\'s copy too, and the backup stylesheet stops serving it. Every other class is left as it is.' ).replace( '%s', labels.join( ', ' ) ) ) ) {
				return;
			}

			$button.prop( 'disabled', true );
			$status.text( text( 'loading', 'Working...' ) );

			post( 'keep_elementor_classes', { labels: labels } ).done( function ( response ) {
				var data = response && response.data ? response.data : {};

				$status.text( responseMessage( response, response && response.success ? text( 'kept', 'Kept.' ) : text( 'keepFailed', 'Could not keep Elementor\'s version.' ) ) );

				if ( response && response.success ) {
					$( '[data-v4studio-elementor-removals]' ).remove();

					if ( data.retire ) {
						$( '[data-v4studio-retirement-notice]' ).remove();
					}
				} else {
					$button.prop( 'disabled', false );
				}
			} ).fail( function ( xhr ) {
				$status.text( responseMessage( xhr, text( 'keepFailedNothing', 'Could not keep Elementor\'s version. Nothing was changed.' ) ) );
				$button.prop( 'disabled', false );
			} );
		} );

		$( document ).on( 'click', '[data-v4studio-restore-class-definitions]', function () {
			var $button = $( this );
			var labels = $button.data( 'labels' ) || [];
			var $line = classDriftLine();

			if ( ! window.confirm( ( 1 === labels.length ? text( 'restoreConfirmOne', 'Replace %s in Elementor with V4 Studio\'s version? Changes made to this class in Elementor will be lost. Every other class is left as it is.' ) : text( 'restoreConfirm', 'Replace %s in Elementor with V4 Studio\'s version? Changes made to these classes in Elementor will be lost. Every other class is left as it is.' ) ).replace( '%s', labels.join( ', ' ) ) ) ) {
				return;
			}

			$button.prop( 'disabled', true );

			post( 'restore_class_definitions', { labels: labels } ).done( function ( response ) {
				$line.text( responseMessage( response, response && response.success ? text( 'restored', 'Restored.' ) : text( 'restoreFailed', 'Could not restore the classes.' ) ) );

				if ( response && response.success ) {
					$( '[data-v4studio-elementor-removals]' ).remove();
				}
			} ).fail( function ( xhr ) {
				$line.text( responseMessage( xhr, text( 'restoreFailedNothing', 'Could not restore the classes. Nothing was changed.' ) ) );
				$button.prop( 'disabled', false );
			} );
		} );

		$( document ).on( 'click', '[data-v4studio-restore-classes]', function () {
			var $status = $( '[data-v4studio-restore-classes-status]' );

			runButton( $( this ), 'reset_design_system', { field: 'classes' }, text( 'restoreAllConfirm', 'Restore every class to the version V4 Studio ships with? Changes made to these classes in Elementor will be replaced.' ), function ( ok, message ) {
				$status.text( message || ( ok ? text( 'classesRestored', 'Classes restored.' ) : text( 'restoreFailed', 'Could not restore the classes.' ) ) );
			}, function () {
				// Confirmed: the Details dialog, left open while it asked (data-v4studio-classes-tool-asks), closes now.
				announce( 'v4studio-classes-tool-start' );
				$status.text( text( 'loading', 'Working...' ) );
			} );
		} );

		// Add-only, so it does not ask first: nothing the site has is changed.
		$( document ).on( 'click', '[data-v4studio-add-missing-defaults]', function () {
			var $status = $( '[data-v4studio-restore-classes-status]' );

			$status.text( text( 'loading', 'Working...' ) );
			runButton( $( this ), 'add_missing_defaults', {}, '', function ( ok, message, data ) {
				var verified = data && data.verified ? data.verified : null;

				$status.text( message || ( ok ? text( 'defaultsAdded', 'Missing defaults added.' ) : text( 'defaultsFailed', 'Could not add the missing defaults.' ) ) );

				if ( ok ) {
					$( '[data-v4studio-missing-defaults]' ).remove();
					// The class-value line described the classes before the add; the next Verify writes a new one.
					$( '[data-v4studio-class-drift]' ).remove();

					// The add verified again: the card and the removals line redraw from that result, as after Verify.
					if ( verified ) {
						elementorRemovalsLine( verified.removals );
						fontOptoutsLine( verified.font_optouts );
						announce( 'v4studio-classes-verified', { ok: !! verified.ok, missing: parseInt( verified.missing, 10 ) || 0 } );

						if ( verified.retire ) {
							removeBackupNotice();
						}
					} else if ( data && data.classes && ( ( data.classes.added || [] ).length || ( data.classes.repaired || [] ).length ) ) {
						// Nothing was verified (Elementor could not be read): the card only loses the classes this add created.
						announce( 'v4studio-classes-defaults-added' );
					}
				}
			} );
		} );

		$( '.v4studio-tab' ).on( 'click', function () {
			var tab = $( this ).data( 'tab' );

			$( '.v4studio-tab, .v4studio-panel' ).removeClass( 'is-active' );
			$( this ).addClass( 'is-active' );
			$( '.v4studio-panel[data-panel="' + tab + '"]' ).addClass( 'is-active' );
			updateTopNavIndicators( true );
		} );

		// Dismissing the backup-stylesheet notice hides it for this administrator until its reason changes.
		$( document ).on( 'click', '[data-v4studio-dismiss-backup-notice]', function () {
			$( this ).closest( '[data-v4studio-retirement-notice]' ).remove();
			post( 'dismiss_backup_notice' );
		} );

		// The backup-stylesheet notice's second action opens Classes › Details (class-updates.js), on the Design Tokens tab where the card is.
		$( document ).on( 'click', '[data-v4studio-retirement-notice] [data-tab]', function () {
			$( '.v4studio-tab[data-tab="' + $( this ).data( 'tab' ) + '"]' ).trigger( 'click' );
		} );

		/*
		 * "Verify Now" re-earns the retirement stamp and reports the decision that came back,
		 * including when it is still no: the button asks the server to look again, it does not
		 * grant retirement.
		 */
		$( document ).on( 'click', '[data-v4studio-verify-design-system]', function () {
			var $button = $( this );
			var $notice = $button.closest( '[data-v4studio-retirement-notice]' );
			// The Classes card's Verify reports in the card: it is there whether or not the fallback is on.
			var inCard = ! $notice.length;
			var $status = inCard ? $( '[data-v4studio-restore-classes-status]' ) : $notice.find( '[data-v4studio-retirement-status]' );

			$button.prop( 'disabled', true );
			$status.text( text( 'loading', 'Working...' ) );

			post( 'verify_design_system' ).done( function ( response ) {
				var data = response && response.data ? response.data : {};

				if ( ! response || ! response.success ) {
					$status.text( data.message || text( 'verifyFailed', 'Could not verify.' ) );
					return;
				}

				$status.text( data.message || '' );
				elementorRemovalsLine( data.removals );
				fontOptoutsLine( data.font_optouts );

				// Information only, after Verify has answered: it never changes what Verify decided.
				checkClassDrift();

				if ( inCard ) {
					announce( 'v4studio-classes-verified', { ok: !! data.ok, missing: parseInt( data.missing, 10 ) || 0 } );

					// The backup-stylesheet notice at the top of the screen is out of date once the backup is off.
					if ( data.retire ) {
						removeBackupNotice();
					}

					if ( ! data.retire && data.reason ) {
						$status.text( ( data.message || '' ) + ' ' + String( data.reason ).split( ' | ' ).join( ' ' ) );
					}
					return;
				}

				if ( data.retire ) {
					removeBackupNotice();
					return;
				}

				var $reason = $notice.find( '[data-v4studio-retirement-reason]' ).empty();

				String( data.reason || '' ).split( ' | ' ).forEach( function ( line ) {
					if ( line.trim() ) {
						$( '<li>' ).text( line.trim() ).appendTo( $reason );
					}
				} );
				$reason.closest( 'details' ).prop( 'open', true );
			} ).fail( function ( xhr ) {
				// A 409 says Elementor's Atomic Editor is off, and what to do.
				$status.text( responseMessage( xhr, text( 'verifyFailed', 'Could not verify.' ) ) );
			} ).always( function () {
				$button.prop( 'disabled', false );
			} );
		} );
	}

	/* ---------------------------------------------------------------- *
	 * Import / Export
	 * ---------------------------------------------------------------- */

	function checkedSections( selector ) {
		var sections = $( selector + ' input:checked' ).map( function () {
			return String( $( this ).val() );
		} ).get();

		return sections.length ? sections : [ 'all' ];
	}

	function initImportExport() {
		/* The export response carries the file; download it without leaving the page. */
		$( document ).ajaxSuccess( function ( event, xhr, settings ) {
			var data = xhr.responseJSON && xhr.responseJSON.success ? xhr.responseJSON.data : null;

			if ( ! data || ! data.payload || -1 === String( settings.data || '' ).indexOf( 'action=v4studio_export_bundle' ) ) {
				return;
			}

			var blob = new window.Blob( [ JSON.stringify( data.payload, null, 2 ) ], { type: 'application/json' } );
			var link = document.createElement( 'a' );

			link.href = window.URL.createObjectURL( blob );
			link.download = data.filename || 'v4-studio-export.json';
			document.body.appendChild( link );
			link.click();
			link.remove();
			window.setTimeout( function () {
				window.URL.revokeObjectURL( link.href );
			}, 1000 );
		} );

		// Import Selected is shown once there is a file to import, like the other buttons that apply edits.
		$( document ).on( 'change', '[data-v4studio-import-file]', function () {
			var file = this.files && this.files[ 0 ];

			$( '[data-v4studio-import-file-name]' ).text( file ? file.name : text( 'noFile', 'No file selected' ) );
			$( '[data-v4studio-import]' ).prop( 'hidden', ! file );
		} );

		$( document ).on( 'click', '[data-v4studio-export]', function () {
			var $button = $( this );
			var $status = $( '[data-v4studio-export-status]' );

			$status.text( text( 'preparingExport', 'Preparing export...' ) );
			$button.prop( 'disabled', true );

			post( 'export_bundle', { sections: checkedSections( '[data-v4studio-export-sections]' ) } ).done( function ( response ) {
				var data = response && response.data ? response.data : {};

				$status.text( response && response.success ? exportSummary( data.summary ) : ( data.message || text( 'exportFailed', 'Export failed.' ) ) );
			} ).fail( function ( xhr ) {
				$status.text( responseMessage( xhr, text( 'exportFailed', 'Export failed.' ) ) );
			} ).always( function () {
				$button.prop( 'disabled', false );
			} );
		} );

		$( document ).on( 'click', '[data-v4studio-import]', function () {
			var $button = $( this );
			var $status = $( '[data-v4studio-import-status]' );
			var input = $( '[data-v4studio-import-file]' ).get( 0 );
			var file = input && input.files ? input.files[ 0 ] : null;
			var reader;

			if ( ! file ) {
				$status.text( text( 'chooseFile', 'Choose a JSON export file first.' ) );
				return;
			}

			// The server's limit, checked before the file is read.
			if ( file.size > 10 * 1024 * 1024 ) {
				$status.text( text( 'fileTooLarge', 'The uploaded JSON file exceeds the 10 MB import limit.' ) );
				return;
			}

			if ( ! window.confirm( text( 'importConfirm', 'Apply the values in this file to Elementor now? Values that do not pass the checks are left out.' ) ) ) {
				return;
			}

			$status.text( text( 'readingFile', 'Reading file...' ) );
			$button.prop( 'disabled', true );
			reader = new window.FileReader();
			reader.onerror = function () {
				$status.text( text( 'readFailed', 'Could not read this file.' ) );
				$button.prop( 'disabled', false );
			};
			reader.onload = function () {
				$status.text( text( 'importing', 'Importing...' ) );

				post( 'import_bundle', { payload: String( reader.result || '' ), sections: checkedSections( '[data-v4studio-import-sections]' ) } ).done( function ( response ) {
					var data = response && response.data ? response.data : {};
					var rejected = data.summary && data.summary.variables && Array.isArray( data.summary.variables.rejected ) ? data.summary.variables.rejected : [];

					$status.text( data.message || ( response && response.success ? text( 'imported', 'Imported.' ) : text( 'importFailed', 'Import failed.' ) ) );
					$status.nextAll( '.v4studio-import-rejected' ).remove();

					// The values left out, listed under the status line (a list cannot sit inside the <p>).
					if ( rejected.length ) {
						$( '<ul class="v4studio-import-rejected">' ).html( rejected.slice( 0, 50 ).map( function ( item ) {
							return '<li><code>' + escapeHtml( item.name ) + '</code> ' + escapeHtml( item.message ) + '</li>';
						} ).join( '' ) ).insertAfter( $status );
					}

					// The Tokens screen now shows what the import applied (tokens.js).
					if ( response && response.success && Array.isArray( data.rows ) && data.revision && window.V4StudioTokens ) {
						window.V4StudioTokens.load( data.rows, data.revision );
					}
				} ).fail( function ( xhr ) {
					$status.text( responseMessage( xhr, text( 'importFailed', 'Import failed.' ) ) );
				} ).always( function () {
					$button.prop( 'disabled', false );
				} );
			};
			reader.readAsText( file );
		} );
	}

	/* "Exported 143 design tokens." from the export's summary count. */
	function exportSummary( summary ) {
		var count = summary && 'number' === typeof summary.variables ? summary.variables : null;

		/* translators: %d: number of design tokens. */
		return null === count ? __( 'Exported.', 'v4studio' ) : sprintf( _n( 'Exported %d design token.', 'Exported %d design tokens.', count, 'v4studio' ), count );
	}

	/*
	 * Tooltips: one card (admin.css), appended to <body> so no
	 * row or panel that clips its contents can cut it off. It is aria-hidden and never takes focus: the same
	 * text reaches screen readers as the control's name or description.
	 *
	 * - [data-tooltip] holds the text; data-tooltip-disabled replaces it while the trigger is disabled. It
	 *   opens while a mouse pointer rests on that element, or keyboard focus is in it (a group of fields, or
	 *   the control itself); the innermost one wins. A table column's help is its header label's tooltip,
	 *   and that label takes keyboard focus; the row fields under it carry none.
	 * - Hover waits HOVER_DELAY before opening, unless a tooltip showed a moment ago; keyboard focus opens at
	 *   once. Focus that follows a mouse press or a tap opens nothing, nor does a touch "hover".
	 * - None opens while a dropdown list or a colour picker is open, and opening a dropdown closes it. A
	 *   click closes it until the pointer moves on; an open accordion item shows none (its header says it).
	 * - data-tooltip-placement="right" puts it beside its trigger, or on the left when there is no room,
	 *   or above when neither fits; otherwise it sits above, or below when there is no room. It is kept
	 *   inside the window. Escape hides it; scrolling and resizing hide it, or move it with a focused control.
	 *
	 * With this script on the page the CSS bubbles (data-tooltip ::after) stand down (admin.css).
	 */
	function initBodyTooltips() {
		var HOVER_DELAY = 400;
		var WARM = 300;
		var $tip = $();
		var anchor = null;
		var timer = null;
		var hiddenAt = 0;
		var pointerFocus = false;
		var touch = false;
		var quietFrom = null;
		var triggers = '.v4studio-wrap [data-tooltip]';

		var hide = function () {
			window.clearTimeout( timer );
			timer = null;

			if ( $tip.length ) {
				hiddenAt = Date.now();
			}

			$tip.remove();
			$tip = $();
			anchor = null;
		};

		// An open dropdown list or colour picker owns the space around it.
		var blocked = function () {
			return !! document.querySelector( '[data-v4studio-select-menu], .v4studio-color-control.is-open' );
		};

		var space = function ( name ) {
			return parseFloat( window.getComputedStyle( document.documentElement ).getPropertyValue( name ) ) || 0;
		};

		var place = function ( rect, placement ) {
			var edge = space( '--v4studio-space-2' );
			var beside = space( '--v4studio-space-3' );
			var width = $tip.outerWidth();
			var height = $tip.outerHeight();
			var left;
			var top;
			var side;

			if ( 'right' === placement ) {
				side = 'is-right';
				left = rect.right + beside;

				if ( left + width > window.innerWidth - edge ) {
					side = 'is-left';
					left = rect.left - beside - width;
				}

				if ( left >= edge ) {
					top = rect.top + rect.height / 2 - height / 2;
					$tip.addClass( side );

					return { top: Math.max( edge, Math.min( top, window.innerHeight - height - edge ) ), left: left };
				}
			}

			top = rect.top - height - edge;

			if ( top < edge ) {
				top = rect.bottom + edge;
				$tip.addClass( 'is-below' );
			}

			return {
				top: Math.max( edge, Math.min( top, window.innerHeight - height - edge ) ),
				left: Math.max( edge, Math.min( rect.left + rect.width / 2 - width / 2, window.innerWidth - width - edge ) )
			};
		};

		var show = function ( element, text, placement ) {
			if ( element === anchor && $tip.length ) {
				return;
			}

			hide();

			if ( ! text || blocked() || 'true' === $( element ).attr( 'aria-expanded' ) ) {
				return;
			}

			anchor = element;
			$tip = $( '<div class="v4studio-tooltip" aria-hidden="true"></div>' ).text( text ).appendTo( document.body );
			// A long list (Brand Data's sample fields) wraps at a wider measure.
			$tip.toggleClass( 'is-wide', 'wide' === $( element ).attr( 'data-tooltip-size' ) );
			$tip.css( place( element.getBoundingClientRect(), placement ) );
		};

		var showTrigger = function ( trigger ) {
			var $trigger = $( trigger );
			var text = $trigger.is( ':disabled' ) && $trigger.attr( 'data-tooltip-disabled' ) ? $trigger.attr( 'data-tooltip-disabled' ) : $trigger.attr( 'data-tooltip' );

			show( trigger, String( text || '' ), $trigger.attr( 'data-tooltip-placement' ) );
		};

		// Straight away when a tooltip is showing or has just gone, so moving along a row of them is not slow.
		var hoverTrigger = function ( trigger ) {
			window.clearTimeout( timer );

			if ( $tip.length || Date.now() - hiddenAt < WARM ) {
				showTrigger( trigger );
				return;
			}

			timer = window.setTimeout( function () {
				timer = null;
				showTrigger( trigger );
			}, HOVER_DELAY );
		};

		// What the pointer and keyboard last did: a tap or a press is not keyboard focus, a touch is not a hover.
		document.addEventListener( 'pointerdown', function ( event ) {
			pointerFocus = true;
			touch = 'mouse' !== event.pointerType;
		}, true );
		document.addEventListener( 'pointerover', function ( event ) {
			touch = 'mouse' !== event.pointerType;
		}, true );
		document.addEventListener( 'mousedown', function () {
			pointerFocus = true;
		}, true );
		document.addEventListener( 'keydown', function () {
			pointerFocus = false;
		}, true );

		$( 'html' ).addClass( 'v4studio-body-tooltips' );
		$( document ).on( 'mouseenter', triggers, function ( event ) {
			if ( ! touch && ! quietFrom && $( event.target ).closest( '[data-tooltip]' )[ 0 ] === this ) {
				hoverTrigger( this );
			}
		} ).on( 'mouseleave', triggers, function ( event ) {
			// Back out into an enclosing trigger: that one's tooltip again.
			var outer = event.relatedTarget ? $( event.relatedTarget ).closest( triggers )[ 0 ] : null;

			if ( timer && ! anchor ) {
				window.clearTimeout( timer );
				timer = null;
			}

			if ( this !== anchor ) {
				return;
			}

			if ( outer && outer !== this && $.contains( outer, this ) ) {
				showTrigger( outer );
			} else {
				hide();
			}
		} ).on( 'click', function ( event ) {
			// A click is the user acting: no tooltip until the pointer moves away from where it was. Only a
			// real pointer click (detail > 0) waits for a move; a keyboard-made click has no pointer to move.
			hide();
			quietFrom = event.originalEvent && event.originalEvent.detail ? { x: event.clientX, y: event.clientY } : null;
		} ).on( 'mousemove', function ( event ) {
			if ( quietFrom && Math.abs( event.clientX - quietFrom.x ) + Math.abs( event.clientY - quietFrom.y ) > 4 ) {
				quietFrom = null;
			}
		} ).on( 'focusin', function ( event ) {
			var trigger = $( event.target ).closest( triggers )[ 0 ];

			if ( trigger && ! pointerFocus ) {
				showTrigger( trigger );
			} else if ( $tip.length && anchor !== trigger ) {
				hide();
			}
		} ).on( 'focusout', function ( event ) {
			// Focus moving within the same group keeps its tooltip.
			if ( anchor && ! ( event.relatedTarget && $.contains( anchor, event.relatedTarget ) ) ) {
				hide();
			}
		} ).on( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && $tip.length ) {
				hide();
			}
		} ).on( 'v4studio:select-opening', hide );
		// Tabbing to a control off screen scrolls it into view: its tooltip follows. A hover one closes.
		$( window ).on( 'scroll resize', function () {
			if ( anchor && ( anchor === document.activeElement || $.contains( anchor, document.activeElement ) ) ) {
				$tip.removeClass( 'is-right is-left is-below' ).css( place( anchor.getBoundingClientRect(), $( anchor ).attr( 'data-tooltip-placement' ) ) );
			} else {
				hide();
			}
		} );
	}

	$( function () {
		initTopNavIndicator();
		initThemeToggle();
		initExternalAdminNoticeRelocation();
		initActions();
		initImportExport();
		initBodyTooltips();
	} );
}( jQuery ) );
