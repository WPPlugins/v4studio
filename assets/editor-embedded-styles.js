/**
 * Editor only: restores a theme-builder template's styles when Elementor's editor loses them.
 *
 * WORKAROUND for an Elementor core race (seen in 4.3.6 and 4.4.0-beta2). Remove it once Elementor
 * fixes the race; nothing else depends on it.
 *
 * In the editor canvas, a template embedded in the edited page (an Elementor Pro header, say) gets its
 * styles from two JS stores, because the canvas removes the server-printed global-* and local-* links:
 *  - its local styles from the "embedded-documents-styles" provider, filled when Elementor Pro's template loader
 *    hands the document to embeddedDocumentsManager;
 *  - its global classes from the class store, merged by addDocumentClasses( id ).
 * After editor/documents/attach-preview, editor-global-classes' loadCurrentDocumentClasses() resets the
 * class store and then REPLACES it with the edited page's classes. A merge for the template that lands
 * before that replacement is lost and nothing re-adds it, so on some loads the header renders without
 * its header-only classes (and, when the template load itself fails, without its local styles too).
 *
 * What this does, for 20 seconds after each attach: every time the class store is LOADED with the edited
 * page's classes (a `load` that carries items; its reset carries none) and has then been quiet for a
 * moment, check what each template document in the canvas uses. Elementor loads the page's classes more
 * than once on a full load (when the editor mounts, and again from its own attach hook), and the last
 * load is the one that wipes the template's classes, so one check after the first load is not enough.
 * A `load` puts ONE object in both data and initialData.preview, and a merge (Immer) copies them apart,
 * which is how the two are told apart. (classLabels does not tell them apart: one loader run passes the
 * same classLabels object to its reset and to its load, so back-to-back runs went unseen.) A save's
 * `reset` and an `undo` with no history also leave the two equal; that costs one check, which does
 * nothing unless a template is missing something.
 *  - A local style id that the embedded-documents provider does not hold: the document may never have
 *    loaded, so ask embeddedDocumentsManager.addDocuments() for it (a no-op when it is loaded).
 *  - A global class (rendered by its label) that the store knows of but does not hold: merge the
 *    document's classes again with
 *    editorGlobalClasses.addDocumentClasses().
 * After each of Elementor's loads, each document is retried at most once, and only when something is
 * missing. It cannot loop: a retry merges, a merge is never a load, so there is at most one retry per
 * document per load Elementor itself makes. Nothing runs when the APIs are missing or no template is
 * embedded,
 * and nothing that saves or marks a document as changed (both calls only read and merge).
 *
 * @package V4STUDIO
 */
