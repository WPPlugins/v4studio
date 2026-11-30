<?php
/**
 * Design-system import and alias helpers.
 *
 * Used by the Admin_Page and the Tokens screen.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consuming classes must provide:
 *
 * - $this->service (Elementor_Design_System_Service)
 * - failed_import_result( string $message ): array
 * - generated_alias_defaults(): array
 * - sanitize_alias_overrides( $overrides ): array
 *   Declared on the class, or supplied from a settings sanitizer.
 */
trait Admin_Import_Helpers {
	/**
	 * Merge variables Elementor holds INTO the authored source, adding only what is missing.
	 *
	 *   in Elementor, not in the source  -> appended to the `:root` block
	 *   in both                          -> the authored declaration is left untouched
	 *   in the source, not in Elementor  -> left alone, never deleted
	 *
	 * A variable is identified by its name.
	 *
	 * @return array{css:string,added:int,preserved:int,added_labels:string[]}
	 */
	private function merge_synced_css_additively( string $authored_css, string $synced_css ): array {
		$authored = (array) ( $this->parser->parse_variables( $authored_css )['items'] ?? [] );
		$incoming = (array) ( $this->parser->parse_variables( $synced_css )['items'] ?? [] );
		$key_of   = static fn( array $item ): string => strtolower( trim( (string) ( $item['name'] ?? '' ) ) );
		$known    = [];

		foreach ( $authored as $item ) {
			$key = $key_of( $item );

			if ( '' !== $key ) {
				$known[ $key ] = true;
			}
		}

		$missing = [];

		foreach ( $incoming as $item ) {
			$key = $key_of( $item );

			if ( '' === $key || isset( $known[ $key ] ) ) {
				continue;
			}

			// Guard against the same variable appearing twice in one payload.
			$known[ $key ] = true;
			$missing[]     = $item;
		}

		if ( empty( $missing ) ) {
			return [
				'css'          => $authored_css,
				'added'        => 0,
				'preserved'    => count( $authored ),
				'added_labels' => [],
			];
		}

		return [
			'css'          => $this->append_variables_to_root( $authored_css, $missing ),
			'added'        => count( $missing ),
			'preserved'    => count( $authored ),
			'added_labels' => array_map( static fn( array $item ): string => (string) ( $item['name'] ?? '' ), $missing ),
		];
	}

	/**
	 * Label a batch of failures with the stage they happened at.
	 *
	 * @param array<int,array{label:string,reason:string}> $failed
	 * @return array<int,array{label:string,reason:string,stage:string}>
	 */
	private function stage_ingest_failures( array $failed, string $stage ): array {
		foreach ( $failed as $i => $failure ) {
			$failed[ $i ]['stage'] = $stage;
		}

		return $failed;
	}

