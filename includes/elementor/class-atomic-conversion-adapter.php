<?php
/**
 * Capability-checked bridge to Elementor's own CSS converter.
 *
 * WHY THIS EXISTS
 *
 * V4 has carried a 1,700-line hand-maintained mapper whose supported-property lists must be
 * kept in step with Elementor by hand. That is how `white-space` ended up unmapped: the list
 * simply did not have it. Elementor 4.2.3 ships its own converter
 * (`Modules\AtomicWidgets\CssConverter\Css_Converter`) with a public
 * `convert( string $css ): array` returning `{ props, customCss, rejected }`, which is by
 * definition Elementor's current view of what it supports and cannot drift from it.
 *
 * WHY NOT SIMPLY REPLACE THE MAPPER
 *
 * Measured over the 1,214 declarations in the shipped defaults, neither is a superset:
 *
 *   V4 mapper maps natively        894
 *   Elementor converter maps        896
 *   only V4 maps                    37   (filter 14, box-shadow 7, opacity 4, sizes ...)
 *   only Elementor maps             39   (font-family 37, opacity 1, column-gap 1)
 *
 * Swapping wholesale would trade one set of gaps for another and silently push ~37
 * declarations into custom_css that are native today. So Elementor runs FIRST and is
 * authoritative, and the V4 mapper is consulted only for what Elementor left over. The result
 * is the union, which is strictly better than either alone.
 *
 * NOTHING IS SILENTLY DISCARDED. Whatever neither engine maps is returned in `unmapped`, which
 * the caller routes to Elementor-owned `custom_css`. The one deliberate exception is a value
 * the sanitiser rejects as malformed — the V4 mapper drops those on purpose, and the adapter
 * does not resurrect them, because pushing `color: '}{;'` into custom_css would be a bug and
 * not a rescue.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Atomic_Conversion_Adapter {

	/**
	 * The V4 mapper, used as the fallback for whatever Elementor leaves over.
	 *
	 * @var Atomic_Property_Mapper
	 */
	private $mapper;

	/**
	 * @var object|null|false false = resolved and unavailable, null = not yet resolved.
	 */
	private $converter = null;

	public function __construct( Atomic_Property_Mapper $mapper ) {
		$this->mapper = $mapper;
	}

	/**
	 * Map declarations to Atomic props, preferring Elementor's own conversion.
	 *
	 * The return shape is deliberately IDENTICAL to Atomic_Property_Mapper's -- `props` and
	 * `unmapped`, nothing else. This is a drop-in, and callers compare the whole array.
	 *
	 * @param array<string,string> $declarations property => value.
	 * @param array                $variable_ids Elementor variable ids by label.
	 * @return array{props:array,unmapped:array}
	 */
	/**
	 * Return declarations the converter claimed but did not represent.
	 *
	 * The expected key for a declaration comes from the V4 mapper, asked one declaration at a
	 * time: Elementor does not always store a declaration under its own property name -- a
	 * background-color lands inside `background` -- so the property name alone cannot answer
	 * whether it survived. A declaration whose expected keys are ALL absent from what the
	 * converter returned was not represented, whatever the report said.
	 *
	 * When the V4 mapper cannot map it either, the declaration still belongs in the leftovers:
	 * there it is reported unmapped and preserved as custom CSS, instead of vanishing.
	 *
	 * @param array<string,string> $declarations Everything that was offered.
	 * @param array<string,string> $leftover     What the converter left behind.
	 * @param array<string,mixed>  $props        What the converter actually returned.
	 * @return array<string,string>
	 */
	private function reclaim_unrepresented_declarations( array $declarations, array $leftover, array $props, array $variable_ids ): array {
		foreach ( $declarations as $property => $value ) {
			if ( array_key_exists( $property, $leftover ) ) {
				continue; // never claimed; already owed to the mapper
			}

			/*
			 * THROUGH prop_keys_for(), NOT AN INLINE COPY OF IT.
			 *
			 * This asked the mapper directly and treated "the mapper has no rule" as "nothing
			 * represents it", which is only true when Elementor stored the declaration under its
			 * own name. It folds background-image into `background`, so a gradient was reclaimed
			 * here and preserved as custom CSS beside the native prop that already held it --
			 * every gradient emitted twice. prop_keys_for() knows about that folding; this copy
			 * did not, and a fix applied there did not reach this loop.
			 *
			 * prop_keys_for() never returns an empty list: it falls back to the folded key when it
			 * knows one and to the property name otherwise, which is what the removed branch below
			 * did by hand. An unmappable declaration with no matching prop is still reclaimed, so
			 * it survives as custom CSS rather than vanishing.
			 */
			$keys = $this->prop_keys_for( (string) $property, (string) $value, $variable_ids );

			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $props ) ) {
					continue 2; // represented
				}
			}

			$leftover[ $property ] = $value;
		}

		return $leftover;
	}

	public function map_declarations_to_atomic_props( array $declarations, array $variable_ids = [] ): array {
		// Composition slots are element-local custom properties, not Elementor global
		// variables. Its filter converter resolves their fallbacks into copied literals.
		// Preserve the complete expression so combined modifiers remain live.
		if ( isset( $declarations['filter'] ) && preg_match( '/var\(\s*--(?:v4|v4studio)-filter-/', $declarations['filter'] ) ) {
			$filter = $declarations['filter'];
			unset( $declarations['filter'] );
			$result = $this->map_declarations_to_atomic_props( $declarations, $variable_ids );
			unset( $result['props']['filter'] );
			$result['unmapped']['filter'] = $filter;
			return $result;
		}
		// Elementor 4.3 accepts a transform:none prop, then drops it from storage.
		// Preserve the reset and its transform siblings together as class CSS instead.
		if ( 'none' === strtolower( trim( (string) ( $declarations['transform'] ?? '' ) ) ) ) {
			$family = array_intersect_key( $declarations, array_flip( [ 'transform', 'transform-origin', 'perspective', 'perspective-origin' ] ) );
			$result = $this->map_declarations_to_atomic_props( array_diff_key( $declarations, $family ), $variable_ids );
			unset( $result['props']['transform'] );
			$result['unmapped'] = array_merge( $result['unmapped'], $family );
			return $result;
		}
		$converter = $this->converter();

		if ( false === $converter ) {
			// Legacy path: Elementor lacks the converter, so the V4 mapper is all there is.
			$result  = $this->mapper->map_declarations_to_atomic_props( $declarations, $variable_ids );
			$legacy_gradients = $this->enforce_safe_gradients( $declarations, (array) ( $result['props'] ?? [] ) );
			// Same order as the converter path, and for the same reason: the overlay guard is the
			// last resort, so a declaration the rebind fixed is never also banked as custom CSS.
			$guarded          = $this->enforce_variable_bindings( $declarations, $legacy_gradients['props'], $variable_ids );
			$legacy_overlays  = $this->enforce_bound_gradient_overlays( $declarations, $guarded['props'], $variable_ids );
			$legacy_transitions = $this->enforce_faithful_transitions( $declarations, $legacy_overlays['props'] );

			return [
				'props'    => $legacy_transitions['props'],
				'unmapped' => array_merge(
					(array) ( $result['unmapped'] ?? [] ),
					$guarded['unmapped'],
					$legacy_gradients['unmapped'],
					$legacy_overlays['unmapped'],
					$legacy_transitions['unmapped']
				),
			];
		}

		$elementor_props = [];
		$leftover        = $declarations;

		try {
			$converted = $converter->convert( $this->declarations_to_css( $declarations ) );

			if ( is_array( $converted ) && ! empty( $converted['props'] ) && is_array( $converted['props'] ) ) {
				$elementor_props = $converted['props'];
				$leftover        = $this->subtract_converted( $declarations, $converted );
			}
		} catch ( \Throwable $e ) {
			// A converter failure must never lose a declaration: fall back to the whole input.
			$elementor_props = [];
			$leftover        = $declarations;
		}

		/*
		 * EXPLICIT COVERAGE, not a family heuristic.
		 *
		 * An earlier version asked "does some prop starting with `border` exist?" to decide
		 * whether `border-top-style` had been represented. That is far too permissive: one
		 * `font-size` prop would vouch for `font-variant`, `font-stretch` and everything else in
		 * the family, and any declaration it wrongly vouched for would silently never reach
		 * custom_css.
		 *
		 * Coverage now comes from the converter's OWN report. `customCss` and `rejected` name
		 * exactly what it could not place, so those declarations are still owed to the V4 mapper
		 * and everything else it genuinely consumed. Nothing is inferred from prop names.
		 *
		 * The read-back verifier is the empirical backstop: it decodes the stored custom_css and
		 * compares stored prop values, so a declaration that was claimed but not actually stored
		 * is caught against real Elementor rather than guessed at here.
		 */
		/*
		 * A CLAIM IS NOT A PROP.
		 *
		 * subtract_converted() believes the converter's own report of what it consumed. Elementor
		 * reports consuming `background-color` alongside a `background-image` it cannot represent,
		 * and then returns NO background prop at all -- so the colour was subtracted from the
		 * leftovers, never offered to the V4 mapper, and disappeared. `.form-select` lost its fill
		 * that way while `.form-input` beside it kept one, and the only thing that noticed was the
		 * retirement gate refusing to stamp.
		 *
		 * Consumption is therefore corroborated: a declaration the converter claimed must be
		 * represented by at least one prop it actually returned. Anything else goes back to the
		 * leftovers, where the V4 mapper either maps it or reports it unmapped and it is preserved
		 * as custom CSS. Either outcome keeps the declaration; silence does not.
		 */
		$leftover = $this->reclaim_unrepresented_declarations( $declarations, $leftover, $elementor_props, $variable_ids );

		$fallback = $this->mapper->map_declarations_to_atomic_props( $leftover, $variable_ids );

		/*
		 * Elementor wins on conflict. It is the engine that will compile the result, so where
		 * the two disagree its own representation is the one that round-trips.
		 */
		$props = array_merge( (array) ( $fallback['props'] ?? [] ), $elementor_props );

		$safe_gradients = $this->enforce_safe_gradients( $declarations, $props );
		$props          = $safe_gradients['props'];

		$guarded = $this->enforce_variable_bindings( $declarations, $props, $variable_ids );

		/*
		 * LAST, because it is the LAST RESORT -- and running it earlier produced a duplicate.
		 *
		 * enforce_variable_bindings() can often REBIND a flattened prop from the V4 mapper, which
		 * is strictly the better outcome: the class keeps a native prop and the editor keeps its
		 * controls. This guard gives up on the prop instead and preserves the declaration as custom
		 * CSS, so it must only see what the rebind could not fix.
		 *
		 * Ordered the other way round, the gradient-text recipe came out as both. Measured:
		 *
		 *   after bound_overlays     bg.value=clip                     unmapped=background
		 *   after variable_bindings  bg.value=background-overlay+clip  unmapped=            (rebound)
		 *
		 * This guard had already banked `background` as custom CSS, the rebind then restored a
		 * correct native overlay, and nothing withdrew the custom copy -- .text-gradient carried
		 * the gradient twice. Withdrawing it afterwards would work, but ordering makes the
		 * situation unreachable rather than repaired.
		 *
		 * The caret case is unaffected: there the composite prop's bound COLOUR leaf makes
		 * classify() report the whole prop as bound, so enforce_variable_bindings() does nothing
		 * and this guard still fires on the flattened overlay beside it.
		 */
		$bound_overlays = $this->enforce_bound_gradient_overlays( $declarations, $guarded['props'], $variable_ids );

		/* After everything that can still change the props, so it judges the transition that will be stored. */
		$transitions = $this->enforce_faithful_transitions( $declarations, $bound_overlays['props'] );

		/*
		 * Gradient preservation wins over anything else that claimed the same property: the
		 * native prop has already been removed, so exactly one representation survives.
		 */
		return [
			// The transition guard runs last, so ITS props are the final word.
			'props'    => $transitions['props'],
			'unmapped' => array_merge(
				(array) ( $fallback['unmapped'] ?? [] ),
				$guarded['unmapped'],
				$safe_gradients['unmapped'],
				$bound_overlays['unmapped'],
				$transitions['unmapped']
			),
		];
	}


	/**
	 * Transition properties Elementor core renders from its native `transition` prop, whatever
	 * else is installed. Its Transition_Transformer emits only `<property> <duration>` for a
	 * property in the `elementor/atomic-widgets/styles/transitions/allowed-properties` list, which
	 * core seeds with `all`. Other plugins may extend the list, so a property-specific transition
	 * stored natively would stop rendering when such a plugin is inactive. The unfiltered core list is
	 * the one whose output is stable.
	 */
	private const CORE_TRANSITION_PROPERTIES = [ 'all' ];

	/**
	 * Keep a transition native only when Elementor's generated CSS reproduces it; otherwise
	 * preserve the entered declarations as custom CSS.
	 *
	 * Elementor's native transition has no timing function and no delay, and core renders only
	 * `all`. So `transition: all 0.3s ease` is safe (`ease` is the CSS default, and a zero delay is
	 * no delay), but `color 0.2s ease`, `transform 200ms cubic-bezier(...)`, `all 0.3s linear` or a
	 * delay were stored natively and then rendered as nothing, or as a different transition. In
	 * that case the native prop is REMOVED and every transition declaration the author wrote goes
	 * to custom_css, so exactly one representation survives.
	 *
	 * @param array<string,string> $declarations
	 * @param array<string,mixed>  $props
	 * @return array{props:array<string,mixed>,unmapped:array<string,string>}
	 */
	private function enforce_faithful_transitions( array $declarations, array $props ): array {
		$names   = [ 'transition', 'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay', 'transition-behavior' ];
		$entered = [];

		foreach ( $declarations as $property => $value ) {
			if ( in_array( strtolower( (string) $property ), $names, true ) ) {
				$entered[ $property ] = (string) $value;
			}
		}

		if ( empty( $entered ) || ! array_key_exists( 'transition', $props ) ) {
			// Nothing native was stored for it, so it is already owed to custom_css.
			return [ 'props' => $props, 'unmapped' => [] ];
		}

		$wanted   = $this->entered_transition_items( $entered );
		$rendered = $this->rendered_transition_items( $props['transition'] );

		if ( null !== $wanted && null !== $rendered && $wanted === $rendered ) {
			return [ 'props' => $props, 'unmapped' => [] ];
		}

		unset( $props['transition'] );

		return [ 'props' => $props, 'unmapped' => $entered ];
	}

	/**
	 * The entered transition as a list of `<property> <duration-in-ms>` strings, or null when it
	 * says anything Elementor's native value cannot: a timing function other than `ease`, a
	 * non-zero delay, `transition-behavior`, `var()`, or ANY longhand.
	 *
	 * Longhands are never native. Elementor renders the native value as the `transition`
	 * SHORTHAND, which also resets every longhand the author did not write: the shipped
	 * `.duration-fast { transition-duration: 150ms }` came out as `transition: all 150ms`, which
	 * overrides a `transition-property` set by another class on the same element and only
	 * composed with `.ease-*` because that happened to be emitted later.
	 *
	 * @param array<string,string> $entered
	 * @return array<int,string>|null
	 */
	private function entered_transition_items( array $entered ): ?array {
		$entered = array_change_key_case( $entered, CASE_LOWER );

		if ( array_diff( array_keys( $entered ), [ 'transition' ] ) || preg_match( '/var\s*\(/i', implode( ' ', $entered ) ) ) {
			return null;
		}

		$items = [];

		if ( isset( $entered['transition'] ) ) {
			foreach ( $this->split_css_list( $entered['transition'] ) as $item ) {
				$parsed = $this->parse_transition_item( $item );
				if ( null === $parsed ) {
					return null;
				}
				$items[] = $parsed;
			}
		}

		$out = [];
		foreach ( $items as $item ) {
			if ( 'ease' !== $item['timing'] || 0.0 !== (float) $item['delay'] || ! in_array( $item['property'], self::CORE_TRANSITION_PROPERTIES, true ) ) {
				return null;
			}
			$out[] = $item['property'] . ' ' . $this->format_ms( (float) $item['duration'] );
		}

		return empty( $out ) ? null : $out;
	}

	/**
	 * One shorthand item: `[property] [duration] [timing] [delay]`, in any order CSS allows.
	 *
	 * @return array{property:string,duration:float,timing:string,delay:float}|null
	 */
	private function parse_transition_item( string $item ): ?array {
		$parsed = [ 'property' => 'all', 'duration' => 0.0, 'timing' => 'ease', 'delay' => 0.0 ];
		$times  = 0;
		$seen   = [ 'property' => false, 'timing' => false ];

		preg_match_all( '/[a-z-]+\([^)]*\)|[^\s]+/i', trim( $item ), $m );

		foreach ( $m[0] as $token ) {
			$lower = strtolower( $token );
			$ms    = $this->css_time_ms( $lower );

			if ( null !== $ms ) {
				$parsed[ 0 === $times ? 'duration' : 'delay' ] = $ms;
				$times++;
				if ( $times > 2 ) {
					return null;
				}
			} elseif ( preg_match( '/^(ease|ease-in|ease-out|ease-in-out|linear|step-start|step-end)$|^(cubic-bezier|steps|linear)\(/', $lower ) ) {
				if ( $seen['timing'] ) {
					return null;
				}
				$parsed['timing'] = $lower;
				$seen['timing']   = true;
			} elseif ( preg_match( '/^-?[a-z_][a-z0-9_-]*$/', $lower ) && ! $seen['property'] ) {
				$parsed['property'] = $lower;
				$seen['property']   = true;
			} else {
				return null;
			}
		}

		return $parsed;
	}

	/**
	 * What Elementor renders from a native transition prop, in the same form as
	 * entered_transition_items(): one `<property> <duration-in-ms>` per item it emits.
	 *
	 * @return array<int,string>|null
	 */
	private function rendered_transition_items( $prop ): ?array {
		if ( ! is_array( $prop ) || ! is_array( $prop['value'] ?? null ) ) {
			return null;
		}

		$out = [];
		foreach ( $prop['value'] as $item ) {
			$property = $item['value']['selection']['value']['value']['value'] ?? null;
			$size     = $item['value']['size']['value'] ?? null;

			if ( ! is_string( $property ) || ! in_array( $property, self::CORE_TRANSITION_PROPERTIES, true ) || ! is_array( $size ) ) {
				continue; // Elementor core emits nothing for this item
			}

			$ms = $this->css_time_ms( (string) ( $size['size'] ?? '' ) . (string) ( $size['unit'] ?? '' ) );
			if ( null === $ms ) {
				return null;
			}
			$out[] = $property . ' ' . $this->format_ms( $ms );
		}

		return $out;
	}

	/** Split a comma-separated CSS list, ignoring commas inside parentheses. @return array<int,string> */
	private function split_css_list( string $value ): array {
		$parts = [];
		$depth = 0;
		$buf   = '';

		foreach ( str_split( $value ) as $ch ) {
			if ( '(' === $ch ) {
				$depth++;
			} elseif ( ')' === $ch ) {
				$depth--;
			} elseif ( ',' === $ch && 0 === $depth ) {
				$parts[] = trim( $buf );
				$buf     = '';
				continue;
			}
			$buf .= $ch;
		}
		$parts[] = trim( $buf );

		return array_values( array_filter( $parts, static fn( $p ) => '' !== $p ) );
	}

	private function css_time_ms( string $token ): ?float {
		if ( ! preg_match( '/^(-?\d*\.?\d+)(ms|s)$/i', trim( $token ), $m ) ) {
			return null;
		}

		return 'ms' === strtolower( $m[2] ) ? (float) $m[1] : (float) $m[1] * 1000;
	}

	private function format_ms( float $ms ): string {
		return rtrim( rtrim( number_format( $ms, 3, '.', '' ), '0' ), '.' ) . 'ms';
	}

	/**
	 * Refuse to store a gradient Elementor cannot serialise back to valid CSS.
	 *
	 * Elementor's converter drops the offset of any colour stop the author wrote without one,
	 * and its CSS generator then emits the unit regardless — producing
	 * `linear-gradient(135deg, var(--color-primary) %, var(--color-tertiary) %)`. A bare `%`
	 * is invalid, so the whole function is discarded and `background-image` computes to
	 * `none`. With `color: transparent` on the same class (the standard gradient-text recipe)
	 * the text becomes invisible. Measured against Elementor 4.2.3:
	 *
	 *   linear-gradient(135deg, A, B)          -> both offsets ABSENT      (invalid)
	 *   linear-gradient(90deg, red 10%, blue)  -> 10, ABSENT               (invalid)
	 *   linear-gradient(90deg, A, B, C)        -> all ABSENT               (invalid)
	 *   linear-gradient(90deg, red 10px, ...)  -> 10px silently becomes 0  (wrong)
	 *   linear-gradient(135deg, A 0%, B 100%)  -> 0, 100                   (valid)
	 *
	 * Inventing the missing offsets here would mean reimplementing CSS gradient-stop
	 * interpolation — which is well defined but easy to get wrong for mixed explicit/implicit
	 * runs and for non-percentage lengths, and getting it wrong changes what the author sees.
	 * The source declaration is already valid CSS, so it is preserved verbatim in Elementor's
	 * own `custom_css` instead, exactly as the variable-binding guard below does for a
	 * flattened token. `var()` references survive untouched because the original text is what
	 * is stored.
	 *
	 * The native prop is REMOVED when the declaration is preserved, so a class never carries
	 * both a broken native gradient and a correct custom one.
	 *
	 * @param array<string,string> $declarations
	 * @param array<string,mixed>  $props
	 * @return array{props:array<string,mixed>,unmapped:array<string,string>}
	 */
	private function enforce_safe_gradients( array $declarations, array $props ): array {
		$unmapped = [];

		foreach ( $declarations as $property => $value ) {
			$value = (string) $value;

			if ( ! in_array( strtolower( (string) $property ), [ 'background', 'background-image' ], true ) ) {
				continue;
			}

			if ( ! preg_match( '/\b(linear|radial|conic)-gradient\s*\(/i', $value ) ) {
				continue;
			}

			$key = array_key_exists( $property, $props ) ? $property : 'background';

			if ( ! array_key_exists( $key, $props ) ) {
				// Nothing native was stored, so the declaration is already owed to custom_css.
				continue;
			}

			if ( ! $this->gradient_prop_is_unsafe( $props[ $key ], $value ) ) {
				continue;
			}

			unset( $props[ $key ] );
			$unmapped[ $property ] = $value;

			/*
			 * Elementor folds `background-clip`, `background-color` and `background-image`
			 * into the SAME `background` prop. Removing that prop therefore removes them too,
			 * so every sibling declaration the author wrote must travel to custom_css with the
			 * gradient — otherwise the standard gradient-text recipe loses `background-clip:
			 * text` and the class renders a coloured box instead of clipped text.
			 */
			foreach ( [ 'background', 'background-image', 'background-color', 'background-clip' ] as $sibling ) {
				if ( $sibling === $property || ! array_key_exists( $sibling, $declarations ) ) {
					continue;
				}

				$unmapped[ $sibling ] = (string) $declarations[ $sibling ];
				unset( $props[ $sibling ] );
			}
		}

		return [
			'props'    => $props,
			'unmapped' => $unmapped,
		];
	}

	/**
	 * Would this stored gradient prop serialise back to invalid or altered CSS?
	 *
	 * Two independent failure modes, either of which condemns the prop:
	 *
	 *   1. a colour stop with no `offset` — the generator still emits its unit, giving `%`;
	 *   2. a source offset written in any unit other than `%` — Elementor stores a bare
	 *      number and re-emits it as a percentage, so `10px` silently becomes `0`.
	 */
	private function gradient_prop_is_unsafe( $prop, string $source ): bool {
		// 2 — a non-percentage length offset cannot survive Elementor's numeric stop model.
		if ( preg_match( '/[\s,(]\d*\.?\d+(px|r?em|v[wh]|ch|ex|pt|pc|cm|mm|in)\s*[,)]/i', $source ) ) {
			return true;
		}

		$overlays = $prop['value']['background-overlay']['value'] ?? null;

		if ( ! is_array( $overlays ) ) {
			return false;
		}

		foreach ( $overlays as $overlay ) {
			$stops = $overlay['value']['stops']['value'] ?? null;

			if ( ! is_array( $stops ) ) {
				continue;
			}

			foreach ( $stops as $stop ) {
				$stop_value = (array) ( $stop['value'] ?? [] );

				// 1 — an absent offset is the bare-`%` case.
				if ( ! array_key_exists( 'offset', $stop_value ) ) {
					return true;
				}

				$offset = $stop_value['offset']['value'] ?? null;

				if ( ! is_numeric( $offset ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Drop a gradient overlay whose `var()` Elementor resolved away, and keep the rest of the prop.
	 *
	 * Elementor folds `background-color` and `background-image` into ONE composite `background`
	 * prop, and flattens any variable inside the gradient while doing it. Measured on a fresh
	 * install, `.form-select` stored:
	 *
	 *   background.value.color              -> global-color-variable e-gv-a155c3f   (bound, correct)
	 *   background.value.background-overlay -> linear-gradient(..., #61636b, ...)   (FLATTENED)
	 *
	 * while the same declaration ALSO travelled to custom_css with `var(--color-body-dark)`
	 * intact. Both were emitted, custom_css last, so the palette-following copy won and nothing
	 * rendered wrong -- but the class carried a second, frozen caret that would take over the
	 * moment anything changed that order, plus the four defaults Elementor emits alongside it
	 * and custom_css then has to override again (`background-repeat: repeat`,
	 * `background-attachment: scroll`, `background-size: auto auto`, `background-position: 0% 0%`).
	 *
	 * enforce_variable_bindings() is meant to catch exactly this and cannot, for two independent
	 * reasons, both measured rather than assumed:
	 *
	 *   prop_keys_for( 'background-image' ) === [ 'background-image' ]  -- but the prop is stored
	 *   under `background`, so the key is never found and the guard returns before it starts.
	 *
	 *   classify( background, gradient ) === BOUND -- because it judges the WHOLE composite prop,
	 *   and the correctly bound `color` leaf masks the flattened overlay beside it.
	 *
	 * WHY THE OVERLAY LEAF AND NOT THE WHOLE PROP. enforce_safe_gradients() above removes the
	 * entire `background` prop and sends every sibling to custom_css with it. Doing that here
	 * would drag `background-color` out of its Elementor variable binding and store it as raw
	 * text -- trading a shadowed duplicate for a lost binding, which is worse. Removing the one
	 * leaf leaves `background-color: var(--color-background-light)` bound and emits the gradient
	 * once, from custom_css.
	 *
	 * CONSERVATIVE BY CONSTRUCTION. The overlay is dropped only when it retains NO variable
	 * reference at all. A gradient that mixes a bound stop with a literal one keeps its prop:
	 * missing a partial flattening costs a duplicate, while removing a correctly bound overlay
	 * would cost the binding, and those are not the same mistake.
	 *
	 * The declaration is asserted into `unmapped` here rather than assumed to be there. It
	 * reached custom_css through the mapper's own leftovers in the case measured, but that is
	 * the mapper's decision and not this guard's to rely on: writing it is idempotent, and
	 * without it a converter that claimed the declaration would lose the gradient outright.
	 *
	 * @param array<string,string> $declarations
	 * @param array<string,mixed>  $props
	 * @param array<string,mixed>  $variable_ids
	 * @return array{props:array<string,mixed>,unmapped:array<string,string>}
	 */
	private function enforce_bound_gradient_overlays( array $declarations, array $props, array $variable_ids ): array {
		$unmapped = [];

		foreach ( $declarations as $property => $value ) {
			$value = (string) $value;

			if ( ! in_array( strtolower( (string) $property ), [ 'background', 'background-image' ], true ) ) {
				continue;
			}

			if ( ! preg_match( '/\b(linear|radial|conic)-gradient\s*\(/i', $value ) ) {
				continue;
			}

			if ( ! Variable_Binding::declaration_uses_variable( $value ) ) {
				continue;
			}

			/*
			 * Only defend a token Elementor actually holds, for the same reason
			 * enforce_variable_bindings() does: an unregistered token has nothing to bind to,
			 * and the resolved literal is then the better of the two representations.
			 */
			if ( ! $this->any_token_registered( $value, $variable_ids ) ) {
				continue;
			}

			$overlay = $props['background']['value']['background-overlay'] ?? null;

			if ( null === $overlay || $this->overlay_retains_variable( $overlay ) ) {
				continue;
			}

			unset( $props['background']['value']['background-overlay'] );

			// A background prop with nothing left in it renders nothing; drop it rather than
			// store an empty shell.
			if ( empty( $props['background']['value'] ) ) {
				unset( $props['background'] );
			}

			$unmapped[ $property ] = $value;
		}

		return [
			'props'    => $props,
			'unmapped' => $unmapped,
		];
	}

	/**
	 * True when a stored background overlay still references a variable rather than a resolved value.
	 *
	 * Elementor stores a bound colour as a `global-color-variable` prop and an unbound one as a
	 * literal, so the presence of either marker anywhere in the overlay is the whole test. It is
	 * deliberately a search over the serialised structure rather than a walk of it: the overlay
	 * shape is Elementor's, it has changed shape before, and a structural walk that stopped
	 * matching would silently start reporting "no variable" and drop bound overlays.
	 *
	 * @param mixed $overlay
	 */
	private function overlay_retains_variable( $overlay ): bool {
		$encoded = wp_json_encode( $overlay );

		if ( ! is_string( $encoded ) || '' === $encoded ) {
			// Unreadable means unknown, and unknown does not justify a removal.
			return true;
		}

		return (bool) preg_match( '/global-[a-z-]*variable|var\s*\(\s*--/i', $encoded );
	}

	/**
	 * Refuse to store a resolved literal where the source referenced a variable.
	 *
	 * Elementor's converter reports such a declaration as CONSUMED, so it never reaches the
	 * V4 mapper and never reaches custom_css either — the binding is dropped silently and the
	 * stored value merely happens to equal the token's value at import time. `box-shadow:
	 * var(--shadow-xs)` is the case that exposed this: Box_Shadow_Prop_Type is a structured
	 * array of shadows with nowhere to put a whole-value reference, so both the converter and
	 * the V4 mapper flatten it, and the class stopped tracking the token.
	 *
	 * For each declaration that references a custom property, the resulting prop must come out
	 * BOUND (a native `global-*-variable` reference) or RETAINED (the `var()` text still
	 * present, which Elementor emits verbatim and resolves against its own variable output).
	 * Otherwise, in order:
	 *
	 *   1. take V4's mapper result for that declaration when it can produce a real binding;
	 *   2. otherwise drop the flattened prop and hand the ORIGINAL declaration to custom_css.
	 *
	 * The literal is never kept.
	 *
	 * @param array<string,string> $declarations
	 * @param array<string,mixed>  $props
	 * @return array{props:array<string,mixed>,unmapped:array<string,string>}
	 */
	private function enforce_variable_bindings( array $declarations, array $props, array $variable_ids ): array {
		$unmapped = [];

		/*
		 * WHICH DECLARATIONS FEED WHICH PROP KEY.
		 *
		 * Several source declarations can land on ONE stored prop: `.padding-card` writes
		 * padding-top/right/bottom/left, and all four become leaves of a single `padding`
		 * dimensions prop.
		 *
		 * The repair below rebuilds a prop wholesale from the mapper. Rebuilding it from the ONE
		 * declaration being examined discards every other leaf -- `padding-top` alone maps to a
		 * dimensions object holding only `block-start`, so assigning that over the composite
		 * dropped the remaining three sides. The loss then hid itself: the next declaration saw
		 * `var()` text in the replacement, classified RETAINED rather than LITERAL, and no
		 * further repair ran. Exactly one side survived, and it was whichever came first.
		 *
		 * So group first, and remap the whole group in one call. Source order is preserved --
		 * array_intersect_key keeps the order of its first argument -- which is what makes a
		 * later shorthand still win over an earlier side.
		 */
		$declarations_for_key = [];

		foreach ( $declarations as $property => $value ) {
			foreach ( $this->prop_keys_for( (string) $property, (string) $value, $variable_ids ) as $key ) {
				$declarations_for_key[ $key ][ $property ] = true;
			}
		}

		foreach ( $declarations as $property => $value ) {
			$value = (string) $value;

			if ( ! Variable_Binding::declaration_uses_variable( $value ) ) {
				continue;
			}

			/*
			 * Only defend a token Elementor actually holds. When the variable is not
			 * registered there is nothing to bind to, and preserving `var(--not-registered)`
			 * would emit a reference nothing can resolve — worse than the literal, because
			 * the author's own fallback is what a browser paints. That is the established
			 * contract and the guard must not override it.
			 */
			if ( ! $this->any_token_registered( $value, $variable_ids ) ) {
				continue;
			}

			$keys = $this->prop_keys_for( $property, $value, $variable_ids );
			$bad  = [];

			foreach ( $keys as $key ) {
				if ( ! array_key_exists( $key, $props ) ) {
					continue;
				}

				/*
				 * A WRITE decision. Elementor's converter emits native size references; V4 writes sizes
				 * as `var()` text, so a size reference counts as unbound here and is rebound below.
				 * See Variable_Binding::has_native_reference() and VAR_TEXT_TYPES.
				 */
				$state = Variable_Binding::classify( $props[ $key ], $value, null, $property, true );

				if ( Variable_Binding::LITERAL === $state ) {
					$bad[] = $key;
				}
			}

			if ( empty( $bad ) ) {
				continue;
			}

			/*
			 * 1 — can the V4 mapper bind this properly on its own?
			 *
			 * Remapped from every declaration that contributes to the affected keys, not from
			 * this one alone, so a composite prop is rebuilt complete rather than losing the
			 * leaves the other declarations own.
			 */
			$group = [];

			foreach ( $bad as $key ) {
				$group += (array) ( $declarations_for_key[ $key ] ?? [] );
			}

			$group[ $property ] = true;

			$single = $this->mapper->map_declarations_to_atomic_props(
				array_intersect_key( $declarations, $group ),
				$variable_ids
			);
			$mapped = (array) ( $single['props'] ?? [] );
			$fixed  = true;

			foreach ( $bad as $key ) {
				$candidate = $mapped[ $key ] ?? null;

				if ( null === $candidate
					|| Variable_Binding::LITERAL === Variable_Binding::classify( $candidate, $value, null, $property, true ) ) {
					$fixed = false;
					break;
				}
			}

			if ( $fixed ) {
				foreach ( $bad as $key ) {
					$props[ $key ] = $mapped[ $key ];
				}

				continue;
			}

			// 2 — no native binding is possible; preserve the declaration verbatim instead.
			foreach ( $bad as $key ) {
				unset( $props[ $key ] );
			}

			$unmapped[ $property ] = $value;
		}

		return [
			'props'    => $props,
			'unmapped' => $unmapped,
		];
	}


	/**
	 * Does Elementor hold a variable for any token this declaration references?
	 */
	private function any_token_registered( string $value, array $variable_ids ): bool {
		foreach ( Variable_Binding::tokens_in( $value ) as $token ) {
			$label = sanitize_key( ltrim( $token, '-' ) );

			if ( '' !== (string) ( $variable_ids[ $label ]['id'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Where a declaration Elementor stores under a DIFFERENT name actually lands.
	 *
	 * Only consulted when the V4 mapper produces no key of its own, so a property the mapper
	 * understands is never overridden. Measured against Elementor 4.3.0-beta1:
	 *
	 *   background-color -> ["background"]        the mapper answers
	 *   background-clip  -> ["background"]        the mapper answers
	 *   background       -> ["background"]        the mapper answers
	 *   background-image -> ["background-image"]  THE MAPPER CANNOT, and the name is wrong
	 *
	 * background-image is here because it is the one member of its family the V4 mapper has no rule
	 * for, so it fell through to the property name. The transition longhands, below, likewise.
	 *
	 * @var array<string,string>
	 */
	private const FOLDED_PROP_KEYS = [
		'background-image'           => 'background',
		/*
		 * Transition longhands fold into the one `transition` prop too. Alone, the mapper maps only
		 * the duration, so a claimed `transition-property` or `transition-timing-function` was
		 * reclaimed and preserved as custom CSS beside the native prop that already covered it.
		 */
		'transition-property'        => 'transition',
		'transition-duration'        => 'transition',
		'transition-timing-function' => 'transition',
		'transition-delay'           => 'transition',
		'transition-behavior'        => 'transition',
	];

	/**
	 * The folded key for a property, or '' when the property is not folded.
	 *
	 * PUBLIC BECAUSE THE FOLD HAS A SECOND CALLER, and it did not until this was shared.
	 * The write verifier resolves prop keys the same way (see the $resolve_keys closure in
	 * Elementor_Design_System_Service::audit_bindings) and carried its own copy of the mapper
	 * call WITHOUT this table -- so a var()-referencing background-image resolved to the raw
	 * property name, matched no stored prop, and was reported as an absent binding. That failed
	 * the fallback-retirement gate on a fresh install even though the binding was stored
	 * correctly, which kept the fallback stylesheet on every page.
	 *
	 * One table, two callers. A third copy is what caused this.
	 */
	public static function folded_prop_key( string $property ): string {
		return self::FOLDED_PROP_KEYS[ strtolower( $property ) ] ?? '';
	}

	/**
	 * Which stored prop keys a single declaration is responsible for.
	 *
	 * Asking the mapper rather than assuming `property === key` keeps shorthands honest:
	 * one declaration can legitimately produce several keys, or a differently-named one.
	 *
	 * WHEN THE MAPPER HAS NO ANSWER, THE PROPERTY NAME IS NOT ALWAYS A SAFE FALLBACK, and that
	 * cost a duplicate on every gradient. Elementor folds background-image into the composite
	 * `background` prop; the mapper has no rule for it, so this returned "background-image",
	 * reclaim_unrepresented_declarations() looked for a prop by that name, found none, and handed
	 * the declaration back to the leftovers -- where the mapper could not map it either, so it was
	 * preserved as custom CSS ALONGSIDE the native prop Elementor had already stored.
	 *
	 * Measured on Elementor 4.3.0-beta1 before this fix, every shape was emitted twice:
	 *
	 *   radial-gradient(circle, red, blue)              native=yes custom_css=yes
	 *   linear-gradient(90deg, red 10%, blue)           native=yes custom_css=yes
	 *   linear-gradient(90deg, color-mix(...), green)   native=yes custom_css=yes
	 *   linear-gradient(135deg, #ff0000 0%, #0000ff 100%)  native=yes custom_css=yes
	 *
	 * Custom CSS is emitted last inside the same block, so the duplicate rendered correctly and
	 * nothing noticed -- the same trap the flattened-overlay guard above exists for, from the same
	 * key mismatch. One bug, two symptoms.
	 *
	 * The reclaim this restores is still the one it was written for: when Elementor claims a
	 * declaration and returns NO background prop at all, `background` is absent and the
	 * declaration is reclaimed exactly as before.
	 *
	 * @return string[]
	 */
	private function prop_keys_for( string $property, string $value, array $variable_ids ): array {
		return self::resolve_prop_keys( $this->mapper, $property, $value, $variable_ids );
	}

	/**
	 * The one resolution, so the writer and the verifier cannot answer differently.
	 *
	 * STATIC BECAUSE IT HAS A SECOND CALLER OUTSIDE THIS CLASS, and it did not until a divergence
	 * cost 96,608 bytes on every frontend request. The write verifier resolves the same question
	 * -- which stored prop key does this declaration land under -- and reimplemented these three
	 * steps inline against the BARE mapper, which has no `background-image` rule, so it fell back
	 * to the raw property name. Nothing is stored under that name, a correctly-bound gradient was
	 * reported as an absent binding, fallback retirement was never earned and the fallback
	 * stylesheet stayed on every page. Found only by a fresh-install certification, because a
	 * development lane's stored state predated the declaration.
	 *
	 * The comment above prop_keys_for()'s own callers already said it: through this function, not
	 * an inline copy of it. This makes obeying that possible from outside the class.
	 *
	 * @param Atomic_Property_Mapper $mapper        The V4 mapper.
	 * @param string                 $property      CSS property name.
	 * @param string                 $value         Its declared value.
	 * @param array<string,mixed>    $variable_ids  Label => id map, or empty.
	 * @return string[]
	 */
	public static function resolve_prop_keys( Atomic_Property_Mapper $mapper, string $property, string $value, array $variable_ids = [] ): array {
		try {
			$single = $mapper->map_declarations_to_atomic_props( [ $property => $value ], $variable_ids );
			$keys   = array_keys( (array) ( $single['props'] ?? [] ) );
		} catch ( \Throwable $e ) {
			$keys = [];
		}

		if ( ! empty( $keys ) ) {
			return $keys;
		}

		$folded = self::folded_prop_key( $property );

		return '' !== $folded ? [ $folded ] : [ $property ];
	}

	/**
	 * Render declarations back to a CSS declaration block for the converter.
	 */
	private function declarations_to_css( array $declarations ): string {
		$parts = [];

		foreach ( $declarations as $property => $value ) {
			$property = trim( (string) $property );
			$value    = trim( (string) $value );

			if ( '' === $property || '' === $value ) {
				continue;
			}

			$parts[] = $property . ': ' . $value . ';';
		}

		return implode( ' ', $parts );
	}

	/**
	 * Work out which input declarations Elementor did NOT consume.
	 *
	 * Its `customCss` and `rejected` carry exactly what it could not place, so anything named
	 * there is still owed to the V4 mapper. A shorthand that Elementor expanded is consumed
	 * even though the prop key differs from the CSS property, which is why leftovers are
	 * derived from what it reported rather than from the prop keys it produced.
	 */
	private function subtract_converted( array $declarations, array $converted ): array {
		$still_owed = [];

		foreach ( $this->leftover_property_names( $converted ) as $property ) {
			$still_owed[ $property ] = true;
		}

		$leftover = [];
		foreach ( $declarations as $property => $value ) {
			$key = strtolower( trim( (string) $property ) );

			if ( isset( $still_owed[ $key ] ) ) {
				$leftover[ $property ] = $value;
			}
		}

		return $leftover;
	}

	/**
	 * @return string[] lower-cased property names Elementor reported as NOT converted.
	 *
	 * Parsed with CSS_Value_Utils::split_declarations() rather than by splitting on ';' and
	 * ':'. Naive splitting corrupts any value containing a data URL, a quoted string, or a
	 * function call — `background: url("data:image/svg+xml;base64,...")` alone would be read as
	 * two broken declarations and the property name lost.
	 */
	private function leftover_property_names( array $converted ): array {
		$names = [];

		if ( ! empty( $converted['customCss'] ) && is_string( $converted['customCss'] ) ) {
			foreach ( array_keys( CSS_Value_Utils::split_declarations( $converted['customCss'] ) ) as $property ) {
				$names[] = strtolower( (string) $property );
			}
		}

		foreach ( (array) ( $converted['rejected'] ?? [] ) as $rejected ) {
			if ( ! is_string( $rejected ) ) {
				continue;
			}

			$split = CSS_Value_Utils::split_property_value( trim( rtrim( trim( $rejected ), ';' ) ) );

			if ( null !== $split ) {
				$names[] = strtolower( $split[0] );
				continue;
			}

			// A bare property name with no value is still a name worth honouring.
			$bare = strtolower( trim( $rejected ) );
			if ( '' !== $bare && false === strpos( $bare, ':' ) ) {
				$names[] = $bare;
			}
		}

		return array_values( array_unique( array_filter( $names ) ) );
	}

	/**
	 * Resolve Elementor's converter once, or false when this install cannot provide one.
	 */
	private function converter() {
		if ( null !== $this->converter ) {
			return $this->converter;
		}

		$this->converter = $this->make_elementor_converter();

		return $this->converter;
	}

	/**
	 * Build Elementor's converter the way its own REST controller does.
	 *
	 * VERSION-SENSITIVE, AND NOT A PUBLIC API. `Css_Converter_REST_API::create_converter()` is
	 * PRIVATE. Reflection is used because the alternative — duplicating its wiring (converter
	 * registry, expanders, variable transformer) — is another thing to keep in step with
	 * Elementor by hand, which is the exact failure mode this class exists to remove. That is a
	 * trade, not an endorsement: Elementor can rename, re-signature or delete this factory in
	 * any release, including a patch.
	 *
	 * Verified against Elementor 4.2.3. The contract is asserted at runtime rather than assumed:
	 * the class must exist, the method must exist, and the object returned must expose
	 * convert(). Every failure path returns false, which puts the adapter on the V4 mapper and
	 * loses no declarations — a degraded conversion, never a silent data loss.
	 */
	private function make_elementor_converter() {
		$rest_api = '\\Elementor\\Modules\\AtomicWidgets\\CssConverter\\Css_Converter_REST_API';

		if ( ! class_exists( $rest_api ) ) {
			return false;
		}

		try {
			$reflection = new \ReflectionClass( $rest_api );

			if ( ! $reflection->hasMethod( 'create_converter' ) ) {
				return false;
			}

			$instance = $reflection->newInstanceWithoutConstructor();
			$method   = $reflection->getMethod( 'create_converter' );
			// Needed below PHP 8.1 only; deprecated as a no-op since 8.5.
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$converter = $method->invoke( $instance );

			return ( is_object( $converter ) && method_exists( $converter, 'convert' ) ) ? $converter : false;
		} catch ( \Throwable $e ) {
			return false;
		}
	}
}
