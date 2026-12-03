<?php
/**
 * Cleanup when V4 Studio for Elementor is uninstalled.
 *
 * @package V4STUDIO
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove this site's V4 Studio data: its settings and the plugin's own records.
 *
 * Kept: Elementor's variables and classes; `_v4studio_elementor_data_backup` and `_v4studio_elementor_data_backup_time`
 * post meta, copies of page data an earlier version made and when, which stay the site owner's; and `v4studio_variables_id_map` with
 * `v4studio_variables_bootstrap`, V4 Studio's record of which Elementor variables it created, so a reinstall
 * recognises them. Those two are kept or removed together.
 */
function v4studio_uninstall_site_data(): void {
	delete_option( 'v4studio_settings' );
	// Class-order records an earlier version stored.
	delete_option( 'v4studio_class_order_stamp' );
	delete_option( 'v4studio_class_order_guard_log' );
	// One-time markers and migration records that earlier versions stored.
	delete_option( 'v4studio_kit_css_variable_cleanup' );
	delete_option( 'v4studio_retired_variable_cleanup' );
	delete_option( 'v4studio_portable_class_references_version' );
	delete_option( 'v4studio_portable_class_migration_cursor' );
	delete_option( 'v4studio_portable_class_migration_attempts' );
	delete_option( 'v4studio_pending_class_unlink' );

	$fallback_css_key = get_option( 'v4studio_fallback_css_key', '' );

	if ( is_string( $fallback_css_key ) && '' !== $fallback_css_key ) {
		delete_transient( $fallback_css_key );
	}

	delete_option( 'v4studio_fallback_css_key' );

	// Remove the font discovery cache and its timeout without touching font files or native data.
	delete_transient( 'v4studio_custom_font_faces' );

	// Font-display, font-preload and notice records that earlier builds stored.
	delete_option( 'v4studio_font_display_applied' );
	delete_transient( 'v4studio_font_preloads' );
	delete_metadata( 'user', 0, 'v4studio_font_display_notice_dismissed', '', true );

	// Re-verification after outside Elementor writes: the pending mark, and dismissed backup notices.
	delete_option( 'v4studio_fallback_reverify_pending' );
	delete_metadata( 'user', 0, 'v4studio_backup_notice_dismissed', '', true );

	// The option a site administrator may add to keep the backup stylesheet on (V4 Studio reads it, never writes it).
	delete_option( 'v4studio_force_fallback_css' );

	// The Tokens save lock (Tokens_Screen::SAVE_LOCK_OPTION), normally gone when each save ends.
	delete_option( 'v4studio_tokens_save_lock' );

	// Update Changed Classes: the last run, kept for Undo (Class_Update_Service::UNDO_OPTION).
	delete_option( 'v4studio_class_update_undo' );

	// Class variants a write replaced and no font stack repair has settled yet (Global_Classes_Service::FONT_STACK_REWRITES_OPTION).
	delete_option( 'v4studio_font_stack_rewrites' );

	// A scheduled event that earlier versions could leave.
	wp_clear_scheduled_hook( 'v4studio_continue_class_unlink' );
}

if ( is_multisite() ) {
	// delete_option() only ever touches the current site's options table, so a network
	// uninstall has to visit each site or it orphans data on all but one of them.
	$v4studio_site_ids = get_sites(
		[
			'fields'                 => 'ids',
			'number'                 => 0,
			'update_site_meta_cache' => false,
		]
	);

	foreach ( (array) $v4studio_site_ids as $v4studio_site_id ) {
		switch_to_blog( (int) $v4studio_site_id );
		v4studio_uninstall_site_data();
		restore_current_blog();
	}
} else {
	v4studio_uninstall_site_data();
}
