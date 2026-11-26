<?php
/**
 * The one bounded way an installation with no ownership ledger can acquire one.
 *
 * THE SITUATION THIS EXISTS FOR
 *
 * A pre-release installation can already hold every current V4 variable in Elementor while
 * `v4studio_variables_id_map` is absent -- the records were written before ownership was tracked.
 * Under the corrected policy those are unmapped Elementor records, so an ordinary import treats
 * all 120 as ownership collisions and V4 can never manage its own design system again.
 *
 * WHY IT IS NOT AUTOMATIC
 *
 * Adopting a record means claiming the right to overwrite and delete it. That is a decision about
 * somebody's data, so it needs a person: only the explicit "Reset Variables to defaults" action
 * authorises it. Never a page load, never a background repair, never an ordinary import -- and never
 * merely because the map happens to be empty.
 *
 * ADOPTION IS EXACT
 *
 * Only the exact normalized labels in the bundled current defaults are eligible, and only when
 * exactly one active record carries the label. Not prefixes, not categories, not aliases that
 * resemble a default, and explicitly not the twelve retired Shadow/Border labels. A variable
 * called `--shadow-custom` or `--color-client-brand` is somebody's own and stays outside V4
 * ownership no matter what the operator clicks.
 *
 * WHY A STATE, NOT A BOOLEAN
 *
 * Ownership is written per successful mutation, so a bootstrap that fails partway leaves a
 * NON-EMPTY ledger with the job unfinished. "Is the map empty?" would then say the exception is
 * over and strand the remaining labels for ever. Three states keep that honest, and only the
 * explicit reset may resume an incomplete one -- an ordinary import never inherits the authority.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Variable_Bootstrap {

	/** Its own option, for the same reason the ledger has one: settings writes clobber. */
	public const OPTION = 'v4studio_variables_bootstrap';

	public const SCHEMA = 1;

	public const NOT_STARTED = 'not_started';
	public const IN_PROGRESS = 'in_progress';
	public const COMPLETE    = 'complete';

	/** @var array<string,true> exact normalized labels this bootstrap may adopt */
	private array $labels = [];

	private function __construct( array $labels ) {
		foreach ( $labels as $label ) {
			$normalized = Variable_Ownership_Ledger::normalize_label( (string) $label );

			if ( '' === $normalized ) {
				continue;
			}

			$this->labels[ $normalized ] = true;
		}
	}

	public static function state(): string {
		$stored = get_option( self::OPTION, null );

		if ( ! is_array( $stored ) ) {
			return self::NOT_STARTED;
		}

		$state = (string) ( $stored['state'] ?? '' );

		// An unrecognised or future state is no grounds to adopt.
		return in_array( $state, [ self::IN_PROGRESS, self::COMPLETE ], true ) ? $state : self::NOT_STARTED;
	}

	private static function set_state( string $state ): void {
		update_option( self::OPTION, [ 'schema' => self::SCHEMA, 'state' => $state ], false );
	}

	/**
	 * May the explicit full reset adopt existing records on this installation?
	 *
	 * Not once a complete ledger exists: after that, ordinary ownership, collision, update,
	 * restore and deletion rules are the whole story. An INCOMPLETE bootstrap stays eligible even
	 * though the ledger is no longer empty, which is the case a boolean would get wrong.
	 */
	public static function eligible( Variable_Ownership_Ledger $ledger ): bool {
		$state = self::state();

		if ( self::COMPLETE === $state ) {
			return false;
		}

		if ( self::IN_PROGRESS === $state ) {
			return true;
		}

		return 0 === $ledger->count( Variable_Ownership_Ledger::STATE_ACTIVE )
			&& 0 === $ledger->count( Variable_Ownership_Ledger::STATE_TOMBSTONE );
	}

	/**
	 * Authorise adoption of exactly these labels, and mark the attempt started.
	 *
	 * Marking IN_PROGRESS before any mutation is deliberate: if the pass dies halfway, the state
	 * already says so and the explicit reset can resume it.
	 *
	 * @param string[] $default_labels Exact labels from the bundled current defaults.
	 */
	public static function begin( array $default_labels ): self {
		self::set_state( self::IN_PROGRESS );

		return new self( $default_labels );
	}

	/**
	 * May this exact label be adopted from an existing unmapped active record?
	 */
	public function may_adopt( string $label ): bool {
		return isset( $this->labels[ Variable_Ownership_Ledger::normalize_label( $label ) ] );
	}

	/**
	 * Record completion -- only ever called once the caller has VERIFIED the result.
	 *
	 * Completion is not "the loop finished". It means every expected label has one active mapped
	 * id and the whole set is listed, emitted and value-verified, which is why this takes the
	 * verified counts rather than deciding for itself.
	 */
	public static function complete_if_verified( int $expected, int $listed, int $emitted, int $verified ): bool {
		if ( $expected < 1 || $listed !== $expected || $emitted !== $expected || $verified !== $expected ) {
			return false;
		}

		self::set_state( self::COMPLETE );

		return true;
	}
}
