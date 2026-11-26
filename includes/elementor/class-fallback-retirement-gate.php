<?php
/**
 * Decides, per context, whether V4's static fallback stylesheet may be retired.
 *
 * The fallback is the last recoverable copy of the design system's CSS. Retiring it is the one
 * point where recovery CSS stops serving, so the gate must fail closed: every path
 * that cannot prove Elementor is ready keeps the fallback serving and says exactly why.
 *
 * Three contexts, deliberately separate:
 *
 *   editor_chrome  the outer Elementor editor UI. The fallback must never style editor chrome
 *                  — it emits both `.card` and `.elementor .card`, so it can restyle Elementor's
 *                  own interface. Retired unconditionally, because nothing in the editor UI is
 *                  supposed to depend on a site's design system.
 *   preview        the editor preview iframe, which must match the frontend exactly.
 *   frontend       the live page.
 *
 * `preview` and `frontend` are only retired when Elementor's repositories are present AND a
 * verification stamp confirms the CURRENT source data was checked. The stamp is keyed by a hash
 * of the source, so editing the design system invalidates it and the fallback comes back until
 * the data is verified again. That replaces the old one-time convergence marker, which could
 * stay set while the payload was repopulated underneath it.
 *
 * ROLLBACK. Defining V4STUDIO_FORCE_FALLBACK_CSS (or setting the matching option) restores the
 * previous behaviour everywhere, including editor chrome. The legacy implementation is untouched
 * — this class only decides whether to call it.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Fallback_Retirement_Gate {

	public const CONTEXT_EDITOR_CHROME = 'editor_chrome';
	public const CONTEXT_PREVIEW       = 'preview';
	public const CONTEXT_FRONTEND      = 'frontend';

	/** Rollback switch. A constant so it can be set in wp-config.php without a DB write. */
	public const ROLLBACK_CONSTANT = 'V4STUDIO_FORCE_FALLBACK_CSS';
	public const ROLLBACK_OPTION   = 'v4studio_force_fallback_css';

	/** Where the verification stamp lives, inside an existing settings key. */
	public const STAMP_KEY = 'fallback_retirement';

	/** @var callable():array */
	private $get_status;

	/** @var callable():array */
	private $get_settings;

	/**
	 * Current Elementor-side attestation, or null to derive it from the active kit.
	 *
	 * @var callable|null
	 */
	private $get_attestation;

	/**
	 * Per-request memo. The fingerprint reads every class record, so evaluating it once per
	 * decide() call would repeat that work for preview and again for frontend in the same
	 * request. It is request-scoped deliberately: a cross-request cache would need every
	 * mutation path to invalidate it reliably, and Elementor's own writes cannot be hooked
	 * without depending on its internals — which is the failure this whole attestation exists
	 * to catch.
	 *
	 * @var array|null
	 */
	private ?array $attestation_memo = null;

	/**
	 * V4-owned classes Elementor holds, from the same read as the attestation. Null when it
	 * could not be read, or when an injected attestation replaced the real read.
	 *
	 * @var array<int,string>|null
	 */
	private ?array $held_labels_memo = null;

	public function __construct( callable $get_status, callable $get_settings, ?callable $get_attestation = null ) {
		$this->get_status      = $get_status;
		$this->get_settings    = $get_settings;
		$this->get_attestation = $get_attestation;
	}

	/**
	 * Elementor's ACTUAL current state, computed at most once per request.
	 */
	public function current_attestation(): array {
		if ( null !== $this->attestation_memo ) {
			return $this->attestation_memo;
		}

		try {
			if ( null !== $this->get_attestation ) {
				$attestation = (array) call_user_func( $this->get_attestation );
			} else {
				$kit = (int) get_option( 'elementor_active_kit' );

				if ( $kit <= 0 ) {
					$attestation = [ 'ok' => false, 'problems' => [ 'no active Elementor kit' ] ];
				} else {
					$fingerprint            = new Elementor_State_Fingerprint( $this->declared_variable_names() );
					$attestation            = $fingerprint->compute( $kit );
					$this->held_labels_memo = $fingerprint->held_class_labels();
				}
			}
		} catch ( \Throwable $e ) {
			$attestation = [ 'ok' => false, 'problems' => [ 'Elementor attestation could not be computed.' ] ];
		}

		$this->attestation_memo = $attestation;

		return $attestation;
	}

	/**
	 * The V4 classes Elementor holds right now, for a fallback that must not override them.
	 *
	 * Null means "unknown": Elementor or its class storage is unavailable, or the read failed.
	 * Callers then serve the whole class fallback, as before. Never a reason to retire anything.
	 *
	 * @return array<int,string>|null
	 */
	public function held_class_labels(): ?array {
		$status = (array) call_user_func( $this->get_status );

		if ( empty( $status['elementor_active'] ) || empty( $status['global_repository'] ) ) {
			return null;
		}

		$this->current_attestation();

		return $this->held_labels_memo;
	}

	/**
	 * Does the stamp's recorded Elementor attestation still describe Elementor's actual state?
	 *
	 * A source-only match is not proof of anything the stamp claims. Retirement asserts that
	 * ELEMENTOR holds the design system, so the stamp has to be checked against Elementor, not
	 * against the CSS V4 happens to still be storing. Observed on the reference install: a full
	 * reset flattened bindings on seven classes and rewrote kit order, and once classes_css was
	 * restored the gate returned retire=true over data that had never been re-verified.
	 *
	 * @return array{ok:bool,reason:string}
	 */
	private function attestation_matches( array $stamp ): array {
		$schema = $stamp['attestation_schema'] ?? null;

		if ( ! is_int( $schema ) || Elementor_State_Fingerprint::SCHEMA !== $schema ) {
			return [
				'ok'     => false,
				'reason' => __( 'This verification predates the current Elementor attestation, so the design system must be verified again before the fallback stylesheet can be retired.', 'v4studio' ),
			];
		}

		foreach ( [ 'attested_kit', 'elementor_classes', 'elementor_variables', 'elementor_order' ] as $key ) {
			if ( ! isset( $stamp[ $key ] ) || '' === (string) $stamp[ $key ] ) {
				return [
					'ok'     => false,
					'reason' => __( 'The verification stamp carries no Elementor attestation, so the fallback stylesheet stays active until the design system is verified again.', 'v4studio' ),
				];
			}
		}

		$now = $this->current_attestation();

		if ( empty( $now['ok'] ) ) {
			return [
				'ok'     => false,
				'reason' => __( "Elementor's stored design system could not be read, so the fallback stylesheet stays active.", 'v4studio' ),
			];
		}

		$mismatched = (int) $stamp['attested_kit'] !== (int) ( $now['kit'] ?? -1 )
			|| (string) $stamp['elementor_classes'] !== (string) ( $now['classes'] ?? '' )
			|| (string) $stamp['elementor_variables'] !== (string) ( $now['variables'] ?? '' )
			|| (string) $stamp['elementor_order'] !== (string) ( $now['order'] ?? '' );

		if ( $mismatched ) {
			return [
				'ok'     => false,
				'reason' => __( "Elementor's stored design system has changed since it was verified, so the fallback stylesheet stays active until it is verified again.", 'v4studio' ),
			];
		}

		return [ 'ok' => true, 'reason' => '' ];
	}

	/**
	 * May the fallback be retired in this context?
	 *
	 * @return array{retire:bool,reason:string}
	 */
	public function decide( string $context ): array {
		if ( $this->rollback_engaged() ) {
			return [
				'retire' => false,
				// Name what turned it on, so the administrator knows what to remove.
				'reason' => $this->rollback_constant_set()
					? __( 'The V4STUDIO_FORCE_FALLBACK_CSS constant keeps the backup stylesheet on everywhere. Remove it from wp-config.php to turn this off.', 'v4studio' )
					: __( 'The v4studio_force_fallback_css option keeps the backup stylesheet on everywhere. Delete that option to turn this off.', 'v4studio' ),
			];
		}

		/*
		 * Editor chrome is retired without further conditions. The editor UI is Elementor's, and
		 * a site's design system has no business restyling it — that is true whether or not the
		 * classes have been migrated, so it does not wait on verification.
		 */
		if ( self::CONTEXT_EDITOR_CHROME === $context ) {
			return [
				'retire' => true,
				'reason' => __( 'The fallback stylesheet is never applied to the outer Elementor editor interface.', 'v4studio' ),
			];
		}

		$status = (array) call_user_func( $this->get_status );

		$required = [
			'elementor_active'        => __( 'Elementor is not active.', 'v4studio' ),
			'global_classes_rest_api' => __( "Elementor's global classes REST API is unavailable.", 'v4studio' ),
			'global_repository'       => __( "Elementor's global classes repository is unavailable.", 'v4studio' ),
		];

		foreach ( $required as $key => $message ) {
			if ( empty( $status[ $key ] ) ) {
				return [ 'retire' => false, 'reason' => $message ];
			}
		}

		$stamp = $this->stamp();

		if ( empty( $stamp ) ) {
			return [
				'retire' => false,
				'reason' => __( 'Elementor has not been verified as holding the design system yet, so the fallback stylesheet stays active.', 'v4studio' ),
			];
		}

		if ( empty( $stamp['ok'] ) ) {
			$detail = is_string( $stamp['reason'] ?? null ) ? $stamp['reason'] : '';

			return [
				'retire' => false,
				'reason' => '' !== $detail
					? sprintf(
						/* translators: %s: verification failure detail. */
						__( 'Verification did not confirm Elementor holds the design system: %s', 'v4studio' ),
						$detail
					)
					: __( 'Verification did not confirm Elementor holds the design system.', 'v4studio' ),
			];
		}

		$current = $this->source_hash();

		if ( ! is_string( $stamp['hash'] ?? null ) || $stamp['hash'] !== $current ) {
			return [
				'retire' => false,
				'reason' => __( 'The design system changed since it was last verified, so the fallback stylesheet stays active until it is verified again.', 'v4studio' ),
			];
		}

		/*
		 * Binding evidence, judged from the stamp itself rather than trusting `ok`.
		 *
		 * `ok` is a boolean written by whoever last stamped; the counts are the evidence. If
		 * that evidence says a declaration was flattened to a literal or an expected binding
		 * was missing, retiring the fallback would remove the last copy of CSS that still
		 * renders correctly. Reading the counts directly means a stamp that says ok=true while
		 * recording broken bindings — stale, hand-edited, or written by an older build — cannot
		 * retire anything.
		 *
		 * FAIL CLOSED on absence too: a stamp carrying no binding evidence has not had its
		 * bindings checked, which is not the same as having passed.
		 */
		foreach ( [ 'binding_expected', 'binding_literal', 'binding_absent' ] as $key ) {
			if ( ! isset( $stamp[ $key ] ) || ! is_numeric( $stamp[ $key ] ) ) {
				return [
					'retire' => false,
					'reason' => __( 'The verification stamp carries no variable-binding evidence, so the fallback stylesheet stays active until the design system is verified again.', 'v4studio' ),
				];
			}
		}

		if ( (int) $stamp['binding_literal'] > 0 || (int) $stamp['binding_absent'] > 0 || 0 === (int) $stamp['binding_expected'] ) {
			return [
				'retire' => false,
				'reason' => __( 'One or more design-system declarations no longer resolve through their variable, so the fallback stylesheet stays active.', 'v4studio' ),
			];
		}

		/*
		 * LAST, and decisive: does Elementor still hold what the stamp attested?
		 *
		 * Everything above this point judges V4's own inputs and the stamp's own evidence.
		 * None of it can see a change made on Elementor's side — a flattened binding, an edited
		 * variable, a reordered kit, a renamed label, a deleted class — because source_hash()
		 * covers only classes_css and variables_css. Retirement claims Elementor holds the
		 * design system, so that claim is checked against Elementor.
		 */
		$attested = $this->attestation_matches( $stamp );

		if ( ! $attested['ok'] ) {
			return [
				'retire' => false,
				'reason' => $attested['reason'],
			];
		}

		return [
			'retire' => true,
			'reason' => __( 'Elementor holds the verified design system for the current source data.', 'v4studio' ),
		];
	}

	public function rollback_engaged(): bool {
		return $this->rollback_constant_set() || (bool) get_option( self::ROLLBACK_OPTION, false );
	}

	/** Is the backup stylesheet forced on by the constant (rather than by the option)? */
	private function rollback_constant_set(): bool {
		return defined( self::ROLLBACK_CONSTANT ) && (bool) constant( self::ROLLBACK_CONSTANT );
	}

	/**
	 * Hash of the source data the stamp applies to.
	 *
	 * Both stores are included: a variable edit changes rendering just as a class edit does, so
	 * either must invalidate the stamp.
	 */
	/**
	 * The variable names V4 declares, which is what decides which Elementor variables it owns.
	 *
	 * Elementor gives every variable an `e-gv-*` id regardless of who created it, so unlike
	 * classes there is nothing in the record to filter on. variables_css is the only statement of
	 * what V4 put there, so it is the ownership evidence.
	 *
	 * Returns null when the source is empty rather than an empty list. The two are different: an
	 * empty list means "V4 declares nothing, so own nothing", which would hash no variables at all
	 * and let any change to them retire the fallback. Null means "ownership is undetermined", and
	 * the fingerprint then hashes everything — the pre-narrowing behaviour, which errs towards
	 * keeping the fallback.
	 *
	 * @return array<int, string>|null
	 */
	private function declared_variable_names(): ?array {
		$settings = (array) call_user_func( $this->get_settings );
		$css      = (string) ( $settings['variables_css'] ?? '' );

		if ( '' === trim( $css ) ) {
			return null;
		}

		preg_match_all( '/(--[a-zA-Z0-9_-]+)\s*:/', $css, $matches );

		$names = array_values( array_unique( (array) ( $matches[1] ?? [] ) ) );

		return empty( $names ) ? null : $names;
	}

	public function source_hash(): string {
		$settings = (array) call_user_func( $this->get_settings );

		return hash(
			'sha256',
			(string) ( $settings['classes_css'] ?? '' ) . '|' . (string) ( $settings['variables_css'] ?? '' )
		);
	}

	/**
	 * @return array{ok:bool,hash:string,reason:string,time:int}|null
	 */
	public function stamp(): ?array {
		$settings    = (array) call_user_func( $this->get_settings );
		$last_import = is_array( $settings['last_import'] ?? null ) ? $settings['last_import'] : [];
		$stamp       = $last_import[ self::STAMP_KEY ] ?? null;

		return is_array( $stamp ) ? $stamp : null;
	}

	/**
	 * Build a stamp for the current source data.
	 *
	 * @param string[] $problems Verification problems; empty means verified.
	 * @return array{ok:bool,hash:string,reason:string,time:int}
	 */
	public function build_stamp( array $problems ): array {
		/*
		 * A stamp follows a write, so the memo cannot be trusted here: a request that writes twice
		 * (saving the variables, then the classes, in one request) would otherwise stamp
		 * the second write with the attestation read after the first, and the next request would
		 * find Elementor "changed since it was verified".
		 */
		$this->attestation_memo = null;
		$attestation = $this->current_attestation();

		if ( empty( $attestation['ok'] ) ) {
			$problems = array_merge(
				$problems,
				array_map(
					static fn( $p ): string => 'Elementor attestation: ' . (string) $p,
					(array) ( $attestation['problems'] ?? [ 'unreadable' ] )
				)
			);
		}

		$stamp = [
			'ok'     => empty( $problems ),
			'hash'   => $this->source_hash(),
			'reason' => empty( $problems ) ? '' : implode( ' | ', array_slice( $problems, 0, 3 ) ),
			'time'   => time(),
		];

		/*
		 * The attestation is only recorded when it was actually readable. Writing hashes
		 * derived from a failed read would let a later comparison "match" two broken states.
		 */
		if ( ! empty( $attestation['ok'] ) ) {
			$stamp['attestation_schema']  = Elementor_State_Fingerprint::SCHEMA;
			$stamp['attested_kit']        = (int) ( $attestation['kit'] ?? 0 );
			$stamp['elementor_classes']   = (string) ( $attestation['classes'] ?? '' );
			$stamp['elementor_variables'] = (string) ( $attestation['variables'] ?? '' );
			$stamp['elementor_order']     = (string) ( $attestation['order'] ?? '' );
			$stamp['elementor_counts']    = (array) ( $attestation['counts'] ?? [] );
		}

		// Digest of the complete problem list, so an empty list is attested rather than assumed.
		$stamp['problems_count']  = count( $problems );
		$stamp['problems_digest'] = hash( 'sha256', (string) wp_json_encode( array_values( $problems ) ) );

		return $stamp;
	}
}
