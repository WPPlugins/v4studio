<?php
/**
 * Request input accessors for the V4 Studio admin screens.
 *
 * Shared by the admin page and the Tokens screen.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Request readers for the admin page and the Tokens screen. Every helper applies the sanitizer for its type to
 * what it returns.
 */
trait Admin_Request {

	/** One scalar $_POST value, unslashed and with markup stripped; an array, object or absent value gives $default. */
	private function get_posted_string( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX handlers call verify_ajax() before reading request data.
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return $default;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX handlers call verify_ajax() before reading request data.
		return wp_strip_all_tags( wp_unslash( (string) $_POST[ $key ] ) );
	}

	private function get_posted_key( string $key, string $default = '' ): string {
		return sanitize_key( $this->get_posted_string( $key, $default ) );
	}

	/**
	 * Cleans a backup file's token list before anything reads it.
	 *
	 * A backup stores token values as `--name: value` lines in a `:root { ... }` block. That is not
	 * plain text, so sanitize_text_field() would collapse its line breaks. Instead this removes
	 * invalid UTF-8, markup (a <style> wrapper is unwrapped first) and control characters other
	 * than tab and line breaks. The importer then reads the `--name: value` pairs from what is
	 * left, and each value must pass the same checks as the Design Tokens screen.
	 */
	private function sanitize_css_input( string $css ): string {
		$css = wp_check_invalid_utf8( $css, true );
		$css = (string) preg_replace( '#</?style\b[^>]*>#i', '', $css );
		$css = wp_strip_all_tags( $css );

		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $css );
	}

	private function get_posted_array( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX handlers call verify_ajax() before reading request data.
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
			return [];
		}

		// Markup is stripped from every value here; the receiving domain sanitizer then cleans each one for its type.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- AJAX handlers call verify_ajax() before reading request data.
		return map_deep( wp_unslash( $_POST[ $key ] ), 'wp_strip_all_tags' );
	}

	private function get_admin_page_param(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress admin page routing uses the sanitized page query arg.
		return isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	}
}
