<?php
/**
 * Elementor Dynamic Tags integration for company/brand data.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Elementor_Dynamic_Tags {
	public const GROUP = 'v4studio-company-brand-details';

	public function register(): void {
		add_action( 'elementor/dynamic_tags/register', [ $this, 'register_tags' ] );
		add_filter( 'elementor/frontend/widget/should_render', [ $this, 'hide_empty_brand_link' ], 10, 2 );
		add_filter( 'elementor/frontend/container/should_render', [ $this, 'hide_empty_brand_link' ], 10, 2 );
	}

	/** The Brand Data fields that are links: an element showing an empty one is not rendered. */
	public const LINK_FIELDS = [ 'facebook', 'instagram', 'twitter_x', 'linkedin', 'pinterest', 'youtube', 'tiktok', 'whatsapp', 'other_website' ];

	/**
	 * An atomic (V4) element whose own settings use a Brand Data link that is empty is not rendered, so a
	 * social icon for a network the site has not filled in disappears instead of linking to nothing. Only the
	 * element's own settings count (a container is not hidden for a child's link), and only atomic elements:
	 * a classic widget can hold several links in one repeater (Social Icons), where hiding it would hide
	 * them all.
	 *
	 * @param bool   $should_render
	 * @param object $element
	 */
	public function hide_empty_brand_link( $should_render, $element ) {
		if ( ! $should_render || ! is_object( $element ) || ! method_exists( $element, 'get_name' ) || ! method_exists( $element, 'get_data' ) ) {
			return $should_render;
		}

		if ( 0 !== strpos( (string) $element->get_name(), 'e-' ) ) {
			return $should_render;
		}

		$settings = wp_json_encode( $element->get_data( 'settings' ) );

		if ( ! is_string( $settings ) || false === strpos( $settings, 'v4studio-' ) ) {
			return $should_render;
		}

		foreach ( self::LINK_FIELDS as $field ) {
			if ( preg_match( '/"v4studio-' . preg_quote( $field, '/' ) . '"/', $settings ) && '' === trim( (string) self::get_value( $field ) ) ) {
				return false;
			}
		}

		return $should_render;
	}

	public function is_available(): bool {
		return self::tags_api_available();
	}

	/**
	 * Whether Elementor's Dynamic Tags API is present.
	 *
	 * All three classes ship in Elementor core (elementor/modules/dynamic-tags and
	 * elementor/core/dynamic-tags), so Brand Data's tags do not require Elementor Pro.
	 *
	 * Static so UI can ask without holding an instance.
	 */
	public static function tags_api_available(): bool {
		return class_exists( '\Elementor\Modules\DynamicTags\Module' )
			&& class_exists( '\Elementor\Core\DynamicTags\Data_Tag' )
			&& class_exists( '\Elementor\Core\DynamicTags\Tag' );
	}

	public function register_tags( $dynamic_tags ): void {
		if ( ! $this->is_available() || ! is_object( $dynamic_tags ) || ! method_exists( $dynamic_tags, 'register' ) ) {
			return;
		}

		$this->define_tag_classes();

		if ( method_exists( $dynamic_tags, 'register_group' ) ) {
			$dynamic_tags->register_group(
				self::GROUP,
				[
					'title' => __( 'Brand Details', 'v4studio' ),
				]
			);
		}

		foreach ( $this->tag_classes() as $class_name ) {
			if ( class_exists( $class_name ) ) {
				$dynamic_tags->register( new $class_name() );
			}
		}

	}

	/**
	 * Read one Brand Data field.
	 *
	 * Delegates to Brand_Data, the single owner of the catalogue and of the read API,
	 * so tags cannot drift from the schema the admin panel writes.
	 */
	public static function get_value( string $field ) {
		$value = Brand_Data::get_value( $field );

		return null === $value ? '' : $value;
	}

	public static function get_label( string $field, string $fallback ): string {
		$label = self::get_value( $field . '_label' );
		$label = trim( wp_strip_all_tags( (string) $label ) );

		return '' !== $label ? $label : $fallback;
	}

	private function tag_classes(): array {
		return [
			'\V4STUDIO\Dynamic_Tags\Company_Brand_Name_Tag',
			'\V4STUDIO\Dynamic_Tags\Logo_Dark_Tag',
			'\V4STUDIO\Dynamic_Tags\Logo_Light_Tag',
			'\V4STUDIO\Dynamic_Tags\Phone_Tag',
			'\V4STUDIO\Dynamic_Tags\Mobile_Number_Tag',
			'\V4STUDIO\Dynamic_Tags\Email_Tag',
			'\V4STUDIO\Dynamic_Tags\Fax_Tag',
			'\V4STUDIO\Dynamic_Tags\Address_Tag',
			'\V4STUDIO\Dynamic_Tags\Facebook_URL_Tag',
			'\V4STUDIO\Dynamic_Tags\Instagram_URL_Tag',
			'\V4STUDIO\Dynamic_Tags\Twitter_X_URL_Tag',
			'\V4STUDIO\Dynamic_Tags\LinkedIn_URL_Tag',
			'\V4STUDIO\Dynamic_Tags\Pinterest_URL_Tag',
			'\V4STUDIO\Dynamic_Tags\YouTube_URL_Tag',
			'\V4STUDIO\Dynamic_Tags\TikTok_URL_Tag',
			'\V4STUDIO\Dynamic_Tags\WhatsApp_URL_Tag',
			'\V4STUDIO\Dynamic_Tags\Other_Website_URL_Tag',
		];
	}

	private function define_tag_classes(): void {
		if ( class_exists( '\V4STUDIO\Dynamic_Tags\Company_Brand_Name_Tag' ) ) {
			return;
		}

		require_once V4STUDIO_DIR . 'includes/elementor/class-elementor-dynamic-tag-types.php';
	}
}
