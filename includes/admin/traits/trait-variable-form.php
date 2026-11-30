<?php
/**
 * Variable forms: the Tokens screen sends typed rows, and each value is built from its fields.
 *
 * The Tokens screen sends rows such as `{op:"set", name:"--radius-button", kind:"alias",
 * target:"--radius-md"}`. Each row is checked and its value is BUILT here by Design_Token_Value;
 * the stored variables_css is then edited in place, only the changed variables are written to
 * Elementor, and save_css() refreshes the backup data and the retirement stamp once per save.
 * No `css` parameter is read anywhere in this path.
 *
 * Used by the Tokens screen (Tokens_Screen, which answers save_variables) and by Admin_Page, whose
 * backup restore applies the backup's token values through the same rows.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/class-save-revision.php';

/**
 * Consuming classes must provide: $parser (CSS_Parser), $service, save_css(), save_css_without_stamping(),
 * import_parsed_items(), replace_variable_declaration(), append_variables_to_root(), bundled_default_css(),
 * and Admin_Import_Helpers' get_variable_part_key(), prepare_variable_ingest(),
 * merge_synced_css_additively() and stage_ingest_failures().
 */
trait Variable_Form {

	/** Most rows one save may carry, and the largest rows document accepted. */
	private static int $variable_form_max_rows  = 200;
	private static int $variable_form_max_bytes = 65536;

	/** The row fields the form reads, and what each must hold: text, a number, or either (`value` is a colour or a number). */
	private static array $variable_form_fields = [
		'op'      => 'text',
		'name'    => 'text',
		'kind'    => 'text',
		'mode'    => 'text',
		'unit'    => 'text',
		'family'  => 'text',
		'generic' => 'text',
		'target'  => 'text',
		'value'   => 'text or number',
		'min'     => 'number',
		'max'     => 'number',
		'vmin'    => 'number',
		'vmax'    => 'number',
		'number'  => 'number',
		'live'    => 'text',
	];

	/** Categories an alias may point into, by the category of the token it points at by default. */
	private static array $alias_families = [
		'radius'  => [ 'radius' ],
		'spacing' => [ 'spacing', 'size' ],
		'size'    => [ 'spacing', 'size' ],
		'layout'  => [ 'layout' ],
		'text'    => [ 'text' ],
	];

	/**
	 * The token a page must send back to save over the variables it loaded: the `variables_source` save revision
	 * (Save_Revision), so a tab from an older tokens.js is refused after an update as well.
	 */
	private function variables_revision( string $css ): string {
		return Save_Revision::of( 'variables_source', $css );
	}

