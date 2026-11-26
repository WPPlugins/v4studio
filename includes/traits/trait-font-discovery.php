<?php
/**
 * Shared Elementor font-discovery logic for the admin pages.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Font_Discovery {
	/** @var array{custom: array<int, string>, google: array<int, string>}|null */
	private ?array $v4studio_font_groups_cache = null;

	private function get_font_options(): array {
		$groups = $this->get_font_groups();
		$fonts = array_merge( $groups['custom'] ?? [], $groups['google'] ?? [] );

		$fonts = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $fonts ) ) ) );
		natcasesort( $fonts );

		return array_values( $fonts );
	}

	private function get_font_groups(): array {
		if ( null !== $this->v4studio_font_groups_cache ) {
			return $this->v4studio_font_groups_cache;
		}

		$this->v4studio_font_groups_cache = [
			'custom' => $this->get_elementor_custom_fonts(),
			'google' => $this->get_google_font_options(),
		];

		return $this->v4studio_font_groups_cache;
	}

	private function get_google_font_options(): array {
		$fonts = [];

		if ( class_exists( '\Elementor\Fonts' ) && method_exists( '\Elementor\Fonts', 'get_fonts' ) ) {
			$elementor_fonts = \Elementor\Fonts::get_fonts();

			if ( is_array( $elementor_fonts ) ) {
				$fonts = array_keys( $elementor_fonts );
			}
		}

		if ( ! $fonts ) {
			$fonts = [
				'Inter',
				'Poppins',
				'Roboto',
				'Open Sans',
				'Lato',
				'Montserrat',
				'Oswald',
				'Raleway',
				'Merriweather',
				'Playfair Display',
				'Nunito Sans',
				'Source Sans 3',
				'Work Sans',
				'DM Sans',
				'Manrope',
				'Abel',
			];
		}

		$fonts = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $fonts ) ) ) );
		natcasesort( $fonts );

		return array_values( $fonts );
	}

	private function get_elementor_custom_fonts(): array {
		$post_types = $this->get_elementor_custom_font_post_types();
		$fonts = [];

		if ( empty( $post_types ) ) {
			return [];
		}

		$posts = get_posts(
			[
				'post_type'      => $post_types,
				'post_status'    => [ 'publish', 'draft', 'private' ],
				'posts_per_page' => 200,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			]
		);

		foreach ( $posts as $post_id ) {
			$title = get_the_title( $post_id );

			if ( is_string( $title ) && '' !== trim( $title ) ) {
				$fonts[] = $title;
			}
		}

		$fonts = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $fonts ) ) ) );
		natcasesort( $fonts );

		return array_values( $fonts );
	}

	private function get_elementor_custom_font_faces(): array {
		$cache_key = 'v4studio_custom_font_faces';
		$cached = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$post_types = $this->get_elementor_custom_font_post_types();
		$font_faces = [];

		if ( empty( $post_types ) ) {
			return [];
		}

		$posts = get_posts(
			[
				'post_type'      => $post_types,
				'post_status'    => [ 'publish', 'draft', 'private' ],
				'posts_per_page' => 200,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			]
		);

		foreach ( $posts as $post_id ) {
			$family = sanitize_text_field( (string) get_the_title( $post_id ) );

			if ( '' === $family ) {
				continue;
			}

			$meta = get_post_meta( $post_id );

			foreach ( $meta as $values ) {
				foreach ( (array) $values as $value ) {
					$faces = $this->extract_font_faces_from_value( self::decode_font_metadata( $value ), $family );

					foreach ( $faces as $face ) {
						$key = $face['family'] . '|' . $face['url'] . '|' . $face['weight'] . '|' . $face['style'];
						$font_faces[ $family ][ $key ] = $face;
					}
				}
			}
		}

		foreach ( $font_faces as $family => $faces ) {
			$font_faces[ $family ] = array_values( $faces );
		}

		set_transient( $cache_key, $font_faces, HOUR_IN_SECONDS );

		return $font_faces;
	}

	public function clear_font_faces_cache_on_save( int $post_id ): void {
		if ( ! in_array( get_post_type( $post_id ), $this->get_elementor_custom_font_post_types(), true ) ) {
			return;
		}

		delete_transient( 'v4studio_custom_font_faces' );
	}

	/** Legacy font metadata contains arrays/scalars, never executable PHP objects. */
	private static function decode_font_metadata( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) { return $value; }
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- legacy WordPress metadata, classes explicitly disabled; not an HTTP import decoder.
		return unserialize( trim( $value ), [ 'allowed_classes' => false ] );
	}

	private function extract_font_faces_from_value( $value, string $family, array $context = [] ): array {
		$faces = [];

		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}

		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );

			if ( is_array( $decoded ) ) {
				return $this->extract_font_faces_from_value( $decoded, $family, $context );
			}
		}

		if ( is_array( $value ) ) {
			$local_context = $context;

			foreach ( $value as $key => $child ) {
				$key = strtolower( (string) $key );

				if ( is_scalar( $child ) ) {
					if ( str_contains( $key, 'weight' ) ) {
						$local_context['weight'] = self::font_face_weight( $child );
					}

					if ( str_contains( $key, 'style' ) ) {
						$local_context['style'] = self::font_face_style( $child );
					}
				}
			}

			foreach ( $value as $child ) {
				$faces = array_merge( $faces, $this->extract_font_faces_from_value( $child, $family, $local_context ) );
			}

			return $faces;
		}

		$url = $this->font_url_from_value( $value );

		if ( $url ) {
			$faces[] = [
				'family' => $family,
				'url'    => sanitize_url( $url ),
				'weight' => $context['weight'] ?? '400',
				'style'  => $context['style'] ?? 'normal',
				'format' => $this->font_format_from_url( $url ),
			];
		}

		return $faces;
	}

	/**
	 * Both values are written unquoted into an admin @font-face block (loadCustomFont), so
	 * anything outside the @font-face grammar falls back rather than reaching the stylesheet.
	 */
	private static function font_face_weight( $value ): string {
		$value = strtolower( trim( (string) $value ) );

		return preg_match( '/^(?:normal|bold|\d{3}(?:\s+\d{3})?)$/D', $value ) ? $value : '400';
	}

	private static function font_face_style( $value ): string {
		$value = strtolower( trim( (string) $value ) );

		return in_array( $value, [ 'normal', 'italic', 'oblique' ], true ) ? $value : 'normal';
	}

	private function font_url_from_value( $value ): string {
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			$url = wp_get_attachment_url( absint( $value ) );

			return $this->is_font_url( $url ) ? (string) $url : '';
		}

		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = trim( $value );

		return $this->is_font_url( $value ) ? $value : '';
	}

	private function is_font_url( $url ): bool {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		return (bool) preg_match( '/\.(woff2?|ttf|otf|eot|svg)$/i', $path );
	}

	private function font_format_from_url( string $url ): string {
		$path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );

		if ( str_ends_with( $path, '.woff2' ) ) {
			return 'woff2';
		}

		if ( str_ends_with( $path, '.woff' ) ) {
			return 'woff';
		}

		if ( str_ends_with( $path, '.ttf' ) ) {
			return 'truetype';
		}

		if ( str_ends_with( $path, '.otf' ) ) {
			return 'opentype';
		}

		if ( str_ends_with( $path, '.svg' ) ) {
			return 'svg';
		}

		return 'embedded-opentype';
	}

	private function get_elementor_custom_font_post_types(): array {
		$registered = get_post_types( [], 'names' );
		$candidates = [
			'elementor_font',
			'elementor_custom_font',
		];

		foreach ( $registered as $post_type ) {
			if ( str_contains( (string) $post_type, 'elementor' ) && str_contains( (string) $post_type, 'font' ) ) {
				$candidates[] = (string) $post_type;
			}
		}

		return array_values( array_unique( array_intersect( $candidates, $registered ) ) );
	}
}