	/**
	 * Decide which shipped tokens held by Elementor this re-add may append AND own.
	 *
	 * The two questions are deliberately answered together. Appending a variable V4 cannot own
	 * is the defect this whole workflow exists to fix, so a candidate that fails ownership
	 * validation is kept out of the appended document as well -- not written and then reported.
	 *
	 * The proven additive merge is left exactly as it is. This narrows what is offered TO it:
	 * the returned document contains only safe candidates, so `merge_synced_css_additively()`
	 * still decides what is missing, still refuses to touch an authored rule, and still deletes
	 * nothing.
	 *
	 * @return array{incoming:string,candidates:array<int,array{label:string,id:string,value:string}>,failed:array<int,array{label:string,reason:string}>}
	 */
	private function prepare_variable_ingest( string $authored_css, string $incoming_css ): array {
		$authored = (array) ( $this->parser->parse_variables( $authored_css )['items'] ?? [] );
		$incoming = (array) ( $this->parser->parse_variables( $incoming_css )['items'] ?? [] );

		$known = [];

		foreach ( $authored as $item ) {
			$name = strtolower( trim( (string) ( $item['name'] ?? '' ) ) );

			if ( '' !== $name ) {
				$known[ $name ] = true;
			}
		}

		$appendable = [];
		$emit       = [];

		foreach ( $incoming as $item ) {
			$name  = strtolower( trim( (string) ( $item['name'] ?? '' ) ) );
			$value = trim( (string) ( $item['value'] ?? '' ) );

			if ( '' === $name || '' === $value || isset( $known[ $name ] ) ) {
				continue;
			}

			// One line per label even if the payload repeats it, matching the merge's own guard.
			$known[ $name ] = true;
			$label = \V4STUDIO\Variable_Ownership_Ledger::normalize_label( $name );

			if ( '' === $label ) {
				continue;
			}

			$appendable[]    = [ 'label' => $label, 'value' => $value ];
			$emit[ $label ]  = [ 'name' => (string) $item['name'], 'value' => $value ];
		}

		if ( empty( $appendable ) ) {
			return [ 'incoming' => ":root {\n}", 'candidates' => [], 'failed' => [] ];
		}

		/*
		 * FAIL CLOSED ON UNSETTLED AUTHORITY.
		 *
		 * The caller settles any outstanding journal before reaching here, and an explicit
		 * settlement always ends with the option gone. If one is somehow still present, the
		 * only safe move is to append nothing: preparing a second journal would overwrite the
		 * first, and the variable it was about to claim -- already in the source -- could then
		 * never be owned by anything. Refusing costs the operator a retry; the alternative
		 * costs them a variable, permanently.
		 */
		if ( \V4STUDIO\Variable_Ingest_Claim_Journal::exists() ) {
			$refused = [];

			foreach ( $appendable as $item ) {
				$refused[] = [
					'label'  => $item['label'],
					'reason' => \V4STUDIO\Variable_Ingest_Authority::REASON_JOURNAL_INVALID,
				];
			}

			return [ 'incoming' => ":root {\n}", 'candidates' => [], 'failed' => $refused ];
		}

		$evaluated = \V4STUDIO\Variable_Ingest_Authority::evaluate(
			$appendable,
			$this->service->get_raw_variable_identity(),
			\V4STUDIO\Variable_Ownership_Ledger::load()
		);

		$lines = [];

		foreach ( $evaluated['candidates'] as $candidate ) {
			$item = $emit[ $candidate['label'] ] ?? null;

			if ( null === $item ) {
				continue;
			}

			$lines[] = '  ' . $item['name'] . ': ' . $item['value'] . ';';
		}

		return [
			'incoming'   => ":root {\n" . implode( "\n", $lines ) . "\n}",
			'candidates' => $evaluated['candidates'],
			'failed'     => $evaluated['failed'],
		];
	}

	/**
	 * Append whole class rules to the authored document, media context and all.
	 */
	private function append_class_blocks( string $authored_css, array $items ): string {
		$blocks = [];

		foreach ( $items as $item ) {
			$block = $this->format_class_block( $item );

			if ( '' !== $block ) {
				$blocks[] = $block;
			}
		}

		if ( empty( $blocks ) ) {
			return $authored_css;
		}

		return rtrim( $authored_css ) . "\n\n" . implode( "\n\n", $blocks ) . "\n";
	}

	/**
	 * Add variable declarations to the authored `:root` block rather than rewriting it.
	 *
	 * Inserting before the LAST closing brace keeps the operator's own ordering and comments
	 * intact. A document with no `:root` block at all gets one, which is the only case where
	 * this writes structure rather than a declaration.
	 */
	private function append_variables_to_root( string $authored_css, array $items ): string {
		$lines = [];

		foreach ( $items as $item ) {
			$name  = trim( (string) ( $item['name'] ?? '' ) );
			$value = trim( (string) ( $item['value'] ?? '' ) );

			if ( '' === $name || '' === $value ) {
				continue;
			}

			$lines[] = sprintf( '  %s: %s;', $name, $value );
		}

		if ( empty( $lines ) ) {
			return $authored_css;
		}

		$body     = "\n" . implode( "\n", $lines );
		$position = strrpos( $authored_css, '}' );

		if ( false === $position ) {
			return rtrim( $authored_css ) . "\n:root {" . $body . "\n}\n";
		}

		return substr( $authored_css, 0, $position ) . $body . "\n" . substr( $authored_css, $position );
	}