	/**
	 * Every V4 Studio token, as a form row: name, category, the editable model from describe(),
	 * its shipped model as `default` (so the Tokens screen can preview the shipped values before
	 * applying them), and for aliases the tokens it may point at. Other variables are managed in
	 * Elementor's Variables manager.
	 *
	 * @param array<string,array>|null $elementor Elementor's values for the shipped tokens, as models
	 *                                            (elementor_shipped_models()); null reads them when a
	 *                                            shipped token is missing from the source.
	 * @return array<int,array<string,mixed>>
	 */
	private function variable_form_rows( string $css, ?array $elementor = null ): array {
		$parsed  = $this->parser->parse_variables( $css );
		$items   = is_array( $parsed['items'] ?? null ) ? $parsed['items'] : [];
		$shipped = $this->shipped_variable_values();
		$rows    = [];
		$listed  = [];
		$live    = $this->elementor_live_values();

		foreach ( $items as $item ) {
			$name  = (string) ( $item['name'] ?? '' );
			$value = (string) ( $item['value'] ?? '' );

			$model = Design_Token_Value::describe( $value );

			// The Tokens screen lists V4 Studio's tokens and the fonts added on it; other variables are Elementor's to manage.
			if ( ! isset( $shipped[ $name ] ) && ! $this->is_added_font( $name, $model ) ) {
				continue;
			}

			$listed[ $name ] = true;

			$row   = [
				'name'     => $name,
				'category' => $this->get_variable_part_key( (string) ( $item['type'] ?? '' ), $value, $name ),
				'model'    => $model,
				'shipped'  => isset( $shipped[ $name ] ),
				'alias'    => $this->is_alias_name( $name, $model ),
			];

			if ( ! $row['shipped'] ) {
				$row['added'] = true;
			}

			if ( $row['shipped'] ) {
				$row['default'] = Design_Token_Value::describe( $shipped[ $name ] );
			}

			if ( $row['alias'] ) {
				$row['targets'] = $this->alias_targets( $name, $items );
			}

			/*
			 * What Elementor holds for this token now. `live` fingerprints it, and a save sends it back, so a value
			 * edited in Elementor's Variables manager after the page loaded is never overwritten unseen
			 * (variable_form_stale_rows()). A value edited there before the page loaded is shown instead of
			 * V4 Studio's stored copy (`elementor`, when the screen can edit that kind of value), flagged
			 * `changedInElementor`, and kept or restored only when the user chooses (the `keep` row, or a `set`).
			 */
			if ( null !== $live ) {
				$row['live'] = self::variable_live_fingerprint( $live[ $name ] ?? null );

				$change = isset( $live[ $name ] ) && null !== $model ? $this->elementor_change( $name, $model, $value, $live[ $name ] ) : null;

				if ( null !== $change ) {
					$row['changedInElementor'] = true;
					$row['elementorValue']     = $live[ $name ];

					if ( null !== $change['model'] ) {
						$row['elementor'] = $change['model'];
					}
				}
			}

			$rows[] = $row;
		}

		/*
		 * A shipped token missing from the source is listed too (this replaces Add from
		 * Elementor): no model, its shipped model as `default`, and `missing` set, so its section offers it
		 * back as a change to add. When Elementor still holds that token with a value Design_Token_Value
		 * reads and the token's kind allows, that value is `proposed`, so an edit made there is not lost.
		 */
		$missing = [];

		foreach ( $shipped as $name => $value ) {
			if ( ! isset( $listed[ $name ] ) ) {
				$missing[] = '  ' . $name . ': ' . $value . ';';
			}
		}

		if ( ! empty( $missing ) && null === $elementor ) {
			$elementor = $this->elementor_shipped_models();
		}

		foreach ( empty( $missing ) ? [] : (array) ( $this->parser->parse_variables( ":root {\n" . implode( "\n", $missing ) . "\n}" )['items'] ?? [] ) as $item ) {
			$name    = (string) ( $item['name'] ?? '' );
			$value   = (string) ( $item['value'] ?? '' );
			$default = Design_Token_Value::describe( $value );

			if ( null === $default ) {
				continue;
			}

			$row = [
				'name'     => $name,
				'category' => $this->get_variable_part_key( (string) ( $item['type'] ?? '' ), $value, $name ),
				'model'    => null,
				'shipped'  => true,
				'alias'    => $this->is_alias_name( $name, $default ),
				'default'  => $default,
				'missing'  => true,
			];

			if ( isset( $elementor[ $name ] ) && $this->variable_kind_may_change( $default, (string) ( $elementor[ $name ]['kind'] ?? '' ), $name ) ) {
				$row['proposed'] = $elementor[ $name ];
			}

			if ( $row['alias'] ) {
				$row['targets'] = $this->alias_targets( $name, $items );
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Check every row and apply it to the stored text. All or nothing: any error and the caller
	 * saves nothing.
	 *
	 * @return array{css:string,changed:string[],added:string[],deleted:string[],errors:array<int,array{name:string,message:string}>}
	 */
	private function apply_variable_form_rows( string $css, array $rows ): array {
		$parsed  = $this->parser->parse_variables( $css );
		$items   = [];
		$errors  = [];
		$changed = [];
		$added   = [];

		foreach ( (array) ( $parsed['items'] ?? [] ) as $item ) {
			$items[ (string) ( $item['name'] ?? '' ) ] = $item;
		}

		$shipped = $this->shipped_variable_values();
		$expect  = [];
		$deleted = [];
		$kept    = [];

		foreach ( $rows as $row ) {
			// The row's shape is checked before any field is cast, so a malformed field never becomes a valid value.
			$shape = $this->variable_form_row_error( $row );
			$row   = is_array( $row ) ? $row : [];
			$name  = '--' . ltrim( sanitize_key( ltrim( is_string( $row['name'] ?? null ) ? $row['name'] : '', '-' ) ), '-' );
			$fail  = static function ( string $message ) use ( &$errors, $name ): void {
				$errors[] = [ 'name' => $name, 'message' => $message ];
			};

			if ( null !== $shape ) {
				$fail( $shape );
				continue;
			}

			$op = sanitize_key( (string) ( $row['op'] ?? '' ) );

			if ( '--' === $name || isset( $expect[ $name ] ) ) {
				$fail( __( 'Each variable can change once per save.', 'v4studio' ) );
				continue;
			}

			/*
			 * This screen edits V4 Studio's tokens and the fonts added on it. Other variables in Elementor are
			 * edited in Elementor's Variables manager and left as they are here. A V4 Studio token can be reset to
			 * its shipped value; a font added on this screen can be deleted.
			 */
			$added_font = ! isset( $shipped[ $name ] ) && $this->is_added_font_name( $name );

			if ( ! isset( $shipped[ $name ] ) && ! $added_font ) {
				$fail( __( 'This is not a V4 Studio token. Create or edit other variables in Elementor\'s Variables manager.', 'v4studio' ) );
				continue;
			}

			if ( 'delete' === $op ) {
				if ( ! $added_font ) {
					$fail( __( 'A V4 Studio token can be reset to its shipped value, not deleted.', 'v4studio' ) );
					continue;
				}

				if ( ! isset( $items[ $name ] ) || ! $this->is_added_font( $name, Design_Token_Value::describe( (string) $items[ $name ]['value'] ) ) ) {
					$fail( __( 'This font does not exist.', 'v4studio' ) );
					continue;
				}

				$next = $this->remove_variable_declaration( $css, $name );

				if ( null === $next ) {
					$fail( __( 'This variable could not be found.', 'v4studio' ) );
					continue;
				}

				$css             = $next;
				$deleted[]       = $name;
				$expect[ $name ] = 'deleted';
				continue;
			}

			if ( 'keep' === $op ) {
				/*
				 * Keep the value Elementor holds now: V4 Studio's stored copy takes it, and nothing is written to
				 * Elementor. A font keeps its own fallback stack after Elementor's family.
				 */
				$live = $this->elementor_live_values();

				if ( ! isset( $items[ $name ] ) || null === $live || ! isset( $live[ $name ] ) ) {
					$fail( __( 'Elementor does not hold this variable, so there is no value to keep.', 'v4studio' ) );
					continue;
				}

				$stored_model = Design_Token_Value::describe( (string) $items[ $name ]['value'] );
				$value        = trim( (string) $live[ $name ] );

				if ( 'font' === ( $stored_model['kind'] ?? '' ) ) {
					$value = $this->variable_form_value( 'font', [ 'family' => $this->first_font_family( $value ), 'generic' => (string) ( $stored_model['generic'] ?? 'sans-serif' ) ], $name, $items );
				}

				$next = null === $value || '' === $value ? null : $this->replace_variable_declaration( $css, [ 'name' => $name, 'value' => $value ] );

				if ( null === $next ) {
					$fail( __( 'Elementor\'s value could not be kept.', 'v4studio' ) );
					continue;
				}

				$css             = $next;
				$kept[]          = $name;
				$expect[ $name ] = 'kept';
				continue;
			}

			if ( $added_font && 'font' !== sanitize_key( (string) ( $row['kind'] ?? '' ) ) ) {
				$fail( 'reset' === $op ? __( 'A font added on this screen has no shipped value to reset to.', 'v4studio' ) : __( 'A token added on this screen holds a font.', 'v4studio' ) );
				continue;
			}

			if ( 'reset' === $op ) {
				if ( ! isset( $items[ $name ] ) ) {
					$fail( __( 'This variable does not exist.', 'v4studio' ) );
					continue;
				}

				$value = $shipped[ $name ];
				$kind  = Design_Token_Value::describe( $value )['kind'];
			} elseif ( in_array( $op, [ 'set', 'add' ], true ) ) {
				$kind  = sanitize_key( (string) ( $row['kind'] ?? '' ) );
				$value = $this->variable_form_value( $kind, $row, $name, $items );

				if ( null === $value && 'size' === $kind && 'fluid' === sanitize_key( (string) ( $row['mode'] ?? '' ) )
					&& ! Design_Token_Value::viewport( $row['vmin'] ?? Design_Token_Value::VIEWPORT_MIN, $row['vmax'] ?? Design_Token_Value::VIEWPORT_MAX ) ) {
					$fail(
						sprintf(
							/* translators: 1: smallest allowed width, 2: largest allowed width, 3: smallest allowed difference, all in px. */
							__( 'The View Port must be whole px from %1$d to %2$d, with the larger width at least %3$d px above the smaller.', 'v4studio' ),
							Design_Token_Value::VIEWPORT_LOWEST,
							Design_Token_Value::VIEWPORT_HIGHEST,
							Design_Token_Value::VIEWPORT_GAP
						)
					);
					continue;
				}

				if ( null === $value ) {
					$fail( __( 'This value is not valid for this kind of variable.', 'v4studio' ) );
					continue;
				}

				$floor = $this->variable_form_min_px()[ $name ] ?? 0;

				if ( $floor > 0 && 'size' === $kind && ! $this->variable_form_meets_floor( $row, $floor ) ) {
					/* translators: 1: variable name, 2: smallest allowed size in pixels. */
					$fail( sprintf( __( '%1$s must be at least %2$d px, so compact buttons stay easy to tap.', 'v4studio' ), $name, $floor ) );
					continue;
				}

				if ( 0 === strpos( $name, '--layout-width-' ) && ! $this->variable_form_above_zero( $value ) ) {
					$fail( __( 'A Layout Width must be larger than zero.', 'v4studio' ) );
					continue;
				}

				if ( 'set' === $op && ! isset( $items[ $name ] ) ) {
					$fail( __( 'This variable does not exist.', 'v4studio' ) );
					continue;
				}

				if ( 'set' === $op && ! $this->variable_kind_may_change( Design_Token_Value::describe( (string) $items[ $name ]['value'] ), $kind, $name ) ) {
					$fail( __( 'This variable cannot take that kind of value.', 'v4studio' ) );
					continue;
				}

				// A shipped token comes back with a value of its own kind; a token added on this screen is a font.
				$addable = isset( $shipped[ $name ] )
					? $this->variable_kind_may_change( (array) Design_Token_Value::describe( $shipped[ $name ] ), $kind, $name )
					: 'font' === $kind;

				if ( 'add' === $op && ( isset( $items[ $name ] ) || ! $addable ) ) {
					$fail( isset( $items[ $name ] ) ? __( 'A variable with this name already exists.', 'v4studio' ) : __( 'This variable cannot take that kind of value.', 'v4studio' ) );
					continue;
				}
			} else {
				$fail( __( 'Unknown change.', 'v4studio' ) );
				continue;
			}

			if ( 'add' === $op ) {
				$css     = $this->append_variables_to_root( $css, [ [ 'name' => $name, 'value' => $value ] ] );
				$added[] = $name;
			} else {
				$next = $this->replace_variable_declaration( $css, [ 'name' => $name, 'value' => $value ] );

				if ( null === $next ) {
					$fail( __( 'This variable could not be found.', 'v4studio' ) );
					continue;
				}

				$css = $next;
			}

			$changed[]       = $name;
			$expect[ $name ] = 'alias' === $kind ? 'size' : $kind;
		}

		// The parser decides how Elementor will type each value; a row whose value would land as
		// another type (a colour named like a size, say) is refused rather than mistyped.
		if ( empty( $errors ) && ! empty( $expect ) ) {
			$types = [];

			foreach ( (array) ( $this->parser->parse_variables( $css )['items'] ?? [] ) as $item ) {
				$types[ (string) ( $item['name'] ?? '' ) ] = (string) ( $item['type'] ?? '' );
			}

			foreach ( $expect as $name => $type ) {
				if ( 'kept' === $type ) {
					continue; // what Elementor already holds and types
				}

				if ( 'deleted' === $type ) {
					if ( isset( $types[ $name ] ) ) {
						$errors[] = [ 'name' => $name, 'message' => __( 'This variable could not be removed.', 'v4studio' ) ];
					}

					continue;
				}

				if ( ! in_array( $type, [ 'number' ], true ) && ( $types[ $name ] ?? '' ) !== $type ) {
					$errors[] = [ 'name' => $name, 'message' => __( 'This name does not suit this kind of value.', 'v4studio' ) ];
				}
			}
		}

		return [ 'css' => $css, 'changed' => $changed, 'added' => $added, 'deleted' => $deleted, 'kept' => $kept, 'errors' => $errors ];
	}

	/**
	 * Elementor's current raw values by token name (`--name` => value), read through its own variables list; null
	 * when Elementor cannot be read, so nothing is flagged and no save is refused on a guess.
	 *
	 * @return array<string,string>|null
	 */
	private function elementor_live_values(): ?array {
		try {
			$css = (string) $this->service->export_variables_css( [] );
		} catch ( \Throwable $e ) {
			return null;
		}

		$values = [];

		foreach ( (array) ( $this->parser->parse_variables( $css )['items'] ?? [] ) as $item ) {
			$values[ (string) ( $item['name'] ?? '' ) ] = (string) ( $item['value'] ?? '' );
		}

		return empty( $values ) ? null : $values;
	}

	/** A short fingerprint of what Elementor holds for a token; '' when it holds nothing. */
	private static function variable_live_fingerprint( ?string $value ): string {
		return null === $value ? '' : substr( md5( trim( $value ) ), 0, 16 );
	}

	/** The first family of a font stack, unquoted: `"DM Sans", sans-serif` gives `DM Sans`. */
	private function first_font_family( string $stack ): string {
		$first = trim( explode( ',', $stack )[0] );

		return trim( $first, " \t\"'" );
	}

	/**
	 * Whether Elementor's value for a token differs from V4 Studio's stored copy, and if so the model the screen can
	 * show for it (null when it cannot edit that value). Elementor holds a font as its family only, so a font
	 * differs only when the family does; a colour is compared without case.
	 *
	 * @return array{model:?array}|null null when they are the same.
	 */
	private function elementor_change( string $name, array $model, string $stored, string $live ): ?array {
		$stored = trim( $stored );
		$live   = trim( $live );

		if ( $live === $stored ) {
			return null;
		}

		if ( 'font' === ( $model['kind'] ?? '' ) ) {
			$family = $this->first_font_family( $live );

			if ( '' === $family || 0 === strcasecmp( $family, (string) ( $model['family'] ?? '' ) ) ) {
				return null;
			}

			return [ 'model' => [ 'kind' => 'font', 'family' => $family, 'generic' => (string) ( $model['generic'] ?? 'sans-serif' ) ] ];
		}

		if ( 'color' === ( $model['kind'] ?? '' ) && 0 === strcasecmp( $live, $stored ) ) {
			return null;
		}

		$live_model = Design_Token_Value::describe( $live );

		if ( null !== $live_model && $live_model == $model ) {
			return null;
		}

		$editable = null !== $live_model && $this->variable_kind_may_change( $model, (string) ( $live_model['kind'] ?? '' ), $name );

		return [ 'model' => $editable ? $live_model : null ];
	}

	/**
	 * The rows of a save that act on a token Elementor changed after the page loaded: each row carries the `live`
	 * fingerprint the page was given, and Elementor no longer holds that value. Rows without a fingerprint (an import,
	 * a backup restore) are not checked; nor is anything when Elementor cannot be read.
	 *
	 * @return string[] the token names
	 */
	private function variable_form_stale_rows( array $rows ): array {
		$live  = null;
		$stale = [];

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['live'] ?? null ) ) {
				continue;
			}

			$live = $live ?? $this->elementor_live_values();

			if ( null === $live ) {
				return [];
			}

			$name = '--' . ltrim( sanitize_key( ltrim( (string) ( $row['name'] ?? '' ), '-' ) ), '-' );

			if ( ! hash_equals( self::variable_live_fingerprint( $live[ $name ] ?? null ), $row['live'] ) ) {
				$stale[] = $name;
			}
		}

		return $stale;
	}

