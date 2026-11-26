<?php
/**
 * The durable authorisation record that lets an interrupted re-add of shipped tokens finish its claims.
 *
 * THE SITUATION THIS EXISTS FOR
 *
 * Adding back a shipped token that Elementor still holds is two writes that must both land: the new
 * declaration in `variables_css`, and the ownership claim in `v4studio_variables_id_map`. There is
 * no transaction across two options, so a process that dies between them leaves one of two states.
 *
 * ORDER IS NOT ARBITRARY. Saving the ledger first would, on a crash, leave a claim for a label the
 * source does not declare -- and the next import reads that as "a V4-owned variable was removed
 * from source" and DELETES somebody's Elementor record. So the source is always saved first, and
 * the surviving failure is the harmless one: an appended variable that V4 cannot yet manage.
 *
 * Harmless, but not self-healing. A retry cannot fix it, because the label is now present in the
 * source, so the additive merge appends nothing, so there is nothing to claim -- and the rules
 * deliberately forbid claiming a label merely because it already sits in both systems. The
 * interrupted variable would stay unmanageable for ever.
 *
 * WHAT THIS RECORD IS
 *
 * Written BEFORE the source save, it is the operator's explicit action made durable: these exact
 * labels, these exact Elementor ids, authorised by this click. A later request may finish the job
 * from it. The authority comes from the journaled action, never from the page load that happens to
 * find it.
 *
 * WHAT IT IS NOT. It is not permission to claim a label that was already in V4, to adopt current
 * defaults, to restore a tombstone, or to write anything to Elementor. Every candidate is
 * revalidated against live raw identity and the live source before a claim, so a journal that has
 * gone stale claims nothing rather than claiming something wrong.
 *
 * WHY IT CANNOT SPIN FOR EVER. A journal that can never resolve -- its record relabelled, its id
 * gone, its source declaration edited -- would otherwise be retried on every admin request for the
 * life of the installation. Attempts are bounded; the last one parks it in a terminal `failed`
 * state that is observable and never replays.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Variable_Ingest_Claim_Journal {

	/**
	 * Its own option, for the reason the ledger and the bootstrap have their own: a settings
	 * write clobbers the whole array, and this must survive one.
	 */
	public const OPTION = 'v4studio_variables_ingest_claim_journal';

	public const SCHEMA = 1;

	/** The only workflow permitted to create or replay this record. */
	public const WORKFLOW = 'variables_missing_from_elementor';

	public const PHASE_PREPARED = 'prepared';
	public const PHASE_FAILED   = 'failed';

	/**
	 * How many recovery attempts an unresolved journal gets before it is parked.
	 *
	 * Three is enough to survive a transient unreadable Elementor -- the common reason a replay
	 * cannot decide anything -- without letting an impossible journal run for ever.
	 */
	public const MAX_ATTEMPTS = 3;

	private string $operation_id;
	private string $source_before;
	private string $source_intended;
	private string $phase;
	private int $attempts;
	private int $created_at;

	/** @var array<string,array{label:string,id:string,value:string}> keyed by normalized label */
	private array $candidates;

	private function __construct(
		string $operation_id,
		string $source_before,
		string $source_intended,
		array $candidates,
		string $phase,
		int $attempts,
		int $created_at
	) {
		$this->operation_id    = $operation_id;
		$this->source_before   = $source_before;
		$this->source_intended = $source_intended;
		$this->candidates      = $candidates;
		$this->phase           = $phase;
		$this->attempts        = $attempts;
		$this->created_at      = $created_at;
	}

	/**
	 * Fingerprint of a source document. Only ever compared against another fingerprint from
	 * this same function, so the algorithm is an implementation detail.
	 */
	public static function fingerprint( string $css ): string {
		return hash( 'sha256', $css );
	}

	/** Normalised for comparison, so whitespace differences cannot fake a changed declaration. */
	public static function normalize_value( string $value ): string {
		return trim( preg_replace( '/\s+/', ' ', $value ) ?? '' );
	}

	/**
	 * Prepare an authorisation for exactly these validated candidates.
	 *
	 * @param array<int,array{label:string,id:string,value:string}> $candidates
	 */
	public static function prepare( string $source_before_css, string $source_intended_css, array $candidates ): ?self {
		$prepared = [];

		foreach ( $candidates as $candidate ) {
			$label = Variable_Ownership_Ledger::normalize_label( (string) ( $candidate['label'] ?? '' ) );
			$id    = (string) ( $candidate['id'] ?? '' );
			$value = self::normalize_value( (string) ( $candidate['value'] ?? '' ) );

			if ( '' === $label || '' === $value || ! Variable_Ownership_Ledger::is_valid_id( $id ) ) {
				continue;
			}

			// A duplicate label or a reused id in one batch is a caller bug, not a decision to
			// guess at. Refuse the whole journal rather than silently keeping one of them.
			if ( isset( $prepared[ $label ] ) ) {
				return null;
			}

			foreach ( $prepared as $other ) {
				if ( $other['id'] === $id ) {
					return null;
				}
			}

			$prepared[ $label ] = [ 'label' => $label, 'id' => $id, 'value' => $value ];
		}

		if ( empty( $prepared ) ) {
			return null;
		}

		return new self(
			self::new_operation_id(),
			self::fingerprint( $source_before_css ),
			self::fingerprint( $source_intended_css ),
			$prepared,
			self::PHASE_PREPARED,
			0,
			time()
		);
	}

	private static function new_operation_id(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Read the stored journal, or null when there is none this workflow may act on.
	 *
	 * Every malformed shape returns null rather than a partially trusted object: an unknown
	 * schema, a foreign workflow, an impossible phase, a bad id or a duplicate label are all
	 * reasons to claim nothing.
	 */
	public static function load(): ?self {
		$stored = get_option( self::OPTION, null );

		if ( ! is_array( $stored ) ) {
			return null;
		}

		if ( self::SCHEMA !== ( $stored['schema'] ?? null ) ) {
			return null;
		}

		if ( self::WORKFLOW !== ( $stored['workflow'] ?? null ) ) {
			return null;
		}

		$phase = (string) ( $stored['phase'] ?? '' );

		if ( ! in_array( $phase, [ self::PHASE_PREPARED, self::PHASE_FAILED ], true ) ) {
			return null;
		}

		$operation_id = (string) ( $stored['operation_id'] ?? '' );

		if ( ! preg_match( '/^[0-9a-f]{16}$/', $operation_id ) ) {
			return null;
		}

		$source_before   = (string) ( $stored['source_before'] ?? '' );
		$source_intended = (string) ( $stored['source_intended'] ?? '' );

		if ( ! preg_match( '/^[0-9a-f]{64}$/', $source_before ) ) {
			return null;
		}

		$rows = is_array( $stored['candidates'] ?? null ) ? $stored['candidates'] : [];
		$candidates = [];
		$seen_ids = [];

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}

			$label = Variable_Ownership_Ledger::normalize_label( (string) ( $row['label'] ?? '' ) );
			$id    = (string) ( $row['id'] ?? '' );
			$value = self::normalize_value( (string) ( $row['value'] ?? '' ) );

			if ( '' === $label || '' === $value || ! Variable_Ownership_Ledger::is_valid_id( $id ) ) {
				return null;
			}

			if ( isset( $candidates[ $label ] ) || isset( $seen_ids[ $id ] ) ) {
				return null;
			}

			$seen_ids[ $id ]      = true;
			$candidates[ $label ] = [ 'label' => $label, 'id' => $id, 'value' => $value ];
		}

		if ( empty( $candidates ) ) {
			return null;
		}

		$attempts = (int) ( $stored['attempts'] ?? 0 );

		if ( $attempts < 0 || $attempts > self::MAX_ATTEMPTS ) {
			return null;
		}

		return new self(
			$operation_id,
			$source_before,
			$source_intended,
			$candidates,
			$phase,
			$attempts,
			(int) ( $stored['created_at'] ?? 0 )
		);
	}

	public function to_stored_value(): array {
		return [
			'schema'          => self::SCHEMA,
			'workflow'        => self::WORKFLOW,
			'operation_id'    => $this->operation_id,
			'created_at'      => $this->created_at,
			'source_before'   => $this->source_before,
			'source_intended' => $this->source_intended,
			'phase'           => $this->phase,
			'attempts'        => $this->attempts,
			'candidates'      => array_values( $this->candidates ),
		];
	}

	/** Autoload off: read only during an explicit ingest or an authenticated recovery. */
	public function save(): void {
		update_option( self::OPTION, $this->to_stored_value(), false );
	}

	/**
	 * Drop the authorisation.
	 *
	 * Clearing authority is always safe -- it removes V4's right to manage a record, never the
	 * record and never the source declaration.
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
	}

	public static function exists(): bool {
		return null !== get_option( self::OPTION, null );
	}

	public function operation_id(): string {
		return $this->operation_id;
	}

	public function phase(): string {
		return $this->phase;
	}

	public function attempts(): int {
		return $this->attempts;
	}

	public function is_failed(): bool {
		return self::PHASE_FAILED === $this->phase;
	}

	/** @return array<string,array{label:string,id:string,value:string}> */
	public function candidates(): array {
		return $this->candidates;
	}

	/**
	 * Did the source save this journal was written for actually happen?
	 *
	 * The INTENDED fingerprint is deliberately not the authority here. save_css() may legitimately
	 * transform the document after the merge -- alias replacement and font-stack repair both
	 * rewrite declarations -- so the bytes that land are not always the bytes predicted. It is
	 * kept for diagnostics; the decision is made from the BEFORE fingerprint, which is exact:
	 * a source still identical to it is a source that was never written.
	 */
	public function source_unchanged( string $current_css ): bool {
		return self::fingerprint( $current_css ) === $this->source_before;
	}

	/**
	 * Record one unresolved recovery attempt, parking the journal when it runs out.
	 *
	 * @return bool true when the journal is still replayable afterwards.
	 */
	public function register_failed_attempt(): bool {
		$this->attempts++;

		if ( $this->attempts >= self::MAX_ATTEMPTS ) {
			$this->phase = self::PHASE_FAILED;
			$this->save();

			return false;
		}

		$this->save();

		return true;
	}

	/**
	 * Bring a parked journal back for one more full validation pass.
	 *
	 * Only an explicit operator action may do this, and it buys a RETRY, not a shortcut: every
	 * candidate is revalidated exactly as it would be on any other pass. The attempt count goes
	 * back to zero because the thing that bounded it -- an unattended loop retrying on every
	 * admin request -- is not what is happening when somebody has just asked.
	 */
	public function revive(): void {
		$this->phase    = self::PHASE_PREPARED;
		$this->attempts = 0;
	}

	/**
	 * Forget candidates that have been resolved, keeping only what still needs a decision.
	 *
	 * @param string[] $labels resolved normalized labels.
	 * @return bool true when entries remain.
	 */
	public function retain_unresolved( array $labels ): bool {
		foreach ( $labels as $label ) {
			unset( $this->candidates[ Variable_Ownership_Ledger::normalize_label( (string) $label ) ] );
		}

		return ! empty( $this->candidates );
	}
}