	/**
	 * Replace one variable's value inside the authored document, leaving everything else alone.
	 *
	 * Returns null when the declaration cannot be located, which the caller treats as "keep the
	 * authored rule" rather than "append a second one".
	 */
	private function replace_variable_declaration( string $css, array $item ): ?string {
		$name  = trim( (string) ( $item['name'] ?? '' ) );
		$value = trim( (string) ( $item['value'] ?? '' ) );

		if ( '' === $name || '' === $value || 0 !== strpos( $name, '--' ) ) {
			return null;
		}

		$pattern = '/(' . preg_quote( $name, '/' ) . '\s*:\s*)([^;}]*)/';

		if ( ! preg_match( $pattern, $css ) ) {
			return null;
		}

		/*
		 * Only the LAST declaration is rewritten. A document that declares the same token twice
		 * resolves to its last one, so rewriting an earlier copy would change nothing visible
		 * while reporting success.
		 */
		$offset = 0;
		$last   = null;

		while ( preg_match( $pattern, $css, $m, PREG_OFFSET_CAPTURE, $offset ) ) {
			$last   = $m;
			$offset = $m[0][1] + max( 1, strlen( $m[0][0] ) );
		}

		if ( null === $last ) {
			return null;
		}

		$start = $last[2][1];

		return substr( $css, 0, $start ) . $value . substr( $css, $start + strlen( $last[2][0] ) );
	}

	/**
	 * Run the font fallback-stack repair and fold its manifest back into settings.
	 *
	 * LIVES IN THE TRAIT, so every class that saves the design source runs the same copy. A repair
	 * that lived on one class once completed reporting success while writing no manifest, no report
	 * and no font declarations: a silent no-op, the worst way for it to fail. Every save_css() calls
	 * this copy.
	 *
	 * Returns the settings array unchanged when the repair cannot run, so a save is never
	 * blocked by it. Conflicts and diagnostics surface as admin notices; they describe things
	 * deliberately LEFT ALONE, so they are informational, not failures.
	 *
	 * @param array<string,mixed> $settings
	 * @param string[]|null       $only_class_ids Limit the repair to these Elementor class ids (Add Missing Defaults'
	 *                                            recreated or refilled records); null repairs every class.
	 * @return array<string,mixed>
	 */
	private function repair_font_stacks( array $settings, array $rewritten_variants = [], ?array $only_class_ids = null ): array {
		if ( ! class_exists( '\\Elementor\\Plugin' ) ) {
			return $settings;
		}

		$manifest = is_array( $settings[ Font_Stack_Repair::MANIFEST_KEY ] ?? null )
			? $settings[ Font_Stack_Repair::MANIFEST_KEY ]
			: [];

		try {
			// The settings being saved, not the stored ones: save_css() calls this before it stores them.
			$result = $this->service->repair_font_stacks( $manifest, $rewritten_variants, is_string( $settings['variables_css'] ?? null ) ? $settings['variables_css'] : null, $only_class_ids );
		} catch ( \Throwable $error ) {
			return $settings;
		}

		$settings[ Font_Stack_Repair::MANIFEST_KEY ] = $result['manifest'];

		/*
		 * Reported, not thrown. Conflicts and diagnostics describe declarations deliberately
		 * LEFT ALONE -- a user-owned font-family, an unparsable stack, a stored value that is
		 * not a prefix of the authored one. Recording them in settings keeps them inspectable
		 * and assertable instead of vanishing into a transient notice.
		 */
		$settings['font_stack_report'] = [
			'written'     => (int) $result['written'],
			'removed'     => (int) $result['removed'],
			'tombstoned'  => array_values( $result['tombstoned'] ),
			'unverified'  => array_values( $result['unverified'] ),
			'conflicts'   => array_values( $result['conflicts'] ),
			'diagnostics' => array_values( $result['diagnostics'] ),
			'failed'      => array_values( $result['failed'] ),
		];

		return $settings;
	}