	/**
	 * Why a row cannot be read, or null when it can. A row is a set of named fields, and each field the
	 * form reads holds text or a number as $variable_form_fields says (a numeric field may hold a numeric
	 * string; its value is checked later). An array, object, null or true/false in such a field is
	 * refused, whether the row came from the request or an import. Fields the form does not read are
	 * ignored.
	 *
	 * @param mixed $row One row as decoded or filtered.
	 */
	private function variable_form_row_error( $row ): ?string {
		if ( ! is_array( $row ) ) {
			return __( 'Each change must be a set of named fields.', 'v4studio' );
		}

		foreach ( self::$variable_form_fields as $field => $type ) {
			if ( ! array_key_exists( $field, $row ) ) {
				continue;
			}

			$value = $row[ $field ];

			if ( is_string( $value ) || ( 'text' !== $type && ( is_int( $value ) || is_float( $value ) ) ) ) {
				continue;
			}

			if ( 'text' === $type ) {
				/* translators: %s: the name of a row field, such as family. */
				return sprintf( __( 'The %s field must be text.', 'v4studio' ), $field );
			}

			if ( 'number' === $type ) {
				/* translators: %s: the name of a row field, such as min. */
				return sprintf( __( 'The %s field must be a number.', 'v4studio' ), $field );
			}

			/* translators: %s: the name of a row field, such as value. */
			return sprintf( __( 'The %s field must be text or a number.', 'v4studio' ), $field );
		}

		return null;
	}

