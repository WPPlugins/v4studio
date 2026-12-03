/**
 * Update Changed Classes (Classes card): the preview list, the update and its undo.
 *
 * The server decides everything (Class_Update_Service); this renders its rows, sends only the ticked class names
 * with the revision the list was built on, and shows the answer. Rows the server ticks are ticked; nothing else is.
 */
( function () {
	'use strict';

	var config = window.v4studioClassUpdates;

	if ( ! config || ! document.querySelector ) {
		return;
	}

	var i18n = config.i18n || {};
	/*
	 * Counted strings go through WordPress's wp.i18n._n, so each language gets its own plural forms
	 * (wp_set_script_translations() loads them). The fallback only keeps English readable without wp.i18n.
	 */
	var _n = ( window.wp && window.wp.i18n && window.wp.i18n._n ) || function ( one, many, count ) {
		return 1 === count ? one : many;
	};
	var __ = ( window.wp && window.wp.i18n && window.wp.i18n.__ ) || function ( text ) {
		return text;
	};
	var revision = '';
	var lastUndo = null;

	function format( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;

		return String( text || '' ).replace( /%(?:(\d+)\$)?[sd]/g, function ( match, position ) {
			var value = position ? args[ parseInt( position, 10 ) - 1 ] : args[ next++ ];

			return undefined === value ? match : String( value );
		} );
	}

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );

		Object.keys( attrs || {} ).forEach( function ( key ) {
			if ( 'text' === key ) {
				node.textContent = attrs[ key ];
			} else if ( 'className' === key ) {
				node.className = attrs[ key ];
			} else if ( false !== attrs[ key ] && null !== attrs[ key ] ) {
				node.setAttribute( key, true === attrs[ key ] ? '' : attrs[ key ] );
			}
		} );

		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( 'string' === typeof child ? document.createTextNode( child ) : child );
			}
		} );

		return node;
	}

	function post( action, params ) {
		var body = new window.FormData();

		body.append( 'action', 'v4studio_' + action );
		body.append( 'nonce', ( config.nonces || {} )[ action ] || '' );

		Object.keys( params || {} ).forEach( function ( key ) {
			var value = params[ key ];

			if ( Array.isArray( value ) ) {
				value.forEach( function ( item ) {
					body.append( key + '[]', item );
				} );
			} else {
				body.append( key, value );
			}
		} );

		return window.fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
			return response.json().catch( function () {
				return { success: false, data: { message: i18n.failed } };
			} ).then( function ( json ) {
				return { status: response.status, json: json || {} };
			} );
		} );
	}

	function adoptRevision( data ) {
		if ( data && data.revisions && 'string' === typeof data.revisions.classes_source ) {
			revision = data.revisions.classes_source;
		}
	}

	function variantName( change ) {
		var parts = [];

		if ( change.state ) {
			parts.push( ':' + change.state );
		}

		if ( change.media ) {
			parts.push( '@media ' + change.media );
		}

		return parts.join( ' ' );
	}

	function declarations( map ) {
		return Object.keys( map || {} ).map( function ( property ) {
			return property + ': ' + map[ property ];
		} ).join( '; ' );
	}

	function describe( change ) {
		var where = variantName( change );
		var text;

		if ( 'add_variant' === change.kind ) {
			return format( i18n.addVariant, where ) + ' ' + format( i18n.with, declarations( change.declarations ) );
		}

		if ( 'remove_variant' === change.kind ) {
			return format( i18n.removeVariant, where );
		}

		if ( 'change' === change.kind ) {
			text = format( i18n.change, change.property, change.from, change.to );
		} else if ( 'add' === change.kind ) {
			text = format( i18n.add, change.property, change.to );
		} else {
			text = format( i18n.remove, change.property, change.from );
		}

		return where ? where + ' ' + text : text;
	}

	function changeList( row ) {
		return el( 'ul', { className: 'v4studio-class-updates-changes' }, ( row.changes || [] ).map( function ( change ) {
			return el( 'li', { text: describe( change ) } );
		} ) );
	}

	function note( text ) {
		return el( 'p', { className: 'v4studio-class-updates-note', text: text } );
	}

	function rowNote( row ) {
		// An earlier release's class kept in Elementor (fix list item 9): no change list, since the earlier definition is never shown.
		if ( row.earlier && row.released && row.released.length ) {
			/* translators: %s: release number, such as 1.0.0. */
			return note( format( i18n.earlierRelease || __( 'From V4 Studio %s, kept from before this install. Updating gives it this version\'s definition.', 'v4studio' ), row.released[ row.released.length - 1 ] ) );
		}

		if ( 'update' === row.group ) {
			return row.released && row.released.length ? note( format( i18n.released, row.released[ row.released.length - 1 ] ) ) : note( i18n.unknown );
		}

		if ( 'needs_tokens' === row.reason ) {
			return note( format( i18n.needsTokens, ( row.needs || [] ).join( ', ' ) ) );
		}

		return note( ( i18n.reasons || {} )[ row.reason ] || '' );
	}

	function group( key, title, rows, id ) {
		var headingId = id + '-' + key;
		var list = el( 'ul', { className: 'v4studio-class-updates-list' } );
		var section = el( 'section', { className: 'v4studio-class-updates-group is-' + key, 'aria-labelledby': headingId }, [
			el( 'h4', { id: headingId, text: format( i18n.heading, title, rows.length ) } ),
		] );

		if ( ! rows.length ) {
			section.appendChild( el( 'p', { className: 'v4studio-class-updates-note', text: i18n.none } ) );
			return section;
		}

		rows.forEach( function ( row ) {
			var name = el( 'code', { text: '.' + row.label } );
			var head = 'update' === key
				? el( 'label', { className: 'v4studio-class-updates-row-head' }, [
					el( 'input', { type: 'checkbox', value: row.label, checked: !! row.ticked, 'data-v4studio-class-update-pick': true } ),
					name,
				] )
				: el( 'div', { className: 'v4studio-class-updates-row-head' }, [ name ] );

			list.appendChild( el( 'li', { className: 'v4studio-class-updates-row' }, [ head, rowNote( row ), changeList( row ) ] ) );
		} );

		section.appendChild( list );

		return section;
	}

	function panel() {
		return document.querySelector( '[data-v4studio-class-updates]' );
	}

	function panelOpen() {
		var box = panel();

		return !! ( box && ! box.hidden );
	}

	// The Review control that is showing: the card's Review updates link (when this version has optional updates), else the Details dialog's button.
	function opener() {
		return Array.prototype.filter.call( document.querySelectorAll( '[data-v4studio-update-classes]' ), function ( button ) {
			return ! button.hidden;
		} )[ 0 ] || null;
	}

	function setStatus( container, text ) {
		var status = container.querySelector( '[data-v4studio-class-updates-status]' );

		if ( status ) {
			status.textContent = text || '';
		}
	}

	/*
	 * While a Classes card action waits on the server, the button that shows it carries a spinner and a "...ing" label
	 * (aria-busy), every other button in the card is disabled, and an open panel shows a moving bar (is-busy; while
	 * the list loads, is-loading and placeholder rows). Presentation only: each action's messages are unchanged.
	 * A Details tool runs after the dialog closes, so the card's Details button shows its wait.
	 */
	var busy = null;
	var lend = null;

	function cardRoot() {
		return document.querySelector( '.v4studio-classes-card' );
	}

	function shownButton( trigger ) {
		var dialog = document.getElementById( 'v4studio-classes-dialog' );
		var root = cardRoot();

		if ( dialog && dialog.contains( trigger ) && root ) {
			return root.querySelector( '[data-v4studio-classes-details]' ) || trigger;
		}

		return trigger;
	}

	function busyLive() {
		var root = cardRoot();
		var live = root ? root.querySelector( '[data-v4studio-classes-busy-live]' ) : null;

		if ( root && ! live ) {
			live = el( 'p', { className: 'screen-reader-text', 'aria-live': 'polite', 'data-v4studio-classes-busy-live': true } );
			root.appendChild( live );
		}

		return live;
	}

	function startBusy( button, label, mode, keep ) {
		var root = cardRoot();
		var box = panel();
		var live = busyLive();

		if ( busy || ! button ) {
			return false;
		}

		busy = { button: button, label: button.textContent, disabled: [], box: box && ! box.hidden ? box : null };
		// A label that is not localized falls back to the button's own words, with the spinner.
		label = label || busy.label;

		Array.prototype.forEach.call( root ? root.querySelectorAll( 'button' ) : [], function ( other ) {
			if ( other !== button && other !== keep && ! other.disabled ) {
				other.disabled = true;
				busy.disabled.push( other );
			}
		} );

		button.setAttribute( 'aria-busy', 'true' );
		button.textContent = '';
		button.appendChild( el( 'span', { className: 'v4studio-busy-spinner', 'aria-hidden': 'true' } ) );
		button.appendChild( document.createTextNode( label ) );

		if ( busy.box ) {
			busy.box.classList.add( 'is-busy' );
			busy.box.setAttribute( 'aria-busy', 'true' );

			if ( 'load' === mode ) {
				busy.box.classList.add( 'is-loading' );
			}
		}

		if ( live ) {
			live.textContent = i18n.pleaseWait ? label + ' ' + i18n.pleaseWait : label;
		}

		return true;
	}

	function endBusy() {
		var done = busy;
		var live = busyLive();

		if ( ! done ) {
			return;
		}

		busy = null;
		done.disabled.forEach( function ( other ) {
			other.disabled = false;
		} );

		if ( done.button.querySelector( '.v4studio-busy-spinner' ) ) {
			done.button.textContent = done.label;
		}

		done.button.removeAttribute( 'aria-busy' );

		if ( done.box ) {
			done.box.classList.remove( 'is-busy', 'is-loading' );
			done.box.removeAttribute( 'aria-busy' );
			Array.prototype.forEach.call( done.box.querySelectorAll( '.v4studio-class-updates-skeleton' ), function ( node ) {
				node.parentNode.removeChild( node );
			} );
		}

		if ( live ) {
			live.textContent = '';
		}
	}

	// Verify and Add Missing Defaults run in admin.js, which disables the button for the request and
	// enables it again when it ends: the wait lasts exactly that long.
	function watchBusy( real, shown, label ) {
		if ( ! startBusy( shown, label, 'work', real ) ) {
			return;
		}

		var mine = busy;
		var check = function ( wait ) {
			window.setTimeout( function () {
				if ( busy !== mine ) {
					return;
				}

				if ( real.disabled ) {
					check( 150 );
				} else {
					endBusy();
				}
			}, wait );
		};

		check( 0 );
	}

	// Capture: runs before the dialog and admin.js handlers, so a waiting button can be held and the wait shown first.
	document.addEventListener( 'click', function ( event ) {
		var target = event.target && event.target.closest ? event.target.closest( 'button' ) : null;
		var root = cardRoot();

		if ( ! target || ! root || ! root.contains( target ) ) {
			return;
		}

		if ( 'true' === target.getAttribute( 'aria-busy' ) ) {
			event.preventDefault();
			event.stopImmediatePropagation();
			return;
		}

		if ( target.disabled || busy ) {
			return;
		}

		if ( target.hasAttribute( 'data-v4studio-verify-design-system' ) ) {
			watchBusy( target, shownButton( target ), i18n.busyCheck );
		} else if ( target.hasAttribute( 'data-v4studio-add-missing-defaults' ) ) {
			watchBusy( target, lend || shownButton( target ), i18n.busyAdd );
		}
	}, true );

	function close() {
		var box = panel();
		var button = opener();

		if ( box ) {
			box.hidden = true;
			box.textContent = '';
		}

		if ( button ) {
			button.setAttribute( 'aria-expanded', 'false' );
			button.focus();
		}
	}

	function shell( box ) {
		var heading = el( 'h3', { id: 'v4studio-class-updates-title', tabindex: '-1', text: i18n.title } );

		box.textContent = '';
		box.setAttribute( 'role', 'region' );
		box.setAttribute( 'aria-labelledby', 'v4studio-class-updates-title' );
		box.appendChild( heading );
		box.appendChild( el( 'p', { className: 'v4studio-class-updates-status', role: 'status', 'aria-live': 'polite', 'data-v4studio-class-updates-status': true } ) );
		box.appendChild( el( 'div', { 'data-v4studio-class-updates-body': true } ) );
		box.hidden = false;

		return heading;
	}

	function render( box, data ) {
		var body = box.querySelector( '[data-v4studio-class-updates-body]' );
		var rows = data.rows || [];
		var updates = rows.filter( function ( row ) { return 'update' === row.group; } );
		var changed = rows.filter( function ( row ) { return 'changed' === row.group; } );
		var skipped = rows.filter( function ( row ) { return 'skipped' === row.group; } );
		var actions = el( 'div', { className: 'v4studio-class-updates-actions' } );

		body.textContent = '';

		if ( ! rows.length ) {
			body.appendChild( el( 'p', { text: data.message || '' } ) );
			actions.appendChild( el( 'button', { type: 'button', className: 'button', 'data-v4studio-class-updates-close': true, text: i18n.cancel } ) );
			body.appendChild( actions );
			return;
		}

		body.appendChild( el( 'p', { className: 'v4studio-class-updates-intro', text: i18n.intro } ) );

		var updatesGroup = group( 'update', i18n.updates, updates, 'v4studio-class-updates' );

		if ( updates.length > 1 ) {
			updatesGroup.insertBefore( el( 'div', { className: 'v4studio-class-updates-select' }, [
				el( 'button', { type: 'button', className: 'button-link', 'data-v4studio-class-updates-all': true, text: i18n.selectAll } ),
				el( 'button', { type: 'button', className: 'button-link', 'data-v4studio-class-updates-none': true, text: i18n.selectNone } ),
			] ), updatesGroup.children[ 1 ] );
		}

		body.appendChild( updatesGroup );
		body.appendChild( group( 'changed', i18n.changed, changed, 'v4studio-class-updates' ) );

		var skippedGroup = group( 'skipped', i18n.skipped, skipped, 'v4studio-class-updates' );

		if ( skipped.some( function ( row ) { return 'needs_tokens' === row.reason; } ) && document.querySelector( '[data-v4studio-add-missing-defaults]' ) ) {
			skippedGroup.appendChild( el( 'button', { type: 'button', className: 'button', 'data-v4studio-class-updates-add-missing': true, text: i18n.addMissing } ) );
		}

		body.appendChild( skippedGroup );

		if ( updates.length ) {
			actions.appendChild( el( 'button', { type: 'button', className: 'button button-primary', 'data-v4studio-class-updates-apply': true, text: i18n.update } ) );
		}

		actions.appendChild( el( 'button', { type: 'button', className: 'button', 'data-v4studio-class-updates-close': true, text: i18n.cancel } ) );
		body.appendChild( actions );
	}

	function preview( trigger ) {
		var box = panel();
		var button = opener();

		if ( ! box || ! button ) {
			return;
		}

		button.setAttribute( 'aria-expanded', 'true' );
		shell( box ).focus();
		setStatus( box, i18n.checking );
		box.appendChild( el( 'div', { className: 'v4studio-class-updates-skeleton', 'aria-hidden': 'true' }, [ el( 'span' ), el( 'span' ) ] ) );
		// Review Again sits inside the panel the shell just emptied: its opener shows the wait instead.
		startBusy( shownButton( trigger && trigger.isConnected ? trigger : button ), i18n.busyReview, 'load' );
		box.setAttribute( 'aria-busy', 'true' );

		post( 'review_class_updates', {} ).then( function ( answer ) {
			var data = answer.json.data || {};

			endBusy();
			box.removeAttribute( 'aria-busy' );

			if ( ! answer.json.success ) {
				setStatus( box, data.message || i18n.failed );
				return;
			}

			adoptRevision( data );
			render( box, data );
			setStatus( box, '' );
		} ).catch( function () {
			endBusy();
			box.removeAttribute( 'aria-busy' );
			setStatus( box, i18n.failed );
		} );
	}

	function download() {
		if ( ! lastUndo ) {
			return;
		}

		var blob = new window.Blob( [ JSON.stringify( lastUndo, null, 2 ) ], { type: 'application/json' } );
		var url = window.URL.createObjectURL( blob );
		var link = el( 'a', { href: url, download: 'v4-studio-class-update-undo-' + new Date().toISOString().slice( 0, 19 ).replace( /[:T]/g, '-' ) + '.json' } );

		document.body.appendChild( link );
		link.click();
		document.body.removeChild( link );
		window.setTimeout( function () { window.URL.revokeObjectURL( url ); }, 1000 );
	}

	function apply( box, trigger ) {
		var labels = Array.prototype.map.call( box.querySelectorAll( '[data-v4studio-class-update-pick]:checked' ), function ( input ) {
			return input.value;
		} );

		if ( ! labels.length ) {
			setStatus( box, i18n.nothingTicked );
			return;
		}

		if ( busy ) {
			return;
		}

		/* translators: %d: number of classes. */
		startBusy( trigger, format( _n( 'Updating %d class…', 'Updating %d classes…', labels.length, 'v4studio' ), labels.length ), 'work' );
		setStatus( box, i18n.working );

		post( 'update_classes', { labels: labels, revision: revision } ).then( function ( answer ) {
			var data = answer.json.data || {};
			var body = box.querySelector( '[data-v4studio-class-updates-body]' );

			endBusy();

			if ( ! answer.json.success ) {
				adoptRevision( data );
				setStatus( box, data.message || i18n.failed );

				if ( 409 === answer.status && body && ! body.querySelector( '[data-v4studio-class-updates-review]' ) ) {
					body.querySelector( '.v4studio-class-updates-actions' ).insertBefore(
						el( 'button', { type: 'button', className: 'button', 'data-v4studio-class-updates-review': true, text: i18n.reviewAgain } ),
						trigger
					);
				}
				return;
			}

			adoptRevision( data );
			lastUndo = data.undo || null;

			card.updated( ( data.updated || [] ).length, undefined === data.undoable ? ( data.updated || [] ).length : parseInt( data.undoable, 10 ) || 0 );

			// The message goes in the status line only (announced once); the body keeps the follow-up actions.
			body.textContent = '';
			body.appendChild( el( 'div', { className: 'v4studio-class-updates-actions' }, [
				lastUndo ? el( 'button', { type: 'button', className: 'button', 'data-v4studio-undo-class-update': true, text: i18n.undo } ) : null,
				lastUndo ? el( 'button', { type: 'button', className: 'button', 'data-v4studio-class-updates-download': true, text: i18n.download } ) : null,
				el( 'button', { type: 'button', className: 'button', 'data-v4studio-class-updates-close': true, text: i18n.cancel } ),
			] ) );
			setStatus( box, data.message || '' );
			box.querySelector( 'h3' ).focus();
		} ).catch( function () {
			endBusy();
			setStatus( box, i18n.failed );
		} );
	}

	function undo( trigger ) {
		var box = panel();
		var target = box && ! box.hidden ? box : document.querySelector( '.v4studio-classes-card' );
		var status = function ( text ) {
			if ( box && ! box.hidden ) {
				setStatus( box, text );
			} else {
				var cardStatus = document.querySelector( '[data-v4studio-restore-classes-status]' );

				if ( cardStatus ) {
					cardStatus.textContent = text;
				}
			}
		};

		if ( ! target ) {
			return;
		}

		if ( ! startBusy( shownButton( trigger ), i18n.busyUndo, 'work' ) ) {
			return;
		}

		status( i18n.undoing );

		post( 'undo_class_update', {} ).then( function ( answer ) {
			var data = answer.json.data || {};

			endBusy();
			adoptRevision( data );
			status( data.message || i18n.failed );

			card.undone();

			trigger.hidden = true;
		} ).catch( function () {
			endBusy();
			status( i18n.failed );
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target && event.target.closest ? event.target.closest( 'button' ) : null;
		var box = panel();

		if ( ! target ) {
			return;
		}

		if ( target.hasAttribute( 'data-v4studio-update-classes' ) || target.hasAttribute( 'data-v4studio-class-updates-review' ) ) {
			event.preventDefault();
			preview( target );
		} else if ( target.hasAttribute( 'data-v4studio-class-updates-close' ) ) {
			event.preventDefault();
			close();
		} else if ( target.hasAttribute( 'data-v4studio-class-updates-apply' ) && box ) {
			event.preventDefault();
			apply( box, target );
		} else if ( target.hasAttribute( 'data-v4studio-class-updates-all' ) || target.hasAttribute( 'data-v4studio-class-updates-none' ) ) {
			event.preventDefault();
			Array.prototype.forEach.call( box.querySelectorAll( '[data-v4studio-class-update-pick]' ), function ( input ) {
				input.checked = target.hasAttribute( 'data-v4studio-class-updates-all' );
			} );
		} else if ( target.hasAttribute( 'data-v4studio-undo-class-update' ) ) {
			event.preventDefault();
			undo( target );
		} else if ( target.hasAttribute( 'data-v4studio-class-updates-download' ) ) {
			event.preventDefault();
			download();
		} else if ( target.hasAttribute( 'data-v4studio-class-updates-add-missing' ) ) {
			event.preventDefault();
			var add = document.querySelector( '[data-v4studio-add-missing-defaults]' );

			if ( add && ! add.disabled ) {
				setStatus( box, i18n.addMissingNote );
				lend = target;
				add.click();
				lend = null;
			}
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		var box = panel();

		if ( 'Escape' === event.key && box && ! box.hidden && box.contains( event.target ) ) {
			close();
		}
	} );

	/*
	 * The Classes card and its Details dialog. admin.js only announces a Verify answer
	 * ('v4studio-classes-verified', detail { ok, missing }) and a successful Add Missing Defaults
	 * ('v4studio-classes-defaults-added'). The card's state is recomputed from its facts (data-v4studio-classes-*) by the
	 * order below, first match wins, and drawn from the same strings the server uses.
	 */
	var card = ( function () {
		var section = document.querySelector( '.v4studio-classes-card' );

		var num = function ( name ) {
			return parseInt( section.getAttribute( 'data-v4studio-classes-' + name ), 10 ) || 0;
		};

		function state() {
			if ( section.hasAttribute( 'data-v4studio-classes-unavailable' ) ) {
				return 'unavailable';
			}

			var verify = section.getAttribute( 'data-v4studio-classes-verify' );

			if ( 'fail' === verify && num( 'missing' ) > 0 ) {
				return 'missing';
			}

			if ( num( 'undo-count' ) > 0 ) {
				return 'updated';
			}

			return 'fail' === verify ? 'attention' : 'ok';
		}

		function draw() {
			var now = state();
			var pill = section.querySelector( '[data-v4studio-classes-pill]' );
			var line = section.querySelector( '[data-v4studio-classes-line]' );
			var add = section.querySelector( '[data-v4studio-classes-card-add]' );
			// A card drawn by Pro 1.0.1 still prints the old primary Review button among its actions.
			var legacyReview = section.querySelector( '.v4studio-classes-card-actions [data-v4studio-classes-card-review]' );
			var drawn = {
				/* translators: %d: number of classes. */
				ok: [ 'is-ok', i18n.upToDate, format( _n( '%d class installed in Elementor.', '%d classes installed in Elementor.', num( 'count' ), 'v4studio' ), num( 'count' ) ) + ( 'ok' === section.getAttribute( 'data-v4studio-classes-verify' ) ? ' ' + i18n.allMatch : '' ) ],
				/* translators: 1: number of classes, 2: "just now". */
				updated: [ 'is-ok', i18n.updatedPill, format( _n( '%1$d class updated %2$s.', '%1$d classes updated %2$s.', num( 'undo-count' ), 'v4studio' ), num( 'undo-count' ), section.getAttribute( 'data-v4studio-classes-undo-ago' ) || i18n.justNow ) ],
				/* translators: %d: number of classes. */
				missing: [ 'is-error', format( i18n.missingPill, num( 'missing' ) ), format( _n( '%d shipped class is missing from Elementor.', '%d shipped classes are missing from Elementor.', num( 'missing' ), 'v4studio' ), num( 'missing' ) ) ],
				attention: [ 'is-warning', i18n.needsLook, i18n.attentionLine ],
			}[ now ];

			section.setAttribute( 'data-v4studio-classes-state', now );

			if ( ! drawn ) {
				return;
			}

			if ( pill ) {
				pill.className = 'v4studio-classes-pill ' + drawn[ 0 ];
				pill.textContent = '';
				pill.appendChild( el( 'span', { className: 'v4studio-classes-pill-dot', 'aria-hidden': 'true' } ) );
				pill.appendChild( document.createTextNode( drawn[ 1 ] ) );
			}

			if ( line ) {
				line.textContent = drawn[ 2 ];

				if ( 'updated' === now ) {
					line.appendChild( document.createTextNode( ' ' ) );
					line.appendChild( el( 'span', { className: 'v4studio-classes-card-undo-inline', 'data-v4studio-class-update-undo': true }, [
						document.createTextNode( i18n.notWanted + ' ' ),
						el( 'button', { type: 'button', className: 'button-link', 'data-v4studio-undo-class-update': true, text: i18n.undoShort } ),
					] ) );
				}

				// This version's optional updates: a quiet part of the line in any state, never the pill or a primary button.
				if ( num( 'changed' ) > 0 ) {
					line.appendChild( document.createTextNode( ' ' ) );
					line.appendChild( el( 'span', { className: 'v4studio-classes-card-updates', 'data-v4studio-classes-updates': true }, [
						el( 'span', { className: 'v4studio-classes-card-separator', 'aria-hidden': 'true', text: '\u00b7' } ),
						/* translators: %d: number of classes. */
						document.createTextNode( ' ' + format( _n( 'Your design system has an optional update for %d class. Your changes stay as they are.', 'Your design system has optional updates for %d classes. Your changes stay as they are.', num( 'changed' ), 'v4studio' ), num( 'changed' ) ) + ' ' ),
						el( 'button', { type: 'button', className: 'button-link', 'data-v4studio-update-classes': true, 'data-v4studio-classes-card-review': true, 'aria-controls': 'v4studio-class-updates', 'aria-expanded': panelOpen() ? 'true' : 'false', text: i18n.reviewUpdates || __( 'Review updates', 'v4studio' ) } ),
					] ) );
				}
			}

			if ( add ) {
				add.hidden = 'missing' !== now;
			}

			// Optional updates are the link in the line now, never a primary button (fix list item 8).
			if ( legacyReview ) {
				legacyReview.hidden = true;
			}
		}

		function set( facts ) {
			Object.keys( facts ).forEach( function ( name ) {
				if ( null === facts[ name ] ) {
					section.removeAttribute( 'data-v4studio-classes-' + name );
				} else {
					section.setAttribute( 'data-v4studio-classes-' + name, String( facts[ name ] ) );
				}
			} );
			draw();
		}

		function initDialog() {
			var dialog = document.getElementById( 'v4studio-classes-dialog' );
			var opened = null;

			if ( ! dialog ) {
				return;
			}

			var focusables = function () {
				return Array.prototype.filter.call( dialog.querySelectorAll( 'a[href], button:not([disabled])' ), function ( node ) {
					return ! node.hidden;
				} );
			};
			var shut = function ( returnFocus ) {
				if ( ! dialog.hasAttribute( 'open' ) ) {
					return;
				}

				if ( 'function' === typeof dialog.close ) {
					dialog.close();
				} else {
					dialog.removeAttribute( 'open' );
				}

				if ( returnFocus && opened ) {
					opened.focus();
				}
			};

			document.addEventListener( 'click', function ( event ) {
				var target = event.target && event.target.closest ? event.target.closest( 'button' ) : null;

				if ( ! target ) {
					return;
				}

				if ( target.hasAttribute( 'data-v4studio-classes-details' ) ) {
					opened = target;

					if ( 'function' === typeof dialog.showModal ) {
						dialog.showModal();
					} else {
						dialog.setAttribute( 'open', '' );
					}

					( focusables()[ 0 ] || dialog ).focus();
				} else if ( target.hasAttribute( 'data-v4studio-classes-dialog-close' ) && dialog.contains( target ) ) {
					shut( true );
				}
			} );

			// The browser's own Escape on a modal dialog.
			dialog.addEventListener( 'cancel', function ( event ) {
				event.preventDefault();
				shut( true );
			} );

			dialog.addEventListener( 'keydown', function ( event ) {
				var items = focusables();

				if ( 'Escape' === event.key ) {
					event.preventDefault();
					shut( true );
					return;
				}

				if ( 'Tab' !== event.key || ! items.length ) {
					return;
				}

				if ( event.shiftKey && document.activeElement === items[ 0 ] ) {
					event.preventDefault();
					items[ items.length - 1 ].focus();
				} else if ( ! event.shiftKey && document.activeElement === items[ items.length - 1 ] ) {
					event.preventDefault();
					items[ 0 ].focus();
				}
			} );

			var shutForTool = function () {
				shut( false );
				window.setTimeout( function () {
					if ( opened && ( document.activeElement === document.body || dialog.contains( document.activeElement ) ) ) {
						opened.focus();
					}
				}, 0 );
			};

			// Before the tools' own handlers (capture), so the dialog is closed when they run and move focus. A tool that
			// asks first (data-v4studio-classes-tool-asks) keeps the dialog open while it asks, so a Cancel leaves the
			// dialog as it was; it announces v4studio-classes-tool-start once confirmed, and the dialog closes then.
			document.addEventListener( 'click', function ( event ) {
				var tool = event.target && event.target.closest ? event.target.closest( '[data-v4studio-classes-tool]' ) : null;

				if ( ! tool || ! dialog.contains( tool ) || tool.disabled || tool.hasAttribute( 'data-v4studio-classes-tool-asks' ) ) {
					return;
				}

				shutForTool();
			}, true );
			document.addEventListener( 'v4studio-classes-tool-start', shutForTool );
		}

		if ( ! section ) {
			return { updated: function () {}, undone: function () {} };
		}

		initDialog();

		// A card drawn by Pro 1.0.1 (the old primary Review button, a "changes" state): drawn once from its facts, so it
		// shows the health pill and the quiet updates line too. Free's own card is drawn that way by the server already.
		if ( section.querySelector( '.v4studio-classes-card-actions [data-v4studio-classes-card-review]' ) ) {
			draw();
		}

		document.addEventListener( 'v4studio-classes-verified', function ( event ) {
			var detail = event.detail || {};
			var ok = !! detail.ok;
			var stat = document.querySelector( '[data-v4studio-classes-stat="verify"]' );

			if ( stat ) {
				stat.querySelector( '[data-v4studio-classes-stat-value]' ).textContent = ok ? i18n.allMatchShort : i18n.needsLook;
				stat.querySelector( '[data-v4studio-classes-stat-note]' ).textContent = ok ? i18n.verifiedJustNow : i18n.checkedJustNow;
			}

			set( { verify: ok ? 'ok' : 'fail', missing: parseInt( detail.missing, 10 ) || 0 } );
		} );

		document.addEventListener( 'v4studio-classes-defaults-added', function () {
			set( { missing: 0 } );
		} );

		return {
			updated: function ( count, undoable ) {
				undoable = undefined === undoable ? count : undoable;

				if ( count > 0 ) {
					set( { changed: Math.max( 0, num( 'changed' ) - count ), 'undo-count': undoable > 0 ? undoable : null, 'undo-ago': undoable > 0 ? i18n.justNow : null } );
				}
			},
			undone: function () {
				var count = num( 'undo-count' );

				Array.prototype.forEach.call( document.querySelectorAll( '[data-v4studio-class-update-undo]' ), function ( offer ) {
					offer.hidden = true;
				} );
				set( { changed: num( 'changed' ) + count, 'undo-count': null, 'undo-ago': null } );
			},
		};
	}() );
}() );