	private function bundled_default_css( string $kind ): string {
		$filename = 'variables' === $kind ? 'variables.css' : ( 'classes' === $kind ? 'classes.css' : '' );

		if ( '' === $filename ) {
			return '';
		}

		$path = V4STUDIO_DIR . 'defaults/' . $filename;

		if ( ! is_readable( $path ) ) {
			return '';
		}

		$contents = file_get_contents( $path );

		return is_string( $contents ) ? trim( $contents ) . "\n" : '';
	}

	private function default_variables_css(): string {
		return ":root {\n\n}";
	}

	private function extract_alias_declarations( string $css ): array {
		$aliases = [];
		$generated = $this->generated_alias_defaults();

		if ( ! preg_match_all( '/(--[a-zA-Z0-9_-]+)\s*:\s*([^;]+);/', $css, $matches, PREG_SET_ORDER ) ) {
			return $aliases;
		}

		foreach ( $matches as $match ) {
			$name = (string) ( $match[1] ?? '' );
			$value = trim( (string) ( $match[2] ?? '' ) );

			if ( isset( $generated[ $name ] ) || 'composite' === $this->get_variable_part_key( '', $value, $name ) ) {
				$aliases[ $name ] = $value;
			}
		}

		return $aliases;
	}

	private function extract_alias_overrides_from_css( string $css, $existing = [] ): array {
		$defaults = $this->generated_alias_defaults();
		$overrides = $this->sanitize_alias_overrides( $existing );

		if ( ! preg_match_all( '/(--[a-zA-Z0-9_-]+)\s*:\s*([^;]+);/', $css, $matches, PREG_SET_ORDER ) ) {
			return $overrides;
		}

		foreach ( $matches as $match ) {
			$name = $match[1] ?? '';

			if ( ! isset( $defaults[ $name ] ) ) {
				continue;
			}

			$value = trim( preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $match[2] ?? '' ) ?? '' );

			if ( '' !== $value && strlen( $value ) <= 300 ) {
				$overrides[ $name ] = $value;
			}
		}

