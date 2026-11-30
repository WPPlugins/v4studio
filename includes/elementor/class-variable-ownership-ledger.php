<?php
/**
 * Which Elementor variable records V4 is allowed to manage.
 *
 * WHAT THIS ANSWERS, AND WHAT IT DOES NOT
 *
 * One question only: "may V4 manage this exact Elementor id for this normalized label?"
 *
 * It is NOT a record of whether the last import converged, and it is not a cache of values.
 * Elementor's storage owns the values and V4's `variables_css` owns the authoritative source;
 * copying either into the ledger would create a third truth to disagree with the other two.
 *
 * WHY OWNERSHIP HAS TO EXIST AT ALL
 *
 * Without it V4 had no way to tell its own record from a variable somebody created directly in
 * Elementor that happens to share a label, so the importer simply overwrote whatever it found.
 * It also had no way to know a label it had created was deliberately removed from the source,
 * so removed variables stayed behind as active orphans. A label pattern is not provenance:
 * `--space-md` is not V4's because it looks like V4's.
 *
 * WHY ENTRIES ARE WRITTEN PER SUCCESSFUL MUTATION
 *
 * Ownership is recorded the moment Elementor confirms a create, not when the whole import
 * verifies. Deferring it would invent a second orphan path: if V4 created A, B and C and then
 * operation D failed, an import-scoped write would abandon three records V4 genuinely created
 * and could never manage again. Convergence and attestation are tracked separately, by the
 * retirement stamp.
 *
 * TWO STATES
 *
 *   ACTIVE     V4 manages this id and it is a live provider.
 *   TOMBSTONE  V4 soft-deleted this id. Elementor keeps the row; the identity is retained ONLY
 *              so a later re-add of the same authoritative label can `restore()` the original id
 *              instead of minting a new one and growing raw storage on every add/remove cycle.
 *              A tombstone is never a provider and never counts toward attestation.
 *
 * INSTALLATION-LOCAL. Elementor ids are meaningless on another site, so this is identity
 * metadata, not portable design-system data. Import / Export carries the variables' values
 * and leaves these ids out.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Variable_Ownership_Ledger {

	/**
	 * Its own option, separate from `v4studio_settings`.
	 *
	 * The settings array is read into a local, mutated and written back wholesale by several
	 * callers -- the defaults installer snapshots it before importing and saves it afterwards --
	 * so ownership recorded mid-import would be silently clobbered by that stale copy on the way
	 * out. Ownership must survive per successful mutation, which means it cannot share a
	 * last-writer-wins blob with unrelated state. Keeping it separate also keeps installation-local
	 * ids out of anything the user exports.
	 */
	public const OPTION_KEY = 'v4studio_variables_id_map';

	/** Bumped only when the stored shape changes in a way a reader must notice. */
	public const SCHEMA = 1;

	public const STATE_ACTIVE    = 'active';
	public const STATE_TOMBSTONE = 'tombstone';

	/**
	 * Elementor mints ids as `e-gv-` plus hex. Anything else is not an id this ledger will ever
	 * hand to a mutation, so a corrupted entry cannot be used to target an arbitrary record.
	 */
	private const ID_PATTERN = '/^e-gv-[0-9a-f]{1,32}$/';

	/**
	 * @var array<string,array{id:string,state:string}> normalized label => entry
	 */
	private array $entries = [];

	private function __construct( array $entries ) {
		$this->entries = $entries;
	}

	/**
	 * Read the ledger out of a settings array, discarding anything that fails validation.
	 *
	 * FAILS CLOSED BY DISCARDING. A malformed entry is dropped rather than repaired or guessed
	 * at: a dropped entry means V4 does not believe it owns that record, which costs an
	 * ownership-collision failure the user can see and act on. A repaired entry could point a
	 * delete at whatever now occupies that id.
	 */
	public static function load(): self {
		return self::from_stored( get_option( self::OPTION_KEY, null ) );
	}

	/** @param mixed $stored */
	public static function from_stored( $stored ): self {
		if ( ! is_array( $stored ) ) {
			return new self( [] );
		}

		$raw     = is_array( $stored['entries'] ?? null ) ? $stored['entries'] : [];
		$entries = [];
		$seen_ids = [];

		foreach ( $raw as $label => $entry ) {
			if ( ! is_string( $label ) ) {
				continue;
			}

			$normalized = self::normalize_label( $label );

			if ( '' === $normalized || isset( $entries[ $normalized ] ) ) {
				// A duplicate normalized label is ambiguous: neither candidate wins.
				unset( $entries[ $normalized ] );
				continue;
			}

			$id    = is_array( $entry ) ? (string) ( $entry['id'] ?? '' ) : (string) $entry;
			$state = is_array( $entry ) ? (string) ( $entry['state'] ?? self::STATE_ACTIVE ) : self::STATE_ACTIVE;

			if ( ! self::is_valid_id( $id ) ) {
				continue;
			}

			if ( ! in_array( $state, [ self::STATE_ACTIVE, self::STATE_TOMBSTONE ], true ) ) {
				continue;
			}

			if ( isset( $seen_ids[ $id ] ) ) {
				// One id cannot belong to two labels. Drop both rather than pick.
				unset( $entries[ $seen_ids[ $id ] ] );
				continue;
			}

			$seen_ids[ $id ]      = $normalized;
			$entries[ $normalized ] = [ 'id' => $id, 'state' => $state ];
		}

		return new self( $entries );
	}

	/** @return array{schema:int,entries:array<string,array{id:string,state:string}>} */
	public function to_stored_value(): array {
		return [
			'schema'  => self::SCHEMA,
			'entries' => $this->entries,
		];
	}

	/** Autoload off: this is only read during imports and verification, never on a front-end request. */
	public function save(): void {
		update_option( self::OPTION_KEY, $this->to_stored_value(), false );
	}

	public static function normalize_label( string $label ): string {
		return sanitize_key( ltrim( trim( $label ), '-' ) );
	}

	public static function is_valid_id( string $id ): bool {
		return (bool) preg_match( self::ID_PATTERN, $id );
	}

	/** The id V4 may manage for this label, in the given state, or '' when it owns none. */
	public function id_for( string $label, string $state ): string {
		$entry = $this->entries[ self::normalize_label( $label ) ] ?? null;

		if ( null === $entry || $entry['state'] !== $state ) {
			return '';
		}

		return $entry['id'];
	}

	public function active_id( string $label ): string {
		return $this->id_for( $label, self::STATE_ACTIVE );
	}

	public function tombstone_id( string $label ): string {
		return $this->id_for( $label, self::STATE_TOMBSTONE );
	}

	/** @return string[] normalized labels V4 actively manages. */
	public function active_labels(): array {
		$labels = [];

		foreach ( $this->entries as $label => $entry ) {
			if ( self::STATE_ACTIVE === $entry['state'] ) {
				$labels[] = $label;
			}
		}

		return $labels;
	}

	/**
	 * Record that V4 may manage this id for this label.
	 *
	 * Rejected silently when the id is malformed or already held by a different label, so a bad
	 * write cannot corrupt an existing entry.
	 */
	public function claim( string $label, string $id, string $state = self::STATE_ACTIVE ): bool {
		$normalized = self::normalize_label( $label );

		if ( '' === $normalized || ! self::is_valid_id( $id ) ) {
			return false;
		}

		if ( ! in_array( $state, [ self::STATE_ACTIVE, self::STATE_TOMBSTONE ], true ) ) {
			return false;
		}

		foreach ( $this->entries as $other => $entry ) {
			if ( $other !== $normalized && $entry['id'] === $id ) {
				return false;
			}
		}

		$this->entries[ $normalized ] = [ 'id' => $id, 'state' => $state ];

		return true;
	}

	/**
	 * Move a confirmed soft-deleted id to tombstone identity.
	 *
	 * Called ONLY after Elementor confirms the delete. A failed delete keeps the entry active on
	 * purpose, so the next import retries it instead of forgetting the record exists.
	 */
	public function mark_deleted( string $label ): bool {
		$normalized = self::normalize_label( $label );

		if ( ! isset( $this->entries[ $normalized ] ) ) {
			return false;
		}

		$this->entries[ $normalized ]['state'] = self::STATE_TOMBSTONE;

		return true;
	}

	/** Move a restored tombstone back to active ownership. */
	public function mark_restored( string $label ): bool {
		$normalized = self::normalize_label( $label );

		if ( ! isset( $this->entries[ $normalized ] ) ) {
			return false;
		}

		$this->entries[ $normalized ]['state'] = self::STATE_ACTIVE;

		return true;
	}

	/**
	 * Drop the entry for this label, in either state.
	 *
	 * Only for an entry whose id Elementor's raw storage does not hold at all, not even as a deleted record: it points at
	 * nothing, so forgetting it cannot hand a write to anything else, and the label can then be created and claimed
	 * afresh. An id that exists under a different label is never forgotten this way.
	 */
	public function forget( string $label ): bool {
		$normalized = self::normalize_label( $label );

		if ( ! isset( $this->entries[ $normalized ] ) ) {
			return false;
		}

		unset( $this->entries[ $normalized ] );

		return true;
	}

	public function count( string $state ): int {
		$n = 0;

		foreach ( $this->entries as $entry ) {
			if ( $entry['state'] === $state ) {
				$n++;
			}
		}

		return $n;
	}
}
