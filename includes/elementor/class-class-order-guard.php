<?php
/**
 * Server-side guard for Elementor's global-class save.
 *
 * THE PROBLEM IT ADDRESSES (measured on Elementor 4.3.5)
 *
 * The editor sends its complete in-memory class order with EVERY document save, including drafts and
 * publishes that touched no class. The server stores the order it is given. A tab that loaded the
 * order earlier therefore rewrites whatever happened to the order since, for both the frontend and the
 * preview context. The editor also reports whether the tab changed the order itself:
 * `changes.order` is true only when its order differs from the one the tab loaded for that context.
 *
 * WHAT THIS DOES
 *
 * When that report is an explicit `false`, the editor is saying "I did not reorder", so the order it
 * sent is not an instruction. The guard keeps the order the server already holds for that context, and
 * applies the request's additions and deletions to it. Nothing else changes.
 *
 * ITS SCOPE
 *
 *  - It acts only when the editor reports no change (`order: false`). A reorder, a class added or deleted
 *    in the tab, and the publication of a reordered draft (`order: true`) pass through as sent, so a tab
 *    that is both stale and reorders is treated as a reorder.
 *  - It decides which order the already-authorised request carries; the request does the writing.
 *  - Whatever it cannot read passes unchanged: a missing or non-boolean flag, a malformed order, an
 *    unknown context, a missing kit or any exception.
 *
 * Contexts are handled separately and by the request's own `context` parameter: a draft save (preview)
 * is judged against the stored preview order, a publish (frontend) against the stored frontend order.
 *
 * The plugin's own writes go through the same route, and bypass the guard: they state their order.
 *
 * Disable with the `V4STUDIO_DISABLE_CLASS_ORDER_GUARD` constant or the `v4studio_class_order_guard_enabled`
 * filter.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Class_Order_Guard {

	public const ROUTE = '/elementor/v1/global-classes';

	/** @var int */
	private static int $bypass_depth = 0;

	/** @var (callable(string):?array)|null */
	private $reader;

	/**
	 * @param (callable(string):?array)|null $reader Returns the stored order for 'frontend' or 'preview', or null.
	 */
	public function __construct( ?callable $reader = null ) {
		$this->reader = $reader;
	}

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', [ $this, 'filter' ], 10, 3 );
	}

	/**
	 * Run $callback with the guard stepped aside: the plugin's own writes state their own order.
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function bypass( callable $callback ) {
		++self::$bypass_depth;

		try {
			return $callback();
		} finally {
			--self::$bypass_depth;
		}
	}

	/**
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request  \WP_REST_Request
	 * @return mixed The response, untouched; the request may have its `order` parameter replaced.
	 */
	public function filter( $response, $handler, $request ) {
		// A response that is already an error is passed on untouched.
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		try {
			if ( self::$bypass_depth > 0 || ! $this->enabled() || ! is_object( $request ) ) {
				return $response;
			}

			if ( 'PUT' !== $request->get_method() || self::ROUTE !== $request->get_route() ) {
				return $response;
			}

			// WordPress runs this filter BEFORE the route's permission callback. The guard authorises nothing and
			// Elementor still performs its own check afterwards; but it must not read or decide anything for a
			// request Elementor is about to reject, so it runs the route's own callback first and stays out unless it passes.
			if ( ! self::permitted( $handler, $request ) ) {
				return $response;
			}

			$context = $this->context( $request->get_param( 'context' ) );

			if ( null === $context ) {
				return $response;
			}

			$current = $this->read( $context );

			if ( null === $current ) {
				return $response;
			}

			$decision = self::decide( $request->get_param( 'changes' ), $request->get_param( 'order' ), $current );

			if ( 'preserve' === $decision['action'] ) {
				$request->set_param( 'order', $decision['order'] );
			}
		} catch ( \Throwable $error ) {
			unset( $error ); // Fail open: the guard must never be the reason a save fails.
		}

		return $response;
	}

	/**
	 * The pure decision.
	 *
	 * @param mixed    $changes The request's `changes` parameter.
	 * @param mixed    $client  The request's `order` parameter.
	 * @param string[] $current The order the server holds for the request's context.
	 * @return array{action:string,reason:string,order:string[]} `action` is `pass` or `preserve`.
	 */
	public static function decide( $changes, $client, array $current ): array {
		$pass = static function ( string $reason ) use ( $current ): array {
			return [ 'action' => 'pass', 'reason' => $reason, 'order' => $current ];
		};

		if ( ! is_array( $changes ) || ! array_key_exists( 'order', $changes ) ) {
			return $pass( 'flag-missing' );
		}

		// Strictly the boolean false. Anything else (true, null, "false", 0) is ambiguous or a reorder.
		if ( false !== $changes['order'] ) {
			return $pass( true === $changes['order'] ? 'reorder-reported' : 'flag-ambiguous' );
		}

		if ( ! is_array( $client ) || ! self::is_id_list( $client ) ) {
			return $pass( 'order-malformed' );
		}

		$added   = self::id_list( $changes['added'] ?? [] );
		$deleted = self::id_list( $changes['deleted'] ?? [] );

		if ( null === $added || null === $deleted ) {
			return $pass( 'lists-malformed' );
		}

		$client = array_values( $client );

		if ( $client === $current && empty( $added ) && empty( $deleted ) ) {
			return $pass( 'identical' );
		}

		// The stored order, minus what this request deletes.
		$order = array_values( array_diff( $current, $deleted ) );

		// Additions go where the sender put them, relative to the classes both sides know: directly after
		// the nearest preceding known class in the sender's list, or first when there is none.
		$in_order = array_flip( $order );

		foreach ( $added as $id ) {
			if ( isset( $in_order[ $id ] ) ) {
				continue;
			}

			$index  = array_search( $id, $client, true );
			$anchor = null;

			if ( false !== $index ) {
				for ( $i = $index - 1; $i >= 0; $i-- ) {
					if ( isset( $in_order[ $client[ $i ] ] ) ) {
						$anchor = $client[ $i ];
						break;
					}
				}
			}

			if ( null !== $anchor ) {
				array_splice( $order, (int) array_search( $anchor, $order, true ) + 1, 0, [ $id ] );
			} elseif ( false !== $index ) {
				array_unshift( $order, $id );
			} else {
				$order[] = $id; // Named as added but absent from the sender's list: lowest priority.
			}

			$in_order = array_flip( $order );
		}

		if ( $order === $current && $client === $current ) {
			return $pass( 'identical' );
		}

		return [ 'action' => 'preserve', 'reason' => 'no-reorder-reported', 'order' => $order ];
	}

	/**
	 * Whether the route's own permission callback accepts this request. Anything else (no callback, an error,
	 * a falsy result) means the guard does nothing; the request then meets Elementor's check unchanged.
	 *
	 * @param mixed $handler The matched route handler.
	 * @param mixed $request \WP_REST_Request
	 */
	private static function permitted( $handler, $request ): bool {
		if ( ! is_array( $handler ) || empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
			return false;
		}

		$permission = call_user_func( $handler['permission_callback'], $request );

		return ! ( $permission instanceof \WP_Error ) && (bool) $permission; // WordPress's own reading of the result.
	}

	/** @param mixed $value */
	private function context( $value ): ?string {
		if ( null === $value || '' === $value || 'frontend' === $value ) {
			return 'frontend'; // Elementor's own default for the route.
		}

		return 'preview' === $value ? 'preview' : null;
	}

	private function read( string $context ): ?array {
		if ( null !== $this->reader ) {
			$order = call_user_func( $this->reader, $context );

			return is_array( $order ) ? array_values( array_filter( $order, 'is_string' ) ) : null;
		}

		if ( ! class_exists( '\Elementor\Modules\GlobalClasses\Global_Classes_Order' ) || ! class_exists( '\Elementor\Plugin' ) || empty( \Elementor\Plugin::$instance->kits_manager ) ) {
			return null;
		}

		$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit();

		if ( ! $kit ) {
			return null;
		}

		$order = \Elementor\Modules\GlobalClasses\Global_Classes_Order::make( $kit )->set_preview( 'preview' === $context )->get_order();

		return is_array( $order ) ? array_values( array_filter( $order, 'is_string' ) ) : null;
	}

	private function enabled(): bool {
		if ( defined( 'V4STUDIO_DISABLE_CLASS_ORDER_GUARD' ) && V4STUDIO_DISABLE_CLASS_ORDER_GUARD ) {
			return false;
		}

		return (bool) apply_filters( 'v4studio_class_order_guard_enabled', true );
	}

	/** @param mixed $value */
	private static function is_id_list( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}

		foreach ( $value as $id ) {
			if ( ! is_string( $id ) || '' === $id ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param mixed $value
	 * @return string[]|null
	 */
	private static function id_list( $value ): ?array {
		return self::is_id_list( $value ) ? array_values( $value ) : null;
	}
}
