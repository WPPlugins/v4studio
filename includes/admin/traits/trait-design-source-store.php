<?php
/**
 * Where V4 Studio stores its design-system source.
 *
 * save_css() is the one place V4 Studio writes `variables_css` / `classes_css`: it stores the text and its
 * parsed form, refreshes the backup data, repairs font stacks, clears Elementor's cache and re-earns the
 * retirement stamp. Admin_Page (backup restore, sync, reset) and the Tokens screen (save_variables) both
 * use it.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consuming classes must provide $parser (CSS_Parser) and $service (Elementor_Design_System_Service),
 * and use Admin_Import_Helpers.
 */
trait Design_Source_Store {

	private function failed_import_result( \Throwable $error ): array {
		// Exceptions may contain SQL, paths, or third-party response bodies.
		$message = __( 'Elementor could not complete the import request.', 'v4studio' );

		return [
			'imported' => [],
			'skipped'  => [],
			'failed'   => [
				[
					'item'   => 'elementor',
					/* translators: %s: Elementor import error message. */
					'reason' => sprintf( __( 'Elementor import failed: %s', 'v4studio' ), $message ),
				],
			],
			'warnings' => [
				__( 'Parsed CSS was saved in V4 Studio fallback data, but Elementor rejected the import request.', 'v4studio' ),
			],
			'fallback' => true,
		];
	}


	/**
	 * Persist the source WITHOUT asking whether the design system may retire its fallback.
	 *
	 * Named, rather than a bare `false` at the call site, because the boolean says what the
	 * caller does not want and nothing about why it is entitled to want it. Exactly one caller
	 * is: the additive Elementor ingest, which reads Elementor and writes only V4, so at the
	 * moment its source lands it has converged nothing and has no business claiming otherwise.
	 * It asks the verifier itself once ownership is durable.
	 *
	 * Every other writer pushes to Elementor first and must keep stamping. If a second
	 * non-converging caller ever appears it has to come here and say so, which is the point.
	 */
	private function save_css_without_stamping( string $kind, string $css, array $parsed ): void {
		$this->save_css( $kind, $css, $parsed, null, false );
	}

