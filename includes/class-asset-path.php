<?php
/**
 * The plugin's asset files: the path to serve, and a cache-busting version taken from that same file.
 * The plugin serves its readable files.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Asset_Path {

	/**
	 * The plugin's own assets: the readable file is the one served.
	 *
	 * @param string $relative_path Readable asset path, relative to the plugin directory.
	 * @return string The path to serve, relative, in the same form it was given.
	 */
	public static function shipped( string $relative_path ): string {
		return $relative_path;
	}

	/**
	 * Cache-busting version for a path ALREADY resolved by shipped(), so the two describe the
	 * same file. A missing file yields the bare plugin version with no filemtime suffix, so the
	 * query string stays stable rather than cache-busting on every request.
	 *
	 * @param string $resolved_path Path returned by shipped().
	 */
	public static function version( string $resolved_path ): string {
		$path = V4STUDIO_DIR . ltrim( $resolved_path, '/' );

		if ( file_exists( $path ) ) {
			return V4STUDIO_VERSION . '-' . (string) filemtime( $path );
		}

		return V4STUDIO_VERSION;
	}

	/**
	 * Resolved URL and version together, since deriving them separately is how they drift.
	 *
	 * @param string $relative_path Readable asset path, relative to the plugin directory.
	 * @return array{url:string,version:string,path:string}
	 */
	public static function shipped_asset( string $relative_path ): array {
		$resolved = self::shipped( $relative_path );

		return [
			'path'    => $resolved,
			'url'     => V4STUDIO_URL . ltrim( $resolved, '/' ),
			'version' => self::version( $resolved ),
		];
	}
}
