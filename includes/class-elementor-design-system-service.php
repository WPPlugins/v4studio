<?php
/**
 * Elementor V4 design-system integration layer.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_Design_System_Service {

	/**
	 * Settings key: classes an earlier V4 Studio release left in Elementor, recognised by
	 * Default_Design_System::recognise_earlier_releases() (fix list item 9). class name => [ releases, record ].
	 */
	public const EARLIER_RELEASE_CLASSES = 'earlier_release_classes';
	use Font_Name_Helper;
	use CSS_Token_Helpers;

	/**
	 * Collaborators, created on first use so the service keeps its existing
	 * zero-argument constructor and construction cost.
	 *
	 * @var Atomic_Property_Mapper|null
	 */
	private $atomic_mapper = null;

	private function atomic_mapper(): Atomic_Property_Mapper {
		if ( null === $this->atomic_mapper ) {
			$this->atomic_mapper = new Atomic_Property_Mapper(
				function ( $id, $item ) {
					// Resolved at call time: Global_Classes_Service needs the mapper, and the
					// mapper needs this validator. Binding eagerly would recurse.
					return $this->global_classes_service()->is_valid_elementor_class_item( $id, $item );
				},
				\Closure::fromCallable( [ $this->variables_service(), 'scalar_value_from_elementor_item' ] )
			);
		}

		return $this->atomic_mapper;
	}

	/**
	 * @var Atomic_Conversion_Adapter|null
	 */
	private $atomic_adapter = null;

	/**
	 * Elementor's own converter first, the V4 mapper for whatever it leaves over.
	 *
	 * Neither is a superset of the other, so this is deliberately the union rather than a
	 * replacement — see Atomic_Conversion_Adapter for the measurements.
	 */
	private function atomic_adapter(): Atomic_Conversion_Adapter {
		if ( null === $this->atomic_adapter ) {
			$this->atomic_adapter = new Atomic_Conversion_Adapter( $this->atomic_mapper() );
		}

		return $this->atomic_adapter;
	}

	/**
	 * @var Fallback_Retirement_Gate|null
	 */
	private $fallback_gate = null;

	/**
	 * The gate deciding, per context, whether the static fallback may be retired.
	 */
	public function fallback_retirement_gate(): Fallback_Retirement_Gate {
		if ( null === $this->fallback_gate ) {
			$this->fallback_gate = new Fallback_Retirement_Gate(
				fn() => $this->get_status(),
				fn() => Plugin::get_settings()
			);
		}

		return $this->fallback_gate;
	}

	/**
	 * Re-verify that Elementor holds the current design system, and record the result.
	 *
	 * This is what moves the gate from "not verified" to "retire". It is deliberately explicit
	 * rather than something the gate runs itself: reading back every class on every page load
	 * would be absurd, and a stamp keyed by the source hash means an edit invalidates it
	 * automatically instead of relying on a one-time marker that could go stale.
	 *
	 * @return array{ok:bool,reason:string,problems:string[]}
	 */
	public function verify_and_stamp_fallback_retirement(): array {
		$verification = $this->verify_design_system_in_elementor( true );
		$problems     = $verification['problems'];
		$gate         = $this->fallback_retirement_gate();

		/*
		 * A gate that THREW during this request is not a gate that decided. Surfacing it here
		 * stops a swallowed exception from being mistaken for a clean run.
		 */
		foreach ( Base_Plugin::fallback_gate_errors() as $context => $reason ) {
			$problems[] = sprintf(
				/* translators: 1: context, 2: reason. */
				__( 'The retirement gate failed to evaluate for %1$s: %2$s', 'v4studio' ),
				$context,
				$reason
			);
		}

		/*
		 * Binding integrity is part of the gate, not a separate concern. Value verification
		 * cannot see a lost binding — a flattened literal equals its token's value on the day
		 * it is written — so without this the stamp can read ok=true while the design system
		 * has stopped tracking its variables.
		 */
		$bindings = $this->audit_variable_bindings_now();
		$problems = array_merge( $problems, $bindings['problems'] );

		/*
		 * A recorded opt-out contradicted by what Elementor actually stores is an unhealthy
		 * attestation, not a cosmetic mismatch: the stamp would otherwise certify a design system
		 * whose rendered state disagrees with a decision the operator made and the plugin recorded.
		 * Neither side is corrected here — see audit_font_stack_tombstones_now().
		 */
		$tombstones = $this->audit_font_stack_tombstones_now();
		$problems   = array_merge( $problems, $tombstones['problems'] );

		$stamp = $gate->build_stamp( $problems );

		/*
		 * Classes an earlier V4 Studio release left in Elementor, still held exactly as recognised (fix list item 9):
		 * Verify left them out, and the Classes card counts them as optional updates. Recorded only when there are some.
		 */
		$earlier = $this->recognised_earlier_classes();

		if ( ! empty( $earlier ) ) {
			$stamp['earlier_release_classes'] = array_keys( $earlier );
		}

		/*
		 * The classes those conflicts are on, by name, for the Classes card's Keep It / Remove It (the owner settles
		 * them; resolve_font_optout_conflicts()). Recorded only when there are some, so every other stamp is unchanged.
		 */
		$optouts = [];

		foreach ( (array) ( $tombstones['conflicts'] ?? [] ) as $conflict ) {
			$optouts[ (string) ( $conflict['label'] ?? '' ) ] = (string) ( $conflict['class_id'] ?? '' );
		}

		unset( $optouts[''] );

		if ( ! empty( $optouts ) ) {
			$stamp['font_optout_conflicts'] = [ 'classes' => $optouts ];
		}

		$removals = $this->elementor_removals( $verification, $bindings, $problems );

		if ( ! empty( $removals['classes'] ) ) {
			$stamp['elementor_removals'] = $removals;
		}

		/*
		 * Evidence recorded WITH the stamp, so a later reader can tell what was actually
		 * checked rather than trusting a bare boolean. A stamp with zero classes or zero
		 * variables verified is not a pass — that is what an unreadable store looks like.
		 */
		$stamp['elementor_version'] = defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '';
		$stamp['classes_verified']  = (int) $verification['classes_verified'];
		// How many V4 Studio classes Elementor does not hold: the Classes card's "N missing" state after a Verify.
		$stamp['classes_missing']   = count( (array) ( $verification['missing_labels'] ?? [] ) );
		$stamp['variants_verified'] = (int) $verification['variants_verified'];
		$stamp['variables_verified'] = (int) $verification['variables_verified'];
		$stamp['custom_css_blocks_verified'] = (int) $verification['custom_css_verified'];

		/*
		 * The native provider layers, recorded separately so a reader can tell WHICH one failed.
		 * `variables_verified` alone cannot: it is one number for "expected, valued, listed and
		 * emitted", and a stamp that only carries the total leaves a later reader guessing whether
		 * a variable was missing from Elementor entirely or merely never emitted.
		 */
		$stamp['variables_expected'] = (int) $verification['variables_expected'];
		$stamp['variables_listed']   = (int) $verification['variables_listed'];
		$stamp['variables_emitted']  = (int) $verification['variables_emitted'];
		$stamp = array_merge( $stamp, $bindings['counts'], $tombstones['counts'] );

		if ( ! empty( $stamp['ok'] ) && ( 0 === $stamp['classes_verified'] || 0 === $stamp['variables_verified'] ) ) {
			$stamp['ok']     = false;
			$stamp['reason'] = __( 'Nothing was actually verified, so the result is treated as unconfirmed.', 'v4studio' );
		}

		/*
		 * Stated independently of the problem list rather than relying on it. The counts are
		 * the evidence a later reader has; if they say a binding was flattened or missing, the
		 * stamp must not say ok — whatever else happened while assembling the problem list.
		 * A literal that currently equals its variable's value is a flattened binding here,
		 * exactly as it is everywhere else in this area.
		 */
		if ( ! empty( $stamp['ok'] )
			&& ( $stamp['binding_literal'] > 0 || $stamp['binding_absent'] > 0 || 0 === $stamp['binding_expected'] ) ) {
			$stamp['ok']     = false;
			$stamp['reason'] = __( 'One or more design-system declarations no longer resolve through their variable, so the fallback stylesheet stays active.', 'v4studio' );
		}

		$settings    = Plugin::get_settings();
		$last_import = is_array( $settings['last_import'] ?? null ) ? $settings['last_import'] : [];
		$last_import[ Fallback_Retirement_Gate::STAMP_KEY ] = $stamp;
		$settings['last_import'] = $last_import;
		Plugin::update_settings( $settings );

		return [
			'ok'       => ! empty( $stamp['ok'] ),
			'reason'   => (string) ( $stamp['reason'] ?? '' ),
			'problems' => $problems,
			'stamp'    => $stamp,
		];
	}

	/**
	 * Variant-aware binding audit of the whole design system.
	 *
	 * WHY THE STAMP NEEDS THIS
	 * `verify_design_system_in_elementor()` asks whether the stored VALUE matches what was
	 * expected. That question cannot see a lost binding: a flattened literal equals its token's
	 * value at the moment it was written and only diverges later, when someone changes the
	 * variable and this one consumer silently does not move. So the stamp could — and did —
	 * report ok=true while the binding audit was failing. This closes that gap.
	 *
	 * FAILS CLOSED. Unreadable source, unreadable storage, an unresolvable variant identity, or
	 * an audit that examined nothing are all problems. "Could not check" is never "verified".
	 *
	 * @return array{problems:string[],counts:array<string,int>}
	 */
	/**
	 * Does any recorded opt-out contradict what Elementor currently stores?
	 *
	 * READ-ONLY. Nothing here writes a class, a manifest, a setting, a stamp or a cache, and two
	 * consecutive calls return the same answer and move nothing.
	 *
	 * Reported rather than repaired, deliberately. Deleting the native declaration would undo an
	 * operator edit they may since have wanted; dropping the tombstone would silently consent to a
	 * declaration they explicitly removed. Both are the operator's call, so this names the class
	 * and the property and stops.
	 *
	 * Fails closed. An unreadable manifest or an unreadable class store is reported as a problem,
	 * because "no conflicts found" and "could not look" must not produce the same stamp.
	 *
	 * @return array{problems:array<int,string>,counts:array<string,int>,conflicts?:array<int,array>} conflicts: the identities, when the audit ran.
	 */
	public function audit_font_stack_tombstones_now(): array {
		$counts = [
			'tombstones_checked'   => 0,
			'tombstone_conflicts'  => 0,
			'tombstones_stale'     => 0,
			'tombstones_unreadable' => 0,
		];

		$settings = Plugin::get_settings();
		$manifest = $settings[ Font_Stack_Repair::MANIFEST_KEY ] ?? null;

		if ( ! is_array( $manifest ) ) {
			return [
				'problems' => [ __( 'The font fallback ownership record could not be read, so recorded opt-outs are unverified.', 'v4studio' ) ],
				'counts'   => $counts,
			];
		}

		/*
		 * A malformed entry is not skipped. The manifest is the only record of what the operator
		 * opted out of, and an entry that cannot be interpreted might be a tombstone -- treating
		 * it as absent would report "healthy" for a state nobody checked.
		 */
		foreach ( $manifest as $key => $entry ) {
			if ( ! is_string( $key ) || ! is_array( $entry ) || ! isset( $entry['status'] ) || ! is_string( $entry['status'] ) ) {
				return [
					'problems' => [ __( 'The font fallback ownership record is malformed, so recorded opt-outs are unverified.', 'v4studio' ) ],
					'counts'   => $counts,
				];
			}
		}

		$stored = $this->global_classes_service()->get_existing_global_classes();

		if ( null === $stored || ! is_array( $stored['items'] ?? null ) ) {
			return [
				'problems' => [ __( 'Elementor class storage could not be read, so recorded opt-outs are unverified.', 'v4studio' ) ],
				'counts'   => $counts,
			];
		}

		$found = ( new Font_Stack_Repair() )->detect_tombstone_conflicts( $stored['items'], $manifest );

		$counts['tombstones_checked']    = (int) $found['checked'];
		$counts['tombstone_conflicts']   = count( $found['conflicts'] );
		$counts['tombstones_stale']      = (int) $found['stale'];
		$counts['tombstones_unreadable'] = count( $found['unreadable'] );

		$problems = [];

		if ( ! empty( $found['unreadable'] ) ) {
			$problems[] = sprintf(
				/* translators: 1: number of class variants, 2: comma-separated example list. */
				_n(
					'%1$d stored style block could not be read, so a recorded opt-out could not be checked: %2$s',
					'%1$d stored style blocks could not be read, so recorded opt-outs could not be checked: %2$s',
					count( $found['unreadable'] ),
					'v4studio'
				),
				count( $found['unreadable'] ),
				$this->describe_tombstone_examples( $found['unreadable'] )
			);
		}

		if ( ! empty( $found['conflicts'] ) ) {
			$problems[] = sprintf(
				/*
				 * translators: 1: number of conflicts, 2: comma-separated example list.
				 * The singular carries %1$d too: some languages use the singular form for numbers
				 * other than 1, and a singular without the number would print the wrong count there.
				 */
				_n(
					'%1$d saved opt-out conflicts with a declaration currently stored in Elementor. Review the named class and property before verifying again: %2$s',
					'%1$d saved opt-outs conflict with declarations currently stored in Elementor. Review the named classes and properties before verifying again: %2$s',
					count( $found['conflicts'] ),
					'v4studio'
				),
				count( $found['conflicts'] ),
				$this->describe_tombstone_examples( $found['conflicts'] )
			);
		}

		return [ 'problems' => $problems, 'counts' => $counts, 'conflicts' => $found['conflicts'] ];
	}

	/**
	 * A bounded, non-disclosing example list: class label and property only.
	 *
	 * Never the declaration body. A custom_css block can hold anything the operator wrote, and a
	 * verification message is not the place to reproduce it.
	 */
	private function describe_tombstone_examples( array $entries ): string {
		$limit = 3;
		$shown = [];

		foreach ( array_slice( $entries, 0, $limit ) as $entry ) {
			$label = (string) ( $entry['label'] ?? '' );
			$state = (string) ( $entry['state'] ?? '' );
			$where = '' === $state ? '' : ' (' . $state . ')';
			$shown[] = sprintf( '.%s%s -> %s', $label, $where, (string) ( $entry['property'] ?? '' ) );
		}

		$text = implode( ', ', $shown );

		if ( count( $entries ) > $limit ) {
			$text .= sprintf(
				/* translators: %d: how many further entries are not listed. */
				__( ', and %d more', 'v4studio' ),
				count( $entries ) - $limit
			);
		}

		return $text;
	}

	/**
	 * When more than this share of the classes V4 Studio expects is missing from Elementor, the install did not
	 * finish (or Elementor's class store was replaced); nobody removed them one by one. Keep Elementor's Version is
	 * then not offered: Add Missing or Restore Shipped Classes puts them back. A share of the site's own classes,
	 * so the same rule holds however many classes a site has.
	 */
	private const UNFINISHED_INSTALL_SHARE = 0.5;

	/**
	 * What Verify found missing because it was removed on Elementor's side: a V4 Studio class Elementor no longer
	 * holds, a state (variant) it no longer stores, or a property with a variable binding it no longer stores.
	 * Built from the same evidence as the stamp, so it names exactly what Verify reported and nothing else.
	 *
	 * `only` is true when these removals are the whole reason Verify failed. It is never true for a store that
	 * holds no V4 Studio class, or one missing most of them (UNFINISHED_INSTALL_SHARE): those are not removals.
	 *
	 * @param array    $verification verify_design_system_in_elementor( true ).
	 * @param array    $bindings     audit_variable_bindings_now().
	 * @param string[] $problems     Every problem the stamp was built from.
	 * @return array{classes:array<string,array>,only:bool}
	 */
	private function elementor_removals( array $verification, array $bindings, array $problems ): array {
		$missing = array_values( array_filter( (array) ( $verification['missing_labels'] ?? [] ), 'is_string' ) );
		$held      = (int) ( $verification['classes_verified'] ?? 0 );
		$plausible = $held > 0 && count( $missing ) <= ( $held + count( $missing ) ) * self::UNFINISHED_INSTALL_SHARE;
		$classes = [];

		if ( $plausible ) {
			foreach ( $missing as $label ) {
				$classes[ $label ] = [ 'whole' => true, 'variants' => [] ];
			}
		}

		foreach ( (array) ( $bindings['absent'] ?? [] ) as $row ) {
			$label = (string) ( $row['class'] ?? '' );

			if ( '' === $label || ! empty( $classes[ $label ]['whole'] ) ) {
				continue;
			}

			$key = (string) ( $row['variant'] ?? '' );
			$classes[ $label ] = $classes[ $label ] ?? [ 'whole' => false, 'variants' => [] ];
			$classes[ $label ]['variants'][ $key ] = $classes[ $label ]['variants'][ $key ] ?? [ 'whole' => false, 'properties' => [] ];

			if ( 'variant not stored' === ( $row['reason'] ?? '' ) ) {
				$classes[ $label ]['variants'][ $key ]['whole'] = true;
			} else {
				$classes[ $label ]['variants'][ $key ]['properties'][] = (string) ( $row['property'] ?? '' );
			}
		}

		$explained = array_merge(
			$plausible && '' !== ( $verification['missing_problem'] ?? '' ) ? [ (string) $verification['missing_problem'] ] : [],
			(array) ( $bindings['absent_problems'] ?? [] )
		);
		$others = array_diff( $problems, $explained );

		ksort( $classes );

		return [
			'classes' => $classes,
			'only'    => ! empty( $classes ) && empty( $others ),
		];
	}

	/**
	 * One line per class for a removal record: `link-inverse (:focus)`, `button-text (padding)`, `badge-base`.
	 *
	 * @return array<string,string> label => description.
	 */
	public static function describe_elementor_removals( array $classes ): array {
		$out = [];

		foreach ( $classes as $label => $removal ) {
			$parts = [];

			foreach ( empty( $removal['whole'] ) ? (array) ( $removal['variants'] ?? [] ) : [] as $key => $variant ) {
				$identity = Variable_Binding::split_variant_key( (string) $key );
				$where    = trim( ( 'desktop' === $identity['breakpoint'] ? '' : $identity['breakpoint'] ) . ' ' . ( Variable_Binding::STATE_BASE === $identity['state'] ? '' : ':' . $identity['state'] ) );
				$what     = empty( $variant['whole'] ) ? implode( ', ', array_unique( (array) ( $variant['properties'] ?? [] ) ) ) : '';
				$parts[]  = trim( $where . ( '' !== $where && '' !== $what ? ' ' : '' ) . $what );
			}

			$parts = array_filter( $parts );
			$out[ (string) $label ] = (string) $label . ( $parts ? ' (' . implode( '; ', $parts ) . ')' : '' );
		}

		return $out;
	}

	/**
	 * The class source with what Elementor removed taken out, for the classes named in $classes and nothing else.
	 *
	 * Edits the text in place rather than rebuilding it, so every other rule, comment and byte stays as it was:
	 *  - a whole class: every rule of that class, in any media block;
	 *  - a whole variant: the rules of that breakpoint and state;
	 *  - properties: those declarations from the variant's rules; a rule left with no declaration goes too.
	 * A media block left with no rule is removed.
	 *
	 * @param array<string,array> $classes A removal record's `classes`, narrowed to the classes to take out.
	 */
	public static function classes_css_without( string $css, array $classes, CSS_Parser $parser ): string {
		if ( empty( $classes ) ) {
			return $css;
		}

		$edits = [];

		foreach ( self::class_rule_spans( $css ) as $rule ) {
			preg_match( '/^\.([a-zA-Z_-][a-zA-Z0-9_-]*)(?::([a-zA-Z][a-zA-Z0-9-]*))?$/', $rule['selector'], $parts );
			$label = (string) ( $parts[1] ?? '' );

			if ( '' === $label || ! isset( $classes[ $label ] ) ) {
				continue;
			}

			$removal = $classes[ $label ];

			if ( ! empty( $removal['whole'] ) ) {
				$edits[] = [ $rule['start'], $rule['end'], '' ];
				continue;
			}

			// The breakpoint as the parser reads this rule's media query, so the key matches the audit's.
			$probe = '' === $rule['media'] ? $rule['selector'] . ' {}' : '@media ' . $rule['media'] . ' { ' . $rule['selector'] . ' {} }';
			$item  = (array) ( $parser->parse_classes( $probe )['items'][0] ?? [] );
			$key   = Variable_Binding::variant_key( $item['breakpoint'] ?? null, $parts[2] ?? null );
			$variant = $removal['variants'][ $key ] ?? null;

			if ( ! is_array( $variant ) ) {
				continue;
			}

			if ( ! empty( $variant['whole'] ) ) {
				$edits[] = [ $rule['start'], $rule['end'], '' ];
				continue;
			}

			$body = $rule['body'];

			foreach ( array_unique( (array) ( $variant['properties'] ?? [] ) ) as $property ) {
				$body = (string) preg_replace( '/\s*(?<![\w-])' . preg_quote( (string) $property, '/' ) . '\s*:[^;{}]*(?:;|(?=\s*$))/', '', $body );
			}

			if ( '' === trim( (string) preg_replace( '#/\*.*?\*/#s', '', $body ) ) ) {
				$edits[] = [ $rule['start'], $rule['end'], '' ];
			} elseif ( $body !== $rule['body'] ) {
				$edits[] = [ $rule['body_start'], $rule['body_start'] + strlen( $rule['body'] ), rtrim( $body ) . "\n" . $rule['indent'] ];
			}
		}

		usort( $edits, static fn( $a, $b ) => $b[0] <=> $a[0] );

		foreach ( $edits as [ $start, $end, $text ] ) {
			// A removed rule takes its line break with it, and the blank line after it when one is left before it.
			if ( '' === $text && "\n" === ( $css[ $end ] ?? '' ) ) {
				++$end;

				if ( "\n" === ( $css[ $end ] ?? '' ) && ( 0 === $start || "\n\n" === substr( $css, max( 0, $start - 2 ), min( 2, $start ) ) ) ) {
					++$end;
				}
			}

			$css = substr_replace( $css, $text, $start, $end - $start );
		}

		// A media block whose rules are all gone.
		return (string) preg_replace( '/^[ \t]*@media[^{]*\{\s*\}[ \t]*(?:\n(?:[ \t]*\n)?|$)/m', '', $css );
	}

	/**
	 * Every simple class rule in a class source, with where it sits: selector, media condition ('' at top level),
	 * the byte span of the rule (from its selector to its closing brace) and of its body. Public for
	 * Class_Update_Service::replace_in_source(), which swaps whole classes in place.
	 *
	 * @return array<int,array{selector:string,media:string,start:int,end:int,body:string,body_start:int,indent:string}>
	 */
	public static function class_rule_spans( string $css ): array {
		$rules  = [];
		$length = strlen( $css );
		$scan   = static function ( int $from, int $to, string $media ) use ( &$scan, &$rules, $css ): void {
			$cursor = $from;

			while ( $cursor < $to ) {
				$open = strpos( $css, '{', $cursor );

				if ( false === $open || $open >= $to ) {
					return;
				}

				$prelude = substr( $css, $cursor, $open - $cursor );
				// Skip comments ahead of the selector: the rule starts after the last one.
				$comment_end = strrpos( $prelude, '*/' );
				$lead        = false === $comment_end ? 0 : $comment_end + 2;
				$selector    = trim( substr( $prelude, $lead ) );
				$start       = $cursor + $lead + ( strlen( substr( $prelude, $lead ) ) - strlen( ltrim( substr( $prelude, $lead ) ) ) );

				if ( str_starts_with( $selector, '@' ) ) {
					$depth = 0;

					for ( $close = $open; $close < $to; $close++ ) {
						if ( '{' === $css[ $close ] ) {
							++$depth;
						} elseif ( '}' === $css[ $close ] && 0 === --$depth ) {
							break;
						}
					}

					if ( preg_match( '/^@media\s+(.*)$/is', $selector, $query ) ) {
						$scan( $open + 1, $close, trim( $query[1] ) );
					}

					$cursor = $close + 1;
					continue;
				}

				$close = strpos( $css, '}', $open );

				if ( false === $close || $close >= $to ) {
					return;
				}

				// A rule on a line of its own is removed with its indentation.
				$line_start = strrpos( substr( $css, 0, $start ), "\n" );
				$line_start = false === $line_start ? 0 : $line_start + 1;
				$before     = substr( $css, $line_start, $start - $line_start );
				$own_line   = '' === trim( $before );

				$rules[] = [
					'selector'   => $selector,
					'media'      => $media,
					'start'      => $own_line ? $line_start : $start,
					'end'        => $close + 1,
					'body'       => substr( $css, $open + 1, $close - $open - 1 ),
					'body_start' => $open + 1,
					'indent'     => $own_line ? $before : '',
				];

				$cursor = $close + 1;
			}
		};

		$scan( 0, $length, '' );

		return $rules;
	}

	public function audit_variable_bindings_now(): array {
		$counts = [
			'binding_expected' => 0,
			'binding_bound'    => 0,
			'binding_retained' => 0,
			'binding_literal'  => 0,
			'binding_absent'   => 0,
		];

		$settings = Plugin::get_settings();
		$css      = (string) ( $settings['classes_css'] ?? '' );

		if ( '' === trim( $css ) ) {
			return [
				'problems' => [ __( 'The class stylesheet could not be read, so variable bindings are unverified.', 'v4studio' ) ],
				'counts'   => $counts,
			];
		}

		$parsed = ( new CSS_Parser( new Validator() ) )->parse_classes( $css );
		$items  = (array) ( $parsed['items'] ?? [] );

		if ( empty( $items ) ) {
			return [
				'problems' => [ __( 'No class rules could be parsed from the stylesheet, so variable bindings are unverified.', 'v4studio' ) ],
				'counts'   => $counts,
			];
		}

		$source = Variable_Binding::source_by_variant( $items );

		$stored_classes = $this->global_classes_service()->get_existing_global_classes();

		if ( null === $stored_classes || ! is_array( $stored_classes['items'] ?? null ) ) {
			return [
				'problems' => [ __( 'Elementor class storage could not be read, so variable bindings are unverified.', 'v4studio' ) ],
				'counts'   => $counts,
			];
		}

		$stored_by_label = [];

		foreach ( $stored_classes['items'] as $item ) {
			if ( is_array( $item ) && is_string( $item['label'] ?? null ) ) {
				$stored_by_label[ $item['label'] ] = $item;
			}
		}

		// A class Elementor still holds exactly as an earlier release left it is an optional update, not a binding gap (item 9).
		$source = array_diff_key( $source, $this->recognised_earlier_classes( $stored_classes['items'] ) );

		$problems = [];

		/*
		 * Variant identity has to be readable before any per-variant comparison means anything.
		 * A variant with no meta would be silently treated as desktop/base, which is the same
		 * class of assumption that caused the original defect.
		 */
		foreach ( array_keys( $source ) as $label ) {
			$item = $stored_by_label[ $label ] ?? null;

			if ( ! is_array( $item ) ) {
				continue;
			}

			foreach ( (array) ( $item['variants'] ?? [] ) as $variant ) {
				if ( ! is_array( $variant ) || ! is_array( $variant['meta'] ?? null ) ) {
					$problems[] = sprintf(
						/* translators: %s: class name. */
						__( 'Variant identity could not be resolved for the class %s, so its bindings are unverified.', 'v4studio' ),
						$label
					);
					break;
				}
			}
		}

		$variable_ids = [];

		foreach ( $this->variables_service()->get_existing_variables_by_label( true ) as $label => $variable ) {
			$variable_ids[ $label ] = [ 'id' => $variable['id'] ];
		}

		$mapper = $this->atomic_mapper();

		/*
		 * Elementor does not always store a declaration under its own property name —
		 * `background-color` lands inside `background`. Ask the mapper which keys it owns, or
		 * correctly-bound declarations get reported as missing.
		 *
		 * AND WHEN THE MAPPER HAS NO ANSWER, THE PROPERTY NAME IS THE WRONG FALLBACK. The V4
		 * mapper has no rule for `background-image` -- it comes back unmapped whether or not it
		 * is accompanied by a background-color, and whether or not variable ids are supplied --
		 * so this returned "background-image", no stored prop is ever named that, and the
		 * declaration was reported as an ABSENT binding.
		 *
		 * It was not absent. `.form-select` draws its caret from two var()-carrying gradients,
		 * and Elementor stored them correctly inside `background` as gradient overlays with five
		 * live global-color-variable references and no flattened colour. The gate failed on a
		 * class that was bound exactly as intended, and because retirement requires EVERY source
		 * class to resolve, a fresh install kept the fallback stylesheet on every page.
		 *
		 * Atomic_Conversion_Adapter owns the fold and already had this fix; it is shared now
		 * rather than copied, because the copy is what diverged.
		 */
		$resolve_keys = static function ( string $property, string $value ) use ( $mapper, $variable_ids ): array {
			return \V4STUDIO\Atomic_Conversion_Adapter::resolve_prop_keys( $mapper, $property, $value, $variable_ids );
		};

		$report = ( new Elementor_Write_Verifier() )->audit_variable_bindings( $source, $stored_by_label, $resolve_keys );

		$counts = [
			'binding_expected' => (int) $report['total'],
			'binding_bound'    => (int) $report['bound'],
			'binding_retained' => (int) $report['retained'],
			'binding_literal'  => count( $report['literal'] ),
			'binding_absent'   => count( $report['absent'] ),
		];

		if ( 0 === $counts['binding_expected'] ) {
			$problems[] = __( 'No variable-referencing declarations were examined, so bindings are treated as unverified.', 'v4studio' );
		}

		foreach ( $report['literal'] as $row ) {
			$problems[] = sprintf(
				/* translators: 1: class, 2: breakpoint, 3: state, 4: property, 5: source declaration. */
				__( 'The class %1$s (%2$s, %3$s) stores %4$s as a copied literal instead of %5$s, so it no longer tracks its variable.', 'v4studio' ),
				$row['class'],
				$row['breakpoint'],
				$row['state'],
				$row['property'],
				$row['source']
			);
		}

		$absent_problems = [];

		foreach ( $report['absent'] as $row ) {
			$absent_problems[] = sprintf(
				/* translators: 1: class, 2: breakpoint, 3: state, 4: property. */
				__( 'The class %1$s (%2$s, %3$s) does not store %4$s at all, so its expected binding is missing.', 'v4studio' ),
				$row['class'],
				$row['breakpoint'],
				$row['state'],
				$row['property']
			);
		}

		// The rows and their lines are returned apart as well, for elementor_removals().
		return [
			'problems'        => array_merge( $problems, $absent_problems ),
			'counts'          => $counts,
			'absent'          => $report['absent'],
			'absent_problems' => $absent_problems,
		];
	}

	/**
	 * Verify that every stored class and variable is present and correct in Elementor.
	 *
	 * FAILS CLOSED: an unreadable repository or variable store returns a problem, never an
	 * empty list. Verification compares semantic values and decoded custom CSS via
	 * Elementor_Write_Verifier.
	 *
	 * @return string[] Problems; empty means verified.
	 */
	public function verify_design_system_in_elementor( bool $with_counts = false ): array {
		$settings = Plugin::get_settings();
		$problems = [];
		$counts   = [
			'classes_verified'   => 0,
			'variants_verified'  => 0,
			'variables_verified' => 0,
			'custom_css_verified' => 0,
			/*
			 * Native provider attestation, kept as three SEPARATE counts because they answer
			 * three different questions and a single number cannot. Stored is not listed, and
			 * listed is not emitted -- see get_emitted_variable_values_by_label().
			 */
			'variables_expected' => 0,
			'variables_listed'   => 0,
			'variables_emitted'  => 0,
		];

		/* ---- classes ---- */
		$stored_classes = $this->global_classes_service()->get_existing_global_classes();

		if ( null === $stored_classes || ! is_array( $stored_classes['items'] ?? null ) ) {
			$problems[] = __( 'Elementor class storage could not be read, so the design system is unverified.', 'v4studio' );

			return $with_counts ? array_merge( [ 'problems' => $problems ], $counts ) : $problems;
		}

		$labels_present = [];
		foreach ( $stored_classes['items'] as $item ) {
			if ( is_array( $item ) && is_string( $item['label'] ?? null ) ) {
				$labels_present[ $item['label'] ] = $item;
			}
		}

		$expected_labels = [];
		foreach ( (array) ( $settings['fallback_payload']['classes'] ?? [] ) as $entry ) {
			$label = (string) ( $entry['class_name'] ?? '' );

			if ( '' !== $label ) {
				$expected_labels[ $label ] = true;
			}
		}

		$missing = [];
		$hollow  = [];
		foreach ( array_keys( $expected_labels ) as $label ) {
			if ( ! isset( $labels_present[ $label ] ) ) {
				$missing[] = $label;
				continue;
			}

			if ( $this->global_classes_service()->is_empty_class_item( $labels_present[ $label ] ) ) {
				$hollow[] = $label;
				continue;
			}

			$counts['classes_verified']++;

			foreach ( (array) ( $labels_present[ $label ]['variants'] ?? [] ) as $variant ) {
				if ( ! is_array( $variant ) ) {
					continue;
				}

				$counts['variants_verified']++;

				if ( ! empty( $variant['custom_css']['raw'] ) ) {
					$counts['custom_css_verified']++;
				}
			}
		}

		$missing_problem = '';

		if ( $missing ) {
			$missing_problem = sprintf(
				/* translators: 1: number of classes, 2: up to five class names. */
				_n( '%1$d class is not in Elementor: %2$s', '%1$d classes are not in Elementor, including: %2$s', count( $missing ), 'v4studio' ),
				count( $missing ),
				implode( ', ', array_slice( $missing, 0, 5 ) )
			);
			$problems[] = $missing_problem;
		}

		// Which classes, by name, and the problem line that reports them: elementor_removals() needs both.
		$counts['missing_labels']  = $missing;
		$counts['missing_problem'] = $missing_problem;

		if ( $hollow ) {
			$problems[] = sprintf(
				/* translators: 1: number of classes, 2: up to five class names. */
				_n( '%1$d class is stored in Elementor without declarations: %2$s', '%1$d classes are stored in Elementor without declarations, including: %2$s', count( $hollow ), 'v4studio' ),
				count( $hollow ),
				implode( ', ', array_slice( $hollow, 0, 5 ) )
			);
		}

		/* ---- variables ---- */
		$stored_variables = $this->variables_service()->get_existing_variables_by_label( true );

		if ( empty( $stored_variables ) ) {
			$problems[] = __( 'Elementor variable storage could not be read, so variables are unverified.', 'v4studio' );

			return $with_counts ? array_merge( [ 'problems' => $problems ], $counts ) : $problems;
		}

		$expected_variables = [];
		if ( preg_match_all( '/(--[a-zA-Z0-9_-]+)\s*:\s*([^;]+);/', (string) ( $settings['variables_css'] ?? '' ), $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$label = ltrim( $match[1], '-' );
				$expected_variables[ $label ] = [
					'value' => trim( $match[2] ),
					'type'  => (string) ( $stored_variables[ $label ]['item']['type'] ?? '' ),
				];
			}
		}

		if ( ! empty( $expected_variables ) ) {
			$variable_problems = ( new Elementor_Write_Verifier() )->verify_variables( $expected_variables, $stored_variables );
			$problems          = array_merge( $problems, $variable_problems );

			/*
			 * NATIVE PROVIDER ATTESTATION.
			 *
			 * verify_variables() alone could not prove Elementor holds anything. It compares
			 * against get_existing_variables_by_label( true ), and the `true` supplements every
			 * label Elementor did NOT return with V4's own locally saved value under an EMPTY id.
			 * A variable Elementor never stored therefore compared equal to itself and counted as
			 * verified -- which is precisely how twenty shipped variables were reported healthy
			 * while defining nothing in any rendering context.
			 *
			 * The three layers below are checked independently against Elementor's own production
			 * read path and its own CSS renderer, with no local supplementation anywhere.
			 */
			$native = $this->attest_native_variables( array_keys( $expected_variables ), $expected_variables );

			$problems = array_merge( $problems, $native['problems'] );

			$counts['variables_expected'] = $native['expected'];
			$counts['variables_listed']   = $native['listed'];
			$counts['variables_emitted']  = $native['emitted'];

			/*
			 * `variables_verified` keeps its name and its type for existing stamp readers, but its
			 * MEANING is now the number of expected labels that passed every native check as well
			 * as the value check. It can only ever shrink relative to the old figure, never grow,
			 * so no reader that treated it as "how many are good" is misled by the change.
			 */
			$counts['variables_verified'] = max(
				0,
				count( $expected_variables ) - count( $variable_problems ) - count( $native['failed_labels'] )
			);
		}

		return $with_counts ? array_merge( [ 'problems' => $problems ], $counts ) : $problems;
	}

	/**
	 * Prove Elementor really is the provider for every variable V4's source expects.
	 *
	 * Three independent layers, because passing one says nothing about the others:
	 *
	 *   LISTED   Elementor's own production list route returns the label WITH a real id. This is
	 *            the same read path the binder uses, and it is where Elementor core drops a
	 *            numeric size variable entirely.
	 *   EMITTED  Elementor's own CSS renderer defines `--label` in its generated variable CSS.
	 *            A class referencing `var(--label)` resolves against this and nothing else once
	 *            V4's fallback is retired.
	 *   VALUE    the emitted definition carries the value V4's source asked for.
	 *
	 * Counting is deliberately NOT used as the test. A missing label and an unexpected extra
	 * label leave both totals at 120 while the design system is broken, so membership is compared
	 * label by label.
	 *
	 * FAILS CLOSED. When the emission layer cannot be inspected at all the result is unverified,
	 * never "nothing was wrong" -- an unreadable provider is exactly the state retirement must
	 * refuse to retire into.
	 *
	 * Only V4-managed labels are attested. Variables added to Elementor in any other way
	 * are outside V4's expected set and are neither required nor rejected here.
	 *
	 * @param string[] $expected_labels Labels V4's authoritative source declares.
	 * @param array    $expected        label => [ value, type ] from the same source.
	 * @return array{problems:string[],expected:int,listed:int,emitted:int,failed_labels:string[]}
	 */
	private function attest_native_variables( array $expected_labels, array $expected ): array {
		$problems      = [];
		$failed_labels = [];
		$expected_set  = array_fill_keys( $expected_labels, true );

		$listed  = $this->variables_service()->get_existing_variables_by_label( false );
		$emitted = $this->variables_service()->get_emitted_variable_values_by_label();

		if ( null === $emitted ) {
			$problems[] = __( 'Elementor\'s generated variable CSS could not be read, so no variable can be confirmed as natively emitted.', 'v4studio' );

			return [
				'problems'      => $problems,
				'expected'      => count( $expected_labels ),
				'listed'        => 0,
				'emitted'       => 0,
				'failed_labels' => $expected_labels,
			];
		}

		$listed_ok  = 0;
		$emitted_ok = 0;
		$not_listed = [];
		$not_emitted = [];
		$wrong_value = [];
		$no_id       = [];

		foreach ( $expected_labels as $label ) {
			$entry = $listed[ $label ] ?? null;
			$id    = is_array( $entry ) ? (string) ( $entry['id'] ?? '' ) : '';

			if ( null === $entry ) {
				$not_listed[]    = $label;
				$failed_labels[] = $label;
				continue;
			}

			/*
			 * A TOMBSTONE IS NOT A PROVIDER.
			 *
			 * Elementor's production list keeps soft-deleted records and flags them, while its
			 * CSS renderer drops them -- measured on 4.2.3. Counting a flagged record as listed
			 * would report a provider for a variable that defines nothing, which is the exact
			 * class of overclaim this attestation exists to prevent.
			 */
			if ( ! empty( $entry['deleted'] ) ) {
				$not_listed[]    = $label;
				$failed_labels[] = $label;
				continue;
			}

			if ( '' === $id ) {
				$no_id[]         = $label;
				$failed_labels[] = $label;
				continue;
			}

			$listed_ok++;

			if ( ! array_key_exists( $label, $emitted ) ) {
				$not_emitted[]   = $label;
				$failed_labels[] = $label;
				continue;
			}

			$emitted_ok++;

			$want = trim( (string) ( $expected[ $label ]['value'] ?? '' ) );
			$got  = trim( (string) $emitted[ $label ] );

			/*
			 * Compared with whitespace collapsed. Elementor re-serialises a value like
			 * `clamp(2rem, calc(4.2857vw + 1.1429rem), 5rem)` faithfully but a CSS author's
			 * spacing is not a semantic difference, and font stacks are compared elsewhere by
			 * family rather than by string.
			 */
			$normalise = static fn( string $value ): string => (string) preg_replace( '/\s+/', ' ', $value );

			if ( '' !== $want && 'global-font-variable' !== ( $expected[ $label ]['type'] ?? '' )
				&& $normalise( $want ) !== $normalise( $got ) ) {
				$wrong_value[]   = $label;
				$failed_labels[] = $label;
			}
		}

		$describe = static function ( array $labels, string $template ) use ( &$problems ): void {
			if ( empty( $labels ) ) {
				return;
			}

			$problems[] = sprintf( $template, count( $labels ), implode( ', ', array_slice( $labels, 0, 5 ) ) );
		};

		/* translators: 1: count, 2: sample labels. */
		$describe( $not_listed, __( '%1$d variable(s) are not returned by Elementor, so nothing native provides them, including: %2$s', 'v4studio' ) );
		/* translators: 1: count, 2: sample labels. */
		$describe( $no_id, __( '%1$d variable(s) have no Elementor id and exist only as V4 local values, including: %2$s', 'v4studio' ) );
		/* translators: 1: count, 2: sample labels. */
		$describe( $not_emitted, __( '%1$d variable(s) are stored by Elementor but never emitted into its generated CSS, including: %2$s', 'v4studio' ) );
		/* translators: 1: count, 2: sample labels. */
		$describe( $wrong_value, __( '%1$d variable(s) are emitted by Elementor with a different value than the source declares, including: %2$s', 'v4studio' ) );

		/* Duplicate ids would make two labels share one provider; one of them would silently win. */
		$ids_by_label = [];
		foreach ( $expected_labels as $label ) {
			$id = (string) ( $listed[ $label ]['id'] ?? '' );

			if ( '' !== $id ) {
				$ids_by_label[ $id ][] = $label;
			}
		}

		foreach ( $ids_by_label as $id => $labels ) {
			if ( count( $labels ) > 1 ) {
				$problems[]    = sprintf(
					/* translators: 1: sample labels sharing one id. */
					__( 'More than one expected variable resolves to the same Elementor record: %1$s', 'v4studio' ),
					implode( ', ', $labels )
				);
				$failed_labels = array_merge( $failed_labels, $labels );
			}
		}

		unset( $expected_set );

		return [
			'problems'      => $problems,
			'expected'      => count( $expected_labels ),
			'listed'        => $listed_ok,
			'emitted'       => $emitted_ok,
			'failed_labels' => array_values( array_unique( $failed_labels ) ),
		];
	}

	private ?array $variable_names_by_id = null;
	private ?array $saved_variable_values_by_label = null;

	public function clear_elementor_cache(): void {
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			try {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			} catch ( \Throwable $error ) {
				return;
			}
		}
	}

	/** The Elementor experiment the class and variable stores load with: Elementor's atomic editor (Editor V4). */
	public const ATOMIC_EXPERIMENT = 'e_atomic_elements';

	/**
	 * Whether Elementor's atomic editor (V4) is on, asked of Elementor's own experiments manager: true or false, or null
	 * when Elementor is not loaded. Elementor registers its global classes and variables (their REST routes and their
	 * storage) only while this experiment is active, so with it off there is nothing to install into or verify against.
	 */
	public function atomic_editor_active(): ?bool {
		$experiments = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance ) ? ( \Elementor\Plugin::$instance->experiments ?? null ) : null;

		if ( ! is_object( $experiments ) || ! method_exists( $experiments, 'is_feature_active' ) ) {
			return null;
		}

		return (bool) $experiments->is_feature_active( self::ATOMIC_EXPERIMENT );
	}

	/** What every action that needs Elementor's classes and variables answers while the atomic editor is off. */
	public static function atomic_editor_off_message(): string {
		return __( 'Elementor\'s Atomic Editor (Editor V4) is off, so Elementor has no classes or variables for V4 Studio to work with. Turn it on in Elementor\'s settings (Settings, Atomic Editor). Nothing was changed.', 'v4studio' );
	}

	/**
	 * Where Elementor turns its atomic editor on: the Atomic Editor tab (`editor-v4-opt-in`) of Elementor's Settings
	 * screen. Elementor 4.3 and 4.4 render that screen at `elementor-settings` (the Editor One menu); `elementor` is
	 * the older slug, used when the new one is not registered.
	 */
	public static function atomic_editor_settings_url(): string {
		$page = function_exists( 'menu_page_url' ) && '' !== (string) menu_page_url( 'elementor-settings', false ) ? 'elementor-settings' : 'elementor';

		return admin_url( 'admin.php?page=' . $page . '#tab-editor-v4-opt-in' );
	}

	public function get_status(): array {
		$elementor_active = did_action( 'elementor/loaded' ) || defined( 'ELEMENTOR_VERSION' ) || class_exists( '\Elementor\Plugin' );

		return [
			'elementor_active'        => $elementor_active,
			'atomic_editor'           => $this->atomic_editor_active(),
			'variables_rest_api'      => class_exists( '\Elementor\Modules\Variables\Classes\Rest_Api' ),
			'global_classes_rest_api' => class_exists( '\Elementor\Modules\GlobalClasses\Global_Classes_REST_API' ),
			'global_repository'       => class_exists( '\Elementor\Modules\GlobalClasses\Global_Classes_Repository' ),
			'version'                 => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '',
		];
	}

	private function empty_result(): array {
		return [
			'imported' => [],
			/* label => Elementor class id, for classes this import actually wrote. */
			'class_ids' => [],
			'skipped'  => [],
			'failed'   => [],
			'warnings' => [],
			'fallback' => false,
		];
	}

	/**
	 * @var Fallback_CSS_Compiler|null
	 */
	private $fallback_compiler = null;

	/**
	 * Order the @media blocks in class CSS by narrowing scope before it is stored.
	 *
	 * The admin serialises class CSS one rule at a time, each responsive rule in its own
	 * `@media` wrapper, in field order — so `max-width: 767px` can be written before
	 * `max-width: 1024px` and the tablet rule then wins on a phone. Every save path routes
	 * through here so the stored document cannot carry that ordering.
	 */
	public function normalize_class_css_media_order( string $css ): string {
		return $this->fallback_compiler()->normalize_media_order( $css );
	}

	private function fallback_compiler(): Fallback_CSS_Compiler {
		if ( null === $this->fallback_compiler ) {
			$this->fallback_compiler = new Fallback_CSS_Compiler(
				\Closure::fromCallable( [ $this, 'get_status' ] ),
				\Closure::fromCallable( [ $this->variables_service(), 'get_existing_variable_names_by_id' ] ),
				\Closure::fromCallable( [ $this->variables_service(), 'is_deleted_elementor_variable' ] ),
				\Closure::fromCallable( [ $this->variables_service(), 'scalar_value_from_elementor_item' ] ),
				\Closure::fromCallable( [ $this->variables_service(), 'variable_name_from_elementor_item' ] )
			);
		}

		return $this->fallback_compiler;
	}

	public function get_fallback_variables_css(): string {
		return $this->fallback_compiler()->get_fallback_variables_css();
	}

	public function get_fallback_classes_css( ?array $exclude = null ): string {
		return $this->fallback_compiler()->get_fallback_classes_css( $exclude );
	}

	public function export_variables_css( array $ignored_labels = [] ): string {
		return $this->fallback_compiler()->export_variables_css( $ignored_labels );
	}

	/**
	 * @var Variables_Service|null
	 */
	private $variables_service = null;

	/**
	 * Repair the font fallback stacks on Elementor-owned global classes.
	 *
	 * A DELIBERATELY NARROW FACADE. The repair needs variable tokens, variable names, stored
	 * Elementor values and the caller's manifest, all of which live behind variables_service()
	 * and global_classes_service(). Widening those two accessors to public was the obvious
	 * route and the wrong one: it would publish the ENTIRE surface of both sub-services as
	 * plugin API, freezing every method on them as public API for the sake
	 * of one caller. This exposes exactly the one operation that caller needs instead, and the
	 * two accessors stay private.
	 *
	 * @param array<string,mixed> $manifest The previous repair manifest.
	 * @return array<string,mixed> The repair result, manifest included.
	 */
	/**
	 * @param string[]    $rewritten_variants Variant keys a class write in this save replaced; see
	 *                                        Font_Stack_Repair::tombstone_user_deletions().
	 * @param string|null $variables_css      The variables source this save is about to store. Null reads the
	 *                                        saved one. save_css() repairs BEFORE it stores, so without this a
	 *                                        font token change was judged against the old stack and left every
	 *                                        managed fallback stale until the next class write.
	 * @param string[]|null $only_class_ids   Limit the repair to these Elementor class ids; null repairs every class.
	 */
	public function repair_font_stacks( array $manifest, array $rewritten_variants = [], ?string $variables_css = null, ?array $only_class_ids = null ): array {
		$variables = $this->variables_service();
		$classes = $this->global_classes_service();

		/*
		 * The authored values are read below from SAVED settings through a per-instance memo. Any
		 * caller that just wrote those settings -- the fresh-install seed does exactly that --
		 * would otherwise be handed the map cached before the write and find no authored token
		 * for any font variable. Forgetting it here makes every caller correct by construction
		 * rather than obliging each one to remember.
		 */
		$variables->forget_saved_variable_values();

		$tokens = [];

		$authored = null === $variables_css ? $variables->get_saved_variable_values_by_label() : Variables_Service::variable_values_by_label_from_css( $variables_css );

		foreach ( $authored as $label => $value ) {
			$tokens[ (string) $label ] = (string) $value;
		}

		$names = $variables->get_existing_variable_names_by_id();
		$stored = [];

		foreach ( $variables->get_existing_variables_by_label( true ) as $entry ) {
			// The entry is a WRAPPER -- id, item, local_value, deleted -- and the Elementor
			// record lives under 'item'. Handing the wrapper to the scalar reader instead of
			// the record is how this first went wrong.
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$id = (string) ( $entry['id'] ?? '' );
			$item = is_array( $entry['item'] ?? null ) ? $entry['item'] : [];

			if ( '' !== $id && ! empty( $item ) ) {
				$stored[ $id ] = $variables->scalar_value_from_elementor_item( $item );
			}
		}

		return $classes->repair_font_stacks( $tokens, $names, $stored, $manifest, $rewritten_variants, $only_class_ids );
	}

	/**
	 * Raw Elementor variable identity: id => label + deleted flag, or null when unreadable.
	 *
	 * Exposed so the caller gets THIS service's
	 * Variables_Service, not a second one with its own view of Elementor. Null rather than an
	 * empty list is the whole point: a caller must be able to tell "no records" from "could not
	 * look", because only one of those is safe to act on.
	 *
	 * @return array<string,array{label:string,deleted:bool}>|null
	 */
	public function get_raw_variable_identity(): ?array {
		return $this->variables_service()->get_raw_variable_identity();
	}

	/**
	 * The variables Elementor's own list returns, by label: id, item and deleted flag. Only what Elementor holds, with
	 * no locally saved value filled in for a label it does not list. Empty when the list cannot be read.
	 *
	 * @return array<string,array{id:string,item:array,deleted:bool}>
	 */
	public function listed_variables_by_label(): array {
		return $this->variables_service()->get_existing_variables_by_label( false );
	}

	/** The Elementor variable type a parsed variable is written as (`global-color-variable` …), or null when none fits. */
	public function variable_type_for( string $type, string $value = '' ): ?string {
		return $this->variables_service()->map_variable_type( $type, $value );
	}

	private function variables_service(): Variables_Service {
		if ( null === $this->variables_service ) {
			$this->variables_service = new Variables_Service(
				\Closure::fromCallable( [ $this, 'get_status' ] ),
				\Closure::fromCallable( [ $this, 'empty_result' ] )
			);
		}

		return $this->variables_service;
	}

	/**
	 * Import variables and prove the write. See Variables_Service::import_variables_verified().
	 */
	public function import_variables_verified( array $variables, bool $update_existing = true, ?Variable_Mutation_Scope $scope = null, ?Variable_Bootstrap $bootstrap = null, array $accepted = [] ): array {
		return $this->variables_service()->import_variables_verified( $variables, $update_existing, $scope, $bootstrap, $accepted );
	}

	/**
	 * @var Global_Classes_Service|null
	 */
	private $global_classes_service = null;

	private function global_classes_service(): Global_Classes_Service {
		if ( null === $this->global_classes_service ) {
			$this->global_classes_service = new Global_Classes_Service(
				\Closure::fromCallable( [ $this, 'get_status' ] ),
				\Closure::fromCallable( [ $this, 'empty_result' ] ),
				function () {
					return $this->variables_service()->get_existing_variables_by_label();
				},
				function ( array $declarations, array $variable_ids = [] ) {
					return $this->atomic_adapter()->map_declarations_to_atomic_props( $declarations, $variable_ids );
				}
			);
		}

		return $this->global_classes_service;
	}

	/**
	 * Import and prove the write, rather than trusting the endpoint's 200.
	 *
	 * Prefer this for migrations and any path where a silently dropped variant would surface
	 * later as missing CSS. See Global_Classes_Service::import_classes_verified().
	 */
	public function import_classes_verified( array $classes, bool $update_existing = true ): array {
		return $this->global_classes_service()->import_classes_verified( $classes, $update_existing );
	}

	/**
	 * The V4 Studio classes whose Elementor record differs from V4 Studio's definition. Information only.
	 *
	 * Each class in the stored source is built by the importer exactly as an import would write it
	 * (Global_Classes_Service::preview_class_items(): its mapper, in Elementor's typed notation) and
	 * compared with the record Elementor holds by Elementor_Write_Verifier, prop values and custom CSS.
	 * So 0px against 0, a keyword against its percentages, or a spread the store adds read as equal;
	 * a different value does not.
	 *
	 * A difference is usually an edit made in Elementor's class editor, which is how the shipped classes are
	 * meant to be edited, so this never fails verification, never touches the retirement stamp and never adds a class
	 * to the fallback (a class Elementor holds is left out of it either way). Classes missing from
	 * Elementor or stored empty are verification's own concern and are not listed here. Nothing is
	 * written.
	 *
	 * @return array{labels: string[], checked: int}|null Null when Elementor's classes cannot be read.
	 */
	public function class_value_drift( ?array $only = null ): ?array {
		$source = (array) ( Plugin::get_settings()['fallback_payload']['classes'] ?? [] );

		// Update Changed Classes re-checks just the classes it is about to write.
		if ( null !== $only ) {
			$only   = array_flip( array_map( 'strval', $only ) );
			$source = array_values( array_filter( $source, static fn( $item ): bool => is_array( $item ) && isset( $only[ sanitize_html_class( (string) ( $item['class_name'] ?? '' ) ) ] ) ) );
		}

		if ( empty( $source ) ) {
			return [ 'labels' => [], 'checked' => 0 ];
		}

		$stored = $this->global_classes_service()->get_existing_global_classes();

		if ( null === $stored || ! is_array( $stored['items'] ?? null ) ) {
			return null;
		}

		$present = [];

		foreach ( $stored['items'] as $id => $item ) {
			if ( is_array( $item ) && is_string( $item['label'] ?? null ) && ! $this->global_classes_service()->is_empty_class_item( $item ) ) {
				$present[ $item['label'] ] = true;
			}
		}

		// A class Elementor still holds exactly as an earlier release left it is an optional update, not a difference (item 9).
		$present = array_diff_key( $present, $this->recognised_earlier_classes( $stored['items'] ) );

		$compare = array_values(
			array_filter(
				$source,
				static fn( $item ): bool => is_array( $item ) && isset( $present[ sanitize_html_class( (string) ( $item['class_name'] ?? '' ) ) ] )
			)
		);
		$preview = $this->global_classes_service()->preview_class_items( $compare );

		if ( null === $preview ) {
			return null;
		}

		$verifier = new Elementor_Write_Verifier();
		$labels   = [];
		$names    = $this->variables_service()->get_existing_variable_names_by_id();
		$held     = self::notation_normalized( $stored['items'], $names );

		foreach ( self::notation_normalized( $preview, $names ) as $id => $item ) {
			if ( ! empty( $verifier->verify_classes( [ $id => $item ], $held, [ $id ] ) ) ) {
				$labels[] = (string) ( $item['label'] ?? $id );
			}
		}

		sort( $labels );

		return [ 'labels' => $labels, 'checked' => count( $preview ) ];
	}

	/**
	 * Class records in one notation, for class_value_drift() only; both sides go through it (Elementor's
	 * records and the importer's preview), since either can carry either spelling.
	 *
	 * 1. A size-variable reference can be spelled two ways in a class record: Elementor's own reference,
	 * `{"$$type":"global-size-variable","value":"e-gv-…"}` (or `global-custom-size-variable`), or the `var()` text
	 * V4 Studio writes, `{"$$type":"size","value":{"size":"var(--label)","unit":"custom"}}`. Both name the same
	 * token, so both sides are put in the `var()` spelling before they are compared. A reference is rewritten only
	 * when its variable is known (id → `--label`); an unknown one stays as it is and still reads as different.
	 *
	 * 2. A `dimensions` value whose four sides are equal is that one size. A source `padding: var(--x)` is
	 * previewed as one size, while a record written before held all four sides (padding-none, margin-none,
	 * padding-card and container-base, for example). They render the same.
	 *
	 * @param array                $items Elementor's class records, by id.
	 * @param array<string,string> $names Variable id → `--name`.
	 */
	private static function notation_normalized( array $items, array $names ): array {
		$rewrite = static function ( $value ) use ( &$rewrite, $names ) {
			if ( ! is_array( $value ) ) {
				return $value;
			}

			$type = $value['$$type'] ?? null;
			$ref  = $value['value'] ?? null;

			if ( in_array( $type, [ 'global-size-variable', 'global-custom-size-variable' ], true ) && is_string( $ref ) && isset( $names[ sanitize_key( $ref ) ] ) ) {
				return [
					'$$type' => 'size',
					'value'  => [
						'size' => 'var(' . $names[ sanitize_key( $ref ) ] . ')',
						'unit' => 'custom',
					],
				];
			}

			$value = array_map( $rewrite, $value );

			if ( 'dimensions' === $type && is_array( $value['value'] ?? null ) ) {
				$sides = $value['value'];

				if ( 4 === count( $sides ) && 1 === count( array_unique( array_map( 'wp_json_encode', $sides ) ) ) && is_array( reset( $sides ) ) ) {
					return reset( $sides );
				}
			}

			return $value;
		};

		return array_map( $rewrite, $items );
	}

	/**
	 * The labels of the global classes Elementor holds, or null when they cannot be read. Read only.
	 *
	 * @return string[]|null
	 */
	public function get_global_class_labels(): ?array {
		$classes = $this->global_classes_service()->get_existing_global_classes();

		if ( null === $classes ) {
			return null;
		}

		$labels = [];

		foreach ( (array) ( $classes['items'] ?? [] ) as $class ) {
			$label = is_array( $class ) ? (string) ( $class['label'] ?? '' ) : '';

			if ( '' !== $label ) {
				$labels[ $label ] = true;
			}
		}

		return array_keys( $labels );
	}

	/**
	 * The classes that have changes saved in Elementor's editor but not published: their preview (draft) copy is set
	 * and differs from the published one. A write in the frontend context discards that draft, so Update changed
	 * classes leaves such a class alone. Null when it cannot be told (Elementor's storage not recognised), which the
	 * caller treats as "skip every class" rather than guessing.
	 *
	 * Elementor 4.4 keeps each class in a post of its own (draft in `_elementor_global_class_data_preview`);
	 * 4.3 keeps them all in kit meta (`_elementor_global_classes_preview`).
	 *
	 * @return string[]|null
	 */
	public function class_draft_labels(): ?array {
		try {
			$post_class = '\Elementor\Modules\GlobalClasses\Global_Class_Post';
			$ids_class  = '\Elementor\Modules\GlobalClasses\Global_Classes_Post_IDs';
			$kit        = \Elementor\Plugin::$instance->kits_manager->get_active_kit();
			$existing   = $this->global_classes_service()->get_existing_global_classes();

			if ( null === $existing || ! $kit ) {
				return null;
			}

			$labels = [];

			foreach ( (array) ( $existing['items'] ?? [] ) as $id => $item ) {
				if ( is_string( $id ) && is_array( $item ) && is_string( $item['label'] ?? null ) ) {
					$labels[ $id ] = $item['label'];
				}
			}

			$drafts = [];

			if ( class_exists( $post_class ) && class_exists( $ids_class ) && defined( $post_class . '::META_KEY_DATA_PREVIEW' ) ) {
				foreach ( (array) $ids_class::make( $kit )->get_post_ids( array_keys( $labels ) ) as $class_id => $post_id ) {
					$preview = get_post_meta( (int) $post_id, $post_class::META_KEY_DATA_PREVIEW, true );

					if ( ! empty( $preview ) && wp_json_encode( $preview ) !== wp_json_encode( get_post_meta( (int) $post_id, $post_class::META_KEY_DATA, true ) ) && isset( $labels[ $class_id ] ) ) {
						$drafts[ $labels[ $class_id ] ] = true;
					}
				}

				return array_keys( $drafts );
			}

			$decode   = static function ( $value ): array {
				$value = is_string( $value ) ? json_decode( $value, true ) : $value;

				return is_array( $value['items'] ?? null ) ? $value['items'] : [];
			};
			$preview  = $decode( get_post_meta( $kit->get_id(), '_elementor_global_classes_preview', true ) );
			$frontend = $decode( get_post_meta( $kit->get_id(), '_elementor_global_classes', true ) );

			foreach ( $preview as $class_id => $item ) {
				if ( isset( $labels[ $class_id ] ) && wp_json_encode( $item ) !== wp_json_encode( $frontend[ $class_id ] ?? null ) ) {
					$drafts[ $labels[ $class_id ] ] = true;
				}
			}

			return array_keys( $drafts );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/**
	 * Settle the font opt-outs Verify reports as conflicts, for the named classes only (the Classes card's Keep It and
	 * Remove It). Only a class Verify reports right now is touched; a label it does not report is returned as refused,
	 * and nothing is written for it.
	 *
	 * 'keep':   the declaration Elementor holds stays and V4 Studio manages it again (or, when it is not the one V4
	 *           Studio generates, it becomes the owner's own). Only the record changes; Elementor is not written to.
	 * 'remove': the declaration is removed from Elementor; the opt-out stays, so it is not written back.
	 *
	 * The caller verifies and stamps again afterwards.
	 *
	 * @param string[] $labels Class names, as Verify names them.
	 * @return array{resolved:array<int,string>,refused:array<int,string>,failed:array<int,string>}
	 */
	public function resolve_font_optout_conflicts( array $labels, string $choice ): array {
		$result = [ 'resolved' => [], 'refused' => [], 'failed' => [] ];

		if ( 'keep' !== $choice && 'remove' !== $choice ) {
			$result['failed'][] = __( 'Unknown choice.', 'v4studio' );
			return $result;
		}

		$settings = Plugin::get_settings();
		$manifest = $settings[ Font_Stack_Repair::MANIFEST_KEY ] ?? null;
		$stored   = $this->global_classes_service()->get_existing_global_classes();

		if ( ! is_array( $manifest ) || null === $stored || ! is_array( $stored['items'] ?? null ) ) {
			$result['failed'][] = __( 'The font fallback record or Elementor\'s classes could not be read. Nothing was changed.', 'v4studio' );
			return $result;
		}

		$repair    = new Font_Stack_Repair();
		$conflicts = [];

		foreach ( $repair->detect_tombstone_conflicts( $stored['items'], $manifest )['conflicts'] as $conflict ) {
			$conflicts[ (string) $conflict['label'] ][] = (string) $conflict['class_id'];
		}

		$ids = [];

		foreach ( array_values( array_unique( array_map( 'strval', $labels ) ) ) as $label ) {
			if ( empty( $conflicts[ $label ] ) ) {
				$result['refused'][] = $label;
				continue;
			}

			$ids = array_merge( $ids, $conflicts[ $label ] );
			$result['resolved'][] = $label;
		}

		if ( empty( $ids ) ) {
			return $result;
		}

		$plan = $repair->resolve_tombstone_conflicts( $stored['items'], $manifest, array_values( array_unique( $ids ) ), $choice );

		if ( 'remove' === $choice ) {
			$written = $this->global_classes_service()->remove_font_family_declarations( $plan['plan'] );

			if ( ! empty( $written['failed'] ) ) {
				$result['failed']   = $written['failed'];
				$result['resolved'] = [];
			}

			// The opt-outs stay as they are: the owner does not want these declarations.
			return $result;
		}

		$settings[ Font_Stack_Repair::MANIFEST_KEY ] = $plan['manifest'];
		Plugin::update_settings( $settings );

		return $result;
	}

	/**
	 * Which of these class definitions Elementor holds now: the same comparison as class_value_drift() (the
	 * importer's preview of each definition against the record Elementor holds, in one notation), for definitions
	 * the caller passes instead of the stored source. Reads only. Null when Elementor's classes cannot be read.
	 *
	 * Used to recognise classes an earlier V4 Studio release installed (fix list item 9).
	 *
	 * @param array<int,array> $items Parsed class items (CSS_Parser::parse_classes()['items']).
	 * @return array{held:string[],differ:string[],absent:string[]}|null
	 */
	public function classes_elementor_holds( array $items ): ?array {
		$result = [ 'held' => [], 'differ' => [], 'absent' => [] ];
		$stored = $this->global_classes_service()->get_existing_global_classes();

		if ( null === $stored || ! is_array( $stored['items'] ?? null ) ) {
			return null;
		}

		$present = [];

		foreach ( $stored['items'] as $item ) {
			if ( is_array( $item ) && is_string( $item['label'] ?? null ) && ! $this->global_classes_service()->is_empty_class_item( $item ) ) {
				$present[ $item['label'] ] = true;
			}
		}

		$compare = [];

		foreach ( $items as $item ) {
			$label = is_array( $item ) ? sanitize_html_class( (string) ( $item['class_name'] ?? '' ) ) : '';

			if ( '' === $label ) {
				continue;
			}

			if ( isset( $present[ $label ] ) ) {
				$compare[] = $item;
			} else {
				$result['absent'][ $label ] = $label;
			}
		}

		$result['absent'] = array_values( $result['absent'] );

		if ( empty( $compare ) ) {
			return $result;
		}

		$preview = $this->global_classes_service()->preview_class_items( $compare );

		if ( null === $preview ) {
			return null;
		}

		$verifier = new Elementor_Write_Verifier();
		$names    = $this->variables_service()->get_existing_variable_names_by_id();
		$held     = self::notation_normalized( $stored['items'], $names );

		foreach ( self::notation_normalized( $preview, $names ) as $id => $item ) {
			$label = (string) ( $item['label'] ?? $id );

			if ( empty( $verifier->verify_classes( [ $id => $item ], $held, [ $id ] ) ) ) {
				$result['held'][] = $label;
			} else {
				$result['differ'][] = $label;
			}
		}

		sort( $result['held'] );
		sort( $result['differ'] );

		return $result;
	}

	/**
	 * The recognised earlier-release classes (EARLIER_RELEASE_CLASSES) that Elementor still holds exactly as it held
	 * them when they were recognised, class name => the releases. A class edited in Elementor since is not in the list,
	 * so it is checked like any other again. Empty when nothing is recorded or Elementor cannot be read.
	 *
	 * @param array<string,array>|null $stored_items Elementor's class items when the caller has read them already.
	 * @return array<string,string[]>
	 */
	public function recognised_earlier_classes( ?array $stored_items = null ): array {
		$recorded = (array) ( Plugin::get_settings()[ self::EARLIER_RELEASE_CLASSES ] ?? [] );

		if ( empty( $recorded ) ) {
			return [];
		}

		if ( null === $stored_items ) {
			$stored       = $this->global_classes_service()->get_existing_global_classes();
			$stored_items = is_array( $stored['items'] ?? null ) ? $stored['items'] : null;
		}

		if ( null === $stored_items ) {
			return [];
		}

		$out = [];

		foreach ( $stored_items as $item ) {
			$label = is_array( $item ) && is_string( $item['label'] ?? null ) ? $item['label'] : '';
			$entry = '' !== $label && is_array( $recorded[ $label ] ?? null ) ? $recorded[ $label ] : null;

			if ( $entry && hash_equals( (string) ( $entry['record'] ?? '' ), self::class_record_fingerprint( $item ) ) ) {
				$out[ $label ] = array_values( array_map( 'strval', (array) ( $entry['releases'] ?? [] ) ) );
			}
		}

		ksort( $out );

		return $out;
	}

	/**
	 * The fingerprint of the records Elementor holds for these classes, class name => fingerprint. Null when
	 * Elementor's classes cannot be read.
	 *
	 * @param string[] $labels
	 * @return array<string,string>|null
	 */
	public function class_record_fingerprints( array $labels ): ?array {
		$stored = $this->global_classes_service()->get_existing_global_classes();

		if ( null === $stored || ! is_array( $stored['items'] ?? null ) ) {
			return null;
		}

		$wanted = array_fill_keys( array_map( 'strval', $labels ), true );
		$out    = [];

		foreach ( $stored['items'] as $item ) {
			$label = is_array( $item ) && is_string( $item['label'] ?? null ) ? $item['label'] : '';

			if ( isset( $wanted[ $label ] ) ) {
				$out[ $label ] = self::class_record_fingerprint( $item );
			}
		}

		return $out;
	}

	/** One class record's fingerprint: its variants (props, states, custom CSS) as Elementor stores them. */
	public static function class_record_fingerprint( array $item ): string {
		return substr( hash( 'sha256', (string) wp_json_encode( $item['variants'] ?? [] ) ), 0, 16 );
	}
}
