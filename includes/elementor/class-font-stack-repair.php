<?php
/**
 * Preserve authored font fallback stacks in Elementor-owned class CSS.
 *
 * THE PROBLEM
 * Elementor's `global-font-variable` holds ONE family by design -- its value is handed to the
 * Google-Fonts enqueue as a family name. So an authored `--font-body: "GC Akihiko", sans-serif`
 * is stored as `GC Akihiko`, Elementor emits `--font-body:GC Akihiko`, and a class bound to that
 * variable renders `font-family: var(--font-body)` with NO fallback. When the primary font is
 * unavailable the browser falls back to its default (serif here), not to the authored generic.
 *
 * Elementor does NOT compose a fallback at render time -- measured, not assumed: its own
 * typography output is a bare `font-family:"Roboto Slab"` too.
 *
 * THE REPAIR
 * Keep the native variable binding (so the editor still shows the link and the font enqueue keeps
 * working) and add the REMAINING families as a declaration in the same variant's `custom_css`,
 * which Elementor stores, compiles and serves:
 *
 *     font-family: var(--font-body), sans-serif;
 *
 * The primary family is NOT repeated -- `var(--font-body)` already resolves to it. Elementor
 * renders props first and `custom_css` second within one rule, so this wins over the prop's bare
 * `var()` without `!important` and without any V4 stylesheet. No `:root` injection, no runtime
 * V4 font CSS, no Elementor core change: retirement is unaffected.
 *
 * SCOPE
 * V4-managed global classes only. Element-local bindings inside `_elementor_data` use the same
 * schema and are NOT repaired here; this is not universal font-stack fidelity.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Font_Stack_Repair {

	/** Settings key holding the ownership manifest. */
	public const MANIFEST_KEY = 'font_stack_manifest';

	/** Managed by V4: safe to update or remove. */
	public const STATUS_MANAGED = 'managed';

	/**
	 * The user deleted a generated declaration.
	 *
	 * A TOMBSTONE, not an absence. Dropping the entry would make the next variables save or class
	 * write recreate the declaration, so the removal would silently undo itself on a schedule
	 * the user cannot see. The tombstone is retained until the binding or the authored stack
	 * changes shape, and only an explicit reset clears it.
	 */
	public const STATUS_OPTED_OUT = 'opted_out';

	private CSS_Value_Utils $utils;

	public function __construct( ?CSS_Value_Utils $utils = null ) {
		$this->utils = $utils ?? new CSS_Value_Utils();
	}

	/**
	 * Stable identity for a variant: breakpoint + state, never array position.
	 *
	 * Position is not identity -- a variant added, removed or reordered by Elementor or by a
	 * class write would silently re-point every manifest entry after it.
	 */
	public static function variant_key( string $class_id, array $variant ): string {
		$breakpoint = (string) ( $variant['meta']['breakpoint'] ?? 'desktop' );
		$state      = $variant['meta']['state'] ?? null;

		return $class_id . '::' . $breakpoint . '::' . ( null === $state ? '' : (string) $state );
	}

	/**
	 * The families a bound variable does NOT already cover.
	 *
	 * The stored value must be an ordered PREFIX of the authored stack. A matching primary family
	 * is never taken to mean the tail is present -- that inference is what the previous
	 * `first_font_family` comparison made, and it is why the loss went unnoticed.
	 *
	 * @return array{tail:array<int,array{name:string,quoted:bool}>,status:string,detail:string}
	 *         status: ok | no_tail | unparsable_authored | unparsable_stored | divergent
	 */
	public function tail_for( string $authored, string $stored ): array {
		$authored_list = CSS_Value_Utils::split_font_families( $authored );
		$stored_list   = CSS_Value_Utils::split_font_families( $stored );

		if ( null === $authored_list ) {
			return [ 'tail' => [], 'status' => 'unparsable_authored', 'detail' => $authored ];
		}

		if ( null === $stored_list ) {
			return [ 'tail' => [], 'status' => 'unparsable_stored', 'detail' => $stored ];
		}

		if ( count( $stored_list ) > count( $authored_list ) ) {
			return [ 'tail' => [], 'status' => 'divergent', 'detail' => $stored ];
		}

		foreach ( $stored_list as $i => $family ) {
			if ( ! CSS_Value_Utils::font_families_match( $family, $authored_list[ $i ] ) ) {
				return [ 'tail' => [], 'status' => 'divergent', 'detail' => $stored ];
			}
		}

		$tail = array_slice( $authored_list, count( $stored_list ) );

		if ( empty( $tail ) ) {
			return [ 'tail' => [], 'status' => 'no_tail', 'detail' => '' ];
		}

		return [ 'tail' => $tail, 'status' => 'ok', 'detail' => '' ];
	}

	/** The declaration value this repair would write for a token and its tail. */
	public function declaration_value( string $token, array $tail ): string {
		return 'var(' . $token . ')' . ( empty( $tail ) ? '' : ', ' . CSS_Value_Utils::join_font_families( $tail ) );
	}

	/**
	 * Decide, per class variant, what should happen. Computes only; writes nothing.
	 *
	 * @param array<string,array>  $items     Elementor class items, keyed by class id.
	 * @param array<string,string> $tokens    variable label => authored value, e.g. 'font-body' => '"X", sans-serif'.
	 * @param array<string,string> $variables Elementor variable id => label.
	 * @param array<string,string> $stored    Elementor variable id => stored single-family value.
	 * @param array<string,array>  $manifest  Existing manifest.
	 * @return array{plan:array<int,array>,conflicts:array<int,string>,diagnostics:array<int,string>}
	 */
	public function plan( array $items, array $tokens, array $variables, array $stored, array $manifest ): array {
		$plan = [];
		$conflicts = [];
		$diagnostics = [];

		foreach ( $items as $class_id => $item ) {
			if ( ! is_string( $class_id ) || ! is_array( $item ) ) {
				continue;
			}

			foreach ( (array) ( $item['variants'] ?? [] ) as $index => $variant ) {
				if ( ! is_array( $variant ) ) {
					continue;
				}

				$key      = self::variant_key( $class_id, $variant );
				$entry    = is_array( $manifest[ $key ] ?? null ) ? $manifest[ $key ] : null;
				$existing = $this->existing_font_family( $variant );
				$binding  = $variant['props']['font-family'] ?? null;
				$is_bound = is_array( $binding ) && 'global-font-variable' === ( $binding['$$type'] ?? '' );

				// Not bound to a font variable: nothing to repair. Clean up anything we own.
				if ( ! $is_bound ) {
					if ( $entry && self::STATUS_MANAGED === ( $entry['status'] ?? '' ) && null !== $existing
						&& $existing === ( $entry['declaration'] ?? null ) ) {
						$plan[] = [ 'action' => 'remove', 'class_id' => $class_id, 'index' => $index, 'key' => $key,
							'reason' => 'binding_removed' ];
					}
					continue;
				}

				$variable_id = (string) ( $binding['value'] ?? '' );

				/*
				 * The variable NAME arrives in one of two shapes and both are legitimate.
				 * Elementor's own reader, get_existing_variable_names_by_id(), returns the CSS
				 * custom property including its dashes ('--font-body'); the authored token map
				 * is keyed by bare label ('font-body'), because that is how the parser reports
				 * what the V4 source declared.
				 *
				 * Assuming the bare form silently produced '----font-body' and missed every
				 * lookup, so on the real site all 37 bound classes fell through to "no authored
				 * token; left unchanged" and the repair planned nothing at all. It failed as a
				 * no-op rather than as an error, which is exactly the shape of bug that gets
				 * mistaken for "there was nothing to fix".
				 *
				 * Normalising here rather than in the caller keeps plan() correct for whichever
				 * shape it is handed, instead of depending on one caller getting it right.
				 */
				$name        = (string) ( $variables[ $variable_id ] ?? '' );
				$label       = ltrim( $name, '-' );
				$token       = '' === $label ? '' : '--' . $label;
				$authored    = (string) ( $tokens[ $label ] ?? '' );

				if ( '' === $token || '' === $authored ) {
					$diagnostics[] = sprintf(
						/* translators: 1: class id, 2: Elementor variable id. */
						__( '%1$s: the bound font variable %2$s has no authored token; left unchanged.', 'v4studio' ),
						$class_id,
						$variable_id
					);
					continue;
				}

				$result = $this->tail_for( $authored, (string) ( $stored[ $variable_id ] ?? '' ) );

				if ( 'unparsable_authored' === $result['status'] || 'unparsable_stored' === $result['status'] ) {
					$diagnostics[] = sprintf(
						/* translators: 1: token, 2: the value that could not be parsed. */
						__( '%1$s: font stack "%2$s" could not be parsed; left unchanged.', 'v4studio' ),
						$token,
						$result['detail']
					);
					continue;
				}

				if ( 'divergent' === $result['status'] ) {
					$conflicts[] = sprintf(
						/* translators: 1: token, 2: stored value, 3: authored value. */
						__( '%1$s: Elementor stores "%2$s", which is not the start of the authored stack "%3$s"; left unchanged.', 'v4studio' ),
						$token,
						$result['detail'],
						$authored
					);
					continue;
				}

				$wanted = $this->declaration_value( $token, $result['tail'] );

				// The user removed a generated declaration: honour it, on every later run.
				if ( $entry && self::STATUS_OPTED_OUT === ( $entry['status'] ?? '' ) ) {
					if ( ( $entry['declaration'] ?? null ) === $wanted ) {
						continue;
					}
					// The authored stack changed shape, so the old opt-out no longer describes
					// this declaration. Report rather than silently re-adding.
					$conflicts[] = sprintf(
						/* translators: 1: token, 2: class id. */
						__( '%1$s: the generated fallback was removed for %2$s but the authored stack has since changed; left unchanged.', 'v4studio' ),
						$token,
						$class_id
					);
					continue;
				}

				if ( null !== $existing ) {
					$owned = $entry && self::STATUS_MANAGED === ( $entry['status'] ?? '' )
						&& $existing === ( $entry['declaration'] ?? null );

					/*
					 * A font-family declaration this repair did not record is the user's, even when its text is what
					 * the repair would write: identical text shows agreement about the value, not authorship. It is
					 * reported and left alone.
					 */
					if ( ! $owned ) {
						$conflicts[] = sprintf(
							/* translators: 1: class id, 2: the user's declaration. */
							__( '%1$s: a font-family declaration in custom CSS is not managed by V4 Studio ("%2$s"); left unchanged.', 'v4studio' ),
							$class_id,
							$existing
						);
						continue;
					}
				}

				if ( 'no_tail' === $result['status'] ) {
					if ( null !== $existing ) {
						$plan[] = [ 'action' => 'remove', 'class_id' => $class_id, 'index' => $index, 'key' => $key,
							'reason' => 'no_tail' ];
					}
					continue;
				}

				if ( $existing === $wanted ) {
					continue;   // already correct
				}

				$plan[] = [ 'action' => 'write', 'class_id' => $class_id, 'index' => $index, 'key' => $key,
					'value' => $wanted, 'token' => $token ];
			}
		}

		return [ 'plan' => $plan, 'conflicts' => $conflicts, 'diagnostics' => $diagnostics ];
	}

	/** The decoded `font-family` currently in a variant's custom_css, or null. */
	public function existing_font_family( array $variant ): ?string {
		$raw = $variant['custom_css']['raw'] ?? null;

		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}

		if ( ! class_exists( '\\Elementor\\Utils' ) || ! method_exists( '\\Elementor\\Utils', 'decode_string' ) ) {
			return null;
		}

		$decoded = \Elementor\Utils::decode_string( $raw, '' );

		if ( ! is_string( $decoded ) || '' === $decoded ) {
			return null;
		}

		$declarations = CSS_Value_Utils::split_declarations( $decoded );

		return isset( $declarations['font-family'] ) ? (string) $declarations['font-family'] : null;
	}

	/**
	 * Apply one plan entry to a variant, in memory.
	 *
	 * DECLARATION-SCOPED. Removal drops only `font-family` and rebuilds the block from the
	 * remaining declarations; every sibling survives, and other variants are never touched.
	 * An incoming block that merely OMITS font-family does not delete anything -- deletion is
	 * always this explicit path.
	 *
	 * @return array|null The new variant, or null when nothing could be applied.
	 */
	public function apply_to_variant( array $variant, array $entry ): ?array {
		$raw = $variant['custom_css']['raw'] ?? null;
		$decoded = '';

		if ( is_string( $raw ) && '' !== $raw && class_exists( '\\Elementor\\Utils' ) ) {
			$decoded = (string) \Elementor\Utils::decode_string( $raw, '' );
		}

		$declarations = '' === $decoded ? [] : CSS_Value_Utils::split_declarations( $decoded );

		if ( 'remove' === ( $entry['action'] ?? '' ) ) {
			unset( $declarations['font-family'] );
		} else {
			$declarations['font-family'] = (string) $entry['value'];
		}

		if ( empty( $declarations ) ) {
			unset( $variant['custom_css'] );
			return $variant;
		}

		$css = '';
		foreach ( $declarations as $property => $value ) {
			$css .= $property . ':' . $value . ';';
		}

		if ( ! class_exists( '\\Elementor\\Utils' ) || ! method_exists( '\\Elementor\\Utils', 'encode_string' ) ) {
			return null;
		}

		$variant['custom_css'] = [ 'raw' => \Elementor\Utils::encode_string( $css ) ];

		return $variant;
	}

	/**
	 * Reconcile the manifest against what was ACTUALLY read back from Elementor.
	 *
	 * Ownership is recorded only where the write verifiably landed. A partial failure therefore
	 * leaves no claim of ownership behind, so the next run retries instead of treating an
	 * unwritten declaration as V4-managed. Entries whose class no longer exists are dropped,
	 * except tombstones for classes that still exist.
	 *
	 * @param array<int,array>    $plan
	 * @param array<string,array> $verified Class items read back after the write.
	 * @param array<string,array> $manifest
	 * @return array{manifest:array<string,array>,recorded:int,unverified:array<int,string>}
	 */
	public function reconcile( array $plan, array $verified, array $manifest ): array {
		$recorded = 0;
		$unverified = [];

		foreach ( $plan as $entry ) {
			$class_id = (string) ( $entry['class_id'] ?? '' );
			$key      = (string) ( $entry['key'] ?? '' );
			$item     = is_array( $verified[ $class_id ] ?? null ) ? $verified[ $class_id ] : null;

			if ( null === $item ) {
				$unverified[] = $key;
				continue;
			}

			$actual = null;
			foreach ( (array) ( $item['variants'] ?? [] ) as $variant ) {
				if ( is_array( $variant ) && self::variant_key( $class_id, $variant ) === $key ) {
					$actual = $this->existing_font_family( $variant );
					break;
				}
			}

			if ( 'remove' === ( $entry['action'] ?? '' ) ) {
				if ( null !== $actual ) {
					$unverified[] = $key;
					continue;
				}
				unset( $manifest[ $key ] );
				$recorded++;
				continue;
			}

			if ( $actual !== ( $entry['value'] ?? null ) ) {
				$unverified[] = $key;
				continue;
			}

			$manifest[ $key ] = [
				'declaration' => (string) $entry['value'],
				'token'       => (string) ( $entry['token'] ?? '' ),
				'status'      => self::STATUS_MANAGED,
			];
			$recorded++;
		}

		return [ 'manifest' => $manifest, 'recorded' => $recorded, 'unverified' => $unverified ];
	}

	/**
	 * Turn "the user deleted our declaration" into a tombstone.
	 *
	 * Run against the CURRENT class data before planning: a managed entry whose declaration has
	 * vanished from Elementor was removed by someone else, and must not be recreated.
	 *
	 * NOT A DELETION: V4'S OWN REWRITE. A class write replaces the variants its CSS defines,
	 * rebuilding their custom_css from that CSS -- which never carries the generated fallback, as
	 * it exists only in Elementor. So after a shipped class is restored the
	 * declaration is gone for a reason that is not the user's. `$rewritten` names the variants
	 * the write in this same save replaced; those stay managed and the plan writes the fallback
	 * back. An entry that is ALREADY opted out stays opted out, and a declaration removed from any
	 * variant the write did not replace is still a user deletion.
	 *
	 * NOT A DELETION EITHER: A REPAIR THAT NEVER FINISHED. A write that replaced a variant whose repair then did
	 * not run to the end (the host's time limit stopped the request, or Elementor refused the repair's own write)
	 * leaves the declaration missing with no deletion behind it. The caller therefore also passes the variants
	 * earlier class writes replaced and no repair has settled yet (Global_Classes_Service remembers them), not only
	 * this save's.
	 *
	 * @param array<string,array> $items
	 * @param array<string,array> $manifest
	 * @param string[]            $rewritten Variant keys (variant_key()) replaced by V4 in this save.
	 * @return array{manifest:array<string,array>,tombstoned:array<int,string>}
	 */
	public function tombstone_user_deletions( array $items, array $manifest, array $rewritten = [] ): array {
		$tombstoned = [];
		$seen = [];
		$rewritten = array_fill_keys( array_map( 'strval', $rewritten ), true );

		foreach ( $items as $class_id => $item ) {
			if ( ! is_string( $class_id ) || ! is_array( $item ) ) {
				continue;
			}

			foreach ( (array) ( $item['variants'] ?? [] ) as $variant ) {
				if ( ! is_array( $variant ) ) {
					continue;
				}

				$key = self::variant_key( $class_id, $variant );
				$seen[ $key ] = true;
				$entry = is_array( $manifest[ $key ] ?? null ) ? $manifest[ $key ] : null;

				if ( ! $entry || self::STATUS_MANAGED !== ( $entry['status'] ?? '' ) ) {
					continue;
				}

				if ( null === $this->existing_font_family( $variant ) && empty( $rewritten[ $key ] ) ) {
					$manifest[ $key ]['status'] = self::STATUS_OPTED_OUT;
					$tombstoned[] = $key;
				}
			}
		}

		// A manifest entry whose variant no longer exists is stale; drop it. Tombstones for
		// still-present variants are kept above.
		foreach ( array_keys( $manifest ) as $key ) {
			if ( empty( $seen[ $key ] ) ) {
				unset( $manifest[ $key ] );
			}
		}

		return [ 'manifest' => $manifest, 'tombstoned' => $tombstoned ];
	}

	/**
	 * Where a recorded opt-out and Elementor's stored state disagree.
	 *
	 * A tombstone says the operator deleted a generated declaration and does not want it back.
	 * `tombstone_user_deletions()` above creates them; nothing removes them, and nothing checks
	 * whether the thing they suppress is actually gone. It can come back: on this repository's own
	 * evidence site a partial settings write erased the manifest, the next save recreated all 37
	 * declarations, and restoring the settings bytes put the tombstones back while leaving the
	 * declarations in place. Neither side is wrong on its own; together they contradict, and the
	 * repair plans nothing in either direction because a tombstoned entry is left alone.
	 *
	 * READ-ONLY, AND IDENTITY-EXACT. Nothing here writes. A conflict is reported only when the
	 * SAME class id, breakpoint and state carry the property the tombstone suppresses -- no
	 * counting, no prefix or substring matching, no inference from totals. `font-family` is the
	 * only property this repair ever manages, so it is the only property that can be suppressed.
	 *
	 * The three neighbouring states are deliberately not conflicts:
	 *   - a tombstone whose class or variant no longer exists is stale, not contradicted;
	 *   - a variant whose custom_css exists but cannot be decoded is UNREADABLE, reported
	 *     separately, because "no font-family found" and "could not look" are different facts;
	 *   - a variant carrying other declarations and no font-family is ordinary custom CSS.
	 *
	 * @param array<string,array> $items    Elementor class items, keyed by class id.
	 * @param array<string,array> $manifest The stored ownership manifest.
	 * @return array{conflicts:array<int,array>,checked:int,stale:int,unreadable:array<int,array>}
	 */
	public function detect_tombstone_conflicts( array $items, array $manifest ): array {
		$conflicts  = [];
		$unreadable = [];
		$checked    = 0;
		$seen       = [];

		foreach ( $items as $class_id => $item ) {
			if ( ! is_string( $class_id ) || ! is_array( $item ) ) {
				continue;
			}

			foreach ( (array) ( $item['variants'] ?? [] ) as $variant ) {
				if ( ! is_array( $variant ) ) {
					continue;
				}

				$key = self::variant_key( $class_id, $variant );
				$seen[ $key ] = true;
				$entry = is_array( $manifest[ $key ] ?? null ) ? $manifest[ $key ] : null;

				if ( ! $entry || self::STATUS_OPTED_OUT !== ( $entry['status'] ?? '' ) ) {
					continue;
				}

				++$checked;

				$identity = [
					'class_id'   => $class_id,
					'label'      => is_string( $item['label'] ?? null ) ? $item['label'] : $class_id,
					'property'   => 'font-family',
					'breakpoint' => (string) ( $variant['meta']['breakpoint'] ?? '' ),
					'state'      => null === ( $variant['meta']['state'] ?? null ) ? '' : (string) $variant['meta']['state'],
				];

				$raw = $variant['custom_css']['raw'] ?? null;
				$has_block = is_string( $raw ) && '' !== $raw;

				if ( $has_block && ! $this->custom_css_is_readable( $variant ) ) {
					$unreadable[] = $identity;
					continue;
				}

				if ( null !== $this->existing_font_family( $variant ) ) {
					$conflicts[] = $identity;
				}
			}
		}

		$stale = 0;

		foreach ( $manifest as $key => $entry ) {
			if ( empty( $seen[ $key ] ) && is_array( $entry ) && self::STATUS_OPTED_OUT === ( $entry['status'] ?? '' ) ) {
				++$stale;
			}
		}

		return [ 'conflicts' => $conflicts, 'checked' => $checked, 'stale' => $stale, 'unreadable' => $unreadable ];
	}

	/**
	 * Could this variant's custom_css be decoded at all?
	 *
	 * Separated from `existing_font_family()` because that method answers null for both "there is
	 * no font-family here" and "this block could not be read", and a contradiction report must
	 * not treat the second as the first.
	 */
	private function custom_css_is_readable( array $variant ): bool {
		$raw = $variant['custom_css']['raw'] ?? null;

		if ( ! is_string( $raw ) || '' === $raw ) {
			return true;
		}

		if ( ! class_exists( '\\Elementor\\Utils' ) || ! method_exists( '\\Elementor\\Utils', 'decode_string' ) ) {
			return false;
		}

		$decoded = \Elementor\Utils::decode_string( $raw, '' );

		return is_string( $decoded ) && '' !== $decoded;
	}

	/**
	 * Settle the opt-outs Verify reports as conflicts (detect_tombstone_conflicts()), for the named classes only.
	 * Computes only; writes nothing.
	 *
	 * 'keep': the declaration Elementor holds stays. When it is exactly the one V4 Studio recorded generating, the
	 *   entry goes back to managed, so the repair keeps it up to date again. When it is anything else, the entry is
	 *   dropped: the declaration is the owner's own, and V4 Studio neither claims nor suppresses it.
	 * 'remove': the declaration is removed from Elementor (the returned plan, applied by the caller through
	 *   apply_to_variant()), and the opt-out stays, so the repair does not write it back.
	 *
	 * Only an opted-out variant of a named class that holds a font-family is touched: every other entry, class and
	 * variant is left exactly as it is.
	 *
	 * @param array<string,array> $items     Elementor class items, keyed by class id.
	 * @param array<string,array> $manifest  The stored ownership manifest.
	 * @param string[]            $class_ids The classes to settle.
	 * @param string              $choice    'keep' or 'remove'.
	 * @return array{manifest:array<string,array>,plan:array<int,array>,resolved:array<int,string>}
	 */
	public function resolve_tombstone_conflicts( array $items, array $manifest, array $class_ids, string $choice ): array {
		$plan     = [];
		$resolved = [];
		$scope    = array_fill_keys( array_map( 'strval', $class_ids ), true );

		if ( 'keep' !== $choice && 'remove' !== $choice ) {
			return [ 'manifest' => $manifest, 'plan' => [], 'resolved' => [] ];
		}

		foreach ( $items as $class_id => $item ) {
			if ( ! is_string( $class_id ) || empty( $scope[ $class_id ] ) || ! is_array( $item ) ) {
				continue;
			}

			foreach ( (array) ( $item['variants'] ?? [] ) as $index => $variant ) {
				if ( ! is_array( $variant ) ) {
					continue;
				}

				$key   = self::variant_key( $class_id, $variant );
				$entry = is_array( $manifest[ $key ] ?? null ) ? $manifest[ $key ] : null;

				if ( ! $entry || self::STATUS_OPTED_OUT !== ( $entry['status'] ?? '' ) || ! $this->custom_css_is_readable( $variant ) ) {
					continue;
				}

				$existing = $this->existing_font_family( $variant );

				if ( null === $existing ) {
					continue;
				}

				if ( 'remove' === $choice ) {
					$plan[] = [ 'action' => 'remove', 'class_id' => $class_id, 'index' => $index, 'key' => $key, 'reason' => 'opted_out' ];
				} elseif ( $existing === ( $entry['declaration'] ?? null ) ) {
					$manifest[ $key ]['status'] = self::STATUS_MANAGED;
				} else {
					unset( $manifest[ $key ] );
				}

				$resolved[] = $key;
			}
		}

		return [ 'manifest' => $manifest, 'plan' => $plan, 'resolved' => $resolved ];
	}
}
