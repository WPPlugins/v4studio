<?php
/**
 * Elementor Dynamic Tag classes for company/brand data.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO\Dynamic_Tags;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Every class below extends an Elementor base class at file scope, so this file is only
 * safe to include once Elementor's Dynamic Tags API is loaded. Elementor_Dynamic_Tags
 * requires it lazily from register_tags(), behind that same check.
 *
 * The guard is here as well because the elementor/ directory can be included wholesale
 * with glob(). Without it,
 * merely loading the directory fatals on any tree where Elementor is absent -- a failure
 * with nothing to do with the code under test. Returning early leaves the tags undefined,
 * which is exactly what the caller's is_available() check already expects.
 */
if ( ! class_exists( '\Elementor\Core\DynamicTags\Data_Tag' ) || ! class_exists( '\Elementor\Core\DynamicTags\Tag' ) ) {
	return;
}

abstract class Base_Company_Brand_Tag extends \Elementor\Core\DynamicTags\Data_Tag {
	protected const FIELD = '';
	/** The tag's name when its Brand Data field has no label of its own, translated. */
	protected static function default_title(): string {
		return '';
	}
	protected const VALUE_TYPE = 'text';

	public function get_name() {
		return 'v4studio-' . static::FIELD;
	}

	public function get_title() {
		return \V4STUDIO\Elementor_Dynamic_Tags::get_label( static::FIELD, static::default_title() );
	}

	public function get_group() {
		return \V4STUDIO\Elementor_Dynamic_Tags::GROUP;
	}

	public function get_categories() {
		$module = '\Elementor\Modules\DynamicTags\Module';

		if ( 'image' === static::VALUE_TYPE ) {
			return [ $module::IMAGE_CATEGORY, $module::MEDIA_CATEGORY ];
		}

		if ( 'url' === static::VALUE_TYPE ) {
			return [ $module::URL_CATEGORY, $module::TEXT_CATEGORY ];
		}

		return [ $module::TEXT_CATEGORY ];
	}

	protected function get_value( array $options = [] ) {
		unset( $options );

		$value = \V4STUDIO\Elementor_Dynamic_Tags::get_value( static::FIELD );

		if ( 'image' === static::VALUE_TYPE ) {
			$attachment_id = absint( $value );
			$url = $attachment_id ? wp_get_attachment_url( $attachment_id ) : '';

			return [
				'id'  => $attachment_id,
				'url' => $url ? sanitize_url( $url ) : '',
			];
		}

		/*
		 * A link is returned sanitised (sanitize_url()) but not HTML-encoded: Elementor escapes it where it prints
		 * it (esc_url() in classic widgets, an HTML escape in V4 ones). esc_url() here would encode & twice in a V4
		 * link and cut its query string.
		 */
		if ( 'url' === static::VALUE_TYPE ) {
			$value = trim( (string) $value );

			if ( 'whatsapp' === static::FIELD && preg_match( '/^\+?[0-9\s().-]+$/', $value ) ) {
				return sanitize_url( 'https://wa.me/' . preg_replace( '/\D+/', '', $value ) );
			}

			return sanitize_url( $value );
		}

		return wp_strip_all_tags( (string) $value );
	}
}

/** Text formatting stays separate from URL and image values. */
abstract class Text_Tag extends Base_Company_Brand_Tag {
	/** The Advanced section's label and its Before, After and Fallback controls' labels, keyed by control name. */
	protected static function advanced_labels(): array {
		return [
			'advanced' => __( 'Advanced', 'v4studio' ),
			'before'   => __( 'Before', 'v4studio' ),
			'after'    => __( 'After', 'v4studio' ),
			'fallback' => __( 'Fallback', 'v4studio' ),
		];
	}

	protected function register_advanced_section() {
		$labels = static::advanced_labels();
		$this->start_controls_section( 'advanced', [ 'label' => esc_html( $labels['advanced'] ) ] );
		foreach ( [ 'before', 'after', 'fallback' ] as $name ) {
			$this->add_control( $name, [
				'label' => $labels[ $name ],
				'type' => \Elementor\Controls_Manager::TEXT,
				'default' => '',
				'ai' => [ 'active' => false ],
			] );
		}
		$this->end_controls_section();
	}

	/**
	 * Puts back the labels Elementor strips from controls on requests it treats as front end (not admin, not
	 * the editor preview, not REST: WP-CLI, cron, a page view). Elementor's V4 tag converter needs every
	 * control's label, and without them it leaves the tag out, so a V4 Paragraph or Heading holding Brand
	 * Data text fails to save there with "paragraph: invalid_value" (fix list item 11). Only missing labels
	 * are filled, so the editor's config is unchanged.
	 */
	public function get_editor_config() {
		$config = parent::get_editor_config();

		if ( ! isset( $config['controls'] ) || ! is_array( $config['controls'] ) ) {
			return $config;
		}

		foreach ( static::advanced_labels() as $name => $label ) {
			if ( isset( $config['controls'][ $name ] ) && is_array( $config['controls'][ $name ] ) && ! isset( $config['controls'][ $name ]['label'] ) ) {
				$config['controls'][ $name ]['label'] = 'advanced' === $name ? esc_html( $label ) : $label;
			}
		}

		return $config;
	}

