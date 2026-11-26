<?php
/**
 * Brand Data admin panel.
 *
 * The panel's markup and its AJAX handlers. Admin_Page `use`s this trait.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/class-save-revision.php';

/**
 * Consuming classes must declare `public const SKIPPED_KEYS_REPORTED` (how many skipped key
 * names an import summary lists). PHP below 8.2 cannot declare constants inside a trait.
 */
trait Brand_Data_Panel {
	/**
	 * Sanitise Brand Data against its catalogue and rules.
	 */
	private function sanitize_dynamic_data( array $data ): array {
		return Brand_Data::sanitize( $data );
	}


	/* ---------------------------------------------------------------- *
	 * Import / export
	 *
	 * Brand Data is a backup section next to the design tokens, with two steps: restoring a
	 * backup STAGES the raw payload, and a separate promote step applies it. Staging keeps a
	 * restored backup reviewable before it changes the site.
	 *
	 * Unlike the tokens it touches no CSS, pushes nothing to Elementor and cannot
	 * move source_hash(), so it never disturbs the retirement stamp or the fallback gate.
	 * ---------------------------------------------------------------- */

	/**
	 * The Brand Data entry for the import/export section picker.
	 */
	private function brand_data_export_section(): array {
		return [ 'brand_data' => __( 'Brand Data', 'v4studio' ) ];
	}

	/**
	 * The exported Brand Data payload: the complete dataset, every catalogue key present.
	 */
	private function brand_data_export_payload(): array {
		$fields = Brand_Data::get();

		/*
		 * `fields` is unchanged -- it still carries each logo's attachment ID, so older readers
		 * of this format keep working. But an attachment ID means nothing on another site: the
		 * same number there is some other image, or nothing. So `logos` says what each logo
		 * actually IS, and the importer trusts only that, never the number.
		 */
		$logos = [];

		foreach ( Brand_Data::media_keys() as $key ) {
			$logos[ $key ] = $this->describe_brand_logo( absint( $fields[ $key ] ?? 0 ) );
		}

		return [
			'fields' => $fields,
			'logos'  => $logos,
		];
	}

	/**
	 * What a logo attachment is, in terms that survive the trip to another site.
	 *
	 *   none     no logo set
	 *   bundled  one of the bundled Atomic Brand logos, named by variant -- every site can make its own
	 *   custom   the user's own image; described for the record, never re-applied by ID
	 *
	 * @return array<string,string>
	 */
	private function describe_brand_logo( int $attachment_id ): array {
		if ( $attachment_id <= 0 ) {
			return [ 'kind' => 'none' ];
		}

		$variant = (string) get_post_meta( $attachment_id, Brand_Data_Logos::MARKER_META_KEY, true );

		if ( in_array( $variant, Brand_Data::media_keys(), true ) ) {
			return [
				'kind'    => 'bundled',
				'variant' => $variant,
			];
		}

		$url = wp_get_attachment_url( $attachment_id );

		return [
			'kind'     => 'custom',
			'filename' => $url ? wp_basename( (string) $url ) : '',
			'url'      => $url ? sanitize_url( (string) $url ) : '',
		];
	}

