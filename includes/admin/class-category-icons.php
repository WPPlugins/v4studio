<?php
/**
 * V4 Studio's category icons, held once.
 *
 * The Design Tokens side nav shows one beside each section's label. (The edit and trash icons are the Admin_Icons
 * trait's; these are a class so a screen that is not an Admin_Page, such as Tokens_Screen, can use them.) Each is
 * 24 x 24, drawn in currentColor only, and hidden from screen readers (the label beside it names the section).
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Category_Icons {

	/** Each Design Tokens section's icon, by section key, in nav order. */
	public const TOKENS_NAV = [
		'palette' => '<svg class="v4studio-inline-icon" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" ><g transform="translate(0 1.5)"><path d="M12 3s5 5.4 5 10a5 5 0 0 1-10 0c0-4.6 5-10 5-10Z"/><path d="M9.5 14.5a2.8 2.8 0 0 0 2.5 1.5"/></g></svg>',
		'type'    => '<svg class="v4studio-inline-icon" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" ><path d="M5 5h14M12 5v14M8 19h8"/></svg>',
		'fonts'   => '<svg class="v4studio-inline-icon" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"><path d="M3.5 18.5L8 6L12.5 18.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/><path d="M5.3 13.8H10.7" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/><path d="M20.5 12.2C19.9 11.6 19 11.3 18.2 11.3C16.1 11.3 14.8 13 14.8 15.1C14.8 17.2 16.1 18.8 18.2 18.8C19.1 18.8 19.9 18.4 20.5 17.8" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/><path d="M20.5 11.3V18.8" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>',
		'spacing' => '<svg class="v4studio-inline-icon" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" ><path d="M4 7h16M4 17h16"/><path d="M12 9v6M9.5 11.5 12 9l2.5 2.5M9.5 12.5 12 15l2.5-2.5"/></svg>',
		'size'    => '<svg class="v4studio-inline-icon" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" ><path d="M8 4H4v4M16 4h4v4M8 20H4v-4M16 20h4v-4"/><rect x="8" y="8" width="8" height="8" rx="1"/><path d="M10 12h4M12 10v4"/></svg>',
		'layout'  => '<svg class="v4studio-inline-icon" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" ><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16M9 10h12"/></svg>',
		'radius'  => '<svg class="v4studio-inline-icon" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" ><path d="M5 19V9a4 4 0 0 1 4-4h10"/><path d="M9 19H5v-4M15 5h4v4"/></svg>',
		'aliases' => '<svg class="v4studio-inline-icon" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" ><rect x="4" y="5" width="7" height="5" rx="1.2"/><rect x="13" y="14" width="7" height="5" rx="1.2"/><path d="M11 7.5h3.5A3.5 3.5 0 0 1 18 11v1"/><path d="m20 11-2 2-2-2"/></svg>',
	];

	/** A Design Tokens section's icon, or '' for a section that has none. */
	public static function svg( string $section ): string {
		return self::TOKENS_NAV[ $section ] ?? '';
	}

	/** What wp_kses() keeps of an icon: the elements and attributes these SVGs use, nothing else. */
	public static function allowed_html(): array {
		$shape = [
			'd'               => true,
			'x'               => true,
			'y'               => true,
			'width'           => true,
			'height'          => true,
			'rx'              => true,
			'fill'            => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
			'transform'       => true,
		];

		return [
			'svg'  => array_merge(
				$shape,
				[
					'class'       => true,
					'aria-hidden' => true,
					'focusable'   => true,
					'xmlns'       => true,
					'viewbox'     => true,
				]
			),
			'g'    => $shape,
			'path' => $shape,
			'rect' => $shape,
		];
	}
}
