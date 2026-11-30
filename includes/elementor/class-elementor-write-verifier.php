<?php
/**
 * Proves that what V4 asked Elementor to store is what Elementor actually stored.
 *
 * A 200 from `PUT /elementor/v1/global-classes` means the payload was ACCEPTED, not persisted.
 * The first version of this check only compared property KEYS, so it passed happily when
 * Elementor stored a completely wrong value, and it ignored `custom_css` entirely — which is
 * where every declaration Elementor cannot model natively ends up. Both are fixed here.
 *
 * FAIL CLOSED. An unreadable repository, an unresolvable class, or an undecodable custom_css
 * block is reported as a problem. "Could not check" is never reported as "verified".
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_Write_Verifier {

	/*
	 * Normalisation rules that are permitted when comparing a stored value to the expected one.
	 *
	 * Anything not listed here must match exactly. The list is deliberately short: every entry
	 * is a place where a real difference could hide, so it is only widened with a reason.
	 *
	 * 1. Surrounding and repeated whitespace is insignificant.
	 * 2. Keyword case is insignificant (`Block` === `block`).
	 * 3. `#abc` expands to `#aabbcc`, and hex case is insignificant.
	 * 4. `rgb()/rgba()` with alpha 1 is the same colour as the equivalent hex.
	 * 5. Numeric values compare numerically, so `0` === `0px` === `0.0` and `.5` === `0.5`.
	 *    A unit is only ignored when the number is zero; `5px` and `5%` are NOT equal.
	 * 6. A size whose unit is `auto` carries no number, and the absence of that number is
	 *    written `null` by V4 and stored `''` by Elementor. Those two spellings of "no number"
	 *    are the same value. DELIBERATELY NARROW: it applies only when BOTH sides are exactly
	 *    a `{size, unit}` record, BOTH units are `auto`, and BOTH sizes are already empty. A
	 *    real number on either side, or any unit other than `auto`, falls through to the
	 *    normal comparison — so `null` and `''` are NOT interchangeable in general, and an
	 *    `auto` that should have been `10px` is still reported.
	 */
	/**
	 * Verify stored classes against what was written.
	 *
	 * @param array    $expected Class items as sent, keyed by class id.
	 * @param array    $stored   Class items read back, keyed by class id.
	 * @param string[] $ids      Ids to check in full.
	 * @return string[] Problems; empty means verified.
	 */
	public function verify_classes( array $expected, array $stored, array $ids ): array {
		$problems = [];

		foreach ( $ids as $id ) {
			$want = $expected[ $id ] ?? null;

			if ( ! is_array( $want ) ) {
				continue;
			}

			$label = is_string( $want['label'] ?? null ) ? $want['label'] : $id;

			if ( ! isset( $stored[ $id ] ) || ! is_array( $stored[ $id ] ) ) {
				$problems[] = sprintf(
					/* translators: %s: class label. */
					__( '%s was written but could not be read back from Elementor.', 'v4studio' ),
					$label
				);
				continue;
			}

			$actual = $this->index_variants( $stored[ $id ]['variants'] ?? [] );

			foreach ( (array) ( $want['variants'] ?? [] ) as $variant ) {
				if ( ! is_array( $variant ) ) {
					continue;
				}

				$key = $this->variant_key( $variant );

				if ( ! isset( $actual[ $key ] ) ) {
					$problems[] = sprintf(
						/* translators: 1: class label, 2: breakpoint|state. */
						__( '%1$s is missing its %2$s variant after writing.', 'v4studio' ),
						$label,
						$key
					);
					continue;
				}

				$problems = array_merge(
					$problems,
					$this->verify_props( $label, $key, $variant, $actual[ $key ] ),
					$this->verify_custom_css( $label, $key, $variant, $actual[ $key ] )
				);
			}
		}

		return $problems;
	}

	/**
	 * Verify variables read back from Elementor against what was written.
	 *
	 * FONT FALLBACK-STACK POLICY, stated explicitly rather than tolerated silently.
	 *
	 * A `global-font-variable` holds a font FAMILY NAME; Elementor composes the fallback stack
	 * itself at render time. So writing `"GC Akihiko", sans-serif` and reading back
	 * `GC Akihiko` is correct normalisation, not loss. Measured on the reference install this
	 * accounted for exactly three variables — font-heading, font-body and font-accent — with the
	 * other 135 byte-identical. The shipped font slots now also include font-quote; the policy is
	 * per-variable, so the count is illustrative rather than a pin.
	 *
	 * The policy is narrow on purpose: the stored value must equal the FIRST family in the
	 * expected stack, unquoted. Elementor storing a different family, an empty value, or the
	 * second family is still a failure. Only the trailing generic fallbacks may be dropped.
	 *
	 * @param array $expected label => [ 'value' => string, 'type' => string ]
	 * @param array $stored   label => [ 'item' => [ 'value' => string, 'type' => string ] ]
	 * @return string[] Problems; empty means verified.
	 */
	public function verify_variables( array $expected, array $stored ): array {
		return $this->classify_variables( $expected, $stored )['problems'];
	}

	/**
	 * The same check, with the customisations V4 itself recorded set apart from the failures.
	 *
	 * `$accepted` maps a variable label to a value the caller has already proved is a deliberate customisation
	 * (the recorded override, the stored source and Elementor agree; see Default_Design_System). A stored value
	 * that differs from the shipped one but equals the accepted one is PRESERVED, reported separately and not a
	 * problem. Anything else that differs, including a value that merely appears in the source, is still a problem:
	 * the shipped value stays the standard, and an unrecorded or disagreeing value is genuine drift.
	 *
	 * Each problem is also returned with the label it is about (`failures`), so a caller can tell which variables failed without
	 * reading the message, which is translated.
	 *
	 * @param array $expected label => [ 'value' => string, 'type' => string ]
	 * @param array $stored   label => [ 'item' => [ 'value' => string, 'type' => string ] ]
	 * @param array $accepted label => accepted value
	 * @return array{problems:string[],failures:array<int,array{label:string,reason:string}>,preserved:array<int,array{label:string,value:string,shipped:string}>}
	 */
	public function classify_variables( array $expected, array $stored, array $accepted = [] ): array {
		$failures  = [];
		$preserved = [];

		foreach ( $expected as $label => $want ) {
			$want_value = (string) ( is_array( $want ) ? ( $want['value'] ?? '' ) : $want );
			$want_type  = (string) ( is_array( $want ) ? ( $want['type'] ?? '' ) : '' );

			if ( ! isset( $stored[ $label ] ) ) {
				$failures[] = [
					'label'  => (string) $label,
					'reason' => sprintf(
						/* translators: %s: variable label. */
						__( 'Variable %s could not be read back from Elementor.', 'v4studio' ),
						$label
					),
				];
				continue;
			}

			$entry       = $stored[ $label ];
			$item        = is_array( $entry['item'] ?? null ) ? $entry['item'] : ( is_array( $entry ) ? $entry : [] );
			$got_value   = (string) ( $item['value'] ?? '' );
			$stored_type = (string) ( $item['type'] ?? '' );
			$is_font     = 'global-font-variable' === $stored_type || 'global-font-variable' === $want_type;

			if ( '' === $got_value ) {
				$failures[] = [
					'label'  => (string) $label,
					'reason' => sprintf(
						/* translators: 1: variable label, 2: expected value. */
						__( 'Variable %1$s is stored empty; expected "%2$s".', 'v4studio' ),
						$label,
						$want_value
					),
				];
				continue;
			}

			if ( $is_font ) {
				$want_family = $this->first_font_family( $want_value );
				$got_family  = $this->first_font_family( $got_value );

				if ( $want_family !== $got_family ) {
					$failures[] = [
						'label'  => (string) $label,
						'reason' => sprintf(
							/* translators: 1: label, 2: expected family, 3: stored value. */
							__( 'Variable %1$s: expected the font family "%2$s" but Elementor stored "%3$s".', 'v4studio' ),
							$label,
							$want_family,
							$got_value
						),
					];
				}

				continue;
			}

			if ( ! $this->scalars_equivalent( $want_value, $got_value ) ) {
				if ( isset( $accepted[ $label ] ) && $this->scalars_equivalent( (string) $accepted[ $label ], $got_value ) ) {
					$preserved[] = [ 'label' => (string) $label, 'value' => $got_value, 'shipped' => $want_value ];
					continue;
				}

				$failures[] = [
					'label'  => (string) $label,
					'reason' => sprintf(
						/* translators: 1: label, 2: expected, 3: stored. */
						__( 'Variable %1$s: expected "%2$s" but Elementor stored "%3$s".', 'v4studio' ),
						$label,
						$want_value,
						$got_value
					),
				];
			}
		}

		return [ 'problems' => array_column( $failures, 'reason' ), 'failures' => $failures, 'preserved' => $preserved ];
	}

	/**
	 * First family in a font stack, unquoted and case-folded.
	 *
	 * Parsed with the shared declaration-aware splitter rather than exploding on ',' so a family
	 * name containing a comma inside quotes is not cut in half.
	 */
	public function first_font_family( string $stack ): string {
		$stack = trim( $stack );

		if ( '' === $stack ) {
			return '';
		}

		$first  = '';
		$quote  = '';
		$length = strlen( $stack );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $stack[ $i ];

			if ( '' !== $quote ) {
				if ( $char === $quote ) {
					$quote = '';
					continue;
				}
				$first .= $char;
				continue;
			}

			if ( '"' === $char || "'" === $char ) {
				$quote = $char;
				continue;
			}

			if ( ',' === $char ) {
				break;
			}

			$first .= $char;
		}

		return $this->collapse( $first );
	}

	/**
	 * Compare every expected prop by key AND by semantic value.
	 *
	 * @return string[]
	 */
	private function verify_props( string $label, string $key, array $expected, array $actual ): array {
		$problems       = [];
		$expected_props = is_array( $expected['props'] ?? null ) ? $expected['props'] : [];
		$actual_props   = is_array( $actual['props'] ?? null ) ? $actual['props'] : [];

		foreach ( $expected_props as $property => $want ) {
			if ( ! array_key_exists( $property, $actual_props ) ) {
				$problems[] = sprintf(
					/* translators: 1: class, 2: breakpoint|state, 3: property. */
					__( '%1$s [%2$s] lost the property %3$s.', 'v4studio' ),
					$label,
					$key,
					$property
				);
				continue;
			}

			if ( ! $this->values_equivalent( $want, $actual_props[ $property ] ) ) {
				$problems[] = sprintf(
					/* translators: 1: class, 2: breakpoint|state, 3: property, 4: expected, 5: stored. */
					__( '%1$s [%2$s] %3$s: expected %4$s but Elementor stored %5$s.', 'v4studio' ),
					$label,
					$key,
					$property,
					$this->describe( $want ),
					$this->describe( $actual_props[ $property ] )
				);
			}
		}

		return $problems;
	}

	/**
	 * Decode and compare Elementor-owned custom CSS.
	 *
	 * This is where every declaration Elementor cannot model natively lives, so an unverified
	 * `custom_css` means the leftovers could be silently missing, altered or truncated — and
	 * those leftovers are exactly what must be proven safe before the V4 fallback stylesheet
	 * can ever be retired.
	 *
	 * @return string[]
	 */
	private function verify_custom_css( string $label, string $key, array $expected, array $actual ): array {
		$want_raw = $expected['custom_css']['raw'] ?? null;

		if ( ! is_string( $want_raw ) || '' === $want_raw ) {
			return [];
		}

		$actual_raw = $actual['custom_css']['raw'] ?? null;

		if ( ! is_string( $actual_raw ) || '' === $actual_raw ) {
			return [
				sprintf(
					/* translators: 1: class, 2: breakpoint|state. */
					__( '%1$s [%2$s] lost its Elementor custom CSS entirely.', 'v4studio' ),
					$label,
					$key
				),
			];
		}

		$want_decoded   = $this->decode_custom_css( $want_raw );
		$actual_decoded = $this->decode_custom_css( $actual_raw );

		if ( null === $want_decoded || null === $actual_decoded ) {
			// Fail closed: an undecodable block is unverified, not verified.
			return [
				sprintf(
					/* translators: 1: class, 2: breakpoint|state. */
					__( '%1$s [%2$s] custom CSS could not be decoded for verification.', 'v4studio' ),
					$label,
					$key
				),
			];
		}

		$want_declarations   = CSS_Value_Utils::split_declarations( $want_decoded );
		$actual_declarations = CSS_Value_Utils::split_declarations( $actual_decoded );
		$problems            = [];

		foreach ( $want_declarations as $property => $value ) {
			if ( ! array_key_exists( $property, $actual_declarations ) ) {
				$problems[] = sprintf(
					/* translators: 1: class, 2: breakpoint|state, 3: property. */
					__( '%1$s [%2$s] custom CSS lost the declaration %3$s.', 'v4studio' ),
					$label,
					$key,
					$property
				);
				continue;
			}

			if ( ! $this->scalars_equivalent( $value, $actual_declarations[ $property ] ) ) {
				$problems[] = sprintf(
					/* translators: 1: class, 2: breakpoint|state, 3: property, 4: expected, 5: stored. */
					__( '%1$s [%2$s] custom CSS %3$s: expected "%4$s" but Elementor stored "%5$s".', 'v4studio' ),
					$label,
					$key,
					$property,
					$value,
					$actual_declarations[ $property ]
				);
			}
		}

		return $problems;
	}

	/**
	 * @return string|null null when the string cannot be decoded.
	 */
	/**
	 * Audit whether variable-referencing source declarations kept their binding.
	 *
	 * Deliberately separate from verify_classes(), which asks whether the stored VALUE is
	 * equivalent to what was expected. That question cannot catch this defect: a flattened
	 * literal is equivalent to its token's value at the moment it was written, and only stops
	 * matching later, when someone changes the variable and this one consumer does not move.
	 *
	 * So current-value equality is never accepted as evidence here. A declaration passes only
	 * if the stored form still points at the token — natively, or by keeping the `var()` text.
	 *
	 * A declaration is judged PER VARIANT, and ONLY against the stored variant with the same
	 * breakpoint and state.
	 *
	 * THE DEFECT THIS REPLACES. The previous version gathered source declarations per class in
	 * BASE CONTEXT ONLY and then classified every stored variant against that one declaration.
	 * `.button-ghost:hover { border-color: transparent }` is a literal because the author wrote a
	 * literal; compared against the base `border-color: var(--color-transparent, transparent)`
	 * it was reported as a lost binding. The repair tool then "fixed" it by binding the hover
	 * variant to a token the source never mentions, so correct data was rewritten to satisfy a
	 * broken check — twice. Never compare a base declaration with hover/focus/active, desktop
	 * with tablet/mobile, or one state's token with another state's literal.
	 *
	 * A literal source declaration is not a finding at all: it is absent from the expected set,
	 * because only `var()`-referencing declarations are collected. A property that is a token in
	 * one variant and a literal in another is therefore correct in both.
	 *
	 * @param array<string,array<string,array<string,string>>> $source_by_class
	 *        class label => variant key (`breakpoint:state`) => property => CSS value.
	 *        Build it with Variable_Binding::source_by_variant().
	 * @param array<string,array>                $stored_by_label class label => stored class item
	 * @param callable|null                      $resolve_keys    (property, value) => string[] of stored
	 *                                                            prop keys. Elementor stores some
	 *                                                            declarations under a different key
	 *                                                            (`background-color` inside `background`),
	 *                                                            so assuming property === key reports
	 *                                                            correct bindings as missing.
	 * @return array{total:int,bound:int,retained:int,literal:array,absent:array}
	 */
	public function audit_variable_bindings( array $source_by_class, array $stored_by_label, ?callable $resolve_keys = null ): array {
		$report = [
			'total'    => 0,
			'bound'    => 0,
			'retained' => 0,
			'literal'  => [],
			'absent'   => [],
		];

		foreach ( $source_by_class as $label => $by_variant ) {
			$item = $stored_by_label[ $label ] ?? null;

			if ( ! is_array( $item ) || ! is_array( $by_variant ) ) {
				continue;
			}

			$stored_variants = $this->stored_variants_by_key( $item );

			foreach ( $by_variant as $variant_key => $declarations ) {
				$variant_key = (string) $variant_key;
				$identity    = Variable_Binding::split_variant_key( $variant_key );

				foreach ( (array) $declarations as $property => $value ) {
					$property = (string) $property;
					$value    = (string) $value;

					if ( ! Variable_Binding::declaration_uses_variable( $value ) ) {
						continue;
					}

					$row = [
						'class'      => $label,
						'breakpoint' => $identity['breakpoint'],
						'state'      => $identity['state'],
						'variant'    => $variant_key,
						'property'   => $property,
						'source'     => $value,
					];

					$report['total']++;

					if ( ! array_key_exists( $variant_key, $stored_variants ) ) {
						// The source declares this variant and Elementor holds no such variant.
						// Not a flattened binding — nothing was stored to flatten — but the
						// declaration is not resolving through its token either.
						$report['absent'][] = $row + [ 'reason' => 'variant not stored' ];
						continue;
					}

					$keys = $resolve_keys ? (array) $resolve_keys( $property, $value ) : [ $property ];

					if ( empty( $keys ) ) {
						$keys = [ $property ];
					}

					$state = $this->binding_state_in_variant(
						$stored_variants[ $variant_key ],
						$keys,
						$property,
						$value
					);

					if ( Variable_Binding::BOUND === $state ) {
						$report['bound']++;
						continue;
					}

					if ( Variable_Binding::RETAINED === $state ) {
						$report['retained']++;
						continue;
					}

					if ( Variable_Binding::ABSENT === $state ) {
						$report['absent'][] = $row + [ 'reason' => 'property not stored on this variant' ];
						continue;
					}

					$report['literal'][] = $row;
				}
			}
		}

		return $report;
	}

	/**
	 * Stored variants indexed by their `breakpoint:state` identity.
	 *
	 * A duplicate key would silently drop a variant, so the FIRST wins and later duplicates are
	 * ignored rather than overwriting — the opposite of the last-write-wins collapse that caused
	 * the original defect.
	 *
	 * @return array<string,array>
	 */
	private function stored_variants_by_key( array $item ): array {
		$out = [];

		foreach ( (array) ( $item['variants'] ?? [] ) as $variant ) {
			if ( ! is_array( $variant ) ) {
				continue;
			}

			$key = Variable_Binding::stored_variant_key( $variant );

			if ( ! array_key_exists( $key, $out ) ) {
				$out[ $key ] = $variant;
			}
		}

		return $out;
	}

	/**
	 * Classify one declaration against ONE stored variant.
	 *
	 * @param string[] $keys
	 */
	private function binding_state_in_variant( array $variant, array $keys, string $property, string $source ): string {
		$props      = (array) ( $variant['props'] ?? [] );
		$custom_css = $this->decode_custom_css( (string) ( $variant['custom_css']['raw'] ?? '' ) );

		$stored_key = null;

		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $props ) ) {
				$stored_key = $key;
				break;
			}
		}

		return Variable_Binding::classify(
			null === $stored_key ? null : $props[ $stored_key ],
			$source,
			$custom_css,
			$property
		);
	}

	private function decode_custom_css( string $raw ): ?string {
		if ( ! class_exists( '\\Elementor\\Utils' ) || ! method_exists( '\\Elementor\\Utils', 'decode_string' ) ) {
			return null;
		}

		try {
			$decoded = \Elementor\Utils::decode_string( $raw, null );
		} catch ( \Throwable $e ) {
			return null;
		}

		return is_string( $decoded ) && '' !== $decoded ? $decoded : null;
	}

	/**
	 * Structural comparison of two atomic prop values, normalising only at scalar leaves.
	 */
	public function values_equivalent( $expected, $actual ): bool {
		if ( is_array( $expected ) !== is_array( $actual ) ) {
			return is_array( $expected ) || is_array( $actual )
				? false
				: $this->scalars_equivalent( (string) $expected, (string) $actual );
		}

		if ( ! is_array( $expected ) ) {
			if ( null === $expected || null === $actual ) {
				return $expected === $actual;
			}

			if ( is_bool( $expected ) || is_bool( $actual ) ) {
				return $expected === $actual;
			}

			return $this->scalars_equivalent( (string) $expected, (string) $actual );
		}

		if ( $this->auto_size_without_number( $expected ) && $this->auto_size_without_number( $actual ) ) {
			return true;
		}

		if ( count( $expected ) !== count( $actual ) ) {
			return false;
		}

		foreach ( $expected as $key => $value ) {
			if ( ! array_key_exists( $key, $actual ) ) {
				return false;
			}

			if ( ! $this->values_equivalent( $value, $actual[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Is this value exactly a size record for `auto` that carries no number?
	 *
	 * Rule 6. `auto` means "no measurement", and the two stores spell that absence differently:
	 * V4 sends `null`, Elementor persists `''`. Reporting that as a mismatch is a false alarm —
	 * nothing about the rendered result differs — but the check is written to be as narrow as
	 * possible, because a blanket `null === ''` would hide real losses. All of these must hold:
	 *
	 *   - the value is exactly `{ size, unit }` and nothing else;
	 *   - the unit is `auto`;
	 *   - the size is already absent (`null` or `''`).
	 *
	 * Anything else — a number present, a different unit, an extra key — returns false and the
	 * caller compares normally. In particular this can never make `{size:10,unit:auto}` equal
	 * `{size:'',unit:auto}`, nor `{size:null,unit:auto}` equal `{size:null,unit:px}`.
	 *
	 * @param mixed $value
	 */
	private function auto_size_without_number( $value ): bool {
		if ( ! is_array( $value ) || 2 !== count( $value ) ) {
			return false;
		}

		if ( ! array_key_exists( 'size', $value ) || ! array_key_exists( 'unit', $value ) ) {
			return false;
		}

		if ( ! is_string( $value['unit'] ) || 'auto' !== strtolower( trim( $value['unit'] ) ) ) {
			return false;
		}

		$size = $value['size'];

		return null === $size || ( is_string( $size ) && '' === trim( $size ) );
	}

	/**
	 * Scalar comparison under the documented normalisation rules and nothing more.
	 */
	public function scalars_equivalent( string $expected, string $actual ): bool {
		$a = $this->collapse( $expected );
		$b = $this->collapse( $actual );

		if ( $a === $b ) {
			return true;
		}

		$colour_a = $this->normalize_colour( $a );
		$colour_b = $this->normalize_colour( $b );

		if ( null !== $colour_a && null !== $colour_b ) {
			return $colour_a === $colour_b;
		}

		$number_a = $this->normalize_number( $a );
		$number_b = $this->normalize_number( $b );

		if ( null !== $number_a && null !== $number_b ) {
			return $number_a === $number_b;
		}

		return false;
	}

	private function collapse( string $value ): string {
		return strtolower( trim( preg_replace( '/\s+/', ' ', $value ) ?? $value ) );
	}

	/**
	 * @return string|null canonical #rrggbbaa, or null when the value is not a colour.
	 */
	private function normalize_colour( string $value ): ?string {
		if ( preg_match( '/^#([0-9a-f]{3,8})$/', $value, $m ) ) {
			$hex = $m[1];

			if ( 3 === strlen( $hex ) || 4 === strlen( $hex ) ) {
				$expanded = '';
				foreach ( str_split( $hex ) as $char ) {
					$expanded .= $char . $char;
				}
				$hex = $expanded;
			}

			if ( 6 === strlen( $hex ) ) {
				$hex .= 'ff';
			}

			return 8 === strlen( $hex ) ? '#' . $hex : null;
		}

		if ( preg_match( '/^rgba?\(([^)]*)\)$/', $value, $m ) ) {
			$parts = array_map( 'trim', preg_split( '/[,\s\/]+/', trim( $m[1] ) ) ?: [] );
			$parts = array_values( array_filter( $parts, static fn( $p ) => '' !== $p ) );

			if ( count( $parts ) < 3 ) {
				return null;
			}

			$channels = '';
			for ( $i = 0; $i < 3; $i++ ) {
				if ( ! is_numeric( $parts[ $i ] ) ) {
					return null;
				}
				$channels .= str_pad( dechex( max( 0, min( 255, (int) round( (float) $parts[ $i ] ) ) ) ), 2, '0', STR_PAD_LEFT );
			}

			$alpha = isset( $parts[3] ) && is_numeric( $parts[3] ) ? (float) $parts[3] : 1.0;
			$channels .= str_pad( dechex( max( 0, min( 255, (int) round( $alpha * 255 ) ) ) ), 2, '0', STR_PAD_LEFT );

			return '#' . $channels;
		}

		return null;
	}

	/**
	 * Numeric comparison. A unit is only dropped when the number is zero, so `5px` and `5%`
	 * remain different values.
	 *
	 * @return string|null
	 */
	private function normalize_number( string $value ): ?string {
		if ( ! preg_match( '/^(-?(?:\d+\.?\d*|\.\d+))([a-z%]*)$/', $value, $m ) ) {
			return null;
		}

		$number = (float) $m[1];
		$unit   = $m[2];

		if ( 0.0 === $number ) {
			return '0';
		}

		return rtrim( rtrim( sprintf( '%.6F', $number ), '0' ), '.' ) . $unit;
	}

	private function describe( $value ): string {
		if ( is_array( $value ) ) {
			$encoded = wp_json_encode( $value );
			return is_string( $encoded ) ? $encoded : '(array)';
		}

		return null === $value ? 'null' : (string) $value;
	}

	private function index_variants( $variants ): array {
		$indexed = [];

		foreach ( (array) $variants as $variant ) {
			if ( is_array( $variant ) ) {
				$indexed[ $this->variant_key( $variant ) ] = $variant;
			}
		}

		return $indexed;
	}

	public function variant_key( array $variant ): string {
		$meta       = is_array( $variant['meta'] ?? null ) ? $variant['meta'] : [];
		$breakpoint = (string) ( $meta['breakpoint'] ?? 'desktop' );
		$state      = $meta['state'] ?? null;

		return $breakpoint . '|' . ( null === $state ? '' : (string) $state );
	}
}