	/**
	 * A font token added on the Tokens screen is named `--font-custom-<family>`, for example
	 * `--font-custom-dm-sans` (lowercase letters and digits in hyphen-separated words, at most 64
	 * characters). No shipped token, and nothing V4 Studio generates elsewhere, uses that prefix, so the
	 * name alone says the screen made it. Collisions are refused: `add` needs a name V4 Studio's source
	 * does not hold, and a name Elementor already holds under another owner is reported and not kept.
	 */
	private function is_added_font_name( string $name ): bool {
		return strlen( $name ) <= 64 && 1 === preg_match( '/^--font-custom-[a-z0-9]+(?:-[a-z0-9]+)*$/', $name );
	}

	/** An added font: its name, and a value that is a font. */
	private function is_added_font( string $name, array $model ): bool {
		return $this->is_added_font_name( $name ) && 'font' === ( $model['kind'] ?? '' );
	}

	/**
	 * Sizes with a floor, in px: a compact button's minimum height stays at least 44 px,
	 * so it stays easy to tap. The Tokens screen holds its sliders there too.
	 *
	 * @return array<string,int>
	 */
	private function variable_form_min_px(): array {
		return [ '--min-height-button-compact' => 44 ];
	}

	/**
	 * Does a typed size row reach the floor? Lengths compare in px on a 16px root; any other unit does not. An
	 * expression reaches it only as max() whose first length does, since max() is never smaller than that length.
	 */
	private function variable_form_meets_floor( array $row, int $floor ): bool {
		$mode = sanitize_key( (string) ( $row['mode'] ?? '' ) );

		if ( 'fluid' === $mode ) {
			return (float) ( $row['min'] ?? 0 ) >= $floor && (float) ( $row['max'] ?? 0 ) >= $floor;
		}

		if ( 'expression' === $mode ) {
			if ( ! preg_match( '/^max\(\s*(\d*\.?\d+)(px|rem)\s*,/', trim( (string) ( $row['value'] ?? '' ) ), $first ) ) {
				return false;
			}

			return (float) $first[1] * ( 'rem' === $first[2] ? Design_Token_Value::ROOT_PX : 1 ) >= $floor;
		}

		$factor = [ 'px' => 1, 'rem' => Design_Token_Value::ROOT_PX ][ (string) ( $row['unit'] ?? '' ) ] ?? 0;

		return 'fixed' === $mode && $factor > 0 && (float) ( $row['number'] ?? 0 ) * $factor >= $floor;
	}

