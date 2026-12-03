<?php
/**
 * Update Changed Classes, on the Classes card: the preview, the update and its undo.
 *
 * The decisions and the source edit are Class_Update_Service's; this trait reads Elementor and the stored source,
 * writes through the verified class write (the path Restore uses: only the named classes, ids and order kept) and
 * saves the source through save_css(), which repairs the managed font stacks and re-earns the retirement stamp.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Class_Updates {

	/**
	 * List the shipped classes whose definition changed in this version, sorted into Updates, Changed by you and
	 * Skipped. Reads only. The answer carries the stored source's revision; Update sends it back.
	 */
	public function ajax_review_class_updates(): void {
		$this->verify_ajax();

		$result = $this->class_update_plan();

		if ( null === $result ) {
			wp_send_json_error( [ 'message' => __( 'Elementor\'s classes could not be read, so nothing was compared. Nothing was changed.', 'v4studio' ) ], 503 );
		}

		wp_send_json_success(
			[
				'rows'      => $result['rows'],
				'counts'    => $result['counts'],
				'revisions' => Save_Revision::for_page( [ 'classes_source' ] ),
				'message'   => 0 === count( $result['rows'] )
					? __( 'Every V4 Studio class on this site already matches this version.', 'v4studio' )
					: '',
			]
		);
	}

	/**
	 * Update the ticked classes to this version's definition.
	 *
	 * Refused with 409, writing nothing, when the stored source changed since the list was shown. A name that is not a
	 * changed shipped class is refused before anything is written. Each named class is checked again; one that no
	 * longer qualifies (changed in Elementor, a draft, a token gone) is left out and reported. The undo record is
	 * stored before the write.
	 */
	public function ajax_update_classes(): void {
		$this->verify_ajax();

		Save_Revision::refuse_if_stale(
			'classes_source',
			$this->get_posted_key( 'revision' ),
			__( 'V4 Studio\'s classes changed since this list was shown. Review the list again; nothing was changed.', 'v4studio' )
		);

		$asked = $this->posted_class_labels();

		if ( empty( $asked ) ) {
			wp_send_json_error( [ 'message' => __( 'Tick at least one class to update. Nothing was changed.', 'v4studio' ) ], 400 );
		}

		$plan = $this->class_update_plan( $asked );

		if ( null === $plan ) {
			wp_send_json_error( [ 'message' => __( 'Elementor\'s classes could not be read, so nothing was updated.', 'v4studio' ) ], 503 );
		}

		$rows = array_column( $plan['rows'], null, 'label' );

		if ( array_diff( $asked, array_keys( $rows ) ) ) {
			wp_send_json_error( [ 'message' => __( 'That class is not one this version of V4 Studio changed. Nothing was changed.', 'v4studio' ) ], 400 );
		}

		$update  = [];
		$dropped = [];

		foreach ( $asked as $label ) {
			if ( Class_Update_Service::GROUP_UPDATE === $rows[ $label ]['group'] ) {
				$update[] = $label;
			} else {
				$dropped[] = [ 'label' => $label, 'reason' => $rows[ $label ]['reason'] ];
			}
		}

		if ( empty( $update ) ) {
			wp_send_json_error(
				[
					'dropped' => $dropped,
					'message' => __( 'The classes you ticked changed since you reviewed them, so they were left as they are. Nothing was changed.', 'v4studio' ),
				],
				409
			);
		}

		$css     = (string) ( Plugin::get_settings()['classes_css'] ?? '' );
		$stored  = Class_History::group_by_class( (array) ( $this->parser->parse_classes( $css )['items'] ?? [] ) );
		$bundled = Class_History::group_by_class( (array) ( $this->parser->parse_classes( $this->bundled_default_css( 'classes' ) )['items'] ?? [] ) );
		$before  = [];
		$after   = [];
		$items   = [];
		$swap    = [];

		foreach ( $update as $label ) {
			$swap[ $label ] = $bundled[ $label ];
			$items          = array_merge( $items, Class_Update_Service::import_items( $stored[ $label ], $bundled[ $label ] ) );

			/*
			 * An earlier release's class kept in Elementor (fix list item 9) has no Undo: putting it back would mean
			 * writing the earlier definition, which is only ever compared, never written.
			 */
			if ( empty( $rows[ $label ]['earlier'] ) ) {
				$before[ $label ] = $stored[ $label ];
				$after[ $label ]  = Class_History::definition_hash( $bundled[ $label ] );
			}
		}

		$record = Class_Update_Service::undo_record( $before, $after, get_current_user_id(), time() );

		if ( empty( $before ) ) {
			delete_option( Class_Update_Service::UNDO_OPTION );
		} else {
			update_option( Class_Update_Service::UNDO_OPTION, $record, false );
		}

		$import = $this->write_class_definitions( $items );

		if ( ! empty( $import['failed'] ) ) {
			wp_send_json_error(
				[
					'message' => __( 'Elementor did not accept the update, so V4 Studio\'s copy was left as it was. Try again, or check that Elementor is active.', 'v4studio' ),
					'import'  => $import,
				],
				500
			);
		}

		$next = Class_Update_Service::replace_in_source( $css, $swap );
		$this->save_css( 'classes', $next, $this->parser->parse_classes( $next ), $import );

		// Updated earlier-release classes now hold this version's definition: they leave the record.
		$saved = Plugin::get_settings();

		if ( ! empty( $saved[ Elementor_Design_System_Service::EARLIER_RELEASE_CLASSES ] ) ) {
			$saved[ Elementor_Design_System_Service::EARLIER_RELEASE_CLASSES ] = array_diff_key( (array) $saved[ Elementor_Design_System_Service::EARLIER_RELEASE_CLASSES ], array_flip( $update ) );
			Plugin::update_settings( $saved );
		}

		$names   = array_map( static fn( string $label ): string => '.' . $label, $update );
		$message = sprintf(
			/* translators: %s: comma-separated class names, such as ".card-large, .accordion-header-base". */
			__( 'Updated %s to this version. Every other class was left as it is.', 'v4studio' ),
			implode( ', ', $names )
		);

		if ( ! empty( $dropped ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: comma-separated class names. */
				__( 'Left as they are because they changed since you reviewed them: %s.', 'v4studio' ),
				implode( ', ', array_map( static fn( array $drop ): string => '.' . $drop['label'], $dropped ) )
			);
		}

		wp_send_json_success(
			array_merge(
				[
					'updated' => $update,
					'dropped' => $dropped,
					'undo'    => empty( $before ) ? null : $record,
					// How many of them Undo can put back (an earlier release's class cannot; fix list item 9).
					'undoable' => count( $before ),
					'message' => $message,
				],
				Save_Revision::fresh( [ 'classes_source' ] )
			)
		);
	}

	/**
	 * Put back the classes the last Update changed, as they were before it. A class changed since (in Elementor, or in
	 * V4 Studio's copy), or with an unpublished editor draft, is left as it is and named. The record is removed after.
	 */
	public function ajax_undo_class_update(): void {
		$this->verify_ajax();

		$record = Class_Update_Service::undo_from( get_option( Class_Update_Service::UNDO_OPTION, null ) );

		if ( null === $record ) {
			wp_send_json_error( [ 'message' => __( 'There is no class update to undo. Nothing was changed.', 'v4studio' ) ], 409 );
		}

		$labels = array_keys( $record['classes'] );
		$css    = (string) ( Plugin::get_settings()['classes_css'] ?? '' );
		$stored = Class_History::group_by_class( (array) ( $this->parser->parse_classes( $css )['items'] ?? [] ) );
		$drift  = $this->service->class_value_drift( $labels );
		$drafts = $this->service->class_draft_labels();

		if ( null === $drift || null === $drafts ) {
			wp_send_json_error( [ 'message' => __( 'Elementor\'s classes could not be read, so nothing was put back.', 'v4studio' ) ], 503 );
		}

		$restore = [];
		$items   = [];
		$skipped = [];

		foreach ( $record['classes'] as $label => $entry ) {
			$previous = Class_History::group_by_class( (array) ( $this->parser->parse_classes( $entry['css'] )['items'] ?? [] ) )[ $label ] ?? null;
			$current  = $stored[ $label ] ?? null;

			if ( null === $previous || null === $current || Class_History::definition_hash( $current ) !== $entry['after'] || in_array( $label, $drift['labels'], true ) || in_array( $label, $drafts, true ) ) {
				$skipped[] = $label;
				continue;
			}

			$restore[ $label ] = $previous;
			$items             = array_merge( $items, Class_Update_Service::import_items( $current, $previous ) );
		}

		if ( empty( $restore ) ) {
			delete_option( Class_Update_Service::UNDO_OPTION );
			wp_send_json_error( [ 'message' => __( 'Every class from the last update was changed since, so nothing was put back.', 'v4studio' ), 'skipped' => $skipped ], 409 );
		}

		$import = $this->write_class_definitions( $items );

		if ( ! empty( $import['failed'] ) ) {
			wp_send_json_error( [ 'message' => __( 'Elementor did not accept the change, so nothing was put back. Try again.', 'v4studio' ), 'import' => $import ], 500 );
		}

		$next = Class_Update_Service::replace_in_source( $css, $restore );
		$this->save_css( 'classes', $next, $this->parser->parse_classes( $next ), $import );
		delete_option( Class_Update_Service::UNDO_OPTION );

		$message = sprintf(
			/* translators: %s: comma-separated class names. */
			_n( 'Put back %s as it was before the update.', 'Put back %s as they were before the update.', count( $restore ), 'v4studio' ),
			implode( ', ', array_map( static fn( string $label ): string => '.' . $label, array_keys( $restore ) ) )
		);

		if ( ! empty( $skipped ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: comma-separated class names. */
				__( 'Left as they are because they changed since the update: %s.', 'v4studio' ),
				implode( ', ', array_map( static fn( string $label ): string => '.' . $label, $skipped ) )
			);
		}

		wp_send_json_success(
			array_merge(
				[ 'restored' => array_keys( $restore ), 'skipped' => $skipped, 'message' => $message ],
				Save_Revision::fresh( [ 'classes_source' ] )
			)
		);
	}

	/** The Update Changed Classes panel: its script, stylesheet and words. */
	private function enqueue_class_update_assets(): void {
		$style      = \V4STUDIO\Asset_Path::shipped_asset( 'assets/class-updates.css' );
		$script     = \V4STUDIO\Asset_Path::shipped_asset( 'assets/class-updates.js' );
		$style_url  = $style['url'];
		$style_ver  = $style['version'];
		$script_url = $script['url'];
		$script_ver = $script['version'];

		wp_enqueue_style( 'v4studio-class-updates', $style_url, [ 'v4studio-admin' ], $style_ver );
		wp_enqueue_script( 'v4studio-class-updates', $script_url, [ 'wp-i18n' ], $script_ver, true );
		wp_set_script_translations( 'v4studio-class-updates', 'v4studio' );
		wp_localize_script(
			'v4studio-class-updates',
			'v4studioClassUpdates',
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonces'  => array_intersect_key( $this->ajax_nonces(), array_flip( [ 'review_class_updates', 'update_classes', 'undo_class_update' ] ) ),
				'i18n'    => [
					'title'          => __( 'Update Changed Classes', 'v4studio' ),
					'checking'       => __( 'Comparing V4 Studio\'s classes with Elementor. This takes a few seconds.', 'v4studio' ),
					'intro'          => __( 'These V4 Studio classes changed in this version. Tick the ones to update; each is replaced in Elementor with this version\'s definition. Classes you changed in Elementor are kept as they are.', 'v4studio' ),
					'updates'        => __( 'Updates', 'v4studio' ),
					'changed'        => __( 'Changed by you, kept', 'v4studio' ),
					'skipped'        => __( 'Skipped', 'v4studio' ),
					'none'           => __( 'None.', 'v4studio' ),
					'selectAll'      => __( 'Select All', 'v4studio' ),
					'selectNone'     => __( 'Select None', 'v4studio' ),
					'update'         => __( 'Update Selected', 'v4studio' ),
					'cancel'         => __( 'Close', 'v4studio' ),
					'working'        => __( 'Updating...', 'v4studio' ),
					'undo'           => __( 'Undo Last Update', 'v4studio' ),
					'undoing'        => __( 'Putting the classes back...', 'v4studio' ),
					'download'       => __( 'Download Previous Classes (JSON)', 'v4studio' ),
					'reviewAgain'    => __( 'Review Again', 'v4studio' ),
					// The button that waits on the server shows one of these with a spinner (presentation only).
					'busyReview'     => __( 'Reviewing…', 'v4studio' ),
					'busyAdd'        => __( 'Adding missing defaults…', 'v4studio' ),
					'busyCheck'      => __( 'Checking…', 'v4studio' ),
					'busyUndo'       => __( 'Undoing…', 'v4studio' ),
					'pleaseWait'     => __( 'Please wait.', 'v4studio' ),
					// The Classes card right after an update (state "updated").
					'updatedPill'    => __( 'Updated', 'v4studio' ),
					'justNow'        => __( 'just now', 'v4studio' ),
					'notWanted'      => __( 'Not what you wanted?', 'v4studio' ),
					'undoShort'      => __( 'Undo', 'v4studio' ),
					// The Classes card's other states, redrawn when an answer changes a fact.
					'upToDate'        => __( 'Up to date', 'v4studio' ),
					'allMatch'        => __( 'All match.', 'v4studio' ),
					/* translators: %d: number of classes. */
					'missingPill'     => __( '%d missing', 'v4studio' ),
					'needsLook'       => __( 'Needs a look', 'v4studio' ),
					/* translators: %s: release number, such as 1.0.0. */
					'earlierRelease'  => __( 'From V4 Studio %s, kept from before this install. Updating gives it this version\'s definition.', 'v4studio' ),
					// The quiet link after "Your design system has optional updates for N classes. Your changes stay as they are." (fix list item 8).
					'reviewUpdates'   => __( 'Review updates', 'v4studio' ),
					'attentionLine'   => __( 'Verify found differences in Elementor. Details has the tools to fix them.', 'v4studio' ),
					'allMatchShort'   => __( 'All match', 'v4studio' ),
					'verifiedJustNow' => __( 'verified just now', 'v4studio' ),
					'checkedJustNow'  => __( 'checked just now', 'v4studio' ),
					'addMissing'     => __( 'Add Missing Defaults', 'v4studio' ),
					'addMissingNote' => __( 'Adding the missing tokens. When it finishes, choose Update Changed Classes again.', 'v4studio' ),
					'nothingTicked'  => __( 'Tick at least one class to update.', 'v4studio' ),
					'failed'         => __( 'The request failed. Nothing was changed.', 'v4studio' ),
					/* translators: %s: release number, such as 1.0.0. */
					'released'       => __( 'Unchanged since %s.', 'v4studio' ),
					'unknown'        => __( 'This site\'s copy does not match a released version (an earlier build, or a change kept from Elementor), so it is not ticked. Tick it to update it anyway.', 'v4studio' ),
					/* translators: %s: comma-separated token names. */
					'needsTokens'    => __( 'Needs %s, which this site does not have yet. Add Missing Defaults first.', 'v4studio' ),
					'reasons'        => [
						'changed_in_elementor' => __( 'Changed in Elementor; kept as you have it.', 'v4studio' ),
						'draft'                => __( 'Has unpublished changes in Elementor\'s editor. Publish or discard them, then review again.', 'v4studio' ),
						'not_in_elementor'     => __( 'Not in Elementor (deleted there, or stored empty). Add Missing Defaults and Verify handle that.', 'v4studio' ),
						'unreadable'           => __( 'Elementor could not be read for this class.', 'v4studio' ),
					],
					/* translators: 1: property, 2: old value, 3: new value. */
					'change'         => __( '%1$s: %2$s → %3$s', 'v4studio' ),
					/* translators: 1: property, 2: value. */
					'add'            => __( 'adds %1$s: %2$s', 'v4studio' ),
					/* translators: 1: property, 2: value. */
					'remove'         => __( 'removes %1$s: %2$s', 'v4studio' ),
					/* translators: %s: a state or breakpoint, such as ":e--selected". */
					'addVariant'     => __( 'adds %s', 'v4studio' ),
					/* translators: %s: a state or breakpoint, such as ":e--selected". */
					'removeVariant'  => __( 'removes %s', 'v4studio' ),
					/* translators: %s: CSS declarations. */
					'with'           => __( '(%s)', 'v4studio' ),
					/* translators: 1: group heading, 2: number of classes. */
					'heading'        => __( '%1$s (%2$d)', 'v4studio' ),
				],
			]
		);
	}

	/**
	 * Classify the changed shipped classes against Elementor. Null when Elementor's classes cannot be read.
	 *
	 * @param string[]|null $only Limit to these classes (Update's re-check reads Elementor for just those).
	 */
	private function class_update_plan( ?array $only = null ): ?array {
		$labels = $this->service->get_global_class_labels();
		$held   = $this->service->fallback_retirement_gate()->held_class_labels();

		if ( null === $labels || null === $held ) {
			return null;
		}

		$drift = $this->service->class_value_drift( $only );

		return Class_Update_Service::classify(
			(array) ( $this->parser->parse_classes( $this->bundled_default_css( 'classes' ) )['items'] ?? [] ),
			(array) ( $this->parser->parse_classes( (string) ( Plugin::get_settings()['classes_css'] ?? '' ) )['items'] ?? [] ),
			Class_History::load(),
			[
				'present'           => array_values( array_intersect( $labels, $held ) ),
				'drift'             => null === $drift ? null : $drift['labels'],
				'drafts'            => $this->service->class_draft_labels(),
				'variables'         => array_keys( $this->elementor_shipped_values() ),
				'shipped_variables' => array_keys( $this->shipped_variable_values() ),
				'only'              => $only,
				'earlier'           => $this->service->recognised_earlier_classes(),
			]
		);
	}

	/**
	 * How many shipped classes have an optional update (no Elementor read): those the stored source holds with a
	 * definition this version changed, and those an earlier V4 Studio release left in Elementor that the last Verify
	 * found still as recognised (fix list item 9; their stored definition is already this version's, so the two never
	 * overlap).
	 */
	private function changed_class_count(): int {
		$settings = Plugin::get_settings();
		$earlier  = (array) ( $settings['last_import'][ Fallback_Retirement_Gate::STAMP_KEY ]['earlier_release_classes'] ?? [] );

		return Class_Update_Service::changed_count(
			(array) ( $this->parser->parse_classes( $this->bundled_default_css( 'classes' ) )['items'] ?? [] ),
			(array) ( $this->parser->parse_classes( (string) ( $settings['classes_css'] ?? '' ) )['items'] ?? [] )
		) + count( $earlier );
	}

	/** @return string[] */
	private function posted_class_labels(): array {
		return array_values( array_unique( array_filter( array_map( 'sanitize_html_class', array_filter( $this->get_posted_array( 'labels' ), 'is_string' ) ) ) ) );
	}

	/** The verified import, with a thrown error reported as a failed import (nothing is assumed written). */
	private function write_class_definitions( array $items ): array {
		try {
			return $this->service->import_classes_verified( $items, true );
		} catch ( \Throwable $error ) {
			return $this->failed_import_result( $error );
		}
	}
}
