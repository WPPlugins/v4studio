<?php
/**
 * The bundled Atomic Brand sample logos, and the attachments Brand Data points at.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The bundled Atomic Brand sample logos, and the attachments Brand Data points at.
 *
 * WHY ATTACHMENTS AND NOT URLS
 *
 * Brand Data's logo fields are attachment IDs, not URLs: the sanitiser stores `absint()`, the
 * dynamic tags resolve `wp_get_attachment_url( $id )`, and the admin panel hands the ID to the
 * WordPress media picker. Seeding a URL would mean changing that schema, which would ripple
 * through the picker, the tags, import/export and Elementor's image prop -- a much larger change
 * than the defaults are worth. So the bundled artwork is copied into the media library once and
 * the seed stores the resulting IDs.
 *
 * IDEMPOTENCE, BY LOOKUP AND NOT BY MEMORY
 *
 * Every attachment created here carries meta `_v4studio_placeholder_logo` = `logo_dark` | `logo_light`.
 * Before creating anything this class LOOKS for that marker, so a second initialization -- or a
 * site whose settings were cleared, or a reset -- reuses the attachment that
 * exists instead of making another. The marker lives on the attachment rather than in settings
 * precisely so that losing the settings cannot orphan the file and cause a duplicate.
 *
 * A marked attachment whose file has since been deleted is not reused: a dangling ID renders a
 * broken image, which is worse than making a new one.
 *
 * ARTWORK REVISIONS, AND WHY EXISTING SITES ARE NOT MIGRATED
 *
 * The defaults were PNG files until the SVG artwork replaced them. A site seeded with the PNG attachments
 * keeps them: they are marked, their files exist, and Brand Data points at them, and nothing in this class
 * rewrites a stored choice. What changes is what an EXPLICIT default is: a fresh install, a Brand Data
 * reset, and an import step that says "bundled" all ask ensure_attachments(), which looks for an attachment
 * of the CURRENT revision (the second meta below) and creates one when there is none. A legacy attachment
 * carries the marker but no revision, so it is never mistaken for the current artwork, never modified and
 * never deleted.
 *
 * An attachment that has since been deleted is not repaired: the marker lived on it, so afterwards there is
 * no way to tell "a default that went missing" from "a custom image that went missing", and rewriting a
 * stored choice on a guess is worse than rendering nothing. The dynamic tags and the admin previews
 * all treat a missing attachment as "no logo".
 *
 * WHY AN SVG ATTACHMENT NEEDS NO UPLOAD SETTING
 *
 * wp_insert_attachment() registers a file that is already in uploads; it is not an upload, so it does not
 * pass through the upload_mimes filter. Nothing here enables SVG uploads for anyone, changes a filter or an
 * Elementor setting, or reads a path from a request: the two files are named in FILES below, shipped inside
 * the plugin, and covered by a test that pins their content.
 *
 * Resolves the bundled Atomic Brand sample SVGs.
 * The admin header keeps its separate V4 Studio artwork.
 */
class Brand_Data_Logos {

	/** Marks an attachment as one of the bundled brand logos. */
	public const MARKER_META_KEY = '_v4studio_placeholder_logo';

	/**
	 * Which artwork an attachment holds. Written on attachments created from the SVG files; the earlier PNG
	 * attachments have the marker above and no revision, so they are recognised as defaults but are not
	 * the current artwork.
	 */
	public const REVISION_META_KEY = '_v4studio_placeholder_logo_rev';

	/** The current artwork revision. Bump it only when the bundled artwork is replaced again. */
	public const REVISION = 'atomic-svg-1';

	/**
	 * The media library's alternative text for the seeded defaults. Elementor takes an attachment image's
	 * alt text from the media library and ignores the one in the element, so this is where the name lives.
	 * Only attachments created here get it; an attachment the user chose keeps whatever alt text it has.
	 */
	private const ALT_TEXT = 'Atomic Brand';

	/**
	 * The intrinsic size recorded for both files: the artwork's viewBox (461.2 x 80), floored as WordPress
	 * itself does. getimagesize() cannot read an SVG, so the size is a constant rather than a measurement;
	 * the test that pins the files also pins that this matches their viewBox.
	 */
	private const WIDTH  = 461;
	private const HEIGHT = 80;

	/**
	 * Brand Data field => bundled file, relative to the plugin's assets directory.
	 *
	 * Private: callers ask for a path or a URL through the two accessors below. Publishing the
	 * map would make the filenames public contract for no one's benefit.
	 */
	private const FILES = [
		'logo_dark'  => 'atomic-brand-dark.svg',
		'logo_light' => 'atomic-brand-light.svg',
	];

	/** Title given to each created attachment. */
	private const TITLES = [
		'logo_dark'  => 'Atomic Brand logo (dark)',
		'logo_light' => 'Atomic Brand logo (light)',
	];