	/**
	 * Plain text for Before, After and Fallback: markup and script/style bodies are removed and
	 * every space the author typed is kept, including spaces inside a formatting tag
	 * (`<b>Hello </b>`) and beside an empty one.
	 *
	 * wp_strip_all_tags() trims its result, which would join "Hello " to the value that follows.
	 * Wrapping the text in a marker that is not whitespace keeps its edges away from that trim.
	 * The closing marker is preceded by a terminator (`>`, or a quote and `>` when a quoted
	 * attribute was left open) so a tag left open at the end is closed there and cannot swallow
	 * it. The marker is chosen so it cannot occur in the text itself.
	 *
	 */
	private static function plain_text( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		if ( '' === trim( $value ) ) {
			return $value;
		}
		$mark = "\x1F";
		while ( false !== strpos( $value, $mark ) ) {
			$mark .= "\x1F";
		}
		$length = strlen( $mark );
		foreach ( [ '>', '">', "'>" ] as $end ) {
			$text = wp_strip_all_tags( $mark . $value . $mark . $end . $mark );
			if ( 0 !== strpos( $text, $mark ) ) {
				continue;
			}
			// No tag was open: the terminator stayed as text between the two closing markers.
			if ( substr( $text, -( 2 * $length + strlen( $end ) ) ) === $mark . $end . $mark ) {
				return substr( $text, $length, -( 2 * $length + strlen( $end ) ) );
			}
			// A tag was open and the terminator closed it.
			if ( substr( $text, -$length ) === $mark ) {
				return substr( $text, $length, -$length );
			}
		}
		// Malformed nesting swallowed the marker: keep the text, with the edges it had.
		$leading = substr( $value, 0, strlen( $value ) - strlen( ltrim( $value ) ) );
		$trailing = substr( $value, strlen( rtrim( $value ) ) );
		return $leading . wp_strip_all_tags( $value ) . $trailing;
	}

	protected function get_value( array $options = [] ) {
		$value = parent::get_value( $options );
		$settings = $this->get_settings();
		if ( '' === $value ) {
			return self::plain_text( $settings['fallback'] ?? '' );
		}
		/*
		 * Before and After are plain text. Shortcodes are not run: anyone who can edit the page sets these, and running
		 * them here would bypass a site's own shortcode restrictions for those users.
		 */
		return self::plain_text( $settings['before'] ?? '' ) . $value . self::plain_text( $settings['after'] ?? '' );
	}
}

abstract class URL_Tag extends Base_Company_Brand_Tag {
	protected const VALUE_TYPE = 'url';
}

abstract class Image_Tag extends Base_Company_Brand_Tag {
	protected const VALUE_TYPE = 'image';
}

class Company_Brand_Name_Tag extends Text_Tag {
	protected const FIELD = 'company_name';
	protected static function default_title(): string {
		return __( 'Company Brand Name', 'v4studio' );
	}
}

class Logo_Dark_Tag extends Image_Tag {
	protected const FIELD = 'logo_dark';
	protected static function default_title(): string {
		return __( 'Logo Dark', 'v4studio' );
	}
}

class Logo_Light_Tag extends Image_Tag {
	protected const FIELD = 'logo_light';
	protected static function default_title(): string {
		return __( 'Logo Light', 'v4studio' );
	}
}

class Phone_Tag extends Text_Tag {
	protected const FIELD = 'phone';
	protected static function default_title(): string {
		return __( 'Phone', 'v4studio' );
	}
}

class Mobile_Number_Tag extends Text_Tag {
	protected const FIELD = 'mobile';
	protected static function default_title(): string {
		return __( 'Mobile Number', 'v4studio' );
	}
}

class Email_Tag extends Text_Tag {
	protected const FIELD = 'email';
	protected static function default_title(): string {
		return __( 'Email', 'v4studio' );
	}
}

class Fax_Tag extends Text_Tag {
	protected const FIELD = 'fax';
	protected static function default_title(): string {
		return __( 'Fax', 'v4studio' );
	}
}

class Address_Tag extends Text_Tag {
	protected const FIELD = 'address';
	protected static function default_title(): string {
		return __( 'Address', 'v4studio' );
	}
}

class Facebook_URL_Tag extends URL_Tag {
	protected const FIELD = 'facebook';
	protected static function default_title(): string {
		return __( 'Facebook', 'v4studio' );
	}
}

class Instagram_URL_Tag extends URL_Tag {
	protected const FIELD = 'instagram';
	protected static function default_title(): string {
		return __( 'Instagram', 'v4studio' );
	}
}

class Twitter_X_URL_Tag extends URL_Tag {
	protected const FIELD = 'twitter_x';
	protected static function default_title(): string {
		return __( 'Twitter (X)', 'v4studio' );
	}
}

class LinkedIn_URL_Tag extends URL_Tag {
	protected const FIELD = 'linkedin';
	protected static function default_title(): string {
		return __( 'LinkedIn', 'v4studio' );
	}
}

class Pinterest_URL_Tag extends URL_Tag {
	protected const FIELD = 'pinterest';
	protected static function default_title(): string {
		return __( 'Pinterest', 'v4studio' );
	}
}

class YouTube_URL_Tag extends URL_Tag {
	protected const FIELD = 'youtube';
	protected static function default_title(): string {
		return __( 'YouTube', 'v4studio' );
	}
}

class TikTok_URL_Tag extends URL_Tag {
	protected const FIELD = 'tiktok';
	protected static function default_title(): string {
		return __( 'TikTok', 'v4studio' );
	}
}

class WhatsApp_URL_Tag extends URL_Tag {
	protected const FIELD = 'whatsapp';
	protected static function default_title(): string {
		return __( 'WhatsApp', 'v4studio' );
	}
}

class Other_Website_URL_Tag extends URL_Tag {
	protected const FIELD = 'other_website';
	protected static function default_title(): string {
		return __( 'Other Website', 'v4studio' );
	}
}
