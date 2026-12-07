/**
 * V4 Studio Tokens screen.
 *
 * Seven value generators (Color Palette, Type Scale, Fonts, Fluid Spacing, Fluid Size, Layout
 * Width, Fluid Radius) and the aliases, in an accordion, each with its own table of values and its
 * own Add to Variables, plus Add All To Variables. Changes are sent as typed rows to
 * `save_variables`, which builds and checks every value on the server; this script never builds or
 * posts CSS. Reset all posts to the admin page's own endpoint. A shipped token missing from V4 Studio's
 * source is offered back in its section.
 *
 * Its own script and settings (`v4studio-tokens`, window.v4studioTokens; see Tokens_Screen), so it
 * needs nothing from the admin page's own script. After an import, the admin page's script hands it the
 * server's rows through window.V4StudioTokens.load() (end of this file).
 */
( function ( $ ) {
	'use strict';

	var config = window.v4studioTokens || {};
	/*
	 * Translations through WordPress's wp.i18n; wp_set_script_translations() loads this plugin's strings for it.
	 * The fallbacks only keep the screen readable if wp.i18n is missing.
	 */
	var wpI18n = ( window.wp && window.wp.i18n ) || {};
	var __ = wpI18n.__ || function ( value ) {
		return value;
	};
	var _n = wpI18n._n || function ( one, many, count ) {
		return 1 === count ? one : many;
	};
	var sprintf = wpI18n.sprintf || function ( format ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;

		return String( format ).replace( /%(\d+\$)?[sd]/g, function ( match, position ) {
			return String( position ? args[ parseInt( position, 10 ) - 1 ] : args[ next++ ] );
		} );
	};
	/* The screen's inline icons, by name. */
	var v4studioInlineIcons = {
		"desktop": "<svg class=\"v4studio-inline-icon\" aria-hidden=\"true\" focusable=\"false\" xmlns=\"http://www.w3.org/2000/svg\" baseProfile=\"tiny\" viewBox=\"0 0 24 24\"><rect x=\"4.7\" y=\"5.6\" width=\"14.5\" height=\"10\" rx=\"1.5\" ry=\"1.5\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.5\"/><path d=\"M9.3,18.4h5.5M12,15.6v2.7\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.5\"/></svg>",
		"mobile-portrait": "<svg class=\"v4studio-inline-icon\" aria-hidden=\"true\" focusable=\"false\" xmlns=\"http://www.w3.org/2000/svg\" baseProfile=\"tiny\" viewBox=\"0 0 24 24\"><rect x=\"3.6\" y=\"7.6\" width=\"16.8\" height=\"8.9\" rx=\"2.6\" ry=\"2.6\" transform=\"translate(24 0) rotate(90)\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.5\"/><path d=\"M12.9,5.7h-1.7\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.5\"/></svg>",
		"tablet-portrait": "<svg class=\"v4studio-inline-icon\" aria-hidden=\"true\" focusable=\"false\" xmlns=\"http://www.w3.org/2000/svg\" baseProfile=\"tiny\" viewBox=\"0 0 24 24\"><rect x=\"6.3\" y=\"3.9\" width=\"11.4\" height=\"16.2\" rx=\"2.4\" ry=\"2.4\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.5\"/><path d=\"M12,17.5h0\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.5\"/></svg>",
		"space-bar": "<svg class=\"v4studio-inline-icon\" aria-hidden=\"true\" focusable=\"false\" xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 18 6.2\"><path d=\"M.9.9v3.6c0,.5.4.9.9.9h14.5c.5,0,.9-.4.9-.9V.9\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.8\"/></svg>",
		"add": "<svg class=\"v4studio-inline-icon\" aria-hidden=\"true\" focusable=\"false\" xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 24 24\"><path d=\"M12,4.1v15.8\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.8\"/><path d=\"M4.1,12h15.8\" fill=\"none\" stroke=\"currentColor\" stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"1.8\"/></svg>",
		"delete-color": "<svg class=\"v4studio-inline-icon\" aria-hidden=\"true\" focusable=\"false\" xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 800 800\"><path d=\"M324.2,587.9c16.5,0,29.8-13.4,29.8-29.8v-202.3c0-16.5-13.4-29.8-29.8-29.8s-29.8,13.4-29.8,29.8v202.3c0,16.5,13.4,29.8,29.8,29.8Z\"/><path d=\"M475.8,587.9c16.5,0,29.8-13.4,29.8-29.8v-202.3c0-16.5-13.4-29.8-29.8-29.8s-29.8,13.4-29.8,29.8v202.3c0,16.5,13.4,29.8,29.8,29.8Z\"/><path d=\"M197.7,739.5h404.5c30.4,0,55.1-24.7,55.1-55.1V246.5h20.7c16.5,0,29.8-13.4,29.8-29.8s-13.4-29.8-29.8-29.8h-121.9v-46c0-44.2-36.1-80.3-80.4-80.4h-151.7c-44.2,0-80.3,36.1-80.4,80.4v46h-121.9c-16.5,0-29.8,13.4-29.8,29.8s13.4,29.8,29.8,29.8h20.7v437.9c0,30.4,24.7,55.1,55.1,55.1ZM303.4,140.9c0-11.4,9.3-20.7,20.7-20.7h151.7c11.4,0,20.7,9.3,20.7,20.7v46h-193.2v-46ZM202.3,246.5h395.4v433.3H202.3V246.5Z\"/></svg>"
	};

	/* ---- Colour picker: the shared V4 Studio colour control ---- */

	function escapeAttr( value ) {
		return String( value ).replace( /["'<>]/g, '' );
	}

	function formatAlpha( value ) {
		var alpha = clamp( parseFloat( value ), 0, 1 );

		return Number.isInteger( alpha ) ? String( alpha ) : alpha.toFixed( 2 ).replace( /0+$/, '' ).replace( /\.$/, '' );
	}

	function formatHsla( h, s, l, a ) {
		return 'hsla(' + Math.round( normalizeHue( h ) ) + ', ' + Math.round( clamp( s, 0, 100 ) ) + '%, ' + Math.round( clamp( l, 0, 100 ) ) + '%, ' + formatAlpha( a ) + ')';
	}

	function formatRgba( h, s, l, a ) {
		var rgb = hslToRgb( h, s, l );

		return 'rgba(' + Math.round( rgb.r ) + ', ' + Math.round( rgb.g ) + ', ' + Math.round( rgb.b ) + ', ' + formatAlpha( a ) + ')';
	}

	function formatColorByMode( hsla, mode ) {
		if ( 'rgba' === mode ) {
			return formatRgba( hsla.h, hsla.s, hsla.l, hsla.a );
		}

		if ( 'hex' === mode && 1 === hsla.a ) {
			return hslToHex( hsla.h, hsla.s, hsla.l );
		}

		if ( 'hex' === mode ) {
			return formatRgba( hsla.h, hsla.s, hsla.l, hsla.a );
		}

		return formatHsla( hsla.h, hsla.s, hsla.l, hsla.a );
	}

	function getColorMode( value ) {
		value = String( value ).trim().toLowerCase();

		if ( /^rgba?\(/.test( value ) ) {
			return 'rgba';
		}

		if ( /^#/.test( value ) ) {
			return 'hex';
		}

		return 'hsla';
	}

	function cssColorToHsla( value ) {
		var color = String( value ).trim();
		var hex = null;
		var rgb = null;
		var alpha = '';

		if ( /^#[0-9a-f]{6}$/i.test( color ) ) {
			hex = color;
		}

		if ( /^#[0-9a-f]{3}$/i.test( color ) ) {
			hex = '#' + color.charAt( 1 ) + color.charAt( 1 ) + color.charAt( 2 ) + color.charAt( 2 ) + color.charAt( 3 ) + color.charAt( 3 );
		}

		if ( hex ) {
			rgb = hexToRgb( hex );

			return rgbToHsla( rgb.r, rgb.g, rgb.b, 1 );
		}

		/*
		 * Both the legacy comma form and the space-separated form CSS Color 4 introduced, because
		 * the shipped design system authors its alpha tokens in the modern one — --color-overlay
		 * is `rgb(0 0 0 / 40%)`. A null here is not a degraded swatch but NO swatch: the caller
		 * renders nothing.
		 *
		 * Separators are matched as "comma or whitespace" between channels and "comma or slash"
		 * before alpha, rather than as two alternative whole patterns. Mixing the forms in one
		 * declaration is invalid CSS, but tolerating `rgb(0, 0 0 / 40%)` costs a reader nothing
		 * and rejecting it would need a second pattern for no gain.
		 *
		 * Alpha arrives as a number, a percentage, or absent — absent meaning fully opaque, which
		 * is why it cannot simply be parsed and clamped.
		 */
		var hsla = color.match( /^hsla?\(\s*([\d.]+)(?:deg)?\s*(?:,|\s)\s*([\d.]+)%\s*(?:,|\s)\s*([\d.]+)%\s*(?:[,\/]\s*([\d.]+%?)\s*)?\)$/i );

		if ( hsla ) {
			alpha = undefined === hsla[4] ? '1' : String( hsla[4] );

			return {
				h: normalizeHue( parseFloat( hsla[1] ) ),
				s: clamp( parseFloat( hsla[2] ), 0, 100 ),
				l: clamp( parseFloat( hsla[3] ), 0, 100 ),
				a: clamp( '%' === alpha.slice( -1 ) ? parseFloat( alpha ) / 100 : parseFloat( alpha ), 0, 1 )
			};
		}

		var rgba = color.match( /^rgba?\(\s*([\d.]+)\s*(?:,|\s)\s*([\d.]+)\s*(?:,|\s)\s*([\d.]+)\s*(?:[,\/]\s*([\d.]+%?)\s*)?\)$/i );

		if ( rgba ) {
			alpha = undefined === rgba[4] ? '1' : String( rgba[4] );

			return rgbToHsla(
				parseFloat( rgba[1] ),
				parseFloat( rgba[2] ),
				parseFloat( rgba[3] ),
				clamp( '%' === alpha.slice( -1 ) ? parseFloat( alpha ) / 100 : parseFloat( alpha ), 0, 1 )
			);
		}

		return null;
	}

	function hslaToHsv( hsla ) {
		var saturation = clamp( hsla.s, 0, 100 ) / 100;
		var lightness = clamp( hsla.l, 0, 100 ) / 100;
		var value = lightness + saturation * Math.min( lightness, 1 - lightness );
		var hsvSaturation = value ? 2 * ( 1 - lightness / value ) : 0;

		return {
			h: normalizeHue( hsla.h ),
			s: clamp( hsvSaturation * 100, 0, 100 ),
			v: clamp( value * 100, 0, 100 )
		};
	}

	function hsvToHsla( h, s, v, a ) {
		var saturation = clamp( s, 0, 100 ) / 100;
		var value = clamp( v, 0, 100 ) / 100;
		var lightness = value * ( 1 - saturation / 2 );
		var hslSaturation = 0;

		if ( lightness > 0 && lightness < 1 ) {
			hslSaturation = ( value - lightness ) / Math.min( lightness, 1 - lightness );
		}

		return {
			h: normalizeHue( h ),
			s: clamp( hslSaturation * 100, 0, 100 ),
			l: clamp( lightness * 100, 0, 100 ),
			a: clamp( undefined === a ? 1 : a, 0, 1 )
		};
	}

	function getSaturationLightnessBackground( hue ) {
		return 'linear-gradient(to top, #000, transparent), linear-gradient(to right, #fff, hsl(' + Math.round( normalizeHue( hue ) ) + ', 100%, 50%))';
	}

	function getColorSliderBackground( channel, hsla ) {
		if ( 'h' === channel ) {
			return 'background:linear-gradient(to right, #f00, #ff0, #0f0, #0ff, #00f, #f0f, #f00)';
		}

		if ( 's' === channel ) {
			return 'background:linear-gradient(to right, ' + formatHsla( hsla.h, 0, hsla.l, 1 ) + ', ' + formatHsla( hsla.h, 100, hsla.l, 1 ) + ')';
		}

		if ( 'l' === channel ) {
			return 'background:linear-gradient(to right, #000, ' + formatHsla( hsla.h, hsla.s, 50, 1 ) + ', #fff)';
		}

		return 'background:linear-gradient(45deg, #dfe2ea 25%, transparent 25%), linear-gradient(-45deg, #dfe2ea 25%, transparent 25%), linear-gradient(45deg, transparent 75%, #dfe2ea 75%), linear-gradient(-45deg, transparent 75%, #dfe2ea 75%), linear-gradient(to right, hsla(' + Math.round( hsla.h ) + ', ' + Math.round( hsla.s ) + '%, ' + Math.round( hsla.l ) + '%, 0), ' + formatHsla( hsla.h, hsla.s, hsla.l, 1 ) + '); background-size:12px 12px, 12px 12px, 12px 12px, 12px 12px, 100% 100%; background-position:0 0, 0 6px, 6px -6px, -6px 0, 0 0';
	}

	function renderColorSlider( channel, label, value, min, max, hsla ) {
		var id = 'v4studio-color-' + channel + '-' + ( renderColorSlider.sequence = ( renderColorSlider.sequence || 0 ) + 1 );
		var shown = 'a' === channel ? value + '%' : value;

		return '<label class="v4studio-color-slider-row">'
			+ '<span><span id="' + id + '-name">' + escapeHtml( label ) + '</span><output data-color-output="' + channel + '" for="' + id + '" aria-labelledby="' + id + '-name" aria-live="off">' + escapeHtml( shown ) + '</output></span>'
			+ '<input id="' + id + '" class="v4studio-color-slider" data-channel="' + channel + '" type="range" min="' + min + '" max="' + max + '" step="1" value="' + escapeAttr( value ) + '" aria-labelledby="' + id + '-name"' + ( 'a' === channel ? ' aria-valuetext="' + escapeAttr( shown ) + '"' : '' ) + ' style="' + escapeAttr( getColorSliderBackground( channel, hsla ) ) + '">'
			+ '</label>';
	}

	function renderColorPicker( name, value, hsla, extraAttributes ) {
		var mode = getColorMode( value );
		var color = formatColorByMode( hsla, mode );
		var swatchColor = formatHsla( hsla.h, hsla.s, hsla.l, hsla.a );
		var hsv = hslaToHsv( hsla );

		return '<span class="v4studio-color-control" data-variable-name="' + escapeAttr( name ) + '"' + ( extraAttributes || '' ) + '>'
			+ '<button type="button" class="v4studio-color-button" style="background-color:' + escapeAttr( String( swatchColor ).replace( /[;{}]/g, '' ) ) + '" aria-label="' + escapeAttr( sprintf( /* translators: %s: variable name. */ __( 'Edit %s color', 'v4studio' ), name ) ) + '"></button>'
			+ '<span class="v4studio-color-popover" aria-hidden="true">'
			+ '<span class="v4studio-color-topline">'
			+ '<span class="v4studio-color-chip" style="background-color:' + escapeAttr( String( swatchColor ).replace( /[;{}]/g, '' ) ) + '"></span>'
			+ '<input class="v4studio-color-value" type="text" value="' + escapeAttr( color ) + '" aria-label="' + escapeAttr( __( 'Color value', 'v4studio' ) ) + '">'
			+ '<select class="v4studio-color-mode" aria-label="' + escapeAttr( __( 'Color format', 'v4studio' ) ) + '">'
			+ '<option value="hsla"' + ( 'hsla' === mode ? ' selected' : '' ) + '>HSLA</option>'
			+ '<option value="rgba"' + ( 'rgba' === mode ? ' selected' : '' ) + '>RGBA</option>'
			+ '<option value="hex"' + ( 'hex' === mode ? ' selected' : '' ) + '>HEX</option>'
			+ '</select>'
			+ '</span>'
			+ '<span class="v4studio-color-field" style="background:' + escapeAttr( getSaturationLightnessBackground( hsla.h ) ) + '"><span class="v4studio-color-field-marker" style="left:' + escapeAttr( hsv.s ) + '%;top:' + escapeAttr( 100 - hsv.v ) + '%"></span></span>'
			+ renderColorSlider( 'h', __( 'Hue', 'v4studio' ), Math.round( hsla.h ), 0, 360, hsla )
			+ renderColorSlider( 's', __( 'Saturation', 'v4studio' ), Math.round( hsla.s ), 0, 100, hsla )
			+ renderColorSlider( 'l', __( 'Lightness', 'v4studio' ), Math.round( hsla.l ), 0, 100, hsla )
			+ renderColorSlider( 'a', __( 'Alpha', 'v4studio' ), Math.round( hsla.a * 100 ), 0, 100, hsla )
			+ '<button type="button" class="button v4studio-color-done">' + escapeHtml( __( 'Done', 'v4studio' ) ) + '</button>'
			+ '</span></span>';
	}

	function getColorControlValue( $control ) {
		return {
			h: normalizeHue( $control.find( '.v4studio-color-slider[data-channel="h"]' ).val() ),
			s: clamp( $control.find( '.v4studio-color-slider[data-channel="s"]' ).val(), 0, 100 ),
			l: clamp( $control.find( '.v4studio-color-slider[data-channel="l"]' ).val(), 0, 100 ),
			a: clamp( $control.find( '.v4studio-color-slider[data-channel="a"]' ).val(), 0, 100 ) / 100
		};
	}

	function refreshColorControl( $control, hsla, mode ) {
		var swatch = formatHsla( hsla.h, hsla.s, hsla.l, hsla.a );
		var value = resolveAuthoredColorValue( $control, formatColorByMode( hsla, mode ) );
		var hsv = hslaToHsv( hsla );

		$control.find( '.v4studio-color-button, .v4studio-color-chip' ).css( 'background-color', swatch );
		$control.find( '.v4studio-color-value' ).val( value );
		$control.find( '.v4studio-color-field' )
			.css( 'background', getSaturationLightnessBackground( hsla.h ) )
			.find( '.v4studio-color-field-marker' )
			.css( { left: hsv.s + '%', top: ( 100 - hsv.v ) + '%' } );

		$control.find( '.v4studio-color-slider' ).each( function () {
			var channel = $( this ).data( 'channel' );
			var output = 'a' === channel ? Math.round( hsla.a * 100 ) + '%' : Math.round( hsla[ channel ] );
			$( this ).attr( 'style', getColorSliderBackground( channel, hsla ) );
			if ( 'a' === channel ) {
				$( this ).attr( 'aria-valuetext', output );
			}
			$control.find( '[data-color-output="' + channel + '"]' ).text( output );
		} );
	}

	function positionOpenColorPopover() {
		var $control = $( '.v4studio-color-control.is-open' ).first();

		if ( $control.length ) {
			positionColorPopover( $control );
		}
	}

	function getReadableColorText( hsla ) {
		var rgb = hslToRgb( hsla.h, hsla.s, hsla.l );
		var alpha = 'number' === typeof hsla.a && isFinite( hsla.a ) ? clamp( hsla.a, 0, 1 ) : 1;
		// The two checkerboards the swatch can sit on, light theme and dark.
		var inks = [ { r: 222, g: 222, b: 229 }, { r: 39, g: 50, b: 70 } ].map( function ( backdrop ) {
			var channels = [ 'r', 'g', 'b' ].map( function ( key ) {
				var composited = ( alpha * rgb[ key ] ) + ( ( 1 - alpha ) * backdrop[ key ] );
				var value = clamp( composited, 0, 255 ) / 255;

				return value <= 0.04045 ? value / 12.92 : Math.pow( ( value + 0.055 ) / 1.055, 2.4 );
			} );
			var luminance = 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
			var blackContrast = ( luminance + 0.05 ) / 0.05;
			var whiteContrast = 1.05 / ( luminance + 0.05 );

			return blackContrast >= whiteContrast ? '#111111' : '#ffffff';
		} );

		return inks[0] === inks[1] ? inks[0] : '';
	}

	/* Helpers the shared colour control relies on. */

	function rememberAuthoredColorValue( $control, value ) {
	$control.data( 'v4studioAuthoredColor', String( value || '' ) );
	}

	function resolveAuthoredColorValue( $control, derived ) {
	var authored = String( $control.data( 'v4studioAuthoredColor' ) || '' );

	if ( '' === authored || authored === derived ) {
		return derived;
	}

	/*
	 * HEX ONLY, deliberately.
	 *
	 * Precision is the thing being rescued and hex is where it is lost, because the sliders hold
	 * integer h/s/l. rgba() and hsla() keep the normalisation they always had: the picker's
	 * OUTPUT form is relied on elsewhere -- the shipped Transparency tokens are stored as rgba()
	 * precisely so they round-trip through this control unchanged -- and echoing back whichever
	 * notation happened to be typed would quietly break that.
	 *
	 * Equal length keeps it to a like-for-like swap, so #abc is not substituted for #aabbcc.
	 */
	if ( 'hex' !== getColorMode( authored ) || 'hex' !== getColorMode( derived ) || authored.length !== derived.length ) {
		return derived;
	}

	var a = cssColorToHsla( authored );
	var d = cssColorToHsla( derived );

	if ( ! a || ! d ) {
		return derived;
	}

	var same = Math.round( a.h ) === Math.round( d.h )
		&& Math.round( a.s ) === Math.round( d.s )
		&& Math.round( a.l ) === Math.round( d.l )
		&& Math.round( a.a * 100 ) === Math.round( d.a * 100 );

	/* Lowercased to match what rgbToHex() emits, so the stored form stays consistent. */
	return same ? authored.toLowerCase() : derived;
	}

	function positionColorPopover( $control ) {
		var $popover = $control.find( '.v4studio-color-popover' );
		var button = $control.find( '.v4studio-color-button' )[0];
		var viewportWidth = window.innerWidth || document.documentElement.clientWidth;
		var viewportHeight = window.innerHeight || document.documentElement.clientHeight;
		var $adminContent = $( '#wpcontent' );
		var contentRect = $adminContent.length ? $adminContent[0].getBoundingClientRect() : null;
		var $adminBar = $( '#wpadminbar' );
		var adminBarRect = $adminBar.length ? $adminBar[0].getBoundingClientRect() : null;
		var minLeft = contentRect ? Math.max( 8, contentRect.left + 8 ) : 8;
		var minTop = adminBarRect ? Math.max( 8, adminBarRect.bottom + 8 ) : 8;
		var maxHeight = Math.max( 120, viewportHeight - minTop - 8 );
		var rect;
		var width;
		var height;
		var left;
		var top;

	if ( ! $popover.length || ! button ) {
		return;
	}

		rect = button.getBoundingClientRect();
		width = $popover.outerWidth() || 300;
		$popover.css( { maxHeight: 'none', overflowY: 'visible' } );
		height = $popover.outerHeight() || 420;

		if ( height > maxHeight ) {
			height = maxHeight;
			$popover.css( { maxHeight: maxHeight + 'px', overflowY: 'auto' } );
		}

		left = rect.right - width;
		top = rect.bottom + 8;

		left = Math.max( minLeft, Math.min( left, viewportWidth - width - 8 ) );

		if ( top + height > viewportHeight - 8 ) {
			top = Math.max( minTop, rect.top - height - 8 );
		}

	$popover.css( {
		left: left + 'px',
		top: top + 'px',
		right: 'auto',
		bottom: 'auto'
	} );
	}

	function renderInlineIcon( name, className ) {
		var key = String( name || '' ).replace( /^.*?assets\/admin\//, '' ).replace( /^.*?assets\//, '' );
		var svg = v4studioInlineIcons[ key ] || '';

		if ( ! svg ) {
			return '';
		}

		if ( className ) {
			svg = svg.replace( 'class="v4studio-inline-icon"', 'class="v4studio-inline-icon ' + className + '"' );
		}

		return svg;
	}

	/* ---- Dropdowns: the shared V4 Studio custom dropdown, with keyboard support ---- */

	function escapeSelectorValue( value ) {
		if ( window.CSS && window.CSS.escape ) {
			return window.CSS.escape( String( value ) );
		}

		return String( value ).replace( /["\\]/g, '\\$&' );
	}

	function initV4StudioSelects( context ) {
		var $context = context ? $( context ) : $( '.v4studio-wrap' );
		var $selects = $context.is( 'select' ) ? $context : $context.find( 'select' );

		$selects.filter( function () {
			return $( this ).closest( '.v4studio-wrap' ).length;
		} ).each( function () {
			setupV4StudioSelect( $( this ) );
		} );
	}

	var v4studioSelectAriaSeq = 0;

	/*
	 * NAME THE TRIGGER BEFORE RETIRING THE NATIVE CONTROL.
	 *
	 * The enhancement left two tab stops per select -- the visually hidden native <select> and the
	 * custom button -- and the button had no accessible name at all: no aria-label, no
	 * aria-labelledby, only its own text, which is the current VALUE. The field name lived solely
	 * on the native select through its <label>. Hiding the native one first would therefore have
	 * made things worse: the value alone, with no indication of which field it is.
	 *
	 * aria-labelledby points at the label AND the value span, in that order, so the button reads
	 * as "Field name, value" -- the name is added, the value is not replaced. It is a reference
	 * rather than a copied string, so it follows the value span as syncV4StudioSelectControl()
	 * rewrites it, and nothing has to remember to update a duplicate.
	 *
	 * The native select stays the form control: same value, same change events. It is removed only
	 * from the tab order and the accessibility tree.
	 *
	 * REQUIRED IS THE EXCEPTION. A browser focuses an invalid required control during constraint
	 * validation, and focusing something aria-hidden is worse than a duplicate stop, so those keep
	 * their exposure and only leave the tab sequence.
	 */
	function applyV4StudioSelectAccessibility( $select, $control ) {
	var selectEl = $select[ 0 ];
	var $button = $control.find( '.v4studio-select-button' );
	var $value = $control.find( '.v4studio-select-value' );
	var $label = $();
	var describedBy = $select.attr( 'aria-describedby' );
	var invalid = $select.attr( 'aria-invalid' );
	var labelledBy = '';

	if ( selectEl && selectEl.id ) {
		$label = $( 'label[for="' + escapeSelectorValue( selectEl.id ) + '"]' ).first();
	}
	if ( ! $label.length ) {
		$label = $select.closest( 'label' ).first();
	}

	/*
	 * A WRAPPING label contains the select, and an accessible name computed from it therefore
	 * includes every <option> in the list: the field name, the entire menu, and the value, which
	 * is worse than no name at all.
	 *
	 * The markup these labels use is <label><span>Field Name</span><select>...</select></label>,
	 * so the name is the first element child that does NOT contain the select. Point at that
	 * instead of the label. A `for`-associated label sits outside the control and is used as is.
	 */
	if ( $label.length && $.contains( $label[ 0 ], selectEl ) ) {
		$label = $label.children().filter( function () {
			return this !== selectEl && ! $.contains( this, selectEl ) && ! $( this ).is( '[data-v4studio-select-control]' );
		} ).first();
	}

	if ( ! $value.attr( 'id' ) ) {
		v4studioSelectAriaSeq++;
		$value.attr( 'id', 'v4studio-select-value-' + v4studioSelectAriaSeq );
	}

	if ( $label.length ) {
		if ( ! $label.attr( 'id' ) ) {
			v4studioSelectAriaSeq++;
			$label.attr( 'id', 'v4studio-select-label-' + v4studioSelectAriaSeq );
		}
		labelledBy = $label.attr( 'id' );
	} else if ( $select.attr( 'aria-labelledby' ) ) {
		labelledBy = $select.attr( 'aria-labelledby' );
	} else if ( $select.attr( 'aria-label' ) ) {
		$button.attr( 'aria-label', $select.attr( 'aria-label' ) );
	}

	if ( labelledBy ) {
		$button.attr( 'aria-labelledby', labelledBy + ' ' + $value.attr( 'id' ) );
	}
	if ( describedBy ) {
		$button.attr( 'aria-describedby', describedBy );
	}
	if ( $select.prop( 'required' ) ) {
		$button.attr( 'aria-required', 'true' );
	}
	if ( invalid ) {
		$button.attr( 'aria-invalid', invalid );
	}

	$select.attr( 'tabindex', '-1' );
	if ( ! $select.prop( 'required' ) ) {
		$select.attr( 'aria-hidden', 'true' );
	}
	}

	function setupV4StudioSelect( $select ) {
	var $control;

	// The colour picker's format select is left native: its popover draws its own compact control.
	if ( ! $select.length || $select.data( 'v4studioCustomSelectReady' ) || $select.is( '.v4studio-color-mode' ) ) {
		return;
	}

	$select.data( 'v4studioCustomSelectReady', true ).addClass( 'v4studio-native-select' );
	$control = $( '<span class="v4studio-select-control" data-v4studio-select-control>'
		+ '<button class="v4studio-select-button" type="button" aria-haspopup="listbox" aria-expanded="false">'
		+ '<span class="v4studio-select-value"></span>'
		+ '<span class="v4studio-select-chevron" aria-hidden="true"></span>'
		+ '</button>'
		+ '</span>' );

	$select.after( $control );
	$control.data( 'v4studioSelectSource', $select );
	applyV4StudioSelectAccessibility( $select, $control );
	syncV4StudioSelectControl( $select );
	}

	function syncV4StudioSelectControl( select ) {
		var $select = $( select );
		var $control = $select.next( '[data-v4studio-select-control]' );
		var $selected = $select.find( 'option:selected' ).first();
		var label = $selected.length ? $selected.text() : $select.find( 'option' ).first().text();

		if ( ! $control.length ) {
			return;
		}

		$control.find( '.v4studio-select-value' ).text( label || '' );
		$control.find( '.v4studio-select-button' ).prop( 'disabled', $select.prop( 'disabled' ) );
	}

	function closeV4StudioSelectMenu() {
		var $menu = $( '[data-v4studio-select-menu]' );
		var $control = $( '[data-v4studio-select-control].is-open' );
		var $button = $control.find( '.v4studio-select-button' );
		var hadFocus = $menu.length && $menu[ 0 ].contains( document.activeElement );

		$menu.remove();
		$control.removeClass( 'is-open' );
		$button.attr( 'aria-expanded', 'false' );

		if ( hadFocus ) {
			$button.trigger( 'focus' );
		}
	}

	function openV4StudioSelectMenu( $control ) {
	var $select = $control.data( 'v4studioSelectSource' );
	var $button = $control.find( '.v4studio-select-button' );
	var rect;
	var html = '';
	var $menu;
	var menuHeight;
	var menuWidth;
	var top;

	if ( ! $select || ! $select.length || $select.prop( 'disabled' ) ) {
		return;
	}

	// Let feature-specific controls close their own menus before this shared
	// select menu opens. A screen with a dropdown of its own listens for this to
	// close it, without coupling the shared markup to that screen.
	$( document ).trigger( 'v4studio:select-opening', [ $control ] );
	closeV4StudioSelectMenu();

	$select.find( 'option' ).each( function () {
		var $option = $( this );
		var selected = $option.prop( 'selected' );

		// A thin line before a different kind of choice (an alias's Custom); not a stop, and hidden from screen readers.
		if ( $option.is( '[data-v4studio-divider-before]' ) ) {
			html += '<span class="v4studio-select-divider" aria-hidden="true"></span>';
		}

		html += '<button class="v4studio-select-option' + ( selected ? ' is-selected' : '' ) + '" type="button" role="option" data-value="' + escapeAttr( $option.val() ) + '" aria-selected="' + ( selected ? 'true' : 'false' ) + '">' + escapeHtml( $option.text() ) + '</button>';
	} );

	rect = $button[0].getBoundingClientRect();
	$menu = $( '<div class="v4studio-select-menu" data-v4studio-select-menu role="listbox">' + html + '</div>' );
	$menu.data( 'v4studioSelectSource', $select );
	$( document.body ).append( $menu );

	menuWidth = rect.width;
	menuHeight = $menu.outerHeight();
	top = rect.bottom + 4;

	if ( top + menuHeight > window.innerHeight - 12 && rect.top > menuHeight + 12 ) {
		top = rect.top - menuHeight - 4;
	}

	$menu.css( {
		left: Math.max( 8, Math.min( rect.left, window.innerWidth - menuWidth - 8 ) ),
		top: Math.max( 8, top ),
		width: menuWidth
	} );

	$control.addClass( 'is-open' );
	$button.attr( 'aria-expanded', 'true' );
	}

	function initV4StudioSelectBehaviour() {
		var observer;

		// One set of document handlers per page, however many of its scripts carry this component.
		if ( document.documentElement.hasAttribute( 'data-v4studio-select-behaviour' ) ) {
			return;
		}

		document.documentElement.setAttribute( 'data-v4studio-select-behaviour', '' );

		$( document ).on( 'click', '[data-v4studio-select-control] .v4studio-select-button', function ( event ) {
			var $control = $( this ).closest( '[data-v4studio-select-control]' );

			event.preventDefault();
			event.stopPropagation();

			if ( $control.hasClass( 'is-open' ) ) {
				closeV4StudioSelectMenu();
				return;
			}

			openV4StudioSelectMenu( $control );
		} );

		$( document ).on( 'click', '[data-v4studio-select-menu] .v4studio-select-option', function ( event ) {
			var $option = $( this );
			var $select = $option.closest( '[data-v4studio-select-menu]' ).data( 'v4studioSelectSource' );

			event.preventDefault();

			if ( $select && $select.length ) {
				$select.val( $option.attr( 'data-value' ) ).trigger( 'change' );
				syncV4StudioSelectControl( $select );
			}

			closeV4StudioSelectMenu();
		} );

		$( document ).on( 'change', '.v4studio-native-select', function () {
			syncV4StudioSelectControl( this );
		} );

		/*
		 * Clicking a label must land on the control the operator can actually use.
		 *
		 * A label points at the native <select>, which after enhancement is visually hidden and
		 * out of the tab order, so the browser's own behaviour focused something invisible. This
		 * moves that focus to the custom trigger instead. It does NOT open the menu -- a label
		 * click is "go to this field", not "operate it" -- and it never touches the value.
		 *
		 * The guard matters for a WRAPPING label: the trigger is inside it, so a click on the
		 * trigger also counts as a label click, and handling both would fire focus and toggle in
		 * the same gesture. Clicks that originate inside the control or its menu are left alone
		 * for the trigger's own handler.
		 *
		 * So are clicks on any other control inside the label, such as a link, a button or a field
		 * beside the select: they do their own thing. Cancelling them stopped a link in a row's label
		 * from opening (fix list item 33: Card Lift's Background New/Edit link in Pro).
		 */
		$( document ).on( 'click', 'label', function ( event ) {
			if ( $( event.target ).closest( 'a[href], button, input, select, textarea, summary, [contenteditable="true"], [role="button"], [role="link"]', this ).length ) {
				return;
			}

			var $label = $( this );
			var forId = $label.attr( 'for' );
			var $select = forId
				? $( document.getElementById( forId ) )
				: $label.find( 'select.v4studio-native-select' ).first();
			var $button;

			if ( ! $select.length || ! $select.is( '.v4studio-native-select' ) ) {
				return;
			}

			if ( $( event.target ).closest( '[data-v4studio-select-control], [data-v4studio-select-menu]' ).length ) {
				return;
			}

			$button = $select.next( '[data-v4studio-select-control]' ).find( '.v4studio-select-button' );

			if ( ! $button.length || $button.prop( 'disabled' ) ) {
				return;
			}

			event.preventDefault();
			$button.trigger( 'focus' );
		} );

		$( document ).on( 'click', function ( event ) {
			if ( ! $( event.target ).closest( '[data-v4studio-select-control], [data-v4studio-select-menu]' ).length ) {
				closeV4StudioSelectMenu();
			}
		} );

		$( document ).on( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				closeV4StudioSelectMenu();
			}
		} );

		/*
		 * Keyboard, as the WAI-ARIA listbox pattern: while the menu is open, focus is on its options.
		 *
		 * On the trigger: Down, Up, Enter and Space open the menu on the chosen option; Home and End
		 * open it on the first or last; a typed character opens it on the next option starting with it.
		 * In the menu: Down and Up move (no wrap); Home, End, Page Up and Page Down jump to the ends;
		 * typed characters build a prefix (reset after a short pause) and move to the next match, and the
		 * same character again steps through the options that start with it; Enter and Space choose,
		 * through the same click as the mouse, so the native <select> stays the value and fires change;
		 * Escape closes and returns focus to the trigger (the handler above); Tab closes without choosing
		 * and moves on from the trigger.
		 */
		function focusV4StudioSelectOption( $menu, index ) {
			var $options = $menu.find( '.v4studio-select-option' );
			var menu = $menu[ 0 ];
			var option;

			if ( ! $options.length ) {
				return;
			}

			option = $options.get( Math.max( 0, Math.min( $options.length - 1, index ) ) );
			$options.attr( 'tabindex', '-1' );
			option.setAttribute( 'tabindex', '0' );
			option.focus( { preventScroll: true } );

			// The menu scrolls itself; scrolling the page would close it.
			if ( option.offsetTop < menu.scrollTop ) {
				menu.scrollTop = option.offsetTop;
			} else if ( option.offsetTop + option.offsetHeight > menu.scrollTop + menu.clientHeight ) {
				menu.scrollTop = option.offsetTop + option.offsetHeight - menu.clientHeight;
			}
		}

		function typeAheadV4StudioSelectIndex( $control, $options, key, from ) {
			var now = Date.now();
			var state = $control.data( 'v4studioTypeAhead' ) || { text: '', time: 0 };
			var text = ( now - state.time > 700 ? '' : state.text ) + key.toLowerCase();
			var search = text.split( '' ).every( function ( character ) {
				return character === text.charAt( 0 );
			} ) ? text.charAt( 0 ) : text;
			var count = $options.length;
			var start = 1 === search.length ? from + 1 : from;
			var labels = $options.map( function () {
				return $( this ).text().trim().toLowerCase();
			} ).get();
			var index;
			var step;

			$control.data( 'v4studioTypeAhead', { text: text, time: now } );

			for ( step = 0; step < count; step++ ) {
				index = ( ( start + step ) % count + count ) % count;

				if ( 0 === labels[ index ].indexOf( search ) ) {
					return index;
				}
			}

			return -1;
		}

		function openV4StudioSelectMenuOn( $control, where, key ) {
			var $button = $control.find( '.v4studio-select-button' );
			var $menu;
			var $options;
			var selected;
			var index;

			// A menu opened afresh starts a fresh typed prefix.
			if ( ! $control.hasClass( 'is-open' ) ) {
				$control.removeData( 'v4studioTypeAhead' );
				openV4StudioSelectMenu( $control );
			}

			$menu = $( '[data-v4studio-select-menu]' );
			$options = $menu.find( '.v4studio-select-option' );

			if ( ! $control.hasClass( 'is-open' ) || ! $options.length ) {
				return;
			}

			// The list takes the field's name.
			if ( $button.attr( 'aria-labelledby' ) ) {
				$menu.attr( 'aria-labelledby', $button.attr( 'aria-labelledby' ) );
			} else if ( $button.attr( 'aria-label' ) ) {
				$menu.attr( 'aria-label', $button.attr( 'aria-label' ) );
			}

			selected = Math.max( 0, $options.index( $options.filter( '.is-selected' ) ) );
			index = 'first' === where ? 0 : ( 'last' === where ? $options.length - 1 : selected );

			if ( 'type' === where ) {
				index = typeAheadV4StudioSelectIndex( $control, $options, key, selected );
				index = -1 === index ? selected : index;
			}

			focusV4StudioSelectOption( $menu, index );
		}

		$( document ).on( 'keydown', '[data-v4studio-select-control] .v4studio-select-button', function ( event ) {
			var $control = $( this ).closest( '[data-v4studio-select-control]' );
			var key = String( event.key || '' );

			if ( event.ctrlKey || event.metaKey || $( this ).prop( 'disabled' ) ) {
				return;
			}

			if ( 'ArrowDown' === key || 'ArrowUp' === key || 'Enter' === key || ' ' === key ) {
				event.preventDefault();
				openV4StudioSelectMenuOn( $control, 'selected' );
			} else if ( 'Home' === key || 'End' === key ) {
				event.preventDefault();
				openV4StudioSelectMenuOn( $control, 'Home' === key ? 'first' : 'last' );
			} else if ( 1 === key.length && ! event.altKey && /\S/.test( key ) ) {
				event.preventDefault();
				openV4StudioSelectMenuOn( $control, 'type', key );
			}
		} );

		$( document ).on( 'keydown', '[data-v4studio-select-menu] .v4studio-select-option', function ( event ) {
			var $menu = $( this ).closest( '[data-v4studio-select-menu]' );
			var $options = $menu.find( '.v4studio-select-option' );
			var $select = $menu.data( 'v4studioSelectSource' );
			var $control = $select && $select.length ? $select.next( '[data-v4studio-select-control]' ) : $();
			var index = $options.index( this );
			var key = String( event.key || '' );
			var match;

			if ( 'ArrowDown' === key || 'ArrowUp' === key ) {
				event.preventDefault();
				focusV4StudioSelectOption( $menu, index + ( 'ArrowDown' === key ? 1 : -1 ) );
			} else if ( 'Home' === key || 'End' === key || 'PageUp' === key || 'PageDown' === key ) {
				event.preventDefault();
				focusV4StudioSelectOption( $menu, 'Home' === key || 'PageUp' === key ? 0 : $options.length - 1 );
			} else if ( 'Tab' === key ) {
				$control.find( '.v4studio-select-button' ).trigger( 'focus' );
				closeV4StudioSelectMenu();
			} else if ( 1 === key.length && ' ' !== key && ! event.ctrlKey && ! event.metaKey && ! event.altKey ) {
				event.preventDefault();
				match = typeAheadV4StudioSelectIndex( $control.length ? $control : $menu, $options, key, index );

				if ( -1 !== match ) {
					focusV4StudioSelectOption( $menu, match );
				}
			}
		} );

		$( window ).on( 'resize scroll', closeV4StudioSelectMenu );

		if ( window.MutationObserver ) {
			observer = new MutationObserver( function ( mutations ) {
				mutations.forEach( function ( mutation ) {
					$( mutation.addedNodes ).each( function () {
						initV4StudioSelects( this );
					} );
				} );
			} );
			observer.observe( document.body, { childList: true, subtree: true } );
		}
	}

	function nonceForAction( action ) {
		return ( config.nonces || {} )[ action ];
	}

	function text( key, fallback ) {
		return ( config.i18n && config.i18n[ key ] ) || fallback;
	}

	function escapeHtml( value ) {
		return String( value ).replace( /[&<>"']/g, function ( match ) {
			return {
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#039;'
			}[ match ];
		} );
	}

	function post( action, data ) {
		return $.post( config.ajaxUrl, $.extend( { action: 'v4studio_' + action, nonce: nonceForAction( action ) }, data || {} ) );
	}

	function responseMessage( response, fallback ) {
		var data = response && response.data ? response.data : ( response && response.responseJSON && response.responseJSON.data ) || {};

		return data.message || fallback;
	}

	function clamp( value, min, max ) {
		value = parseFloat( value );

		if ( Number.isNaN( value ) ) {
			value = min;
		}

		return Math.max( min, Math.min( max, value ) );
	}

	function updateMeasureOverflowState( $control ) {
	var $track = $control.find( ".v4studio-clamp-bar-wrap" ).first();
	var $input = $control.find( ".v4studio-clamp-input" ).first();
	var storedValue = $control.attr( "data-v4studio-measure-value" );
	var value = $input.length ? parseFloat( $input.val() ) : parseFloat( storedValue );
	var trackWidth = $track[ 0 ] ? $track[ 0 ].getBoundingClientRect().width : 0;

	$control.toggleClass( "is-overflowing", ! Number.isNaN( value ) && trackWidth > 0 && value > trackWidth + 0.5 );
	}

	/*
	 * Layout Width: a bar wider than its row says by how much, on hover. Set as the pointer arrives (before the
	 * tooltip, which listens on document, reads it), so updateMeasureOverflowState() needs no change.
	 */
	function widthTrackTooltip() {
		var $track = $( this );
		var $control = $track.find( ".v4studio-measure-control" ).first();
		var $input = $control.find( ".v4studio-clamp-input" ).first();
		var value = $input.length ? parseFloat( $input.val() ) : parseFloat( $control.attr( "data-v4studio-measure-value" ) );

		if ( $control.hasClass( "is-overflowing" ) && ! Number.isNaN( value ) ) {
			$track.attr( "data-tooltip", text( "widerThanScreen", "Wider than this screen: %dpx" ).replace( "%d", Math.round( value ) ) );
		} else {
			$track.removeAttr( "data-tooltip" );
		}
	}

	function refreshMeasureOverflowStates() {
		$( ".v4studio-measure-control" ).each( function () {
			updateMeasureOverflowState( $( this ) );
		} );
	}

	function initMeasureOverflowStates() {
		var $root = $( ".v4studio-wrap" ).first();
		var observer;

		if ( ! $root.length || $root.data( "v4studioMeasureOverflowReady" ) ) {
			refreshMeasureOverflowStates();
			return;
		}

		$root.data( "v4studioMeasureOverflowReady", true );
		refreshMeasureOverflowStates();
		$( window ).on( "resize.v4studioMeasureOverflow", refreshMeasureOverflowStates );
		$( document ).on( "input.v4studioMeasureOverflow change.v4studioMeasureOverflow", ".v4studio-measure-control .v4studio-clamp-input", function () {
			updateMeasureOverflowState( $( this ).closest( ".v4studio-measure-control" ) );
		} );

		if ( window.MutationObserver ) {
			observer = new window.MutationObserver( refreshMeasureOverflowStates );
			observer.observe( $root[ 0 ], { childList: true, subtree: true } );
		}
	}

	/* ---------------------------------------------------------------- *
	 * Tokens
	 *
	 * Seven generators in an accordion on the left; the open one's table of values is shown on
	 * the right. Every table item is a typed model ({kind:'size', mode:'fluid', min, max} and so
	 * on), compared against the stored model from v4studioTokens.variableRows. Add to Variables
	 * sends the changed items of one section, Add All To Variables every changed item, as typed rows to
	 * save_variables, which builds and checks each value on the server. No CSS is posted.
	 *
	 * The palette, type-scale, spacing and radius maths follow V4 Studio's Color Palette and
	 * Fluid Scale tools. Images for the palette are read in the browser with a canvas and are
	 * never uploaded. Font previews use only fonts the browser already has, plus Elementor
	 * custom fonts served from this site; nothing here loads a font from another host.
	 * ---------------------------------------------------------------- */

	var SECTION_KEYS = [ 'palette', 'type', 'fonts', 'spacing', 'size', 'layout', 'radius', 'aliases' ];
	var FIXED_UNITS = [ 'px', 'rem', 'em', '%', 'vw', 'vh' ];
	var GENERICS = [ 'sans-serif', 'serif', 'monospace', 'cursive', 'system-ui' ];
	var TYPE_STEPS = {
		'--text-display': 7,
		'--text-heading-xl': 6,
		'--text-heading-lg': 5,
		'--text-heading-md': 4,
		'--text-heading-sm': 3,
		'--text-heading-xs': 2,
		'--text-body-3xl': 1.75,
		'--text-body-2xl': 1.5,
		'--text-body-xl': 1.25,
		'--text-body-lg': 1,
		'--text-body': 0,
		'--text-body-sm': -1,
		'--text-caption': -2,
		'--text-fine': -3
	};
	var SCALE_MULTIPLIERS = {
		spacing: { '--space-3xs': 0.3, '--space-2xs': 0.4, '--space-xs': 0.5, '--space-sm': 1, '--space-md': 2, '--space-lg': 3, '--space-xl': 4, '--space-2xl': 5, '--space-3xl': 6 },
		radius: { '--radius-xs': 0.5, '--radius-sm': 0.75, '--radius-md': 1, '--radius-lg': 1.5, '--radius-xl': 2, '--radius-2xl': 3, '--radius-3xl': 4 }
	};
	var COLOR_GROUPS = [
		{ label: 'Brand Colors', title: __( 'Brand Colors', 'v4studio' ), tokens: [ '--color-primary', '--color-secondary', '--color-tertiary', '--color-accent' ] },
		{ label: 'Brand Colors Dark', title: __( 'Brand Colors Dark', 'v4studio' ), tokens: [ '--color-primary-dark', '--color-secondary-dark', '--color-tertiary-dark', '--color-accent-dark' ] },
		{ label: 'Brand Colors Light', title: __( 'Brand Colors Light', 'v4studio' ), tokens: [ '--color-primary-light', '--color-secondary-light', '--color-tertiary-light', '--color-accent-light' ] },
		{ label: 'Text Colors', title: __( 'Text Colors', 'v4studio' ), tokens: [ '--color-heading-dark', '--color-body-dark', '--color-heading-light', '--color-body-light' ] },
		{ label: 'Background Colors', title: __( 'Background Colors', 'v4studio' ), tokens: [ '--color-background-light', '--color-background-lighter', '--color-background-dark', '--color-background-darker' ] },
		{ label: 'Surface Colors', title: __( 'Surface Colors', 'v4studio' ), tokens: [ '--color-surface-light', '--color-surface-lighter', '--color-surface-dark', '--color-surface-darker' ] },
		{ label: 'Border Colors', title: __( 'Border Colors', 'v4studio' ), tokens: [ '--color-border-light', '--color-border-lighter', '--color-border-dark', '--color-border-darker' ] },
		{ label: 'Neutral Colors', title: __( 'Neutral Colors', 'v4studio' ), tokens: [ '--color-neutral-white', '--color-neutral-lightgray', '--color-neutral-black', '--color-neutral-darkgray' ] },
		{ label: 'Transparency Colors', title: __( 'Transparency Colors', 'v4studio' ), tokens: [ '--color-transparent', '--color-overlay', '--color-backdrop', '--color-glass' ] },
		{ label: 'Status Colors', title: __( 'Status Colors', 'v4studio' ), tokens: [ '--color-success', '--color-warning', '--color-error', '--color-info' ] },
		{ label: 'Status Colors Light', title: __( 'Status Colors Light', 'v4studio' ), tokens: [ '--color-success-light', '--color-warning-light', '--color-error-light', '--color-info-light' ] }
	];
	/*
	 * The colours a generated palette replaces: the brand colours, their Dark and Light partners,
	 * and the text, background, surface and border colours tinted from the primary. Status,
	 * neutral and transparency colours are kept as they are, so a new palette never resets a
	 * status colour someone chose.
	 */
	var GENERATED_COLORS = COLOR_GROUPS.slice( 0, 7 ).reduce( function ( names, group ) {
		return names.concat( group.tokens );
	}, [] );
	var CURATED_PALETTES = [
		[ '#decb6d', '#c37d59', '#965343', '#443122' ],
		[ '#18237c', '#8f86bd', '#cfbbf8', '#f9f3ff' ],
		[ '#ef8a56', '#24303c', '#afa685', '#efcd8d' ],
		[ '#d3b583', '#452b2c', '#692f3b', '#9f463e' ],
		[ '#5ca7fa', '#243853', '#2e5274', '#1a253b' ],
		[ '#f19c2f', '#e04c32', '#252d51', '#9ebe7f' ],
		[ '#f3825a', '#506197', '#2e3b68', '#f3d78d' ],
		[ '#f31635', '#0e0a3c', '#6c654b', '#fdb05e' ],
		[ '#93abb7', '#dcfafc', '#bbdadd', '#536068' ],
		[ '#ff7125', '#185661', '#ffeacd', '#6c2416' ],
		[ '#d94a28', '#d0d0aa', '#413b2d', '#7c7968' ],
		[ '#bfa886', '#e4f7a6', '#8f8f69', '#3b2a32' ],
		[ '#b01d30', '#c6525f', '#3a171e', '#85161f' ],
		[ '#fec05b', '#433765', '#189398', '#1b5972' ],
		[ '#e0be81', '#283e32', '#0f7545', '#b4a97b' ],
		[ '#ee8e52', '#255796', '#bb6738', '#4b2e1e' ],
		[ '#db6e59', '#36384f', '#75aa90', '#efc589' ],
		[ '#c75137', '#edc085', '#f3dfad', '#cecfd3' ],
		[ '#71968e', '#adfed5', '#8ec4ac', '#3e4032' ],
		[ '#e95f54', '#91b8b3', '#f1eeb7', '#33c2be' ],
		[ '#68819f', '#1d283c', '#385269', '#ede8d4' ],
		[ '#6ec6d0', '#135257', '#3d9795', '#227070' ],
		[ '#f19c2f', '#e04c32', '#252d51', '#9ebe7f' ],
		[ '#6ca592', '#a1fbb3', '#81d18a', '#244f3b' ],
		[ '#737862', '#4f4432', '#9ca495', '#cbd8d1' ],
		[ '#17a8d4', '#0b3155', '#14719a', '#0b3c77' ],
		[ '#fdf75b', '#5e1413', '#9a3916', '#ce7d3b' ],
		[ '#cf2041', '#157170', '#1db6b1', '#cff2da' ],
		[ '#25397e', '#130c40', '#9ec9cf', '#bae3d3' ],
		[ '#fab16d', '#c34920', '#b24318', '#832116' ],
		[ '#3dcdb4', '#fffff2', '#6f1e87', '#d85946' ],
		[ '#fd5342', '#0c9e6f', '#d2ee9a', '#efb875' ],
		[ '#e31b35', '#a63a20', '#6b1e18', '#371f13' ],
		[ '#1b8966', '#144252', '#7dcf91', '#c0d4b9' ],
		[ '#294171', '#c5f3a8', '#b1cc99', '#747f93' ],
		[ '#bbe776', '#2c6030', '#1c4849', '#f1ffc4' ],
		[ '#498d68', '#9aab8b', '#b7bca5', '#34483f' ],
		[ '#989d75', '#dfe2a9', '#ecedc1', '#0e546e' ],
		[ '#f3cd4e', '#193f92', '#d62b5f', '#e8e8d0' ],
		[ '#fe9b3d', '#d1e5b4', '#44979d', '#2a466b' ],
		[ '#e67f52', '#be4741', '#a22825', '#75161e' ],
		[ '#eb6363', '#3e4e68', '#4ede98', '#50c39c' ],
		[ '#ff2d5e', '#2ebcae', '#f5f6f8', '#249beb' ],
		[ '#f9a744', '#83274c', '#227875', '#6accd9' ],
		[ '#ef4b32', '#4b2727', '#f2dab4', '#168a89' ],
		[ '#49ffac', '#47a87b', '#367f64', '#4b625a' ],
		[ '#8d3d32', '#e7f3cf', '#d6d3a8', '#c38576' ],
		[ '#fdf75b', '#5e1413', '#9a3916', '#ce7d3b' ],
		[ '#e54539', '#323639', '#3a7ebb', '#3eb29b' ],
		[ '#1ad562', '#102418', '#093f1f', '#0d803f' ],
		[ '#6696a4', '#f2e4bd', '#96b9b2', '#655e87' ],
		[ '#1e6787', '#202451', '#1c3462', '#105074' ],
		[ '#ff5e70', '#2e0959', '#a9eae4', '#623b4e' ],
		[ '#f4d771', '#465c5a', '#51a8b1', '#9bc07b' ],
		[ '#1a567a', '#b8d0da', '#d7e6eb', '#436499' ],
		[ '#febb48', '#15d197', '#1f909e', '#ea3e66' ],
		[ '#e47e2a', '#06352f', '#e9e1ee', '#4e1343' ],
		[ '#f79b34', '#ffcd52', '#4a8032', '#134017' ],
		[ '#ad535f', '#31223f', '#6a4355', '#e6c6bb' ],
		[ '#669875', '#3a5b7e', '#383967', '#42324c' ],
		[ '#f2a249', '#88b7a7', '#5e4133', '#9b1a36' ],
		[ '#2c4152', '#10171f', '#1b2638', '#c5c2d5' ],
		[ '#387c53', '#7ab49c', '#b7d8fb', '#b8d1b4' ],
		[ '#9f9f55', '#787564', '#39385a', '#1a2926' ],
		[ '#0e6e84', '#3c8f7b', '#b4d2ba', '#e5d381' ],
		[ '#a4adbc', '#264355', '#ffedcf', '#fdbc94' ],
		[ '#ff5e70', '#fffbf8', '#a9eae4', '#623b4e' ],
		[ '#b97f57', '#e2a391', '#c66e64', '#404e5b' ],
		[ '#ab95c3', '#391e2d', '#623f60', '#e7d1d3' ],
		[ '#0f4283', '#3871a6', '#779ac4', '#d6e0ea' ],
		[ '#a591ac', '#3c0f12', '#563339', '#784f61' ],
		[ '#f89446', '#66171a', '#283957', '#106347' ],
		[ '#198dfa', '#106199', '#fdb348', '#d11351' ],
		[ '#17b2ea', '#20b652', '#12465e', '#fbfaff' ],
		[ '#5671d8', '#14318f', '#3e67bf', '#89acee' ],
		[ '#9d8d7e', '#61616b', '#fcb7b0', '#2d464d' ],
		[ '#608574', '#9abbaa', '#c6dfdb', '#e7f3f3' ],
		[ '#3569fa', '#d92435', '#fdc24a', '#e3e5e2' ],
		[ '#d46a38', '#d58e56', '#5b3a31', '#d0cf99' ],
		[ '#e92148', '#f6d65f', '#bbe6b8', '#06182e' ],
		[ '#262f8c', '#6b9bb2', '#aecfc4', '#effdc2' ],
		[ '#498d68', '#b7bca5', '#9aab8b', '#34483f' ],
		[ '#79737d', '#bacdc7', '#a5b7b7', '#959a9e' ],
		[ '#23fc8b', '#30312b', '#313a35', '#395350' ],
		[ '#e4dd4f', '#34342c', '#444756', '#5376b0' ],
		[ '#ff5e70', '#fffbf8', '#a9eae4', '#623b4e' ],
		[ '#c9553c', '#443122', '#d7b063', '#c9df7d' ],
		[ '#edc031', '#115c7b', '#1595b8', '#feeecc' ],
		[ '#e95f54', '#f1eeb7', '#91b8b3', '#e2e8dc' ],
		[ '#b70815', '#668276', '#f1cf88', '#820b0f' ],
		[ '#669f96', '#396e80', '#95ba9b', '#c8dbbd' ],
		[ '#b8794e', '#522a22', '#7d4e34', '#d4ab95' ],
		[ '#e67f52', '#be4741', '#a22825', '#75161e' ],
		[ '#328480', '#235f67', '#f1dabb', '#d9b6a0' ],
		[ '#608468', '#a1ccb1', '#d4fff5', '#b2f3d5' ],
		[ '#3988c1', '#275881', '#142535', '#182c44' ],
		[ '#15d197', '#254b70', '#ea3e66', '#feca65' ],
		[ '#608468', '#a1ccb1', '#d4fff5', '#b2f3d5' ],
		[ '#6f2826', '#194953', '#136f6a', '#d1c2a3' ],
		[ '#39d0c9', '#68f599', '#1aa68c', '#473328' ]
	];

	var tokens = {
		rows: [],
		revision: '',
		sections: {},
		saving: false,
		dirty: false,
		ready: false,
		typeDevice: 'desktop',
		lastRandom: -1
	};

	function roundTo( value, decimals ) {
		var multiplier = Math.pow( 10, undefined === decimals ? 2 : decimals );

		return Math.round( parseFloat( value ) * multiplier ) / multiplier;
	}

	function formatNumber( value ) {
		return String( roundTo( value, 2 ) );
	}

	/* A copy of a model; null stays null (a shipped layout width missing from the source has none). */
	function cloneModel( model ) {
		return model ? $.extend( {}, model ) : null;
	}

	/* ---- Colour maths (as in V4 Studio's Color Palette tool) ---- */

	function normalizeHue( value ) {
		var hue = value % 360;

		return hue < 0 ? hue + 360 : hue;
	}

	function hexToRgb( hex ) {
		var value = String( hex ).replace( '#', '' );

		return {
			r: parseInt( value.substring( 0, 2 ), 16 ),
			g: parseInt( value.substring( 2, 4 ), 16 ),
			b: parseInt( value.substring( 4, 6 ), 16 )
		};
	}

	function rgbToHsla( r, g, b, a ) {
		r = clamp( r, 0, 255 ) / 255;
		g = clamp( g, 0, 255 ) / 255;
		b = clamp( b, 0, 255 ) / 255;

		var max = Math.max( r, g, b );
		var min = Math.min( r, g, b );
		var h = 0;
		var s = 0;
		var l = ( max + min ) / 2;
		var d = max - min;

		if ( d ) {
			s = l > 0.5 ? d / ( 2 - max - min ) : d / ( max + min );

			switch ( max ) {
				case r:
					h = ( g - b ) / d + ( g < b ? 6 : 0 );
					break;
				case g:
					h = ( b - r ) / d + 2;
					break;
				default:
					h = ( r - g ) / d + 4;
					break;
			}

			h *= 60;
		}

		return {
			h: normalizeHue( h ),
			s: clamp( s * 100, 0, 100 ),
			l: clamp( l * 100, 0, 100 ),
			a: clamp( a, 0, 1 )
		};
	}

	function hslToRgb( h, s, l ) {
		h = normalizeHue( h );
		s = clamp( s, 0, 100 );
		l = clamp( l, 0, 100 );
		s /= 100;
		l /= 100;

		var c = ( 1 - Math.abs( 2 * l - 1 ) ) * s;
		var x = c * ( 1 - Math.abs( ( h / 60 ) % 2 - 1 ) );
		var m = l - c / 2;
		var r = 0;
		var g = 0;
		var b = 0;

		if ( h < 60 ) {
			r = c;
			g = x;
		} else if ( h < 120 ) {
			r = x;
			g = c;
		} else if ( h < 180 ) {
			g = c;
			b = x;
		} else if ( h < 240 ) {
			g = x;
			b = c;
		} else if ( h < 300 ) {
			r = x;
			b = c;
		} else {
			r = c;
			b = x;
		}

		return {
			r: ( r + m ) * 255,
			g: ( g + m ) * 255,
			b: ( b + m ) * 255
		};
	}

	function rgbToHex( r, g, b ) {
		return '#' + [ r, g, b ].map( function ( channel ) {
			var hex = Math.max( 0, Math.min( 255, Math.round( channel ) ) ).toString( 16 );

			return 1 === hex.length ? '0' + hex : hex;
		} ).join( '' );
	}

	function hslToHex( h, s, l ) {
		var rgb = hslToRgb( h, s, l );

		return rgbToHex( rgb.r, rgb.g, rgb.b );
	}

	function normalizeHexColor( value ) {
		var hex = String( value || '' ).trim();

		if ( ! hex ) {
			return '';
		}

		if ( '#' !== hex.charAt( 0 ) ) {
			hex = '#' + hex;
		}

		if ( /^#[0-9a-f]{3}$/i.test( hex ) ) {
			hex = '#' + hex.charAt( 1 ) + hex.charAt( 1 ) + hex.charAt( 2 ) + hex.charAt( 2 ) + hex.charAt( 3 ) + hex.charAt( 3 );
		}

		return /^#[0-9a-f]{6}$/i.test( hex ) ? hex.toLowerCase() : '';
	}

	function hexToHsla( value ) {
		var hex = normalizeHexColor( value );
		var rgb;

		if ( ! hex ) {
			return null;
		}

		rgb = hexToRgb( hex );

		return rgbToHsla( rgb.r, rgb.g, rgb.b, 1 );
	}

	function setColorTone( hsla, lightness ) {
		return { h: hsla.h, s: clamp( hsla.s, 0, 100 ), l: clamp( lightness, 0, 100 ), a: hsla.a };
	}

	function setColorSaturationAndTone( hsla, saturation, lightness ) {
		return { h: hsla.h, s: clamp( saturation, 0, 100 ), l: clamp( lightness, 0, 100 ), a: hsla.a };
	}

	function hueDistance( a, b ) {
		var diff = Math.abs( normalizeHue( a ) - normalizeHue( b ) );

		return Math.min( diff, 360 - diff );
	}

	function contrastRatio( first, second ) {
		var luminances = [ first, second ].map( function ( value ) {
			var rgb = hexToRgb( value );
			var channels = [ rgb.r, rgb.g, rgb.b ].map( function ( channel ) {
				var unit = clamp( channel, 0, 255 ) / 255;

				return unit <= 0.04045 ? unit / 12.92 : Math.pow( ( unit + 0.055 ) / 1.055, 2.4 );
			} );

			return 0.2126 * channels[ 0 ] + 0.7152 * channels[ 1 ] + 0.0722 * channels[ 2 ];
		} );

		return ( Math.max( luminances[ 0 ], luminances[ 1 ] ) + 0.05 ) / ( Math.min( luminances[ 0 ], luminances[ 1 ] ) + 0.05 );
	}

	/*
	 * A brand colour's Dark partner reads on a light page, its Light partner on a dark one. The
	 * partner keeps the hue and saturation, starts 15 lightness points away and keeps going until
	 * it reaches 4.5:1 as text. The Dark partner is measured against Surface Light (#e8e9ed), the
	 * darkest of the shipped light grounds, so it reaches 4.5:1 on every one of them (1.1.0; it was
	 * measured against white, which left it below 4.5:1 on the grey grounds).
	 */
	function brandPartner( value, direction ) {
		var hsla = hexToHsla( value );
		var step = 'light' === direction ? 1 : -1;
		var ground = 'light' === direction ? '#121317' : '#e8e9ed';
		var lightness;
		var hex;

		if ( ! hsla ) {
			return '';
		}

		lightness = clamp( hsla.l + ( step * 15 ), 0, 100 );
		hex = hslToHex( hsla.h, hsla.s, lightness );

		while ( lightness > 0 && lightness < 100 && contrastRatio( hex, ground ) < 4.5 ) {
			lightness += step;
			hex = hslToHex( hsla.h, hsla.s, lightness );
		}

		return hex;
	}

	function tintedNeutral( primary, source ) {
		return { h: primary.h, s: clamp( primary.s * 0.14, 4, 16 ), l: source.l, a: 1 };
	}

	function findDistinctByHue( colors, used, minHueDistance ) {
		var candidates = colors.slice().sort( function ( a, b ) {
			return b.hsla.s - a.hsla.s;
		} );

		for ( var i = 0; i < candidates.length; i++ ) {
			if ( used.every( function ( item ) {
				return hueDistance( candidates[i].hsla.h, item.hsla.h ) >= minHueDistance;
			} ) ) {
				return candidates[i];
			}
		}

		return null;
	}

	/* Brand, partner and tinted neutral colours from a set of colours, as {name: hex}. */
	function semanticColors( colors, preferredPrimary ) {
		var vibrant;
		var remaining;
		var secondary;
		var tertiary;
		var accent;
		var light;
		var dark;
		var neutralDark;
		var neutralLight;
		var values = {};

		if ( ! colors.length ) {
			return values;
		}

		vibrant = preferredPrimary && -1 !== colors.indexOf( preferredPrimary )
			? preferredPrimary
			: colors.slice().sort( function ( a, b ) {
				return ( b.hsla.s * ( 1 - Math.abs( b.hsla.l - 52 ) / 100 ) ) - ( a.hsla.s * ( 1 - Math.abs( a.hsla.l - 52 ) / 100 ) );
			} )[ 0 ];
		remaining = colors.filter( function ( color ) { return color !== vibrant; } );
		secondary = findDistinctByHue( remaining, [ vibrant ], 45 ) || remaining[ 0 ] || vibrant;
		remaining = remaining.filter( function ( color ) { return color !== secondary; } );
		tertiary = findDistinctByHue( remaining, [ vibrant, secondary ], 35 ) || remaining[ 0 ] || secondary;
		remaining = remaining.filter( function ( color ) { return color !== tertiary; } );
		accent = findDistinctByHue( remaining, [ vibrant, secondary, tertiary ], 25 ) || remaining[ 0 ] || tertiary;
		light = colors.slice().sort( function ( a, b ) { return b.hsla.l - a.hsla.l; } )[ 0 ];
		dark = colors.slice().sort( function ( a, b ) { return a.hsla.l - b.hsla.l; } )[ 0 ];
		neutralDark = tintedNeutral( vibrant.hsla, dark.hsla );
		neutralLight = tintedNeutral( vibrant.hsla, light.hsla );

		[
			[ '--color-primary', vibrant.hsla ],
			[ '--color-secondary', secondary.hsla ],
			[ '--color-tertiary', tertiary.hsla ],
			[ '--color-accent', accent.hsla ],
			[ '--color-heading-dark', setColorTone( neutralDark, 8 ) ],
			[ '--color-heading-light', setColorTone( neutralLight, 98 ) ],
			[ '--color-body-dark', setColorSaturationAndTone( neutralDark, 5, 20 ) ],
			[ '--color-body-light', setColorSaturationAndTone( neutralDark, 5, 70 ) ],
			[ '--color-background-light', setColorTone( neutralLight, 95 ) ],
			[ '--color-background-lighter', setColorTone( neutralLight, 97 ) ],
			[ '--color-background-dark', setColorTone( neutralDark, 8 ) ],
			[ '--color-background-darker', setColorTone( neutralDark, 5 ) ],
			[ '--color-surface-light', setColorTone( neutralLight, 92 ) ],
			[ '--color-surface-lighter', setColorTone( neutralLight, 99 ) ],
			[ '--color-surface-dark', setColorTone( neutralDark, 16 ) ],
			[ '--color-surface-darker', setColorTone( neutralDark, 12 ) ],
			[ '--color-border-light', setColorTone( neutralLight, 84 ) ],
			[ '--color-border-lighter', setColorTone( neutralLight, 88 ) ],
			[ '--color-border-dark', setColorTone( neutralDark, 20 ) ],
			[ '--color-border-darker', setColorTone( neutralDark, 15 ) ]
		].forEach( function ( pair ) {
			values[ pair[ 0 ] ] = hslToHex( pair[ 1 ].h, pair[ 1 ].s, pair[ 1 ].l );
		} );

		[ '--color-primary', '--color-secondary', '--color-tertiary', '--color-accent' ].forEach( function ( name ) {
			values[ name + '-dark' ] = brandPartner( values[ name ], 'dark' );
			values[ name + '-light' ] = brandPartner( values[ name ], 'light' );
		} );

		return values;
	}

	function harmonyColors( primary, harmony ) {
		var base = { h: normalizeHue( primary.h ), s: clamp( primary.s, 0, 100 ), l: clamp( primary.l, 0, 100 ), a: 1 };
		var create = function ( hueOffset, saturation, lightness ) {
			return {
				h: normalizeHue( base.h + hueOffset ),
				s: clamp( undefined === saturation ? base.s : saturation, 0, 100 ),
				l: clamp( undefined === lightness ? base.l : lightness, 0, 100 ),
				a: 1
			};
		};

		switch ( harmony ) {
			case 'monochromatic':
				return [
					create( 0 ),
					create( 0, Math.max( 18, base.s * 0.72 ), Math.min( 88, base.l + 20 ) ),
					create( 0, Math.min( 100, base.s * 1.08 ), Math.max( 12, base.l - 18 ) ),
					create( 0, Math.min( 100, base.s * 1.18 ), base.l >= 55 ? Math.max( 14, base.l - 34 ) : Math.min( 86, base.l + 34 ) )
				];
			case 'complementary':
				return [ create( 0 ), create( 180 ), create( 0, base.s * 0.72, Math.min( 86, base.l + 20 ) ), create( 180, Math.min( 100, base.s * 1.08 ), Math.max( 16, base.l - 14 ) ) ];
			case 'split-complementary':
				return [ create( 0 ), create( 150 ), create( 210 ), create( 180 ) ];
			case 'triadic':
				return [ create( 0 ), create( 120 ), create( 240 ), create( 180 ) ];
			case 'tetradic':
				return [ create( 0 ), create( 90 ), create( 180 ), create( 270 ) ];
			default:
				return [ create( 0 ), create( -30 ), create( 30 ), create( 60 ) ];
		}
	}

	function paletteFromHarmony( hex, harmony ) {
		var primary = hexToHsla( hex );
		var colors;
		var values;
		var brand = [ '--color-primary', '--color-secondary', '--color-tertiary', '--color-accent' ];

		if ( ! primary ) {
			return null;
		}

		colors = harmonyColors( primary, harmony );
		values = semanticColors( colors.map( function ( hsla ) {
			return { hsla: hsla };
		} ) );

		// The harmony decides the four brand colours exactly, whatever order the semantic pass chose.
		brand.forEach( function ( name, index ) {
			values[ name ] = hslToHex( colors[ index ].h, colors[ index ].s, colors[ index ].l );
			values[ name + '-dark' ] = brandPartner( values[ name ], 'dark' );
			values[ name + '-light' ] = brandPartner( values[ name ], 'light' );
		} );

		return values;
	}

	function quantizeChannel( value ) {
		return Math.round( value / 24 ) * 24;
	}

	function colorDistance( a, b ) {
		return Math.sqrt( Math.pow( a.r - b.r, 2 ) + Math.pow( a.g - b.g, 2 ) + Math.pow( a.b - b.b, 2 ) );
	}

	/* The image's most characteristic colours, read from a small canvas copy in the browser. */
	function colorsFromImage( image, count ) {
		var canvas = document.createElement( 'canvas' );
		var context = canvas.getContext( '2d', { willReadFrequently: true } );
		var scale = Math.min( 1, 160 / Math.max( image.width, image.height ) );
		var buckets = {};
		var colors = [];
		var picked = [];
		var data;
		var i;

		canvas.width = Math.max( 1, Math.round( image.width * scale ) );
		canvas.height = Math.max( 1, Math.round( image.height * scale ) );
		context.drawImage( image, 0, 0, canvas.width, canvas.height );
		data = context.getImageData( 0, 0, canvas.width, canvas.height ).data;

		for ( i = 0; i < data.length; i += 16 ) {
			var key;

			if ( data[ i + 3 ] < 128 ) {
				continue;
			}

			key = quantizeChannel( data[ i ] ) + ',' + quantizeChannel( data[ i + 1 ] ) + ',' + quantizeChannel( data[ i + 2 ] );
			buckets[ key ] = buckets[ key ] || { r: 0, g: 0, b: 0, count: 0 };
			buckets[ key ].r += data[ i ];
			buckets[ key ].g += data[ i + 1 ];
			buckets[ key ].b += data[ i + 2 ];
			buckets[ key ].count++;
		}

		Object.keys( buckets ).forEach( function ( key ) {
			var bucket = buckets[ key ];
			var rgb = { r: bucket.r / bucket.count, g: bucket.g / bucket.count, b: bucket.b / bucket.count };
			var hsla = rgbToHsla( rgb.r, rgb.g, rgb.b, 1 );

			colors.push( { r: rgb.r, g: rgb.g, b: rgb.b, hsla: hsla, score: bucket.count * ( 0.25 + hsla.s / 100 ) * ( 1 - Math.abs( hsla.l - 52 ) / 120 ) } );
		} );

		colors.sort( function ( a, b ) {
			return b.score - a.score;
		} );

		colors.forEach( function ( color ) {
			if ( picked.length < count && picked.every( function ( existing ) {
				return colorDistance( color, existing ) > 54;
			} ) ) {
				picked.push( color );
			}
		} );

		return picked.length ? picked : colors.slice( 0, count );
	}

	function randomPalette() {
		var index = Math.floor( Math.random() * CURATED_PALETTES.length );
		var colors;

		if ( CURATED_PALETTES.length > 1 && index === tokens.lastRandom ) {
			index = ( index + 1 ) % CURATED_PALETTES.length;
		}

		tokens.lastRandom = index;
		colors = CURATED_PALETTES[ index ].map( function ( hex ) {
			var rgb = hexToRgb( hex );

			return { r: rgb.r, g: rgb.g, b: rgb.b, hsla: rgbToHsla( rgb.r, rgb.g, rgb.b, 1 ) };
		} );

		return semanticColors( colors, colors[ 0 ] );
	}

	/* ---- Models ---- */

	function isFluid( model ) {
		return model && 'size' === model.kind && 'fluid' === model.mode;
	}

	function isFixed( model ) {
		return model && 'size' === model.kind && 'fixed' === model.mode;
	}

	/* A size written as an expression, such as clamp(), min(), max(), calc() or var(); it is edited as text. */
	function isExpression( model ) {
		return model && 'size' === model.kind && 'expression' === model.mode;
	}

	/* A value edited in a text field: an expression size or a plain number. */
	function isTextValue( model ) {
		return isExpression( model ) || ( !! model && 'number' === model.kind );
	}

	/*
	 * The View Port: the screen widths, in px, where a fluid size reaches its min and its max. A model
	 * names it (vmin, vmax) only when it is not the default 320-1440 px, as the server describes it.
	 */
	var VIEWPORT = { min: 320, max: 1440, lowest: 200, highest: 3840, gap: 100 };

	function viewportOf( model ) {
		return { min: model && model.vmin ? model.vmin : VIEWPORT.min, max: model && model.vmax ? model.vmax : VIEWPORT.max };
	}

	function withViewport( model, range ) {
		if ( range && ( range.min !== VIEWPORT.min || range.max !== VIEWPORT.max ) ) {
			model.vmin = range.min;
			model.vmax = range.max;
		} else {
			delete model.vmin;
			delete model.vmax;
		}

		return model;
	}

	/* Whole px from 200 to 3840, the larger at least 100 px above the smaller (Design_Token_Value::viewport()). */
	function isViewport( min, max ) {
		return Number.isInteger( min ) && Number.isInteger( max ) && min >= VIEWPORT.lowest && max <= VIEWPORT.highest && max - min >= VIEWPORT.gap;
	}

	function isEditable( model ) {
		return !! model && ( 'color' === model.kind || 'font' === model.kind || 'alias' === model.kind || isFluid( model ) || isFixed( model ) || isTextValue( model ) );
	}

	function sameModel( a, b ) {
		if ( ! a || ! b || a.kind !== b.kind ) {
			return a === b;
		}

		switch ( a.kind ) {
			case 'color':
				return String( a.value ).trim().toLowerCase() === String( b.value ).trim().toLowerCase();
			case 'font':
				return a.family === b.family && a.generic === b.generic;
			case 'alias':
				return a.target === b.target;
			case 'size':
				if ( a.mode !== b.mode ) {
					return false;
				}

				if ( 'fluid' === a.mode ) {
					return Math.abs( a.min - b.min ) < 0.005 && Math.abs( a.max - b.max ) < 0.005
						&& viewportOf( a ).min === viewportOf( b ).min && viewportOf( a ).max === viewportOf( b ).max;
				}

				if ( 'fixed' === a.mode ) {
					return a.unit === b.unit && Math.abs( a.number - b.number ) < 0.00005;
				}

				return String( a.value ).trim() === String( b.value ).trim();
		}

		return String( a.value ).trim() === String( b.value ).trim();
	}

	function isChanged( item ) {
		// A font added on the screen and then deleted is a change too (the save deletes it).
		return !! item.deleted || ( isEditable( item.value ) && ! sameModel( item.value, item.stored ) );
	}

	/* The fingerprint of what Elementor held when the page loaded, so the save is refused if it changed since. */
	function withLive( row, item ) {
		if ( 'string' === typeof item.live ) {
			row.live = item.live;
		}

		return row;
	}

	/* The typed row save_variables expects for one item. */
	function itemRow( item ) {
		var model = item.value;

		if ( item.deleted ) {
			return withLive( { op: 'delete', name: item.name }, item );
		}

		// A shipped token missing from the source (listed with no model) is added back.
		var row = withLive( { op: item.stored ? 'set' : 'add', name: item.name, kind: model.kind }, item );

		if ( 'alias' === model.kind ) {
			row.target = model.target;
		} else if ( isFluid( model ) ) {
			row.mode = 'fluid';
			row.min = roundTo( model.min, 2 );
			row.max = roundTo( model.max, 2 );

			if ( model.vmin ) {
				row.vmin = model.vmin;
				row.vmax = model.vmax;
			}
		} else if ( isFixed( model ) ) {
			row.mode = 'fixed';
			row.number = roundTo( model.number, 4 );
			row.unit = model.unit;
		} else if ( isExpression( model ) ) {
			row.mode = 'expression';
			row.value = String( model.value ).trim();
		} else if ( 'font' === model.kind ) {
			row.family = model.family;
			row.generic = model.generic;
		} else {
			row.value = model.value;
		}

		return row;
	}

	/* The clamp() save_variables will build for a fluid size on its View Port, shown for reference only. */
	function fluidText( model ) {
		var range = viewportOf( model );
		var min = model.min;
		var max = model.max;
		var slope = ( max - min ) / ( range.max - range.min ) * 100;
		var intercept = ( min - ( slope / 100 ) * range.min ) / 16;
		var text = function ( number ) {
			return String( roundTo( number, 4 ) );
		};

		return 'clamp(' + text( min / 16 ) + 'rem, calc(' + text( slope ) + 'vw ' + ( intercept < 0 ? '-' : '+' ) + ' ' + text( Math.abs( intercept ) ) + 'rem), ' + text( max / 16 ) + 'rem)';
	}

	function fixedPx( model ) {
		var factor = { px: 1, rem: 16, em: 16 }[ model.unit ];

		return factor ? model.number * factor : null;
	}

	function modelSummary( model ) {
		if ( ! model ) {
			return '';
		}

		if ( isFluid( model ) ) {
			return formatNumber( model.min ) + ' → ' + formatNumber( model.max ) + ' px';
		}

		// As saved: up to 4 decimals (0.8125rem), not the 2 the fields show.
		if ( isFixed( model ) ) {
			return String( roundTo( model.number, 4 ) ) + model.unit;
		}

		if ( 'alias' === model.kind ) {
			return model.target;
		}

		if ( 'font' === model.kind ) {
			return model.family + ', ' + model.generic;
		}

		return String( model.value || '' );
	}

	function findItem( name ) {
		var found = null;

		SECTION_KEYS.some( function ( key ) {
			return ( tokens.sections[ key ] || { items: [] } ).items.some( function ( item ) {
				if ( item.name === name ) {
					found = item;
				}

				return !! found;
			} );
		} );

		return found;
	}

	function sectionFor( row ) {
		var name = row.name;

		// Every alias is listed together.
		if ( row.alias ) {
			return 'aliases';
		}

		if ( 0 === name.indexOf( '--color-' ) || 'color' === row.category ) {
			return 'palette';
		}

		if ( 0 === name.indexOf( '--font-' ) || 'font' === row.category ) {
			return 'fonts';
		}

		if ( 0 === name.indexOf( '--text-' ) || 'text' === row.category ) {
			return 'type';
		}

		// A shipped token whose category has no section of its own is listed under Fluid Size rather
		// than left out. The server sends only the tokens V4 Studio ships (variable_form_rows()).
		return { spacing: 'spacing', layout: 'layout', radius: 'radius' }[ row.category ] || 'size';
	}

	function scaleBase( key ) {
		var $section = sectionElement( key );
		var min = clamp( $section.find( '[data-v4studio-tokens-base="min"]' ).val(), 1, 1000 );
		var max = clamp( $section.find( '[data-v4studio-tokens-base="max"]' ).val(), 1, 1000 );

		return { min: min, max: Math.max( min, max ) };
	}

	function buildSections( rows ) {
		tokens.sections = {};
		SECTION_KEYS.forEach( function ( key ) {
			tokens.sections[ key ] = { key: key, items: [] };
		} );

		rows.forEach( function ( row ) {
			var key = sectionFor( row );
			var item;

			if ( ! key ) {
				return;
			}

			item = {
				name: row.name,
				section: key,
				alias: !! row.alias,
				added: !! row.added,
				targets: row.targets || [],
				stored: cloneModel( row.model ),
				value: cloneModel( row.model ),
				def: row['default'] ? cloneModel( row['default'] ) : null,
				error: ''
			};

			/*
			 * A shipped token missing from V4 Studio's source is offered back in every section: with the
			 * value Elementor still holds for it, when the server found one that
			 * passes the checks (row.proposed), otherwise its shipped value. It is a change to add, and
			 * Undo returns to the offer, since there is nothing saved to go back to.
			 */
			if ( ! item.stored && row.missing && ( row.proposed || item.def ) ) {
				item.offer = cloneModel( row.proposed || item.def );
				item.value = cloneModel( item.offer );
			}

			applyElementorState( item, row, true );

			if ( SCALE_MULTIPLIERS[ key ] && ! item.alias && isFluid( item.stored || item.offer ) ) {
				item.multiplier = SCALE_MULTIPLIERS[ key ][ item.name ] || roundTo( ( item.stored || item.offer ).max / scaleBase( key ).max, 1 ) || 1;
			}

			tokens.sections[ key ].items.push( item );
		} );
	}

	/*
	 * A token edited in Elementor's Variables manager (row.changedInElementor): the screen shows Elementor's value
	 * as the saved one when it can edit that kind of value (row.elementor), keeps V4 Studio's copy for Restore, and
	 * lists the token for the Keep / Restore choice. Nothing about it is an unsaved change. `live` fingerprints what
	 * Elementor held when the page loaded; every save sends it back, so a later edit there is never overwritten unseen.
	 */
	function applyElementorState( item, row, setValue ) {
		item.live = 'string' === typeof row.live ? row.live : null;
		item.elementorChanged = !! row.changedInElementor;
		item.v4copy = item.elementorChanged ? cloneModel( row.model ) : null;
		item.elementorValue = item.elementorChanged ? String( row.elementorValue || '' ) : '';

		if ( item.elementorChanged && row.elementor ) {
			item.stored = cloneModel( row.elementor );

			if ( setValue ) {
				item.value = cloneModel( row.elementor );
			}
		}
	}

	/* After a save, the stored models come from the server; applied items take them as their value. */
	function refreshStored( rows, applied ) {
		var byName = {};

		rows.forEach( function ( row ) {
			byName[ row.name ] = row;
		} );

		SECTION_KEYS.forEach( function ( key ) {
			tokens.sections[ key ].items.forEach( function ( item ) {
				var row = byName[ item.name ];

				if ( ! row ) {
					return;
				}

				var edited = -1 === applied.indexOf( item.name ) && isChanged( item );

				item.stored = cloneModel( row.model );
				item.isNew = false;
				item.def = row['default'] ? cloneModel( row['default'] ) : null;
				item.offer = ! row.model && row.missing ? cloneModel( row.proposed || item.def ) : null;
				item.targets = row.targets || [];
				item.error = '';

				// One still missing after the save (Elementor kept it) stays offered.
				if ( -1 !== applied.indexOf( item.name ) ) {
					item.value = cloneModel( row.model || item.offer );
				}

				// An edit still in progress keeps its value; everything else shows what Elementor holds now.
				applyElementorState( item, row, ! edited );
			} );
		} );
	}

	/* ---- Rendering ---- */

	/* A section is three elements: its accordion item (controls), its header row (title, hint, reset) and its panel (table). */
	function sectionElement( key ) {
		return $( '[data-v4studio-tokens-section="' + key + '"], [data-v4studio-tokens-header="' + key + '"], [data-v4studio-tokens-panel="' + key + '"]' );
	}

	function sectionKeyOf( element ) {
		var $owner = $( element ).closest( '[data-v4studio-tokens-section], [data-v4studio-tokens-header], [data-v4studio-tokens-panel]' );

		return String( $owner.attr( 'data-v4studio-tokens-section' ) || $owner.attr( 'data-v4studio-tokens-header' ) || $owner.attr( 'data-v4studio-tokens-panel' ) || '' );
	}

	function sectionStatus( key ) {
		return sectionElement( key ).find( '[data-v4studio-tokens-status]' );
	}

	function openSection( key ) {
		var $root = $( '[data-v4studio-tokens]' );

		$root.find( '[data-v4studio-tokens-section]' ).each( function () {
			var open = $( this ).attr( 'data-v4studio-tokens-section' ) === key;

			$( this ).toggleClass( 'is-open', open ).find( '.v4studio-tokens-body' ).prop( 'hidden', ! open );
			$( this ).find( '[data-v4studio-tokens-toggle]' ).attr( 'aria-expanded', open ? 'true' : 'false' );
		} );
		// The header row and the table follow the open section; focus stays on the accordion item.
		$root.find( '[data-v4studio-tokens-panel], [data-v4studio-tokens-header]' ).each( function () {
			$( this ).prop( 'hidden', ( $( this ).attr( 'data-v4studio-tokens-panel' ) || $( this ).attr( 'data-v4studio-tokens-header' ) ) !== key );
		} );
		$root.find( '.v4studio-tokens-reset' ).removeClass( 'is-confirming' );
		// The shared table's second column, in case the screen was hidden when Aliases was drawn.
		measureAliasTargets();
	}

	/*
	 * A token value written into a style attribute holds one declaration: a ; or brace in it cannot
	 * start a second one (an overlay, a background image). escapeAttr()/escapeHtml() still escape it.
	 */
	function oneDeclaration( value ) {
		return String( null === value || undefined === value ? '' : value ).replace( /[;{}]/g, '' );
	}

	function safeColor( value ) {
		return /^(#[0-9a-f]{3,8}|(rgba?|hsla?)\([0-9.,%\s\/deg]+\)|transparent)$/i.test( String( value ).trim() ) ? String( value ).trim() : '';
	}

	/* The device icons, from the inline icon map (device-icons/*.svg). */
	function getTokensDeviceIcon( device ) {
	var icons = {
		desktop: 'desktop',
		tablet: 'tablet-portrait',
		mobile: 'mobile-portrait'
	};

	return renderInlineIcon( icons[ device ] || icons.desktop, 'v4studio-device-svg' );
	}

	function hydrateToolFieldIcons() {
	$( "[data-v4studio-tool-field-icon]" ).each( function () {
		var device = String( $( this ).attr( "data-v4studio-tool-field-icon" ) || "desktop" );

		$( this ).html( getTokensDeviceIcon( device ) );
	} );
	}

	function deviceIcon( edge ) {
		return '<span class="v4studio-device-icon" aria-label="' + escapeAttr( 'min' === edge ? __( 'Mobile', 'v4studio' ) : __( 'Desktop', 'v4studio' ) ) + '">' + getTokensDeviceIcon( 'min' === edge ? 'mobile' : 'desktop' ) + '</span>';
	}

	/*
	 * A table column's help is its header label's tooltip (Tokens_Screen::column_help()), one keyboard stop
	 * per column; the fields in the rows carry no copy of it. A row that says something of its own (a
	 * minimum, MIN_PX) describes its fields with that.
	 */
	function floorDescribedBy( item ) {
		return MIN_PX[ item.name ] ? ' aria-describedby="' + floorId( item ) + '"' : '';
	}

	/*
	 * Type Scale's sliders reach 128px (--v4studio-tool-type-track in admin.css): dragging
	 * stops there, a larger size is typed into the field, and the slider then shows its overflow arrow.
	 */
	var TYPE_SLIDER_MAX = 128;

	function measureRow( item, edge, value ) {
		return '<span class="v4studio-clamp-row">' + deviceIcon( edge )
			+ '<span class="v4studio-measure-control" data-v4studio-measure="' + edge + '"' + ( 'type' === item.section ? ' data-v4studio-measure-max="' + TYPE_SLIDER_MAX + '"' : '' ) + ' style="--v4studio-measure-size:' + Math.max( 1, value ) + 'px">'
			+ '<span class="v4studio-clamp-bar-wrap" data-v4studio-measure-drag><span class="v4studio-clamp-bar"></span><span class="v4studio-measure-marker"></span></span>'
			+ '<label class="v4studio-clamp-value"><input class="v4studio-clamp-input" type="number" min="0" max="4000" step="0.01" value="' + escapeHtml( formatNumber( value ) ) + '" data-v4studio-token-part="' + edge + '" aria-label="' + escapeHtml( sizeFieldLabel( edge, item.name, 'px' ) ) + '"><small>px</small></label>'
			+ '</span></span>';
	}

	function fluidControls( item ) {
		return '<span class="v4studio-clamp-preview v4studio-tool-size-preview">' + measureRow( item, 'max', item.value.max ) + measureRow( item, 'min', item.value.min ) + '</span>';
	}

	function fixedControls( item ) {
		var units = FIXED_UNITS.indexOf( item.value.unit ) === -1 ? FIXED_UNITS.concat( [ item.value.unit ] ) : FIXED_UNITS;

		// A Layout Width is larger than zero; the server refuses zero or less too.
		return '<span class="v4studio-tokens-fixed"><input type="number" step="any"' + ( 'layout' === item.section ? ' min="1"' : '' ) + ' data-v4studio-token-part="number" value="' + escapeHtml( formatNumber( item.value.number ) ) + '" aria-label="' + escapeHtml( item.name ) + '">'
			+ '<select data-v4studio-token-part="unit" aria-label="' + escapeHtml( sprintf( /* translators: %s: variable name. */ __( 'Unit of %s', 'v4studio' ), item.name ) ) + '">' + units.map( function ( unit ) {
				return '<option' + ( unit === item.value.unit ? ' selected' : '' ) + '>' + escapeHtml( unit ) + '</option>';
			} ).join( '' ) + '</select></span>';
	}

	function sizeControls( item ) {
		if ( isFluid( item.value ) ) {
			return fluidControls( item );
		}

		if ( isFixed( item.value ) ) {
			return fixedControls( item );
		}

		if ( isTextValue( item.value ) ) {
			return textControl( item );
		}

		return storedValue( item );
	}

	/* An expression size or a plain number, in a text field. The server checks it as it checks an import. */
	function textControl( item ) {
		return '<input type="text" class="v4studio-tokens-text" data-v4studio-token-part="text" value="' + escapeHtml( String( item.value.value || '' ) ) + '"'
			+ ( 'number' === item.value.kind ? ' inputmode="decimal"' : '' ) + ' spellcheck="false" autocomplete="off" aria-label="' + escapeHtml( item.name ) + '">';
	}

	/* Any other value is shown as it is stored. */
	function storedValue( item ) {
		var tip = item.def ? __( 'Shown as stored. Reset puts back the shipped value.', 'v4studio' ) : __( 'Shown as stored.', 'v4studio' );

		return '<code class="v4studio-tokens-stored" tabindex="0" data-tooltip="' + escapeHtml( tip ) + '">' + escapeHtml( modelSummary( item.value ) ) + '</code>';
	}

	/* The CSS a row will write: a fluid size's clamp(), an alias's var(), or the value itself. */
	function codeText( model ) {
		if ( isFluid( model ) ) {
			return fluidText( model );
		}

		return model && 'alias' === model.kind ? 'var(' + model.target + ')' : modelSummary( model );
	}

	/*
	 * What a row's VALUE column shows. An alias that points at a token shows that token's value (its clamp(),
	 * or its fixed value), muted as linked, so the row reads like the scales; it still saves
	 * as the reference, var(--token). The dropdown beside it names the token for screen readers.
	 */
	function displayCode( item ) {
		var target = item.value && 'alias' === item.value.kind ? findItem( item.value.target ) : null;

		return target && target.value ? codeText( target.value ) : codeText( item.value );
	}

	function valueCode( item ) {
		return '<code class="v4studio-tokens-code" data-v4studio-token-code>' + escapeHtml( displayCode( item ) ) + '</code>';
	}

	/*
	 * The Aliases panel. Aliases name a purpose, such as a card's padding; each points at a token of its own
	 * family or holds a value of its own ("Custom"). Its accordion item holds only Add to Variables, as
	 * Fonts, Fluid Size and Layout Width do. Every row uses one column grid: token, points to, value:
	 * - The full token name, which may wrap after a hyphen.
	 * - The "points to" dropdowns share one width, the longest option's (measureAliasTargets()). It is also
	 *   the second column of the table grid Fluid Spacing, Fluid Size and Fluid Radius share (admin.css).
	 * - A row that points at a token shows that token's value in the controls an own value has (desktop
	 *   and mobile sliders, or a number and unit), muted as linked. Editing one gives the row its own
	 *   value, starting from those values, and says so (unlinkAlias()); choosing a token links it again.
	 * - A value those controls don't cover, such as max(2.75rem, var(--size-3xl)), is edited as text.
	 */
	/*
	 * Alias value editors: lengths are edited on px sliders, as the scales are. A fluid
	 * value has two (desktop, mobile); a fixed one has one (desktop) and is saved in rem; a % value keeps %,
	 * on a slider that runs 0-100%. px and rem convert on a 16px root, as every slider here assumes. The CSS
	 * value the row writes is in the VALUE column, as in Fluid Size (codeText()). Sliders are the shared
	 * table's (admin.css), the same length as Fluid Spacing's at every width, and drag as theirs do; a value
	 * past the track's end shows the overflow arrow. A size with a floor (MIN_PX) cannot be set below it,
	 * here or on the server.
	 */
	var ROOT_PX = 16;
	var MIN_PX = { '--min-height-button-compact': 44 };

	function isLengthUnit( unit ) {
		return 'px' === unit || 'rem' === unit;
	}

	function aliasSlider( item, edge, value, part, unit ) {
		var percent = '%' === unit;
		var label = sizeFieldLabel( part, item.name, percent ? '%' : 'px' );

		return '<span class="v4studio-clamp-row">' + deviceIcon( edge )
			+ '<span class="v4studio-measure-control" data-v4studio-measure="' + edge + '"' + ( percent ? ' data-v4studio-measure-max="100" data-v4studio-measure-unit="%"' : '' )
			+ ' style="--v4studio-measure-size:' + ( percent ? clamp( value, 0, 100 ) + '%' : Math.max( 1, value ) + 'px' ) + '">'
			+ '<span class="v4studio-clamp-bar-wrap" data-v4studio-measure-drag><span class="v4studio-clamp-bar"></span><span class="v4studio-measure-marker"></span></span>'
			+ '<label class="v4studio-clamp-value"><input class="v4studio-clamp-input" type="number" min="' + ( MIN_PX[ item.name ] || 0 ) + '" max="' + ( percent ? 100 : 4000 ) + '" step="any" value="' + escapeHtml( formatNumber( value ) ) + '" data-v4studio-token-part="' + part + '" aria-label="' + escapeHtml( label ) + '"' + floorDescribedBy( item ) + '><small>' + ( percent ? '%' : 'px' ) + '</small></label>'
			+ '</span></span>';
	}

	function aliasValueControls( item, model ) {
		var sliders;

		if ( isFluid( model ) ) {
			sliders = aliasSlider( item, 'max', model.max, 'max', 'px' ) + aliasSlider( item, 'min', model.min, 'min', 'px' );
		} else if ( isFixed( model ) && '%' === model.unit ) {
			sliders = aliasSlider( item, 'max', model.number, 'number', '%' );
		} else if ( isFixed( model ) && isLengthUnit( model.unit ) ) {
			sliders = aliasSlider( item, 'max', fixedPx( model ), 'px', 'px' );
		} else {
			return sizeControls( { name: item.name, value: model, def: item.def } );
		}

		return '<span class="v4studio-clamp-preview v4studio-tool-size-preview">' + sliders + '</span>'
			+ ( MIN_PX[ item.name ] ? '<span hidden id="' + floorId( item ) + '" data-v4studio-help>' + escapeHtml( floorText( item ) ) + '</span>' : '' );
	}

	/* A floor is said in its value cell's tooltip, and describes its fields, rather than in a note. */
	function floorText( item ) {
		/* translators: %d: smallest allowed size in pixels. */
		return sprintf( __( 'At least %d px, so compact buttons stay easy to tap.', 'v4studio' ), MIN_PX[ item.name ] );
	}

	/* The accessible name of a size field: which screen it is for (min/max; none for one fixed value), the token, the unit. */
	function sizeFieldLabel( edge, name, unit ) {
		if ( 'min' === edge ) {
			/* translators: 1: variable name, 2: unit, such as px. */
			return sprintf( __( 'Small screens, %1$s, in %2$s', 'v4studio' ), name, unit );
		}

		if ( 'max' === edge ) {
			/* translators: 1: variable name, 2: unit, such as px. */
			return sprintf( __( 'Large screens, %1$s, in %2$s', 'v4studio' ), name, unit );
		}

		/* translators: 1: variable name, 2: unit, such as px. */
		return sprintf( __( '%1$s, in %2$s', 'v4studio' ), name, unit );
	}

	function floorId( item ) {
		return 'v4studio-tokens-floor-' + String( item.name ).replace( /[^a-z0-9-]/gi, '' ).replace( /^-+/, '' );
	}

	/*
	 * What `max(<length>, var(--token))` works out to, as a model the sliders can show (the token's value,
	 * raised to the length where it is smaller), or null for any other expression, which stays text.
	 */
	function resolveExpression( model ) {
		var match = model && 'size' === model.kind && 'expression' === model.mode ? /^max\(\s*(\d*\.?\d+)(px|rem)\s*,\s*var\(\s*(--[\w-]+)\s*\)\s*\)$/.exec( String( model.value ) ) : null;
		var target = match ? findItem( match[ 3 ] ) : null;
		var floor = match ? Number( match[ 1 ] ) * ( 'rem' === match[ 2 ] ? ROOT_PX : 1 ) : 0;
		var px;

		if ( target && isFluid( target.value ) ) {
			return withViewport( { kind: 'size', mode: 'fluid', min: Math.max( floor, target.value.min ), max: Math.max( floor, target.value.max ) }, viewportOf( target.value ) );
		}

		px = target && isFixed( target.value ) && isLengthUnit( target.value.unit ) ? fixedPx( target.value ) : null;

		return null === px ? null : { kind: 'size', mode: 'fixed', number: roundTo( Math.max( floor, px ) / ROOT_PX, 4 ), unit: 'rem' };
	}

	function aliasRowHtml( item ) {
		var target = 'alias' === item.value.kind ? item.value.target : '';
		var resolved = target ? findItem( target ) : null;
		var shown;

		// A value worked out from an expression is shown like a linked one, and edited the same way.
		item.resolved = target ? null : resolveExpression( item.value );
		shown = target ? ( resolved ? resolved.value : null ) : ( item.resolved || item.value );
		var select = '<select class="v4studio-tokens-alias" data-v4studio-token-part="target" aria-label="' + escapeHtml( sprintf( /* translators: %s: variable name. */ __( '%s points to', 'v4studio' ), item.name ) ) + '">'
			+ item.targets.map( function ( name ) {
				return '<option value="' + escapeHtml( name ) + '"' + ( name === target ? ' selected' : '' ) + '>' + escapeHtml( name.replace( /^--/, '' ) ) + '</option>';
			} ).join( '' )
			+ '<option value="" data-v4studio-divider-before' + ( target ? '' : ' selected' ) + '>' + escapeHtml( __( 'Custom', 'v4studio' ) ) + '</option></select>';

		return rowStart( item, 'is-alias' + ( target || item.resolved ? ' is-linked' : '' ), true )
			+ '<span class="v4studio-tokens-alias-target">' + select + '</span>'
			+ '<span class="v4studio-tokens-alias-value"' + ( MIN_PX[ item.name ] ? ' data-tooltip="' + escapeHtml( floorText( item ) ) + '"' : '' ) + '>' + ( shown ? aliasValueControls( item, shown ) : '' ) + '</span>'
			+ valueCode( item )
			+ rowEnd( item );
	}

	function rowStart( item, extraClass, wrapName ) {
		var classes = 'v4studio-tokens-row' + ( extraClass ? ' ' + extraClass : '' ) + ( isChanged( item ) ? ' is-changed' : '' ) + ( item.error ? ' has-error' : '' );
		// A name that may wrap does so after a hyphen, not inside a word.
		var name = wrapName ? escapeHtml( item.name ).replace( /([a-z0-9])-/gi, '$1-<wbr>' ) : escapeHtml( item.name );

		return '<div class="' + classes + '" data-v4studio-token="' + escapeHtml( item.name ) + '"><strong class="v4studio-tokens-name">' + name + '</strong>';
	}

	function rowEnd( item ) {
		return ( item.error ? '<span class="v4studio-tokens-error">' + escapeHtml( item.error ) + '</span>' : '' ) + '</div>';
	}

	/* The size a type step has on the previewed device; tablet is read at 768 px within the View Port. */
	function typeSampleSize( model ) {
		var range;
		var tablet;

		if ( ! isFluid( model ) ) {
			return fixedPx( model ) || 16;
		}

		if ( 'mobile' === tokens.typeDevice ) {
			return model.min;
		}

		if ( 'tablet' === tokens.typeDevice ) {
			range = viewportOf( model );
			tablet = Math.max( range.min, Math.min( range.max, 768 ) );

			return model.min + ( model.max - model.min ) * ( tablet - range.min ) / ( range.max - range.min );
		}

		return model.max;
	}

	function typeSample( item ) {
		var size = typeSampleSize( item.value );

		// The size is a custom property, so a narrow screen can cap it (admin.css).
		return '<span class="v4studio-tokens-type-sample" data-v4studio-token-sample style="--v4studio-type-sample-size:' + escapeHtml( formatNumber( Math.max( 1, size ) ) ) + 'px">' + escapeHtml( FONT_SAMPLE ) + '</span>';
	}

	function fontStack( model ) {
		return '"' + String( model.family || '' ).replace( /["\\]/g, '' ) + '", ' + ( -1 === GENERICS.indexOf( model.generic ) ? 'sans-serif' : model.generic );
	}

	function radiusBox( value, edge ) {
		return '<span class="v4studio-radius-preview-box"' + ( edge ? ' data-v4studio-radius-box="' + edge + '"' : '' ) + ' style="border-radius:0;border-top-left-radius:' + escapeHtml( oneDeclaration( value ) ) + '"></span>';
	}

	function radiusEdgePx( value ) {
		return Math.max( 0, Math.min( 48, value ) ) + 'px';
	}

	/*
	 * The Fluid Radius control, for desktop (max) then mobile (min): the device icon, a compact px field
	 * and the corner it draws. No slider tracks.
	 */
	function radiusEdgeControl( item, edge ) {
		var value = item.value[ edge ];

		return '<span class="v4studio-radius-preview-control">' + deviceIcon( edge )
			+ '<label class="v4studio-clamp-value"><input class="v4studio-clamp-input" type="number" min="0" max="4000" step="0.01" value="' + escapeHtml( formatNumber( value ) ) + '" data-v4studio-token-part="' + edge + '" aria-label="' + escapeHtml( sizeFieldLabel( edge, item.name, 'px' ) ) + '"><small>px</small></label>'
			+ radiusBox( radiusEdgePx( value ), edge ) + '</span>';
	}

	function radiusPair( item ) {
		return '<span class="v4studio-radius-preview-pair">' + radiusEdgeControl( item, 'max' ) + radiusEdgeControl( item, 'min' ) + '</span>';
	}

	/*
	 * A fixed radius (--radius-full, -ellipse, -none): the same value for desktop and
	 * mobile, each a field with its stored unit as a fixed suffix (the number stays
	 * editable; the unit is not offered). The two fields are one value: typing in either updates both.
	 */
	function radiusFixedControl( item, edge ) {
		// A length shows in px and is saved in rem, as the alias sliders; % stays %.
		var length = isLengthUnit( item.value.unit );
		var unit = length ? 'px' : String( item.value.unit || '' );

		return '<span class="v4studio-radius-preview-control">' + deviceIcon( edge )
			+ '<label class="v4studio-clamp-value"><input class="v4studio-clamp-input" type="number" min="0" step="any" value="' + escapeHtml( formatNumber( length ? fixedPx( item.value ) : item.value.number ) ) + '" data-v4studio-token-part="' + ( length ? 'px' : 'number' ) + '" aria-label="' + escapeHtml( sizeFieldLabel( edge, item.name, unit ) ) + '"><small>' + escapeHtml( unit ) + '</small></label>'
			+ radiusBox( radiusBoxValue( item.value ) ) + '</span>';
	}

	function radiusFixedPair( item ) {
		return '<span class="v4studio-radius-preview-pair">' + radiusFixedControl( item, 'max' ) + radiusFixedControl( item, 'min' ) + '</span>';
	}

	function radiusBoxValue( model ) {
		if ( isFluid( model ) ) {
			return Math.min( 48, model.max ) + 'px';
		}

		if ( isFixed( model ) ) {
			return '%' === model.unit ? clamp( model.number, 0, 100 ) + '%' : Math.min( 48, fixedPx( model ) || 0 ) + 'px';
		}

		return '0';
	}

	function multiplierInput( item ) {
		return '<label class="v4studio-tokens-multiplier"><span aria-hidden="true">×</span><input type="number" min="0.1" step="0.1" value="' + escapeHtml( item.multiplier ) + '" data-v4studio-token-part="multiplier" aria-label="' + escapeHtml( sprintf( /* translators: %s: variable name. */ __( 'Multiplier for %s', 'v4studio' ), item.name ) ) + '"></label>';
	}

	function itemHtml( item ) {
		var key = item.section;

		if ( item.alias ) {
			return aliasRowHtml( item );
		}

		switch ( key ) {
			case 'type':
				return rowStart( item, 'is-type' ) + '<span class="v4studio-tokens-controls-cell">' + sizeControls( item ) + '</span>' + typeSample( item ) + rowEnd( item );
			case 'fonts':
				if ( ! item.value || 'font' !== item.value.kind ) {
					return rowStart( item ) + storedValue( item ) + rowEnd( item );
				}

				return fontRowHtml( item );
			case 'spacing':
			case 'radius':
				if ( 'radius' === key && isFluid( item.value ) ) {
					return rowStart( item, 'is-scale is-radius' ) + ( item.multiplier ? multiplierInput( item ) : '<span class="v4studio-tokens-multiplier" aria-hidden="true"></span>' )
						+ radiusPair( item ) + valueCode( item ) + rowEnd( item );
				}

				if ( 'radius' === key && isFixed( item.value ) ) {
					return rowStart( item, 'is-scale is-radius is-fixed' ) + '<span class="v4studio-tokens-multiplier" aria-hidden="true"></span>'
						+ radiusFixedPair( item ) + valueCode( item ) + rowEnd( item );
				}

				if ( item.multiplier && isFluid( item.value ) ) {
					return rowStart( item, 'is-scale' ) + multiplierInput( item )
						+ '<span class="v4studio-tokens-controls-cell">' + fluidControls( item ) + ( 'radius' === key ? radiusBox( radiusBoxValue( item.value ) ) : '' ) + '</span>'
						+ valueCode( item ) + rowEnd( item );
				}

				return rowStart( item, 'is-scale' ) + '<span class="v4studio-tokens-multiplier" aria-hidden="true"></span>'
					+ '<span class="v4studio-tokens-controls-cell">' + sizeControls( item ) + ( 'radius' === key ? radiusBox( radiusBoxValue( item.value ) ) : '' ) + '</span>'
					+ valueCode( item ) + rowEnd( item );
			case 'layout':
				return rowStart( item, 'is-layout' ) + '<span class="v4studio-tokens-controls-cell">' + sizeControls( item ) + layoutWidthPx( item.value ) + '</span>' + layoutWidthTrack( item.value ) + rowEnd( item );
			default:
				return rowStart( item ) + '<span class="v4studio-tokens-controls-cell">' + sizeControls( item ) + '</span>' + valueCode( item ) + rowEnd( item );
		}
	}

	/*
	 * Beside a Layout Width's fields, its width in px, "(320px)"; a % width, and a width of zero or less (which the
	 * server refuses), have none. refreshRow() keeps it current.
	 */
	function layoutWidthPxText( model ) {
		var px = isFixed( model ) && '%' !== model.unit ? fixedPx( model ) : null;

		return null === px || px <= 0 ? '' : '(' + formatNumber( px ) + 'px)';
	}

	function layoutWidthPx( model ) {
		return '<small class="v4studio-tokens-width-px" data-v4studio-width-px>' + escapeHtml( layoutWidthPxText( model ) ) + '</small>';
	}

	/*
	 * Under a Layout Width row, a track the width fills pixel for pixel, with an arrow when it is wider than the
	 * track (updateMeasureOverflowState). A % width fills the track and has no arrow. refreshRow() keeps it in step
	 * with the number and unit fields.
	 */
	function layoutWidthTrack( model ) {
		var full = isFixed( model ) && '%' === model.unit;
		var px = isFixed( model ) ? fixedPx( model ) : null;
		var value;

		if ( ! full && null === px ) {
			return '';
		}

		value = full ? '' : String( Math.max( 1, px ) );

		return '<span class="v4studio-clamp-preview v4studio-tool-size-preview v4studio-tokens-width-track" aria-hidden="true"><span class="v4studio-clamp-row">'
			+ '<span class="v4studio-measure-control is-readonly" data-v4studio-measure-value="' + escapeHtml( value ) + '" style="--v4studio-measure-size:' + escapeHtml( full ? '100%' : value + 'px' ) + '">'
			+ '<span class="v4studio-clamp-bar-wrap"><span class="v4studio-clamp-bar"></span><span class="v4studio-measure-marker"></span></span></span></span></span>';
	}

	/* The label a swatch shows on hover: hex, or the alpha for a translucent colour. */
	function swatchLabel( hsla, value ) {
		if ( ! hsla ) {
			return value;
		}

		if ( 1 > hsla.a ) {
			return Math.round( hsla.a * 100 ) + '%';
		}

		return /^#[0-9a-f]{6}$/i.test( value ) ? value.toLowerCase() : hslToHex( hsla.h, hsla.s, hsla.l );
	}

	/* A palette swatch: the shared colour control, the token name, and its value on hover. */
	function swatchHtml( item, neutralOnly ) {
		var value = 'color' === item.value.kind ? String( item.value.value ) : '';
		var hsla = cssColorToHsla( value );
		var ink = hsla ? getReadableColorText( hsla ) : '';
		var picker = hsla
			? renderColorPicker( item.name, value, hsla, ' data-v4studio-token-color' + ( neutralOnly ? ' data-v4studio-color-neutral="1"' : '' ) )
			: '<span style="background:' + escapeAttr( safeColor( value ) ) + '"></span>';

		return '<div class="v4studio-tool-swatch' + ( isChanged( item ) ? ' is-changed' : '' ) + ( item.error ? ' has-error' : '' ) + '" data-v4studio-token="' + escapeHtml( item.name ) + '">'
			+ picker
			+ '<strong>' + escapeHtml( item.name ) + '</strong>'
			+ '<code' + ( ink ? ' style="color:' + escapeAttr( ink ) + '"' : '' ) + '>' + escapeHtml( swatchLabel( hsla, value ) ) + '</code>'
			+ ( item.error ? '<span class="v4studio-tokens-error">' + escapeHtml( item.error ) + '</span>' : '' )
			+ '</div>';
	}

	/* The shipped colours, in the palette groups. Only tokens V4 Studio ships reach this screen. */
	/*
	 * The contrast check under the colours: V4 Studio's own text-on-ground pairs, as its classes use
	 * them, with the WCAG 2 ratio of the current values and what it passes, in light mode. Drawn again on
	 * every colour change (updateSectionState()).
	 */
	var CONTRAST_PAIRS = [
		{ label: 'Heading on Background', text: '--color-heading-dark', ground: '--color-background-lighter' },
		{ label: 'Body on Background', text: '--color-body-dark', ground: '--color-background-lighter' },
		{ label: 'Body on Surface', text: '--color-body-dark', ground: '--color-surface-light' },
		{ label: 'Primary on Background', text: '--color-primary-dark', ground: '--color-background-lighter' },
		{ label: 'Primary on Surface', text: '--color-primary-dark', ground: '--color-surface-light' },
		{ label: 'Secondary on Background', text: '--color-secondary-dark', ground: '--color-background-lighter' },
		{ label: 'Tertiary on Background', text: '--color-tertiary-dark', ground: '--color-background-lighter' },
		{ label: 'Accent on Background', text: '--color-accent-dark', ground: '--color-background-lighter' },
		{ label: 'Button Text on Primary', text: '--color-heading-light', ground: '--color-primary' },
		{ label: 'Inverse Text on Dark Section', text: '--color-heading-light', ground: '--color-background-dark' }
	];

	/*
	 * Earlier shipped values of the colours 1.1 changed for contrast. A site updated from 1.0 keeps its stored value
	 * (nothing overwrites it), so a row that fails AA with one of these still in place offers 1.1's value, for that
	 * token alone, as an ordinary one-row Tokens save. A value the owner chose is never in this list.
	 */
	var EARLIER_SHIPPED_COLORS = {
		'--color-secondary-dark': [ '#88720f' ],
		'--color-accent-dark': [ '#eb0000' ]
	};

	/* The token a failing row could take 1.1's value for, or null. */
	function contrastShippedOffer( pair ) {
		var item = findItem( pair.text );
		var list = EARLIER_SHIPPED_COLORS[ pair.text ];
		var stored = item && item.stored && 'color' === item.stored.kind ? normalizeHexColor( item.stored.value ).toLowerCase() : '';
		var shipped = item && item.def && 'color' === item.def.kind ? normalizeHexColor( item.def.value ).toLowerCase() : '';

		if ( ! list || ! item || ! stored || ! shipped || stored === shipped || -1 === list.indexOf( stored ) || isChanged( item ) ) {
			return null;
		}

		return { item: item, value: shipped };
	}

	function contrastGrade( ratio ) {
		if ( ratio >= 7 ) {
			return { level: 'aaa', text: text( 'gradeAaa', 'AAA' ) };
		}

		if ( ratio >= 4.5 ) {
			return { level: 'aa', text: text( 'gradeAa', 'AA' ) };
		}

		return ratio >= 3 ? { level: 'large', text: text( 'gradeLarge', 'AA large text only' ) } : { level: 'fail', text: text( 'gradeFail', 'Fails' ) };
	}

	function contrastColor( name ) {
		var item = findItem( name );
		var hex = item && item.value && 'color' === item.value.kind ? normalizeHexColor( item.value.value ) : '';

		return /^#[0-9a-f]{6}$/i.test( hex ) ? hex : '';
	}

	function contrastCell( fore, ground, pair ) {
		var fg = contrastColor( fore );
		var bg = contrastColor( ground );
		var ratio;
		var grade;
		var offer;
		var pairs;

		if ( ! fg || ! bg ) {
			return '<td class="v4studio-contrast-cell is-unknown">' + escapeHtml( text( 'notSolid', 'Not a solid color' ) ) + '</td>';
		}

		ratio = contrastRatio( fg, bg );
		grade = contrastGrade( ratio );

		return '<td class="v4studio-contrast-cell is-' + grade.level + '">'
			+ '<span class="v4studio-contrast-sample" style="color:' + fg + ';background-color:' + bg + '" aria-hidden="true">Aa</span>'
			+ '<span class="v4studio-contrast-ratio">' + ( Math.floor( ratio * 100 ) / 100 ).toFixed( 2 ) + ':1</span>'
			+ '<span class="v4studio-contrast-grade">' + escapeHtml( grade.text ) + '</span>'
			+ ( pair && ratio < 4.5 && ( offer = contrastShippedOffer( pair ) ) ? ( pairs = config.i18n && config.i18n.contrastPairs ? config.i18n.contrastPairs : {}, '<button type="button" class="button v4studio-contrast-use-shipped" data-v4studio-contrast-use="' + escapeHtml( pair.text ) + '" aria-label="' + escapeHtml( text( 'useShippedLabel', 'Use V4 Studio 1.1\'s Value for %1$s: %2$s' ).replace( '%1$s', pairs[ pair.label ] || pair.label ).replace( '%2$s', offer.value ) ) + '">' + escapeHtml( text( 'useShipped', 'Use V4 Studio 1.1\'s Value' ) ) + '</button>' ) : '' )
			+ '</td>';
	}

	function contrastHtml() {
		var pairs = config.i18n && config.i18n.contrastPairs ? config.i18n.contrastPairs : {};

		return '<p class="v4studio-contrast-note">' + escapeHtml( text( 'contrastNote', 'WCAG 2: AA needs 4.5:1 for body text and 3:1 for large text (24px, or 19px bold); AAA needs 7:1. These are V4 Studio\'s own pairs; colors set in other widgets aren\'t checked.' ) )
			+ ' ' + escapeHtml( text( 'contrastNoteLight', 'Light mode only.' ) ) + '</p>'
			+ '<table class="v4studio-contrast-table"><thead><tr><th scope="col">' + escapeHtml( text( 'contrastPair', 'Pair' ) ) + '</th><th scope="col">' + escapeHtml( text( 'contrastLight', 'Light' ) ) + '</th></tr></thead><tbody>'
			+ CONTRAST_PAIRS.map( function ( pair ) {
				return '<tr><th scope="row">' + escapeHtml( pairs[ pair.label ] || pair.label ) + '</th>'
					+ contrastCell( pair.text, pair.ground, pair ) + '</tr>';
			} ).join( '' )
			+ '</tbody></table>';
	}

	/* How many pairs miss AA (4.5:1); unreadable colours count as misses. */
	function contrastBelowAa() {
		var misses = function ( text, ground ) {
			var fg = contrastColor( text );
			var bg = contrastColor( ground );

			return ! fg || ! bg || contrastRatio( fg, bg ) < 4.5;
		};

		return CONTRAST_PAIRS.filter( function ( pair ) {
			return misses( pair.text, pair.ground );
		} ).length;
	}

	/* The Contrast card under Colors: its table, and the summary in its (closed by default) header. */
	function updateContrast() {
		var below = contrastBelowAa();
		var $summary = $( '[data-v4studio-contrast-summary]' );

		$( '[data-v4studio-contrast-content]' ).html( contrastHtml() );
		$summary.text( 0 === below ? text( 'contrastAllPass', 'All pairs pass AA' ) : sprintf( /* translators: %d: number of contrast pairs below AA. */ _n( '%d pair below AA', '%d pairs below AA', below, 'v4studio' ), below ) );
		$summary.toggleClass( 'is-below', below > 0 );
	}

	/* "Use V4 Studio 1.1's Value": that token alone takes its shipped value and is saved, like Add to Variables for one row. */
	function useShippedContrastValue( event ) {
		var pair = CONTRAST_PAIRS.filter( function ( entry ) {
			return entry.text === String( $( event.currentTarget ).attr( 'data-v4studio-contrast-use' ) || '' );
		} )[ 0 ];
		var offer = pair ? contrastShippedOffer( pair ) : null;

		if ( ! offer ) {
			return;
		}

		offer.item.value = cloneModel( offer.item.def );
		applyItems( [ offer.item ], $( '[data-v4studio-contrast-status]' ) );
	}

	function toggleContrast( event ) {
		var $button = $( event.currentTarget );
		var open = 'true' !== $button.attr( 'aria-expanded' );

		$button.attr( 'aria-expanded', open ? 'true' : 'false' );
		$( '#' + $button.attr( 'aria-controls' ) ).prop( 'hidden', ! open );
		$button.closest( '[data-v4studio-tokens-card]' ).toggleClass( 'is-open', open );
	}

	function paletteHtml( items ) {
		var groups = COLOR_GROUPS.map( function ( group ) {
			return { label: group.label, title: group.title, items: group.tokens.map( function ( name ) {
				var found = null;

				items.some( function ( item ) {
					if ( item.name === name ) {
						found = item;
					}

					return !! found;
				} );

				return found;
			} ).filter( Boolean ) };
		} );

		return groups.filter( function ( group ) {
			return group.items.length;
		} ).map( function ( group ) {
			// Transparency colours are black or white at some opacity, so their picker keeps to lightness and alpha.
			var neutralOnly = 'Transparency Colors' === group.label;

			return '<section class="v4studio-color-token-section"><div class="v4studio-color-token-heading"><h3>' + escapeHtml( group.title || group.label ) + '</h3></div>'
				+ '<div class="v4studio-color-token-grid">' + group.items.map( function ( item ) {
					return swatchHtml( item, neutralOnly );
				} ).join( '' ) + '</div></section>';
		} ).join( '' );
	}

	/*
	 * In the stacked layout (a narrow panel) the column labels are hidden, so each field after the token
	 * carries its column's label, which admin.css shows above it only there. The tables whose cells match
	 * their columns one to one; Fonts and Layout Width stack in their own way.
	 */
	var STACKED_LABEL_SECTIONS = [ 'type', 'spacing', 'size', 'radius', 'aliases' ];

	function labelStackedCells( key ) {
		var $panel = $( '[data-v4studio-tokens-panel="' + key + '"]' ).not( '.v4studio-tokens-companion' );
		var labels;

		if ( -1 === STACKED_LABEL_SECTIONS.indexOf( key ) ) {
			return;
		}

		try {
			labels = JSON.parse( String( $panel.find( '[data-v4studio-columns]' ).attr( 'data-v4studio-columns' ) || '[]' ) );
		} catch ( error ) {
			labels = [];
		}

		$panel.find( '.v4studio-tokens-row' ).each( function () {
			$( this ).children().each( function ( index ) {
				// An empty placeholder (a row with no multiplier) gets no label.
				if ( index > 0 && 'string' === typeof labels[ index ] && '' !== labels[ index ] && ! ( 'true' === $( this ).attr( 'aria-hidden' ) && ! $( this ).children().length ) ) {
					$( this ).attr( 'data-v4studio-column', labels[ index ] );
				}
			} );
		} );
	}

	function renderSection( key ) {
		var section = tokens.sections[ key ];
		var html;

		if ( 'palette' === key ) {
			// The contrast check is its own card after the Colors card (render_contrast_card()); updateContrast() fills it.
			html = paletteHtml( section.items );
		} else if ( 'aliases' === key ) {
			html = '<div class="v4studio-tokens-rows is-aliases">' + section.items.map( itemHtml ).join( '' ) + '</div>';
		} else if ( 'fonts' === key ) {
			html = fontsHtml( section.items );
		} else {
			html = '<div class="v4studio-tokens-rows is-' + key + '">' + section.items.map( itemHtml ).join( '' ) + '</div>';
		}

		if ( ! section.items.length ) {
			html = '<p class="v4studio-tokens-empty">' + escapeHtml( __( 'No variables in this group.', 'v4studio' ) ) + '</p>';
		}

		unwatchSampleCuts( sectionElement( key ) );
		sectionElement( key ).find( '[data-v4studio-tokens-preview]' ).html( html );
		watchSampleCuts( sectionElement( key ) );

		if ( 'palette' === key ) {
			updateContrast();
		}

		if ( 'fonts' === key ) {
			section.items.forEach( function ( item ) {
				if ( ! item.deleted && item.value && 'font' === item.value.kind ) {
					previewFont( item );
				}
			} );
		}

		if ( 'aliases' === key ) {
			// After the custom dropdowns are drawn (they are added as the rows appear).
			window.setTimeout( measureAliasTargets, 0 );
		}

		labelStackedCells( key );
		syncViewport( key );
		updateSectionState( key );
	}

	function sectionChanges( key ) {
		return tokens.sections[ key ].items.filter( isChanged );
	}

	function allChanges() {
		return SECTION_KEYS.reduce( function ( items, key ) {
			return items.concat( sectionChanges( key ) );
		}, [] );
	}

	/*
	 * A shipped token missing from V4 Studio, offered back and not touched: Add to Variables puts it back, but it is
	 * not an unsaved edit, so it raises no "Unsaved changes" and no leave prompt.
	 */
	function isOfferOnly( item ) {
		return !! item.offer && ! item.stored && ! item.deleted && sameModel( item.value, item.offer );
	}

	/* The changes the user made on this screen (offered tokens left as offered are not among them). */
	function editedChanges() {
		return allChanges().filter( function ( item ) {
			return ! isOfferOnly( item );
		} );
	}

	/*
	 * The nearest control before this one that can take focus, for when a focused button is hidden.
	 * Read from the markup (hidden, disabled, tabindex) rather than from layout, so it does the same
	 * in any browser.
	 */
	function previousFocusable( element ) {
		var all = $( 'a[href], button, input, select, textarea, [tabindex]' ).get().filter( function ( candidate ) {
			return candidate === element || ( ! candidate.disabled && '-1' !== candidate.getAttribute( 'tabindex' )
				&& 'hidden' !== candidate.type && ! $( candidate ).closest( '[hidden], [aria-hidden="true"]' ).length );
		} );
		var index = all.indexOf( element );

		return index > 0 ? all[ index - 1 ] : null;
	}

	/*
	 * A button that saves edits is shown only while there is something to save, as in V4 Studio's
	 * other screens. Showing it never takes focus. Hiding a focused one (after a save, say) hands
	 * focus to the control just before it, so it is not dropped to the top of the page. While a save
	 * runs it stays where it is, marked busy (aria-disabled), rather than disabled.
	 */
	function setSaveButton( $button, show ) {
		$button.each( function () {
			var target;

			if ( ! show && this === document.activeElement ) {
				target = previousFocusable( this );

				if ( target ) {
					target.focus();
				}
			}

			$( this ).prop( 'hidden', ! show ).toggleClass( 'is-busy', tokens.saving ).attr( 'aria-disabled', tokens.saving ? 'true' : null );
		} );
	}

	/*
	 * Shipped tokens missing from V4 Studio's source, offered back: each section with some says how many
	 * in its status line (its badge counts them as changes), and a screen reader hears the total once.
	 */
	function sayMissing() {
		var total = 0;

		SECTION_KEYS.forEach( function ( key ) {
			var count = tokens.sections[ key ].items.filter( function ( item ) {
				return item.offer && ! item.stored;
			} ).length;

			if ( count ) {
				total += count;
				/* translators: %d: number of design tokens. */
				setStatus( sectionStatus( key ), sprintf( _n( '%d token is missing from V4 Studio. Add to Variables puts it back.', '%d tokens are missing from V4 Studio. Add to Variables puts them back.', count, 'v4studio' ), count ) );
			}
		} );

		if ( total ) {
			/* translators: %d: number of design tokens. */
			$( '[data-v4studio-tokens-announce]' ).text( sprintf( _n( '%d design token is missing from V4 Studio. Its section offers it back.', '%d design tokens are missing from V4 Studio. Their sections offer them back.', total, 'v4studio' ), total ) );
		}
	}

	/* "Unsaved changes", said once when the first change appears; cleared when none are left. */
	function announceUnsaved() {
		var dirty = editedChanges().length > 0;

		if ( dirty !== tokens.dirty ) {
			tokens.dirty = dirty;
			$( '[data-v4studio-tokens-unsaved]' ).text( dirty ? __( 'Unsaved changes', 'v4studio' ) : '' );
		}
	}

	function updateSectionState( key ) {
		var changes = sectionChanges( key );
		var count = changes.length;
		var edits = changes.filter( function ( item ) {
			return ! isOfferOnly( item );
		} ).length;
		var offers = count - edits;

		if ( 'palette' === key ) {
			updateContrast();
		}

		var $section = sectionElement( key );
		var hasDefaults = tokens.sections[ key ].items.some( function ( item ) {
			return item.def && isEditable( item.def ) && ! sameModel( item.value, item.def );
		} );

		$section.toggleClass( 'has-changes', count > 0 );
		// Edits made here are changes; tokens offered back and left as offered are "to add".
		$section.find( '[data-v4studio-tokens-badge]' ).text( edits ? sprintf( /* translators: %d: number of changes. */ _n( '%d change', '%d changes', edits, 'v4studio' ), edits ) : ( offers ? sprintf( /* translators: %d: number of design tokens missing from V4 Studio, offered back. */ _n( '%d to add', '%d to add', offers, 'v4studio' ), offers ) : '' ) ).prop( 'hidden', ! count );
		setSaveButton( $section.find( '[data-v4studio-tokens-apply]' ), count > 0 );
		$section.find( '[data-v4studio-tokens-discard]' ).prop( 'disabled', tokens.saving || ! count );
		$section.find( '[data-v4studio-tokens-defaults], .v4studio-tokens-reset [data-v4studio-request-reset]' ).prop( 'disabled', tokens.saving || ! hasDefaults );
		setSaveButton( $( '[data-v4studio-tokens-apply-all]' ), allChanges().length > 0 );
		announceUnsaved();
	}

	function refreshAliasSliders( $row, model ) {
		var edges = isFluid( model ) ? { max: model.max, min: model.min } : { max: isFixed( model ) && '%' === model.unit ? model.number : fixedPx( model ) };

		Object.keys( edges ).forEach( function ( edge ) {
			var $control = $row.find( '[data-v4studio-measure="' + edge + '"]' );
			var percent = '%' === $control.attr( 'data-v4studio-measure-unit' );

			if ( null === edges[ edge ] || undefined === edges[ edge ] ) {
				return;
			}

			$control.css( '--v4studio-measure-size', percent ? clamp( edges[ edge ], 0, 100 ) + '%' : Math.max( 1, edges[ edge ] ) + 'px' );
		} );
	}

	function refreshWidthTrack( $row, model ) {
		var full = '%' === model.unit;
		var px = full ? null : fixedPx( model );
		var value = full || null === px ? '' : String( Math.max( 1, px ) );

		$row.find( '.v4studio-tokens-width-track .v4studio-measure-control' )
			.attr( 'data-v4studio-measure-value', value )
			.css( '--v4studio-measure-size', full ? '100%' : ( value || '1' ) + 'px' );
	}

	/* Refresh what a row shows without redrawing its inputs, so typing keeps focus. */
	function refreshRow( item ) {
		var $row = sectionElement( item.section ).find( '[data-v4studio-token="' + item.name.replace( /"/g, '' ) + '"]' );
		var $sample = $row.find( '[data-v4studio-token-sample]' );

		$row.toggleClass( 'is-changed', isChanged( item ) );

		if ( isFluid( item.value ) ) {
			$row.find( '[data-v4studio-measure="min"]' ).css( '--v4studio-measure-size', Math.max( 1, item.value.min ) + 'px' );
			$row.find( '[data-v4studio-measure="max"]' ).css( '--v4studio-measure-size', Math.max( 1, item.value.max ) + 'px' );
		}

		$row.find( '[data-v4studio-token-code]' ).text( displayCode( item ) );

		// A Layout Width row's px hint and track follow the width being typed.
		if ( 'layout' === item.section && isFixed( item.value ) ) {
			$row.find( '[data-v4studio-width-px]' ).text( layoutWidthPxText( item.value ) );
			refreshWidthTrack( $row, item.value );
		}
		if ( isFluid( item.value ) && $row.find( '[data-v4studio-radius-box]' ).length ) {
			$row.find( '[data-v4studio-radius-box="min"]' ).css( 'border-top-left-radius', radiusEdgePx( item.value.min ) );
			$row.find( '[data-v4studio-radius-box="max"]' ).css( 'border-top-left-radius', radiusEdgePx( item.value.max ) );
		} else {
			$row.find( '.v4studio-radius-preview-box' ).css( 'border-top-left-radius', radiusBoxValue( item.value ) );
		}

		// A fixed radius shows one value in two fields; the one being typed in is left alone.
		if ( isFixed( item.value ) ) {
			$row.find( '[data-v4studio-token-part="number"], [data-v4studio-token-part="px"]' ).each( function () {
				if ( this !== document.activeElement ) {
					$( this ).val( formatNumber( 'px' === $( this ).attr( 'data-v4studio-token-part' ) ? fixedPx( item.value ) : item.value.number ) );
				}
			} );
		}

		// An alias's sliders follow its value, and so does the saved rem shown beside each px value.
		if ( item.alias ) {
			refreshAliasSliders( $row, item.value );
		}

		if ( $sample.length && 'type' === item.section ) {
			$sample.get( 0 ).style.setProperty( '--v4studio-type-sample-size', formatNumber( Math.max( 1, typeSampleSize( item.value ) ) ) + 'px' );
		}

		if ( $sample.length && 'font' === item.value.kind ) {
			$sample.css( 'font-family', fontStack( item.value ) );
		}

		// A new size or font can make a preview fit or not; a box already at full width doesn't resize.
		if ( $sample.length ) {
			markCutSample( $sample.get( 0 ) );
		}

		if ( 'color' === item.value.kind ) {
			$row.find( '> code' ).text( swatchLabel( cssColorToHsla( item.value.value ), item.value.value ) );
		}

		updateSectionState( item.section );
	}

	function setStatus( $status, message, failed ) {
		$status.text( message || '' ).toggleClass( 'is-error', !! failed );
	}

	/* ---- Fonts: the old font-variables rows, from typed tokens ---- */

	var ADDED_FONT_PREFIX = '--font-custom-';
	var FONT_SAMPLE = __( 'The quick brown fox jumps over the lazy dog', 'v4studio' );

	/* The site's font list (Elementor custom fonts and Elementor's own list of names), plus the row's own family. */
	function fontFamilies( current ) {
		var fonts = Array.isArray( config.fonts ) ? config.fonts.map( String ) : [];

		if ( current && -1 === fonts.indexOf( current ) ) {
			fonts.unshift( current );
		}

		return fonts;
	}

	function fontOptions( values, current ) {
		return values.map( function ( value ) {
			return '<option value="' + escapeHtml( value ) + '"' + ( value === current ? ' selected' : '' ) + '>' + escapeHtml( value ) + '</option>';
		} ).join( '' );
	}

	/*
	 * One font token, as the old font-variables rows: the name, the family and fallback dropdowns, and the
	 * delete action; under them a full-width preview in that font. When the font is not available here, a
	 * small info button left of the preview says so in its name and tooltip, and a polite
	 * live region announces it; every row keeps the button's slot, so the previews line up. The add action is in the column label row, above the delete column (render() in
	 * Tokens_Screen), so no row's controls line grows taller and the name centres on it.
	 *
	 * The four shipped fonts (heading, body, accent, quote) have no delete action: V4
	 * Studio's classes use them, so they stay; to use fewer fonts, give several of them the same family. Their
	 * fallback dropdown takes the delete column too, so the row has no empty gap. The
	 * server refuses a delete for them anyway (trait Variable_Form).
	 */
	function fontRowHtml( item ) {
		var remove = item.added
			? '<span class="v4studio-tokens-font-actions"><button type="button" class="v4studio-tokens-font-delete" data-v4studio-font-delete aria-label="' + escapeHtml( sprintf( /* translators: %s: variable name. */ __( 'Delete %s', 'v4studio' ), item.name ) ) + '" data-tooltip="' + escapeHtml( __( 'Delete font', 'v4studio' ) ) + '">' + renderInlineIcon( 'delete-color' ) + '</button></span>'
			: '';

		return rowStart( item, 'is-font' + ( item.added ? '' : ' is-shipped' ) + ( item.isNew ? ' is-new' : '' ) )
			+ '<select data-v4studio-token-part="family" aria-label="' + escapeHtml( sprintf( /* translators: %s: variable name. */ __( 'Font family for %s', 'v4studio' ), item.name ) ) + '">' + fontOptions( fontFamilies( item.value.family ), item.value.family ) + '</select>'
			+ '<select data-v4studio-token-part="generic" aria-label="' + escapeHtml( sprintf( /* translators: %s: variable name. */ __( 'Fallback for %s', 'v4studio' ), item.name ) ) + '">' + fontOptions( GENERICS, item.value.generic ) + '</select>'
			+ remove
			+ '<span class="v4studio-tokens-font-preview">'
			+ '<span class="v4studio-tokens-font-sample" data-v4studio-token-sample style="font-family:' + escapeHtml( oneDeclaration( fontStack( item.value ) ) ) + '">' + escapeHtml( FONT_SAMPLE ) + '</span>'
			// The asterisk after a preview whose font isn't here (updateFontHint()); its name is the reason.
			+ '<button type="button" class="v4studio-tokens-font-missing" data-v4studio-font-missing hidden>*</button>'
			+ '</span>'
			+ '<span class="screen-reader-text v4studio-tokens-font-hint" data-v4studio-font-hint role="status" aria-live="polite"></span>'
			+ rowEnd( item );
	}

	/*
	 * The Fonts panel. Its accordion item holds only Add to Variables, as Fluid Size and Layout Width do.
	 * - Each row picks a family from this site's list (Elementor custom fonts plus Elementor's own font list,
	 *   all names sent with the page; Font_Discovery) and a fallback from GENERICS.
	 * - "+" adds a font of the site's own as --font-custom-<family-slug> (addedFontName()); only those can be
	 *   deleted, and the server allows nothing else (trait Variable_Form).
	 * - The preview uses fonts already on this computer, Elementor custom fonts, and Google Fonts Elementor has
	 *   already stored on this site (config.fontFaces, same-origin files only; Tokens_Screen::site_font_faces()).
	 *   When a family can't be drawn, the preview shows the fallback with an asterisk after it, whose tooltip
	 *   says why (the panel's description explains the asterisk), and a screen reader hears
	 *   it, and hears when the font is drawn again (updateFontHint()).
	 * - V4 Studio downloads no fonts. Elementor loads the fonts that pages use, on its own.
	 */
	function fontsHtml( items ) {
		var shown = items.filter( function ( item ) {
			return ! item.deleted;
		} );

		return '<div class="v4studio-tokens-rows is-fonts">' + shown.map( function ( item ) {
			return item.value && 'font' === item.value.kind ? fontRowHtml( item ) : itemHtml( item );
		} ).join( '' ) + '</div>';
	}

	/*
	 * The generic family a font is drawn like: monospace for code fonts, serif for serif and slab faces,
	 * cursive for script faces, otherwise sans-serif. By name, since the site's font list carries no
	 * classification; a name it cannot place is sans-serif, the most common kind.
	 */
	function fallbackFor( family ) {
		var name = String( family || '' ).toLowerCase();

		if ( /mono|code|courier|consol|menlo|typewriter/.test( name ) ) {
			return 'monospace';
		}

		if ( /script|hand|brush|pacifico|dancing|caveat|cursive|lobster|satisfy/.test( name ) ) {
			return 'cursive';
		}

		if ( /sans/.test( name ) ) {
			return 'sans-serif';
		}

		if ( /serif|slab|garamond|georgia|times|playfair|merriweather|lora|baskerville|didot|bodoni|caslon|crimson|libre baskerville|cormorant|spectral|fraunces|dm serif|source serif|noto serif|pt serif|roboto slab/.test( name ) ) {
			return 'serif';
		}

		return 'sans-serif';
	}

	/* Sets the suggested fallback when it differs, and says so in the row's live hint. */
	function suggestFallback( item, $field ) {
		var generic = fallbackFor( item.value.family );
		var $row = $field.closest( '[data-v4studio-token]' );

		if ( ! item.value.family || generic === item.value.generic ) {
			return;
		}

		item.value.generic = generic;
		$row.find( '[data-v4studio-token-part="generic"]' ).val( generic ).trigger( 'change' );
		$row.find( '[data-v4studio-font-hint]' ).text( text( 'fallbackSuggested', 'Fallback set to %1$s to match %2$s. You can change it.' ).replace( '%1$s', generic ).replace( '%2$s', item.value.family ) );
	}

	function fontSlug( family ) {
		return String( family || '' ).toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-+|-+$/g, '' ).slice( 0, 44 ).replace( /-+$/, '' ) || 'font';
	}

	/*
	 * An added font is named --font-custom-<family>, the scheme save_variables accepts (a second Inter
	 * becomes --font-custom-inter-2). Names in use on the screen or in the stored source are skipped.
	 */
	function addedFontName( family, except ) {
		var used = {};
		var base = ADDED_FONT_PREFIX + fontSlug( family );
		var name = base;
		var suffix = 2;

		tokens.rows.forEach( function ( row ) {
			used[ row.name ] = true;
		} );
		SECTION_KEYS.forEach( function ( key ) {
			tokens.sections[ key ].items.forEach( function ( item ) {
				if ( item !== except ) {
					used[ item.name ] = true;
				}
			} );
		} );

		while ( used[ name ] ) {
			name = base + '-' + suffix;
			suffix++;
		}

		return name;
	}

	function addFont() {
		var used = tokens.sections.fonts.items.map( function ( item ) {
			return item.value && item.value.family;
		} );
		var families = fontFamilies( '' );
		var family = families.filter( function ( font ) {
			return -1 === used.indexOf( font );
		} )[ 0 ] || families[ 0 ] || 'Inter';
		var item = { section: 'fonts', alias: false, added: true, isNew: true, targets: [], stored: null, def: null, error: '', value: { kind: 'font', family: family, generic: 'sans-serif' } };

		item.name = addedFontName( family, item );
		tokens.sections.fonts.items.push( item );
		renderSection( 'fonts' );
		focusFontField( item.name, 'family' );
	}

	function deleteFont( item ) {
		var items = tokens.sections.fonts.items;
		var index = items.indexOf( item );
		var neighbour = items.slice( 0, index ).reverse().filter( function ( other ) {
			return ! other.deleted;
		} )[ 0 ];

		if ( item.isNew ) {
			items.splice( index, 1 );
		} else {
			item.deleted = true;
		}

		renderSection( 'fonts' );
		// Focus stays in the table: the row above's family, as the row itself is gone.
		focusFontField( neighbour ? neighbour.name : '', 'family' );
	}

	/* Focus a row's field once the shared dropdown has drawn its button (on the next turn). */
	function focusFontField( name, part ) {
		window.setTimeout( function () {
			var $row = sectionElement( 'fonts' ).find( '[data-v4studio-token="' + String( name ).replace( /"/g, '' ) + '"]' );
			var $field = $row.find( '[data-v4studio-token-part="' + part + '"]' );
			var $button;

			// The row was just drawn: its custom dropdown is made now rather than when the page notices it.
			initV4StudioSelects( $row );
			$button = $field.next( '[data-v4studio-select-control]' ).find( '.v4studio-select-button' );
			( $button.length ? $button : $field ).trigger( 'focus' );
		}, 0 );
	}

	/*
	 * Whether a family can be drawn here (a site font that loaded, or one on this computer): text drawn in
	 * it measures differently from the same text in the generic families alone. Unknown -- no canvas, or no
	 * font loading API -- counts as available, so no note is shown on a guess.
	 */
	function fontAvailable( family ) {
		var sample = 'mmmmmmmmmmlli 1WQ@';
		var context = fontAvailable.context;

		if ( ! family || ! document.fonts ) {
			return true;
		}

		if ( undefined === context ) {
			try {
				context = fontAvailable.context = document.createElement( 'canvas' ).getContext( '2d' ) || null;
			} catch ( error ) {
				context = fontAvailable.context = null;
			}
		}

		if ( ! context ) {
			return true;
		}

		return [ 'monospace', 'serif', 'sans-serif' ].some( function ( generic ) {
			var base;

			context.font = '72px ' + generic;
			base = context.measureText( sample ).width;
			context.font = '72px "' + String( family ).replace( /["\\]/g, '' ) + '", ' + generic;

			return context.measureText( sample ).width !== base;
		} );
	}

	function updateFontHint( item ) {
		var $row = sectionElement( 'fonts' ).find( '[data-v4studio-token="' + String( item.name ).replace( /"/g, '' ) + '"]' );
		var missing = !! item.value && 'font' === item.value.kind && ! fontAvailable( item.value.family );
		var $hint = $row.find( '[data-v4studio-font-hint]' );
		var reason = missing ? text( 'fontMissingReason', 'This font isn\'t loaded on this site or installed on your computer, so the preview shows the %s fallback.' ).replace( '%s', item.value.generic ) : '';
		var message = missing ? text( 'fontMissing', '%1$s isn\'t loaded on this site or installed on your computer, so the preview shows the %2$s fallback.' ).replace( '%1$s', item.value.family ).replace( '%2$s', item.value.generic ) : '';

		// Drawn again after it wasn't: say so too.
		if ( ! missing && $row.find( '[data-v4studio-token-sample]' ).hasClass( 'is-fallback' ) && item.value && item.value.family ) {
			message = text( 'fontAvailable', '%s is available, so the preview shows it.' ).replace( '%s', item.value.family );
		}

		$row.find( '[data-v4studio-token-sample]' ).toggleClass( 'is-fallback', missing );
		$row.find( '[data-v4studio-font-missing]' ).prop( 'hidden', ! missing ).attr( { 'aria-label': reason || null, 'data-tooltip': reason || null } );

		if ( $hint.text() !== message ) {
			$hint.text( message );
		}
	}

	/* Load a family's site files (if any), then say whether its preview is the real font. */
	function previewFont( item ) {
		registerSiteFontFace( item.value.family ).then( function () {
			updateFontHint( item );
			markCutSamples( sectionElement( 'fonts' ) );
		} );
	}

	/*
	 * A Fonts or Type Scale preview fades at its right edge only when it is cut off (is-cut, admin.css): a
	 * preview that fits shows every letter, and the asterisk after a missing font stays right after the text.
	 * Checked when a panel is drawn, whenever a preview's box changes size (the window, the narrow two-line
	 * layout, a closed panel opening: its previews measure 0 until then), when its font or size changes, and
	 * after fonts load, since a loaded font changes the text's width.
	 */
	function sampleIsCut( element ) {
		return element.scrollWidth > element.clientWidth + 1;
	}

	function markCutSample( element ) {
		element.classList.toggle( 'is-cut', sampleIsCut( element ) );
	}

	function markCutSamples( $root ) {
		( $root || $( document ) ).find( '[data-v4studio-token-sample]' ).each( function () {
			markCutSample( this );
		} );
	}

	// Made when the first preview is watched, not when the script loads, so the page's other observers come first.
	var sampleCutObserver;

	function sampleObserver() {
		if ( undefined === sampleCutObserver ) {
			sampleCutObserver = window.ResizeObserver ? new window.ResizeObserver( function ( entries ) {
				entries.forEach( function ( entry ) {
					markCutSample( entry.target );
				} );
			} ) : null;
		}

		return sampleCutObserver;
	}

	function watchSampleCuts( $root ) {
		var observer = sampleObserver();

		$root.find( '[data-v4studio-token-sample]' ).each( function () {
			markCutSample( this );

			if ( observer ) {
				observer.observe( this );
			}
		} );
	}

	function unwatchSampleCuts( $root ) {
		if ( sampleCutObserver && 'function' === typeof sampleCutObserver.unobserve ) {
			$root.find( '[data-v4studio-token-sample]' ).each( function () {
				sampleCutObserver.unobserve( this );
			} );
		}
	}

	function initSampleCuts() {
		var recheck = function () {
			markCutSamples();
		};

		if ( document.fonts ) {
			if ( document.fonts.ready && 'function' === typeof document.fonts.ready.then ) {
				document.fonts.ready.then( recheck );
			}
			if ( 'function' === typeof document.fonts.addEventListener ) {
				document.fonts.addEventListener( 'loadingdone', recheck );
			}
		}

		// Without ResizeObserver, a window resize is the only size change seen.
		if ( ! sampleObserver() ) {
			$( window ).on( 'resize.v4studioSampleCuts', recheck );
		}
	}

	/* ---- Generators ---- */

	/* The Color Harmony from Hex control: a round swatch and hex field, from the shared colour control. */
	function renderPaletteHexControl( hex ) {
		var hsla = cssColorToHsla( hex );
		var $target = $( '[data-v4studio-palette-hex-control]' );
		var $control;

		if ( ! hsla || ! $target.length ) {
			return;
		}

		$target.html( renderColorPicker( '--color-primary', hex, hsla, ' data-v4studio-palette-hex-generator' ) );
		$control = $target.find( '.v4studio-color-control' );
		$control.find( '.v4studio-color-button' ).attr( 'aria-describedby', 'v4studio-tokens-help-harmony' ).after( '<input class="v4studio-color-value v4studio-tokens-hex-value" type="text" data-v4studio-palette-hex value="' + escapeAttr( hex.toUpperCase() ) + '" maxlength="7" spellcheck="false" aria-label="' + escapeAttr( __( 'Primary color as hex', 'v4studio' ) ) + '" aria-describedby="v4studio-tokens-help-harmony">' );
		$control.find( '.v4studio-color-slider[data-channel="a"]' ).closest( '.v4studio-color-slider-row' ).prop( 'hidden', true );
		$control.find( '.v4studio-color-mode' ).val( 'hex' ).prop( 'hidden', true );
		rememberAuthoredColorValue( $control, hex );
	}

	function setPaletteHex( hex ) {
		hex = normalizeHexColor( hex );

		if ( hex && ! $( '[data-v4studio-palette-hex-generator]' ).length ) {
			renderPaletteHexControl( hex );
		} else if ( hex ) {
			syncSwatch( $( '[data-v4studio-palette-hex-control]' ), hex );
			$( '[data-v4studio-palette-hex]' ).val( hex.toUpperCase() );
		}
	}

	/* The palette is regenerated as the colour or the harmony changes. */
	function generateHarmonyPalette() {
		var values = paletteFromHarmony( $( '[data-v4studio-palette-hex]' ).val(), String( $( '[data-v4studio-palette-harmony]' ).val() || 'monochromatic' ) );

		applyPaletteValues( values );
		setStatus( sectionStatus( 'palette' ), values ? __( 'Palette generated. Add to Variables to use it.', 'v4studio' ) : __( 'Enter a color as six-digit hex, such as #3a5ae9.', 'v4studio' ), ! values );
	}

	/* Take the generated colours into the preview; colours a palette does not generate stay as they are. */
	function applyPaletteValues( values ) {
		if ( ! values ) {
			return;
		}

		tokens.sections.palette.items.forEach( function ( item ) {
			if ( -1 !== GENERATED_COLORS.indexOf( item.name ) && normalizeHexColor( values[ item.name ] ) ) {
				item.value = { kind: 'color', value: normalizeHexColor( values[ item.name ] ) };
				item.error = '';
			}
		} );

		setPaletteHex( values[ '--color-primary' ] );
		renderSection( 'palette' );
	}

	function setColorValue( item, hex ) {
		var $row = sectionElement( 'palette' ).find( '[data-v4studio-token="' + escapeSelectorValue( item.name ) + '"]' );

		item.value = { kind: 'color', value: hex };
		item.error = '';
		syncSwatch( $row, hex );
		refreshRow( item );
	}

	/* Editing a brand colour refreshes its Dark and Light partners, as a generated palette would. */
	function refreshBrandPartners( item ) {
		if ( ! /^--color-(primary|secondary|tertiary|accent)$/.test( item.name ) ) {
			return;
		}

		[ 'dark', 'light' ].forEach( function ( direction ) {
			var partner = findItem( item.name + '-' + direction );
			var hex = brandPartner( item.value.value, direction );

			if ( partner && hex && 'color' === partner.value.kind ) {
				setColorValue( partner, hex );
			}
		} );

		if ( '--color-primary' === item.name ) {
			setPaletteHex( item.value.value );
		}
	}

	function metricTypeSize( base, step, moduleSize, stepUnit ) {
		var sign = step < 0 ? -1 : 1;
		var remaining = Math.abs( step );
		var size = base;
		var completed = 0;

		while ( remaining > 0 ) {
			size += sign * stepUnit * ( 1 + Math.floor( completed / moduleSize ) ) * Math.min( 1, remaining );
			completed++;
			remaining--;
		}

		return Math.max( 8, size );
	}

	/*
	 * The Type Scale preset. The dropdown is the generator's setting,
	 * not a description of the saved values: it opens on Studio Default, keeps the preset last chosen when
	 * a row is edited by hand, and has no "Custom" entry. Choosing Studio Default shows the shipped scale
	 * (each row's shipped model) as changes to add; a ratio or Metric builds the scale from the base size.
	 */
	function applyTypeScale() {
		var $section = sectionElement( 'type' );
		var preset = String( $section.find( '[data-v4studio-type-preset]' ).val() || 'studio-default' );
		var base = scaleBase( 'type' );
		var moduleSize = Math.round( clamp( $section.find( '[data-v4studio-type-module]' ).val(), 1, 12 ) );
		var stepUnit = clamp( $section.find( '[data-v4studio-type-step]' ).val(), 1, 24 );
		var ratio = clamp( preset, 1.05, 1.8 );

		$section.find( '[data-v4studio-type-scale-fields]' ).prop( 'hidden', 'studio-default' === preset );
		$section.find( '[data-v4studio-type-metric-fields]' ).prop( 'hidden', 'metric' !== preset );

		tokens.sections.type.items.forEach( function ( item ) {
			var step = TYPE_STEPS[ item.name ];
			var factor;
			var min;

			if ( 'studio-default' === preset ) {
				if ( item.def && isEditable( item.def ) ) {
					item.value = cloneModel( item.def );
					item.error = '';
				}

				return;
			}

			if ( undefined === step || ! isFluid( item.stored ) ) {
				return;
			}

			factor = 'metric' === preset ? metricTypeSize( 16, step, moduleSize, stepUnit ) / 16 : Math.pow( ratio, step );
			min = Math.max( 8, base.min * factor );
			item.value = withViewport( { kind: 'size', mode: 'fluid', min: roundTo( min, 2 ), max: roundTo( Math.max( min, base.max * factor ), 2 ) }, sectionViewport( 'type' ) );
		} );

		renderSection( 'type' );
	}

	function scaleItemFromBase( item, base ) {
		item.value = withViewport( { kind: 'size', mode: 'fluid', min: roundTo( base.min * item.multiplier, 2 ), max: roundTo( base.max * item.multiplier, 2 ) }, sectionViewport( item.section ) );
	}

	/*
	 * The View Port of a section (Type Scale, Fluid Spacing, Fluid Size, Fluid Radius; editable).
	 * It is not stored on its own: it is read from the section's fluid tokens, each of which carries its
	 * own (the server reads it back from the clamp()). The fields show the one most tokens use; when they
	 * use more than one, a note says so, and setting the View Port puts every fluid token on the one range.
	 */
	function viewportRanges( key ) {
		var counts = {};

		tokens.sections[ key ].items.forEach( function ( item ) {
			var range;

			if ( isFluid( item.value ) ) {
				range = viewportOf( item.value );
				counts[ range.min + '-' + range.max ] = ( counts[ range.min + '-' + range.max ] || 0 ) + 1;
			}
		} );

		return Object.keys( counts ).sort( function ( a, b ) {
			return counts[ b ] - counts[ a ];
		} ).map( function ( text ) {
			var parts = text.split( '-' );

			return { min: Number( parts[ 0 ] ), max: Number( parts[ 1 ] ) };
		} );
	}

	/* The View Port to build new values on: the fields when they hold a valid one, else the tokens' own. */
	function sectionViewport( key ) {
		var $fields = sectionElement( key ).find( '[data-v4studio-tokens-viewport-edge]' );
		var min = Number( $fields.filter( '[data-v4studio-tokens-viewport-edge="min"]' ).val() );
		var max = Number( $fields.filter( '[data-v4studio-tokens-viewport-edge="max"]' ).val() );

		if ( $fields.length && isViewport( min, max ) ) {
			return { min: min, max: max };
		}

		return viewportRanges( key )[ 0 ] || { min: VIEWPORT.min, max: VIEWPORT.max };
	}

	/* The fields and their note follow the tokens, except a field being typed in. */
	function syncViewport( key ) {
		var $section = sectionElement( key );
		var ranges = viewportRanges( key );
		var range = ranges[ 0 ] || { min: VIEWPORT.min, max: VIEWPORT.max };

		if ( ! $section.find( '[data-v4studio-tokens-viewport]' ).length ) {
			return;
		}

		$section.find( '[data-v4studio-tokens-viewport-edge]' ).each( function () {
			if ( this !== document.activeElement ) {
				$( this ).val( range[ $( this ).attr( 'data-v4studio-tokens-viewport-edge' ) ] ).removeAttr( 'aria-invalid' );
			}
		} );
		$section.find( '[data-v4studio-tokens-viewport-note]' ).text( ranges.length > 1
			/* translators: %s: comma-separated view port ranges, such as 375–1440 px. */
			? sprintf( __( 'These tokens use more than one View Port (%s). Setting it puts them all on one.', 'v4studio' ), ranges.map( function ( r ) {
				return r.min + '–' + r.max + ' px';
			} ).join( ', ' ) )
			: '' );
	}

	/* A View Port field changed: a valid range goes onto every fluid token of the section at once. */
	function onViewportInput( event ) {
		var key = sectionKeyOf( event.currentTarget );
		var $section = sectionElement( key );
		var $fields = $section.find( '[data-v4studio-tokens-viewport-edge]' );
		var min = Number( $fields.filter( '[data-v4studio-tokens-viewport-edge="min"]' ).val() );
		var max = Number( $fields.filter( '[data-v4studio-tokens-viewport-edge="max"]' ).val() );
		var range = { min: min, max: max };

		if ( ! isViewport( min, max ) ) {
			// While typing ("3", "37"...) nothing is said; a value left invalid is, when the field changes.
			if ( 'change' !== event.type ) {
				return;
			}

			$( event.currentTarget ).attr( 'aria-invalid', 'true' );
			$section.find( '[data-v4studio-tokens-viewport-note]' ).text( sprintf( /* translators: 1: smallest width, 2: largest width, 3: smallest gap, all in pixels. */ __( 'Use whole px from %1$d to %2$d, the larger width at least %3$d px above the smaller.', 'v4studio' ), VIEWPORT.lowest, VIEWPORT.highest, VIEWPORT.gap ) );
			return;
		}

		$fields.removeAttr( 'aria-invalid' );
		tokens.sections[ key ].items.forEach( function ( item ) {
			if ( isFluid( item.value ) ) {
				item.value = withViewport( cloneModel( item.value ), range );
				item.error = '';
			}
		} );
		renderSection( key );
	}

	function generateScale( key ) {
		var base = scaleBase( key );

		tokens.sections[ key ].items.forEach( function ( item ) {
			if ( item.multiplier ) {
				scaleItemFromBase( item, base );
			}
		} );

		renderSection( key );
	}

	function readImagePalette( file, $status ) {
		var reader = new window.FileReader();

		setStatus( $status, text( 'loading', 'Working...' ) );
		reader.onload = function () {
			var image = new window.Image();

			image.onload = function () {
				var values = semanticColors( colorsFromImage( image, 12 ) );

				applyPaletteValues( values );
				setStatus( $status, values[ '--color-primary' ] ? __( 'Palette taken from the image. Add to Variables to use it.', 'v4studio' ) : __( 'No colors found in that image.', 'v4studio' ), ! values[ '--color-primary' ] );
			};
			image.onerror = function () {
				setStatus( $status, __( 'Could not read that image.', 'v4studio' ), true );
			};
			image.src = String( reader.result || '' );
		};
		reader.onerror = function () {
			setStatus( $status, __( 'Could not read that file.', 'v4studio' ), true );
		};
		reader.readAsDataURL( file );
	}

	/* Elementor custom fonts uploaded to THIS site, for the preview. Faces on any other host are skipped. */
	/* Resolves once the family's site files (if any) have loaded or failed; never rejects. */
	function registerSiteFontFace( family ) {
		var faces = config.fontFaces && Array.isArray( config.fontFaces[ family ] ) ? config.fontFaces[ family ] : [];
		var loads = [];

		if ( registerSiteFontFace.done[ family ] ) {
			return registerSiteFontFace.done[ family ];
		}

		if ( ! window.FontFace || ! document.fonts ) {
			return Promise.resolve();
		}

		faces.forEach( function ( face ) {
			var weight = String( face.weight || '400' ).trim().toLowerCase();
			var style = String( face.style || 'normal' ).trim().toLowerCase();
			var url;

			/*
			 * Weight and style come from font-post meta. The server checks them, but a cached
			 * transient from before that check can still deliver anything, and FontFace throws on
			 * a value it cannot parse -- so each is checked here too and falls back.
			 */
			weight = /^(?:normal|bold|\d{3}(?:\s+\d{3})?)$/.test( weight ) && ! /\b(?:0\d\d|000)\b/.test( weight ) ? weight : '400';
			style = /^(?:normal|italic|oblique)$/.test( style ) ? style : 'normal';

			if ( '' === String( face.url || '' ).trim() ) {
				return;
			}

			try {
				url = new window.URL( String( face.url ), window.location.href );

				if ( url.origin !== window.location.origin ) {
					return;
				}

				loads.push( new window.FontFace( family, 'url("' + url.href.replace( /["\\]/g, '' ) + '")', { weight: weight, style: style } ).load().then( function ( loaded ) {
					document.fonts.add( loaded );
				} ).catch( function () {} ) );
			} catch ( error ) {
				// A face this browser cannot use is skipped; the others still load.
			}
		} );

		registerSiteFontFace.done[ family ] = Promise.all( loads );

		return registerSiteFontFace.done[ family ];
	}
	registerSiteFontFace.done = {};

	/* ---- Saving ---- */

	function applyItems( items, $status ) {
		var changed = items.filter( isChanged );

		sendRows( changed.map( itemRow ), changed.map( function ( item ) {
			return item.name;
		} ), $status );
	}

	/* Tokens edited in Elementor's Variables manager, listed for the Keep / Restore choice. */
	function elementorChangedItems() {
		return SECTION_KEYS.reduce( function ( items, key ) {
			return items.concat( tokens.sections[ key ].items.filter( function ( item ) {
				return item.elementorChanged;
			} ) );
		}, [] );
	}

	function sayElementorChanges() {
		var items = elementorChangedItems();
		var $box = $( '[data-v4studio-tokens-elementor]' );

		$box.find( '[data-v4studio-tokens-elementor-keep], [data-v4studio-tokens-elementor-restore]' ).prop( 'disabled', tokens.saving );

		if ( ! items.length ) {
			$box.prop( 'hidden', true );
			return;
		}

		$box.find( '[data-v4studio-tokens-elementor-text]' ).text( sprintf(
			/* translators: 1: number of design tokens, 2: comma-separated token names, such as "--font-heading, --color-primary". */
			_n( '%1$d token was changed in Elementor\'s Variables manager: %2$s. This screen shows Elementor\'s value. Keep it, or restore V4 Studio\'s value?', '%1$d tokens were changed in Elementor\'s Variables manager: %2$s. This screen shows Elementor\'s values. Keep them, or restore V4 Studio\'s values?', items.length, 'v4studio' ),
			items.length,
			items.map( function ( item ) {
				return item.name;
			} ).join( ', ' )
		) );
		$box.prop( 'hidden', false );
	}

	/* Keep: V4 Studio's copy takes the values Elementor holds; nothing is written to Elementor. */
	function keepElementorValues() {
		var items = elementorChangedItems();

		sendRows( items.map( function ( item ) {
			return withLive( { op: 'keep', name: item.name }, item );
		} ), items.map( function ( item ) {
			return item.name;
		} ), $( '[data-v4studio-tokens-elementor-status]' ), __( 'Kept Elementor\'s values. V4 Studio now uses them too.', 'v4studio' ) );
	}

	/* Restore: V4 Studio's stored values are written back to Elementor. */
	function restoreV4Values() {
		var items = elementorChangedItems().filter( function ( item ) {
			return item.v4copy;
		} );

		sendRows( items.map( function ( item ) {
			return itemRow( $.extend( {}, item, { value: cloneModel( item.v4copy ), stored: item.stored || item.v4copy, deleted: false } ) );
		} ), items.map( function ( item ) {
			return item.name;
		} ), $( '[data-v4studio-tokens-elementor-status]' ) );
	}

	/* One save of typed rows; `names` are the items it applies (they take the stored value back). */
	function sendRows( rows, names, $status, doneText ) {
		if ( ! rows.length || tokens.saving ) {
			return;
		}

		tokens.saving = true;
		SECTION_KEYS.forEach( updateSectionState );
		sayElementorChanges();
		setStatus( $status, text( 'loading', 'Working...' ) );

		post( 'save_variables', { revision: tokens.revision, rows: JSON.stringify( rows ) } ).done( function ( response ) {
			var data = response && response.data ? response.data : {};
			// Elementor's problems, and the tokens it holds that V4 Studio could not take over (adoptionFailed).
			var failed = ( data.import && Array.isArray( data.import.failed ) ? data.import.failed.length : 0 ) + ( Array.isArray( data.adoptionFailed ) ? data.adoptionFailed.length : 0 );

			tokens.saving = false;
			tokens.revision = String( data.revision || tokens.revision );
			tokens.rows = Array.isArray( data.rows ) ? data.rows : tokens.rows;
			// Deleted fonts leave the screen; added ones are now stored like any other token.
			tokens.sections.fonts.items = tokens.sections.fonts.items.filter( function ( item ) {
				return ! item.deleted || -1 === ( data.deleted || [] ).indexOf( item.name );
			} );
			refreshStored( tokens.rows, names );
			SECTION_KEYS.forEach( renderSection );
			sayElementorChanges();
			setStatus( $status, failed ? sprintf( /* translators: %d: number of problems Elementor reported. */ _n( 'Applied. Elementor reported %d problem.', 'Applied. Elementor reported %d problems.', failed, 'v4studio' ), failed ) : ( doneText || __( 'Applied to Elementor.', 'v4studio' ) ), failed > 0 );
		} ).fail( function ( xhr ) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : {};

			tokens.saving = false;
			( data.errors || [] ).forEach( function ( error ) {
				var item = findItem( String( error.name || '' ) );

				if ( item ) {
					item.error = String( error.message || '' );
				}
			} );
			SECTION_KEYS.forEach( renderSection );
			sayElementorChanges();
			setStatus( $status, data.message || 'Could not apply. Nothing was changed.', true );
		} );
	}

	/* ---- Events ---- */

	function itemFromEvent( element ) {
		return findItem( String( $( element ).closest( '[data-v4studio-token]' ).data( 'v4studioToken' ) || '' ) );
	}

	function onTokenInput( event ) {
		var $field = $( event.currentTarget );
		var part = String( $field.data( 'v4studioTokenPart' ) || '' );
		var item = itemFromEvent( $field );
		var number = parseFloat( $field.val() );
		var target;
		var base;

		if ( ! item ) {
			return;
		}

		item.error = '';

		if ( item.alias && ( 'alias' === item.value.kind || item.resolved ) && -1 !== [ 'min', 'max', 'number', 'unit', 'px' ].indexOf( part ) && ! unlinkAlias( item, $field ) ) {
			return;
		}

		if ( ( 'min' === part || 'max' === part ) && isFluid( item.value ) && ! Number.isNaN( number ) ) {
			item.value[ part ] = clamp( Math.max( MIN_PX[ item.name ] || 0, number ), 0, 4000 );
		} else if ( 'px' === part && isFixed( item.value ) && ! Number.isNaN( number ) ) {
			// A length typed or dragged in px is saved in rem, on the 16px root.
			item.value = { kind: 'size', mode: 'fixed', number: roundTo( clamp( Math.max( MIN_PX[ item.name ] || 0, number ), 0, 4000 ) / ROOT_PX, 4 ), unit: 'rem' };
		} else if ( 'number' === part && isFixed( item.value ) && ! Number.isNaN( number ) ) {
			item.value.number = number;
		} else if ( 'unit' === part && isFixed( item.value ) ) {
			item.value.unit = String( $field.val() );
		} else if ( 'text' === part && ( isTextValue( item.value ) || ( item.alias && 'alias' === item.value.kind ) ) ) {
			// Text typed for a linked alias gives it a value of its own, as its sliders do.
			if ( 'alias' === item.value.kind ) {
				markAliasCustom( item, $field.closest( '[data-v4studio-token]' ) );
			}

			item.value = 'number' === item.value.kind ? { kind: 'number', value: String( $field.val() ) } : { kind: 'size', mode: 'expression', value: String( $field.val() ) };
		} else if ( 'multiplier' === part && ! Number.isNaN( number ) ) {
			item.multiplier = Math.max( 0.1, roundTo( number, 2 ) );
			base = scaleBase( item.section );
			scaleItemFromBase( item, base );
			$field.closest( '[data-v4studio-token]' ).find( '[data-v4studio-token-part="min"]' ).val( formatNumber( item.value.min ) );
			$field.closest( '[data-v4studio-token]' ).find( '[data-v4studio-token-part="max"]' ).val( formatNumber( item.value.max ) );
		} else if ( 'family' === part || 'generic' === part ) {
			item.value = { kind: 'font', family: 'family' === part ? String( $field.val() || '' ).trim() : item.value.family, generic: 'generic' === part ? String( $field.val() ) : item.value.generic };

			// Picking a family suggests the fallback of its kind, so text does not jump while it loads.
			if ( 'family' === part ) {
				suggestFallback( item, $field );
			}

			// A font not yet added takes its name from its family until it is saved.
			if ( item.isNew && 'family' === part ) {
				item.name = addedFontName( item.value.family, item );
				renderSection( 'fonts' );
				focusFontField( item.name, 'family' );
			}

			previewFont( item );
		} else if ( 'target' === part ) {
			target = String( $field.val() || '' );

			if ( target ) {
				item.value = { kind: 'alias', target: target };
			} else {
				// "Custom" starts from what the alias pointed at, so nothing jumps.
				base = 'alias' === item.stored.kind ? findItem( item.stored.target ) : null;
				item.value = isFluid( item.stored ) || isFixed( item.stored ) ? cloneModel( item.stored )
					: ( base && ( isFluid( base.value ) || isFixed( base.value ) ) ? cloneModel( base.value ) : { kind: 'size', mode: 'fluid', min: 16, max: 16 } );
			}

			renderSection( item.section );
			// The dropdown was drawn again; focus goes back to it, not to the top of the page.
			$field = sectionElement( item.section ).find( '[data-v4studio-token="' + item.name.replace( /"/g, '' ) + '"] .v4studio-tokens-alias-target' );
			initV4StudioSelects( $field );
			$field.find( '.v4studio-select-button' ).trigger( 'focus' );
			return;
		} else {
			return;
		}

		refreshRow( item );
	}

	/*
	 * An alias that points at a token, edited in its value controls: it takes its own value, starting
	 * from the token's, so nothing jumps. The dropdown now says "Custom" and a polite note says so;
	 * the controls are not drawn again, so focus (or a slider drag) stays where it is.
	 */
	function unlinkAlias( item, $field ) {
		var base = 'alias' === item.value.kind ? ( findItem( item.value.target ) || {} ).value : item.resolved;
		var $row = $field.closest( '[data-v4studio-token]' );

		if ( ! base || ! ( isFluid( base ) || isFixed( base ) ) ) {
			return false;
		}

		// A value worked out from an expression becomes a plain value of its own, from what it showed.
		item.value = cloneModel( base );
		markAliasCustom( item, $row );

		return true;
	}

	/* The alias row now holds a value of its own: its dropdown says "Custom" and a polite note says so. */
	function markAliasCustom( item, $row ) {
		var $select = $row.find( '[data-v4studio-token-part="target"]' );

		item.resolved = null;
		$row.removeClass( 'is-linked' );
		$select.val( '' );
		syncV4StudioSelectControl( $select );
		$( '[data-v4studio-tokens-announce]' ).text( sprintf( /* translators: %s: variable name. */ __( '%s now has a custom value', 'v4studio' ), item.name ) );
	}

	/* Every "points to" dropdown gets the width of the longest option any of them offers. */
	/*
	 * The width goes on the panels' container, so the tables sharing the grid line up whichever is open;
	 * the probe is measured there too, so a closed Aliases panel still has its width.
	 */
	function measureAliasTargets() {
		var $panel = $( '[data-v4studio-tokens-panel="aliases"]' );
		var $panels = $panel.closest( '.v4studio-tokens-panels' );
		var $control = $panel.find( '.v4studio-tokens-alias-target [data-v4studio-select-control]' ).first();
		var labels = {};
		var widest = 0;
		var $probe;

		if ( ! $control.length || ! $panels.length ) {
			return;
		}

		$panel.find( '.v4studio-tokens-alias option' ).each( function () {
			labels[ $( this ).text() ] = true;
		} );
		$probe = $control.clone().css( { position: 'absolute', visibility: 'hidden', width: 'max-content' } ).attr( 'aria-hidden', 'true' ).appendTo( $panels );
		Object.keys( labels ).forEach( function ( label ) {
			$probe.find( '.v4studio-select-value' ).text( label );
			widest = Math.max( widest, $probe.get( 0 ).getBoundingClientRect().width );
		} );
		$probe.remove();

		if ( widest > 0 ) {
			$panels.get( 0 ).style.setProperty( '--v4studio-tokens-alias-target', Math.ceil( widest ) + 'px' );
		}
	}

	function initMeasureDrag( $root ) {
		var drag = null;

		var update = function ( event ) {
			var rect = drag.wrap.getBoundingClientRect();
			var $control = $( drag.wrap ).closest( '[data-v4studio-measure-max]' );
			var limit = Number( $control.attr( 'data-v4studio-measure-max' ) ) || 4000;
			var offset = event.clientX - rect.left;

			// A % slider runs 0-100% across its track; a px one is one pixel a px.
			if ( '%' === $control.attr( 'data-v4studio-measure-unit' ) && rect.width > 0 ) {
				offset = offset / rect.width * 100;
			}

			$( drag.input ).val( formatNumber( clamp( Math.round( offset ), 0, limit ) ) ).trigger( 'input' );
		};

		$root.on( 'pointerdown', '[data-v4studio-measure-drag]', function ( event ) {
			var input = $( this ).closest( '.v4studio-measure-control' ).find( 'input' ).get( 0 );

			if ( ! input ) {
				return;
			}

			drag = { wrap: this, input: input };
			update( event );
			event.preventDefault();
		} );

		$( document ).on( 'pointermove.v4studioTokens', function ( event ) {
			if ( drag ) {
				update( event );
			}
		} ).on( 'pointerup.v4studioTokens pointercancel.v4studioTokens', function () {
			if ( drag ) {
				$( drag.input ).trigger( 'change' );
				drag = null;
			}
		} );
	}

	/* Puts a colour set elsewhere (a generator, a partner) into a swatch's control. */
	function syncSwatch( $row, value ) {
		var $control = $row.find( '.v4studio-color-control' );
		var hsla = cssColorToHsla( value );

		if ( $control.length && hsla ) {
			rememberAuthoredColorValue( $control, value );
			$control.find( '.v4studio-color-slider' ).each( function () {
				var channel = String( $( this ).data( 'channel' ) );

				$( this ).val( 'a' === channel ? Math.round( hsla.a * 100 ) : Math.round( hsla[ channel ] ) );
			} );
			refreshColorControl( $control, hsla, 1 > hsla.a ? 'rgba' : 'hex' );
		}
	}

	function closeTokenColorControls( $except ) {
		$( '[data-v4studio-tokens] .v4studio-color-control.is-open' ).not( $except || $() ).removeClass( 'is-open' );
	}

	/* A swatch's control changed: hex for opaque colours, rgba() when there is alpha to keep. */
	function onColorControlChange( $control ) {
		var item = itemFromEvent( $control );
		var hsla = getColorControlValue( $control );
		var mode;
		var value;

		if ( $control.is( '[data-v4studio-palette-hex-generator]' ) ) {
			hsla.a = 1;
			value = resolveAuthoredColorValue( $control, formatColorByMode( hsla, 'hex' ) );
			refreshColorControl( $control, hsla, 'hex' );
			$control.find( '[data-v4studio-palette-hex]' ).val( value.toUpperCase() );
			generateHarmonyPalette();
			return;
		}

		if ( ! item ) {
			return;
		}

		if ( $control.is( '[data-v4studio-color-neutral]' ) ) {
			hsla.h = 0;
			hsla.s = 0;
		}

		mode = 1 > hsla.a ? 'rgba' : 'hex';
		value = resolveAuthoredColorValue( $control, formatColorByMode( hsla, mode ) );
		refreshColorControl( $control, hsla, mode );
		$control.closest( '.v4studio-tool-swatch' ).find( '> code' ).css( 'color', getReadableColorText( hsla ) );
		item.value = { kind: 'color', value: value };
		item.error = '';
		refreshRow( item );
	}

	function initColorControls( $root ) {
		var $field = null;

		var fromPointer = function ( event ) {
			var native = event.originalEvent || event;
			var rect = $field[0].getBoundingClientRect();
			var $control = $field.closest( '.v4studio-color-control' );
			var hsla = hsvToHsla(
				$control.find( '.v4studio-color-slider[data-channel="h"]' ).val(),
				clamp( ( ( native.clientX - rect.left ) / rect.width ) * 100, 0, 100 ),
				clamp( 100 - ( ( native.clientY - rect.top ) / rect.height ) * 100, 0, 100 ),
				clamp( $control.find( '.v4studio-color-slider[data-channel="a"]' ).val(), 0, 100 ) / 100
			);

			$control.find( '.v4studio-color-slider[data-channel="s"]' ).val( Math.round( hsla.s ) );
			$control.find( '.v4studio-color-slider[data-channel="l"]' ).val( Math.round( hsla.l ) );
			rememberAuthoredColorValue( $control, '' );
			onColorControlChange( $control );
		};

		$root.on( 'click', '.v4studio-color-button', function ( event ) {
			var $control = $( this ).closest( '.v4studio-color-control' );
			var open = ! $control.hasClass( 'is-open' );

			event.preventDefault();
			event.stopPropagation();
			closeTokenColorControls( $control );
			$control.toggleClass( 'is-open', open );

			if ( open ) {
				positionColorPopover( $control );
			} else {
				refreshBrandPartners( itemFromEvent( $control ) || {} );
			}
		} );

		$root.on( 'click', '.v4studio-color-popover', function ( event ) {
			event.stopPropagation();
		} );

		$root.on( 'click', '.v4studio-color-done', function ( event ) {
			var $control = $( this ).closest( '.v4studio-color-control' );

			event.preventDefault();
			$control.removeClass( 'is-open' );
			refreshBrandPartners( itemFromEvent( $control ) || {} );
		} );

		$root.on( 'input change', '.v4studio-color-slider, .v4studio-color-mode', function () {
			var $control = $( this ).closest( '.v4studio-color-control' );

			rememberAuthoredColorValue( $control, '' );
			onColorControlChange( $control );
		} );

		$root.on( 'change', '.v4studio-color-value', function () {
			var $control = $( this ).closest( '.v4studio-color-control' );
			var typed = String( $( this ).val() || '' ).trim();
			var hsla = cssColorToHsla( typed );

			if ( ! hsla ) {
				$( this ).val( formatColorByMode( getColorControlValue( $control ), getColorMode( typed ) ) );
				return;
			}

			syncSwatch( $control.is( '[data-v4studio-palette-hex-generator]' ) ? $control.parent() : $control.closest( '[data-v4studio-token]' ), typed );
			onColorControlChange( $control );
			refreshBrandPartners( itemFromEvent( $control ) || {} );
		} );

		$root.on( 'pointerdown', '.v4studio-color-field', function ( event ) {
			event.preventDefault();
			event.stopPropagation();
			$field = $( this );
			fromPointer( event );
		} );

		$( document ).on( 'pointermove.v4studioColor', function ( event ) {
			if ( $field ) {
				event.preventDefault();
				fromPointer( event );
			}
		} ).on( 'pointerup.v4studioColor pointercancel.v4studioColor', function () {
			$field = null;
		} ).on( 'click.v4studioColor', function () {
			closeTokenColorControls();
		} );

		$( window ).on( 'resize.v4studioColor scroll.v4studioColor', positionOpenColorPopover );
	}

	function initTokens() {
		var $root = $( '[data-v4studio-tokens]' );
		var primary;

		if ( ! $root.length ) {
			return;
		}

		tokens.rows = Array.isArray( config.variableRows ) ? config.variableRows : [];
		tokens.revision = String( config.variablesRevision || '' );
		buildSections( tokens.rows );

		primary = findItem( '--color-primary' );
		setPaletteHex( primary && 'color' === primary.stored.kind ? primary.stored.value : '#3a5ae9' );


		SECTION_KEYS.forEach( renderSection );
		initSampleCuts();
		openSection( 'palette' );
		// Reset on opening, so a browser restoring the form cannot leave another preset showing.
		$root.find( '[data-v4studio-type-preset]' ).val( 'studio-default' );
		hydrateToolFieldIcons();
		$root.find( '[data-v4studio-inline-icon]' ).each( function () {
			$( this ).html( renderInlineIcon( String( $( this ).attr( 'data-v4studio-inline-icon' ) ) ) );
		} );

		// One generator is open at a time; clicking the open one keeps it open.
		$root.on( 'click', '[data-v4studio-tokens-toggle]', function () {
			var key = sectionKeyOf( this );

			// An alias shows the value of the token it points at, which another section may have changed.
			if ( 'aliases' === key && ! $( this ).closest( '[data-v4studio-tokens-section]' ).hasClass( 'is-open' ) ) {
				renderSection( 'aliases' );
			}

			openSection( key );
			refreshMeasureOverflowStates();
		} );

		$root.on( 'mouseover focusin', '.v4studio-tokens-width-track', widthTrackTooltip );
		$root.on( 'click', '[data-v4studio-contrast-toggle]', toggleContrast );
		$root.on( 'click', '[data-v4studio-contrast-use]', useShippedContrastValue );
		$root.on( 'input change', '[data-v4studio-tokens-preview] [data-v4studio-token-part]', onTokenInput );

		$root.on( 'input change', '[data-v4studio-tokens-viewport-edge]', onViewportInput );

		$root.on( 'input change', '[data-v4studio-tokens-base]', function () {
			var key = sectionKeyOf( this );

			if ( 'type' === key ) {
				applyTypeScale();
			} else if ( tokens.sections[ key ] ) {
				generateScale( key );
			}
		} );

		$root.on( 'change', '[data-v4studio-type-preset], [data-v4studio-type-module], [data-v4studio-type-step]', applyTypeScale );

		$root.on( 'click', '[data-v4studio-type-device]', function () {
			tokens.typeDevice = String( $( this ).attr( 'data-v4studio-type-device' ) || 'desktop' );
			$root.find( '[data-v4studio-type-device]' ).each( function () {
				var active = $( this ).attr( 'data-v4studio-type-device' ) === tokens.typeDevice;

				$( this ).toggleClass( 'is-active', active ).attr( 'aria-pressed', active ? 'true' : 'false' );
			} );
			tokens.sections.type.items.forEach( refreshRow );
		} );

		$root.on( 'change', '[data-v4studio-palette-harmony]', generateHarmonyPalette );

		$root.on( 'change', '[data-v4studio-palette-image]', function () {
			var file = this.files && this.files[ 0 ];

			$( '[data-v4studio-palette-image-name]' ).text( file ? file.name : __( 'No file selected', 'v4studio' ) );

			if ( file ) {
				readImagePalette( file, sectionStatus( 'palette' ) );
			}
		} );

		$root.on( 'click', '[data-v4studio-palette-random]', function () {
			applyPaletteValues( randomPalette() );
			setStatus( sectionStatus( 'palette' ), __( 'Random palette. Add to Variables to use it.', 'v4studio' ) );
		} );

		initColorControls( $root );

		// The reset in a section's header row asks first, like the other resets on V4 Studio screens.
		$root.on( 'click', '.v4studio-tokens-reset [data-v4studio-request-reset]', function () {
			$( this ).closest( '.v4studio-tokens-reset' ).addClass( 'is-confirming' ).find( '[data-v4studio-tokens-defaults]' ).trigger( 'focus' );
		} );

		$root.on( 'click', '.v4studio-tokens-reset [data-v4studio-cancel-reset]', function () {
			$( this ).closest( '.v4studio-tokens-reset' ).removeClass( 'is-confirming' ).find( '[data-v4studio-request-reset]' ).trigger( 'focus' );
		} );

		$root.on( 'click', '[data-v4studio-tokens-defaults]', function () {
			var key = sectionKeyOf( this );

			$( this ).closest( '.v4studio-tokens-reset' ).removeClass( 'is-confirming' );

			tokens.sections[ key ].items.forEach( function ( item ) {
				if ( item.def && isEditable( item.def ) ) {
					item.value = cloneModel( item.def );
					item.error = '';

					if ( item.multiplier && SCALE_MULTIPLIERS[ key ] && SCALE_MULTIPLIERS[ key ][ item.name ] ) {
						item.multiplier = SCALE_MULTIPLIERS[ key ][ item.name ];
					}
				}
			} );
			renderSection( key );
			setStatus( sectionStatus( key ), __( 'Shipped values shown. Add to Variables to use them.', 'v4studio' ) );
		} );

		$root.on( 'click', '[data-v4studio-tokens-discard]', function () {
			var key = sectionKeyOf( this );

			// A font not yet added goes; a deleted one comes back. A shipped token missing from the source has
			// nothing saved to go back to, so it stays offered.
			tokens.sections[ key ].items = tokens.sections[ key ].items.filter( function ( item ) {
				return ! item.isNew;
			} );
			tokens.sections[ key ].items.forEach( function ( item ) {
				item.value = cloneModel( item.stored || item.offer || null );
				item.deleted = false;
				item.error = '';
			} );
			renderSection( key );
			setStatus( sectionStatus( key ), '' );
		} );

		$root.on( 'click', '[data-v4studio-font-add]', function () {
			addFont();
		} );

		$root.on( 'click', '[data-v4studio-font-delete]', function () {
			var item = itemFromEvent( this );

			if ( item && item.added ) {
				deleteFont( item );
			}
		} );

		$root.on( 'click', '[data-v4studio-tokens-apply]', function () {
			var key = sectionKeyOf( this );

			applyItems( sectionChanges( key ), sectionStatus( key ) );
		} );

		$root.on( 'click', '[data-v4studio-tokens-apply-all]', function () {
			applyItems( allChanges(), $( '[data-v4studio-tokens-all-status]' ) );
		} );

		initMeasureDrag( $root );

		$( window ).on( 'beforeunload', function () {
			return editedChanges().length ? __( 'You have changes that are not applied.', 'v4studio' ) : undefined;
		} );

		$root.on( 'click', '[data-v4studio-tokens-elementor-keep]', function () {
			keepElementorValues();
		} );

		$root.on( 'click', '[data-v4studio-tokens-elementor-restore]', function () {
			restoreV4Values();
		} );

		sayMissing();
		sayElementorChanges();
		tokens.ready = true;
	}

	/* ---------------------------------------------------------------- *
	 * The screen's site action: Reset all, answered by the admin page
	 * ---------------------------------------------------------------- */

	function runButton( $button, action, data, confirmText, done ) {
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}

		$button.prop( 'disabled', true );

		post( action, data ).done( function ( response ) {
			done( response && response.success, responseMessage( response, '' ) );
		} ).fail( function ( xhr ) {
			done( false, responseMessage( xhr, __( 'Something went wrong. Nothing was changed.', 'v4studio' ) ) );
		} ).always( function () {
			$button.prop( 'disabled', false );
		} );
	}

	function reloadAfter( ok, message ) {
		setStatus( $( '[data-v4studio-tokens-all-status]' ), message || ( ok ? text( 'saved', 'Saved.' ) : __( 'Something went wrong.', 'v4studio' ) ), ! ok );

		if ( ok ) {
			window.location.reload();
		}
	}

	function initSiteActions() {
		$( document ).on( 'click', '[data-v4studio-tokens-reset-all]', function () {
			runButton( $( this ), 'reset_design_system', { field: 'variables' }, __( 'Reset every variable to the values V4 Studio ships with?', 'v4studio' ), reloadAfter );
		} );
	}

	/* ---------------------------------------------------------------- *
	 * window.V4StudioTokens.load( rows, revision ): the admin page's import hands this screen the server's rows
	 * (admin.js). Items with changes that are not saved keep them. Nothing here posts anything.
	 * ---------------------------------------------------------------- */

	function loadRows( rows, revision ) {
		if ( ! Array.isArray( rows ) || ! tokens.sections.palette ) {
			return;
		}

		tokens.revision = String( revision || tokens.revision );
		tokens.rows = rows;
		refreshStored( tokens.rows, tokens.rows.map( function ( row ) {
			return row.name;
		} ).filter( function ( name ) {
			var item = findItem( name );

			return item && ! isChanged( item );
		} ) );
		SECTION_KEYS.forEach( renderSection );
	}

	window.V4StudioTokens = { load: loadRows };

	/*
	 * A dropdown menu from this screen is at least as wide as its longest option, so no option wraps.
	 * Marked as the menu is added, before it is painted.
	 */
	function initTokensSelectMenuWidth() {
		var observer;

		if ( ! window.MutationObserver ) {
			return;
		}

		observer = new window.MutationObserver( function ( mutations ) {
			mutations.forEach( function ( mutation ) {
				$( mutation.addedNodes ).filter( '[data-v4studio-select-menu]' ).each( function () {
					var $menu = $( this );
					var $select = $menu.data( 'v4studioSelectSource' );
					var right;

					if ( ! $select || ! $select.closest( '[data-v4studio-tokens]' ).length ) {
						return;
					}

					$menu.addClass( 'v4studio-tokens-select-menu' );
					right = this.getBoundingClientRect().right;

					if ( right > window.innerWidth ) {
						$menu.css( 'left', Math.max( 0, parseFloat( $menu.css( 'left' ) ) - ( right - window.innerWidth ) ) );
					}
				} );
			} );
		} );
		observer.observe( document.body, { childList: true } );
	}

	$( function () {
		initMeasureOverflowStates();
		initTokens();
		initSiteActions();
		// Every dropdown on the screen is the shared custom dropdown; ones drawn later are enhanced as they appear.
		initV4StudioSelects();
		initV4StudioSelectBehaviour();
		initTokensSelectMenuWidth();
	} );
}( jQuery ) );
