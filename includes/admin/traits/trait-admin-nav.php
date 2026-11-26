<?php
/**
 * Responsive main-navigation surface.
 *
 * Shared for the same reason Admin_Icons is: every Admin_Page renders the same header, and the
 * compact navigation has to behave identically on each. A second copy would be a duplicate
 * with no owner, so every Admin_Page `use`s this.
 *
 * The controller script is enqueued for every admin page that renders the header, as
 * Brand_Data_Panel does with assets/brand-data.js.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Admin_Nav {

	/**
	 * The controller has no jQuery dependency on purpose: it owns only the header, runs
	 * independently of the large admin bundles, and must not wait on them to decide whether
	 * the navigation fits.
	 */
	private function enqueue_admin_nav_assets(): void {
		$script     = \V4STUDIO\Asset_Path::shipped_asset( 'assets/admin-nav.js' );
		$script_url = $script['url'];
		$script_ver = $script['version'];

		wp_enqueue_script(
			'v4studio-admin-nav',
			$script_url,
			[],
			$script_ver,
			true
		);
	}


	/**
	 * The menu button.
	 *
	 * display:none until the controller adds .is-compact, so a screen wide enough for the
	 * full tab row renders exactly what it rendered before.
	 *
	 * The button is icon-only by request. "Menu" stays in the markup rather than moving to
	 * an aria-label because it is the button's accessible name, and CSS clips it visually --
	 * an icon-only control with no name is a defect, not a simplification.
	 *
	 * The active tab carries aria-current, so assistive technology names the current section.
	 */
	private function render_nav_toggle(): void {
		?>
		<button
			type="button"
			class="v4studio-nav-toggle"
			data-v4studio-nav-toggle
			aria-expanded="false"
			aria-controls="v4studio-nav-menu"
		>
			<span class="v4studio-nav-toggle-bars" aria-hidden="true"></span>
			<span class="v4studio-nav-toggle-text"><?php esc_html_e( 'Menu', 'v4studio' ); ?></span>
		</button>
		<?php
	}
}