	/**
	 * Absolute path of a bundled logo file.
	 */
	public static function source_path( string $field ): string {
		if ( ! isset( self::FILES[ $field ] ) || ! defined( 'V4STUDIO_DIR' ) ) {
			return '';
		}

		return V4STUDIO_DIR . 'assets/' . self::FILES[ $field ];
	}

	/**
	 * The attachment ID for each bundled logo, creating it only if there is not one already.
	 *
	 * Returns whatever it could resolve. A field that cannot be created is simply absent, and the
	 * caller leaves that logo empty rather than storing a fabricated ID.
	 *
	 * @return array<string,int>
	 */
	public static function ensure_attachments(): array {
		$ids = [];

		foreach ( array_keys( self::FILES ) as $field ) {
			$existing = self::find_marked_attachment( $field );

			if ( $existing > 0 ) {
				$ids[ $field ] = $existing;
				continue;
			}

			$created = self::create_attachment( $field );

			if ( $created > 0 ) {
				$ids[ $field ] = $created;
			}
		}

		return $ids;
	}

	/**
	 * An existing attachment of the CURRENT artwork revision whose file is still on disk, or 0.
	 *
	 * A legacy default (marker, no revision) is deliberately not returned: this is the lookup behind every
	 * explicit "use the default" path, and those paths are meant to reach the current artwork.
	 */
	public static function find_marked_attachment( string $field ): int {
		if ( ! isset( self::FILES[ $field ] ) ) {
			return 0;
		}

		/*
		 * No 'suppress_filters': get_posts() already defaults it to true, so naming it changed
		 * nothing except tripping Plugin Check. The meta query is bounded -- five rows at most, one
		 * post type, two exact key/value pairs on indexed meta_keys -- and it is the lookup the
		 * whole idempotence guarantee rests on, so it stays, with the reason on the record.
		 */
		$found = get_posts(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 5,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded: <= 5 rows, two exact key/value pairs on indexed meta_keys.
				'meta_query'     => [
					'relation' => 'AND',
					[
						'key'   => self::MARKER_META_KEY,
						'value' => $field,
					],
					[
						'key'   => self::REVISION_META_KEY,
						'value' => self::REVISION,
					],
				],
			]
		);

		foreach ( (array) $found as $id ) {
			$id = (int) $id;

			if ( self::REVISION !== (string) get_post_meta( $id, self::REVISION_META_KEY, true ) ) {
				continue;
			}

			$path = get_attached_file( $id );

			// A marked attachment whose file is gone would render a broken image, so it is not
			// reused -- the caller makes a fresh one instead.
			if ( $id > 0 && is_string( $path ) && '' !== $path && file_exists( $path ) ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * Copy one bundled logo into the uploads directory and register it as an attachment.
	 *
	 * The file is COPIED rather than referenced in place: an attachment pointing into a plugin
	 * directory breaks the moment the plugin updates or is removed, and WordPress' own media
	 * handling assumes uploads.
	 */
	private static function create_attachment( string $field ): int {
		$source = self::source_path( $field );

		if ( '' === $source || ! file_exists( $source ) || ! function_exists( 'wp_upload_dir' ) ) {
			return 0;
		}

		$uploads = wp_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['path'] ) ) {
			return 0;
		}

		$filename = wp_unique_filename( $uploads['path'], basename( $source ) );
		$target = trailingslashit( $uploads['path'] ) . $filename;

		if ( ! is_readable( $source ) || ! wp_is_writable( $uploads['path'] ) || ! copy( $source, $target ) ) {
			return 0;
		}

		$attachment_id = wp_insert_attachment(
			[
				'post_mime_type' => 'image/svg+xml',
				'post_title'     => self::TITLES[ $field ] ?? $field,
				'post_content'   => '',
				'post_status'    => 'inherit',
			],
			$target
		);

		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			// WordPress' own delete, which also runs the wp_delete_file filter.
			wp_delete_file( $target );
			return 0;
		}

		$attachment_id = (int) $attachment_id;

		/*
		 * The marker is written BEFORE anything else can fail, because it is what makes a repeat
		 * run find this attachment instead of creating a second one.
		 */
		update_post_meta( $attachment_id, self::MARKER_META_KEY, $field );
		update_post_meta( $attachment_id, self::REVISION_META_KEY, self::REVISION );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', self::ALT_TEXT );

		/*
		 * An SVG has no intermediate sizes to generate, and wp_generate_attachment_metadata() would try to
		 * read it as a raster image, so the metadata is written directly: the file path, and the size
		 * constants above, which is what lets the media library and Elementor treat it as an image of known
		 * proportions.
		 */
		wp_update_attachment_metadata(
			$attachment_id,
			[
				'file'   => ltrim( str_replace( (string) $uploads['basedir'], '', $target ), '/\\' ),
				'width'  => self::WIDTH,
				'height' => self::HEIGHT,
			]
		);

		return $attachment_id;
	}
}
