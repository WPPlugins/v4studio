<?php
/**
 * Plugin Name: V4 Studio for Elementor
 * Description: Set your colors, fonts, spacing and brand details once in Elementor V4, then reuse them everywhere with ready-made global classes.
 * Version: 1.1.3
 * Author: Webraders
 * Author URI: https://webraders.com/
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * Requires Plugins: elementor
 * Elementor tested up to: 4.4.1
 * Elementor Pro tested up to: 4.4.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: v4studio
 * Copyright: Copyright © 2026 Webraders. The plugin and its bundled images are licensed under GPLv2 or later.
 *
 * @package V4STUDIO
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// On PHP 7.4, str_contains(), str_starts_with() and str_ends_with() come from WordPress core
// (wp-includes/compat.php, since 5.9; this plugin requires 6.8), so the plugin declares no global functions.

define( 'V4STUDIO_VERSION', '1.1.3' );
define( 'V4STUDIO_FILE', __FILE__ );
define( 'V4STUDIO_DIR', plugin_dir_path( __FILE__ ) );
define( 'V4STUDIO_URL', plugin_dir_url( __FILE__ ) );

add_action(
	'plugins_loaded',
	static function (): void {
		// Asset path resolution, before anything that enqueues: every enqueue goes through it.
		require_once V4STUDIO_DIR . 'includes/class-asset-path.php';
		require_once V4STUDIO_DIR . 'includes/traits/trait-font-name-helper.php';
		require_once V4STUDIO_DIR . 'includes/traits/trait-css-token-helpers.php';
		require_once V4STUDIO_DIR . 'includes/traits/trait-font-discovery.php';
		// Shared admin foundation, loaded before the admin page class that composes these traits.
		require_once V4STUDIO_DIR . 'includes/admin/trait-admin-request.php';
		require_once V4STUDIO_DIR . 'includes/admin/trait-admin-import-helpers.php';
		require_once V4STUDIO_DIR . 'includes/admin/traits/trait-admin-icons.php';
		require_once V4STUDIO_DIR . 'includes/admin/traits/trait-brand-data-panel.php';
		require_once V4STUDIO_DIR . 'includes/admin/traits/trait-admin-nav.php';
		require_once V4STUDIO_DIR . 'includes/class-validator.php';
		require_once V4STUDIO_DIR . 'includes/class-alias-resolver.php';
		require_once V4STUDIO_DIR . 'includes/class-css-parser.php';
		// Design-system collaborators. Loaded before the service that delegates
		// to them.
		require_once V4STUDIO_DIR . 'includes/elementor/class-css-value-utils.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-atomic-property-mapper.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-variable-binding.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-variable-ownership-ledger.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-variable-mutation-scope.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-variable-bootstrap.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-variable-ingest-claim-journal.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-variable-ingest-authority.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-atomic-conversion-adapter.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-elementor-write-verifier.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-elementor-state-fingerprint.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-fallback-retirement-gate.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-fallback-reverify.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-elementor-dynamic-tags.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-variables-service.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-global-class-order-resolver.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-class-order-placement.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-class-order-guard.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-editor-embedded-styles.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-font-stack-repair.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-global-classes-service.php';
		require_once V4STUDIO_DIR . 'includes/elementor/class-fallback-css-compiler.php';
		require_once V4STUDIO_DIR . 'includes/class-elementor-design-system-service.php';
		require_once V4STUDIO_DIR . 'includes/class-class-history.php';
		require_once V4STUDIO_DIR . 'includes/class-class-update-service.php';
		require_once V4STUDIO_DIR . 'includes/class-default-design-system.php';
		require_once V4STUDIO_DIR . 'includes/admin/sanitizers/class-brand-data-sanitizer.php';
		require_once V4STUDIO_DIR . 'includes/class-brand-data-logos.php';
		require_once V4STUDIO_DIR . 'includes/class-brand-data.php';
		require_once V4STUDIO_DIR . 'includes/class-base-plugin.php';
		require_once V4STUDIO_DIR . 'includes/admin/class-tokens-screen.php';
		require_once V4STUDIO_DIR . 'includes/class-admin-page.php';
		require_once V4STUDIO_DIR . 'includes/class-plugin.php';
		require_once V4STUDIO_DIR . 'includes/class-names-update-notice.php';

		/*
		 * Site-wide services, each registered on its own rather than from Plugin::register(), because they act
		 * outside V4 Studio's admin page: Elementor's dynamic tags, its class save REST request, the editor and
		 * the front end.
		 *
		 * Brand Data's dynamic tags: register_tags() verifies Elementor's Dynamic Tags API is present first.
		 */
		( new \V4STUDIO\Elementor_Dynamic_Tags() )->register();

		// Class-order protection on Elementor's own class save: when the editor reports it did not reorder,
		// the stored order is kept (see Class_Order_Guard).
		( new \V4STUDIO\Class_Order_Guard() )->register();

		// An Elementor editor workaround for templates that lose their styles (see the class).
		( new \V4STUDIO\Editor_Embedded_Styles() )->register();

		// Re-verify after Elementor changes the design system outside V4 Studio (see Fallback_Reverify).
		( new \V4STUDIO\Fallback_Reverify() )->register();

		// The Tokens screen and its save endpoint.
		\V4STUDIO\Tokens_Screen::instance()->register();

		// "Update V4 Studio Pro" while an add-on still uses the earlier class and token names (see the class).
		( new \V4STUDIO\Names_Update_Notice() )->register();

		\V4STUDIO\Plugin::instance()->register();
	}
);