	/** Is a value larger than zero? Design_Token_Value::above_zero() holds the rule, shared with the install's take-back. */
	private function variable_form_above_zero( string $value ): bool {
		return Design_Token_Value::above_zero( $value );
	}

	/** Build the CSS value for one row from its typed fields, or null. */
	private function variable_form_value( string $kind, array $row, string $name, array $items ): ?string {
		switch ( $kind ) {
			case 'color':
				return Design_Token_Value::color( (string) ( $row['value'] ?? '' ) );
			case 'size':
				$mode = sanitize_key( (string) ( $row['mode'] ?? '' ) );

				// A fluid row may name its View Port (vmin, vmax); without one it is the default 320-1440 px.
				if ( 'fluid' === $mode && is_numeric( $row['min'] ?? null ) && is_numeric( $row['max'] ?? null ) ) {
					$viewport_min = $row['vmin'] ?? Design_Token_Value::VIEWPORT_MIN;
					$viewport_max = $row['vmax'] ?? Design_Token_Value::VIEWPORT_MAX;

					return Design_Token_Value::viewport( $viewport_min, $viewport_max )
						? Design_Token_Value::fluid( (float) $row['min'], (float) $row['max'], (int) $viewport_min, (int) $viewport_max )
						: null;
				}

				if ( 'fixed' === $mode && is_numeric( $row['number'] ?? null ) ) {
					return Design_Token_Value::fixed( (float) $row['number'], (string) ( $row['unit'] ?? '' ) );
				}

				// A size written as an expression (clamp(), min(), max(), calc(), var()), checked by the same grammar.
				if ( 'expression' === $mode && is_string( $row['value'] ?? null ) ) {
					return Design_Token_Value::size( $row['value'] );
				}

				return null;
			case 'font':
				return Design_Token_Value::font( (string) ( $row['family'] ?? '' ), (string) ( $row['generic'] ?? '' ) );
			case 'number':
				return Design_Token_Value::number( (string) ( $row['value'] ?? '' ) );
			case 'alias':
				$target = '--' . ltrim( sanitize_key( ltrim( (string) ( $row['target'] ?? '' ), '-' ) ), '-' );

				return in_array( $target, $this->alias_targets( $name, array_values( $items ) ), true ) ? Design_Token_Value::alias( $target ) : null;
		}

		return null;
	}