( function () {
	'use strict';

	var QUIET_MS = 800; // after a class load, the class store has not changed for this long
	var WATCH_MS = 20000; // how long after an attach the class store is watched
	var TICK_MS = 200;
	var TEMPLATE_SELECTOR = '[data-elementor-post-type="elementor_library"][data-elementor-id]';
	// A local style id is e-<element id>-<hash>, both hex (e-582e7d99-2a9a); e-default-aside and the like are not.
	var LOCAL_STYLE_ID = /^e-[0-9a-f]{6,}-[0-9a-f]{3,}$/;

	function api() {
		var v2 = window.elementorV2 || {};
		var classes = v2.editorGlobalClasses;
		var embedded = v2.editorEmbeddedDocumentsManager && v2.editorEmbeddedDocumentsManager.embeddedDocumentsManager;
		var repository = v2.editorStylesRepository && v2.editorStylesRepository.stylesRepository;
		var store = v2.store;

		if ( ! classes || 'function' !== typeof classes.addDocumentClasses ) {
			return null;
		}
		if ( ! embedded || 'function' !== typeof embedded.addDocuments ) {
			return null;
		}
		if ( ! repository || 'function' !== typeof repository.getProviderByKey ) {
			return null;
		}
		if ( ! store || 'function' !== typeof store.__getState || 'function' !== typeof store.__subscribe ) {
			return null;
		}

		return { classes: classes, embedded: embedded, repository: repository, store: store };
	}

	/**
	 * The class store's loaded items and a map from each class's label to its id (the canvas renders a
	 * global class by its label), or null when the store's shape is not the known one.
	 */
	function classData( a ) {
		var state = a.store.__getState();
		var slice = state && state.globalClasses;
		var data = slice && slice.data;
		var labels = slice && slice.classLabels;

		if ( ! data || ! data.items || 'object' !== typeof data.items || ! labels || 'object' !== typeof labels ) {
			return null;
		}

		var idByLabel = {};

		Object.keys( labels ).forEach( function ( id ) {
			idByLabel[ labels[ id ] ] = id;
		} );

		return { items: data.items, idByLabel: idByLabel };
	}

	function classSlice( a ) {
		var state = a.store.__getState();

		return state && state.globalClasses ? state.globalClasses : null;
	}

	/** True when the slice holds what a `load` just put there, with items (a reset carries none). */
	function isLoaded( slice ) {
		var data = slice && slice.data;

		return !! ( data && slice.initialData && data === slice.initialData.preview && data.items && Object.keys( data.items ).length );
	}

	function previewDocument() {
		var preview = window.elementor && window.elementor.$preview && window.elementor.$preview[ 0 ];

		return preview && preview.contentDocument ? preview.contentDocument : null;
	}

	function currentDocumentId() {
		var current = window.elementor && window.elementor.documents && window.elementor.documents.getCurrent && window.elementor.documents.getCurrent();

		return current && current.id ? Number( current.id ) : 0;
	}

	/** Which of this template's styles are missing: { local: bool, classes: bool }. */
	function missingFor( a, root, data ) {
		var embeddedStyles = a.repository.getProviderByKey( 'embedded-documents-styles' );
		var missing = { local: false, classes: false };

		Array.prototype.forEach.call( root.querySelectorAll( '[class]' ), function ( element ) {
			Array.prototype.forEach.call( element.classList, function ( token ) {
				var id = Object.prototype.hasOwnProperty.call( data.idByLabel, token ) ? data.idByLabel[ token ] : null;

				if ( id && ! ( id in data.items ) ) {
					missing.classes = true;
				} else if ( embeddedStyles && LOCAL_STYLE_ID.test( token ) && ! embeddedStyles.actions.get( token ) ) {
					missing.local = true;
				}
			} );
		} );

		return missing;
	}

	function repair( a, retried ) {
		var doc = previewDocument();
		var data = classData( a );
		var current = currentDocumentId();

		if ( ! doc || ! data ) {
			return;
		}

		Array.prototype.forEach.call( doc.querySelectorAll( TEMPLATE_SELECTOR ), function ( root ) {
			var id = Number( root.getAttribute( 'data-elementor-id' ) );

			if ( ! id || id === current || retried[ id ] ) {
				return;
			}

			var missing = missingFor( a, root, data );

			if ( missing.local ) {
				retried[ id ] = true;
				// Loads a document that never loaded. It skips one that is loaded or loading, and the
				// provider can be briefly empty between Elementor's reset and Elementor Pro handing the document
				// back, so this alone does not restore the classes: they are merged below as well.
				a.embedded.addDocuments( [ id ] );
			}
			if ( missing.classes ) {
				retried[ id ] = true;
				a.classes.addDocumentClasses( id );
			}
		} );
	}

	var attachRun = 0;

	function afterAttach() {
		var a = api();
		var doc = previewDocument();

		if ( ! a || ! doc || ! doc.querySelector( TEMPLATE_SELECTOR ) ) {
			return;
		}

		var run = ++attachRun;
		var started = Date.now();
		var lastChange = started;
		var loaded = false; // a load with items since the last check
		var slice = classSlice( a );
		var data = slice ? slice.data : null;
		var unsubscribe = a.store.__subscribe( function () {
			var now = classSlice( a );

			lastChange = Date.now();

			if ( now && now.data !== data ) {
				data = now.data;
				loaded = loaded || isLoaded( now );
			}
		} );
		var timer = window.setInterval( function () {
			var now = Date.now();

			if ( run !== attachRun ) {
				stop();
				return;
			}
			if ( loaded && ( now - lastChange >= QUIET_MS || now - started >= WATCH_MS ) ) {
				loaded = false;
				repair( a, {} );
			}
			if ( now - started >= WATCH_MS ) {
				stop();
			}
		}, TICK_MS );

		function stop() {
			window.clearInterval( timer );
			unsubscribe();
		}
	}

	function register() {
		var adapters = window.elementorV2 && window.elementorV2.editorV1Adapters;

		if ( ! adapters || 'function' !== typeof adapters.registerDataHook || ! api() ) {
			return;
		}

		try {
			adapters.registerDataHook( 'after', 'editor/documents/attach-preview', afterAttach );
		} catch ( e ) {
			// The editor's data hooks are not available: leave the editor as it is.
		}
	}

	if ( window.$e && window.$e.modules && window.$e.modules.hookData ) {
		register();
	} else if ( window.jQuery ) {
		window.jQuery( window ).on( 'elementor:init', register );
	}
}() );
