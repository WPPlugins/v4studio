<?php
/**
 * Save revisions: a page saves over the stored state it loaded, or not at all.
 *
 * A scope names a piece of stored state and the scripts that edit it. Its revision is derived from content, so
 * nothing new is stored: a hash of the scope name, the stored state and the build of each editing script (the
 * file's md5, or the plugin version when the file cannot be read; the md5 tells two builds of one version apart). The page is given the revision when it loads, sends it with each save,
 * and adopts the new one from each answer. A save carrying any other revision -- another tab saved, an import or
 * a reset ran, the plugin was updated -- is refused with 409 and writes nothing; the page stops saving that scope
 * and asks for a reload.
 *
 * Built-in scopes: `brand_data` (Brand Data's record, edited by assets/brand-data.js), `variables_source` (the
 * stored variables source, edited by assets/tokens.js) and `classes_source` (the stored classes source, which Update
 * changed classes rewrites from assets/class-updates.js).
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Save_Revision {

	/** @var array<string,array{state:callable,scripts:string[]}> */
	private static $scopes = [];

	/**
	 * Name a piece of stored state and the scripts that edit it.
	 *
	 * @param string   $scope   Lowercase letters, digits and underscores.
	 * @param callable $state   Returns the stored state the page edits (anything wp_json_encode() accepts).
	 * @param string[] $scripts Editing scripts, relative to this plugin's folder or absolute.
	 */
	public static function register( string $scope, callable $state, array $scripts ): void {
		if ( ! preg_match( '/^[a-z0-9_]+$/', $scope ) ) {
			return;
		}

		self::$scopes[ $scope ] = [
			'state'   => $state,
			'scripts' => array_values( array_filter( $scripts, 'is_string' ) ),
		];
	}

	public static function registered( string $scope ): bool {
		self::register_built_in();

		return isset( self::$scopes[ $scope ] );
	}

	/** The revision a page must send to save over the scope's current stored state. '' for an unknown scope. */
	public static function current( string $scope ): string {
		self::register_built_in();

		if ( ! isset( self::$scopes[ $scope ] ) ) {
			return '';
		}

		return self::of( $scope, call_user_func( self::$scopes[ $scope ]['state'] ) );
	}

	/** The revision for a given state of the scope, for a caller that has just read or written that state. */
	public static function of( string $scope, $state ): string {
		self::register_built_in();

		$scripts = self::$scopes[ $scope ]['scripts'] ?? [];

		return substr( hash( 'sha256', $scope . '|' . (string) wp_json_encode( $state ) . '|' . self::build( $scripts ) ), 0, 20 );
	}

	/**
	 * The revisions a page loads with, for localizing.
	 *
	 * @param string[] $scopes
	 * @return array<string,string>
	 */
	public static function for_page( array $scopes ): array {
		$out = [];

		foreach ( $scopes as $scope ) {
			if ( self::registered( (string) $scope ) ) {
				$out[ (string) $scope ] = self::current( (string) $scope );
			}
		}

		return $out;
	}

	/** Whether a sent revision is the scope's current one. A missing or malformed revision is not. */
	public static function is_current( string $scope, $sent ): bool {
		return is_string( $sent ) && '' !== $sent && self::registered( $scope ) && hash_equals( self::current( $scope ), $sent );
	}

	/**
	 * Answer 409 and stop, writing nothing, unless the sent revision is current.
	 *
	 * The answer carries `code` (`<scope>_stale`), the message and the current revision, so a page can show the
	 * message and offer a reload.
	 */
	public static function refuse_if_stale( string $scope, $sent, string $message ): void {
		if ( self::is_current( $scope, $sent ) ) {
			return;
		}

		wp_send_json_error(
			[
				'code'      => $scope . '_stale',
				'message'   => $message,
				'revision'  => self::current( $scope ),
				'revisions' => self::for_page( [ $scope ] ),
			],
			409
		);
	}

	/**
	 * The fresh revisions to add to a successful answer, under `revisions`.
	 *
	 * @param string[] $scopes
	 * @return array{revisions:array<string,string>}
	 */
	public static function fresh( array $scopes ): array {
		return [ 'revisions' => self::for_page( $scopes ) ];
	}

	/**
	 * The build part: the md5 of each editing script as served, or the plugin version where a file cannot be read.
	 *
	 * @param string[] $scripts
	 */
	private static function build( array $scripts ): string {
		$parts = [];

		foreach ( $scripts as $script ) {
			// The file the page actually loads: the minified copy where the package serves one.
			$relative = class_exists( Asset_Path::class ) ? Asset_Path::shipped( ltrim( $script, '/' ) ) : ltrim( $script, '/' );
			$path     = 0 === strpos( $script, '/' ) ? $script : ( defined( 'V4STUDIO_DIR' ) ? V4STUDIO_DIR : '' ) . $relative;
			$hash = is_readable( $path ) ? md5_file( $path ) : false;

			$parts[] = false === $hash ? ( defined( 'V4STUDIO_VERSION' ) ? (string) V4STUDIO_VERSION : '' ) : $hash;
		}

		return implode( ',', $parts );
	}

	private static function register_built_in(): void {
		if ( ! isset( self::$scopes['brand_data'] ) ) {
			self::register(
				'brand_data',
				static function () {
					return Plugin::get_settings()[ Brand_Data::SETTINGS_KEY ] ?? [];
				},
				[ 'assets/brand-data.js' ]
			);
		}

		if ( ! isset( self::$scopes['variables_source'] ) ) {
			self::register(
				'variables_source',
				static function () {
					$css = Plugin::get_settings()['variables_css'] ?? '';

					return is_string( $css ) ? $css : '';
				},
				[ 'assets/tokens.js' ]
			);
		}

		if ( ! isset( self::$scopes['classes_source'] ) ) {
			self::register(
				'classes_source',
				static function () {
					$css = Plugin::get_settings()['classes_css'] ?? '';

					return is_string( $css ) ? $css : '';
				},
				[ 'assets/class-updates.js' ]
			);
		}
	}
}