	/** May a variable whose value is described as $current take a value of $kind? */
	private function variable_kind_may_change( array $current, string $kind, string $name ): bool {
		$from = (string) ( $current['kind'] ?? '' );

		if ( 'alias' === $from || $this->is_alias_name( $name, $current ) ) {
			return in_array( $kind, [ 'alias', 'size' ], true );
		}

		if ( 'size' === $from ) {
			return 'size' === $kind && in_array( (string) ( $current['mode'] ?? '' ), [ 'fluid', 'fixed', 'expression' ], true );
		}

		return in_array( $from, [ 'color', 'font', 'number' ], true ) && $from === $kind;
	}

	/** Shipped aliases, and any variable whose value points at another one. */
	private function is_alias_name( string $name, array $model ): bool {
		return isset( Alias_Resolver::GENERATED_DEFAULTS[ $name ] ) || 'alias' === ( $model['kind'] ?? '' );
	}

	/**
	 * The variables an alias may point at: scale tokens (never another alias, so there are no
	 * chains or loops) in the alias's family.
	 *
	 * @return string[]
	 */
	private function alias_targets( string $name, array $items ): array {
		$category = [];
		$values   = [];

		foreach ( $items as $item ) {
			$item_name = (string) ( $item['name'] ?? '' );
			$value     = (string) ( $item['value'] ?? '' );

			$values[ $item_name ]   = $value;
			$category[ $item_name ] = $this->get_variable_part_key( (string) ( $item['type'] ?? '' ), $value, $item_name );
		}

		$shipped = $this->shipped_variable_values();
		$default = (string) ( Alias_Resolver::GENERATED_DEFAULTS[ $name ] ?? ( $values[ $name ] ?? ( $shipped[ $name ] ?? '' ) ) );
		$anchor  = (array) Design_Token_Value::describe( $default );
		$target  = 'alias' === ( $anchor['kind'] ?? '' ) ? (string) $anchor['target'] : '';
		// The family of the token it points at by default, from the source, or from what V4 Studio ships when that token is missing too.
		$family  = isset( $category[ $target ] ) ? $category[ $target ] : ( isset( $shipped[ $target ] ) ? $this->get_variable_part_key( 'size', $shipped[ $target ], $target ) : 'spacing' );
		$allowed = self::$alias_families[ $family ] ?? [ $family ];
		$targets = [];

		foreach ( $category as $item_name => $item_category ) {
			if ( $item_name === $name || ! in_array( $item_category, $allowed, true ) ) {
				continue;
			}

			if ( 'alias' === Design_Token_Value::describe( $values[ $item_name ] )['kind'] || isset( Alias_Resolver::GENERATED_DEFAULTS[ $item_name ] ) ) {
				continue;
			}

			// An alias points at one of V4 Studio's tokens, the same list the Tokens screen shows.
			if ( ! isset( $this->shipped_variable_values()[ $item_name ] ) ) {
				continue;
			}

			$targets[] = $item_name;
		}

		return $targets;
	}

	/** @return array<string,string> shipped variable name => shipped value */
	private function shipped_variable_values(): array {
		static $values = null;

		if ( null === $values ) {
			$values = [];

			foreach ( (array) ( $this->parser->parse_variables( $this->bundled_default_css( 'variables' ) )['items'] ?? [] ) as $item ) {
				$values[ (string) ( $item['name'] ?? '' ) ] = (string) ( $item['value'] ?? '' );
			}
		}

		return $values;
	}

