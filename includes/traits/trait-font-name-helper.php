<?php
/**
 * Shared font-family-name parsing.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Font_Name_Helper {
	private function font_family_name_from_value( string $value ): string {
		$family = trim( explode( ',', $value )[0] ?? $value );
		$family = trim( $family, " \t\n\r\0\x0B'\"" );

		return '' !== $family ? $family : trim( $value );
	}
}
