/**
 * Responsive main navigation: the plugin's tab row collapses to a disclosure menu when it does not
 * fit (see below). A no-op when the header markup is absent.
 *
 * WHY THIS IS NOT A BREAKPOINT
 * The width at which the desktop tab row stops fitting is not a property of the viewport. It
 * moves with the WordPress sidebar (160px expanded / 36px folded / 0 below 782px), the browser
 * zoom level, the site language and the length of each translated tab label. A single media query
 * cannot express that.
 *
 * So this asks the layout instead of predicting it: lay the nav out inline, and if the tabs
 * occupy more than one row, they did not fit. That is the actual condition, and it needs no
 * constants. The stylesheet's job is only to make "did not fit" mean "wrapped" rather than
 * "overflowed the page" — see the flex declarations on .v4studio-tabs in admin.css.
 *
 * The menu button also takes over wherever the full header would STACK (the narrow-screen
 * stylesheet puts the tab row on its own line under the logo). Asked of the layout too: with the
 * menu off, does the row start below the logo? A stacked header is never shown; the menu is.
 *
 * The measurement removes .is-compact, reads offsetTop, and restores the class synchronously
 * inside one task. The browser paints at the end of a task, not in the middle of one, so no
 * intermediate state is ever shown. Layout is forced twice per resize, throttled to one
 * animation frame.
 *
 * NO jQUERY. This runs independently of the admin script and touches nothing it owns. The
 * sliding indicator is suppressed by CSS in compact mode rather than coordinated with here.
 */
