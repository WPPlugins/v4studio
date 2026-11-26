<?php
/**
 * Loads assets/editor-embedded-styles.js in the Elementor editor.
 *
 * A WORKAROUND for an Elementor core race that leaves a theme-builder template embedded in the edited
 * page (an Elementor Pro header, say) without its styles in the editor canvas. The script and its
 * header say what it repairs and how; remove both once Elementor fixes the race.
 *
 * Registered from v4studio.php, not from Plugin::register(), because it runs in the Elementor editor.
 * Editor only: nothing runs on the frontend, in the preview iframe or in wp-admin.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Editor_Embedded_Styles {
	public function register(): void {
		add_action( 'elementor/editor/after_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	public function enqueue(): void {
		$script = Asset_Path::shipped_asset( 'assets/editor-embedded-styles.js' );
		$url    = $script['url'];
		$ver    = $script['version'];

		wp_enqueue_script( 'v4studio-editor-embedded-styles', $url, [ 'elementor-editor' ], $ver, true );
	}
}
