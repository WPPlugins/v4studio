<?php
/**
 * Who may be claimed when shipped tokens that Elementor still holds are added back, and how an
 * interrupted re-add finishes its claims later.
 *
 * THE ONE THING THIS DECIDES
 *
 * Re-adding a shipped token appends a variable that Elementor still holds. Appending them is not the hard
 * part -- the merge has done that safely for a while. Owning them is: an appended variable with no
 * entry in `v4studio_variables_id_map` is an unmapped record, so the NEXT import calls it an
 * ownership collision and refuses to write it. The operator can then edit it in V4 for ever and
 * Elementor will never hear about it.
 *
 * So the import claims what it appends -- and only that.
 *
 * WHAT IT MAY CLAIM. A label that was absent from V4 a moment ago, that this operation actually
 * appended, that raw Elementor storage shows as exactly ONE active record, whose id is well formed
 * and unknown to the ledger. Everything else is refused with a reason and, crucially, is not
 * appended either: writing a declaration V4 can never manage is the defect, not the fix.
 *
 * WHY RAW IDENTITY AND NOT THE EXPORT. `export_variables_css()` returns CSS. It is keyed by label,
 * so two active records sharing a label collapse into one line and the duplicate becomes invisible
 * exactly when it matters most. Ids are not in it at all. Identity therefore comes from
 * get_raw_variable_identity(), which returns the id, the exact label and the deleted flag -- and
 * returns null rather than an empty list when storage cannot be read, so an unreadable Elementor
 * claims nothing instead of looking like an empty one.
 *
 * WHAT IT MAY NOT DO. Claim a label already in V4, adopt a current default (that is the full
 * reset's bounded exception and stays there), restore a tombstone, take an id another label holds,
 * or write anything at all to Elementor. This authority reads Elementor and writes V4.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Variable_Ingest_Authority {

	/** Stable reason codes. The UI may translate them; tests and logs match on them. */
	public const REASON_RAW_UNREADABLE  = 'raw-unreadable';
	public const REASON_AMBIGUOUS       = 'ambiguous-duplicate';
	public const REASON_TOMBSTONE_ONLY  = 'tombstone-only';
	public const REASON_MISSING_RECORD  = 'raw-identity-missing';
	public const REASON_INVALID_ID      = 'invalid-record-id';
	public const REASON_LEDGER_LABEL    = 'ledger-label-conflict';
	public const REASON_LEDGER_ID       = 'ledger-id-conflict';
	public const REASON_SOURCE_CHANGED  = 'source-changed-before-claim';
	public const REASON_RAW_CHANGED     = 'raw-identity-changed';
	public const REASON_JOURNAL_INVALID = 'journal-invalid';
	public const REASON_STALE_AUTHORITY = 'stale-authority-dropped';

	/**
	 * Which candidates may be appended AND claimed, and which are refused and why.
	 *
	 * @param array<int,array{label:string,value:string}> $appendable labels the merge would add.
	 * @param array<string,array{label:string,deleted:bool}>|null $raw_identity raw storage, or null.
	 * @return array{candidates:array<int,array{label:string,id:string,value:string}>,failed:array<int,array{label:string,reason:string}>}
	 */
	public static function evaluate( array $appendable, ?array $raw_identity, Variable_Ownership_Ledger $ledger ): array {
		$candidates = [];
		$failed     = [];

		/*
		 * Unreadable storage is not empty storage. Without raw identity there is no id to claim
		 * and no way to see a duplicate, so nothing is appended either -- the operator gets an
		 * honest failure and can retry once Elementor is readable.
		 */
		if ( null === $raw_identity ) {
			foreach ( $appendable as $item ) {
				$failed[] = [
					'label'  => Variable_Ownership_Ledger::normalize_label( (string) ( $item['label'] ?? '' ) ),
					'reason' => self::REASON_RAW_UNREADABLE,
				];
			}

			return [ 'candidates' => [], 'failed' => $failed ];
		}

		$claimed_ids = self::ledger_ids( $ledger );

		foreach ( $appendable as $item ) {
			$label = Variable_Ownership_Ledger::normalize_label( (string) ( $item['label'] ?? '' ) );
			$value = Variable_Ingest_Claim_Journal::normalize_value( (string) ( $item['value'] ?? '' ) );

			if ( '' === $label || '' === $value ) {
				continue;
			}

			$resolved = self::resolve( $label, $raw_identity );

			if ( '' !== $resolved['reason'] ) {
				$failed[] = [ 'label' => $label, 'reason' => $resolved['reason'] ];
				continue;
			}

			$id = $resolved['id'];

			/*
			 * A ledger entry for this label -- active OR tombstone -- means V4 already has a
			 * history with it, so this is not a first adoption and the import has no authority
			 * to rewrite that relationship.
			 */
			if ( '' !== $ledger->active_id( $label ) || '' !== $ledger->tombstone_id( $label ) ) {
				$failed[] = [ 'label' => $label, 'reason' => self::REASON_LEDGER_LABEL ];
				continue;
			}

			if ( isset( $claimed_ids[ $id ] ) ) {
				$failed[] = [ 'label' => $label, 'reason' => self::REASON_LEDGER_ID ];
				continue;
			}

			$candidates[] = [ 'label' => $label, 'id' => $id, 'value' => $value ];
		}

		return [ 'candidates' => $candidates, 'failed' => $failed ];
	}

	/**
	 * The single active raw record for this exact label, or the reason there is not one.
	 *
	 * @param array<string,array{label:string,deleted:bool}> $raw_identity
	 * @return array{id:string,reason:string}
	 */
	private static function resolve( string $label, array $raw_identity ): array {
		$active = [];
		$tombstoned = 0;

		foreach ( $raw_identity as $id => $record ) {
			if ( ! is_array( $record ) ) {
				continue;
			}

			if ( Variable_Ownership_Ledger::normalize_label( (string) ( $record['label'] ?? '' ) ) !== $label ) {
				continue;
			}

			if ( ! empty( $record['deleted'] ) ) {
				$tombstoned++;
				continue;
			}

			$active[] = (string) $id;
		}

		if ( count( $active ) > 1 ) {
			// Two live records with one label: V4 cannot tell which the design system uses, and
			// guessing would claim the right to overwrite the wrong one.
			return [ 'id' => '', 'reason' => self::REASON_AMBIGUOUS ];
		}

		if ( empty( $active ) ) {
			return [
				'id'     => '',
				'reason' => $tombstoned > 0 ? self::REASON_TOMBSTONE_ONLY : self::REASON_MISSING_RECORD,
			];
		}

		if ( ! Variable_Ownership_Ledger::is_valid_id( $active[0] ) ) {
			return [ 'id' => '', 'reason' => self::REASON_INVALID_ID ];
		}

		return [ 'id' => $active[0], 'reason' => '' ];
	}

	/** @return array<string,true> every id the ledger holds, in either state. */
	private static function ledger_ids( Variable_Ownership_Ledger $ledger ): array {
		$ids = [];

		foreach ( $ledger->to_stored_value()['entries'] as $entry ) {
			$id = (string) ( $entry['id'] ?? '' );

			if ( '' !== $id ) {
				$ids[ $id ] = true;
			}
		}

		return $ids;
	}

	/**
	 * Write the claims for a batch whose source save has already succeeded.
	 *
	 * The ledger is saved ONCE for the whole validated batch rather than per item: a single
	 * option write cannot land halfway, so the batch either becomes durable or does not, and a
	 * replay finds a state it can read rather than a partial one it must interpret.
	 *
	 * @param array<int,array{label:string,id:string,value:string}> $candidates
	 * @return array{claimed:string[],failed:array<int,array{label:string,reason:string}>}
	 */
	public static function claim( array $candidates, Variable_Ownership_Ledger $ledger ): array {
		$claimed = [];
		$failed  = [];

		foreach ( $candidates as $candidate ) {
			$label = (string) $candidate['label'];
			$id    = (string) $candidate['id'];

			// Already ours, from an earlier interrupted run that got further than it recorded.
			if ( $ledger->active_id( $label ) === $id ) {
				$claimed[] = $label;
				continue;
			}

			if ( ! $ledger->claim( $label, $id ) ) {
				$failed[] = [ 'label' => $label, 'reason' => self::REASON_LEDGER_ID ];
				continue;
			}

			$claimed[] = $label;
		}

		if ( ! empty( $claimed ) ) {
			$ledger->save();
		}

		return [ 'claimed' => $claimed, 'failed' => $failed ];
	}

	/**
	 * Finish an interrupted import from its journal.
	 *
	 * THE AUTHORITY IS THE JOURNAL, NOT THIS REQUEST. The operator authorised these exact
	 * labels and ids when they clicked; this only carries out what that click already decided,
	 * and only for candidates that still look exactly as they did then.
	 *
	 * EXPLICIT mode is what an operator adding the tokens back again gets. It differs in two
	 * ways, both of them about not stranding authority:
	 *
	 *   - a PARKED journal is revived for one more full validation pass, so a person asking
	 *     again is a retry rather than a dead end;
	 *   - anything still unprovable afterwards has its authority DROPPED rather than retained,
	 *     because the caller is about to write a journal of its own and a retained one would be
	 *     silently overwritten. Dropping authority removes a right, never a declaration and
	 *     never an Elementor record.
	 *
	 * @param string $current_css live variables_css.
	 * @param array<string,array{label:string,deleted:bool}>|null $raw_identity
	 * @return array{status:string,claimed:string[],failed:array<int,array{label:string,reason:string}>}
	 */
	public static function recover( string $current_css, ?array $raw_identity, Variable_Ownership_Ledger $ledger, bool $explicit = false ): array {
		$journal = Variable_Ingest_Claim_Journal::load();

		if ( null === $journal ) {
			/*
			 * Either there is no journal, or the stored shape is one this code will not act on.
			 * A malformed record carries no authority, so dropping it removes nothing but a
			 * right V4 never safely had -- never a declaration and never an Elementor record.
			 */
			if ( Variable_Ingest_Claim_Journal::exists() ) {
				Variable_Ingest_Claim_Journal::clear();

				return [ 'status' => 'discarded', 'claimed' => [], 'failed' => [] ];
			}

			return [ 'status' => 'none', 'claimed' => [], 'failed' => [] ];
		}

		// Parked: inert on its own, revived only when a person asks again.
		if ( $journal->is_failed() ) {
			if ( ! $explicit ) {
				return [ 'status' => 'failed', 'claimed' => [], 'failed' => [] ];
			}

			$journal->revive();
		}

		/*
		 * The source is byte-identical to what it was before the operation, so the save never
		 * happened. Nothing was appended, so there is nothing to own: cancel the authority.
		 */
		if ( $journal->source_unchanged( $current_css ) ) {
			Variable_Ingest_Claim_Journal::clear();

			return [ 'status' => 'cancelled', 'claimed' => [], 'failed' => [] ];
		}

		if ( null === $raw_identity ) {
			// Cannot prove identity right now. Keep the authority and try again later.
			$journal->register_failed_attempt();

			return [
				'status'  => 'deferred',
				'claimed' => [],
				'failed'  => [ [ 'label' => '', 'reason' => self::REASON_RAW_UNREADABLE ] ],
			];
		}

		$declared = self::declared_values( $current_css );
		$ready    = [];
		$failed   = [];
		$resolved = [];

		foreach ( $journal->candidates() as $label => $candidate ) {
			// Idempotent completion: a crash between the ledger save and the journal clear.
			if ( $ledger->active_id( $label ) === $candidate['id'] ) {
				$resolved[] = $label;
				continue;
			}

			if ( ! isset( $declared[ $label ] ) || $declared[ $label ] !== $candidate['value'] ) {
				// Never appended, or edited since. Either way this is not the thing that was
				// authorised, so it is not claimed and the operator is told.
				$failed[]   = [ 'label' => $label, 'reason' => self::REASON_SOURCE_CHANGED ];
				$resolved[] = $label;
				continue;
			}

			$check  = self::resolve( $label, $raw_identity );
			$reason = '' !== $check['reason'] ? $check['reason'] : ( $check['id'] !== $candidate['id'] ? self::REASON_RAW_CHANGED : '' );

			if ( '' !== $reason ) {
				$failed[] = [ 'label' => $label, 'reason' => $reason ];

				/*
				 * A record that is simply NOT THERE may be a write still in flight; the others
				 * are decided -- a tombstone, a duplicate, a different id and a relabelled
				 * record are all answers, not gaps. So only the absent one is kept for another
				 * look, and MAX_ATTEMPTS stops even that from retrying for ever.
				 */
				if ( self::REASON_MISSING_RECORD !== $reason ) {
					$resolved[] = $label;
				}

				continue;
			}

			if ( '' !== $ledger->active_id( $label ) || '' !== $ledger->tombstone_id( $label ) ) {
				$failed[]   = [ 'label' => $label, 'reason' => self::REASON_LEDGER_LABEL ];
				$resolved[] = $label;
				continue;
			}

			$ready[] = $candidate;
		}

		$claim = self::claim( $ready, $ledger );
		$claimed = $claim['claimed'];
		$failed = array_merge( $failed, $claim['failed'] );
		$resolved = array_merge( $resolved, $claimed, array_column( $claim['failed'], 'label' ) );

		if ( ! $journal->retain_unresolved( $resolved ) ) {
			Variable_Ingest_Claim_Journal::clear();

			return [ 'status' => 'completed', 'claimed' => $claimed, 'failed' => $failed ];
		}

		if ( $explicit ) {
			/*
			 * Identity was readable, a person asked, and these still could not be proved. Their
			 * authority is stale. It is dropped HERE, in the open and reported, rather than left
			 * for the new journal about to be written to overwrite in silence -- which is how an
			 * appended variable would go back to being permanently unmanageable.
			 */
			foreach ( $journal->candidates() as $label => $candidate ) {
				$failed[] = [ 'label' => $label, 'reason' => self::REASON_STALE_AUTHORITY ];
			}

			Variable_Ingest_Claim_Journal::clear();

			return [ 'status' => 'stale', 'claimed' => $claimed, 'failed' => $failed ];
		}

		// register_failed_attempt() persists the trimmed candidate set along with the count.
		$journal->register_failed_attempt();

		return [ 'status' => 'partial', 'claimed' => $claimed, 'failed' => $failed ];
	}

	/**
	 * The normalized value each `--label` currently declares in the source document.
	 *
	 * Read with a direct scan rather than the CSS parser: recovery may run at admin_init, well
	 * before the admin page and its parser exist, and this only ever needs to answer "is this
	 * exact declaration still the one that was authorised?".
	 *
	 * @return array<string,string>
	 */
	public static function declared_values( string $css ): array {
		$values = [];

		if ( ! preg_match_all( '/(--[A-Za-z0-9_-]+)\s*:\s*([^;}]+)/', $css, $matches, PREG_SET_ORDER ) ) {
			return $values;
		}

		foreach ( $matches as $match ) {
			$label = Variable_Ownership_Ledger::normalize_label( $match[1] );

			if ( '' === $label ) {
				continue;
			}

			// Last declaration wins, matching how the cascade resolves a repeated custom property.
			$values[ $label ] = Variable_Ingest_Claim_Journal::normalize_value( $match[2] );
		}

		return $values;
	}
}
