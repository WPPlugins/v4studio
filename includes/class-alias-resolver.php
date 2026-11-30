<?php
/**
 * The generated alias tokens and their fallback values: the one server-side list, which the Tokens screen and
 * the alias sanitiser read (an alias override is kept only for a name listed here).
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Alias_Resolver {

	/**
	 * The generated aliases and their fallback values. Their order is part of the contract: a test compares
	 * this map with the alias definitions entry for entry.
	 *
	 * Most values are a `var(--base-token)` reference. Some are direct:
	 * a fluid `clamp()` or a fixed length (the card, accordion and compact button paddings) and a `max()` of a token and a
	 * length (the compact button's minimum height). A direct value needs no base token of its own.
	 */
	public const GENERATED_DEFAULTS = [
		'--radius-image'       => 'var(--radius-md)',
		'--radius-card'        => 'var(--radius-lg)',
		'--radius-button'      => 'var(--radius-sm)',
		'--radius-input'       => 'var(--radius-sm)',
		'--radius-badge'       => 'var(--radius-full)',
		'--padding-badge-x'    => 'var(--size-2xs)',
		'--padding-badge-y'    => 'var(--size-4xs)',
		'--padding-section-x'  => 'var(--space-sm)',
		'--padding-section-y'  => 'var(--space-2xl)',
		'--padding-section-tight-y' => 'var(--space-md)',
		'--padding-header-x'   => 'var(--space-md)',
		'--padding-header-y'   => 'var(--space-sm)',
		'--padding-footer-x'   => 'var(--space-md)',
		'--padding-footer-y'   => 'var(--space-lg)',
		'--padding-card'       => 'clamp(1.5rem, calc(1.428571vw + 1.214286rem), 2.5rem)',
		'--padding-card-compact' => 'clamp(1rem, calc(0.357143vw + 0.928571rem), 1.25rem)',
		'--padding-card-large' => 'clamp(1.5rem, calc(5vw + 0.5rem), 5rem)',
		'--padding-accordion'  => 'clamp(1.25rem, calc(0.357143vw + 1.178571rem), 1.5rem)',
		'--padding-accordion-compact-x' => '1rem',
		'--padding-accordion-compact-y' => '0.75rem',
		'--padding-button-x'   => 'var(--space-sm)',
		'--padding-button-y'   => 'var(--space-xs)',
		'--padding-button-compact-x' => 'clamp(1rem, calc(0.1786vw + 0.9643rem), 1.125rem)',
		'--padding-button-compact-y' => 'clamp(0.5rem, calc(0.3571vw + 0.4286rem), 0.75rem)',
		'--min-height-button'  => 'var(--size-4xl)',
		'--min-height-button-compact' => 'max(2.75rem, var(--size-3xl))',
		'--padding-input-x'    => 'var(--space-xs)',
		'--padding-input-y'    => 'var(--space-xs)',
		'--gap-section'        => 'var(--size-4xl)',
		'--gap-card'           => 'var(--size-lg)',
		'--gap-stack'          => 'var(--size-sm)',
		'--gap-grid'           => 'var(--size-xl)',
		'--gap-header'         => 'var(--size-xl)',
		'--gap-footer'         => 'var(--size-2xl)',
		'--gap-nav'            => 'var(--size-lg)',
		'--gap-form'           => 'var(--size-md)',
		'--gap-split'          => 'var(--space-md)',
		'--gap-list'           => 'var(--size-xs)',
		'--gap-list-marker'    => 'var(--size-2xs)',
		'--site-content-width' => 'var(--layout-width-1440)',
	];

	public static function generated_defaults(): array {
		return self::GENERATED_DEFAULTS;
	}
}
