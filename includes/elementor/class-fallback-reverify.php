<?php
/**
 * Re-verifies the design system after Elementor changes it outside V4 Studio.
 *
 * The retirement stamp records Elementor's state when V4 Studio last verified it, and any later change to a
 * V4 class or variable in Elementor revokes it: an edit in Elementor's editor, its Class Manager, its REST
 * API or an MCP client. Only V4 Studio's own writes re-stamped, so one
 * everyday edit put the backup stylesheet back for visitors until someone pressed "Verify Now".
 *
 * This notices those writes and runs the same verification afterwards:
 *  - Elementor's class writes fire `elementor/global_classes/update` (editor saves, REST, MCP, its own
 *    import). Its variables are the active kit's `_elementor_global_variables` meta, which has no action of
 *    its own, so the meta write is watched instead.
 *  - Noticing only records that a check is due (an option). The check runs at the end of that same write
 *    request when an administrator made it (Elementor's editor save, its REST API or an MCP client all run as
 *    one), after the response has been sent where the server allows it; otherwise on an administrator's next
 *    admin page load. Never on a front-end or editor render, so rendering still writes nothing.
 *  - Not WP-Cron: the verifier reads Elementor's variables through Elementor's REST route, which answers only
 *    an administrator, and a cron request has no user. A check run there failed and cleared the mark
 *    (reproduced on 4.4.0-beta3), so it is never attempted without an administrator.
 *  - The check is the full verifier. A changed class value is information only, so an everyday
 *    edit verifies and re-stamps; a deleted or emptied class, a flattened binding or a variable Elementor no
 *    longer holds still fails closed and keeps the backup, and the V4 Studio screen says so.
 *
 * Registered from v4studio.php, not from Plugin::register(), because it runs outside V4 Studio's admin page.
 * It reaches the design-system service through Base_Plugin::design_system_service(), and runs the verifier
 * here, never in Base_Plugin, which runs on renders.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Fallback_Reverify {
	public const PENDING_OPTION = 'v4studio_fallback_reverify_pending';

	/** Elementor's variables live in this meta key on the active kit. */
	private const VARIABLES_META_KEY = '_elementor_global_variables';

	public function register(): void {
		add_action( 'elementor/global_classes/update', [ $this, 'note_class_write' ], 10, 0 );
		add_action( 'added_post_meta', [ $this, 'note_meta_write' ], 10, 3 );
		add_action( 'updated_post_meta', [ $this, 'note_meta_write' ], 10, 3 );
		add_action( 'deleted_post_meta', [ $this, 'note_meta_write' ], 10, 3 );
		add_action( 'admin_init', [ $this, 'run_on_admin_load' ], 30 );
	}

	public function note_class_write(): void {
		$this->note_and_check_at_end();
	}

	/**
	 * @param int|int[] $meta_ids  Unused.
	 * @param int       $object_id The post the meta belongs to.
	 * @param string    $meta_key  The meta key.
	 */
	public function note_meta_write( $meta_ids, $object_id, $meta_key ): void {
		if ( self::VARIABLES_META_KEY !== $meta_key || (int) $object_id !== (int) get_option( 'elementor_active_kit' ) ) {
			return;
		}

		$this->note_and_check_at_end();
	}

	/** Records that a check is due. Cheap: no reading of Elementor's stores here. */
	public static function note(): void {
		if ( ! get_option( self::PENDING_OPTION ) ) {
			update_option( self::PENDING_OPTION, time(), false );
		}
	}

	/** Notes the write and, once per request, checks at its end (a burst of writes in one save is checked once). */
	private function note_and_check_at_end(): void {
		self::note();

		if ( ! has_action( 'shutdown', [ $this, 'run_at_end_of_request' ] ) ) {
			add_action( 'shutdown', [ $this, 'run_at_end_of_request' ], 20 );
		}
	}

	/**
	 * At the end of the write request. The response is sent first where the server allows it (PHP-FPM,
	 * LiteSpeed), so the editor's save does not wait for the check.
	 */
	public function run_at_end_of_request(): void {
		if ( ! self::is_pending() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		$this->run();
	}

	public static function is_pending(): bool {
		return (bool) get_option( self::PENDING_OPTION );
	}

	/** When the write was not an administrator's (or its check could not run): the next administrator's admin page load. */
	public function run_on_admin_load(): void {
		if ( ! self::is_pending() || ! current_user_can( 'manage_options' ) || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$this->run();
	}

	/**
	 * The check, for an administrator only (the verifier needs one). Clears the pending mark first, so a write
	 * made while it runs marks another check rather than being swallowed. Does nothing when the backup is
	 * already retired (V4 Studio's own write re-stamped).
	 *
	 * @return array{ok:bool,reason:string}|null Null when nothing was due or nothing needed checking.
	 */
	public function run(): ?array {
		if ( ! self::is_pending() || ! current_user_can( 'manage_options' ) || self::is_render() ) {
			return null;
		}

		$plugin = Plugin::instance();

		// Elementor's atomic editor is off: there is nothing to check yet. The mark stays, so the check runs once it is on.
		if ( method_exists( $plugin, 'design_system_service' ) && method_exists( $plugin->design_system_service(), 'atomic_editor_active' ) && false === $plugin->design_system_service()->atomic_editor_active() ) {
			return null;
		}

		delete_option( self::PENDING_OPTION );

		if ( ! method_exists( $plugin, 'design_system_service' ) || $plugin->fallback_retired() ) {
			return null;
		}

		/*
		 * The same verification as "Verify Now", without its clearing of Elementor's CSS files: the verifier
		 * reads Elementor's stores, and rebuilding every stylesheet after each outside class edit is waste.
		 */
		$result = $plugin->design_system_service()->verify_and_stamp_fallback_retirement();

		return [ 'ok' => ! empty( $result['ok'] ), 'reason' => (string) ( $result['reason'] ?? '' ) ];
	}

	/**
	 * A front-end, preview or editor page being rendered: the one place the check must never run. An
	 * admin page, an AJAX call, a REST call or WP-CLI is not a render. At shutdown a render has already sent
	 * its page, but it is still a render: a visitor's request never writes.
	 */
	private static function is_render(): bool {
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}

		return ! is_admin();
	}
}