	/**
	 * Pull the Brand Data field map out of an imported section payload.
	 *
	 * Accepts both the wrapped shape this exporter writes and a bare field map, and returns
	 * an empty array for anything else. Returning empty rather than throwing is what keeps
	 * a malformed Brand Data section from aborting an import of the other sections.
	 */
	private function extract_brand_data_import( $section, ?array &$rejected = null ): array {
		$rejected = [];

		if ( ! is_array( $section ) ) {
			return [];
		}

		if ( array_key_exists( 'fields', $section ) ) {
			// The wrapped shape, but only when the wrapper actually holds a map.
			if ( ! is_array( $section['fields'] ) ) {
				return [];
			}

			$fields = $section['fields'];
		} else {
			$fields = $section;
		}

		// A list (rather than a key => value map) is not a field map.
		if ( ! empty( $fields ) && $fields === array_values( $fields ) ) {
			return [];
		}

		/*
		 * Every Brand Data value is a string or an int. Anything else -- a nested array,
		 * an object -- is not something the catalogue can hold, so it is dropped here
		 * rather than handed to the sanitiser.
		 *
		 * Rejects are NAMED, not merely counted, and the name is all that travels: the
		 * value is never copied into $rejected, so an unusable field cannot smuggle its
		 * contents into a summary, a dialog or a log line.
		 */
		$accepted = [];

		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $key ) ) {
				// A numeric key has no usable name to report; count it under a stable label.
				$rejected[] = __( '(unnamed field)', 'v4studio' );
				continue;
			}

			if ( ! is_scalar( $value ) && null !== $value ) {
				$rejected[] = $key;
				continue;
			}

			$accepted[ $key ] = $value;
		}

		return $accepted;
	}

	/**
	 * Make an imported key name safe to show back to the operator.
	 *
	 * The name comes from an uploaded file, so it is neither trusted nor assumed short.
	 * Control characters are stripped and the name is truncated; escaping for HTML is the
	 * renderer's job, as everywhere else.
	 */
	private function readable_skipped_key( string $key ): string {
		$clean = (string) preg_replace( '/[^\x20-\x7E]/', '', sanitize_text_field( $key ) );
		$clean = trim( $clean );

		if ( '' === $clean ) {
			return __( '(unnamed field)', 'v4studio' );
		}

		return strlen( $clean ) > 64 ? substr( $clean, 0, 61 ) . '...' : $clean;
	}

	/**
	 * Names of the skipped keys, de-duplicated and bounded.
	 *
	 * The list is capped so a hostile or generated file cannot turn the summary into an
	 * unbounded payload; the exact total always travels separately as `skipped`.
	 */
	private function skipped_key_names( array $rejected ): array {
		$names = [];

		foreach ( $rejected as $key ) {
			$name = $this->readable_skipped_key( (string) $key );

			if ( ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}

			if ( count( $names ) >= self::SKIPPED_KEYS_REPORTED ) {
				break;
			}
		}

		return $names;
	}

	/**
	 * Stage an imported Brand Data section. Returns the summary row, or null if nothing staged.
	 */
	private function stage_brand_data_import( $section, array &$staged ): ?array {
		$unusable = [];
		$fields = $this->extract_brand_data_import( $section, $unusable );

		if ( empty( $fields ) ) {
			return null;
		}

		$current = Brand_Data::get();

		/*
		 * LOGOS NEVER TRAVEL AS NUMBERS. An exported attachment ID names an image on the
		 * SOURCE site; the same number here is some unrelated image, or nothing -- applying it
		 * would silently show the wrong picture. So the numeric logo fields are removed from the
		 * merge, and each logo is decided from the export's `logos` descriptor instead. The plan
		 * is staged; attachments are only resolved when the import is applied, so staging a
		 * file never writes to the media library.
		 */
		$logo_plan = $this->plan_brand_logo_import( is_array( $section ) ? $section : [], $fields );

		// Counted BEFORE the logo keys are set aside: they are still fields the file contains.
		$known = array_intersect_key( $fields, Brand_Data::defaults() );

		foreach ( Brand_Data::media_keys() as $logo_key ) {
			unset( $fields[ $logo_key ] );
		}

		/*
		 * Merge: a field present in the file replaces the stored one, a field absent from
		 * the file keeps its current value. The merged result is sanitised through the
		 * Brand Data sanitiser before it is counted or stored, so
		 * a staged payload can never hold a value the live panel would reject.
		 *
		 * Keys outside the catalogue are dropped by that sanitiser. That allowlist is what
		 * stands between an uploaded file and arbitrary keys in the settings option.
		 */
		$merged = Brand_Data::sanitize( array_merge( $current, $fields ) );

		$changed = 0;
		foreach ( $merged as $key => $value ) {
			if ( in_array( $key, Brand_Data::media_keys(), true ) ) {
				continue; // Counted below, from the plan, not from a number that was never applied.
			}

			if ( ( $current[ $key ] ?? null ) !== $value ) {
				$changed++;
			}
		}

		foreach ( $logo_plan as $logo_key => $step ) {
			$now = absint( $current[ $logo_key ] ?? 0 );

			if ( 'clear' === $step['action'] && $now > 0 ) {
				$changed++;
			} elseif ( 'bundled' === $step['action'] && Brand_Data_Logos::find_marked_attachment( $step['variant'] ) !== $now ) {
				$changed++;
			} elseif ( 'use' === $step['action'] && (int) ( $step['id'] ?? 0 ) !== $now ) {
				$changed++;
			}
		}

		$logo_notices = array_values( array_filter( array_column( $logo_plan, 'notice' ) ) );

		/*
		 * Report WHICH keys were skipped, not just how many.
		 *
		 * Two separate things get dropped, and both used to vanish without a word: values
		 * the catalogue cannot hold (rejected during extraction) and keys outside the
		 * catalogue (dropped by the sanitiser's allowlist). Silently discarding part of an
		 * uploaded file is the kind of thing an operator only discovers much later, so both
		 * are named here.
		 *
		 * NAMES ONLY. Values are never copied into the summary: the point is to say what was
		 * ignored, not to echo the contents of a file back into a dialog, a response body or
		 * a log. The allowlist itself is unchanged -- this reports the drop, it does not
		 * widen the schema.
		 */
		$outside_catalogue = array_keys( array_diff_key( $fields, Brand_Data::defaults() ) );
		$skipped_all = array_merge( $unusable, $outside_catalogue );

		$summary = [
			'items'        => count( $known ),
			'updated'      => $changed,
			'added'        => 0,
			'skipped'      => count( $skipped_all ),
			'skipped_keys' => $this->skipped_key_names( $skipped_all ),
			// Plain text, one line per logo that needs the user's attention. Rendered escaped.
			'logo_notices' => $logo_notices,
		];

		$staged['brand_data'] = array_merge(
			[
				'payload'   => [
					'fields'    => $merged,
					'logo_plan' => $logo_plan,
				],
				'staged_at' => gmdate( 'c' ),
			],
			$summary
		);

		return $summary;
	}

	/**
	 * Decide, per logo, what an import may do on THIS site.
	 *
	 *   bundled  the source used a bundled Atomic Brand logo -> use this site's own copy of that variant
	 *   clear    the source had no logo -> no logo here either (clearing shows no wrong image)
	 *   keep     the source used a custom image, or the file cannot say what the logo was ->
	 *            this site's current logo is left exactly as it is, and the user is told to
	 *            choose it again
	 *
	 * A custom image is chosen again by the user, in one step. The URL in the file is only
	 * compared with this site's logo, so an uploaded file adds nothing to the Media Library.
	 *
	 * @param array<string,mixed> $section The raw imported Brand Data section.
	 * @param array<string,mixed> $fields  Its extracted field map (still holding numeric logos).
	 * @return array<string,array{action:string,variant:string,notice:string}>
	 */
	private function plan_brand_logo_import( array $section, array $fields ): array {
		$descriptors = is_array( $section['logos'] ?? null ) ? $section['logos'] : [];
		$defaults = Brand_Data::defaults();
		$plan = [];

		foreach ( Brand_Data::media_keys() as $key ) {
			$label = (string) ( $defaults[ $key . '_label' ] ?? $key );
			$descriptor = is_array( $descriptors[ $key ] ?? null ) ? $descriptors[ $key ] : null;
			if ( null !== $descriptor ) {
				foreach ( [ 'kind', 'variant', 'url', 'filename' ] as $descriptor_key ) {
					if ( isset( $descriptor[ $descriptor_key ] ) && ! is_string( $descriptor[ $descriptor_key ] ) ) {
						$descriptor = null;
						break;
					}
				}
			}
			$kind = null !== $descriptor ? sanitize_key( (string) ( $descriptor['kind'] ?? '' ) ) : '';
			$exported_id = absint( $fields[ $key ] ?? 0 );

			if ( 'bundled' === $kind && in_array( (string) ( $descriptor['variant'] ?? '' ), Brand_Data::media_keys(), true ) ) {
				$plan[ $key ] = [ 'action' => 'bundled', 'variant' => (string) $descriptor['variant'], 'notice' => '' ];
				continue;
			}

			if ( 'none' === $kind || ( null === $descriptor && array_key_exists( $key, $fields ) && 0 === $exported_id ) ) {
				$plan[ $key ] = [ 'action' => 'clear', 'variant' => '', 'notice' => '' ];
				continue;
			}

			/*
			 * A custom logo whose number PROVABLY names the same image here -- the attachment exists
			 * and its URL is the one recorded in the export. That is what restoring a backup onto the
			 * site it came from looks like, and refusing it would make backups worse. The URL, not
			 * the number, is the proof: on another site the same number resolves to a different URL,
			 * so an unrelated image can never pass this check.
			 */
			if ( 'custom' === $kind && $exported_id > 0 && $this->brand_logo_url_matches( $exported_id, (string) ( $descriptor['url'] ?? '' ) ) ) {
				$plan[ $key ] = [
					'action'  => 'use',
					'variant' => '',
					'notice'  => '',
					'id'      => $exported_id,
					'url'     => sanitize_url( (string) $descriptor['url'] ),
				];
				continue;
			}

			if ( 'custom' === $kind ) {
				$filename = sanitize_file_name( (string) ( $descriptor['filename'] ?? '' ) );
				$plan[ $key ] = [
					'action'  => 'keep',
					'variant' => '',
					'notice'  => '' !== $filename
						/* translators: 1: logo field label, 2: image file name. */
						? sprintf( __( '%1$s: the exported site used its own image (%2$s). Images are not copied between sites, so your current %1$s was kept. Choose the image again in Brand Data if you want it.', 'v4studio' ), $label, $filename )
						/* translators: %s: logo field label. */
						: sprintf( __( '%s: the exported site used its own image. Images are not copied between sites, so your current logo was kept. Choose the image again in Brand Data if you want it.', 'v4studio' ), $label ),
				];
				continue;
			}

			// No usable descriptor, but the file names an image by number: never trust it.
			if ( $exported_id > 0 ) {
				$plan[ $key ] = [
					'action'  => 'keep',
					'variant' => '',
					/* translators: %s: logo field label. */
					'notice'  => sprintf( __( '%s: the file names an image that cannot be matched on this site, so your current logo was kept. Choose the image again in Brand Data if you want it.', 'v4studio' ), $label ),
				];
				continue;
			}

			// The file says nothing about this logo at all: leave it alone, silently.
			$plan[ $key ] = [ 'action' => 'keep', 'variant' => '', 'notice' => '' ];
		}

		return $plan;
	}

	/**
	 * Does this site's attachment $id live at exactly $url? Proof that an exported number names
	 * the same image here. An empty URL on either side is never a match.
	 */
	private function brand_logo_url_matches( int $id, string $url ): bool {
		if ( $id <= 0 || '' === $url ) {
			return false;
		}

		$here = wp_get_attachment_url( $id );

		return is_string( $here ) && '' !== $here && sanitize_url( $here ) === sanitize_url( $url );
	}

	/**
	 * Promote a staged Brand Data import into the core option. Returns null if nothing staged.
	 */
	private function apply_staged_brand_data(): ?array {
		$settings = Plugin::get_settings();
		$staged = is_array( $settings['staged_import'] ?? null ) ? $settings['staged_import'] : [];
		$entry = is_array( $staged['brand_data'] ?? null ) ? $staged['brand_data'] : null;

		if ( null === $entry ) {
			return null;
		}

		$fields = $this->extract_brand_data_import( $entry['payload'] ?? [] );

		if ( empty( $fields ) ) {
			return null;
		}

		/*
		 * Logos come ONLY from the staged plan, resolved now against this site -- never from the
		 * numbers in the staged fields. Those numbers are this site's logos as they stood at
		 * staging, and applying them could undo a logo the user chose in between. A payload
		 * staged without a plan applies no logo change at all.
		 */
		foreach ( Brand_Data::media_keys() as $logo_key ) {
			unset( $fields[ $logo_key ] );
		}

		$current = Brand_Data::get();
		$plan = is_array( $entry['payload']['logo_plan'] ?? null ) ? $entry['payload']['logo_plan'] : [];
		$bundled = null;

		foreach ( Brand_Data::media_keys() as $logo_key ) {
			$step = is_array( $plan[ $logo_key ] ?? null ) ? $plan[ $logo_key ] : [ 'action' => 'keep' ];
			$action = (string) ( $step['action'] ?? 'keep' );

			if ( 'clear' === $action ) {
				$fields[ $logo_key ] = 0;
			} elseif ( 'bundled' === $action && in_array( (string) ( $step['variant'] ?? '' ), Brand_Data::media_keys(), true ) ) {
				// This site's OWN copy of that bundled logo: the current-revision attachment, found by its marker, or created.
				$bundled = null === $bundled ? Brand_Data_Logos::ensure_attachments() : $bundled;
				$id = absint( $bundled[ (string) $step['variant'] ] ?? 0 );

				// If this site cannot make one, keep what it has rather than store a dead ID.
				$fields[ $logo_key ] = $id > 0 ? $id : absint( $current[ $logo_key ] ?? 0 );
			} elseif ( 'use' === $action ) {
				// Verified again now: the image may have been deleted or replaced since staging.
				$id = absint( $step['id'] ?? 0 );

				if ( $this->brand_logo_url_matches( $id, (string) ( $step['url'] ?? '' ) ) ) {
					$fields[ $logo_key ] = $id;
				}
			}
			// 'keep': the key stays out of $fields, so the merge below leaves it untouched.
		}

		// Sanitised again on the way in: staged data has been sitting in the option and is
		// not trusted just because it was checked once.
		$settings[ Brand_Data::SETTINGS_KEY ] = Brand_Data::sanitize(
			array_merge( $current, $fields )
		);

		unset( $staged['brand_data'] );
		$settings['staged_import'] = $staged;
		Plugin::update_settings( $settings );

		return [
			'items'        => (int) ( $entry['items'] ?? 0 ),
			'updated'      => (int) ( $entry['updated'] ?? 0 ),
			// Repeated at apply time, so the notice is still in front of the user when it matters.
			'logo_notices' => array_values( array_filter( array_map( 'strval', (array) ( $entry['logo_notices'] ?? [] ) ) ) ),
		];
	}

	/**
	 * Enqueue the Brand Data admin assets.
	 *
	 * The caller is already inside its own "is this the V4 Studio screen?" gate, which is
	 * what keeps these files out of the Elementor editor, the preview iframe, the frontend
	 * and unrelated wp-admin pages. Versions come from Asset_Path, from the shipped files.
	 */
	private function enqueue_brand_data_assets(): void {
		$style     = \V4STUDIO\Asset_Path::shipped_asset( 'assets/brand-data.css' );
		$style_url = $style['url'];
		$style_ver = $style['version'];

		wp_enqueue_style(
			'v4studio-brand-data',
			$style_url,
			[],
			$style_ver
		);

		// media-editor/media-views back the logo pickers, enqueued up front.
		wp_enqueue_media();
		$dependencies = [ 'jquery', 'media-editor', 'media-views' ];

		/*
		 * Save revisions (Save_Revision): Brand Data's Save Details sends the revision of the record this page
		 * loaded, so a second tab, an import, a reset or a plugin update in between is refused instead of
		 * overwritten. Localized here, on the shared enqueue, so every page that shows Brand Data has it.
		 */
		$revision = \V4STUDIO\Asset_Path::shipped_asset( 'assets/save-revision.js' );

		wp_enqueue_script( 'v4studio-save-revision', $revision['url'], [], $revision['version'], true );
		wp_localize_script(
			'v4studio-save-revision',
			'v4studioSaveRevisionData',
			[
				'revisions' => Save_Revision::for_page( [ 'brand_data' ] ),
				'i18n'      => [
					'reload' => __( 'Reload', 'v4studio' ),
					'stale'  => __( 'This changed in another tab, by an import, or with a plugin update since this page loaded, so nothing was saved. Reload the page to see the current values.', 'v4studio' ),
				],
			]
		);
		$dependencies[] = 'v4studio-save-revision';

		$script     = \V4STUDIO\Asset_Path::shipped_asset( 'assets/brand-data.js' );
		$script_url = $script['url'];
		$script_ver = $script['version'];

		wp_enqueue_script(
			'v4studio-brand-data',
			$script_url,
			$dependencies,
			$script_ver,
			true
		);
	}


	/**
	 * The sentence that names the fields still holding a shipped sample, or '' when none do (Brand_Data::sample_fields()).
	 */
	private function brand_sample_message( array $data ): string {
		$samples = Brand_Data::sample_fields( $data );

		if ( ! $samples ) {
			return '';
		}

		$labels = array_map( static fn( $key ) => trim( (string) ( $data[ $key . '_label' ] ?? '' ) ) ?: ucwords( str_replace( '_', ' ', $key ) ), $samples );

		return sprintf(
			/* translators: %s: comma-separated field names, such as "Email, Facebook". */
			__( 'These fields still hold V4 Studio\'s sample values, and any page that uses them shows the sample: %s. Replace them with your own, or clear a link to hide the icon or link that uses it.', 'v4studio' ),
			implode( ', ', $labels )
		);
	}

	/**
	 * Save Brand Data.
	 */
	public function ajax_save_dynamic_data(): void {
		$this->verify_ajax();

		$stale_message = __( 'Brand Data changed in another tab, by an import, or with a plugin update since this page loaded, so nothing was saved. Reload the page to see the current details.', 'v4studio' );

		/*
		 * A page from before save revisions (a Brand Data tab left open across the update) sends none, and its script
		 * shows a message only from an HTTP 200 answer. So it gets 200 with success false and the same message; a
		 * page that sends a wrong revision gets 409. Nothing is written either way.
		 */
		if ( ! isset( $_POST['revision'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verify_ajax() checked the nonce above.
			wp_send_json_error( [ 'code' => 'brand_data_stale', 'message' => __( 'V4 Studio was updated. Reload this page to keep editing.', 'v4studio' ) ], 200 );
		}

		// The record this page loaded, or nothing: another tab, an import, a reset or an update in between is refused (409).
		Save_Revision::refuse_if_stale(
			'brand_data',
			$this->get_posted_key( 'revision' ),
			$stale_message
		);

		$raw_data = $this->get_posted_array( 'dynamic_data' );
		$settings = Plugin::get_settings();
		$settings[ Brand_Data::SETTINGS_KEY ] = $this->sanitize_dynamic_data( $raw_data );

		Plugin::update_settings( $settings );

		wp_send_json_success(
			array_merge(
				[
					'message' => __( 'Brand details saved.', 'v4studio' ),
					'data'    => $settings[ Brand_Data::SETTINGS_KEY ],
					'samples' => $this->brand_sample_message( $settings[ Brand_Data::SETTINGS_KEY ] ),
				],
				Save_Revision::fresh( [ 'brand_data' ] )
			)
		);
	}

	/**
	 * Restore Brand Data to the values a new installation ships with.
	 *
	 * ONE definition of those values, in Brand_Data::seed_record() -- the same method the
	 * installer calls. A reset that rebuilt the list here would be a second source of truth, and
	 * the two would drift the first time a field was added or a number changed.
	 *
	 * The logos come back through the same idempotent attachment lookup, so a site that already
	 * holds the bundled logos gets those IDs again rather than a second copy in its media library.
	 *
	 * The seeded marker is set too, so a reset leaves the site in the same state a fresh install
	 * would be in, rather than arming the installer to seed over the reset later.
	 */
	private function reset_brand_data_to_defaults(): void {
		$settings = Plugin::get_settings();

		try {
			$record = Brand_Data::seed_record();
		} catch ( \Throwable $error ) {
			wp_send_json_error(
				[
					'message' => __( 'Brand Data could not be reset.', 'v4studio' ),
					'changed' => false,
				],
				500
			);
		}

		$settings[ Brand_Data::SETTINGS_KEY ] = $record;
		$settings['dynamic_data_seeded'] = true;

		Plugin::update_settings( $settings );

		wp_send_json_success(
			array_merge(
				[
					'message'  => __( 'Brand Data restored to the V4 Studio defaults.', 'v4studio' ),
					'field'    => Brand_Data::SETTINGS_KEY,
					'changed'  => true,
					'data'     => $record,
					// The panel's thumbnails, at the same size the panel renders, so the screen can
					// refresh both logos in place without a reload.
					'previews' => $this->brand_data_logo_previews( $record ),
					'samples'  => $this->brand_sample_message( $record ),
				],
				// The screen shows the reset record, so it saves over it from now on.
				Save_Revision::fresh( [ 'brand_data' ] )
			)
		);
	}

	/**
	 * Preview URL for each logo field, at the size the panel renders them.
	 *
	 * @param array<string,mixed> $record
	 * @return array<string,string>
	 */
	private function brand_data_logo_previews( array $record ): array {
		$previews = [];

		foreach ( Brand_Data::media_keys() as $key ) {
			$id = absint( $record[ $key ] ?? 0 );
			$url = $id ? wp_get_attachment_image_url( $id, 'medium' ) : '';
			$previews[ $key ] = $url ? (string) $url : '';
		}

		return $previews;
	}

	private function render_dynamic_data_panel( array $data ): void {
		$data = wp_parse_args( $data, Brand_Data::defaults() );
		?>
		<div class="v4studio-dynamic">
			<?php if ( ! Elementor_Dynamic_Tags::tags_api_available() ) : ?>
				<div class="notice notice-warning inline v4studio-notice">
					<p><?php esc_html_e( 'Elementor Dynamic Tags API was not found. Brand fields are saved, but dynamic data is not currently available in Elementor.', 'v4studio' ); ?></p>
				</div>
			<?php endif; ?>
			<?php
			// Sample values still in use: Atomic Brand's, or the example.com link 1.0 seeded into every link field.
			$v4studio_samples = $this->brand_sample_message( $data );
			?>
			<div class="v4studio-dynamic-card v4studio-screen-card">
				<div class="v4studio-dynamic-title v4studio-screen-header">
					<h2><?php esc_html_e( 'Brand Data', 'v4studio' ); ?></h2>
					<div class="v4studio-dynamic-title-aside v4studio-screen-header-aside">
						<?php
						// How to use the fields: the description's tooltip, one keyboard stop, and its description for screen readers.
						$v4studio_brand_help = __( 'Use these in Elementor: click the Dynamic Tags icon on a field and pick one under Brand Details.', 'v4studio' );
						?>
						<span hidden id="v4studio-brand-help" data-v4studio-help><?php echo esc_html( $v4studio_brand_help ); ?></span>
						<p tabindex="0" data-tooltip="<?php echo esc_attr( $v4studio_brand_help ); ?>" aria-describedby="v4studio-brand-help"><?php esc_html_e( 'Store reusable brand assets and contact fields for Elementor dynamic tags.', 'v4studio' ); ?></p>
						<?php
						/*
						 * Reset asks first, like the other resets on this screen: the request icon reveals Confirm
						 * and Cancel. brand-data.js opens and closes it (Cancel, Escape, a click elsewhere).
						 */
						?>
						<span class="v4studio-reset-confirmation v4studio-brand-reset" data-v4studio-reset-confirmation>
							<button type="button" class="v4studio-icon-button is-reset" data-v4studio-request-reset="dynamic_data" data-tooltip="<?php esc_attr_e( 'Put back the sample brand details and save them. Your images stay in the media library.', 'v4studio' ); ?>" aria-label="<?php esc_attr_e( 'Reset Brand Data to the V4 Studio defaults. Nothing is removed from your media library.', 'v4studio' ); ?>"><span class="v4studio-icon-button-glyph" aria-hidden="true"></span></button>
							<button type="button" class="v4studio-icon-button v4studio-reset-confirm" data-v4studio-confirm-brand-reset data-tooltip="<?php esc_attr_e( 'Confirm reset', 'v4studio' ); ?>" aria-label="<?php esc_attr_e( 'Confirm resetting Brand Data to the V4 Studio defaults', 'v4studio' ); ?>"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span></button>
							<button type="button" class="v4studio-icon-button v4studio-reset-cancel" data-v4studio-cancel-reset data-tooltip="<?php esc_attr_e( 'Cancel', 'v4studio' ); ?>" aria-label="<?php esc_attr_e( 'Cancel reset', 'v4studio' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
						</span>
						<?php
						/*
						 * Sample values still in use: an info icon to the right of the reset, in the reset icon's colour,
						 * shown only while any remain. Its tooltip (hover and keyboard focus) lists them; a tap or Enter opens the
						 * same text under it (brand-data.js), for touch. brand-data.js updates or removes it after a save.
						 */
						?>
						<span class="v4studio-brand-samples" data-v4studio-brand-samples<?php echo '' === $v4studio_samples ? ' hidden' : ''; ?>>
							<button type="button" class="v4studio-icon-button is-info" data-v4studio-brand-samples-toggle data-tooltip="<?php echo esc_attr( $v4studio_samples ); ?>" data-tooltip-size="wide" aria-label="<?php esc_attr_e( 'Sample values in use', 'v4studio' ); ?>" aria-expanded="false" aria-controls="v4studio-brand-samples-text" aria-describedby="v4studio-brand-samples-text"><span class="v4studio-icon-button-glyph" aria-hidden="true"></span></button>
							<span class="v4studio-brand-samples-pop" id="v4studio-brand-samples-text" data-v4studio-brand-samples-text hidden><?php echo esc_html( $v4studio_samples ); ?></span>
						</span>
					</div>
				</div>
				<div class="v4studio-dynamic-rows v4studio-screen-box">
					<?php $this->render_dynamic_text_field( 'company_name', $data['company_name_label'], $data['company_name'], 'text', __( 'Company/Brand Name', 'v4studio' ) ); ?>
					<div class="v4studio-dynamic-row v4studio-dynamic-row-two">
						<?php $this->render_media_field( 'logo_dark', $data['logo_dark_label'], absint( $data['logo_dark'] ), __( 'Logo Dark', 'v4studio' ) ); ?>
						<?php $this->render_media_field( 'logo_light', $data['logo_light_label'], absint( $data['logo_light'] ), __( 'Logo Light', 'v4studio' ) ); ?>
					</div>
					<div class="v4studio-dynamic-row v4studio-dynamic-row-two">
						<?php $this->render_dynamic_text_field( 'phone', $data['phone_label'], $data['phone'], 'text', __( 'Phone', 'v4studio' ) ); ?>
						<?php $this->render_dynamic_text_field( 'email', $data['email_label'], $data['email'], 'email', __( 'Email', 'v4studio' ) ); ?>
					</div>
					<div class="v4studio-dynamic-row v4studio-dynamic-row-two">
						<?php $this->render_dynamic_text_field( 'mobile', $data['mobile_label'], $data['mobile'], 'text', __( 'Mobile Number', 'v4studio' ) ); ?>
						<?php $this->render_dynamic_text_field( 'fax', $data['fax_label'], $data['fax'], 'text', __( 'Fax', 'v4studio' ) ); ?>
					</div>
					<?php $this->render_dynamic_textarea_field( 'address', $data['address_label'], $data['address'], __( 'Address', 'v4studio' ) ); ?>
					<div class="v4studio-dynamic-row v4studio-dynamic-row-three">
						<?php $this->render_dynamic_social_field( 'facebook', $data['facebook_label'], $data['facebook'], __( 'Facebook', 'v4studio' ) ); ?>
						<?php $this->render_dynamic_social_field( 'instagram', $data['instagram_label'], $data['instagram'], __( 'Instagram', 'v4studio' ) ); ?>
						<?php $this->render_dynamic_social_field( 'twitter_x', $data['twitter_x_label'], $data['twitter_x'], __( 'Twitter (X)', 'v4studio' ) ); ?>
					</div>
					<div class="v4studio-dynamic-row v4studio-dynamic-row-three">
						<?php $this->render_dynamic_social_field( 'linkedin', $data['linkedin_label'], $data['linkedin'], __( 'LinkedIn', 'v4studio' ) ); ?>
						<?php $this->render_dynamic_social_field( 'pinterest', $data['pinterest_label'], $data['pinterest'], __( 'Pinterest', 'v4studio' ) ); ?>
						<?php $this->render_dynamic_social_field( 'youtube', $data['youtube_label'], $data['youtube'], __( 'YouTube', 'v4studio' ) ); ?>
					</div>
					<div class="v4studio-dynamic-row v4studio-dynamic-row-three">
						<?php $this->render_dynamic_social_field( 'tiktok', $data['tiktok_label'], $data['tiktok'], __( 'TikTok', 'v4studio' ) ); ?>
						<?php $this->render_dynamic_social_field( 'whatsapp', $data['whatsapp_label'], $data['whatsapp'], __( 'WhatsApp', 'v4studio' ), 'text' ); ?>
						<?php $this->render_dynamic_social_field( 'other_website', $data['other_website_label'], $data['other_website'], __( 'Other Website', 'v4studio' ) ); ?>
					</div>
				</div>
				<div class="v4studio-dynamic-save">
					<button class="button button-primary" data-v4studio-action="save_dynamic_data" type="button"><?php esc_html_e( 'Save Details', 'v4studio' ); ?></button>
					<span class="v4studio-save-message" data-v4studio-dynamic-message></span>
				</div>
			</div>
		</div>
		<?php
	}

	private function render_dynamic_text_field( string $key, string $label, string $value, string $type = 'text', string $fallback_label = '' ): void {
		$label = '' !== trim( $label ) ? $label : $fallback_label;
		?>
		<div class="v4studio-dynamic-field">
			<?php $this->render_dynamic_label_control( $key, $label, $fallback_label ); ?>
			<input type="<?php echo esc_attr( $type ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" data-v4studio-dynamic-field="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
		</div>
		<?php
	}

	private function render_dynamic_social_field( string $key, string $label, string $value, string $fallback_label, string $type = 'text' ): void {
		$label = '' !== trim( $label ) ? $label : $fallback_label;
		/* translators: %s: default social field label. */
		$label_input_label = sprintf( __( '%s dynamic tag label', 'v4studio' ), $fallback_label );
		/* translators: %s: current social field label. */
		$value_input_label = sprintf( __( '%s value', 'v4studio' ), $label );
		// An empty field says what it takes: a link starts with https://; WhatsApp takes a number.
		$placeholder = 'whatsapp' === $key ? __( 'Not set', 'v4studio' ) : 'https://';
		?>
		<div class="v4studio-dynamic-field v4studio-dynamic-social-field">
			<?php $this->render_dynamic_label_control( $key, $label, $fallback_label, $label_input_label ); ?>
			<input type="<?php echo esc_attr( $type ); ?>" aria-label="<?php echo esc_attr( $value_input_label ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" data-v4studio-dynamic-field="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
		</div>
		<?php
	}

	private function render_dynamic_textarea_field( string $key, string $label, string $value, string $fallback_label = '' ): void {
		$label = '' !== trim( $label ) ? $label : $fallback_label;
		?>
		<div class="v4studio-dynamic-field v4studio-dynamic-field-wide">
			<?php $this->render_dynamic_label_control( $key, $label, $fallback_label ); ?>
			<textarea rows="2" aria-label="<?php echo esc_attr( $label ); ?>" data-v4studio-dynamic-field="<?php echo esc_attr( $key ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
		</div>
		<?php
	}

	private function render_media_field( string $key, string $label, int $attachment_id, string $fallback_label = '' ): void {
		$label = '' !== trim( $label ) ? $label : $fallback_label;
		$url = $attachment_id ? wp_get_attachment_image_url( $attachment_id, 'medium' ) : '';
		/* translators: %s: media field label. */
		$delete_label = sprintf( __( 'Delete %s', 'v4studio' ), $label );
		// Which logo goes where: the field's tooltip, and the Choose Media button's description.
		$help = [
			'logo_dark'  => __( 'The dark version of your logo, for light backgrounds.', 'v4studio' ),
			'logo_light' => __( 'The light version of your logo, for dark backgrounds.', 'v4studio' ),
		][ $key ] ?? '';
		$help_id = 'v4studio-media-help-' . $key;
		?>
		<div class="v4studio-dynamic-field v4studio-media-field"<?php echo '' !== $help ? ' data-tooltip="' . esc_attr( $help ) . '"' : ''; ?>>
			<?php if ( '' !== $help ) : ?>
				<span hidden id="<?php echo esc_attr( $help_id ); ?>" data-v4studio-help><?php echo esc_html( $help ); ?></span>
			<?php endif; ?>
			<?php $this->render_dynamic_label_control( $key, $label, $fallback_label ); ?>
			<input type="hidden" data-v4studio-dynamic-field="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $attachment_id ); ?>">
			<button class="button v4studio-media-button" data-media-target="<?php echo esc_attr( $key ); ?>" type="button"<?php echo '' !== $help ? ' aria-describedby="' . esc_attr( $help_id ) . '"' : ''; ?>><?php esc_html_e( 'Choose Media', 'v4studio' ); ?></button>
			<img class="v4studio-media-preview v4studio-media-preview-<?php echo esc_attr( str_replace( '_', '-', $key ) ); ?> <?php echo $url ? 'has-image' : ''; ?>" data-media-preview="<?php echo esc_attr( $key ); ?>" src="<?php echo esc_url( $url ); ?>" alt="">
			<button class="v4studio-media-remove <?php echo $url ? 'has-image' : ''; ?>" data-media-remove="<?php echo esc_attr( $key ); ?>" type="button" aria-label="<?php echo esc_attr( $delete_label ); ?>">
				<?php $this->render_trash_icon(); ?>
				<span class="screen-reader-text"><?php esc_html_e( 'Delete', 'v4studio' ); ?></span>
			</button>
		</div>
		<?php
	}

	private function render_dynamic_label_control( string $key, string $label, string $fallback_label, string $input_label = '' ): void {
		$label = '' !== trim( $label ) ? $label : $fallback_label;
		/* translators: %s: default dynamic data field label. */
		$input_label = '' !== $input_label ? $input_label : sprintf( __( '%s dynamic tag label', 'v4studio' ), $fallback_label );
		?>
		<span class="v4studio-dynamic-label" data-v4studio-dynamic-label>
			<span class="v4studio-dynamic-label-text" tabindex="0" data-v4studio-dynamic-label-text><?php echo esc_html( $label ); ?></span>
			<?php
			/*
			 * Hover/focus affordance. Hidden until the label is hovered or focused, and
			 * hidden again while editing, where the open input speaks for itself.
			 */
			?>
			<span class="v4studio-dynamic-label-edit" data-v4studio-dynamic-label-edit><?php $this->render_edit_icon(); ?></span>
			<input class="v4studio-dynamic-label-input" type="text" maxlength="80" aria-label="<?php echo esc_attr( $input_label ); ?>" data-fallback-label="<?php echo esc_attr( $fallback_label ); ?>" data-v4studio-dynamic-field="<?php echo esc_attr( $key . '_label' ); ?>" value="<?php echo esc_attr( $label ); ?>">
		</span>
		<?php
	}
}