	/** Remove one declaration from the stored text, leaving everything else as it is. */
	private function remove_variable_declaration( string $css, string $name ): ?string {
		$pattern = '/^[ \t]*' . preg_quote( $name, '/' ) . '\s*:[^;}]*;?[ \t]*\r?\n?/m';
		$next    = preg_replace( $pattern, '', $css, 1, $count );

		return is_string( $next ) && 1 === $count ? $next : null;
	}

	/**
	 * Elementor's values for the tokens V4 Studio ships, as models, by name: what a missing token is
	 * offered back with (variable_form_rows()). A value Design_Token_Value cannot read is left out, and so
	 * is a variable the site chose not to bring back (sync_ignore). Nothing when Elementor cannot be read.
	 *
	 * @return array<string,array>
	 */
	private function elementor_shipped_models(): array {
		$shipped = $this->shipped_variable_values();
		$models  = [];

		foreach ( $this->elementor_shipped_values() as $name => $value ) {
			$model = Design_Token_Value::describe( $value );

			if ( null !== $model && isset( $shipped[ $name ] ) ) {
				$models[ $name ] = $model;
			}
		}

		return $models;
	}

	/** @return array<string,string> the raw values Elementor holds for shipped tokens, by name */
	private function elementor_shipped_values(): array {
		$settings = Plugin::get_settings();
		$ignored  = is_array( $settings['sync_ignore']['variables'] ?? null ) ? $settings['sync_ignore']['variables'] : [];
		$shipped  = $this->shipped_variable_values();
		$values   = [];

		try {
			$css = (string) $this->service->export_variables_css( $ignored );
		} catch ( \Throwable $e ) {
			return [];
		}

		foreach ( (array) ( $this->parser->parse_variables( $css )['items'] ?? [] ) as $item ) {
			$name = (string) ( $item['name'] ?? '' );

			if ( isset( $shipped[ $name ] ) ) {
				$values[ $name ] = (string) ( $item['value'] ?? '' );
			}
		}

		return $values;
	}

	/**
	 * Takes over the shipped tokens a save adds back that Elementor still holds (Add from
	 * Elementor did this on request). Added as new variables they would collide with Elementor's own and be
	 * dropped, so each is adopted the way that button did:
	 * - a claim journal an interrupted run left is settled first;
	 * - Variable_Ingest_Authority decides which of them V4 Studio may own (prepare_variable_ingest());
	 * - those go into the source with the checked value the row asked for, through a fresh journal written
	 *   before the source, so an interrupted run can be finished, and V4 Studio claims them.
	 * A token that may not be owned is left to the ordinary add, which reports the collision. The caller
	 * then writes the adopted values to Elementor, as changes to tokens V4 Studio now owns, and re-earns
	 * the retirement stamp only if every appended token was claimed (`converged`): one in the source that
	 * V4 Studio cannot manage yet still renders, so a stamp then would say more than is true.
	 *
	 * @param string $css     The stored source before the save.
	 * @param array  $applied apply_variable_form_rows() on that source.
	 * @return array{css:string,adopted:string[],failed:array<int,array<string,string>>,converged:bool}
	 */
	private function adopt_held_shipped_variables( string $css, array $applied ): array {
		$held  = $this->elementor_shipped_values();
		$asked = [];

		foreach ( (array) ( $this->parser->parse_variables( $applied['css'] )['items'] ?? [] ) as $item ) {
			$asked[ (string) ( $item['name'] ?? '' ) ] = (string) ( $item['value'] ?? '' );
		}

		$lines = [];

		foreach ( (array) ( $applied['added'] ?? [] ) as $name ) {
			if ( isset( $held[ $name ], $asked[ $name ] ) ) {
				$lines[] = '  ' . $name . ': ' . $asked[ $name ] . ';';
			}
		}

		if ( empty( $lines ) ) {
			return [ 'css' => $css, 'adopted' => [], 'failed' => [], 'converged' => true ];
		}

		$settled  = Variable_Ingest_Authority::recover( $css, $this->service->get_raw_variable_identity(), Variable_Ownership_Ledger::load(), true );
		$failed   = $this->stage_ingest_failures( $settled['failed'], 'unowned' );
		$prepared = $this->prepare_variable_ingest( $css, ":root {\n" . implode( "\n", $lines ) . "\n}" );
		$failed   = array_merge( $failed, $this->stage_ingest_failures( $prepared['failed'], 'excluded' ) );
		$merge    = $this->merge_synced_css_additively( $css, $prepared['incoming'] );

		if ( 0 === $merge['added'] ) {
			return [ 'css' => $css, 'adopted' => [], 'failed' => $failed, 'converged' => true ];
		}

		$outcome = $this->claim_adopted_variables( $css, $merge['css'], $merge['added_labels'], $prepared['candidates'] );
		$adopted = [];

		foreach ( $merge['added_labels'] as $label ) {
			$adopted[] = '--' . ltrim( (string) $label, '-' );
		}

		return [
			'css'       => (string) ( Plugin::get_settings()['variables_css'] ?? $merge['css'] ),
			'adopted'   => $adopted,
			'failed'    => array_merge( $failed, $this->stage_ingest_failures( $outcome['failed'], 'unowned' ) ),
			'converged' => empty( $outcome['failed'] ),
		];
	}

