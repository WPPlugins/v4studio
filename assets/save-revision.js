/**
 * Save revisions in the page (includes/class-save-revision.php): each save sends the revision of the stored state
 * the page loaded, and adopts the new one from each answer. A save the server refuses as stale (409) blocks that
 * scope and shows one notice with a Reload button; nothing more is sent for it.
 *
 * window.v4studioSaveRevision:
 *   attach( data, scope ) adds `revision` to a POST body and returns it.
 *   adopt( response )     takes every token in `data.revisions` (from a success, or from a 409's responseJSON).
 *   refused( scope, message ) blocks the scope and shows the notice.
 *   blocked( scope )      whether saves for the scope have stopped.
 *   isStale( xhrOrResponse ) whether an answer is a stale refusal.
 *
 * Revisions arrive with the page in window.v4studioSaveRevisionData.revisions.
 *
 * @package V4STUDIO
 */
( function ( window, document ) {
	'use strict';

	if ( window.v4studioSaveRevision ) {
		return;
	}

	var data = window.v4studioSaveRevisionData || {};
	var revisions = {};
	var blockedScopes = {};
	var i18n = data.i18n || {};

	Object.keys( data.revisions || {} ).forEach( function ( scope ) {
		revisions[ scope ] = String( data.revisions[ scope ] || '' );
	} );

	function payload( response ) {
		if ( ! response ) {
			return null;
		}

		if ( response.responseJSON ) {
			return response.responseJSON.data || null;
		}

		return response.data || null;
	}

	function adopt( response ) {
		var body = payload( response );

		if ( body && body.revisions && 'object' === typeof body.revisions ) {
			Object.keys( body.revisions ).forEach( function ( scope ) {
				revisions[ scope ] = String( body.revisions[ scope ] || '' );
			} );
		}
	}

	function attach( body, scope ) {
		body.revision = revisions[ scope ] || '';

		return body;
	}

	function isStale( response ) {
		var body = payload( response );

		return !! ( body && 'string' === typeof body.code && /_stale$/.test( body.code ) && ( ! response.status || 409 === response.status ) );
	}

	function notice( message ) {
		var existing = document.querySelector( '[data-v4studio-save-revision-notice]' );
		var host = document.querySelector( '.v4studio-wrap' ) || document.body;
		var box;
		var text;
		var button;

		if ( existing ) {
			existing.querySelector( '[data-v4studio-save-revision-text]' ).textContent = message;
			return;
		}

		box = document.createElement( 'div' );
		box.className = 'notice notice-warning inline v4studio-notice';
		box.setAttribute( 'data-v4studio-save-revision-notice', '' );
		box.setAttribute( 'role', 'alert' );

		text = document.createElement( 'p' );
		text.setAttribute( 'data-v4studio-save-revision-text', '' );
		text.textContent = message;

		button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button button-primary';
		button.textContent = i18n.reload || 'Reload';
		button.addEventListener( 'click', function () {
			window.location.reload();
		} );

		box.appendChild( text );
		box.appendChild( document.createElement( 'p' ) ).appendChild( button );
		host.insertBefore( box, host.firstChild );
	}

	function refused( scope, message ) {
		blockedScopes[ scope ] = true;
		notice( message || i18n.stale || 'This changed in another tab, by an import, or with a plugin update since this page loaded, so nothing was saved. Reload the page to see the current values.' );
	}

	function blocked( scope ) {
		return !! blockedScopes[ scope ];
	}

	window.v4studioSaveRevision = {
		attach: attach,
		adopt: adopt,
		refused: refused,
		blocked: blocked,
		isStale: isStale
	};
}( window, document ) );
