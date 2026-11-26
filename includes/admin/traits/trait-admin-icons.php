<?php
/**
 * Shared inline admin icons.
 *
 * Brand Data needs it, and other admin screens need the same markup. A second copy
 * would be a duplicate with no owner, so every Admin_Page `use`s this instead.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Admin_Icons {

	/**
	 * Pencil used to mark an editable Brand Data label.
	 *
	 * Purely decorative: aria-hidden and not focusable. The label text it sits beside
	 * already carries tabindex="0" and opens the editor on Enter/Space, so making this a
	 * focusable button would add a second tab stop per label -- 34 across the panel --
	 * all duplicating an affordance keyboard users already have. This exists so MOUSE
	 * users can see that the label is editable at all.
	 *
	 * The path matches the other rename controls on V4 Studio screens so they all
	 * read as the same gesture. It is inline, so it depends on no other assets.
	 */
	private function render_edit_icon(): void {
		?>
		<svg class="v4studio-edit-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
			<path d="M13.5 6.5L17.5 10.5M4.5 19.5L8.75 18.65C9.16 18.57 9.54 18.37 9.83 18.07L19.09 8.81C19.87 8.03 19.87 6.77 19.09 5.99L18.01 4.91C17.23 4.13 15.97 4.13 15.19 4.91L5.93 14.17C5.63 14.46 5.43 14.84 5.35 15.25L4.5 19.5Z" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" />
		</svg>
		<?php
	}

	private function render_trash_icon(): void {
		?>
		<svg class="v4studio-trash-icon" aria-hidden="true" focusable="false" viewBox="0 0 800 800" xmlns="http://www.w3.org/2000/svg">
			<path d="M675,150h-112.5v-37.5c0-48.3-39.2-87.4-87.5-87.5h-150c-48.3,0-87.4,39.2-87.5,87.5v37.5h-112.5c-20.7,0-37.5,16.8-37.5,37.5s16.8,37.5,37.5,37.5h12.5v425c0,34.5,28,62.5,62.5,62.5h400c34.5,0,62.5-28,62.5-62.5V225h12.5c20.7,0,37.5-16.8,37.5-37.5s-16.8-37.5-37.5-37.5ZM312.5,112.5c0-6.9,5.6-12.5,12.5-12.5h150c6.9,0,12.5,5.6,12.5,12.5v37.5h-175v-37.5ZM587.5,637.5H212.5V225h375v412.5ZM362.5,325v200c0,20.7-16.8,37.5-37.5,37.5s-37.5-16.8-37.5-37.5v-200c0-20.7,16.8-37.5,37.5-37.5s37.5,16.8,37.5,37.5ZM512.5,325v200c0,20.7-16.8,37.5-37.5,37.5s-37.5-16.8-37.5-37.5v-200c0-20.7,16.8-37.5,37.5-37.5s37.5,16.8,37.5,37.5Z" />
		</svg>
		<?php
	}
}