	private function save_css( string $kind, string $css, array $parsed, ?array $import = null, bool $stamp = true ): void {
		$settings = Plugin::get_settings();
		$removed_aliases = [];

		/*
		 * Class CSS reaches here only when the shipped classes are restored or added, from the
		 * bundled defaults/classes.css; token saves, backups and resets reach here as variables. The @media rules
		 * are put in order here so no write can store max-width:767 before max-width:1024 (both
		 * match a phone, and the wider rule would then win), and $parsed is recomputed so the
		 * payload always describes the text actually stored.
		 */
		if ( 'classes' === $kind ) {
			$normalized = $this->service->normalize_class_css_media_order( $css );

			if ( $normalized !== $css ) {
				$css    = $normalized;
				$parsed = $this->parser->parse_classes( $css );
			}
		}

		if ( 'variables' === $kind ) {
			$removed_aliases = $this->get_removed_aliases( (string) ( $settings['variables_css'] ?? '' ), $css );

			if ( ! empty( $removed_aliases ) ) {
				$css = $this->replace_removed_alias_references( $css, $removed_aliases );
				$parsed = $this->parser->parse_variables( $css );
				$this->replace_removed_aliases_in_settings( $settings, $removed_aliases );
			}
		}

		$settings[ $kind . '_css' ] = $css;
		$settings[ 'last_' . $kind ] = $parsed;

		if ( 'variables' === $kind ) {
			$settings['aliases_initialized'] = true;
			$settings['alias_overrides'] = $this->extract_alias_overrides_from_css( $css, $settings['alias_overrides'] ?? [] );
		}

		if ( null !== $import ) {
			$settings['last_import'][ $kind ] = $import;
			if ( ! empty( $import['imported'] ) ) {
				if ( 'variables' === $kind ) {
					$ignored = is_array( $settings['sync_ignore']['variables'] ?? null ) ? $settings['sync_ignore']['variables'] : [];
					$restored = $this->get_deleted_variable_labels( $import );
					$settings['sync_ignore']['variables'] = array_values(
						array_diff( array_map( 'sanitize_key', $ignored ), $restored )
					);
				} else {
					$settings['sync_ignore'][ $kind ] = [];
				}
			}
		}

		$settings['fallback_payload'][ $kind ] = $parsed['items'] ?? [];

		/*
		 * Font fallback stacks, for BOTH kinds.
		 *
		 * A variables save writes the token and re-stamps but never rewrites class records, so a
		 * token whose tail changed would leave every generated declaration stale. Running here
		 * covers that path as well as class writes, and it runs BEFORE the cache clear and the
		 * re-stamp below so the verifier sees the finished state.
		 */
		// The variants this save's class write replaced are V4's rewrite, not a user deletion.
		$settings = $this->repair_font_stacks( $settings, (array) ( $import['rewritten_variants'] ?? [] ) );

		Plugin::update_settings( $settings );
		$this->service->clear_elementor_cache();

		/*
		 * Source and Elementor have just been converged, so the retirement stamp is re-earned
		 * here. Every edit path that writes CSS funnels through save_css() — explicit save,
		 * restoring a backup, group reset and full reset — so this one call covers
		 * all of them.
		 *
		 * ONE CALLER IS NOT LIKE THE OTHERS. Every path above pushes to Elementor BEFORE saving,
		 * so "just converged" is a true statement about them. The additive Elementor ingest does
		 * the opposite -- it reads Elementor and writes only V4 -- and it leaves deliberate value
		 * differences behind for labels both systems already share. It therefore passes
		 * $stamp = false and calls the verifier itself once its ownership claims are durable.
		 *
		 * The verifier below has always judged from evidence rather than intent; what was wrong
		 * was this comment speaking for a caller whose convergence it could not vouch for.
		 *
		 * Without it the stamp only ever went stale: source_hash() moved with the edit, nothing
		 * re-verified, and the gate correctly refused to retire the fallback from that moment
		 * on. That is what put the 105KB stylesheet back on a site that had been certified
		 * retired, and it was unreachable by any user action.
		 *
		 * Fails closed by construction: verify_and_stamp_fallback_retirement() writes ok=false
		 * when verification or the binding audit reports anything, and the gate reads the
		 * evidence rather than the boolean. A rejected write never reaches this line.
		 */
		if ( ! $stamp ) {
			/*
			 * The caller is mid-workflow and cannot yet honestly say the design system is
			 * converged. Leaving the stamp alone is not neutral -- it is the safe answer:
			 * source_hash() has just moved, so the existing stamp no longer matches the source
			 * and the gate keeps the fallback stylesheet active until something re-verifies.
			 * The caller runs the real verifier once its work is durable.
			 */
			return;
		}

		$this->service->verify_and_stamp_fallback_retirement();
	}

	private function replace_removed_aliases_in_settings( array &$settings, array $aliases ): void {
		if ( empty( $aliases ) ) {
			return;
		}

		$settings['classes_css'] = $this->replace_removed_alias_references( (string) ( $settings['classes_css'] ?? '' ), $aliases );
		$classes = $this->parser->parse_classes( $settings['classes_css'] );
		$settings['last_classes'] = $classes;
		$settings['fallback_payload']['classes'] = $classes['items'] ?? [];
	}

	private function generated_alias_defaults(): array {
		/*
		 * Delegates to Alias_Resolver, which is the single source. This method previously carried
		 * its own copy that had drifted from the bundle's: it was missing three
		 * aliases and disagreed on --padding-card. Because the map is used here only as a key
		 * allow-list, the missing keys were silently discarding user overrides on save.
		 */
		return Alias_Resolver::generated_defaults();
	}

	private function sanitize_alias_overrides( $overrides ): array {
		$defaults = $this->generated_alias_defaults();
		$clean = [];

		if ( ! is_array( $overrides ) ) {
			return [];
		}

		foreach ( $defaults as $name => $default_value ) {
			if ( ! array_key_exists( $name, $overrides ) || ! is_string( $overrides[ $name ] ) ) {
				continue;
			}

			$value = trim( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', wp_unslash( $overrides[ $name ] ) ) ?? '' );

			if ( '' !== $value && strlen( $value ) <= 300 ) {
				$clean[ $name ] = $value;
			}
		}

		return $clean;
	}
}
