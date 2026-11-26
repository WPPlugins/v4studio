<?php
/**
 * Brand Data (dynamic data) sanitiser.
 *
 * $defaults, $label_keys and $link_keys are supplied by the caller
 * (Admin_Page::default_dynamic_data(), ::dynamic_label_keys(), ::dynamic_link_keys()),
 * which is where those catalogues already lived.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Brand_Data_Sanitizer {

	public static function sanitize_dynamic_data( array $data, array $defaults, array $label_keys, array $link_keys ): array {
		// The catalogue is flat: nested values cannot be strings, URLs, or media IDs.
		foreach ( $data as $key => $value ) {
			if ( ! is_scalar( $value ) && null !== $value ) {
				unset( $data[ $key ] );
			}
		}
		$sanitized = $defaults;

		$sanitized['company_name'] = sanitize_text_field( $data['company_name'] ?? '' );
		$sanitized['logo_dark']    = self::sanitize_logo_id( $data['logo_dark'] ?? 0 );
		$sanitized['logo_light']   = self::sanitize_logo_id( $data['logo_light'] ?? 0 );
		$sanitized['phone']        = sanitize_text_field( $data['phone'] ?? '' );
		$sanitized['mobile']       = sanitize_text_field( $data['mobile'] ?? '' );
		$sanitized['email']        = sanitize_email( $data['email'] ?? '' );
		$sanitized['fax']          = sanitize_text_field( $data['fax'] ?? '' );
		$sanitized['address']      = sanitize_textarea_field( $data['address'] ?? '' );
		$sanitized['whatsapp']     = sanitize_text_field( $data['whatsapp'] ?? '' );
		$sanitized                 = self::sanitize_dynamic_labels( $sanitized, $data, $label_keys );
		$sanitized                 = self::sanitize_dynamic_links( $sanitized, $data, $link_keys );

		return $sanitized;
	}

	/**
	 * The logo tags print the attachment's URL on the frontend, so only an image is kept. The
	 * bundled SVG logos pass: wp_attachment_is_image() accepts any image/* MIME type.
	 */
	public static function sanitize_logo_id( $value ): int {
		$id = absint( $value );

		return $id > 0 && wp_attachment_is_image( $id ) ? $id : 0;
	}

	public static function sanitize_dynamic_labels( array $sanitized, array $data, array $label_keys ): array {
		foreach ( $label_keys as $key ) {
			$default_label = $sanitized[ $key . '_label' ];
			$label = sanitize_text_field( $data[ $key . '_label' ] ?? $default_label );
			$sanitized[ $key . '_label' ] = '' !== trim( $label ) ? wp_html_excerpt( $label, 80, '' ) : $default_label;
		}

		return $sanitized;
	}

	public static function sanitize_dynamic_links( array $sanitized, array $data, array $link_keys ): array {
		foreach ( $link_keys as $key ) {
			$sanitized[ $key ] = self::sanitize_dynamic_link_value( $data[ $key ] ?? '' );
		}

		if ( preg_match( '#^https?://#i', (string) ( $data['whatsapp'] ?? '' ) ) ) {
			$sanitized['whatsapp'] = self::sanitize_dynamic_link_value( $data['whatsapp'] );
		}

		return $sanitized;
	}

	/**
	 * A link field: markup removed, then cleaned as a URL. esc_url_raw() drops a protocol
	 * WordPress does not allow (such as javascript:) and adds http:// to a link typed without one.
	 */
	public static function sanitize_dynamic_link_value( $value ): string {
		if ( ! is_scalar( $value ) ) { return ''; }

		return esc_url_raw( wp_strip_all_tags( (string) $value ) );
	}
}