		return $overrides;
	}

	private function extract_import_css( $section ): string {
		if ( is_string( $section ) ) {
			return $section;
		}

		if ( is_array( $section ) && is_string( $section['css'] ?? null ) ) {
			return $section['css'];
		}

		return '';
	}

	private function get_deleted_variable_labels( ?array $delete_result ): array {
		$labels = [];

		if ( empty( $delete_result['imported'] ) || ! is_array( $delete_result['imported'] ) ) {
			return [];
		}

		foreach ( $delete_result['imported'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			foreach ( [ 'label', 'name', 'id' ] as $key ) {
				if ( ! empty( $item[ $key ] ) && is_string( $item[ $key ] ) ) {
					$labels[] = sanitize_key( ltrim( $item[ $key ], '-' ) );
				}
			}
		}

		return array_values( array_unique( array_filter( $labels ) ) );
	}

	private function get_removed_aliases( string $previous_css, string $current_css ): array {
		return array_diff_key(
			$this->extract_alias_declarations( $previous_css ),
			$this->extract_alias_declarations( $current_css )
		);
	}

	/**
	 * The single funnel every admin write reaches: token saves, sync, restoring a backup's
	 * tokens, and adding or restoring the shipped classes.
	 *
	 * It uses the VERIFIED variants, so a write Elementor accepted but did not store is
	 * reported to the user instead of being announced as a success. Verification failures
	 * arrive in the result's `failed` bucket with an `unverified` flag, and stored source data
	 * is deliberately left intact so nothing is destroyed on a failed check.
	 */
	/**
	 * @param \V4STUDIO\Variable_Mutation_Scope|null $scope Deletion authority for this operation.
	 *        Omitted means NO_DELETION. Every caller states its own authority rather than
	 *        inheriting a permissive default, so a future partial payload arriving through this
	 *        funnel cannot prune the design system by omission.
	 */
	private function import_parsed_items( string $kind, array $items, ?\V4STUDIO\Variable_Mutation_Scope $scope = null, ?\V4STUDIO\Variable_Bootstrap $bootstrap = null ): array {
		try {
			return 'variables' === $kind
				? $this->service->import_variables_verified( $items, true, $scope, $bootstrap )
				: $this->service->import_classes_verified( $items );
		} catch ( \Throwable $error ) {
			return $this->failed_import_result( $error );
		}
	}

	/**
	 * Adoption authority for the explicit full Variables reset, or null.
	 *
	 * This is the ONLY place a Variable_Bootstrap is constructed. An operator asking to reset
	 * Variables to defaults is the authorisation; nothing else in the product may claim it, which
	 * is why eligibility is decided here at the caller rather than deep in the importer where any
	 * path could reach it.
	 *
	 * Restricted to `variables` + scope `all` + a defaults set that parsed cleanly.
	 *
	 * @param string $kind   Reset target.
	 * @param array  $parsed Parsed bundled defaults for this reset.
	 */
	private function variables_bootstrap_authority( string $kind, array $parsed ): ?\V4STUDIO\Variable_Bootstrap {
		if ( 'variables' !== $kind ) {
			return null;
		}

		// A source that dropped declarations is not the current defaults.
		if ( ! empty( $parsed['skipped'] ) || empty( $parsed['items'] ) ) {
			return null;
		}

		if ( ! \V4STUDIO\Variable_Bootstrap::eligible( \V4STUDIO\Variable_Ownership_Ledger::load() ) ) {
			return null;
		}

		$labels = [];

		foreach ( (array) $parsed['items'] as $item ) {
			$label = \V4STUDIO\Variable_Ownership_Ledger::normalize_label( (string) ( $item['label'] ?? $item['name'] ?? '' ) );

			if ( '' !== $label ) {
				$labels[] = $label;
			}
		}

		if ( empty( $labels ) ) {
			return null;
		}

		return \V4STUDIO\Variable_Bootstrap::begin( $labels );
	}

	private function replace_css_variable_reference( string $css, string $name, string $replacement ): string {
		$offset = 0;

		while ( false !== ( $start = stripos( $css, 'var(', $offset ) ) ) {
			$open = $start + 3;
			$depth = 0;
			$end = null;
			$length = strlen( $css );

			for ( $cursor = $open; $cursor < $length; $cursor++ ) {
				$character = $css[ $cursor ];

				if ( '(' === $character ) {
					$depth++;
				} elseif ( ')' === $character ) {
					$depth--;

					if ( 0 === $depth ) {
						$end = $cursor;
						break;
					}
				}
			}

			if ( null === $end ) {
				break;
			}

			$inner = substr( $css, $open + 1, $end - $open - 1 );
			$inner_depth = 0;
			$comma = null;
			$inner_length = strlen( $inner );

			for ( $cursor = 0; $cursor < $inner_length; $cursor++ ) {
				$character = $inner[ $cursor ];

				if ( '(' === $character ) {
					$inner_depth++;
				} elseif ( ')' === $character ) {
					$inner_depth--;
				} elseif ( ',' === $character && 0 === $inner_depth ) {
					$comma = $cursor;
					break;
				}
			}

			$reference = trim( null === $comma ? $inner : substr( $inner, 0, $comma ) );

			if ( $name === $reference ) {
				$css = substr( $css, 0, $start ) . $replacement . substr( $css, $end + 1 );
				$offset = $start + strlen( $replacement );
				continue;
			}

			$offset = $start + 4;
		}

		return $css;
	}

	private function replace_removed_alias_references( string $css, array $aliases ): string {
		$passes = max( 1, count( $aliases ) );

		for ( $pass = 0; $pass < $passes; $pass++ ) {
			$before = $css;

			foreach ( $aliases as $name => $replacement ) {
				$css = $this->replace_css_variable_reference( $css, (string) $name, trim( (string) $replacement ) );
			}

			if ( $before === $css ) {
				break;
			}
		}

		return $css;
	}

	/**
	 * The variable group a token belongs to (color, font, text, spacing, size, layout, radius, border,
	 * shadow, or composite for a value that points at another variable), from its name first, then its type.
	 */
	private function get_variable_part_key( string $type, string $value, string $name = '' ): string {
		$name = strtolower( trim( $name ) );
		$type = strtolower( trim( $type ) );

		if ( preg_match( '/\bvar\(\s*--[a-zA-Z0-9_-]+/', $value ) ) {
			return 'composite';
		}

		/*
		 * The --padding-* namespace is the padding aliases, whatever their value. An alias is usually a reference
		 * to a base token, which is what the check above sees, but the card and accordion paddings are direct
		 * values (a fluid clamp() and fixed lengths) and carry no var(). This files them with the aliases.
		 */
		if ( preg_match( '/^--padding(?:-|$)/', $name ) ) {
			return 'composite';
		}

		if ( preg_match( '/^--font(?:-|$)/', $name ) ) {
			return 'font';
		}

		if ( preg_match( '/^--text(?:-|$)/', $name ) ) {
			return 'text';
		}

		if ( preg_match( '/^--(?:space|spacing)(?:-|$)/', $name ) ) {
			return 'spacing';
		}

		if ( preg_match( '/^--size(?:-|$)/', $name ) ) {
			return 'size';
		}

		if ( preg_match( '/^--layout(?:-|$)/', $name ) ) {
			return 'layout';
		}

		if ( preg_match( '/^--radius(?:-|$)/', $name ) ) {
			return 'radius';
		}

		if ( preg_match( '/^--border(?:-|$)/', $name ) ) {
			return 'border';
		}

		if ( preg_match( '/^--shadow(?:-|$)|(?:^|-)shadow(?:-|$)/', $name ) ) {
			return 'shadow';
		}

		if ( 'color' === $type ) {
			return 'color';
		}

		if ( 'font' === $type ) {
			return 'font';
		}

		if ( 'size' === $type ) {
			return 'size';
		}

		return 'text';
	}

	/**
	 * Render one parsed class item back to CSS, preserving its media context.
	 *
	 * The `@media` wrapper must be kept: without it every responsive rule is flattened to top
	 * level, and the last unconditional rule wins at every viewport.
	 *
	 * `media_query` holds the condition only, e.g. `(max-width: 767px)`, so the `@media`
	 * keyword is added here exactly as the JS does.
	 */
	private function format_class_block( array $item ): string {
		$selector = trim( (string) ( $item['selector'] ?? '' ) );

		if ( '' === $selector ) {
			return '';
		}

		$lines = [ $selector . ' {' ];
		foreach ( (array) ( $item['declarations'] ?? [] ) as $property => $declaration_value ) {
			$lines[] = sprintf( '  %s: %s;', trim( (string) $property ), trim( (string) $declaration_value ) );
		}
		$lines[] = '}';

		$media_query = trim( (string) ( $item['media_query'] ?? '' ) );

		if ( '' === $media_query ) {
			return implode( "\n", $lines );
		}

		$indented = array_map( static fn( string $line ): string => '  ' . $line, $lines );

		return '@media ' . $media_query . " {\n" . implode( "\n", $indented ) . "\n}";
	}
}