	/**
	 * Saves the adopted source, then owns exactly what it appended (in this
	 * sequence): the journal is written before the source, so an interrupted run leaves a record of what was
	 * authorised; the source before the ledger, so there is never a claim for a label the source does not
	 * declare. The claim goes through the routine a later recovery would use.
	 *
	 * @param array<int,string> $added_labels labels the merge appended.
	 * @param array<int,array{label:string,id:string,value:string}> $candidates the candidates that may be owned.
	 * @return array{claimed:string[],failed:array<int,array{label:string,reason:string}>,status:string}
	 */
	private function claim_adopted_variables( string $authored_css, string $css, array $added_labels, array $candidates ): array {
		$appended = [];

		foreach ( $added_labels as $label ) {
			$appended[ Variable_Ownership_Ledger::normalize_label( (string) $label ) ] = true;
		}

		$claimable = array_values(
			array_filter(
				$candidates,
				static function ( array $candidate ) use ( $appended ): bool {
					return isset( $appended[ $candidate['label'] ] );
				}
			)
		);
		$parsed  = $this->parser->parse_variables( $css );
		$journal = Variable_Ingest_Claim_Journal::prepare( $authored_css, $css, $claimable );

		if ( null === $journal ) {
			$this->save_css( 'variables', $css, $parsed );

			return [ 'claimed' => [], 'failed' => [], 'status' => 'none' ];
		}

		$journal->save();

		// Unstamped: ownership is not durable yet, so this must not look converged.
		$this->save_css_without_stamping( 'variables', $css, $parsed );

		return Variable_Ingest_Authority::recover(
			(string) ( Plugin::get_settings()['variables_css'] ?? '' ),
			$this->service->get_raw_variable_identity(),
			Variable_Ownership_Ledger::load()
		);
	}

	/**
	 * Write the changed variables to Elementor and save once.
	 *
	 * @return array<string,mixed>
	 */
	private function write_variable_form_changes( string $original, array $applied, bool $stamp = true ): array {
		$css    = $applied['css'];
		$parsed = $this->parser->parse_variables( $css );
		$items  = (array) ( $parsed['items'] ?? [] );
		$names  = array_flip( $applied['changed'] );
		$write  = [];

		foreach ( $items as $item ) {
			$name = (string) ( $item['name'] ?? '' );
			$type = (string) ( $item['type'] ?? '' );

			if ( ! in_array( $type, [ 'color', 'font', 'size' ], true ) ) {
				continue;
			}

			if ( isset( $names[ $name ] ) ) {
				$write[ $name ] = $item;
			}
		}

		/*
		 * Only the changed tokens are written. A font deleted on the screen is removed from Elementor with
		 * deletion authority for exactly its own label, inside the font group; the other fonts go with it
		 * as the set it is checked against (they are rewritten unchanged). The service removes only labels
		 * V4 Studio's ledger says it owns, and none at all if the import did not complete cleanly.
		 */
		$deleted = array_values( (array) ( $applied['deleted'] ?? [] ) );
		$scope   = Variable_Mutation_Scope::none();

		if ( ! empty( $deleted ) ) {
			foreach ( $items as $item ) {
				$name = (string) ( $item['name'] ?? '' );

				if ( 'font' === (string) ( $item['type'] ?? '' ) ) {
					$write[ $name ] = $item;
				}
			}

			$scope = Variable_Mutation_Scope::scoped_authoritative( 'font', array_map( [ Variable_Ownership_Ledger::class, 'normalize_label' ], $deleted ) );
		}

		$import = empty( $write ) ? null : $this->import_parsed_items( 'variables', array_values( $write ), $scope );

		/*
		 * A new name Elementor refused on ownership is reported and not kept: one it holds under another owner
		 * (collision), or one V4 Studio's record points at a different Elementor variable (ledger-mismatch). Kept, the
		 * source would declare a token Elementor does not hold, and Verify would stay at "Needs a look".
		 */
		foreach ( (array) ( $import['failed'] ?? [] ) as $failure ) {
			$label = '--' . ltrim( (string) ( $failure['item']['label'] ?? '' ), '-' );

			if ( in_array( $failure['ownership'] ?? '', [ 'collision', 'ledger-mismatch' ], true ) && in_array( $label, $applied['added'], true ) ) {
				$css = (string) ( $this->remove_variable_declaration( $css, $label ) ?? $css );
			}
		}

		$parsed = $this->parser->parse_variables( $css );
		$this->save_css( 'variables', $css, $parsed, $import, $stamp );

		$stored = (string) ( Plugin::get_settings()['variables_css'] ?? $css );

		return [
			'rows'     => $this->variable_form_rows( $stored ),
			'revision' => $this->variables_revision( $stored ),
			'import'   => $import,
			'changed'  => $applied['changed'],
			'deleted'  => $deleted,
		];
	}
}
