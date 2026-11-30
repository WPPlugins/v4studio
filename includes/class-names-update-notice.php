<?php
/**
 * "Update V4 Studio Pro" while an older V4 Studio Pro is active.
 *
 * In 1.1.1 V4 Studio's classes and design tokens took full-word names. V4 Studio Pro releases from MIN_PRO_VERSION on use
 * the same names; an older Pro would keep writing its own, so administrators see this notice on every admin screen until
 * Pro is updated. A plain version check: nothing else changes, and nothing is deactivated.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Names_Update_Notice {

	/** The first V4 Studio Pro release with the full-word names. */
	public const MIN_PRO_VERSION = '1.0.1';

	public function register(): void {
		add_action( 'admin_notices', [ $this, 'render' ] );
	}

	/** True when V4 Studio Pro is active and older than MIN_PRO_VERSION. */
	public static function needs_update(): bool {
		return defined( 'V4STUDIO_PRO_VERSION' ) && version_compare( (string) constant( 'V4STUDIO_PRO_VERSION' ), self::MIN_PRO_VERSION, '<' );
	}

	public function render(): void {
		if ( ! self::needs_update() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Update V4 Studio Pro', 'v4studio' ) . '</strong></p><p>'
			/* translators: %s: the V4 Studio Pro version that matches this version of V4 Studio, such as 1.0.1. */
			. esc_html( sprintf( __( 'This version of V4 Studio gave its classes and design tokens new, full-word names. The active V4 Studio Pro is older and still uses the earlier names. Update V4 Studio Pro to version %s or newer.', 'v4studio' ), self::MIN_PRO_VERSION ) )
			. '</p><p><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Go to Plugins', 'v4studio' ) . '</a></p></div>';
	}
}
