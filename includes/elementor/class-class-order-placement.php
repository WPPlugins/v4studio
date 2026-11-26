<?php
/**
 * Where a class that did not exist before goes in the kit order, without moving any class that did.
 *
 * Elementor treats the kit's global-class order as priority-DESCENDING: index 0 wins at equal
 * specificity, and the stylesheet is emitted in reverse of the list.
 *
 * WHAT THIS GUARANTEES
 *
 * Adding a class, a targeted update or a reset must not change the relative order of any class that
 * already exists. The order an operator, an editor session or an earlier write left behind is
 * state this plugin does not own, and re-ranking it as a side effect moved 672 classes on a
 * test install for a three-class write. Nothing here re-ranks existing classes.
 *
 * HOW A NEW CLASS IS PLACED
 *
 *   1. Existing classes keep their exact relative order. Only insertions are made.
 *   2. A new class that the source registry ranks goes immediately AFTER the nearest existing
 *      class that the source declares later (the smallest rank above its own). Later in the
 *      source is higher priority, so that class sits earlier in the list and the new class lands
 *      directly beneath it, which is where it would be if the list had been built from the source.
 *      If no existing class is declared later, the new class is the last in the source and goes
 *      first (index 0).
 *   3. New classes are placed in descending rank, so one new class can anchor on another.
 *   4. A new class the registry does not rank, or any new class when no registry is available, is
 *      appended at the end (lowest priority), exactly where the previous importer left it.
 *   5. With no existing classes at all (a fresh install) the placement degrades to a plain sort by
 *      descending rank, which is the order the source implies.
 *
 * Removed classes simply leave the list; the order of the remainder is untouched. That is done by
 * the delete path itself, not here.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Class_Order_Placement {

	/**
	 * @param string[]               $order   Current kit order (index 0 is highest priority).
	 * @param string[]               $new_ids Ids to place. Any already in $order are ignored.
	 * @param array<string,string>   $labels  id => label, for the existing AND the new classes.
	 * @param array<string,int>      $rank    label => source rank (higher = declared later = higher priority).
	 * @return array{order:string[],placed:array<string,int>,appended:string[]}
	 *         `placed` maps each new id to its final index; `appended` lists the ones that went to the end.
	 */
	public static function place( array $order, array $new_ids, array $labels, array $rank ): array {
		$order = array_values( array_unique( array_filter( $order, 'is_string' ) ) );
		$known = array_flip( $order );
		$new   = [];

		foreach ( $new_ids as $id ) {
			if ( is_string( $id ) && '' !== $id && ! isset( $known[ $id ] ) && ! isset( $new[ $id ] ) ) {
				$new[ $id ] = true;
			}
		}

		$new      = array_keys( $new );
		$ranked   = [];
		$unranked = [];

		foreach ( $new as $id ) {
			$label = (string) ( $labels[ $id ] ?? '' );

			if ( '' !== $label && isset( $rank[ $label ] ) ) {
				$ranked[ $id ] = (int) $rank[ $label ];
			} else {
				$unranked[] = $id;
			}
		}

		// Descending rank; ties fall back to the id so the result never depends on input order.
		uksort(
			$ranked,
			static function ( $a, $b ) use ( $ranked ) {
				return $ranked[ $b ] <=> $ranked[ $a ] ?: strcmp( (string) $a, (string) $b );
			}
		);

		if ( empty( $order ) ) {
			$order = array_keys( $ranked );
			$ranked = [];
		}

		foreach ( $ranked as $id => $r ) {
			$anchor_index = null;
			$anchor_rank  = null;

			foreach ( $order as $index => $existing_id ) {
				$existing_label = (string) ( $labels[ $existing_id ] ?? '' );

				if ( '' === $existing_label || ! isset( $rank[ $existing_label ] ) ) {
					continue;
				}

				$existing_rank = (int) $rank[ $existing_label ];

				if ( $existing_rank <= $r ) {
					continue;
				}

				// The nearest later-declared class; on a tie the earliest in the list, so the choice is stable.
				if ( null === $anchor_rank || $existing_rank < $anchor_rank ) {
					$anchor_rank  = $existing_rank;
					$anchor_index = $index;
				}
			}

			array_splice( $order, null === $anchor_index ? 0 : $anchor_index + 1, 0, [ $id ] );
		}

		foreach ( $unranked as $id ) {
			$order[] = $id;
		}

		$positions = array_flip( $order );
		$placed    = [];

		foreach ( $new as $id ) {
			$placed[ $id ] = (int) $positions[ $id ];
		}

		return [
			'order'    => $order,
			'placed'   => $placed,
			'appended' => $unranked,
		];
	}
}
