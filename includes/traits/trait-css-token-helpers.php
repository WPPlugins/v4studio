<?php
/**
 * Shared CSS tokenizing helpers.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait CSS_Token_Helpers {
	private function split_css_top_level( string $value, string $delimiter ): array {
		$parts   = [];
		$current = '';
		$depth   = 0;
		$quote   = '';
		$length  = strlen( $value );

		for ( $index = 0; $index < $length; $index++ ) {
			$character = $value[ $index ];

			if ( '' !== $quote ) {
				$current .= $character;
				if ( $character === $quote && ( 0 === $index || '\\' !== $value[ $index - 1 ] ) ) {
					$quote = '';
				}
				continue;
			}

			if ( in_array( $character, [ '"', "'" ], true ) ) {
				$quote = $character;
				$current .= $character;
				continue;
			}

			if ( '(' === $character ) {
				++$depth;
			} elseif ( ')' === $character ) {
				$depth = max( 0, $depth - 1 );
			}

			if ( $delimiter === $character && 0 === $depth ) {
				if ( '' !== trim( $current ) ) {
					$parts[] = trim( $current );
				}
				$current = '';
				continue;
			}

			$current .= $character;
		}

		if ( '' !== trim( $current ) ) {
			$parts[] = trim( $current );
		}

		return $parts;
	}
}
