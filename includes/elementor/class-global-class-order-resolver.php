<?php
/**
 * Source ranks for V4 Studio's global classes: the order the site's class stylesheet defines them in.
 *
 * Elementor treats the kit's global-class order list as priority-DESCENDING: index 0 is the highest-priority
 * class, and the stylesheet is emitted in reverse of the list so the first entry lands last and wins at equal
 * specificity (`modules/global-classes/atomic-global-styles.php`). Global_Classes_Service places the classes it
 * writes by these ranks, so the cascade follows the stylesheet.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Global_Class_Order_Resolver {

	/** @var callable():array Returns the plugin settings array. */
	private $get_settings;

	public function __construct( ?callable $get_settings = null ) {
		$this->get_settings = $get_settings ?: static function () {
			return Plugin::get_settings();
		};
	}

	/**
	 * Authoritative rank for every class the source registry defines.
	 *
	 * Rank is the index of a class's LAST base-context declaration. Later declarations
	 * govern at equal specificity in CSS, and on the reference install 42 classes are
	 * declared more than once, so first-occurrence ranking would mis-order exactly those.
	 *
	 * Base context means outside any at-rule block and free of pseudo-states: responsive
	 * and state rules live inside a single Elementor class item and share its one kit
	 * position, so they cannot carry a rank of their own.
	 *
	 * BREAKPOINT-ONLY CLASSES ARE THE EXCEPTION. A class with no base-context rule at all --
	 * .grid-columns-2-tablet exists only inside `@media (max-width: 1024px)` -- still has one
	 * kit position, and it used to have no rank. Every import that touched it then reported
	 * the registry as stale and left the WHOLE order unresolved, so a fresh install of the
	 * defaults kept all 604 classes in raw insertion order. Such a class now ranks at its
	 * first top-level `@media` rule, in document order, which is where the author placed it:
	 * after the base classes it overrides. A class that has any base rule ignores its media
	 * rules exactly as before, so no existing rank moves. `@supports` and `@container` blocks
	 * are still stripped whole.
	 *
	 * @param array<string,string> $sources Ordered map of source name => CSS. The first
	 *                                      entry is authoritative; later entries may only
	 *                                      contribute labels the earlier ones lack.
	 * @return array{rank:array<string,int>,contributed:array<string,int>}
	 */
	public function source_rank( array $sources ): array {
		$rank        = [];
		$contributed = [];
		$base        = 0;

		foreach ( $sources as $name => $css ) {
			$local = [];
			$seen  = [];
			$index = 0;

			$has_base_rule = [];

			foreach ( $this->base_selectors( (string) $css ) as $selector ) {
				foreach ( $this->classes_in_selector( $selector ) as $class ) {
					$has_base_rule[ $class ] = true;
				}
			}

			foreach ( $this->ranked_selector_stream( (string) $css ) as $entry ) {
				list( $selector, $in_media ) = $entry;

				foreach ( $this->classes_in_selector( $selector ) as $class ) {
					// A media rule ranks only a class with no base rule, and only once.
					if ( $in_media && ( isset( $has_base_rule[ $class ] ) || isset( $local[ $class ] ) ) ) {
						continue;
					}

					$local[ $class ] = $index++;
					$seen[]          = $class;
				}
			}

			$added = 0;

			foreach ( $seen as $class ) {
				if ( isset( $rank[ $class ] ) ) {
					continue;
				}

				$rank[ $class ] = $base + $local[ $class ];
				$added++;
			}

			$contributed[ $name ] = $added;
			$base                += $index + 1;
		}

		asort( $rank );
		$dense = 0;

		foreach ( $rank as $class => $unused ) {
			$rank[ $class ] = $dense++;
		}

		return [ 'rank' => $rank, 'contributed' => $contributed ];
	}

	/**
	 * The source registry for an existing site.
	 *
	 * `settings['classes_css']` is the authoritative migration input — it is the CSS the
	 * site's design system was actually built from. `defaults/classes.css` is only a
	 * factory source for new installations and must never overwrite a customised site's
	 * CSS; on the reference install the two diverge in content, not merely in size.
	 *
	 *
	 * @return array<string,string>
	 */
	public function default_sources(): array {
		$settings = (array) call_user_func( $this->get_settings );
		$live     = (string) ( $settings['classes_css'] ?? '' );

		$sources = [];

		if ( '' !== trim( $live ) ) {
			$sources['settings.classes_css'] = $live;
		} else {
			/*
			 * Bootstrap only. With no site CSS there is nothing to overwrite, so the shipped
			 * defaults are the correct registry for a fresh install — and without this a new
			 * site could never resolve an order at all, and would warn on every import.
			 * This never runs once the site has its own CSS.
			 */
			$factory = defined( 'V4STUDIO_DIR' ) ? V4STUDIO_DIR . 'defaults/classes.css' : '';

			if ( $factory && is_readable( $factory ) ) {
				$sources['defaults.classes_css'] = (string) file_get_contents( $factory );
			}
		}

		return $sources;
	}

	/**
	 * Rule selectors in base context, in source order.
	 *
	 * @return string[]
	 */
	public function base_selectors( string $css ): array {
		$css = preg_replace( '!/\*.*?\*/!s', '', $css ) ?? $css;
		$css = $this->strip_at_blocks( $css );

		$out = [];

		if ( preg_match_all( '/([^{}]+)\{[^{}]*\}/s', $css, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$selector = trim( $match[1] );

				if ( '' === $selector || 0 === strpos( $selector, '@' ) ) {
					continue;
				}

				$out[] = $selector;
			}
		}

		return $out;
	}

	/**
	 * Selectors in document order, each marked with whether it sits in a top-level `@media`.
	 *
	 * Outside at-rules this yields exactly what base_selectors() yields, in the same order.
	 * A top-level `@media` block contributes its own base selectors at the block's position;
	 * `@supports` and `@container` blocks contribute nothing, as before.
	 *
	 * @return array<int,array{0:string,1:bool}>
	 */
	private function ranked_selector_stream( string $css ): array {
		$css    = preg_replace( '!/\*.*?\*/!s', '', $css ) ?? $css;
		$out    = [];
		$chunk  = '';
		$length = strlen( $css );
		$i      = 0;

		$flush = function () use ( &$chunk, &$out ) {
			foreach ( $this->base_selectors( $chunk ) as $selector ) {
				$out[] = [ $selector, false ];
			}

			$chunk = '';
		};

		while ( $i < $length ) {
			if ( '@' !== $css[ $i ] || ! preg_match( '/\G@(media|supports|container)\b/i', $css, $m, 0, $i ) ) {
				$chunk .= $css[ $i ];
				$i++;
				continue;
			}

			$flush();
			$brace = strpos( $css, '{', $i );

			if ( false === $brace ) {
				break;
			}

			$depth = 0;
			$j     = $brace;

			for ( ; $j < $length; $j++ ) {
				if ( '{' === $css[ $j ] ) {
					$depth++;
				} elseif ( '}' === $css[ $j ] ) {
					$depth--;

					if ( 0 === $depth ) {
						break;
					}
				}
			}

			if ( 'media' === strtolower( $m[1] ) ) {
				// base_selectors() strips any at-rule nested inside, so only direct rules count.
				foreach ( $this->base_selectors( substr( $css, $brace + 1, $j - $brace - 1 ) ) as $selector ) {
					$out[] = [ $selector, true ];
				}
			}

			$i = $j + 1;
		}

		$flush();

		return $out;
	}

	/**
	 * Remove balanced at-rule blocks including nested braces.
	 */
	private function strip_at_blocks( string $css ): string {
		$out    = '';
		$length = strlen( $css );
		$i      = 0;

		while ( $i < $length ) {
			if ( '@' !== $css[ $i ] || ! preg_match( '/\G@(media|supports|container)\b/i', $css, $m, 0, $i ) ) {
				$out .= $css[ $i ];
				$i++;
				continue;
			}

			$brace = strpos( $css, '{', $i );

			if ( false === $brace ) {
				break;
			}

			$depth = 0;
			$j     = $brace;

			for ( ; $j < $length; $j++ ) {
				if ( '{' === $css[ $j ] ) {
					$depth++;
				} elseif ( '}' === $css[ $j ] ) {
					$depth--;

					if ( 0 === $depth ) {
						break;
					}
				}
			}

			$i = $j + 1;
		}

		return $out;
	}

	/**
	 * Class names a selector applies to in base context.
	 *
	 * Compound and pseudo-state selectors return nothing: they raise specificity or target
	 * a state, so they are not part of the equal-specificity ordering this resolver governs.
	 *
	 * `:where(:not(#wpadminbar *))` contains nested parentheses, so it cannot be stripped
	 * with a `[^)]*` pattern — that leaves a stray `)` and every match silently fails.
	 *
	 * @return string[]
	 */
	public function classes_in_selector( string $selector ): array {
		$out = [];

		foreach ( explode( ',', $selector ) as $part ) {
			$part = trim( explode( ':where(', $part )[0] );

			if ( '' === $part || false !== strpos( $part, ':' ) ) {
				continue;
			}

			if ( ! preg_match( '/^\.([a-zA-Z0-9_-]+)$/', $part, $m ) ) {
				continue;
			}

			$out[] = $m[1];
		}

		return $out;
	}
}
