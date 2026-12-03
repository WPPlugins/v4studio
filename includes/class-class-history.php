<?php
/**
 * Shipped class history: which definition of each class every public release of V4 Studio shipped.
 *
 * defaults/class-history.json lists, per class, the hash of each definition a release shipped and the releases
 * that shipped it. Update Changed Classes reads it to tell a class the site never changed (its stored definition
 * equals one a release shipped) from one the site changed (Keep Elementor's Version, or another edit, rewrote it).
 *
 * The hash is of the class's parsed definition: every variant (media query and state) with its declarations in
 * source order, whitespace normalised. It is computed from the stored source text through the plugin's own
 * parser, never through Elementor's converter, so it does not move with Elementor versions.
 * The file is built with Class_History::build() (in this class), one input per public release, oldest first, by
 * tools/build-class-history.sh (every public Free release's classes.css from git, then the current one). Only the
 * classes the current release ships are keys: a class 1.1.1 renamed is not, so its old name is never matched.
 *
 * Since Free 1.1.2 (fix list item 9) the file also holds, under "definitions", the CSS of every earlier definition
 * that differs from the current one. An install on a site that already holds an earlier V4 Studio's classes uses it
 * to recognise them (Default_Design_System::recognise_earlier_releases()) and records that definition as the site's
 * copy, so they show as optional updates instead of as differences.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Class_History {

	public const SCHEMA = 1;

	/** @var array<string,array>|null Loaded file, by path. */
	private static $loaded = [];

	/**
	 * Group parsed class items (CSS_Parser::parse_classes()['items']) by class name, keeping source order.
	 *
	 * @return array<string,array<int,array>>
	 */
	public static function group_by_class( array $items ): array {
		$out = [];

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$label = self::label( (string) ( $item['class_name'] ?? '' ) );

			if ( '' !== $label ) {
				$out[ $label ][] = $item;
			}
		}

		return $out;
	}

	/** A class name as the plugin keys it everywhere else (sanitize_html_class, without depending on WordPress). */
	public static function label( string $name ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $name );
	}

	/**
	 * The canonical form of one class's definition: [ [ variant key, [ [property, value], ... ] ], ... ], variants
	 * sorted by key so the order of @media blocks in the stored source does not matter. Declarations keep their
	 * order, since a shorthand and its longhand depend on it.
	 *
	 * @param array<int,array> $items The class's parsed items.
	 */
	public static function canonical( array $items ): array {
		$variants = [];

		foreach ( $items as $item ) {
			$declarations = [];

			foreach ( (array) ( $item['declarations'] ?? [] ) as $property => $value ) {
				$declarations[] = [ strtolower( trim( (string) $property ) ), self::normalise_value( (string) $value ) ];
			}

			$variants[] = [ self::variant_key( $item ), $declarations ];
		}

		usort(
			$variants,
			static function ( array $a, array $b ): int {
				return [ $a[0], wp_json_encode( $a[1] ) ] <=> [ $b[0], wp_json_encode( $b[1] ) ];
			}
		);

		return $variants;
	}

	/** Media query (normalised) and state, the identity of one variant of a class. */
	public static function variant_key( array $item ): string {
		$media = strtolower( (string) preg_replace( '/\s*:\s*/', ': ', self::normalise_value( (string) ( $item['media_query'] ?? '' ) ) ) );
		$state = strtolower( trim( (string) ( $item['state'] ?? '' ) ) );

		return $media . '|' . $state;
	}

	/** The hash of one class's definition: 16 hex characters. */
	public static function definition_hash( array $items ): string {
		return substr( hash( 'sha256', (string) wp_json_encode( self::canonical( $items ) ) ), 0, 16 );
	}

	/** Whitespace runs to one space, none inside parentheses edges, one after each comma. */
	public static function normalise_value( string $value ): string {
		$value = trim( (string) preg_replace( '/\s+/', ' ', $value ) );
		$value = (string) preg_replace( '/\s*,\s*/', ', ', $value );
		$value = (string) preg_replace( '/\(\s+/', '(', $value );

		return (string) preg_replace( '/\s+\)/', ')', $value );
	}

	/**
	 * Build the history file's data from parsed class documents, one per release, oldest first.
	 *
	 * @param array<string,array> $releases Release => parsed items.
	 * @return array{schema:int,releases:string[],classes:array<string,array<string,string[]>>}
	 */
	public static function build( array $releases ): array {
		$classes = [];

		foreach ( $releases as $release => $items ) {
			foreach ( self::group_by_class( $items ) as $label => $class_items ) {
				$classes[ $label ][ self::definition_hash( $class_items ) ][] = (string) $release;
			}
		}

		ksort( $classes );

		return [
			'schema'   => self::SCHEMA,
			'releases' => array_map( 'strval', array_keys( $releases ) ),
			'classes'  => $classes,
		];
	}

	/**
	 * The history file, read once per request. Empty classes when it is missing or malformed, so every class reads
	 * as "does not match a released version" (listed, never ticked) rather than as unchanged.
	 *
	 * @return array{schema:int,releases:string[],classes:array<string,array<string,string[]>>}
	 */
	public static function load( ?string $path = null ): array {
		$path = $path ?? ( defined( 'V4STUDIO_DIR' ) ? V4STUDIO_DIR . 'defaults/class-history.json' : '' );

		if ( isset( self::$loaded[ $path ] ) ) {
			return self::$loaded[ $path ];
		}

		$empty = [ 'schema' => self::SCHEMA, 'releases' => [], 'classes' => [] ];
		$data  = ( '' !== $path && is_readable( $path ) ) ? json_decode( (string) file_get_contents( $path ), true ) : null;

		if ( ! is_array( $data ) || self::SCHEMA !== ( $data['schema'] ?? null ) || ! is_array( $data['classes'] ?? null ) ) {
			$data = $empty;
		}

		self::$loaded[ $path ] = $data;

		return $data;
	}

	/**
	 * The earlier definitions of a class, hash => CSS, newest release first; empty when it never changed.
	 *
	 * @return array<string,string>
	 */
	public static function earlier_definitions( array $history, string $label ): array {
		$definitions = is_array( $history['definitions'][ $label ] ?? null ) ? $history['definitions'][ $label ] : [];
		$order       = array_flip( array_map( 'strval', (array) ( $history['releases'] ?? [] ) ) );
		$newest      = [];

		foreach ( $definitions as $hash => $css ) {
			if ( ! is_string( $css ) || '' === trim( $css ) ) {
				continue;
			}

			$rank = -1;

			foreach ( self::releases_for( $history, $label, (string) $hash ) as $release ) {
				$rank = max( $rank, (int) ( $order[ $release ] ?? -1 ) );
			}

			$newest[ (string) $hash ] = $rank;
		}

		arsort( $newest );
		$out = [];

		foreach ( array_keys( $newest ) as $hash ) {
			$out[ (string) $hash ] = (string) $definitions[ $hash ];
		}

		return $out;
	}

	/**
	 * The releases that shipped this exact definition of the class; empty when none did.
	 *
	 * @return string[]
	 */
	public static function releases_for( array $history, string $label, string $hash ): array {
		$entry = $history['classes'][ $label ][ $hash ] ?? null;

		return is_array( $entry ) ? array_values( array_map( 'strval', $entry ) ) : [];
	}
}