( function () {
	'use strict';

	var HEADER_SELECTOR = '.v4studio-header';
	var COMPACT = 'is-compact';
	var OPEN = 'is-nav-open';
	var MEASURING = 'is-measuring';

	function init() {
		initHeaderNav();
	}

	function initHeaderNav() {
		var header = document.querySelector( HEADER_SELECTOR );

		if ( ! header ) {
			return;
		}

		var nav = header.querySelector( '.v4studio-tabs' );
		var toggle = header.querySelector( '[data-v4studio-nav-toggle]' );

		if ( ! nav || ! toggle ) {
			return;
		}

		var frame = 0;
		var lastWidth = -1;

		addMenuLinks();

		/*
		 * The admin script switches the three tabs client-side without a page load, so aria-current
		 * would otherwise report whatever PHP rendered rather than where the user actually is.
		 * This keeps it in step with whatever the admin script marked .is-active, without
		 * either side knowing about the other.
		 *
		 * This used to maintain a visible section indicator too. That was removed on request;
		 * aria-current is what remains, and it is the half that assistive technology reads.
		 */
		function syncActive() {
			var tabs = nav.querySelectorAll( '.v4studio-tab' );
			var active = nav.querySelector( '.v4studio-tab.is-active' );
			var i;

			for ( i = 0; i < tabs.length; i++ ) {
				if ( tabs[ i ] === active ) {
					tabs[ i ].setAttribute( 'aria-current', 'true' );
				} else {
					tabs[ i ].removeAttribute( 'aria-current' );
				}
			}
		}

		/*
		 * The header's links (Wireframe Library) are the menu's last items while the header is compact,
		 * so a compact header is one row. A copy of each link goes at the end of the menu;
		 * admin.css shows the copy only in compact mode and the original only outside it, so exactly one is in
		 * the tab order and the accessibility tree at a time, and neither counts in the fit test (rowCount()
		 * reads .v4studio-tab). Any header that shows .v4studio-header-links gets the same.
		 */
		function addMenuLinks() {
			var links = header.querySelectorAll( '.v4studio-header-links a[href]' );
			var i;
			var copy;

			if ( nav.querySelector( '[data-v4studio-nav-menu-link]' ) ) {
				return;
			}

			for ( i = 0; i < links.length; i++ ) {
				copy = links[ i ].cloneNode( true );
				copy.removeAttribute( 'id' );
				copy.className = 'button v4studio-nav-menu-link';
				copy.setAttribute( 'data-v4studio-nav-menu-link', '' );
				nav.appendChild( copy );
			}
		}

		/**
		 * Whether the full header, laid out as the stylesheet would show it, puts the tab row on a
		 * line of its own under the logo. Read with .is-compact removed and BEFORE .is-measuring
		 * pins the header to one row.
		 */
		function isStacked() {
			var brand = header.querySelector( '.v4studio-brand' );
			var actions = header.querySelector( '.v4studio-header-actions' ) || nav;
			var brandBox = brand ? brand.getBoundingClientRect() : null;

			// A logo that is not laid out (hidden, or no layout at all) says nothing about stacking.
			if ( ! brandBox || brandBox.height <= 0 ) {
				return false;
			}

			return actions.getBoundingClientRect().top >= brandBox.bottom - 1;
		}

		/** Distinct vertical offsets of the tab buttons == the number of rows they occupy. */
		function rowCount() {
			var tabs = nav.querySelectorAll( '.v4studio-tab' );
			var tops = [];
			var i;
			var top;

			for ( i = 0; i < tabs.length; i++ ) {
				top = Math.round( tabs[ i ].offsetTop );

				if ( tops.indexOf( top ) === -1 ) {
					tops.push( top );
				}
			}

			return tops.length;
		}

		function setOpen( open ) {
			header.classList.toggle( OPEN, open );
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		}

		function isOpen() {
			return header.classList.contains( OPEN );
		}

		/*
		 * Measured with .is-compact removed, so the answer never depends on the mode we are
		 * currently in. That is what stops the two modes oscillating at the threshold.
		 *
		 * .is-measuring additionally pins the header to a single row for the read. Below 1200px
		 * the stylesheet stacks the header into a column, which gives the tab row the full width
		 * and makes it fit again -- without this the mode went compact, back to the stacked
		 * header around 1150-1200px, then compact again below it.
		 */
		function focusSafely( el ) {
			if ( el && el.focus ) {
				try {
					el.focus();
				} catch ( e ) {}
			}
		}

		function recompute() {
			var wasCompact = header.classList.contains( COMPACT );

			/*
			 * Read the focus BEFORE measuring. Measuring removes .is-compact, which hides the
			 * menu button, and the forced style recalc that follows drops focus to <body> then
			 * and there -- so asking afterwards always answers "body" and the transfer below
			 * would never fire.
			 */
			var active = document.activeElement;
			var focusWasInNav = !! active && nav.contains( active );
			var focusWasOnToggle = active === toggle;

			header.classList.remove( COMPACT );

			var stacked = isStacked();

			header.classList.add( MEASURING );

			var fits = ! stacked && rowCount() <= 1;

			header.classList.remove( MEASURING );
			header.classList.toggle( COMPACT, ! fits );

			/*
			 * A mode change hides exactly one of these two controls. Whichever one the user was
			 * on, focus lands on <body> -- keyboard position is lost mid-page and the next Tab
			 * restarts from the top of the document. Focus moves ONLY when the element that had
			 * it is the element being hidden; a focus anywhere else on the page is left alone,
			 * so an ordinary resize never steals it.
			 */
			if ( ! fits && focusWasInNav ) {
				focusSafely( toggle );
			} else if ( fits && focusWasOnToggle ) {
				focusSafely( nav.querySelector( '.v4studio-tab.is-active' ) || nav.querySelector( '.v4studio-tab' ) );
			}

			// Leaving compact mode must not strand an expanded panel or a stale aria state.
			if ( fits ) {
				if ( wasCompact && isOpen() ) {
					setOpen( false );
				} else {
					toggle.setAttribute( 'aria-expanded', 'false' );
					header.classList.remove( OPEN );
				}
			}
		}

		/*
		 * Switching modes changes the header's HEIGHT, which re-notifies the ResizeObserver that
		 * asked for the switch. Acting on that echo lets the two modes fight, and the winner is
		 * whichever notification the browser drops when it reports an undelivered-notification
		 * loop -- so the nav settles inline-and-wrapped as readily as compact.
		 *
		 * Fit depends only on the header's inline size, and our own mutation never changes it.
		 * Ignoring notifications that leave the width unchanged breaks the loop at the source
		 * rather than damping it. Callers with a non-width reason to re-measure pass force.
		 */
		function schedule( force ) {
			var width = Math.round( header.getBoundingClientRect().width );

			if ( ! force && width === lastWidth ) {
				return;
			}

			lastWidth = width;

			/*
			 * requestAnimationFrame does not run while the document is hidden, so this path
			 * serves the window-resize fallback below, which does still fire when hidden.
			 * ResizeObserver notifications are delivered during the rendering steps, which are
			 * themselves suspended while hidden -- so RO simply reports the accumulated change
			 * on the first rendering step after the page becomes visible again. Nothing is
			 * painted while hidden, so measuring synchronously here cannot flicker.
			 */
			if ( document.hidden ) {
				recompute();

				return;
			}

			if ( frame ) {
				return;
			}

			frame = window.requestAnimationFrame( function () {
				frame = 0;
				recompute();
			} );
		}

		toggle.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			event.stopPropagation();
			setOpen( ! isOpen() );
		} );

		// Choosing a destination closes the panel. Capture-phase on the nav so it runs whether
		// the destination is a real link or one of the JS-switched buttons.
		nav.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( '.v4studio-tab, [data-v4studio-nav-menu-link]' ) && isOpen() ) {
				setOpen( false );

				/*
				 * Closing the panel hides the destination that was just chosen. The three
				 * tabs switch client-side without a page load, so there is no new
				 * document to take focus and it would otherwise fall to <body>.
				 *
				 * Focus goes to the menu button rather than into the newly shown panel: the
				 * button is the control that opened this, it is adjacent in the tab order, and
				 * its own label already reports the section that was just chosen. Moving focus
				 * into the panel content would skip whatever sits between them.
				 */
				focusSafely( toggle );
			}
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key && isOpen() ) {
				setOpen( false );
				toggle.focus();
			}
		} );

		/*
		 * Dismissal is bound on click, not mousedown/pointerdown: a pointerdown-dismiss closes
		 * the panel before the click resolves, and the click then lands on whatever is now under
		 * the pointer. This is an anchored disclosure with no overlay, so there is nothing to
		 * shield and nothing to accidentally activate.
		 */
		document.addEventListener( 'click', function ( event ) {
			if ( isOpen() && ! nav.contains( event.target ) && ! toggle.contains( event.target ) ) {
				setOpen( false );
			}
		} );

		if ( window.ResizeObserver ) {
			new window.ResizeObserver( function () {
				schedule( false );
			} ).observe( header );
		} else {
			window.addEventListener( 'resize', function () {
				schedule( false );
			} );
		}

		/*
		 * Belt and braces for the suspended-rendering case above: recompute on the transition
		 * back to visible rather than relying on RO to report a size change it observed while
		 * the rendering steps were stopped.
		 */
		document.addEventListener( 'visibilitychange', function () {
			if ( ! document.hidden ) {
				schedule( true );
			}
		} );

		// Webfonts change tab widths after first layout, which changes whether they fit.
		if ( document.fonts && document.fonts.ready && document.fonts.ready.then ) {
			document.fonts.ready.then( function () {
				schedule( true );
			} );
		}

		/*
		 * attributeFilter is 'class' and the callback writes aria-current, so the observer
		 * cannot retrigger itself.
		 */
		if ( window.MutationObserver ) {
			new window.MutationObserver( syncActive ).observe( nav, {
				subtree: true,
				attributes: true,
				attributeFilter: [ 'class' ]
			} );
		}

		syncActive();

		/*
		 * Seed the width the guard compares against, so "unchanged width does not re-measure"
		 * holds from the very first notification rather than from the second. Without this the
		 * first observation always re-measures, which is harmless but makes the guard's contract
		 * depend on how the first measurement was reached.
		 */
		lastWidth = Math.round( header.getBoundingClientRect().width );
		recompute();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
