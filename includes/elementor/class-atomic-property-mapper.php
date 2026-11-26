<?php
/**
 * CSS declaration to Elementor Atomic property mapper.
 *
 * Converts CSS declarations into Elementor Atomic properties. Schema validation
 * is injected by the design-system service so unsupported values remain reportable.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Atomic_Property_Mapper {
	use CSS_Token_Helpers;

	/**
	 * Validates a candidate Atomic prop by round-tripping a synthetic class item through
	 * Elementor. Injected because it lives on the service and stays private there.
	 *
	 * @var callable
	 */
	private $class_item_validator;

	/**
	 * Resolves an Elementor variable item to its scalar value. Injected for the same
	 * reason: it belongs to the variables area, not to the mapper.
	 *
	 * @var callable
	 */
	private $scalar_value_resolver;

	public function __construct( callable $class_item_validator, callable $scalar_value_resolver ) {
		$this->class_item_validator  = $class_item_validator;
		$this->scalar_value_resolver = $scalar_value_resolver;
	}


	/**
	 * Translate plain CSS declarations into Elementor's typed Atomic style props.
	 * Any declaration that the installed Elementor schema rejects is preserved in
	 * the variant's Custom CSS instead of invalidating the whole class.
	 */
	public function map_declarations_to_atomic_props( array $declarations, array $variable_ids = [] ): array {
		$props = [];
		$unmapped = [];
		$spacing = [ 'padding' => [], 'margin' => [] ];
		$border_sides = [ 'width' => [], 'style' => [] ];
		$transform_parts = [];
		$gap_parts = [];
		$background_parts = [];
		$transition_parts = [];
		$flex_parts = [];
		$flex_mapped_properties = [];
		$has_gap_shorthand_or_row_gap = false;

		foreach ( array_keys( $declarations ) as $raw_property ) {
			if ( in_array( CSS_Value_Utils::sanitize_css_property( (string) $raw_property ), [ 'gap', 'row-gap' ], true ) ) {
				$has_gap_shorthand_or_row_gap = true;
				break;
			}
		}

		foreach ( $declarations as $raw_property => $raw_value ) {
			$property = CSS_Value_Utils::sanitize_css_property( (string) $raw_property );
			$value = CSS_Value_Utils::sanitize_css_declaration_value( (string) $raw_value );

			if ( '' === $property || '' === $value ) {
				continue;
			}

			$unmapped[ $property ] = $value;

			if ( in_array( $property, [ 'padding', 'margin' ], true ) ) {
				$spacing[ $property ] = $this->expand_css_box_values( $value );
				continue;
			}

			$spacing_side = $this->spacing_side_from_property( $property );
			if ( null !== $spacing_side ) {
				$spacing[ $spacing_side['property'] ][ $spacing_side['side'] ] = $value;
				continue;
			}

			if ( in_array( $property, [ 'transform', 'transform-origin', 'perspective', 'perspective-origin' ], true ) ) {
				$transform_parts[ $property ] = $value;
				continue;
			}

			if ( in_array( $property, [ 'gap', 'row-gap' ], true ) || ( 'column-gap' === $property && $has_gap_shorthand_or_row_gap ) ) {
				$gap_parts[ $property ] = $value;
				continue;
			}

			if ( in_array( $property, [ 'background', 'background-color', 'background-clip' ], true ) ) {
				$background_parts[ $property ] = $value;
				continue;
			}

			if ( in_array( $property, [ 'transition', 'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay' ], true ) ) {
				$transition_parts[ $property ] = $value;
				continue;
			}

			if ( 'flex' === $property ) {
				$flex = $this->make_atomic_flex_prop( $value, $variable_ids );
				if ( null !== $flex && is_array( $flex['value'] ?? null ) ) {
					foreach ( [ 'flexGrow', 'flexShrink', 'flexBasis' ] as $flex_key ) {
						if ( isset( $flex['value'][ $flex_key ] ) ) {
							$flex_parts[ $flex_key ] = $flex['value'][ $flex_key ];
						}
					}
					$flex_mapped_properties[] = $property;
				}
				continue;
			}

			if ( in_array( $property, [ 'flex-grow', 'flex-shrink', 'flex-basis' ], true ) ) {
				$flex_part = $this->make_atomic_flex_longhand_part( $property, $value, $variable_ids );
				if ( null !== $flex_part ) {
					$flex_parts[ $flex_part['key'] ] = $flex_part['value'];
					$flex_mapped_properties[] = $property;
				}
				continue;
			}

			$border_side = $this->border_side_from_property( $property );
			if ( null !== $border_side ) {
				$border_sides[ $border_side['facet'] ][ $border_side['side'] ] = $value;
				continue;
			}

			if ( in_array( $property, [ 'border', 'outline' ], true ) ) {
				$shorthand_props = $this->make_atomic_line_shorthand_props( $property, $value, $variable_ids );
				$valid_shorthand = ! empty( $shorthand_props );

				foreach ( $shorthand_props as $shorthand_property => $shorthand_value ) {
					if ( ! $this->is_valid_atomic_prop( $shorthand_property, $shorthand_value ) ) {
						$valid_shorthand = false;
						break;
					}
				}

				if ( $valid_shorthand ) {
					$props = array_merge( $props, $shorthand_props );
					unset( $unmapped[ $property ] );
				}

				continue;
			}

			$candidate = $this->atomic_prop_for_declaration( $property, $value, $variable_ids );

			if ( null !== $candidate && $this->is_valid_atomic_prop( $candidate['property'], $candidate['value'] ) ) {
				$props[ $candidate['property'] ] = $candidate['value'];
				unset( $unmapped[ $property ] );
			}
		}

		foreach ( $spacing as $property => $sides ) {
			if ( empty( $sides ) ) {
				continue;
			}

			$spacing_prop = $this->make_atomic_spacing_prop( $sides, $variable_ids );

			if ( null !== $spacing_prop && $this->is_valid_atomic_prop( $property, $spacing_prop ) ) {
				$props[ $property ] = $spacing_prop;
				unset( $unmapped[ $property ] );

				foreach ( $this->spacing_longhand_properties( $property ) as $longhand_property ) {
					unset( $unmapped[ $longhand_property ] );
				}
			}
		}

		$border_props = $this->make_atomic_border_side_props( $border_sides, $variable_ids );

		foreach ( $border_props as $border_property => $border_value ) {
			if ( $this->is_valid_atomic_prop( $border_property, $border_value ) ) {
				$props[ $border_property ] = $border_value;

				foreach ( $this->border_longhand_properties() as $longhand_property ) {
					unset( $unmapped[ $longhand_property ] );
				}
			}
		}

		if ( ! empty( $transform_parts ) ) {
			$transform_prop = $this->make_atomic_transform_prop( $transform_parts, $variable_ids );

			if ( null !== $transform_prop && $this->is_valid_atomic_prop( 'transform', $transform_prop ) ) {
				$props['transform'] = $transform_prop;
				foreach ( array_keys( $transform_parts ) as $property ) {
					unset( $unmapped[ $property ] );
				}
			}
		}

		if ( ! empty( $gap_parts ) ) {
			$gap_prop = $this->make_atomic_gap_prop( $gap_parts, $variable_ids );
			if ( null !== $gap_prop && $this->is_valid_atomic_prop( 'gap', $gap_prop ) ) {
				$props['gap'] = $gap_prop;
				foreach ( array_keys( $gap_parts ) as $property ) {
					unset( $unmapped[ $property ] );
				}
			}
		}

		if ( ! empty( $flex_parts ) ) {
			$flex_prop = [
				'$$type' => 'flex',
				'value' => $flex_parts,
			];
			if ( $this->is_valid_atomic_prop( 'flex', $flex_prop ) ) {
				$props['flex'] = $flex_prop;
				foreach ( array_unique( $flex_mapped_properties ) as $property ) {
					unset( $unmapped[ $property ] );
				}
			}
		}

		if ( ! empty( $background_parts ) ) {
			$background_prop = $this->make_atomic_background_prop( $background_parts, $variable_ids );
			if ( null !== $background_prop && $this->is_valid_atomic_prop( 'background', $background_prop ) ) {
				$props['background'] = $background_prop;
				foreach ( array_keys( $background_parts ) as $property ) {
					unset( $unmapped[ $property ] );
				}
			}
		}

		if ( ! empty( $transition_parts ) ) {
			$transition_prop = $this->make_atomic_transition_prop_from_parts( $transition_parts );
			if ( null !== $transition_prop && $this->is_valid_atomic_prop( 'transition', $transition_prop ) ) {
				$props['transition'] = $transition_prop;
				foreach ( array_keys( $transition_parts ) as $property ) {
					unset( $unmapped[ $property ] );
				}
			}
		}

		return [
			'props'    => $props,
			'unmapped' => $unmapped,
		];
	}

	public function atomic_prop_for_declaration( string $property, string $value, array $variable_ids ): ?array {
		$size_properties = [
			'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height',
			'font-size', 'letter-spacing', 'word-spacing', 'line-height', 'column-gap',
			'border-radius', 'border-width', 'border-top-width', 'border-right-width',
			'border-bottom-width', 'border-left-width', 'outline-width', 'outline-offset',
			'scroll-margin-top', 'inset-block-start', 'inset-inline-end',
			'inset-block-end', 'inset-inline-start',
		];
		$string_properties = [
			'display', 'overflow', 'aspect-ratio', 'object-fit', 'position',
			'font-weight', 'text-align', 'font-style', 'text-decoration', 'text-transform',
			'direction', 'cursor', 'all', 'border-style', 'border-top-style',
			'border-right-style', 'border-bottom-style', 'border-left-style',
			'outline-style', 'mix-blend-mode',
			'flex-direction', 'flex-wrap', 'grid-template-columns', 'grid-template-rows',
			'grid-auto-flow', 'justify-content', 'justify-items', 'align-content', 'align-items',
			'align-self', 'content', 'appearance', 'clip-path',
		];
		$number_properties = [ 'z-index', 'column-count', 'order' ];
		$logical_insets = [
			'top' => 'inset-block-start',
			'right' => 'inset-inline-end',
			'bottom' => 'inset-block-end',
			'left' => 'inset-inline-start',
		];

		if ( isset( $logical_insets[ $property ] ) ) {
			return [
				'property' => $logical_insets[ $property ],
				'value'    => $this->make_atomic_size_value( $value, $variable_ids ),
			];
		}

		if ( in_array( $property, $size_properties, true ) ) {
			return [
				'property' => $property,
				'value'    => $this->make_atomic_size_value( $value, $variable_ids ),
			];
		}

		if ( in_array( $property, [ 'grid-auto-rows', 'grid-auto-columns' ], true ) ) {
			return [
				'property' => $property,
				'value'    => $this->make_atomic_size_value( $value, $variable_ids ),
			];
		}

		if ( in_array( $property, [ 'grid-column', 'grid-row' ], true ) ) {
			return [
				'property' => $property,
				'value'    => [ '$$type' => 'span', 'value' => $value ],
			];
		}

		if ( in_array( $property, [ 'color', 'border-color', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'outline-color' ], true ) && $this->is_safe_atomic_color_value( $value ) ) {
			return [
				'property' => $property,
				'value'    => $this->make_atomic_color_value( $value, $variable_ids ),
			];
		}

		if ( 'text-decoration-line' === $property ) {
			return [
				'property' => 'text-decoration',
				'value'    => [ '$$type' => 'string', 'value' => $value ],
			];
		}

		if ( 'font-family' === $property ) {
			return [
				'property' => $property,
				'value'    => $this->make_atomic_variable_or_plain_value( $value, 'global-font-variable', 'string', $variable_ids ),
			];
		}

		if ( in_array( $property, [ 'border-style', 'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style', 'outline-style' ], true ) ) {
			$value = $this->resolve_atomic_enum_variable_value(
				$value,
				$variable_ids,
				[ 'none', 'solid', 'dashed', 'dotted', 'double', 'groove', 'ridge', 'inset', 'outset' ]
			);
		}

		if ( in_array( $property, $string_properties, true ) ) {
			if ( 'text-align' === $property ) {
				$value = [ 'left' => 'start', 'right' => 'end' ][ strtolower( $value ) ] ?? $value;
			}
			return [
				'property' => $property,
				'value'    => [ '$$type' => 'string', 'value' => $value ],
			];
		}

		if ( in_array( $property, $number_properties, true ) && is_numeric( $value ) ) {
			return [
				'property' => $property,
				'value'    => [ '$$type' => 'number', 'value' => 0 + $value ],
			];
		}

		if ( 'object-position' === $property ) {
			$object_position = $this->make_atomic_object_position_prop( $value, $variable_ids );
			return null === $object_position ? null : [ 'property' => $property, 'value' => $object_position ];
		}

		if ( 'flex' === $property ) {
			$flex = $this->make_atomic_flex_prop( $value, $variable_ids );
			return null === $flex ? null : [ 'property' => $property, 'value' => $flex ];
		}

		if ( in_array( $property, [ 'text-stroke', '-webkit-text-stroke' ], true ) ) {
			$stroke = $this->make_atomic_text_stroke_prop( $value, $variable_ids );
			return null === $stroke ? null : [ 'property' => 'stroke', 'value' => $stroke ];
		}

		if ( 'opacity' === $property && ( is_numeric( $value ) || preg_match( '/^-?(?:\d+|\d*\.\d+)%$/', $value ) ) ) {
			$is_percentage = str_ends_with( $value, '%' );
			$opacity = (float) rtrim( $value, '%' );
			$opacity = ! $is_percentage && $opacity <= 1 ? $opacity * 100 : $opacity;

			return [
				'property' => $property,
				'value'    => [ '$$type' => 'size', 'value' => [ 'size' => $opacity, 'unit' => '%' ] ],
			];
		}

		if ( 'box-shadow' === $property ) {
			$shadow = $this->make_atomic_box_shadow_prop( $value, $variable_ids );

			return null === $shadow ? null : [ 'property' => $property, 'value' => $shadow ];
		}

		if ( 'transition' === $property ) {
			$transition = $this->make_atomic_transition_prop( $value );

			return null === $transition ? null : [ 'property' => $property, 'value' => $transition ];
		}

		if ( in_array( $property, [ 'filter', 'backdrop-filter' ], true ) ) {
			$filter = $this->make_atomic_filter_prop( $value, $variable_ids );
			if ( null !== $filter ) {
				$filter['$$type'] = $property;
			}

			return null === $filter ? null : [ 'property' => $property, 'value' => $filter ];
		}

		return null;
	}

	public function make_atomic_box_shadow_prop( string $value, array $variable_ids ): ?array {
		$items = [];
		$has_none = false;
		$value = trim( $value );

		if ( 'none' === strtolower( $value ) ) {
			return [ '$$type' => 'box-shadow', 'value' => [] ];
		}

		foreach ( $this->split_css_top_level( $value, ',' ) as $shadow_value ) {
			foreach ( $this->resolve_atomic_shadow_variable_values( $shadow_value, $variable_ids ) as $resolved_shadow_value ) {
				if ( 'none' === strtolower( trim( $resolved_shadow_value ) ) ) {
					$has_none = true;
					continue;
				}

				$shadow = $this->make_atomic_single_box_shadow( $resolved_shadow_value, $variable_ids );

				if ( null === $shadow ) {
					return null;
				}

				$items[] = [ '$$type' => 'shadow', 'value' => $shadow ];
			}
		}

		return empty( $items ) && ! $has_none ? null : [ '$$type' => 'box-shadow', 'value' => $items ];
	}

	public function make_atomic_single_box_shadow( string $value, array $variable_ids ): ?array {
		$tokens = $this->split_css_value_tokens( $value );
		$position = null;
		$color = null;
		$sizes = [];

		foreach ( $tokens as $token ) {
			if ( 'inset' === strtolower( $token ) ) {
				$position = 'inset';
			} elseif ( $this->is_safe_atomic_color_value( $token ) ) {
				$color = $token;
			} else {
				$sizes[] = $token;
			}
		}

		if ( count( $sizes ) < 2 || count( $sizes ) > 4 ) {
			return null;
		}

		$shadow = [
			'hOffset'  => $this->make_atomic_size_value( $sizes[0], $variable_ids ),
			'vOffset'  => $this->make_atomic_size_value( $sizes[1], $variable_ids ),
			'blur'     => $this->make_atomic_size_value( $sizes[2] ?? '0', $variable_ids ),
			'spread'   => $this->make_atomic_size_value( $sizes[3] ?? '0', $variable_ids ),
			'color'    => $this->make_atomic_color_value( $color ?? 'rgba(0, 0, 0, 1)', $variable_ids ),
		];

		if ( null !== $position ) {
			$shadow['position'] = [ '$$type' => 'string', 'value' => $position ];
		}

		return $shadow;
	}

	public function resolve_atomic_shadow_variable_values( string $value, array $variable_ids ): array {
		$value = trim( $value );

		if ( ! preg_match( '/^var\(--([a-zA-Z0-9_-]+)\)$/', $value, $matches ) ) {
			return [ $value ];
		}

		$label = sanitize_key( $matches[1] );

		if ( ! str_starts_with( $label, 'shadow-' ) ) {
			return [ $value ];
		}

		$item = is_array( $variable_ids[ $label ]['item'] ?? null ) ? $variable_ids[ $label ]['item'] : [];
		$local_value = is_string( $variable_ids[ $label ]['local_value'] ?? null ) ? $variable_ids[ $label ]['local_value'] : '';

		if ( '' !== trim( $local_value ) ) {
			return $this->split_css_top_level( trim( $local_value ), ',' );
		}

		foreach ( [ 'value', 'raw_value', 'default' ] as $key ) {
			$shadow_value = $item[ $key ] ?? null;

			if ( is_string( $shadow_value ) && '' !== trim( $shadow_value ) ) {
				return $this->split_css_top_level( trim( $shadow_value ), ',' );
			}
		}

		/*
		 * A shadow token nothing has registered is left AS A VARIABLE REFERENCE.
		 *
		 * There used to be a hardcoded table of shadow values here, consulted when the token was
		 * not registered. It was a third definition of values that also live in defaults/ and in
		 * the built-in class presets, and it had drifted from both -- it resolved --shadow-xs to
		 * 0.08 alpha where everything shipped says 0.05, so removing the shipped variables would
		 * have silently restyled every class that referenced one.
		 *
		 * Returning the reference unchanged is the source-faithful answer. make_atomic_single_box_shadow()
		 * cannot parse a var() reference, so the prop comes back null and the declaration is preserved
		 * as class-level custom_css by the existing binding guard -- exactly what a user-authored
		 * `box-shadow: var(--my-shadow)` must do. Nothing is invented and nothing is flattened.
		 */
		return [ $value ];
	}

	public function make_atomic_gap_prop( array $parts, array $variable_ids ): ?array {
		$row = $parts['row-gap'] ?? null;
		$column = $parts['column-gap'] ?? null;

		if ( isset( $parts['gap'] ) ) {
			$values = $this->split_css_value_tokens( $parts['gap'] );
			if ( empty( $values ) || count( $values ) > 2 ) {
				return null;
			}
			$row = $values[0];
			$column = $values[1] ?? $values[0];
		}

		if ( null === $row || null === $column ) {
			return null;
		}

		if ( $row === $column ) {
			return $this->make_atomic_size_value( $row, $variable_ids );
		}

		return [
			'$$type' => 'layout-direction',
			'value' => [
				'column' => $this->make_atomic_size_value( $column, $variable_ids ),
				'row' => $this->make_atomic_size_value( $row, $variable_ids ),
			],
		];
	}

	public function make_atomic_object_position_prop( string $value, array $variable_ids ): ?array {
		$keywords = [
			'center center', 'center left', 'center right', 'top center', 'top left',
			'top right', 'bottom center', 'bottom left', 'bottom right',
		];
		$normalized = strtolower( trim( preg_replace( '/\s+/', ' ', $value ) ?? $value ) );
		$single_keyword_positions = [
			'center' => 'center center',
			'top'    => 'top center',
			'right'  => 'center right',
			'bottom' => 'bottom center',
			'left'   => 'center left',
		];

		if ( isset( $single_keyword_positions[ $normalized ] ) ) {
			$normalized = $single_keyword_positions[ $normalized ];
		}

		if ( in_array( $normalized, $keywords, true ) ) {
			return [ '$$type' => 'string', 'value' => $normalized ];
		}

		$values = $this->split_css_value_tokens( $value );
		if ( 2 !== count( $values ) ) {
			return null;
		}

		return [
			'$$type' => 'object-position',
			'value' => [
				'x' => $this->make_atomic_size_value( $values[0], $variable_ids ),
				'y' => $this->make_atomic_size_value( $values[1], $variable_ids ),
			],
		];
	}

	public function make_atomic_flex_prop( string $value, array $variable_ids ): ?array {
		$values = $this->split_css_value_tokens( $value );
		if ( empty( $values ) || count( $values ) > 3 ) {
			return null;
		}

		if ( 'none' === strtolower( $value ) ) {
			$values = [ '0', '1', 'auto' ];
		} elseif ( 'auto' === strtolower( $value ) ) {
			$values = [ '1', '1', 'auto' ];
		} elseif ( 1 === count( $values ) && is_numeric( $values[0] ) ) {
			$values = [ $values[0], '1', '0%' ];
		} elseif ( 2 === count( $values ) && is_numeric( $values[0] ) ) {
			$values = [ $values[0], '1', $values[1] ];
		}

		if ( count( $values ) < 3 || ! is_numeric( $values[0] ) || ! is_numeric( $values[1] ) ) {
			return null;
		}

		return [
			'$$type' => 'flex',
			'value' => [
				'flexGrow' => [ '$$type' => 'number', 'value' => (float) $values[0] ],
				'flexShrink' => [ '$$type' => 'number', 'value' => (float) $values[1] ],
				'flexBasis' => $this->make_atomic_flex_basis_value( $values[2], $variable_ids ),
			],
		];
	}

	public function make_atomic_flex_longhand_part( string $property, string $value, array $variable_ids ): ?array {
		if ( in_array( $property, [ 'flex-grow', 'flex-shrink' ], true ) ) {
			if ( ! is_numeric( $value ) ) {
				return null;
			}

			return [
				'key'   => 'flex-grow' === $property ? 'flexGrow' : 'flexShrink',
				'value' => [ '$$type' => 'number', 'value' => (float) $value ],
			];
		}

		if ( 'flex-basis' === $property ) {
			return [
				'key'   => 'flexBasis',
				'value' => $this->make_atomic_flex_basis_value( $value, $variable_ids ),
			];
		}

		return null;
	}

	public function make_atomic_flex_basis_value( string $value, array $variable_ids ): array {
		if ( 'auto' === strtolower( trim( $value ) ) ) {
			return [ '$$type' => 'size', 'value' => [ 'size' => 'auto', 'unit' => 'custom' ] ];
		}

		return $this->make_atomic_size_value( $value, $variable_ids );
	}

	public function make_atomic_text_stroke_prop( string $value, array $variable_ids ): ?array {
		$tokens = $this->split_css_value_tokens( $value );
		if ( 2 !== count( $tokens ) ) {
			return null;
		}

		$color = null;
		$width = null;
		foreach ( $tokens as $token ) {
			$kind = $this->atomic_text_stroke_token_kind( $token, $variable_ids );

			if ( 'color' === $kind && null === $color ) {
				$color = $token;
			} elseif ( 'width' === $kind && null === $width ) {
				$width = $token;
			}
		}

		// Preserve valid shorthand values whose custom variable names do not reveal their type.
		if ( null === $color && null !== $width ) {
			$color = $tokens[0] === $width ? $tokens[1] : $tokens[0];
		} elseif ( null === $width && null !== $color ) {
			$width = $tokens[0] === $color ? $tokens[1] : $tokens[0];
		}

		if ( null === $color || null === $width ) {
			return null;
		}

		return [
			'$$type' => 'stroke',
			'value' => [
				'color' => $this->make_atomic_color_value( $color, $variable_ids ),
				'width' => $this->make_atomic_size_value( $width, $variable_ids ),
			],
		];
	}

	public function atomic_text_stroke_token_kind( string $token, array $variable_ids ): string {
		$token = trim( $token );

		if ( preg_match( '/^var\(--([a-zA-Z0-9_-]+)\)$/', $token, $matches ) ) {
			$label = sanitize_key( $matches[1] );
			$item = is_array( $variable_ids[ $label ]['item'] ?? null ) ? $variable_ids[ $label ]['item'] : [];
			$type = sanitize_key( (string) ( $item['type'] ?? '' ) );

			if ( str_contains( $type, 'color-variable' ) ) {
				return 'color';
			}

			if ( str_contains( $type, 'size-variable' ) ) {
				return 'width';
			}

			if ( str_starts_with( $label, 'color-' ) ) {
				return 'color';
			}

			if ( preg_match( '/^(?:size|space|radius|layout-width|border-width|padding|gap)-/', $label ) ) {
				return 'width';
			}

			$local_value = is_string( $variable_ids[ $label ]['local_value'] ?? null ) ? trim( $variable_ids[ $label ]['local_value'] ) : '';
			if ( '' === $local_value ) {
				$local_value = call_user_func( $this->scalar_value_resolver, $item );
			}

			if ( '' !== $local_value && $local_value !== $token ) {
				return $this->is_safe_atomic_color_value( $local_value ) ? 'color' : 'width';
			}

			return '';
		}

		return $this->is_safe_atomic_color_value( $token ) ? 'color' : 'width';
	}

	public function make_atomic_background_prop( array $parts, array $variable_ids ): ?array {
		$value = [];
		$background = $parts['background'] ?? '';
		$color = $parts['background-color'] ?? '';

		if ( '' !== $background ) {
			if ( $this->is_safe_atomic_color_value( $background ) ) {
				$color = $background;
			} else {
				$background_value = $this->make_atomic_background_shorthand_value( $background, $variable_ids );
				if ( null === $background_value ) {
					return null;
				}
				$value = array_merge( $value, $background_value );
			}
		}

		if ( '' !== $color ) {
			$value['color'] = $this->make_atomic_color_value( $color, $variable_ids );
		}

		if ( isset( $parts['background-clip'] ) ) {
			$clip_map = [
				'border-box' => 'border-box', 'padding-box' => 'padding-box',
				'content-box' => 'content-box', 'text' => 'text',
			];
			$clip = strtolower( $parts['background-clip'] );
			if ( ! isset( $clip_map[ $clip ] ) ) {
				return null;
			}
			$value['clip'] = [ '$$type' => 'string', 'value' => $clip_map[ $clip ] ];
		}

		return empty( $value ) ? null : [ '$$type' => 'background', 'value' => $value ];
	}

	public function make_atomic_background_shorthand_value( string $value, array $variable_ids ): ?array {
		$layers = $this->split_css_top_level( $value, ',' );
		$gradients = [];

		if ( empty( $layers ) ) {
			return null;
		}

		foreach ( $layers as $layer ) {
			$gradient = $this->make_atomic_gradient_overlay( $layer, $variable_ids );
			if ( null === $gradient ) {
				return null;
			}
			$gradients[] = $gradient;
		}

		return empty( $gradients ) ? null : [
			'background-overlay' => [
				'$$type' => 'background-overlay',
				'value'  => $gradients,
			],
		];
	}

	public function make_atomic_gradient_overlay( string $value, array $variable_ids ): ?array {
		$functions = $this->parse_css_functions( $value );
		if ( 1 !== count( $functions ) || ! in_array( strtolower( $functions[0]['name'] ), [ 'linear-gradient', 'radial-gradient' ], true ) ) {
			return null;
		}

		$type = str_starts_with( strtolower( $functions[0]['name'] ), 'linear' ) ? 'linear' : 'radial';
		$segments = $this->split_css_top_level( $functions[0]['args'], ',' );
		$gradient = [ 'type' => [ '$$type' => 'string', 'value' => $type ] ];

		if ( 'linear' === $type && ! empty( $segments ) && preg_match( '/^(-?(?:\d+|\d*\.\d+))deg$/i', trim( $segments[0] ), $angle ) ) {
			$gradient['angle'] = [ '$$type' => 'number', 'value' => (float) $angle[1] ];
			array_shift( $segments );
		} elseif ( 'linear' === $type && ! empty( $segments ) && preg_match( '/^to\s+(.+)$/i', trim( $segments[0] ), $direction ) ) {
			$angle = $this->angle_from_linear_gradient_direction( strtolower( trim( $direction[1] ) ) );
			if ( null === $angle ) {
				return null;
			}
			$gradient['angle'] = [ '$$type' => 'number', 'value' => $angle ];
			array_shift( $segments );
		} elseif ( 'radial' === $type && ! empty( $segments ) && preg_match( '/\bat\s+(.+)$/i', $segments[0], $position ) ) {
			$gradient['positions'] = [ '$$type' => 'string', 'value' => strtolower( trim( $position[1] ) ) ];
			array_shift( $segments );
		}

		$stops = [];
		foreach ( $segments as $index => $segment ) {
			$tokens = $this->split_css_value_tokens( $segment );
			$stop_color = $tokens[0] ?? '';
			if ( ! $this->is_safe_atomic_color_value( $stop_color ) ) {
				return null;
			}
			$offset = isset( $tokens[1] ) && str_ends_with( $tokens[1], '%' ) ? (float) rtrim( $tokens[1], '%' ) : ( count( $segments ) > 1 ? ( $index / ( count( $segments ) - 1 ) ) * 100 : 0 );
			$stops[] = [
				'$$type' => 'color-stop',
				'value' => [
					'color' => $this->make_atomic_color_value( $stop_color, $variable_ids ),
					'offset' => [ '$$type' => 'number', 'value' => $offset ],
				],
			];
		}

		if ( count( $stops ) < 2 ) {
			return null;
		}

		$gradient['stops'] = [ '$$type' => 'gradient-color-stop', 'value' => $stops ];

		return [ '$$type' => 'background-gradient-overlay', 'value' => $gradient ];
	}

	public function angle_from_linear_gradient_direction( string $direction ): ?float {
		$directions = [
			'top'          => 0,
			'top right'    => 45,
			'right top'    => 45,
			'right'        => 90,
			'bottom right' => 135,
			'right bottom' => 135,
			'bottom'       => 180,
			'bottom left'  => 225,
			'left bottom'  => 225,
			'left'         => 270,
			'top left'     => 315,
			'left top'     => 315,
		];

		return $directions[ preg_replace( '/\s+/', ' ', trim( $direction ) ) ] ?? null;
	}

	public function make_atomic_transition_prop( string $value ): ?array {
		$items = [];

		foreach ( $this->split_css_top_level( $value, ',' ) as $transition_value ) {
			$tokens = $this->split_css_value_tokens( $transition_value );
			$property = '';
			$duration = '';

			foreach ( $tokens as $token ) {
				if ( '' === $duration && null !== $this->make_atomic_time_value( $token ) ) {
					$duration = $token;
					continue;
				}

				if ( $this->is_css_transition_timing_token( $token ) ) {
					continue;
				}

				if ( '' === $property && $this->is_css_transition_property_token( $token ) ) {
					$property = $token;
				}
			}

			if ( '' === $property ) {
				$property = 'all';
			}

			if ( '' === $duration ) {
				return null;
			}

			$duration_prop = $this->make_atomic_time_value( $duration );
			if ( null === $duration_prop ) {
				return null;
			}

			$label = 'all' === strtolower( $property ) ? 'All properties' : $property;
			$items[] = [
				'$$type' => 'selection-size',
				'value' => [
					'selection' => [
						'$$type' => 'key-value',
						'value' => [
							'key' => [ '$$type' => 'string', 'value' => $label ],
							'value' => [ '$$type' => 'string', 'value' => $property ],
						],
					],
					'size' => $duration_prop,
				],
			];
		}

		return empty( $items ) ? null : [ '$$type' => 'transition', 'value' => $items ];
	}

	public function make_atomic_transition_prop_from_parts( array $parts ): ?array {
		if ( isset( $parts['transition'] ) ) {
			return $this->make_atomic_transition_prop( (string) $parts['transition'] );
		}

		$property = trim( (string) ( $parts['transition-property'] ?? 'all' ) );
		$duration = trim( (string) ( $parts['transition-duration'] ?? '' ) );

		if ( '' === $property || '' === $duration ) {
			return null;
		}

		$properties = $this->split_css_top_level( $property, ',' );
		$durations = $this->split_css_top_level( $duration, ',' );
		$values = [];

		foreach ( $properties as $index => $single_property ) {
			$single_duration = $durations[ $index ] ?? $durations[0] ?? '';
			if ( '' === trim( $single_duration ) ) {
				return null;
			}
			$values[] = trim( $single_property ) . ' ' . trim( $single_duration );
		}

		return $this->make_atomic_transition_prop( implode( ', ', $values ) );
	}

	public function is_css_transition_property_token( string $token ): bool {
		$token = strtolower( trim( $token ) );

		return 'all' === $token || 'none' === $token || preg_match( '/^-?[a-z][a-z0-9-]*$/', $token );
	}

	public function is_css_transition_timing_token( string $token ): bool {
		$token = strtolower( trim( $token ) );

		return in_array( $token, [ 'ease', 'ease-in', 'ease-out', 'ease-in-out', 'linear', 'step-start', 'step-end' ], true )
			|| preg_match( '/^(?:cubic-bezier|steps|linear)\(.+\)$/', $token );
	}

	public function make_atomic_time_value( string $value ): ?array {
		if ( ! preg_match( '/^(-?(?:\d+|\d*\.\d+))(ms|s)$/i', trim( $value ), $matches ) ) {
			return null;
		}

		return [
			'$$type' => 'size',
			'value' => [ 'size' => 0 + $matches[1], 'unit' => strtolower( $matches[2] ) ],
		];
	}

	public function make_atomic_filter_prop( string $value, array $variable_ids ): ?array {
		$functions = $this->parse_css_functions( $value );
		$items = [];

		if ( empty( $functions ) ) {
			return null;
		}

		foreach ( $functions as $function ) {
			$name = strtolower( $function['name'] );
			$argument = trim( $function['args'] );
			$args_prop = null;

			if ( 'blur' === $name ) {
				$args_prop = [ '$$type' => 'blur', 'value' => [ 'size' => $this->make_atomic_size_value( $argument, $variable_ids ) ] ];
			} elseif ( in_array( $name, [ 'brightness', 'contrast', 'saturate' ], true ) ) {
				$args_prop = [ '$$type' => 'intensity', 'value' => [ 'size' => $this->make_atomic_filter_percentage( $argument, 100 ) ] ];
			} elseif ( in_array( $name, [ 'grayscale', 'invert', 'sepia' ], true ) ) {
				$args_prop = [ '$$type' => 'color-tone', 'value' => [ 'size' => $this->make_atomic_filter_percentage( $argument, 0 ) ] ];
			} elseif ( 'hue-rotate' === $name ) {
				$args_prop = [ '$$type' => 'hue-rotate', 'value' => [ 'size' => $this->make_atomic_angle_value( $argument ) ] ];
			} elseif ( 'drop-shadow' === $name ) {
				$args_prop = $this->make_atomic_drop_shadow_filter( $argument, $variable_ids );
			}

			if ( null === $args_prop ) {
				return null;
			}

			$items[] = [
				'$$type' => 'css-filter-func',
				'value' => [
					'func' => [ '$$type' => 'string', 'value' => $name ],
					'args' => $args_prop,
				],
			];
		}

		return [ '$$type' => 'filter', 'value' => $items ];
	}

	public function make_atomic_filter_percentage( string $value, float $default ): array {
		$value = trim( $value );
		$number = $default;

		if ( preg_match( '/^(-?(?:\d+|\d*\.\d+))%$/', $value, $matches ) ) {
			$number = (float) $matches[1];
		} elseif ( is_numeric( $value ) ) {
			$number = (float) $value * 100;
		}

		return [ '$$type' => 'size', 'value' => [ 'size' => $number, 'unit' => '%' ] ];
	}

	public function make_atomic_angle_value( string $value ): array {
		if ( preg_match( '/^(-?(?:\d+|\d*\.\d+))(deg|rad|grad|turn)$/i', trim( $value ), $matches ) ) {
			return [ '$$type' => 'size', 'value' => [ 'size' => 0 + $matches[1], 'unit' => strtolower( $matches[2] ) ] ];
		}

		return [ '$$type' => 'size', 'value' => [ 'size' => $value, 'unit' => 'custom' ] ];
	}

	public function make_atomic_drop_shadow_filter( string $value, array $variable_ids ): ?array {
		$tokens = $this->split_css_value_tokens( $value );
		$color = null;
		$sizes = [];

		foreach ( $tokens as $token ) {
			if ( $this->is_safe_atomic_color_value( $token ) ) {
				$color = $token;
			} else {
				$sizes[] = $token;
			}
		}

		if ( count( $sizes ) < 2 || count( $sizes ) > 3 ) {
			return null;
		}

		return [
			'$$type' => 'drop-shadow',
			'value' => [
				'xAxis' => $this->make_atomic_size_value( $sizes[0], $variable_ids ),
				'yAxis' => $this->make_atomic_size_value( $sizes[1], $variable_ids ),
				'blur' => $this->make_atomic_size_value( $sizes[2] ?? '0', $variable_ids ),
				'color' => $this->make_atomic_color_value( $color ?? 'rgba(0, 0, 0, 1)', $variable_ids ),
			],
		];
	}

	public function make_atomic_size_value( string $value, array $variable_ids ): array {
		/*
		 * A size token is written as `var(--label)` text in a `custom`-unit size, on every site.
		 *
		 * A native `global-size-variable` reference renders only where a transformer is registered for it;
		 * without one it falls through to `Plain_Transformer` and the variable id lands in the stylesheet as
		 * the declaration value -- `max-width:e-gv-1950668`, which the browser discards. `var()` text is
		 * emitted verbatim as `max-width:var(--layout-width-lg)` and resolves against the `:root` block
		 * Elementor already writes for the variable. That keeps the token binding -- edit the variable and
		 * every consumer follows -- renders the same on every site, and stays editable in Elementor's class
		 * editor. See Variable_Binding::VAR_TEXT_TYPES. Colour and font references render natively, so
		 * make_atomic_color_value() binds them natively.
		 */
		if ( 'auto' === strtolower( $value ) ) {
			return [ '$$type' => 'size', 'value' => [ 'size' => null, 'unit' => 'auto' ] ];
		}

		if ( preg_match( '/^(-?(?:\d+|\d*\.\d+))(px|%|em|rem|vw|vh|ch|vmin|vmax|fr)$/i', $value, $matches ) ) {
			return [
				'$$type' => 'size',
				'value'  => [
					'size' => 0 + $matches[1],
					'unit' => strtolower( $matches[2] ),
				],
			];
		}

		if ( '0' === $value ) {
			return [ '$$type' => 'size', 'value' => [ 'size' => 0, 'unit' => 'px' ] ];
		}

		return [ '$$type' => 'size', 'value' => [ 'size' => $value, 'unit' => 'custom' ] ];
	}

	public function make_atomic_color_value( string $value, array $variable_ids ): array {
		return $this->make_atomic_variable_or_plain_value( $value, 'global-color-variable', 'color', $variable_ids );
	}

	public function make_atomic_variable_or_plain_value( string $value, string $variable_type, string $plain_type, array $variable_ids ): array {
		$variable = $this->make_atomic_variable_reference( $value, $variable_type, $variable_ids );

		if ( null !== $variable ) {
			return $variable;
		}

		// The variable is not one Elementor holds. Storing `var(--x, rgba(...))` verbatim would
		// leave a reference nothing can resolve, so the author's own fallback is used instead —
		// which is exactly what a browser would paint.
		$reference = $this->split_css_var_reference( $value );

		if ( null !== $reference && '' !== $reference['fallback'] ) {
			return [ '$$type' => $plain_type, 'value' => $reference['fallback'] ];
		}

		return [ '$$type' => $plain_type, 'value' => $value ];
	}

	public function resolve_atomic_enum_variable_value( string $value, array $variable_ids, array $allowed_values ): string {
		$value = trim( $value );

		if ( ! preg_match( '/^var\(--([a-zA-Z0-9_-]+)\)$/', $value, $matches ) ) {
			return $value;
		}

		$label = sanitize_key( $matches[1] );
		$candidates = [];

		if ( isset( $variable_ids[ $label ] ) && is_array( $variable_ids[ $label ] ) ) {
			$local_value = $variable_ids[ $label ]['local_value'] ?? null;
			if ( is_string( $local_value ) ) {
				$candidates[] = $local_value;
			}

			$item = is_array( $variable_ids[ $label ]['item'] ?? null ) ? $variable_ids[ $label ]['item'] : [];
			foreach ( [ 'value', 'raw_value', 'default' ] as $key ) {
				if ( is_string( $item[ $key ] ?? null ) ) {
					$candidates[] = $item[ $key ];
				}
			}
		}

		foreach ( $candidates as $candidate ) {
			$candidate = strtolower( CSS_Value_Utils::sanitize_css_declaration_value( (string) $candidate ) );

			if ( in_array( $candidate, $allowed_values, true ) ) {
				return $candidate;
			}
		}

		return $value;
	}

	/**
	 * Split a lone var() reference into its name and its fallback.
	 *
	 * The two-argument form is a real part of the shipped design system — every token utility
	 * emits `var(--color-transparent, rgba(0, 0, 0, 0))` so the class still paints when the
	 * variable is absent. A `/^var\(--([a-zA-Z0-9_-]+)\)$/` test rejects it outright, which is
	 * why `.border-transparent` was mapping to raw custom_css instead of a border-color prop.
	 *
	 * The fallback is found by balancing parentheses rather than by regex: it is usually a
	 * function itself (`rgba(...)`, `color-mix(...)`), and `[^)]+` stops inside it.
	 *
	 * Returns null unless the WHOLE value is a single var() reference — `1px solid var(--x)` has
	 * to stay unmapped, because only part of it is the variable.
	 *
	 * @return array{name:string,fallback:string}|null
	 */
	public function split_css_var_reference( string $value ): ?array {
		$value = trim( $value );

		if ( 0 !== stripos( $value, 'var(' ) || ')' !== substr( $value, -1 ) ) {
			return null;
		}

		$depth = 0;
		$comma = -1;
		$length = strlen( $value );

		for ( $i = 3; $i < $length; $i++ ) {
			$character = $value[ $i ];

			if ( '(' === $character ) {
				$depth++;
			} elseif ( ')' === $character ) {
				$depth--;
				if ( 0 === $depth ) {
					// A closing paren before the end means this is not a single reference.
					return $i === $length - 1 ? $this->css_var_parts( $value, $comma, $i ) : null;
				}
			} elseif ( ',' === $character && 1 === $depth && -1 === $comma ) {
				$comma = $i;
			}
		}

		return null;
	}

	private function css_var_parts( string $value, int $comma, int $end ): ?array {
		$name = trim( substr( $value, 4, ( -1 === $comma ? $end : $comma ) - 4 ) );

		if ( 1 !== preg_match( '/^--[a-zA-Z0-9_-]+$/', $name ) ) {
			return null;
		}

		return [
			'name'     => $name,
			'fallback' => -1 === $comma ? '' : trim( substr( $value, $comma + 1, $end - $comma - 1 ) ),
		];
	}

	public function make_atomic_variable_reference( string $value, string $type, array $variable_ids ): ?array {
		$reference = $this->split_css_var_reference( $value );

		if ( null === $reference ) {
			return null;
		}

		$label = sanitize_key( ltrim( $reference['name'], '-' ) );
		$id = $variable_ids[ $label ]['id'] ?? '';

		return is_string( $id ) && '' !== $id ? [ '$$type' => $type, 'value' => $id ] : null;
	}

	public function expand_css_box_values( string $value ): array {
		$values = $this->split_css_value_tokens( $value );

		if ( empty( $values ) || count( $values ) > 4 ) {
			return [];
		}

		switch ( count( $values ) ) {
			case 1:
				return [ 'top' => $values[0], 'right' => $values[0], 'bottom' => $values[0], 'left' => $values[0] ];
			case 2:
				return [ 'top' => $values[0], 'right' => $values[1], 'bottom' => $values[0], 'left' => $values[1] ];
			case 3:
				return [ 'top' => $values[0], 'right' => $values[1], 'bottom' => $values[2], 'left' => $values[1] ];
			case 4:
				return [ 'top' => $values[0], 'right' => $values[1], 'bottom' => $values[2], 'left' => $values[3] ];
		}

		return [];
	}

	public function split_css_value_tokens( string $value ): array {
		$tokens = [];
		$current = '';
		$depth = 0;
		$quote = '';
		$length = strlen( $value );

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
				$depth++;
				$current .= $character;
				continue;
			}

			if ( ')' === $character ) {
				$depth = max( 0, $depth - 1 );
				$current .= $character;
				continue;
			}

			if ( 0 === $depth && ctype_space( $character ) ) {
				if ( '' !== $current ) {
					$tokens[] = $current;
					$current = '';
				}
				continue;
			}

			$current .= $character;
		}

		if ( '' !== $current ) {
			$tokens[] = $current;
		}

		return $tokens;
	}

	public function parse_css_functions( string $value ): array {
		$functions = [];
		$offset = 0;
		$length = strlen( $value );

		while ( $offset < $length ) {
			while ( $offset < $length && ctype_space( $value[ $offset ] ) ) {
				$offset++;
			}

			if ( $offset >= $length || ! preg_match( '/\G([a-zA-Z][a-zA-Z0-9-]*)\s*\(/A', $value, $match, 0, $offset ) ) {
				return [];
			}

			$name = $match[1];
			$open = $offset + strlen( $match[0] ) - 1;
			$cursor = $open + 1;
			$depth = 1;
			$quote = '';

			while ( $cursor < $length && $depth > 0 ) {
				$character = $value[ $cursor ];
				if ( '' !== $quote ) {
					if ( $character === $quote && '\\' !== $value[ $cursor - 1 ] ) {
						$quote = '';
					}
				} elseif ( in_array( $character, [ '"', "'" ], true ) ) {
					$quote = $character;
				} elseif ( '(' === $character ) {
					$depth++;
				} elseif ( ')' === $character ) {
					$depth--;
				}
				$cursor++;
			}

			if ( 0 !== $depth ) {
				return [];
			}

			$functions[] = [
				'name' => $name,
				'args' => substr( $value, $open + 1, $cursor - $open - 2 ),
			];
			$offset = $cursor;
		}

		return $functions;
	}

	public function make_atomic_transform_prop( array $parts, array $variable_ids ): ?array {
		$value = [];
		$functions = [];

		if ( isset( $parts['transform'] ) ) {
			foreach ( $this->parse_css_functions( $parts['transform'] ) as $function ) {
				$name = strtolower( $function['name'] );
				$args = array_map( 'trim', $this->split_css_top_level( $function['args'], ',' ) );
				$function_prop = $this->make_atomic_transform_function( $name, $args, $variable_ids );

				if ( null === $function_prop ) {
					return null;
				}

				if ( 'perspective' === $function_prop['kind'] ) {
					$value['perspective'] = $function_prop['value'];
				} else {
					$functions[] = $function_prop['value'];
				}
			}
		}

		if ( ! empty( $functions ) ) {
			$value['transform-functions'] = [ '$$type' => 'transform-functions', 'value' => $functions ];
		}

		if ( isset( $parts['transform-origin'] ) ) {
			$origin = $this->make_atomic_dimension_object( 'transform-origin', $parts['transform-origin'], [ 'x', 'y', 'z' ], $variable_ids );
			if ( null === $origin ) {
				return null;
			}
			$value['transform-origin'] = $origin;
		}

		if ( isset( $parts['perspective'] ) ) {
			$value['perspective'] = $this->make_atomic_size_value( $parts['perspective'], $variable_ids );
		}

		if ( isset( $parts['perspective-origin'] ) ) {
			$origin = $this->make_atomic_dimension_object( 'perspective-origin', $parts['perspective-origin'], [ 'x', 'y' ], $variable_ids );
			if ( null === $origin ) {
				return null;
			}
			$value['perspective-origin'] = $origin;
		}

		return empty( $value ) ? null : [ '$$type' => 'transform', 'value' => $value ];
	}

	public function make_atomic_transform_function( string $name, array $args, array $variable_ids ): ?array {
		$values = [];
		$type = '';

		if ( in_array( $name, [ 'translate', 'translatex', 'translatey', 'translatez', 'translate3d' ], true ) ) {
			$type = 'transform-move';
			$axes = 'translatex' === $name ? [ 'x' ] : ( 'translatey' === $name ? [ 'y' ] : ( 'translatez' === $name ? [ 'z' ] : [ 'x', 'y', 'z' ] ) );
			if ( 'translate' === $name && count( $args ) < 3 ) {
				$axes = [ 'x', 'y' ];
			}
			foreach ( $axes as $index => $axis ) {
				if ( isset( $args[ $index ] ) ) {
					$values[ $axis ] = $this->make_atomic_size_value( $args[ $index ], $variable_ids );
				}
			}
		} elseif ( in_array( $name, [ 'scale', 'scalex', 'scaley', 'scalez', 'scale3d' ], true ) ) {
			$type = 'transform-scale';
			$axes = 'scalex' === $name ? [ 'x' ] : ( 'scaley' === $name ? [ 'y' ] : ( 'scalez' === $name ? [ 'z' ] : [ 'x', 'y', 'z' ] ) );
			if ( 'scale' === $name && count( $args ) < 3 ) {
				$axes = [ 'x', 'y' ];
			}
			foreach ( $axes as $index => $axis ) {
				$argument = $args[ $index ] ?? ( 'scale' === $name ? $args[0] ?? null : null );
				if ( null !== $argument && is_numeric( $argument ) ) {
					$values[ $axis ] = [ '$$type' => 'number', 'value' => (float) $argument ];
				}
			}
		} elseif ( in_array( $name, [ 'rotate', 'rotatex', 'rotatey', 'rotatez' ], true ) && 1 === count( $args ) ) {
			$type = 'transform-rotate';
			$axis = 'rotatex' === $name ? 'x' : ( 'rotatey' === $name ? 'y' : 'z' );
			$values[ $axis ] = $this->make_atomic_angle_value( $args[0] );
		} elseif ( in_array( $name, [ 'skew', 'skewx', 'skewy' ], true ) ) {
			$type = 'transform-skew';
			$axes = 'skewx' === $name ? [ 'x' ] : ( 'skewy' === $name ? [ 'y' ] : [ 'x', 'y' ] );
			foreach ( $axes as $index => $axis ) {
				if ( isset( $args[ $index ] ) ) {
					$values[ $axis ] = $this->make_atomic_angle_value( $args[ $index ] );
				}
			}
		} elseif ( 'perspective' === $name && 1 === count( $args ) ) {
			return [ 'kind' => 'perspective', 'value' => $this->make_atomic_size_value( $args[0], $variable_ids ) ];
		}

		if ( '' === $type || empty( $values ) ) {
			return null;
		}

		return [ 'kind' => 'function', 'value' => [ '$$type' => $type, 'value' => $values ] ];
	}

	public function make_atomic_dimension_object( string $type, string $value, array $dimensions, array $variable_ids ): ?array {
		$tokens = $this->split_css_value_tokens( $value );
		if ( empty( $tokens ) || count( $tokens ) > count( $dimensions ) ) {
			return null;
		}

		$mapped = [];
		foreach ( $tokens as $index => $token ) {
			$mapped[ $dimensions[ $index ] ] = $this->make_atomic_size_value( $token, $variable_ids );
		}

		return [ '$$type' => $type, 'value' => $mapped ];
	}

	public function make_atomic_line_shorthand_props( string $property, string $value, array $variable_ids ): array {
		$tokens = $this->split_css_value_tokens( $value );

		if ( 3 !== count( $tokens ) ) {
			return [];
		}

		$styles = [ 'none', 'hidden', 'dotted', 'dashed', 'solid', 'double', 'groove', 'ridge', 'inset', 'outset' ];
		$style_index = null;

		foreach ( $tokens as $index => $token ) {
			if ( in_array( strtolower( $token ), $styles, true ) ) {
				$style_index = $index;
				break;
			}
		}

		if ( null === $style_index ) {
			return [];
		}

		$style = strtolower( $tokens[ $style_index ] );
		unset( $tokens[ $style_index ] );
		$tokens = array_values( $tokens );
		$width = $tokens[0];
		$color = $tokens[1];

		if ( ! $this->is_safe_atomic_color_value( $color ) ) {
			return [];
		}

		return [
			$property . '-width' => $this->make_atomic_size_value( $width, $variable_ids ),
			$property . '-style' => [ '$$type' => 'string', 'value' => $style ],
			$property . '-color' => $this->make_atomic_color_value( $color, $variable_ids ),
		];
	}

	public function make_atomic_spacing_prop( array $sides, array $variable_ids ): ?array {
		$side_map = [
			'top' => 'block-start',
			'right' => 'inline-end',
			'bottom' => 'block-end',
			'left' => 'inline-start',
			'block-start' => 'block-start',
			'inline-end' => 'inline-end',
			'block-end' => 'block-end',
			'inline-start' => 'inline-start',
		];
		$complete = [];

		foreach ( $sides as $side => $side_value ) {
			if ( null === $side_value || ! isset( $side_map[ $side ] ) ) {
				continue;
			}

			$complete[ $side_map[ $side ] ] = (string) $side_value;
		}

		if ( empty( $complete ) ) {
			return null;
		}

		$all_sides = [ 'block-start', 'inline-end', 'block-end', 'inline-start' ];
		$unique = array_unique( $complete );

		if ( 4 === count( array_intersect( $all_sides, array_keys( $complete ) ) ) && 1 === count( $unique ) ) {
			return $this->make_atomic_size_value( (string) reset( $unique ), $variable_ids );
		}

		$value = [];

		foreach ( $all_sides as $side ) {
			if ( array_key_exists( $side, $complete ) ) {
				$value[ $side ] = $this->make_atomic_size_value( (string) $complete[ $side ], $variable_ids );
			}
		}

		return empty( $value ) ? null : [ '$$type' => 'dimensions', 'value' => $value ];
	}

	/*
	 * Per-side border longhands, folded into the two props Elementor can actually store.
	 *
	 * Elementor's Style_Schema holds `border-width`, `border-style` and `border-color` and NOTHING
	 * per side — there is no `border-bottom-width` key. Global_Classes_Parser nevertheless VALIDATES
	 * the longhand, so it used to be accepted and then silently dropped on write. That left twelve
	 * shipped utilities (.border-top/right/bottom/left/x/y and their -none variants) stored with no
	 * props and no custom_css at all: empty classes that rendered nothing through Elementor and only
	 * appeared to work because the plugin's own classes.css was also on the page.
	 *
	 * Per-side WIDTH maps cleanly onto the `border-width-v2` shape, which takes logical sides.
	 * Per-side STYLE has nowhere to go — `border-style` is a single string for all four sides. It is
	 * still lossless for these classes because each one uses a single style keyword throughout, but
	 * it is only SAFE when the widths are also written: `border-style: solid` with three unset widths
	 * renders as `medium` (3px) on those sides, inventing borders the CSS never had. So every side is
	 * emitted explicitly, undeclared ones pinned to 0, and style is dropped unless a width came with
	 * it.
	 *
	 * Trade-off, deliberate: `border-width` is ONE prop holding all four sides, so combining two of
	 * these classes on one element no longer unions their borders the way raw CSS would — the class
	 * that wins the cascade zeroes the other's side. Elementor's schema has no per-side style, so no
	 * mapping avoids that while still being editable in the Border panel.
	 */
	private function border_side_map(): array {
		return [
			'border-top-width' => [ 'facet' => 'width', 'side' => 'block-start' ],
			'border-right-width' => [ 'facet' => 'width', 'side' => 'inline-end' ],
			'border-bottom-width' => [ 'facet' => 'width', 'side' => 'block-end' ],
			'border-left-width' => [ 'facet' => 'width', 'side' => 'inline-start' ],
			'border-block-start-width' => [ 'facet' => 'width', 'side' => 'block-start' ],
			'border-inline-end-width' => [ 'facet' => 'width', 'side' => 'inline-end' ],
			'border-block-end-width' => [ 'facet' => 'width', 'side' => 'block-end' ],
			'border-inline-start-width' => [ 'facet' => 'width', 'side' => 'inline-start' ],
			'border-top-style' => [ 'facet' => 'style', 'side' => 'block-start' ],
			'border-right-style' => [ 'facet' => 'style', 'side' => 'inline-end' ],
			'border-bottom-style' => [ 'facet' => 'style', 'side' => 'block-end' ],
			'border-left-style' => [ 'facet' => 'style', 'side' => 'inline-start' ],
			'border-block-start-style' => [ 'facet' => 'style', 'side' => 'block-start' ],
			'border-inline-end-style' => [ 'facet' => 'style', 'side' => 'inline-end' ],
			'border-block-end-style' => [ 'facet' => 'style', 'side' => 'block-end' ],
			'border-inline-start-style' => [ 'facet' => 'style', 'side' => 'inline-start' ],
		];
	}

	public function border_side_from_property( string $property ): ?array {
		return $this->border_side_map()[ $property ] ?? null;
	}

	public function border_longhand_properties(): array {
		return array_keys( $this->border_side_map() );
	}

	public function make_atomic_border_side_props( array $border_sides, array $variable_ids ): array {
		$widths = $border_sides['width'] ?? [];
		$styles = $border_sides['style'] ?? [];

		if ( empty( $widths ) ) {
			return [];
		}

		$all_sides = [ 'block-start', 'inline-end', 'block-end', 'inline-start' ];
		$value = [];

		foreach ( $all_sides as $side ) {
			$value[ $side ] = array_key_exists( $side, $widths )
				? $this->make_atomic_size_value( (string) $widths[ $side ], $variable_ids )
				: [ '$$type' => 'size', 'value' => [ 'size' => 0, 'unit' => 'px' ] ];
		}

		$props = [ 'border-width' => [ '$$type' => 'border-width-v2', 'value' => $value ] ];
		$declared_styles = array_unique( array_map( 'strtolower', array_map( 'strval', $styles ) ) );

		if ( 1 === count( $declared_styles ) ) {
			$props['border-style'] = [ '$$type' => 'string', 'value' => reset( $declared_styles ) ];
		}

		return $props;
	}

	public function spacing_side_from_property( string $property ): ?array {
		$side_map = [
			'padding-top' => [ 'property' => 'padding', 'side' => 'top' ],
			'padding-right' => [ 'property' => 'padding', 'side' => 'right' ],
			'padding-bottom' => [ 'property' => 'padding', 'side' => 'bottom' ],
			'padding-left' => [ 'property' => 'padding', 'side' => 'left' ],
			'padding-block-start' => [ 'property' => 'padding', 'side' => 'block-start' ],
			'padding-inline-end' => [ 'property' => 'padding', 'side' => 'inline-end' ],
			'padding-block-end' => [ 'property' => 'padding', 'side' => 'block-end' ],
			'padding-inline-start' => [ 'property' => 'padding', 'side' => 'inline-start' ],
			'margin-top' => [ 'property' => 'margin', 'side' => 'top' ],
			'margin-right' => [ 'property' => 'margin', 'side' => 'right' ],
			'margin-bottom' => [ 'property' => 'margin', 'side' => 'bottom' ],
			'margin-left' => [ 'property' => 'margin', 'side' => 'left' ],
			'margin-block-start' => [ 'property' => 'margin', 'side' => 'block-start' ],
			'margin-inline-end' => [ 'property' => 'margin', 'side' => 'inline-end' ],
			'margin-block-end' => [ 'property' => 'margin', 'side' => 'block-end' ],
			'margin-inline-start' => [ 'property' => 'margin', 'side' => 'inline-start' ],
		];

		return $side_map[ $property ] ?? null;
	}

	public function spacing_longhand_properties( string $property ): array {
		if ( ! in_array( $property, [ 'padding', 'margin' ], true ) ) {
			return [];
		}

		return [
			$property . '-top',
			$property . '-right',
			$property . '-bottom',
			$property . '-left',
			$property . '-block-start',
			$property . '-inline-end',
			$property . '-block-end',
			$property . '-inline-start',
		];
	}

	/**
	 * Property names the installed Elementor can actually STORE as atomic props.
	 *
	 * Read from Elementor's own Style_Schema rather than hardcoded, so this tracks the
	 * installed version instead of drifting from it. Returns null when the schema cannot be
	 * read at all, in which case callers must fall back to previous behaviour rather than
	 * guessing a list.
	 *
	 * @return array<string,true>|null
	 */
	private function schema_property_names(): ?array {
		static $names = false;

		if ( false !== $names ) {
			return $names;
		}

		$names = null;
		$schema_class = '\\Elementor\\Modules\\AtomicWidgets\\Styles\\Style_Schema';

		if ( ! class_exists( $schema_class ) || ! method_exists( $schema_class, 'get' ) ) {
			return $names;
		}

		try {
			$schema = $schema_class::get();
		} catch ( \Throwable $error ) {
			return $names;
		}

		if ( is_array( $schema ) && ! empty( $schema ) ) {
			$names = array_fill_keys( array_keys( $schema ), true );
		}

		return $names;
	}

	public function is_valid_atomic_prop( string $property, array $value ): bool {
		// Elementor's Global_Classes_Parser does not check prop names against its storage schema
		// at all — it accepts any name. Such a prop is silently stripped on write, leaving a class
		// with one empty variant: import_classes() reports imported=N, failed=0, and the class
		// renders nothing. Twelve border utilities on a test install were in exactly that
		// state, and writing them again could never fix it.
		//
		// Those twelve are no longer an example of this: per-side border widths and styles are now
		// folded into the `border-width` / `border-style` props the schema does hold (see
		// make_atomic_border_side_props). `border-top-color` is the remaining shape — per-side
		// colour has no schema home, so it still routes to custom_css.
		//
		// Rejecting such a property as a prop leaves it in `unmapped`, which is emitted as
		// `custom_css` — raw CSS Elementor stores verbatim. Nothing is lost, and the class stops
		// being silently emptied.
		//
		// This is the one chokepoint every accept path already routes through: simple
		// declarations, shorthands, spacing, flex, background and transition.
		$schema_properties = $this->schema_property_names();

		if ( null !== $schema_properties && ! isset( $schema_properties[ $property ] ) ) {
			return false;
		}

		$id = 'v4studio-prop-test';
		$item = [
			'id'       => $id,
			'type'     => 'class',
			'label'    => $id,
			'variants' => [
				[
					'meta'  => [ 'breakpoint' => 'desktop', 'state' => null ],
					'props' => [ $property => $value ],
				],
			],
		];

		return (bool) call_user_func( $this->class_item_validator, $id, $item );
	}

	public function is_safe_atomic_color_value( string $value ): bool {
		$value = trim( $value );
		$reference = $this->split_css_var_reference( $value );

		if ( null !== $reference ) {
			// A bare reference is safe on its own; a fallback has to be a safe colour in its own
			// right, since it is what gets stored when Elementor does not hold the variable.
			return '' === $reference['fallback'] || $this->is_safe_atomic_color_value( $reference['fallback'] );
		}

		return 1 === preg_match( '/^(#(?:[0-9a-fA-F]{3}){1,2}|(?:rgba?|hsla?|color-mix)\(.+\)|[a-zA-Z]+)$/', $value );
	}
}
