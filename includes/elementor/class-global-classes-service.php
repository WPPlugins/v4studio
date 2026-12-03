<?php
/**
 * Elementor global classes service.
 *
 * Import, validation, identity mapping and repository access for Elementor V4 classes.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Global_Classes_Service {

	/**
	 * The variants class writes replaced (Font_Stack_Repair::variant_key()) that no font stack repair has settled
	 * yet. Kept apart from the settings and written as soon as the class write lands, so it survives a request the
	 * host stops before the repair and the settings save run. See repair_font_stacks().
	 */
	public const FONT_STACK_REWRITES_OPTION = 'v4studio_font_stack_rewrites';

	/** @var callable */
	private $get_status;
	/** @var callable */
	private $empty_result;
	/** @var callable */
	private $existing_variables_by_label;
	/** @var callable */
	private $map_declarations;

	/** @var Global_Class_Order_Resolver|null */
	private ?Global_Class_Order_Resolver $order_resolver = null;

	/**
	 * Dependencies are injected as closures created inside the service, preserving its
	 * private scope. Nothing here edits the site's pages.
	 */
	public function __construct(
		callable $get_status,
		callable $empty_result,
		callable $existing_variables_by_label,
		callable $map_declarations
	) {
		$this->get_status                  = $get_status;
		$this->empty_result                = $empty_result;
		$this->existing_variables_by_label = $existing_variables_by_label;
		$this->map_declarations            = $map_declarations;
	}

	/**
	 * Lazily built so the resolver is constructed once per request and stays swappable
	 * in tests. It reads settings through the plugin's own accessor, which is what makes
	 * `settings['classes_css']` — the CSS this site was actually built from — the
	 * authoritative registry rather than the shipped factory defaults.
	 */
	private function order_resolver(): Global_Class_Order_Resolver {
		if ( null === $this->order_resolver ) {
			$this->order_resolver = new Global_Class_Order_Resolver();
		}

		return $this->order_resolver;
	}

	public function import_classes( array $classes, bool $update_existing = true ): array {
		$result = call_user_func( $this->empty_result );
		$status = call_user_func( $this->get_status );

		/*
		 * Only standard CSS properties are imported (CSS_Value_Utils::is_known_css_property()),
		 * on every path: Elementor props, custom CSS and the fallback stylesheet. Anything else
		 * is named here, so a typo is reported instead of vanishing.
		 */
		foreach ( $classes as $class ) {
			foreach ( array_keys( is_array( $class['declarations'] ?? null ) ? $class['declarations'] : [] ) as $property ) {
				if ( CSS_Value_Utils::is_unrecognised_css_property( (string) $property ) ) {
					$result['warnings'][] = sprintf(
						/* translators: 1: CSS property name, 2: class selector such as .card. */
						__( '%1$s in %2$s is not a standard CSS property, so it was skipped.', 'v4studio' ),
						(string) $property,
						(string) ( $class['selector'] ?? '' )
					);
				}
			}
		}

		if ( ! $status['elementor_active'] || ! $status['global_classes_rest_api'] || ! $status['global_repository'] ) {
			$result['warnings'][] = __( 'Elementor V4 global classes API was not found. Parsed classes were saved as fallback data only.', 'v4studio' );
			$result['fallback']   = true;
			return $result;
		}

		$existing = $this->get_existing_global_classes();

		if ( null === $existing ) {
			$result['warnings'][] = __( 'Elementor class data could not be read safely. Parsed classes were saved as fallback data only.', 'v4studio' );
			$result['fallback']   = true;
			return $result;
		}

		$items = $existing['items'];
		$order = $existing['order'];
		$added = [];
		$modified = [];
		$variable_ids = call_user_func( $this->existing_variables_by_label );

		$grouped_classes = [];

		foreach ( $classes as $class ) {
			$class_name = sanitize_html_class( (string) ( $class['class_name'] ?? '' ) );
			if ( '' !== $class_name ) {
				$grouped_classes[ $class_name ][] = $class;
			} else {
				$result['skipped'][] = [
					'selector' => $class['selector'] ?? '',
					'reason'   => __( 'The class name could not be converted to a safe Elementor class label.', 'v4studio' ),
				];
			}
		}

		foreach ( $grouped_classes as $class_name => $class_group ) {
			$id = $this->find_existing_class_id( $items, $class_name );
			$is_existing = '' !== $id;

			// An existing record that carries no declarations at all is a broken shell, not a
			// user's class. Skipping it (as a plain non-updating import does) strands it forever:
			// the seeding path passes $update_existing = false, so nothing could ever repair it,
			// and Elementor renders nothing for it. Thirteen classes on the reference install were
			// in exactly this state — .z-index-overlay and twelve border utilities — left behind by an
			// older mapper. Repairing only EMPTY records fills them in without touching a class the
			// user has actually customised.
			if ( $is_existing && ! $update_existing && ! $this->is_empty_class_item( $items[ $id ] ?? null ) ) {
				foreach ( $class_group as $class ) {
					$result['skipped'][] = [
						'selector' => $class['selector'] ?? '.' . $class_name,
						'reason'   => __( 'A matching Elementor class already exists and was left unchanged.', 'v4studio' ),
					];
				}
				continue;
			}

			if ( '' === $id ) {
				$id = $this->make_class_id( $class_name );
			}

			/*
			 * Seed from the variants Elementor already holds for this class.
			 *
			 * Starting empty would write the item wholesale, so importing a single desktop rule for
			 * an existing class would delete its tablet, mobile and state variants.
			 *
			 * `$touched` gives first-touch-replaces semantics. A variant this import defines is
			 * rebuilt from the incoming declarations, so removing a declaration from the source
			 * CSS still removes it; a variant the import does not mention is preserved untouched.
			 */
			$variants = [];
			$variant_index = [];
			$touched = [];
			$imported_group = [];
			$removals = [];

			if ( $is_existing && is_array( $items[ $id ]['variants'] ?? null ) ) {
				foreach ( $items[ $id ]['variants'] as $existing_variant ) {
					if ( ! is_array( $existing_variant ) ) {
						continue;
					}

					$existing_meta       = is_array( $existing_variant['meta'] ?? null ) ? $existing_variant['meta'] : [];
					$existing_breakpoint = (string) ( $existing_meta['breakpoint'] ?? 'desktop' );
					$existing_state      = $existing_meta['state'] ?? null;
					$existing_key        = $existing_breakpoint . '|' . ( null === $existing_state ? '' : (string) $existing_state );

					if ( isset( $variant_index[ $existing_key ] ) ) {
						continue; // duplicate meta already carried once
					}

					$variant_index[ $existing_key ] = count( $variants );
					$variants[]                     = $existing_variant;
				}
			}

			foreach ( $class_group as $class ) {
				$declarations = is_array( $class['declarations'] ?? null ) ? $class['declarations'] : [];
				$mapped = call_user_func( $this->map_declarations,  $declarations, $variable_ids );
				$custom_css = $this->encode_atomic_custom_css( $mapped['unmapped'] );
				$state = sanitize_key( (string) ( $class['state'] ?? '' ) );
				$breakpoint = sanitize_key( (string) ( $class['breakpoint'] ?? 'desktop' ) );
				$supported_states = [ '', 'hover', 'active', 'focus', 'checked', 'e--selected' ];
				if ( '' === $breakpoint ) {
					$breakpoint = 'desktop';
				}

				if ( ! in_array( $state, $supported_states, true ) ) {
					$result['skipped'][] = [
						'selector' => $class['selector'] ?? '.' . $class_name,
						'reason'   => __( 'This state is not supported by Elementor global classes.', 'v4studio' ),
					];
					continue;
				}

				/*
				 * An item marked `remove_variant` removes that (breakpoint, state) variant from an existing class and
				 * adds nothing. Only Update Changed Classes sends it, for a variant a shipped definition no longer has
				 * (and its undo, for a variant the update added); every other import leaves untouched variants alone.
				 */
				if ( ! empty( $class['remove_variant'] ) ) {
					$removals[ $breakpoint . '|' . ( '' === $state ? '' : $state ) ] = true;
					continue;
				}

				if ( ! empty( $mapped['props'] ) || null !== $custom_css ) {
					$variant = [
						'meta'  => [
							'breakpoint' => $breakpoint,
							'state'      => '' === $state ? null : $state,
						],
						'props' => $mapped['props'],
					];

					if ( null !== $custom_css ) {
						$variant['custom_css'] = [ 'raw' => $custom_css ];
					}

					/*
					 * MERGE by (breakpoint, state) rather than append.
					 *
					 * A class group can legitimately contain the same breakpoint twice — the same
					 * selector written more than once in the source CSS, or two media queries that
					 * resolve to one Elementor breakpoint. Appending gave Elementor several
					 * variants with identical meta, and it renders them all: measured on the
					 * running install, `bento-cta` carried THREE identical desktop variants and
					 * `animate-sequence__item` two empty ones.
					 *
					 * Later declarations win within a variant, which is what the same selector
					 * appearing twice in a stylesheet already means in CSS.
					 */
					$variant_key = $breakpoint . '|' . ( '' === $state ? '' : $state );

					if ( isset( $variant_index[ $variant_key ] ) ) {
						$existing = $variant_index[ $variant_key ];

						if ( empty( $touched[ $variant_key ] ) ) {
							/*
							 * First rule this import contributes to this (breakpoint, state):
							 * replace the stored variant outright, so a declaration removed from
							 * the source CSS is genuinely removed rather than lingering forever.
							 */
							$variants[ $existing ] = $variant;
							$touched[ $variant_key ] = true;
						} else {
							// Same selector written twice in one import: later declarations win,
							// which is what a repeated selector already means in CSS.
							$variants[ $existing ]['props'] = array_merge( $variants[ $existing ]['props'], $variant['props'] );

							/*
							 * custom_css merges DECLARATION BY DECLARATION, not block by block.
							 *
							 * Replacing the whole block meant a second rule dropped everything
							 * the first one contributed:
							 *
							 *   .example { unsupported-a: 1; }
							 *   .example { unsupported-b: 2; }
							 *
							 * kept only `unsupported-b`, which is not what a repeated selector
							 * means in CSS. Only a later declaration of the SAME property may
							 * replace an earlier value.
							 */
							$merged_custom_css = $this->merge_custom_css(
								$variants[ $existing ]['custom_css'] ?? null,
								$variant['custom_css'] ?? null
							);

							if ( null === $merged_custom_css ) {
								unset( $variants[ $existing ]['custom_css'] );
							} else {
								$variants[ $existing ]['custom_css'] = $merged_custom_css;
							}
						}
					} else {
						$touched[ $variant_key ] = true;
						$variant_index[ $variant_key ] = count( $variants );
						$variants[] = $variant;
					}

					$imported_group[] = $class;
				} else {
					$result['skipped'][] = [
						'selector' => $class['selector'] ?? '.' . $class_name,
						'reason'   => __( 'This class did not contain declarations that could be imported.', 'v4studio' ),
					];
				}
			}

			if ( ! empty( $removals ) ) {
				$kept_variants = [];

				foreach ( $variants as $variant ) {
					$variant_meta = is_array( $variant['meta'] ?? null ) ? $variant['meta'] : [];
					$variant_key  = (string) ( $variant_meta['breakpoint'] ?? 'desktop' ) . '|' . ( null === ( $variant_meta['state'] ?? null ) ? '' : (string) $variant_meta['state'] );

					if ( ! isset( $removals[ $variant_key ] ) || ! empty( $touched[ $variant_key ] ) ) {
						$kept_variants[] = $variant;
					}
				}

				if ( count( $kept_variants ) === count( $variants ) && empty( $imported_group ) ) {
					continue; // nothing to remove and nothing imported: no write for this class
				}

				$variants = $kept_variants;
			}

			if ( empty( $variants ) ) {
				continue;
			}

			$item = [
				'id'       => $id,
				'type'     => 'class',
				'label'    => $class_name,
				'variants' => $variants,
			];

			if ( ! $this->is_valid_elementor_class_item( $id, $item ) ) {
				foreach ( $imported_group as $class ) {
					$result['skipped'][] = [
						'selector' => $class['selector'] ?? '.' . $class_name,
						'reason'   => __( 'Elementor rejected this class structure during validation.', 'v4studio' ),
					];
				}
				continue;
			}

			$items[ $id ] = $item;
			$result['imported'] = array_merge( $result['imported'], $imported_group );
			/*
			 * The id this class actually landed on, reported back by label.
			 *
			 * A caller records ownership from this rather than resolving the id by a label search
			 * afterwards. The difference matters: a search asks "is there exactly one class with
			 * this name", which can be true of a class the operator wrote. This is the id the
			 * import itself wrote, which is ownership rather than a coincidence of naming.
			 */
			$result['class_ids'][ $class_name ] = $id;

			/*
			 * The variants this import REPLACED, as Font_Stack_Repair::variant_key() names them.
			 *
			 * A replaced variant's custom_css is rebuilt from the imported CSS, which never holds
			 * the generated font fallback -- that lives only in Elementor. Without this list the
			 * repair that runs after the save found its declaration gone, took V4's own rewrite
			 * for a user deletion, tombstoned it, and the fallback never came back. Reported only
			 * when there is something to report, so every other import result is unchanged.
			 */
			foreach ( array_keys( $touched ) as $touched_key ) {
				$parts = explode( '|', (string) $touched_key, 2 );
				$result['rewritten_variants'][] = $id . '::' . $parts[0] . '::' . ( $parts[1] ?? '' );
			}

			// A kit label can survive without its class-post lookup after a kit import.
			// Elementor skips modified IDs without that lookup; added IDs recreate a kit-owned
			// post through its API while preserving the ID referenced by existing documents.
			if ( $is_existing && ! isset( $existing['missing_ids'][ $id ] ) ) {
				$modified[] = $id;
				} else {
					/*
					 * A class that did not exist before. It is NOT appended here: where it goes is decided
					 * once, below, by Class_Order_Placement, which leaves every existing class where it is.
					 */
					$added[] = $id;
				}

		}

		if ( $this->preview_only ) {
			// preview_class_items(): what this import WOULD write, by class id, and nothing is sent.
			$this->preview_items = array_intersect_key( $items, array_flip( array_merge( $added, $modified ) ) );

			return $result;
		}

		$added = array_values( array_unique( $added ) );
		$modified = array_values( array_unique( $modified ) );

		if ( empty( $added ) && empty( $modified ) ) {
			return $result;
		}

		$current_order = array_values( array_unique( $order ) );

		/*
		 * PRESERVE THE ORDER; PLACE ONLY WHAT IS NEW.
		 *
		 * This used to hand the whole managed set to the order resolver, which re-ranked every class the source
		 * knew about -- 672 positions moved on a test install for a three-class write -- and silently
		 * discarded any order an operator or an editor session had arranged. A write now changes the order in
		 * one way only: a class that did not exist yet is inserted by Class_Order_Placement.
		 */
		$labels = [];

		foreach ( $items as $item_id => $item_record ) {
			$labels[ $item_id ] = is_array( $item_record ) ? (string) ( $item_record['label'] ?? '' ) : '';
		}

		$rank = [];

		if ( ! empty( $added ) ) {
			$resolver = $this->order_resolver();
			$rank     = $resolver->source_rank( $resolver->default_sources() )['rank'];
		}

		$placement = Class_Order_Placement::place( $current_order, $added, $labels, $rank );
		$order     = $placement['order'];

		if ( ! empty( $added ) ) {
			$result['order'] = [
				'preserved' => true,
				'placed'    => array_map( static fn( $index ) => (int) $index, $placement['placed'] ),
				'appended'  => array_values( array_filter( array_map( static fn( $placed_id ) => $labels[ $placed_id ] ?? '', $placement['appended'] ) ) ),
			];
		}

		$request = new WP_REST_Request( 'PUT', '/elementor/v1/global-classes' );
		$request->set_param( 'context', 'frontend' );
		$request->set_param(
			'changes',
			[
				'added'    => $added,
				'deleted'  => [],
				'modified' => $modified,
				'order'    => $order !== $current_order,
			]
		);
		$request->set_param( 'items', $items );
		$request->set_param( 'order', $order );

		$response = Class_Order_Guard::bypass( static fn() => rest_do_request( $request ) );

		if ( $response->is_error() || $response->get_status() >= 400 ) {
			$data = $response->get_data();
			$result['failed'][] = [
				'item'   => 'classes',
				'reason' => $data['message'] ?? __( 'Elementor rejected the global classes payload.', 'v4studio' ),
			];
			$result['imported'] = [];
			/*
			 * Elementor wrote nothing, so nothing is owned. Leaving the ids behind would let a
			 * caller record ownership of a class this import did not create -- the exact shape of
			 * "a failed import must record nothing".
			 */
			$result['class_ids'] = [];
			$result['fallback'] = true;

			return $result;
		}

		/*
		 * The written map and the ids this call touched are recorded so a caller can verify the
		 * write without re-deriving them. Verification itself lives in import_classes_verified()
		 * rather than here: import_classes() is heavily characterised, and a read-back inside it
		 * would change its recorded repository-call pattern for every existing caller.
		 */
		$this->last_written = [
			'items' => $items,
			'ids'   => array_values( array_unique( array_merge( $added, $modified ) ) ),
		];

		return $result;
	}

	/**
	 * @var array{items:array,ids:array}
	 */
	private $last_written = [ 'items' => [], 'ids' => [] ];

	/** Set only inside preview_class_items(). */
	private bool $preview_only = false;

	/** @var array|null */
	private $preview_items = null;

	/**
	 * The class records an import of these classes would write, keyed by Elementor class id, built by
	 * import_classes() itself (the same grouping, the same mapper, the same merge with the variants
	 * Elementor already holds) and stopped before anything is sent. Nothing is written. Null when
	 * Elementor's classes cannot be read.
	 *
	 * This is what lets a check compare a class with V4 Studio's definition in Elementor's own
	 * notation: the record Elementor holds and the record the importer would write are both typed
	 * props, so a value spelled differently in CSS (0px against 0, a keyword against its
	 * percentages) is not mistaken for a change.
	 *
	 * @param array<int, array> $classes Parsed class items.
	 */
	public function preview_class_items( array $classes ): ?array {
		$this->preview_only  = true;
		$this->preview_items = null;

		try {
			$result = $this->import_classes( $classes, true );
		} finally {
			$this->preview_only = false;
		}

		$items               = $this->preview_items;
		$this->preview_items = null;

		if ( ! empty( $result['fallback'] ) ) {
			return null;
		}

		return $items ?? [];
	}

	/**
	 * Import, then read the records back through Elementor and confirm they survived.
	 *
	 * A 200 from the endpoint means Elementor ACCEPTED the payload, not that it stored what was
	 * sent. This is the entry point for callers that need the write proven rather than assumed;
	 * it returns import_classes()' structured result with any verification problems appended to
	 * `failed` and an `unverified` flag set.
	 *
	 * On a verification failure it deliberately does NOT clear `imported` and does NOT touch
	 * stored source data: the write may be partially applied, and destroying the only
	 * recoverable copy because a check failed is precisely the wrong response.
	 */
	/**
	 * Make WordPress's view of the current user's capabilities CURRENT before the import route
	 * is asked to authorize it.
	 *
	 * Elementor gates PUT /elementor/v1/global-classes on
	 * `current_user_can( 'elementor_global_classes_update_class' )`. That capability is granted to
	 * the administrator ROLE by Elementor's Global_Classes_Database_Updater migration, which runs
	 * on `admin_init`. WordPress, however, derived the current WP_User's `allcaps` during
	 * authentication -- before `admin_init` ran at all. For the remainder of that request the ROLE
	 * has the capability and the USER OBJECT does not.
	 *
	 * This is why moving V4 later in `admin_init` cannot fix it, and priority 15 was proven not to:
	 * no priority helps when the staleness is in the user object rather than in the ordering. On a
	 * site where Elementor's one-shot activation redirect had already been consumed -- the normal
	 * state of any site where Elementor was activated before V4 -- the first request that reached
	 * V4 imported 132 variables (their routes check `is_user_logged_in()`) and zero classes,
	 * recording "Sorry, you are not allowed to do that." while the role already held the capability.
	 *
	 * WHAT THIS DOES AND DOES NOT DO. `WP_User::get_role_caps()` recomputes `allcaps` in memory
	 * from the roles the user already has, then overlays the user's own `caps`. It is the narrowest
	 * supported mechanism for this:
	 *
	 *   - it GRANTS nothing. No add_cap() on any user or role, no capability of V4's invention, and
	 *     nothing is persisted -- there is no write of any kind, to user meta or to the roles option
	 *   - it preserves MULTIPLE ROLES: `$this->roles` is rebuilt from the user's own caps
	 *   - it preserves DIRECT USER CAPABILITIES, and they still win: user caps are overlaid last,
	 *     so a user-specific `false` continues to deny what the role grants
	 *   - it does not touch capability FILTERS or meta-cap mapping. `user_has_cap`, `map_meta_cap`
	 *     and super-admin handling all run inside `has_cap()` afterwards, exactly as before
	 *
	 * `current_user_can()` remains the sole authority and is not replaced, wrapped or second-guessed:
	 * this only ensures it is deciding on current data. The REST route runs its own permission
	 * callback regardless, and if authorization is still refused the caller's existing structured
	 * error is preserved unchanged.
	 *
	 * Scope is deliberately narrow. It runs on the class-import path only -- the one path that
	 * depends on a capability granted mid-request -- it returns immediately when the capability is
	 * already visible, and it refreshes at most once per request.
	 */
	private function refresh_current_user_capabilities(): void {
		static $refreshed = false;

		if ( $refreshed ) {
			return;
		}

		/*
		 * Elementor's own capability, named as a local literal rather than a class constant.
		 * A constant here would be a public-contract addition, and this is an implementation detail. V4 must never define,
		 * grant or alter this capability -- only ask WordPress about it.
		 * Source: Elementor\Modules\GlobalClasses\Database\Migrations\Add_Capabilities::UPDATE_CLASS.
		 */
		$capability = 'elementor_global_classes_update_class';

		// Already authorized: nothing is stale, so do nothing at all.
		if ( current_user_can( $capability ) ) {
			return;
		}

		$user = wp_get_current_user();

		// No authenticated user is not a staleness problem, and refreshing an empty user cannot
		// create one. Fail closed by leaving it alone.
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return;
		}

		$refreshed = true;
		$user->get_role_caps();
	}

	public function import_classes_verified( array $classes, bool $update_existing = true ): array {
		$this->last_written = [ 'items' => [], 'ids' => [] ];

		/*
		 * Before anything is sent: Elementor's capability may have been granted to the role during
		 * THIS request, after the current user object was built. See the method for why a hook
		 * priority cannot address that. This authorizes nothing -- it only lets
		 * current_user_can() decide on current data.
		 */
		$this->refresh_current_user_capabilities();

		/*
		 * Every class the caller meant to end up stored, captured BEFORE the import so a no-op
		 * still has something to verify. Without this, an import that wrote nothing — because
		 * every class already existed — would have an empty id list and pass by default, which
		 * is indistinguishable from the classes having been deleted.
		 */
		$intended_labels = [];
		foreach ( $classes as $class ) {
			$label = sanitize_html_class( (string) ( $class['class_name'] ?? '' ) );

			if ( '' !== $label ) {
				$intended_labels[ $label ] = true;
			}
		}
		$intended_labels = array_keys( $intended_labels );

		$result = $this->import_classes( $classes, $update_existing );

		if ( ! empty( $result['failed'] ) || ! empty( $result['fallback'] ) ) {
			return $result; // already failed; nothing was necessarily written
		}

		// Elementor took the write, so the variants it replaced have lost their managed font stacks until a repair
		// puts them back. Remembered now, before anything else can stop this request.
		$this->remember_font_stack_rewrites( (array) ( $result['rewritten_variants'] ?? [] ) );

		$problems = $this->verify_written_classes(
			$this->last_written['items'],
			$this->last_written['ids'],
			$intended_labels
		);

		if ( empty( $problems ) ) {
			return $result;
		}

		foreach ( $problems as $reason ) {
			$result['failed'][] = [
				'item'   => 'classes',
				'reason' => $reason,
			];
		}

		$result['unverified'] = true;

		return $result;
	}

	/**
	 * Read written classes back through Elementor and prove they survived.
	 *
	 * FAILS CLOSED. If the repository cannot be read, or an intended class cannot be resolved,
	 * that is reported as a problem — never silently treated as success. An empty id list is not
	 * a free pass either: `$intended_labels` is still resolved and checked, which is what makes
	 * an idempotent no-op import verifiable rather than automatically "fine".
	 *
	 * Comparison covers property keys, semantic property VALUES, and decoded Elementor-owned
	 * `custom_css` — see Elementor_Write_Verifier for the permitted normalisation rules.
	 *
	 * @param array    $items           Class map that was written, keyed by class id.
	 * @param string[] $ids             Ids added or modified by this call.
	 * @param string[] $intended_labels Every class label the caller meant to end up stored.
	 * @return string[] Problems; empty means verified.
	 */
	public function verify_written_classes( array $items, array $ids, array $intended_labels = [] ): array {
		$ids             = array_values( array_unique( array_filter( $ids, 'is_string' ) ) );
		$intended_labels = array_values( array_unique( array_filter( $intended_labels, 'is_string' ) ) );

		if ( empty( $ids ) && empty( $intended_labels ) ) {
			return [ __( 'Nothing was identified to verify, so the write could not be confirmed.', 'v4studio' ) ];
		}

		$existing = $this->get_existing_global_classes();

		if ( null === $existing || ! is_array( $existing['items'] ?? null ) ) {
			// Fail closed: unreadable is unverified, not verified.
			return [ __( 'Elementor class storage could not be read back, so the write is unverified.', 'v4studio' ) ];
		}

		$stored   = $existing['items'];
		$verifier = new Elementor_Write_Verifier();
		$problems = $verifier->verify_classes( $items, $stored, $ids );

		/*
		 * Classes the import did not rewrite (an idempotent no-op, or one skipped because it
		 * already existed) still have to be present and non-empty. Otherwise "nothing to do"
		 * and "the class is gone" look identical.
		 */
		$labels_by_id = [];
		foreach ( $stored as $stored_id => $stored_item ) {
			if ( is_array( $stored_item ) && is_string( $stored_item['label'] ?? null ) ) {
				$labels_by_id[ $stored_item['label'] ] = $stored_id;
			}
		}

		foreach ( $intended_labels as $label ) {
			$resolved_id = $labels_by_id[ $label ] ?? null;

			if ( null === $resolved_id ) {
				$problems[] = sprintf(
					/* translators: %s: class label. */
					__( '%s could not be resolved in Elementor after the import.', 'v4studio' ),
					$label
				);
				continue;
			}

			if ( in_array( $resolved_id, $ids, true ) ) {
				continue; // already compared in full above
			}

			if ( $this->is_empty_class_item( $stored[ $resolved_id ] ?? null ) ) {
				$problems[] = sprintf(
					/* translators: %s: class label. */
					__( '%s is stored in Elementor but holds no declarations.', 'v4studio' ),
					$label
				);
			}
		}

		return array_values( array_unique( $problems ) );
	}


	/**
	 * Merge two Elementor custom-CSS blocks with CSS cascade semantics.
	 *
	 * Both sides are base64 (`Elementor\Utils::encode_string`). They are decoded, split with the
	 * structure-aware declaration parser — so a data URL, quoted string, function call or custom
	 * property survives intact — merged with later values winning per property, and re-encoded.
	 *
	 * Returns null when there is nothing to store, so the caller can drop the key entirely
	 * rather than writing an empty block.
	 *
	 * @param array|null $existing Earlier `[ 'raw' => <base64> ]`, if any.
	 * @param array|null $incoming Later `[ 'raw' => <base64> ]`, if any.
	 * @return array|null
	 */
	private function merge_custom_css( ?array $existing, ?array $incoming ): ?array {
		$existing_raw = is_string( $existing['raw'] ?? null ) ? $existing['raw'] : '';
		$incoming_raw = is_string( $incoming['raw'] ?? null ) ? $incoming['raw'] : '';

		if ( '' === $existing_raw ) {
			return '' === $incoming_raw ? null : $incoming;
		}

		if ( '' === $incoming_raw ) {
			return $existing;
		}

		$existing_css = $this->decode_custom_css( $existing_raw );
		$incoming_css = $this->decode_custom_css( $incoming_raw );

		/*
		 * If either side cannot be decoded the safe answer is the LATER block untouched: an
		 * undecodable earlier block cannot be merged, and silently dropping the later one would
		 * lose the declarations the caller just supplied.
		 */
		if ( null === $existing_css || null === $incoming_css ) {
			return $incoming;
		}

		$declarations = array_merge(
			CSS_Value_Utils::split_declarations( $existing_css ),
			CSS_Value_Utils::split_declarations( $incoming_css )
		);

		if ( empty( $declarations ) ) {
			return null;
		}

		$entries = '';
		foreach ( $declarations as $property => $value ) {
			$entries .= $property . ':' . $value . ';';
		}

		if ( ! class_exists( '\\Elementor\\Utils' ) || ! method_exists( '\\Elementor\\Utils', 'encode_string' ) ) {
			return $incoming;
		}

		$encoded = \Elementor\Utils::encode_string( $entries );

		return is_string( $encoded ) && '' !== $encoded ? [ 'raw' => $encoded ] : $incoming;
	}

	/**
	 * @return string|null null when the block cannot be decoded.
	 */
	private function decode_custom_css( string $raw ): ?string {
		if ( ! class_exists( '\\Elementor\\Utils' ) || ! method_exists( '\\Elementor\\Utils', 'decode_string' ) ) {
			return null;
		}

		try {
			$decoded = \Elementor\Utils::decode_string( $raw, null );
		} catch ( \Throwable $e ) {
			return null;
		}

		return is_string( $decoded ) && '' !== $decoded ? $decoded : null;
	}

	public function encode_atomic_custom_css( array $declarations ): ?string {
		if ( ! class_exists( '\\Elementor\\Utils' ) || ! method_exists( '\\Elementor\\Utils', 'encode_string' ) ) {
			return null;
		}

		$entries = [];

		foreach ( $declarations as $property => $value ) {
			$property = CSS_Value_Utils::sanitize_css_property( (string) $property );
			$value = CSS_Value_Utils::sanitize_css_declaration_value( (string) $value );

			if ( '' === $property || '' === $value ) {
				continue;
			}

			$entries[] = $property . ':' . $value . ';';
		}

		if ( empty( $entries ) ) {
			return null;
		}

		$encoded = \Elementor\Utils::encode_string( implode( '', $entries ) );

		return is_string( $encoded ) && '' !== $encoded ? $encoded : null;
	}

	/**
	 * True when an existing Elementor class record carries no declarations at all.
	 *
	 * Such a record renders nothing, so it is indistinguishable from a missing class on the
	 * frontend while still occupying the name — which makes a plain non-updating import skip
	 * it forever. Treated as repairable rather than as a user's own class.
	 *
	 * @param array|null $item Elementor class item, or null when the id is unknown.
	 */
	public function is_empty_class_item( ?array $item ): bool {
		if ( null === $item ) {
			return false;
		}

		$variants = $item['variants'] ?? null;

		if ( ! is_array( $variants ) || empty( $variants ) ) {
			return true;
		}

		foreach ( $variants as $variant ) {
			if ( ! is_array( $variant ) ) {
				continue;
			}

			if ( ! empty( $variant['props'] ) ) {
				return false;
			}

			if ( '' !== trim( (string) ( $variant['custom_css']['raw'] ?? '' ) ) ) {
				return false;
			}
		}

		return true;
	}

	public function is_valid_elementor_class_item( string $id, array $item ): bool {
		$parser_class = '\\Elementor\\Modules\\GlobalClasses\\Global_Classes_Parser';

		if ( ! class_exists( $parser_class ) || ! method_exists( $parser_class, 'make' ) ) {
			return true;
		}

		try {
			$parser = $parser_class::make();
			$result = $parser->parse_items( [ $id => $item ] );

			return method_exists( $result, 'is_valid' ) && $result->is_valid();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	public function find_existing_class_id( array $items, string $class_name ): string {
		$class_name = sanitize_html_class( $class_name );

		if ( '' === $class_name ) {
			return '';
		}

		$generated_id = $this->make_class_id( $class_name );

		if ( isset( $items[ $generated_id ] ) ) {
			return $generated_id;
		}

		foreach ( $items as $id => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$label = sanitize_html_class( (string) ( $item['label'] ?? $item['class_name'] ?? $item['className'] ?? '' ) );

			if ( $label === $class_name && is_string( $id ) && '' !== $id ) {
				return $id;
			}
		}

		return '';
	}

	/**
	 * Preserve authored font fallback stacks in Elementor-owned class CSS.
	 *
	 * Read current classes, honour any user deletion as a tombstone, plan, apply, write through
	 * Elementor's own REST endpoint, read back, and record ownership ONLY for what verifiably
	 * landed. Order is passed through untouched, and only variants the plan names are modified.
	 *
	 * @param array<string,string> $tokens    variable label => authored value.
	 * @param array<string,string> $names     Elementor variable id => label.
	 * @param array<string,string> $stored    Elementor variable id => stored single-family value.
	 * @param array<string,array>  $manifest  Ownership manifest.
	 * @return array{manifest:array<string,array>,written:int,removed:int,conflicts:array,diagnostics:array,tombstoned:array,unverified:array,failed:array}
	 */
	public function repair_font_stacks( array $tokens, array $names, array $stored, array $manifest, array $rewritten_variants = [], ?array $only_class_ids = null ): array {
		$result = [
			'manifest' => $manifest, 'written' => 0, 'removed' => 0,
			'conflicts' => [], 'diagnostics' => [], 'tombstoned' => [], 'unverified' => [], 'failed' => [],
		];

		$existing = $this->get_existing_global_classes();

		if ( null === $existing ) {
			$result['failed'][] = __( 'Elementor class data could not be read safely.', 'v4studio' );
			return $result;
		}

		$items = $existing['items'];
		$repair = new Font_Stack_Repair();

		/*
		 * The variants earlier class writes replaced and no repair has settled, as well as this save's. Without them a
		 * write whose repair never finished (the host's time limit, or Elementor refusing the repair's own write) left
		 * the stack missing, and the next save took that for the owner's deletion and recorded an opt-out. That is how
		 * a site can end up with opt-outs nobody chose. Settled ones are forgotten at the end of a repair that ran.
		 */
		$remembered         = $this->remembered_font_stack_rewrites();
		$rewritten_variants = array_values( array_unique( array_merge( array_map( 'strval', $rewritten_variants ), $remembered ) ) );
		$in_scope           = static function ( string $key ) use ( $only_class_ids ): bool {
			return null === $only_class_ids || in_array( (string) strstr( $key, '::', true ), array_map( 'strval', $only_class_ids ), true );
		};
		$settle             = function ( array $unverified ) use ( $remembered, $in_scope ): void {
			$this->forget_font_stack_rewrites( array_values( array_filter( $remembered, static fn( string $key ): bool => $in_scope( $key ) && ! in_array( $key, $unverified, true ) ) ) );
		};

		/*
		 * Limited to some classes (Add Missing Defaults recreating or refilling records): only their variants are looked
		 * at, planned and written, and only their manifest entries can change. Every other class and its entries are
		 * left exactly as they are, even where their stacks are stale.
		 */
		$untouched = [];
		$scoped    = $items;
		$original  = $manifest;

		if ( null !== $only_class_ids ) {
			$scope  = array_fill_keys( array_map( 'strval', $only_class_ids ), true );
			$scoped = array_intersect_key( $items, $scope );

			foreach ( $manifest as $key => $entry ) {
				if ( ! isset( $scope[ strstr( (string) $key, '::', true ) ] ) ) {
					$untouched[ $key ] = $entry;
					unset( $manifest[ $key ] );
				}
			}
		}

		// The scoped entries put back among the untouched ones, in the manifest's own order.
		$merged = static function ( array $changed ) use ( $original, $untouched, $only_class_ids ): array {
			if ( null === $only_class_ids ) {
				return $changed;
			}

			$out = [];

			foreach ( array_keys( $original ) as $key ) {
				if ( array_key_exists( $key, $untouched ) ) {
					$out[ $key ] = $untouched[ $key ];
				} elseif ( array_key_exists( $key, $changed ) ) {
					$out[ $key ] = $changed[ $key ];
				}
			}

			return $out + $changed;
		};

		// A managed declaration that has vanished was removed by someone else. Tombstone it
		// BEFORE planning so this run cannot recreate it -- unless V4's own import in this same
		// save is what replaced that variant, in which case it is restored instead.
		$tombstones = $repair->tombstone_user_deletions( $scoped, $manifest, $rewritten_variants );
		$manifest = $tombstones['manifest'];
		$result['tombstoned'] = $tombstones['tombstoned'];

		$planned = $repair->plan( $scoped, $tokens, $names, $stored, $manifest );
		$result['conflicts'] = $planned['conflicts'];
		$result['diagnostics'] = $planned['diagnostics'];

		if ( empty( $planned['plan'] ) ) {
			$result['manifest'] = $merged( $manifest );
			$settle( [] );
			return $result;
		}

		$modified = [];

		foreach ( $planned['plan'] as $entry ) {
			$class_id = (string) $entry['class_id'];
			$index = (int) $entry['index'];
			$variant = $items[ $class_id ]['variants'][ $index ] ?? null;

			if ( ! is_array( $variant ) ) {
				continue;
			}

			$updated = $repair->apply_to_variant( $variant, $entry );

			if ( null === $updated ) {
				$result['failed'][] = sprintf(
					/* translators: %s: class id. */
					__( '%s: the font fallback declaration could not be encoded.', 'v4studio' ),
					$class_id
				);
				continue;
			}

			$items[ $class_id ]['variants'][ $index ] = $updated;
			$modified[ $class_id ] = true;
		}

		/*
		 * Nothing to send: reconcile against the items already read -- no write happened, so they are the
		 * read-back -- and record what the manifest says.
		 */
		if ( empty( $modified ) ) {
			$reconciled = $repair->reconcile( $planned['plan'], $items, $manifest );
			$result['manifest']   = $merged( $reconciled['manifest'] );
			$result['written']    = (int) $reconciled['recorded'];
			$result['unverified'] = $reconciled['unverified'];
			// An entry that could not be encoded (failed) was not written: keep remembering its variant.
			if ( empty( $result['failed'] ) ) {
				$settle( $reconciled['unverified'] );
			}
			return $result;
		}

		$request = new WP_REST_Request( 'PUT', '/elementor/v1/global-classes' );
		$request->set_param( 'context', 'frontend' );
		$request->set_param(
			'changes',
			[ 'added' => [], 'deleted' => [], 'modified' => array_keys( $modified ), 'order' => false ] // Content repair only: the order is sent back as read.
		);
		$request->set_param( 'items', $items );
		$request->set_param( 'order', array_values( array_unique( $existing['order'] ) ) );

		$response = Class_Order_Guard::bypass( static fn() => rest_do_request( $request ) );

		if ( $response->is_error() || $response->get_status() >= 400 ) {
			$data = $response->get_data();
			$result['failed'][] = (string) ( $data['message'] ?? __( 'Elementor rejected the font fallback payload.', 'v4studio' ) );
			$result['manifest'] = $merged( $manifest );
			return $result;
		}

		// Ownership follows the READ-BACK, never the intent.
		$after = $this->get_existing_global_classes();

		if ( null === $after ) {
			$result['failed'][] = __( 'Font fallback declarations could not be read back for verification.', 'v4studio' );
			$result['manifest'] = $merged( $manifest );
			return $result;
		}

		$reconciled = $repair->reconcile( $planned['plan'], $after['items'], $manifest );
		$result['manifest'] = $merged( $reconciled['manifest'] );
		$result['unverified'] = $reconciled['unverified'];

		if ( empty( $result['failed'] ) ) {
			$settle( $reconciled['unverified'] );
		}

		foreach ( $planned['plan'] as $entry ) {
			if ( in_array( $entry['key'], $reconciled['unverified'], true ) ) {
				continue;
			}
			if ( 'remove' === $entry['action'] ) {
				$result['removed']++;
			} else {
				$result['written']++;
			}
		}

		return $result;
	}

	/**
	 * Remove the font-family declaration from the variants a plan names (Font_Stack_Repair::resolve_tombstone_conflicts(),
	 * choice 'remove'), through Elementor's own endpoint, then read back. Variants are found by their key, not their
	 * position, in a fresh read; every other declaration, variant and class is left as it is, and the order is sent
	 * back as read. The manifest is the caller's: nothing here changes it.
	 *
	 * @param array<int,array> $plan Entries with class_id and key.
	 * @return array{removed:array<int,string>,failed:array<int,string>}
	 */
	public function remove_font_family_declarations( array $plan ): array {
		$result   = [ 'removed' => [], 'failed' => [] ];
		$existing = $this->get_existing_global_classes();

		if ( null === $existing ) {
			$result['failed'][] = __( 'Elementor class data could not be read safely.', 'v4studio' );
			return $result;
		}

		$items    = $existing['items'];
		$repair   = new Font_Stack_Repair();
		$modified = [];
		$keys     = [];

		foreach ( $plan as $entry ) {
			$class_id = (string) ( $entry['class_id'] ?? '' );
			$key      = (string) ( $entry['key'] ?? '' );

			foreach ( (array) ( $items[ $class_id ]['variants'] ?? [] ) as $index => $variant ) {
				if ( ! is_array( $variant ) || Font_Stack_Repair::variant_key( $class_id, $variant ) !== $key ) {
					continue;
				}

				$updated = $repair->apply_to_variant( $variant, [ 'action' => 'remove' ] );

				if ( null === $updated ) {
					$result['failed'][] = sprintf(
						/* translators: %s: class id. */
						__( '%s: the font-family declaration could not be removed.', 'v4studio' ),
						$class_id
					);
					continue 2;
				}

				$items[ $class_id ]['variants'][ $index ] = $updated;
				$modified[ $class_id ] = true;
				$keys[ $key ] = $class_id;
			}
		}

		if ( empty( $modified ) ) {
			return $result;
		}

		$request = new WP_REST_Request( 'PUT', '/elementor/v1/global-classes' );
		$request->set_param( 'context', 'frontend' );
		$request->set_param( 'changes', [ 'added' => [], 'deleted' => [], 'modified' => array_keys( $modified ), 'order' => false ] );
		$request->set_param( 'items', $items );
		$request->set_param( 'order', array_values( array_unique( $existing['order'] ) ) );

		$response = Class_Order_Guard::bypass( static fn() => rest_do_request( $request ) );

		if ( $response->is_error() || $response->get_status() >= 400 ) {
			$data = $response->get_data();
			$result['failed'][] = (string) ( $data['message'] ?? __( 'Elementor rejected the change.', 'v4studio' ) );
			return $result;
		}

		$after = $this->get_existing_global_classes();

		if ( null === $after ) {
			$result['failed'][] = __( 'The change could not be read back for verification.', 'v4studio' );
			return $result;
		}

		foreach ( $keys as $key => $class_id ) {
			$gone = false;

			foreach ( (array) ( $after['items'][ $class_id ]['variants'] ?? [] ) as $variant ) {
				if ( is_array( $variant ) && Font_Stack_Repair::variant_key( $class_id, $variant ) === $key ) {
					$gone = null === $repair->existing_font_family( $variant );
					break;
				}
			}

			if ( $gone ) {
				$result['removed'][] = $key;
			} else {
				/* translators: %s: class id. */
				$result['failed'][] = sprintf( __( '%s: Elementor still holds the font-family declaration.', 'v4studio' ), $class_id );
			}
		}

		return $result;
	}

	/** @return string[] The remembered variant keys (FONT_STACK_REWRITES_OPTION). */
	private function remembered_font_stack_rewrites(): array {
		if ( ! function_exists( 'get_option' ) ) {
			return [];
		}

		$stored = get_option( self::FONT_STACK_REWRITES_OPTION, [] );

		return is_array( $stored ) ? array_values( array_filter( array_map( 'strval', array_keys( $stored ) ), 'strlen' ) ) : [];
	}

	/** @param string[] $keys */
	private function remember_font_stack_rewrites( array $keys ): void {
		$keys = array_values( array_filter( array_map( 'strval', $keys ), 'strlen' ) );

		if ( empty( $keys ) || ! function_exists( 'update_option' ) ) {
			return;
		}

		$stored = get_option( self::FONT_STACK_REWRITES_OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];

		foreach ( $keys as $key ) {
			$stored[ $key ] = time();
		}

		update_option( self::FONT_STACK_REWRITES_OPTION, $stored, false );
	}

	/** @param string[] $keys */
	private function forget_font_stack_rewrites( array $keys ): void {
		if ( empty( $keys ) || ! function_exists( 'update_option' ) ) {
			return;
		}

		$stored = get_option( self::FONT_STACK_REWRITES_OPTION, [] );
		$stored = is_array( $stored ) ? array_diff_key( $stored, array_flip( $keys ) ) : [];

		if ( empty( $stored ) ) {
			delete_option( self::FONT_STACK_REWRITES_OPTION );
			return;
		}

		update_option( self::FONT_STACK_REWRITES_OPTION, $stored, false );
	}

	/** Read kit labels and distinguish missing records from genuinely empty classes. */
	public function get_existing_global_classes(): ?array {
		try {
			$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit();
			$repository_class = '\Elementor\Modules\GlobalClasses\Global_Classes_Repository';
			$repository = method_exists( $repository_class, 'make' ) ? $repository_class::make( $kit ) : new $repository_class( $kit );

			if (
				method_exists( $repository, 'all_labels' )
				&& method_exists( $repository, 'get_order' )
				&& method_exists( $repository, 'get_by_ids' )
			) {
				$labels = $repository->all_labels();
				$order = $repository->get_order();
				$items = [];
				$missing_ids = [];

				if ( ! is_array( $labels ) || ! is_array( $order ) ) {
					return null;
				}

				foreach ( array_chunk( array_keys( $labels ), 100 ) as $ids ) {
					$batch = $repository->get_by_ids( $ids );
					if ( is_array( $batch ) ) {
						$items = array_replace( $items, $batch );
					}
				}

				foreach ( $labels as $id => $label ) {
					if ( ! is_string( $id ) || '' === $id ) {
						continue;
					}

					if ( ! isset( $items[ $id ] ) ) {
						$missing_ids[ $id ] = true;
					}
					$item = is_array( $items[ $id ] ?? null ) ? $items[ $id ] : [];
					$item['id'] = $id;
					$item['type'] = 'class';
					$item['label'] = is_string( $label ) ? $label : $id;
					$item['variants'] = is_array( $item['variants'] ?? null ) ? $item['variants'] : [];
					$items[ $id ] = $item;
				}

				return [
					'items' => $items,
					'missing_ids' => $missing_ids,
					'order' => array_values( array_filter( $order, 'is_string' ) ),
				];
			}

			$all = $repository->all();
			$data = $all->get();
		} catch ( \Throwable $error ) {
			return null;
		}

		return [
			'items' => is_array( $data['items'] ?? null ) ? $data['items'] : [],
			'order' => is_array( $data['order'] ?? null ) ? $data['order'] : [],
		];
	}

	public function make_class_id( string $class_name ): string {
		return 'v4studio-' . substr( md5( $class_name ), 0, 12 );
	}
}
