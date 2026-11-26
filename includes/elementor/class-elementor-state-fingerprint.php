<?php
/**
 * A deterministic fingerprint of Elementor's ACTUAL stored design system.
 *
 * The retirement stamp used to hash only `classes_css . '|' . variables_css` — the two things
 * V4 owns. Retirement asserts the opposite: that ELEMENTOR now holds the design system. So the
 * stamp was hashing its input rather than its claim, and every Elementor-side change was
 * invisible to it. Observed on the reference install: a per-group reset flattened variable
 * bindings on seven classes and rewrote kit order, and after `classes_css` was restored the gate
 * returned `retire=true` while those classes still held flattened literals.
 *
 * This class reads Elementor's storage directly rather than through the repository, for two
 * reasons. The repository's degraded `all()` path is keyed by class ID and collapses the
 * draft/published pair that exists for every class (747 records over 1369 posts on the reference
 * install), which is exactly the identity confusion the fingerprint must not inherit. And the
 * fingerprint must still work — or fail closed — on a build where those methods are absent.
 *
 * FAILS CLOSED. Any unreadable row, undecodable payload, missing kit or thrown exception
 * produces ok=false with a problem recorded. An empty problem list is only ever produced by a
 * complete successful read.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_State_Fingerprint {

	/**
	 * Canonical-form version. Bump whenever the canonical form changes meaning, so a stamp
	 * written by an older build fails closed instead of comparing two different canonical forms
	 * and silently agreeing.
	 */
	/*
	 * The population this fingerprint covers. A stamp written under an older schema describes a
	 * different set of records, so the gate refuses it and the design system is verified once more
	 * — see Fallback_Retirement_Gate::attestation_matches(). Those one-time re-verifications are
	 * why the admin notice and its "Verify Now" action had to ship first.
	 *
	 *   1  every global class and every variable in the kit, whoever created them
	 *   2  classes and order narrowed to V4-owned ids
	 *   3  variables narrowed to the names V4 declares in variables_css
	 *
	 * 3 rather than reusing 2: a schema-2 stamp written before the variable narrowing covers a
	 * different variable population than one written after it, and installs already carry such
	 * stamps. Leaving the number alone would have let a stale stamp match by schema while
	 * describing something else, which is the exact confusion this constant exists to prevent.
	 */
	public const SCHEMA = 3;

	/*
	 * V4 creates every class it owns with a deterministic id: 'v4studio-' . substr( md5( label ),
	 * 0, 12 ). Elementor's own Classes UI issues `g-*` ids instead, so ownership is decidable from
	 * the id alone, with no list to keep in step.
	 */
	private const OWNED_ID_PREFIX = 'v4studio-';

	/**
	 * Labels of the variables V4 declares, or null when ownership could not be determined.
	 *
	 * Variables cannot be filtered the way classes are: Elementor issues every variable an
	 * `e-gv-*` id of its own, so there is no marker in the record saying who created it. The only
	 * evidence available is the label — V4 imports `--color-primary` from variables_css and
	 * Elementor stores it labelled `color-primary` — so the source is what decides ownership.
	 *
	 * NULL MEANS FAIL CLOSED, not "own nothing": if the caller cannot say what V4 declares, every
	 * variable is hashed, which is the pre-narrowing behaviour and errs towards keeping the
	 * fallback rather than retiring it on an unverified assumption.
	 *
	 * @var array<string, true>|null
	 */
	private $owned_variable_labels;

	/**
	 * @param array<int, string>|null $owned_variable_labels Variable names as declared in
	 *                                                       variables_css, with or without `--`.
	 */
	public function __construct( ?array $owned_variable_labels = null ) {
		if ( null === $owned_variable_labels ) {
			$this->owned_variable_labels = null;

			return;
		}

		$map = [];

		foreach ( $owned_variable_labels as $name ) {
			$name = ltrim( trim( (string) $name ), '-' );

			if ( '' !== $name ) {
				$map[ $name ] = true;
			}
		}

		$this->owned_variable_labels = $map;
	}

	private const CLASS_DATA_KEY = '_elementor_global_class_data';
	private const CLASS_ID_KEY   = '_elementor_global_class_id';
	private const ORDER_KEY      = '_elementor_global_classes_order';
	private const LABELS_KEY     = '_elementor_global_classes_labels';
	private const VARIABLES_KEY  = '_elementor_global_variables';

	/**
	 * Binding classification, derived from Elementor's stored shape alone.
	 *
	 * BOUND    a native `global-*-variable` reference.
	 * RETAINED the `var()` text preserved verbatim, which Elementor emits and resolves itself.
	 * LITERAL  neither — a resolved value.
	 *
	 * A literal that happens to equal a variable's current value is LITERAL, because nothing in
	 * the stored record references the variable. That is the point: it must not be mistaken for
	 * a binding just because the two are equal today.
	 */
	public const BOUND    = 'bound';
	public const RETAINED = 'retained';
	public const LITERAL  = 'literal';

	/**
	 * Labels of the V4-owned classes Elementor holds with content, collected by the last
	 * compute(). A by-product of the same read, never part of the hashed form: adding it to the
	 * fingerprint would change every stored stamp. See held_class_labels().
	 *
	 * @var array<string,true>
	 */
	private array $held_labels = [];

	private bool $held_complete = false;

	/**
	 * @return array{
	 *   ok:bool, schema:int, kit:int,
	 *   classes:string, variables:string, order:string,
	 *   counts:array<string,int>, problems:array<int,string>
	 * }
	 */
	public function compute( int $kit_id ): array {
		$problems = [];
		$this->held_labels   = [];
		$this->held_complete = false;

		try {
			$classes = $this->canonical_classes( $kit_id, $problems );
			$vars    = $this->canonical_variables( $kit_id, $problems );
			$order   = $this->canonical_order( $kit_id, $problems );
		} catch ( \Throwable $e ) {
			return $this->failed( $kit_id, [ 'Elementor state could not be read.' ] );
		}

		if ( ! empty( $problems ) ) {
			return $this->failed( $kit_id, $problems );
		}

		$this->held_complete = true;

		return [
			'ok'        => true,
			'schema'    => self::SCHEMA,
			'kit'       => $kit_id,
			'classes'   => hash( 'sha256', wp_json_encode( $classes['canonical'] ) ),
			'variables' => hash( 'sha256', wp_json_encode( $vars['canonical'] ) ),
			'order'     => hash( 'sha256', wp_json_encode( $order['canonical'] ) ),
			'counts'    => [
				'class_posts'   => $classes['count'],
				'variants'      => $classes['variants'],
				'bound'         => $classes['bound'],
				'retained'      => $classes['retained'],
				'literal'       => $classes['literal'],
				'custom_css'    => $classes['custom_css'],
				'variables'     => $vars['live'],
				'variables_all' => $vars['all'],
				'order_entries' => $order['count'],
			],
			'problems'  => [],
		];
	}

	/**
	 * The V4-owned classes Elementor currently holds, published and with content, by label.
	 *
	 * Null until a compute() has read every class record cleanly: a partial read must not be
	 * mistaken for "Elementor holds these and nothing else".
	 *
	 * @return array<int,string>|null
	 */
	public function held_class_labels(): ?array {
		return $this->held_complete ? array_keys( $this->held_labels ) : null;
	}

	private function failed( int $kit_id, array $problems ): array {
		return [
			'ok'        => false,
			'schema'    => self::SCHEMA,
			'kit'       => $kit_id,
			'classes'   => '',
			'variables' => '',
			'order'     => '',
			'counts'    => [],
			'problems'  => array_values( $problems ),
		];
	}

	/**
	 * Every class record, keyed by post_id so the draft/published pair is never collapsed.
	 */
	private function canonical_classes( int $kit_id, array &$problems ): array {
		global $wpdb;

		/*
		 * A direct, prepared query rather than WP_Query, and deliberately uncached.
		 *
		 * It joins postmeta to postmeta to pair each class record with its class id in one
		 * pass; WP_Query cannot express that join, and doing it as N meta lookups would be
		 * far slower than the query the sniff is warning about.
		 *
		 * Caching is refused on purpose. This builds the attestation fingerprint that decides
		 * whether Elementor still holds the verified design system. Serving it from a cache
		 * would let the fingerprint agree with a stale copy of Elementor's state -- which is
		 * precisely the failure the fingerprint exists to detect.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above: a join WP_Query cannot express, and caching would defeat the attestation.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, p.post_status, pm.meta_value AS data, cid.meta_value AS class_id
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 LEFT JOIN {$wpdb->postmeta} cid
				        ON cid.post_id = pm.post_id AND cid.meta_key = %s
				 WHERE pm.meta_key = %s
				 ORDER BY pm.post_id ASC",
				self::CLASS_ID_KEY,
				self::CLASS_DATA_KEY
			),
			ARRAY_A
		);

		if ( null === $rows ) {
			$problems[] = 'class records could not be read';

			return [ 'canonical' => [], 'count' => 0, 'variants' => 0, 'bound' => 0, 'retained' => 0, 'literal' => 0, 'custom_css' => 0 ];
		}

		$labels = $this->kit_labels( $kit_id, $problems );

		/*
		 * Positions are counted among V4-OWNED entries only, which is what makes the narrowing
		 * above actually hold. Indexing into the full kit order would leave every V4 class after
		 * an inserted third-party one carrying a shifted number, so the class hash would still
		 * move for a change this fingerprint has just declared it does not care about — the
		 * filter would be undone one line later, silently.
		 *
		 * Relative order is unaffected: dropping entries from a list cannot reorder the rest, so a
		 * genuine reordering of V4's own classes still changes these positions.
		 */
		$order = array_flip( $this->owned_order( $kit_id, $problems ) );

		$canonical = [];
		$variants = 0;
		$bound = 0;
		$retained = 0;
		$literal = 0;
		$custom = 0;

		foreach ( (array) $rows as $row ) {
			$post_id  = (int) $row['post_id'];
			$class_id = (string) ( $row['class_id'] ?? '' );

			/*
			 * Only what V4 owns.
			 *
			 * Retirement asserts one thing: Elementor holds the design system V4 imported. A class
			 * somebody else created does not falsify that, but hashing it made every such class
			 * invalidate the stamp — so a user adding one class in Elementor's own Classes UI, for
			 * any purpose anywhere on the site, silently turned the 105KB fallback back on with no
			 * V4 path able to notice or repair it. Observed on the reference install: three hours
			 * of fallback from one unrelated class.
			 *
			 * This narrows WHAT IS CLAIMED, it does not weaken the claim. Every V4-owned class is
			 * still hashed whole — variants, props, custom_css, label and order position — so any
			 * change to the design system itself still invalidates the stamp exactly as before.
			 */
			if ( 0 !== strpos( $class_id, self::OWNED_ID_PREFIX ) ) {
				/*
				 * Not hashed, but still HELD when Elementor renders it. Held is about the selector
				 * Elementor prints, not who owns the record: a V4 label living under another id (a
				 * paste, a re-created class) is printed by Elementor all the same, and a fallback copy
				 * loaded after it would beat that class's modifiers on source order (a dark variant
				 * re-served by the fallback would be overridden by its light base).
				 */
				$this->note_unowned_held( (string) ( $labels[ $class_id ] ?? '' ), $row );
				continue;
			}

			$decoded  = self::decode_stored_value( (string) $row['data'] );

			if ( ! is_array( $decoded ) ) {
				$decoded = json_decode( (string) $row['data'], true );
			}

			if ( ! is_array( $decoded ) ) {
				$problems[] = "class record on post {$post_id} is undecodable";
				continue;
			}

			$variant_forms = [];

			foreach ( (array) ( $decoded['variants'] ?? [] ) as $variant ) {
				if ( ! is_array( $variant ) ) {
					$problems[] = "class record on post {$post_id} has a non-array variant";
					continue;
				}

				$variants++;
				$props = [];

				foreach ( (array) ( $variant['props'] ?? [] ) as $prop => $value ) {
					$state = $this->classify( $value );

					if ( self::BOUND === $state ) {
						$bound++;
					} elseif ( self::RETAINED === $state ) {
						$retained++;
					} else {
						$literal++;
					}

					$props[ (string) $prop ] = [ $state, $this->canonical_value( $value ) ];
				}

				ksort( $props );

				$css = $this->decode_custom_css( $variant['custom_css'] ?? null, $post_id, $problems );

				if ( '' !== $css ) {
					$custom++;
				}

				$variant_forms[] = [
					/*
					 * A null state and the string 'null' are different records; var_export keeps
					 * them apart. This is canonical encoding, not leftover debug output.
					 *
					 * It is not swapped for wp_json_encode() -- which would also distinguish the
					 * two -- because the encoded value feeds the attestation fingerprint that is
					 * STORED in the retirement stamp. Changing the encoding changes every
					 * fingerprint, so stored stamps would stop matching and the fallback
					 * stylesheet would switch back on across existing installs.
					 */
					'breakpoint' => (string) ( $variant['meta']['breakpoint'] ?? '' ),
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- canonical encoding; see above.
					'state'      => var_export( $variant['meta']['state'] ?? null, true ),
					'props'      => $props,
					'custom_css' => $css,
				];
			}

			$label = (string) ( $labels[ $class_id ] ?? '' );

			// Held = Elementor renders it: published, with at least one prop or custom CSS
			// (the same test as Global_Classes_Service::is_empty_class_item()).
			if ( '' !== $label && 'publish' === (string) $row['post_status'] ) {
				foreach ( $variant_forms as $form ) {
					if ( ! empty( $form['props'] ) || '' !== $form['custom_css'] ) {
						$this->held_labels[ $label ] = true;
						break;
					}
				}
			}

			$canonical[] = [
				'post_id'  => $post_id,
				'status'   => (string) $row['post_status'],
				'class_id' => $class_id,
				'label'    => (string) ( $labels[ $class_id ] ?? '' ),
				'order'    => array_key_exists( $class_id, $order ) ? (int) $order[ $class_id ] : -1,
				'variants' => $variant_forms,
			];
		}

		return [
			'canonical'  => $canonical,
			'count'      => count( $canonical ),
			'variants'   => $variants,
			'bound'      => $bound,
			'retained'   => $retained,
			'literal'    => $literal,
			'custom_css' => $custom,
		];
	}

	/**
	 * Classify a stored prop value without consulting the source declaration.
	 */
	public function classify( $value ): string {
		if ( is_array( $value ) ) {
			$type = (string) ( $value['$$type'] ?? '' );

			if ( 0 === strpos( $type, 'global-' ) && false !== strpos( $type, 'variable' ) ) {
				return self::BOUND;
			}
		}

		$encoded = wp_json_encode( $value );

		if ( is_string( $encoded ) && false !== strpos( $encoded, 'var(' ) ) {
			return self::RETAINED;
		}

		return self::LITERAL;
	}

	/**
	 * Deterministic ordering of a stored value. Key order in a decoded array is an artifact of
	 * how it was written, not a meaning, so it is normalised; values are left exactly as stored.
	 */
	private function canonical_value( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$out = [];

		foreach ( $value as $k => $v ) {
			$out[ $k ] = $this->canonical_value( $v );
		}

		if ( ! array_is_list( $out ) ) {
			ksort( $out );
		}

		return $out;
	}

	/**
	 * custom_css is stored base64-encoded. Whitespace around declarations carries no meaning;
	 * declaration order does, so it is preserved.
	 */
	private function decode_custom_css( $custom_css, int $post_id, array &$problems ): string {
		if ( null === $custom_css || ( is_array( $custom_css ) && empty( $custom_css ) ) ) {
			return '';
		}

		$raw = is_array( $custom_css ) ? ( $custom_css['raw'] ?? '' ) : $custom_css;

		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}

		$decoded = base64_decode( $raw, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Elementor stores class custom CSS base64-encoded; this reads it, not obfuscation.

		if ( false === $decoded ) {
			// Not base64: Elementor has stored it verbatim on some builds. Use it as-is rather
			// than guessing, but record nothing — an unreadable payload is the failure case,
			// and this one is readable.
			$decoded = $raw;
		}

		if ( '' === trim( $decoded ) ) {
			return '';
		}

		$parts = array_values( array_filter( array_map( 'trim', explode( ';', $decoded ) ), static fn( string $p ): bool => '' !== $p ) );

		return implode( ';', array_map( static fn( string $p ): string => preg_replace( '/\s+/', ' ', $p ) ?? $p, $parts ) );
	}

	/** Decode legacy array/scalar metadata without instantiating PHP objects. */
	private static function decode_stored_value( string $raw ) {
		if ( ! is_serialized( $raw ) ) { return $raw; }
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- legacy WordPress metadata, classes explicitly disabled; HTTP imports are JSON only.
		return unserialize( trim( $raw ), [ 'allowed_classes' => false ] );
	}

	/**
	 * Record a class V4 does not own as held when Elementor renders it: published, with props or
	 * custom CSS. A record that cannot be decoded is simply not held; it is outside the attestation,
	 * so it is never a problem that blocks the read.
	 */
	private function note_unowned_held( string $label, array $row ): void {
		if ( '' === $label || 'publish' !== (string) $row['post_status'] ) {
			return;
		}

		$decoded = self::decode_stored_value( (string) $row['data'] );

		if ( ! is_array( $decoded ) ) {
			$decoded = json_decode( (string) $row['data'], true );
		}

		foreach ( (array) ( is_array( $decoded ) ? ( $decoded['variants'] ?? [] ) : [] ) as $variant ) {
			$css = is_array( $variant ) ? ( $variant['custom_css'] ?? null ) : null;

			if ( is_array( $variant ) && ( ! empty( $variant['props'] ) || ! empty( is_array( $css ) ? ( $css['raw'] ?? '' ) : $css ) ) ) {
				$this->held_labels[ $label ] = true;

				return;
			}
		}
	}

	private function kit_labels( int $kit_id, array &$problems ): array {
		$raw = get_post_meta( $kit_id, self::LABELS_KEY, true );

		if ( '' === $raw || null === $raw ) {
			$problems[] = 'kit labels are missing';

			return [];
		}

		$decoded = is_array( $raw ) ? $raw : self::decode_stored_value( (string) $raw );

		if ( ! is_array( $decoded ) ) {
			$decoded = json_decode( (string) $raw, true );
		}

		if ( ! is_array( $decoded ) ) {
			$problems[] = 'kit labels are undecodable';

			return [];
		}

		return (array) ( $decoded['labels'] ?? $decoded );
	}

	private function kit_order( int $kit_id, array &$problems ): array {
		$raw = get_post_meta( $kit_id, self::ORDER_KEY, true );

		if ( '' === $raw || null === $raw ) {
			$problems[] = 'kit order is missing';

			return [];
		}

		$decoded = is_array( $raw ) ? $raw : self::decode_stored_value( (string) $raw );

		if ( ! is_array( $decoded ) ) {
			$decoded = json_decode( (string) $raw, true );
		}

		if ( ! is_array( $decoded ) ) {
			$problems[] = 'kit order is undecodable';

			return [];
		}

		return array_values( (array) ( $decoded['order'] ?? $decoded ) );
	}

	/**
	 * The kit order, reduced to V4-owned ids for the same reason canonical_classes() is.
	 *
	 * The RELATIVE order of V4's classes is preserved, because filtering a list never reorders
	 * what remains — so a reordering of V4's own classes still moves this hash, while a
	 * third-party class appearing anywhere in the list no longer does.
	 */
	private function canonical_order( int $kit_id, array &$problems ): array {
		$owned = $this->owned_order( $kit_id, $problems );

		return [ 'canonical' => $owned, 'count' => count( $owned ) ];
	}

	/**
	 * The kit order with everything V4 does not own removed.
	 *
	 * One definition, used by both the class hash and the order hash, so the two cannot drift into
	 * disagreeing about which records are covered.
	 *
	 * @return array<int, string>
	 */
	private function owned_order( int $kit_id, array &$problems ): array {
		$owned = [];

		foreach ( $this->kit_order( $kit_id, $problems ) as $id ) {
			if ( 0 === strpos( (string) $id, self::OWNED_ID_PREFIX ) ) {
				$owned[] = (string) $id;
			}
		}

		return $owned;
	}

	/**
	 * Elementor variables, with bookkeeping timestamps dropped and deletion state kept.
	 */
	private function canonical_variables( int $kit_id, array &$problems ): array {
		$raw = get_post_meta( $kit_id, self::VARIABLES_KEY, true );

		if ( '' === $raw || null === $raw ) {
			$problems[] = 'kit variables are missing';

			return [ 'canonical' => [], 'live' => 0, 'all' => 0 ];
		}

		$decoded = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );

		if ( ! is_array( $decoded ) ) {
			$decoded = self::decode_stored_value( (string) $raw );
		}

		if ( ! is_array( $decoded ) ) {
			$problems[] = 'kit variables are undecodable';

			return [ 'canonical' => [], 'live' => 0, 'all' => 0 ];
		}

		$list = (array) ( $decoded['data'] ?? $decoded );
		$canonical = [];
		$live = 0;

		foreach ( $list as $id => $item ) {
			if ( ! is_array( $item ) ) {
				$problems[] = "variable {$id} is not a record";
				continue;
			}

			/*
			 * Only variables V4 declares, for the same reason classes are narrowed: a variable
			 * somebody else created in Elementor does not falsify the claim that Elementor holds
			 * V4's design system, but hashing it made every such variable invalidate the stamp.
			 *
			 * Deleting one of V4's OWN variables is still caught. This filters the list Elementor
			 * currently holds, so a declared variable that has gone missing simply stops appearing
			 * in the canonical set and the hash moves — and a soft-deleted one still matches by
			 * label, carrying its deleted flag into the hash.
			 */
			if ( null !== $this->owned_variable_labels
				&& ! isset( $this->owned_variable_labels[ (string) ( $item['label'] ?? '' ) ] ) ) {
				continue;
			}

			$deleted = ! empty( $item['deleted_at'] ) || ! empty( $item['deleted'] );

			if ( ! $deleted ) {
				$live++;
			}

			/*
			 * `updated_at`, `created_at`, `sync_to_v3` and the container's `watermark` are
			 * bookkeeping: they move without the design system changing, so hashing them would
			 * make the gate flap. `deleted_at` is reduced to a boolean for the same reason —
			 * WHETHER a variable is deleted is semantic, WHEN is not.
			 */
			$canonical[] = [
				'id'      => (string) $id,
				'label'   => (string) ( $item['label'] ?? '' ),
				'type'    => (string) ( $item['type'] ?? '' ),
				'value'   => $this->canonical_value( $item['value'] ?? null ),
				'order'   => isset( $item['order'] ) ? (int) $item['order'] : -1,
				'deleted' => $deleted,
			];
		}

		usort( $canonical, static fn( array $a, array $b ): int => strcmp( $a['id'], $b['id'] ) );

		return [ 'canonical' => $canonical, 'live' => $live, 'all' => count( $canonical ) ];
	}
}
