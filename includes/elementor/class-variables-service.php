<?php
/**
 * Elementor design-system variables service.
 *
 * Import, update, restore, export and scoped deletion for Elementor V4 variables.
 * Native writes use Elementor's Variables REST API; ownership and mutation scopes
 * prevent cleanup from deleting unrelated variables.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Variables_Service {
	// Supplies font_family_name_from_value(), exactly as the service composed it.
	use Font_Name_Helper;

	/** @var callable */
	private $get_status;
	/** @var callable */
	private $empty_result;

	/**
	 * Memoised map of variable label => saved scalar value.
	 *
	 * null means "not resolved yet"; an empty array is a real, cached answer. Declared
	 * explicitly because assigning it implicitly created a dynamic property, which PHP 8.2
	 * deprecates and which emitted an "Undefined property" warning on the first read.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $saved_variable_values_by_label = null;

	/**
	 * Memoised map of Elementor variable id => variable name.
	 *
	 * Same contract and same reason as above: null means unresolved, an empty array is a real
	 * cached answer, and declaring it keeps PHP 8.2 from creating a dynamic property.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $variable_names_by_id = null;

	/**
	 * Injected as closures created inside the service so its private helpers stay
	 * private. No REST abstraction is introduced: every WP_REST_Request below is the
	 * original inline call, with the same route, method, parameters and parsing.
	 */
	public function __construct( callable $get_status, callable $empty_result ) {
		$this->get_status   = $get_status;
		$this->empty_result = $empty_result;
	}

	/**
	 * @param Variable_Mutation_Scope|null $scope How much this operation may DELETE. Omitted means
	 *                                            NO_DELETION: a caller has to opt into deletion
	 *                                            authority explicitly, so a future partial payload
	 *                                            cannot acquire it by accident.
	 */
	public function import_variables( array $variables, bool $update_existing = true, ?Variable_Mutation_Scope $scope = null, ?Variable_Bootstrap $bootstrap = null ): array {
		$scope = $scope ?? Variable_Mutation_Scope::none();
		$result = call_user_func( $this->empty_result );
		$status = call_user_func( $this->get_status );
		$existing_variables = [];

		if ( ! $status['elementor_active'] || ! $status['variables_rest_api'] ) {
			$result['warnings'][] = __( 'Elementor V4 variables API was not found. Parsed variables were saved as fallback data only.', 'v4studio' );
			$result['fallback']   = true;
			return $result;
		}

		$existing_variables = $this->get_existing_variables_by_label( $update_existing );

		/*
		 * OWNERSHIP AND RAW IDENTITY.
		 *
		 * The ledger says which Elementor ids V4 may manage; the raw collection says which ids
		 * actually exist, INCLUDING the ones Elementor core hides from its production list. Read
		 * together they close the defect where V4 saw no id for a hidden record, called create(),
		 * and Elementor refused with "Variable label already exists" -- because create() checks
		 * uniqueness against that same raw collection V4 could not see.
		 *
		 * Raw identity is used for identity and repair only. Nothing here feeds attestation.
		 */
		$ledger        = Variable_Ownership_Ledger::load();
		$raw_identity  = $this->get_raw_variable_identity();
		$ledger_dirty  = false;

		/** Persist ownership the moment Elementor confirms a mutation, never at the end. */
		$persist_ledger = function () use ( &$ledger, &$ledger_dirty ): void {
			if ( ! $ledger_dirty ) {
				return;
			}

			$ledger->save();
			$ledger_dirty = false;
		};

		/**
		 * Is this ledger entry still trustworthy against raw storage?
		 *
		 * A stored id whose record has vanished, or which now carries a different label, is a
		 * stale claim. Mutating whatever occupies that id would be exactly the arbitrary write
		 * the ledger exists to prevent, so an unverifiable entry is simply not used.
		 */
		$mapped_record = function ( string $id, string $label ) use ( $raw_identity ): ?array {
			if ( '' === $id || null === $raw_identity || ! isset( $raw_identity[ $id ] ) ) {
				return null;
			}

			$record = $raw_identity[ $id ];

			if ( $record['label'] !== Variable_Ownership_Ledger::normalize_label( $label ) ) {
				return null;
			}

			return $record;
		};

		foreach ( $variables as $variable ) {
			/*
			 * Guarded reads. A parsed variable can legitimately arrive without every key, and the unguarded access emitted three
			 * "Undefined array key" warnings per item. They went unnoticed for a long time
			 * because the suite counted assertions and ignored interpreter output; the runner
			 * now fails on first-party diagnostics, which is how these surfaced.
			 *
			 * Behaviour is unchanged: a missing key already cast to '' via (string) null, and
			 * that is what the coalesce preserves.
			 */
			$type = $this->map_variable_type(
				(string) ( $variable['type'] ?? '' ),
				(string) ( $variable['value'] ?? '' )
			);
			$label = sanitize_key( (string) ( $variable['label'] ?? '' ) );

			if ( ! $update_existing && isset( $existing_variables[ $label ] ) ) {
				$result['skipped'][] = [
					'selector' => $variable['name'],
					'reason'   => __( 'A matching Elementor variable already exists and was left unchanged.', 'v4studio' ),
				];
				continue;
			}

			if ( null === $type ) {
				$result['skipped'][] = [
					'selector' => $variable['name'],
					'reason'   => __( 'This variable type is not currently supported by Elementor V4 variable imports.', 'v4studio' ),
				];
				continue;
			}

			/*
			 * 1 -- A RECORD V4 ALREADY OWNS.
			 *
			 * Resolved by stored id rather than by looking the label up in Elementor's filtered
			 * list, which is what makes a hidden record repairable: the id is known even when the
			 * list omits it. A tombstone is restored rather than recreated, so the original id
			 * survives and raw storage does not grow by one row per add/remove cycle.
			 */
			$owned_active    = $ledger->active_id( $label );
			$owned_tombstone = $ledger->tombstone_id( $label );
			$owned_record    = $mapped_record( $owned_active, $label ) ?? $mapped_record( $owned_tombstone, $label );

			if ( null !== $owned_record ) {
				$owned_id = '' !== $owned_active && null !== $mapped_record( $owned_active, $label )
					? $owned_active
					: $owned_tombstone;

				$write = $owned_record['deleted']
					? $this->restore_existing_variable( $owned_id, $variable, $type )
					: $this->update_existing_variable( $owned_id, $variable, $type );

				if ( ! $write['success'] ) {
					/*
					 * Ownership is KEPT on failure. Forgetting the id here would abandon a record
					 * V4 genuinely manages and leave it unreachable for the retry.
					 */
					$result['failed'][] = [
						'item'   => $variable,
						'reason' => $write['message'] ?: __( 'Elementor rejected the update for a variable V4 manages.', 'v4studio' ),
						'label'  => $label,
					];
					continue;
				}

				if ( $owned_record['deleted'] ) {
					$ledger->mark_restored( $label );
					$ledger_dirty = true;
					$persist_ledger();
				}

				$result['imported'][] = $variable;
				continue;
			}

			/*
			 * 2a -- A LEDGER ENTRY THAT POINTS AT NOTHING.
			 *
			 * Raw storage was read and holds no record at all under the stored id, not even a deleted
			 * one: Elementor's variables were replaced or rolled back without the ledger (a kit import,
			 * a partial restore). The claim describes nothing, so forgetting it cannot hand a write to
			 * another record. It is dropped, and the label goes on as if V4 had never owned it: created
			 * and claimed afresh below, or refused there as a collision when someone else holds it.
			 */
			// An empty read is not taken as proof: it may be a storage format this version cannot read.
			if ( null === $owned_record && ! empty( $raw_identity ) ) {
				$stale_ids = array_filter( [ $owned_active, $owned_tombstone ], static fn( string $id ): bool => '' !== $id );

				if ( ! empty( $stale_ids ) && [] === array_intersect_key( $raw_identity, array_flip( $stale_ids ) ) && $ledger->forget( $label ) ) {
					$ledger_dirty    = true;
					$persist_ledger();
					$owned_active    = '';
					$owned_tombstone = '';
				}
			}

			/*
			 * 2b -- A LEDGER ENTRY THAT NO LONGER DESCRIBES REALITY.
			 *
			 * V4 believes it owns this label, but the stored id now carries a different label (or raw
			 * storage could not be read to tell). Falling back to matching some other record by label is
			 * exactly how an unrelated variable gets overwritten, and creating a replacement
			 * would abandon whatever the id really points at. Neither is safe, so this fails
			 * closed and says which of the two problems it is.
			 */
			if ( ( '' !== $owned_active || '' !== $owned_tombstone ) && null === $owned_record ) {
				/*
				 * Elementor's storage was read and the id V4 created is still there under another name: the variable was
				 * renamed in Elementor. Renaming it back is what lets V4 Studio manage it again; a reset cannot, since it
				 * meets the same record. The failure says so and names the current label.
				 */
				$renamed_to = '';

				foreach ( [ $owned_active, $owned_tombstone ] as $stale_id ) {
					if ( '' !== $stale_id && is_array( $raw_identity ) && isset( $raw_identity[ $stale_id ] ) && '' !== $raw_identity[ $stale_id ]['label'] ) {
						$renamed_to = (string) $raw_identity[ $stale_id ]['label'];
						break;
					}
				}

				if ( '' !== $renamed_to ) {
					$result['failed'][] = [
						'item'       => $variable,
						'reason'     => sprintf(
							/* translators: 1: the variable V4 Studio ships, 2: the name that Elementor variable has now. */
							__( 'The Elementor variable V4 Studio created for %1$s is now called %2$s, so it was left untouched. Rename it back to %1$s in Elementor to manage it with V4 Studio again.', 'v4studio' ),
							'--' . $label,
							'--' . $renamed_to
						),
						'ownership'  => 'ledger-mismatch',
						'renamed_to' => $renamed_to,
						'label'      => $label,
					];
					continue;
				}

				$result['failed'][] = [
					'item'   => $variable,
					'reason' => sprintf(
						/* translators: %s: variable label. */
						__( 'V4 Studio\'s record of the Elementor variable %s no longer matches Elementor\'s storage, so it was left untouched. Use Reset All to Defaults to rebuild it.', 'v4studio' ),
						'--' . $label
					),
					'ownership' => 'ledger-mismatch',
					'label'  => $label,
				];
				continue;
			}

			/*
			 * 3 -- SOMEBODY ELSE'S VARIABLE.
			 *
			 * An ACTIVE record already holds this label and V4 cannot prove it wrote it. Until
			 * now V4 matched by label and updated it, which silently overwrote a variable the
			 * user had created directly in Elementor. Equal values prove nothing either: a value
			 * that happens to match today is not provenance.
			 *
			 * Raw identity is preferred because it also sees records Elementor core hides. Where
			 * it cannot be read at all, the production list is used instead -- weaker, since a
			 * hidden record is invisible there, but still better than adopting by label.
			 */
			$foreign_active = false;

			if ( null !== $raw_identity ) {
				foreach ( $raw_identity as $raw_record ) {
					if ( $raw_record['label'] === $label && ! $raw_record['deleted'] ) {
						$foreign_active = true;
						break;
					}
				}
			}

			/*
			 * The production list is consulted as well, not instead.
			 *
			 * The two views should agree, and where they do this changes nothing. Where they
			 * DISAGREE -- the list shows an active record the raw read does not -- the honest
			 * conclusion is that identity is unreliable here, not that the record is absent.
			 * Creating on the strength of the emptier view is how a variable gets clobbered by a
			 * second record with the same label, so either view claiming an active record is
			 * enough to stop.
			 */
			if ( ! $foreign_active
				&& isset( $existing_variables[ $label ] )
				&& ! empty( $existing_variables[ $label ]['id'] )
				&& empty( $existing_variables[ $label ]['deleted'] ) ) {
				$foreign_active = true;
			}

			/*
			 * BOOTSTRAP ADOPTION.
			 *
			 * The one bounded case where V4 may take ownership of a record it did not create: an
			 * installation whose Elementor already holds the current defaults from before
			 * ownership was tracked. The operator asked for it explicitly by resetting Variables,
			 * and only exact current-default labels qualify -- see Variable_Bootstrap.
			 *
			 * Ambiguity is refused rather than guessed at. Two active records carrying the same
			 * current label means V4 cannot tell which one the design system is using, so nothing
			 * is adopted, updated, created or deleted for it.
			 */
			if ( $foreign_active && null !== $bootstrap && $bootstrap->may_adopt( $label ) ) {
				$candidates = [];

				foreach ( (array) $raw_identity as $raw_id => $raw_record ) {
					if ( $raw_record['label'] === $label && ! $raw_record['deleted'] ) {
						$candidates[] = (string) $raw_id;
					}
				}

				if ( count( $candidates ) > 1 ) {
					$result['failed'][] = [
						'item'      => $variable,
						'reason'    => sprintf(
							/* translators: %s: variable label. */
							__( 'Elementor holds more than one active variable called %s, so V4 Studio cannot tell which one to manage. Remove the duplicate and reset again.', 'v4studio' ),
							'--' . $label
						),
						'ownership' => 'ambiguous-duplicate',
						'label'     => $label,
					];
					continue;
				}

				if ( 1 === count( $candidates ) ) {
					$adopt_id = $candidates[0];
					$write = $this->update_existing_variable( $adopt_id, $variable, $type );

					if ( ! $write['success'] ) {
						// Nothing is claimed for a write that did not happen.
						$result['failed'][] = [
							'item'   => $variable,
							'reason' => $write['message'] ?: __( 'Elementor rejected the update while adopting this variable.', 'v4studio' ),
							'label'  => $label,
						];
						continue;
					}

					if ( $ledger->claim( $label, $adopt_id ) ) {
						$ledger_dirty = true;
						$persist_ledger();
					}

					$result['imported'][] = $variable;
					continue;
				}
			}

			if ( $foreign_active ) {
				$result['failed'][] = [
					'item'   => $variable,
					'reason' => sprintf(
						/* translators: %s: variable label. */
						__( 'The variable %s already exists in Elementor and is not managed by V4 Studio, so it was left unchanged. Rename or remove the Elementor variable so V4 Studio can add its own.', 'v4studio' ),
						'--' . $label
					),
					'ownership' => 'collision',
					'label'  => $label,
				];
				continue;
			}

			/*
			 * An UNMAPPED tombstone is not V4's either, so it is never restored or adopted. It
			 * does not block a create: Elementor's uniqueness check skips deleted records. The
			 * unrelated tombstone stays where it is and V4 owns only the new id it gets back.
			 */

			$request = new WP_REST_Request( 'POST', '/elementor/v1/variables/create' );
			$request->set_param( 'type', $type );
			$request->set_param( 'label', $label );
			$request->set_param( 'value', $this->elementor_variable_value( (string) $variable['type'], (string) $variable['value'] ) );

			$response = rest_do_request( $request );

			if ( $response->is_error() || $response->get_status() >= 400 ) {
				$data = $response->get_data();
				$result['failed'][] = [
					'item'   => $variable,
					'reason' => $data['message'] ?? __( 'Elementor rejected this variable.', 'v4studio' ),
					'label'  => $label,
				];
				continue;
			}

			/*
			 * Ledger the id Elementor just returned, and persist it NOW.
			 *
			 * Waiting until the import finishes would invent a second orphan path: a create that
			 * succeeded followed by a later failure would leave a record V4 really created but
			 * could never manage again. A failed create above records nothing, which is the other
			 * half of the same rule.
			 */
			$created = $response->get_data();
			$created_id = '';

			foreach ( [ $created['data']['variable']['id'] ?? null, $created['variable']['id'] ?? null, $created['id'] ?? null ] as $candidate ) {
				if ( is_string( $candidate ) && Variable_Ownership_Ledger::is_valid_id( $candidate ) ) {
					$created_id = $candidate;
					break;
				}
			}

			if ( '' !== $created_id && $ledger->claim( $label, $created_id ) ) {
				$ledger_dirty = true;
				$persist_ledger();
			}

			$result['imported'][] = $variable;
		}

		$persist_ledger();

		/* ------------------------------------------------------------------ *
		 * DELETION RECONCILIATION.
		 *
		 * Runs LAST, and only for an operation that explicitly carries deletion authority. It
		 * asks a different question from everything above: not "what should exist" but "what did
		 * the author deliberately remove", and the only honest source for that is the labels V4
		 * owned BEFORE this operation, minus the authoritative set it just received.
		 * ------------------------------------------------------------------ */
		if ( $scope->allows_any_deletion() ) {
			$this->reconcile_removed_variables( $variables, $scope, $ledger, $result );
		}

		return $result;
	}

	/**
	 * Soft-delete the variables an authoritative operation deliberately removed.
	 *
	 * COMPLETENESS COMES FIRST, AND IT IS NOT THE SAME AS AUTHORITY.
	 *
	 * Absence only means "removed" if the authoritative set actually arrived intact. If any item
	 * in this import failed or was skipped, the set V4 reconciled against is not the set the
	 * author wrote, and a label missing from it might be missing because something upstream went
	 * wrong rather than because anyone deleted it. Deleting on that evidence would turn one
	 * parse error into data loss.
	 *
	 * So this withholds ALL absence-based deletion when anything failed or was skipped. That is
	 * deliberately conservative -- an unrelated ownership collision is enough to postpone an
	 * unrelated removal -- and it is chosen over per-label reasoning because "which failures
	 * could have affected which absences" is exactly the kind of question that is easy to answer
	 * wrongly. The removal is not lost: the next clean import performs it.
	 *
	 * @param array                       $variables The authoritative items received.
	 * @param Variable_Mutation_Scope     $scope     Validated deletion authority.
	 * @param Variable_Ownership_Ledger   $ledger    Ownership, mutated in place.
	 * @param array                       $result    Import result, appended to.
	 */
	private function reconcile_removed_variables( array $variables, Variable_Mutation_Scope $scope, Variable_Ownership_Ledger $ledger, array &$result ): void {
		if ( ! empty( $result['failed'] ) || ! empty( $result['skipped'] ) ) {
			$result['warnings'][] = __( 'Variables removed from the source were not deleted from Elementor, because this import did not complete cleanly. Resolve the reported problems and import again.', 'v4studio' );

			return;
		}

		$authoritative = [];

		foreach ( $variables as $variable ) {
			$label = Variable_Ownership_Ledger::normalize_label( (string) ( $variable['label'] ?? '' ) );

			if ( '' !== $label ) {
				$authoritative[ $label ] = true;
			}
		}

		/*
		 * Re-read raw identity rather than reusing the snapshot from the start of the import:
		 * creates and restores above have moved it, and a stale view could authorise a delete
		 * against a record that no longer looks the way it did.
		 */
		$raw = $this->get_raw_variable_identity();

		if ( null === $raw ) {
			$result['warnings'][] = __( 'Variables removed from the source were not deleted from Elementor, because its variable storage could not be read.', 'v4studio' );

			return;
		}

		foreach ( $ledger->active_labels() as $label ) {
			if ( isset( $authoritative[ $label ] ) ) {
				continue;
			}

			// Authority is per label: a scoped operation may only remove inside its own scope.
			if ( ! $scope->may_delete( $label ) ) {
				continue;
			}

			$id = $ledger->active_id( $label );

			// Never by label. An id that no longer matches its label is corruption, not a target.
			if ( '' === $id || ! isset( $raw[ $id ] ) || $raw[ $id ]['label'] !== $label ) {
				$result['failed'][] = [
					'item'      => [ 'label' => $label ],
					'reason'    => sprintf(
						/* translators: %s: variable label. */
						__( 'V4 Studio could not remove %s from Elementor because its record no longer matches. It was left untouched.', 'v4studio' ),
						'--' . $label
					),
					'ownership' => 'ledger-mismatch',
					'label'     => $label,
				];
				continue;
			}

			/*
			 * ALREADY A TOMBSTONE. Elementor's delete is idempotent, but the ledger is what is
			 * actually wrong here: it still calls this active. Reconcile the record of ownership
			 * without touching storage. Only reachable under authorised absence -- under
			 * NO_DELETION this whole method never runs, so a stale entry is never "tidied" on
			 * evidence nobody authorised.
			 */
			if ( $raw[ $id ]['deleted'] ) {
				$ledger->mark_deleted( $label );
				$ledger->save();
				$result['deleted'][] = [ 'label' => $label, 'id' => $id, 'already_deleted' => true ];
				continue;
			}

			$delete = $this->delete_existing_variable( $id );

			if ( ! $delete['success'] ) {
				/*
				 * Ownership stays ACTIVE. Calling it a tombstone would lose the only id that can
				 * retry the deletion, and would claim a removal that did not happen.
				 */
				$result['failed'][] = [
					'item'   => [ 'label' => $label ],
					'reason' => $delete['message'] ?: sprintf(
						/* translators: %s: variable label. */
						__( 'Elementor rejected the removal of %s, so it is still present.', 'v4studio' ),
						'--' . $label
					),
					'label'  => $label,
				];
				continue;
			}

			/* Persisted per confirmed delete, so a later failure cannot un-record this one. */
			$ledger->mark_deleted( $label );
			$ledger->save();
			$result['deleted'][] = [ 'label' => $label, 'id' => $id ];
		}
	}

	/** Elementor's supported soft delete. The row survives; the provider stops existing. */
	public function delete_existing_variable( string $id ): array {
		$request = new WP_REST_Request( 'POST', '/elementor/v1/variables/delete' );
		$request->set_param( 'id', $id );

		$response = rest_do_request( $request );

		if ( ! $response->is_error() && $response->get_status() < 400 ) {
			return [ 'success' => true, 'message' => '' ];
		}

		$data = $response->get_data();

		return [
			'success' => false,
			'message' => is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : '',
		];
	}

	/**
	 * Import variables and prove the write, rather than trusting the endpoint's response.
	 *
	 * Same shape and same reasoning as Global_Classes_Service::import_classes_verified():
	 * write, read back through Elementor, compare, and FAIL CLOSED when the store cannot be
	 * read. Verification lives in a separate entry point so import_variables() keeps the
	 * behaviour its characterization fixtures pin.
	 *
	 * The font fallback-stack policy is applied by Elementor_Write_Verifier — see
	 * verify_variables() there for why three font variables legitimately read back shorter
	 * than they were written.
	 */
	public function import_variables_verified( array $variables, bool $update_existing = true, ?Variable_Mutation_Scope $scope = null, ?Variable_Bootstrap $bootstrap = null, array $accepted = [] ): array {
		$intended = [];
		foreach ( $variables as $variable ) {
			$label = sanitize_key( (string) ( $variable['label'] ?? '' ) );

			if ( '' === $label ) {
				continue;
			}

			$intended[ $label ] = [
				'value' => (string) ( $variable['value'] ?? '' ),
				'type'  => $this->map_variable_type( (string) ( $variable['type'] ?? '' ), (string) ( $variable['value'] ?? '' ) ) ?? '',
			];
		}

		$result = $this->import_variables( $variables, $update_existing, $scope, $bootstrap );

		if ( ! empty( $result['failed'] ) || ! empty( $result['fallback'] ) ) {
			return $result;
		}

		if ( empty( $intended ) ) {
			$result['failed'][] = [
				'item'   => 'variables',
				'reason' => __( 'No variables could be identified to verify, so the write is unconfirmed.', 'v4studio' ),
			];
			$result['unverified'] = true;

			return $result;
		}

		$stored = $this->get_existing_variables_by_label( true );

		if ( empty( $stored ) ) {
			// Fail closed: an unreadable variable store is unverified, not verified.
			$result['failed'][] = [
				'item'   => 'variables',
				'reason' => __( 'Elementor variable storage could not be read back, so the write is unverified.', 'v4studio' ),
			];
			$result['unverified'] = true;

			return $result;
		}

		$classified = ( new Elementor_Write_Verifier() )->classify_variables( $intended, $stored, $accepted );
		$failures   = $classified['failures'];

		if ( ! empty( $classified['preserved'] ) ) {
			// Reported on its own: a customisation the caller proved deliberate is kept, and is not a failure.
			$result['preserved'] = $classified['preserved'];
		}

		if ( empty( $failures ) ) {
			return $result;
		}

		// The label is recorded apart from the reason, so a reader can tell which variable failed without parsing translated text.
		foreach ( $failures as $failure ) {
			$result['failed'][] = [
				'item'   => 'variables',
				'reason' => $failure['reason'],
				'label'  => $failure['label'],
			];
		}

		$result['unverified'] = true;

		return $result;
	}

	public function get_existing_variables_by_label( bool $include_saved = true ): array {
		$request = new WP_REST_Request( 'GET', '/elementor/v1/variables/list' );
		$response = rest_do_request( $request );

		if ( $response->is_error() || $response->get_status() >= 400 ) {
			return [];
		}

		$data = $response->get_data();
		$variables = $data['data']['variables'] ?? [];
		$existing = [];

		if ( ! is_array( $variables ) ) {
			return [];
		}

		foreach ( $variables as $id => $variable ) {
			if ( ! is_string( $id ) || '' === $id || ! is_array( $variable ) ) {
				continue;
			}

			$is_deleted = $this->is_deleted_elementor_variable( $variable );

			foreach ( [ 'label', 'name', 'title' ] as $key ) {
				if ( ! empty( $variable[ $key ] ) && is_string( $variable[ $key ] ) ) {
					$label = sanitize_key( $variable[ $key ] );

					if ( isset( $existing[ $label ] ) && empty( $existing[ $label ]['deleted'] ) && $is_deleted ) {
						continue;
					}

					$existing[ $label ] = [
						'id'      => $id,
						'item'    => $variable,
						'deleted' => $is_deleted,
					];
				}
			}
		}

		if ( ! $include_saved ) {
			return $existing;
		}

		foreach ( $this->get_saved_variable_values_by_label() as $label => $value ) {
			if ( ! isset( $existing[ $label ] ) ) {
				$existing[ $label ] = [
					'id'          => '',
					'item'        => [ 'value' => $value ],
					'local_value' => $value,
					'deleted'     => false,
				];
				continue;
			}

			$existing[ $label ]['local_value'] = $value;
		}

		return $existing;
	}

	public function get_saved_variable_values_by_label(): array {
		if ( null !== $this->saved_variable_values_by_label ) {
			return $this->saved_variable_values_by_label;
		}

		$settings = Plugin::get_settings();
		$this->saved_variable_values_by_label = self::variable_values_by_label_from_css( is_string( $settings['variables_css'] ?? null ) ? $settings['variables_css'] : '' );

		return $this->saved_variable_values_by_label;
	}

	/**
	 * The authored token values of a variables source, by label. get_saved_variable_values_by_label() reads the
	 * saved source; a caller about to store a new source (save_css(), whose font-stack repair must judge against
	 * the tokens being saved, not the ones before) passes it here.
	 *
	 * @return array<string,string>
	 */
	public static function variable_values_by_label_from_css( string $css ): array {
		$values = [];

		if ( '' === trim( $css ) ) {
			return $values;
		}

		$css = preg_replace( '/\/\*[\s\S]*?\*\//', '', $css ) ?? $css;

		if ( preg_match_all( '/(--[a-zA-Z][a-zA-Z0-9_-]*)\s*:\s*([^;{}]+)\s*;?/', $css, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$label = sanitize_key( ltrim( (string) $match[1], '-' ) );
				$value = CSS_Value_Utils::sanitize_css_variable_value( (string) $match[2] );

				if ( '' !== $label && '' !== $value ) {
					$values[ $label ] = $value;
				}
			}
		}

		return $values;
	}

	/**
	 * Drop the memoised authored-value map so the next read re-parses saved settings.
	 *
	 * The memo above is per-instance and keyed on nothing: once read it answers for the rest of
	 * the request, even after `variables_css` has been rewritten underneath it. That is fine for
	 * the read-only paths it was built for, and wrong for the one path that SAVES the variables
	 * and then reads them back.
	 *
	 * A fresh install is exactly that path. The seed imports variables -- populating this memo
	 * from settings that are still empty -- then persists the seeded CSS, then repairs font
	 * stacks. The repair asked this service for the authored values, got the empty map cached
	 * moments earlier, and reported "the bound font variable has no authored token" for all four
	 * semantic font utilities while writing nothing. Measured on a clean lane, twice.
	 *
	 * Narrow on purpose: it forgets one memo rather than pretending to be a general cache flush,
	 * and it is called from one place, where settings have demonstrably just changed.
	 */
	public function forget_saved_variable_values(): void {
		$this->saved_variable_values_by_label = null;
	}

	public function is_deleted_elementor_variable( array $variable ): bool {
		foreach ( [ 'deleted', 'is_deleted' ] as $key ) {
			if ( ! array_key_exists( $key, $variable ) ) {
				continue;
			}

			$value = $variable[ $key ];
			if ( true === $value || 1 === $value || '1' === $value || 'true' === strtolower( trim( (string) $value ) ) ) {
				return true;
			}
		}

		foreach ( [ 'status', 'state' ] as $key ) {
			if ( ! empty( $variable[ $key ] ) && in_array( strtolower( trim( (string) $variable[ $key ] ) ), [ 'deleted', 'trash', 'trashed' ], true ) ) {
				return true;
			}
		}

		return false;
	}

	public function get_existing_variable_names_by_id(): array {
		if ( null !== $this->variable_names_by_id ) {
			return $this->variable_names_by_id;
		}

		$request = new WP_REST_Request( 'GET', '/elementor/v1/variables/list' );
		$response = rest_do_request( $request );
		$names = [];

		if ( $response->is_error() || $response->get_status() >= 400 ) {
			$this->variable_names_by_id = [];
			return $this->variable_names_by_id;
		}

		$data = $response->get_data();
		$variables = $data['data']['variables'] ?? [];

		if ( ! is_array( $variables ) ) {
			$this->variable_names_by_id = [];
			return $this->variable_names_by_id;
		}

		foreach ( $variables as $id => $variable ) {
			if ( ! is_array( $variable ) ) {
				continue;
			}

			$name = $this->variable_name_from_elementor_item( $variable );

			if ( '' === $name ) {
				continue;
			}

			if ( is_string( $id ) && '' !== $id ) {
				$names[ sanitize_key( $id ) ] = $name;
			}

			foreach ( [ 'id', 'uid', '_id' ] as $id_key ) {
				if ( ! empty( $variable[ $id_key ] ) && is_scalar( $variable[ $id_key ] ) ) {
					$names[ sanitize_key( (string) $variable[ $id_key ] ) ] = $name;
				}
			}
		}

		$this->variable_names_by_id = $names;

		return $this->variable_names_by_id;
	}

	public function update_existing_variable( string $id, array $variable, string $type ): array {
		$value = $this->elementor_variable_value( (string) $variable['type'], (string) $variable['value'] );
		$label = sanitize_key( (string) $variable['label'] );
		$candidates = [
			[ 'POST', '/elementor/v1/variables/update' ],
			[ 'PUT', '/elementor/v1/variables/update' ],
			[ 'POST', '/elementor/v1/variables/' . rawurlencode( $id ) ],
			[ 'PUT', '/elementor/v1/variables/' . rawurlencode( $id ) ],
		];
		$last_message = '';

		foreach ( $candidates as $candidate ) {
			$request = new WP_REST_Request( $candidate[0], $candidate[1] );
			$request->set_param( 'id', $id );
			$request->set_param( 'type', $type );
			$request->set_param( 'label', $label );
			$request->set_param( 'value', $value );

			$response = rest_do_request( $request );

			if ( ! $response->is_error() && $response->get_status() < 400 ) {
				return [
					'success' => true,
					'message' => '',
				];
			}

			$data = $response->get_data();
			$message = is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : '';

			if ( '' !== $message && ! str_contains( strtolower( $message ), 'no route' ) ) {
				$last_message = $message;
			}
		}

		return [
			'success' => false,
			'message' => $last_message,
		];
	}

	public function restore_existing_variable( string $id, array $variable, string $type ): array {
		$request = new WP_REST_Request( 'POST', '/elementor/v1/variables/restore' );
		$request->set_param( 'id', $id );
		$request->set_param( 'type', $type );
		$request->set_param( 'label', sanitize_key( (string) $variable['label'] ) );
		$request->set_param( 'value', $this->elementor_variable_value( (string) $variable['type'], (string) $variable['value'] ) );

		$response = rest_do_request( $request );

		if ( ! $response->is_error() && $response->get_status() < 400 ) {
			return [
				'success' => true,
				'message' => '',
			];
		}

		$data = $response->get_data();

		return [
			'success' => false,
			'message' => is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : '',
		];
	}

	public function variable_name_from_elementor_item( array $variable ): string {
		foreach ( [ 'label', 'name', 'title' ] as $key ) {
			if ( ! empty( $variable[ $key ] ) && is_string( $variable[ $key ] ) ) {
				$name = $this->normalize_elementor_variable_name( $variable[ $key ] );

				if ( '' !== $name ) {
					return $name;
				}
			}
		}

		return '';
	}

	public function normalize_elementor_variable_name( string $name ): string {
		$name = trim( $name );

		if ( '' === $name ) {
			return '';
		}

		if ( preg_match( '/--([a-zA-Z_][a-zA-Z0-9_-]*)$/', $name, $matches ) ) {
			return '--' . sanitize_key( $matches[1] );
		}

		$name = sanitize_key( ltrim( $name, '-' ) );

		return '' !== $name ? '--' . $name : '';
	}

	public function scalar_value_from_elementor_item( array $item ): string {
		foreach ( [ 'value', 'raw_value', 'default' ] as $key ) {
			if ( isset( $item[ $key ] ) ) {
				$value = $this->scalar_value_from_mixed( $item[ $key ] );

				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}

	public function scalar_value_from_mixed( $value ): string {
		if ( is_scalar( $value ) ) {
			return trim( (string) $value );
		}

		if ( ! is_array( $value ) ) {
			return '';
		}

		foreach ( [ 'value', 'size', 'text', 'id' ] as $key ) {
			if ( isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ) {
				$unit = isset( $value['unit'] ) && is_scalar( $value['unit'] ) ? (string) $value['unit'] : '';

				return trim( (string) $value[ $key ] . $unit );
			}
		}

		return '';
	}

	public function map_variable_type( string $type, string $value = '' ): ?string {
		switch ( $type ) {
			case 'color':
				return 'global-color-variable';
			case 'font':
				return 'global-font-variable';
			case 'size':
				/*
				 * Every size variable is a custom-size variable, whatever its value looks like.
				 *
				 * Elementor's REST list, `Variables::init()` lookup and CSS renderer read a collection
				 * that leaves out `global-size-variable` unless a transformer for it is registered, so a
				 * numeric size variable can be stored with a real id and still never be emitted.
				 * `global-custom-size-variable` is listed and emitted on every site and stores the value
				 * verbatim rather than as a number plus a unit, so it holds every form a size can take.
				 * Measured on Elementor 4.2.3: `1px`, `0px`, `20rem`, `100%` and `0%` each list and emit
				 * unchanged as custom. One type on every site keeps a site's stored design system the same
				 * whichever plugins are active.
				 */
				return 'global-custom-size-variable';
			default:
				return null;
		}
	}

	public function elementor_variable_value( string $type, string $value ): string {
		if ( 'font' !== $type ) {
			return $value;
		}

		return $this->font_family_name_from_value( $value );
	}

	/**
	 * Elementor's RAW variable identity, including records its production list hides.
	 *
	 * WHY THE PRODUCTION LIST IS NOT ENOUGH
	 *
	 * Elementor core unsets every numeric `global-size-variable` from the collection its list
	 * service returns, but `Variables_Collection::assert_label_is_unique()` runs against the
	 * UNFILTERED repository. So a record could be simultaneously invisible to V4 and blocking to
	 * Elementor: V4 saw no id, called create(), and Elementor answered "Variable label already
	 * exists" for a record V4 itself had written. The repository is the only view that sees both.
	 *
	 * Identity ONLY. Nothing here is evidence that a variable is a working provider -- that stays
	 * with the production list and the CSS renderer, so repair can never quietly satisfy
	 * attestation. Tombstones are returned too, flagged, because a mapped tombstone is what makes
	 * a later re-add a restore() of the original id instead of a duplicate record.
	 *
	 * @return array<string,array{label:string,deleted:bool}>|null id => identity, or null when
	 *         the raw collection cannot be read at all.
	 */
	public function get_raw_variable_identity(): ?array {
		$repository_class = '\\Elementor\\Modules\\Variables\\Storage\\Variables_Repository';

		if ( ! class_exists( $repository_class ) || ! class_exists( '\\Elementor\\Plugin' ) || null === \Elementor\Plugin::$instance ) {
			return null;
		}

		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit();

			if ( ! $kit ) {
				return null;
			}

			$collection = ( new $repository_class( $kit ) )->load();

			if ( ! is_object( $collection ) || ! method_exists( $collection, 'serialize' ) ) {
				return null;
			}

			$record = $collection->serialize( true );
		} catch ( \Throwable $e ) {
			return null;
		}

		$rows = is_array( $record['data'] ?? null ) ? $record['data'] : [];
		$identity = [];

		foreach ( $rows as $id => $variable ) {
			if ( ! is_string( $id ) || '' === $id || ! is_array( $variable ) ) {
				continue;
			}

			$identity[ $id ] = [
				'label'   => sanitize_key( (string) ( $variable['label'] ?? '' ) ),
				/*
				 * `deleted_at` is Elementor's own soft-delete marker in raw storage. The list
				 * service reports the same state through a different key, which
				 * is_deleted_elementor_variable() already understands, so both are honoured.
				 */
				'deleted' => ! empty( $variable['deleted_at'] ) || $this->is_deleted_elementor_variable( $variable ),
			];
		}

		return $identity;
	}

	/**
	 * Which variable labels does Elementor ACTUALLY emit into its generated variable CSS?
	 *
	 * WHY THIS IS A SEPARATE LAYER
	 *
	 * Being stored is not being listed, and being listed is not being emitted. Elementor core
	 * deletes every numeric `global-size-variable` from the collection its list, lookup and CSS
	 * renderer all read, so a variable can hold a real id and a correct value and still define
	 * nothing anywhere. Attestation that stops at "the record exists" cannot see that, which is
	 * exactly the state twenty shipped variables were in.
	 *
	 * Returns null -- NOT an empty list -- when the emission layer cannot be inspected at all, so
	 * the caller can fail closed instead of reading "nothing emitted" as "nothing expected".
	 *
	 * @return array<string,string>|null label => emitted value, or null when unreadable.
	 */
	public function get_emitted_variable_values_by_label(): ?array {
		$repository_class = '\\Elementor\\Modules\\Variables\\Storage\\Variables_Repository';
		$service_class    = '\\Elementor\\Modules\\Variables\\Services\\Variables_Service';
		$renderer_class   = '\\Elementor\\Modules\\Variables\\Classes\\CSS_Renderer';
		$batch_class      = '\\Elementor\\Modules\\Variables\\Services\\Batch_Operations\\Batch_Processor';

		foreach ( [ $repository_class, $service_class, $renderer_class, $batch_class ] as $needed ) {
			if ( ! class_exists( $needed ) ) {
				return null;
			}
		}

		if ( ! class_exists( '\\Elementor\\Plugin' ) || null === \Elementor\Plugin::$instance ) {
			return null;
		}

		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit();

			if ( ! $kit ) {
				return null;
			}

			$repository = new $repository_class( $kit );

			/*
			 * Batch_Processor's constructor signature has moved between Elementor releases, so
			 * its arity is read rather than assumed. A signature this cannot satisfy means the
			 * emission layer is unreadable, which is a fail-closed answer, not an empty one.
			 */
			$reflection  = new \ReflectionClass( $batch_class );
			$constructor = $reflection->getConstructor();
			$required    = $constructor ? $constructor->getNumberOfRequiredParameters() : 0;

			if ( $required > 1 ) {
				return null;
			}

			$batch    = $required === 1 ? $reflection->newInstance( $repository ) : $reflection->newInstance();
			$service  = new $service_class( $repository, $batch );
			$css      = (string) ( new $renderer_class( $service ) )->raw_css();
		} catch ( \Throwable $e ) {
			return null;
		}

		$emitted = [];

		if ( preg_match_all( '/--([a-zA-Z0-9_-]+)\s*:\s*([^;]*);/', $css, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$emitted[ sanitize_key( $match[1] ) ] = trim( $match[2] );
			}
		}

		return $emitted;
	}
}
