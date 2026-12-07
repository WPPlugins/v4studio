<?php
/**
 * The Tokens screen: its markup, its script and its save endpoint, as one unit.
 *
 * Registered from the plugin bootstrap. V4 Studio's admin page calls render(); the screen's script
 * (`v4studio-tokens`, settings in `v4studioTokens`) loads on that page and needs nothing from the
 * page's own script. The endpoint, `v4studio_save_variables`, takes typed rows only: each value is
 * built and checked by Design_Token_Value (Variable_Form), and no `css` parameter is read.
 *
 * @package V4STUDIO
 */

namespace V4STUDIO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-category-icons.php';
require_once dirname( __DIR__ ) . '/class-design-token-value.php';
require_once __DIR__ . '/traits/trait-variable-form.php';
require_once __DIR__ . '/traits/trait-design-source-store.php';

final class Tokens_Screen {
	use Admin_Request;
	use Admin_Import_Helpers;
	use Font_Discovery;
	use Design_Source_Store;
	use Variable_Form;


	private static ?Tokens_Screen $instance = null;

	private CSS_Parser $parser;
	private Elementor_Design_System_Service $service;

	public static function instance(): Tokens_Screen {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function __construct( ?CSS_Parser $parser = null, ?Elementor_Design_System_Service $service = null ) {
		$this->parser  = $parser ?? new CSS_Parser( new Validator() );
		$this->service = $service ?? new Elementor_Design_System_Service();
	}

	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );

		foreach ( $this->ajax_action_names() as $action ) {
			add_action( 'wp_ajax_v4studio_' . $action, [ $this, 'ajax_' . $action ] );
		}
	}

	/** The AJAX actions this screen answers. */
	private function ajax_action_names(): array {
		return [
			'save_variables',
		];
	}

	public function enqueue(): void {
		if ( 'v4studio' !== $this->get_admin_page_param() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$script = Asset_Path::shipped_asset( 'assets/tokens.js' );
		$css    = (string) ( Plugin::get_settings()['variables_css'] ?? '' );

		// Scalars before the call, so the dependency array is the first [...] in it.
		$script_url = $script['url'];
		$script_ver = $script['version'];

		wp_enqueue_script( 'v4studio-tokens', $script_url, [ 'jquery', 'wp-i18n' ], $script_ver, true );
		wp_set_script_translations( 'v4studio-tokens', 'v4studio' );
		wp_localize_script(
			'v4studio-tokens',
			'v4studioTokens',
			[
				'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
				'nonces'            => $this->nonces(),
				'fonts'             => $this->get_font_options(),
				'fontFaces'         => $this->site_font_faces(),
				'variableRows'      => $this->variable_form_rows( $css ),
				'variablesRevision' => $this->variables_revision( $css ),
				'i18n'              => [
					'loading'           => __( 'Working...', 'v4studio' ),
					'saved'             => __( 'Saved.', 'v4studio' ),
					/* translators: %s: a generic font family, such as "sans-serif". */
					'fontMissingReason' => __( 'This font isn\'t loaded on this site or installed on your computer, so the preview shows the %s fallback.', 'v4studio' ),
					/* translators: 1: a font family name. 2: a generic font family, such as "sans-serif". */
					'fontMissing'       => __( '%1$s isn\'t loaded on this site or installed on your computer, so the preview shows the %2$s fallback.', 'v4studio' ),
					/* translators: %s: a font family name. */
					'fontAvailable'     => __( '%s is available, so the preview shows it.', 'v4studio' ),
					/* translators: 1: a generic font family, such as "serif". 2: the font family it matches. */
					'fallbackSuggested' => __( 'Fallback set to %1$s to match %2$s. You can change it.', 'v4studio' ),
					/* translators: %d: a width in pixels. */
					'widerThanScreen'   => __( 'Wider than this screen: %dpx', 'v4studio' ),
					'contrastNote'      => __( 'WCAG 2: AA needs 4.5:1 for body text and 3:1 for large text (24px, or 19px bold); AAA needs 7:1. These are V4 Studio\'s own pairs; colors set in other widgets aren\'t checked.', 'v4studio' ),
					'contrastNoteLight' => __( 'Light mode only.', 'v4studio' ),
					'contrastPair'      => __( 'Pair', 'v4studio' ),
					'contrastLight'     => __( 'Light', 'v4studio' ),
					'contrastAllPass'   => __( 'All pairs pass AA', 'v4studio' ),
					'gradeAaa'          => __( 'AAA', 'v4studio' ),
					'gradeAa'           => __( 'AA', 'v4studio' ),
					'gradeLarge'        => __( 'AA large text only', 'v4studio' ),
					'gradeFail'         => __( 'Fails', 'v4studio' ),
					'notSolid'          => __( 'Not a solid color', 'v4studio' ),
					'useShipped'        => __( 'Use V4 Studio 1.1\'s Value', 'v4studio' ),
					/* translators: 1: a contrast pair, such as "Accent on Background". 2: a color value, such as "#d10000". */
					'useShippedLabel'   => __( 'Use V4 Studio 1.1\'s Value for %1$s: %2$s', 'v4studio' ),
					// The contrast check's pairs, keyed by their English names in tokens.js (CONTRAST_PAIRS).
					'contrastPairs'     => [
						'Heading on Background'         => __( 'Heading on Background', 'v4studio' ),
						'Body on Background'            => __( 'Body on Background', 'v4studio' ),
						'Body on Surface'               => __( 'Body on Surface', 'v4studio' ),
						'Primary on Background'         => __( 'Primary on Background', 'v4studio' ),
						'Primary on Surface'            => __( 'Primary on Surface', 'v4studio' ),
						'Secondary on Background'       => __( 'Secondary on Background', 'v4studio' ),
						'Tertiary on Background'        => __( 'Tertiary on Background', 'v4studio' ),
						'Accent on Background'          => __( 'Accent on Background', 'v4studio' ),
						'Button Text on Primary' => __( 'Button Text on Primary', 'v4studio' ),
						'Inverse Text on Dark Section'  => __( 'Inverse Text on Dark Section', 'v4studio' ),
					],
				],
			]
		);
	}

	/**
	 * Font files this site already holds, for the Fonts preview: Elementor's custom fonts, and the Google
	 * Fonts Elementor has stored in this site's uploads when its "Load Google Fonts Locally" setting is on
	 * (uploads/elementor/google-fonts, listed in `_elementor_local_google_fonts`). Only files under this
	 * site's uploads are offered. Nothing here asks Elementor, Google or any other host to download a font:
	 * the stored CSS files are read from disk, and Elementor's own download path is never called.
	 *
	 * @return array<string,array<int,array{url:string,weight:string,style:string}>> family => faces
	 */
	private function site_font_faces(): array {
		$faces = $this->get_elementor_custom_font_faces();

		if ( '1' !== (string) get_option( 'elementor_local_google_fonts', '0' ) ) {
			return $faces;
		}

		$stored   = get_option( '_elementor_local_google_fonts', [] );
		$uploads  = wp_upload_dir( null, false );
		$base_url = trailingslashit( (string) ( $uploads['baseurl'] ?? '' ) );
		$base_dir = realpath( (string) ( $uploads['basedir'] ?? '' ) );

		if ( ! is_array( $stored ) || '/' === $base_url || false === $base_dir ) {
			return $faces;
		}

		foreach ( array_slice( $stored, 0, 200 ) as $data ) {
			$url  = is_array( $data ) ? strtok( (string) ( $data['url'] ?? '' ), '?#' ) : '';
			$path = is_string( $url ) && 0 === strpos( $url, $base_url ) ? realpath( $base_dir . '/' . substr( $url, strlen( $base_url ) ) ) : false;

			// A stored CSS file inside this site's uploads, of a plausible size; anything else is skipped.
			if ( false === $path || 0 !== strpos( $path, $base_dir . DIRECTORY_SEPARATOR ) || '.css' !== substr( $path, -4 ) || ! is_readable( $path ) || filesize( $path ) > 262144 ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in this site's uploads.
			foreach ( $this->font_faces_in_css( (string) file_get_contents( $path ), $base_url ) as $family => $list ) {
				$faces[ $family ] = array_merge( $faces[ $family ] ?? [], $list );
			}
		}

		return $faces;
	}

	/**
	 * The @font-face rules of a stored Google Fonts CSS file, as faces whose file is in this site's uploads.
	 *
	 * @return array<string,array<int,array{url:string,weight:string,style:string}>>
	 */
	private function font_faces_in_css( string $css, string $base_url ): array {
		$faces = [];

		if ( ! preg_match_all( '/@font-face\s*\{([^}]*)\}/i', $css, $blocks ) ) {
			return $faces;
		}

		foreach ( $blocks[1] as $block ) {
			$family = preg_match( '/font-family\s*:\s*([\'"]?)([^;\'"]+)\1\s*;/i', $block, $m ) ? trim( $m[2] ) : '';
			$weight = preg_match( '/font-weight\s*:\s*([^;]+);/i', $block, $m ) ? trim( $m[1] ) : '400';
			$style  = preg_match( '/font-style\s*:\s*([^;]+);/i', $block, $m ) ? trim( $m[1] ) : 'normal';
			$url    = preg_match( '/url\(\s*([\'"]?)([^)\'"]+)\1\s*\)/i', $block, $m ) ? trim( $m[2] ) : '';

			if ( '' === $family || 0 !== strpos( $url, $base_url ) ) {
				continue;
			}

			$faces[ sanitize_text_field( $family ) ][] = [
				'url'    => sanitize_url( $url ),
				'weight' => sanitize_text_field( $weight ),
				'style'  => sanitize_text_field( $style ),
			];
		}

		return $faces;
	}

	/**
	 * One request token per action the screen posts: its own, and the one its Reset all button posts to
	 * the admin page that hosts it (the same token that page issues).
	 */
	private function nonces(): array {
		$nonces = [];

		foreach ( array_merge( $this->ajax_action_names(), [ 'reset_design_system' ] ) as $action ) {
			$nonces[ $action ] = wp_create_nonce( 'v4studio_' . $action );
		}

		return $nonces;
	}

	/**
	 * The Tokens screen: an accordion of generators on the left and,
	 * on the right, the open generator's table with its title, column labels and reset at the top.
	 * tokens.js builds each table from the localized rows; Add to Variables and Add All To Variables
	 * send typed rows to save_variables. Nothing here accepts or posts CSS.
	 *
	 * Called by the admin page that shows the screen. Reset all posts to that page's own
	 * reset_design_system endpoint. Shipped tokens missing from the source are offered in their sections
	 * (variable_form_rows()).
	 */
	public function render(): void {
		$token       = __( 'Token', 'v4studio' );
		$min_max     = __( 'Min / Max Size', 'v4studio' );
		$value       = __( 'Value', 'v4studio' );
		$multiplier  = __( 'Multiplier', 'v4studio' );
		/*
		 * Each section: its name, the plain description its header row shows and its accordion item's
		 * tooltip says (one short sentence or two, in everyday words), and its column
		 * labels.
		 */
		$sections    = [
			'palette' => [ __( 'Color Palette', 'v4studio' ), __( 'Your site’s colors, built from one color, an image or a random mix. Click a swatch to change it.', 'v4studio' ), [] ],
			'type'    => [ __( 'Type Scale', 'v4studio' ), __( 'Text sizes from big headings to small print. They shrink a little on phones.', 'v4studio' ), [ $token, $min_max, __( 'Font Preview', 'v4studio' ) ] ],
			'fonts'   => [ __( 'Fonts', 'v4studio' ), __( 'The fonts your site uses for headings, body text, accents and quotes. A * means the font isn’t loaded on this site or installed on your computer, so the preview shows its fallback.', 'v4studio' ), [ $token, __( 'Family', 'v4studio' ), __( 'Fallback', 'v4studio' ) ] ],
			'spacing' => [ __( 'Fluid Spacing', 'v4studio' ), __( 'Space between and inside elements. It shrinks a little on phones.', 'v4studio' ), [ $token, $multiplier, $min_max, $value ] ],
			'size'    => [ __( 'Fluid Size', 'v4studio' ), __( 'A ladder of sizes, from tiny to extra large, for things like icons, gaps and dividers. They shrink a little on phones.', 'v4studio' ), [ $token, $min_max, $value ] ],
			'layout'  => [ __( 'Layout Width', 'v4studio' ), __( 'Caps how wide content and sections get. Edit a value and everything using that token updates.', 'v4studio' ), [ $token, __( 'Width Value', 'v4studio' ) ] ],
			'radius'  => [ __( 'Fluid Radius', 'v4studio' ), __( 'How rounded corners are, from sharp to fully round.', 'v4studio' ), [ $token, $multiplier, $min_max, $value ] ],
			'aliases' => [ __( 'Aliases', 'v4studio' ), __( 'Tokens named after a job, like ‘card padding’. Each one uses one of your other values, or a value of its own.', 'v4studio' ), [ $token, __( 'Points To', 'v4studio' ), $min_max, $value ] ],
		];
		$titles      = [ 'aliases' => __( 'Aliases Variables', 'v4studio' ) ];
		// The header row shows the first sentence only where the tooltips already explain the rest.
		$headers     = [ 'fonts' => __( 'The fonts your site uses for headings, body text, accents and quotes.', 'v4studio' ) ];
		$first       = 'palette';
		$column_help = $this->column_help();
		// The save and reset buttons' help: their tooltips, and their descriptions for screen readers.
		$apply_help     = __( 'Save this section’s changes to Elementor, so your site uses them.', 'v4studio' );
		$apply_all_help = __( 'Save the changes in every section to Elementor.', 'v4studio' );
		$reset_all_help = __( 'Save the V4 Studio defaults for every token to Elementor straight away. Tokens you added stay. It asks first.', 'v4studio' );
		?>
		<?php /* One container card per tab: the shared header row, then the accordion and the open section's table. */ ?>
		<div class="v4studio-screen-card v4studio-tokens-card" data-v4studio-tokens>
			<?php
			/*
			 * The header row names the open section, with its hint and reset, in the place Brand Data and
			 * Import / Export put theirs. One header per section; only the open one is shown (tokens.js).
			 * Each section's table is labelled by its header's title.
			 */
			foreach ( $sections as $key => $section ) :
				?>
				<header class="v4studio-screen-header v4studio-tokens-header" data-v4studio-tokens-header="<?php echo esc_attr( $key ); ?>"<?php echo $first === $key ? '' : ' hidden'; ?>>
					<h2 id="v4studio-tokens-title-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $titles[ $key ] ?? $section[0] ); ?></h2>
					<div class="v4studio-screen-header-aside">
						<p><?php echo esc_html( $headers[ $key ] ?? $section[1] ); ?></p>
						<span class="v4studio-reset-confirmation v4studio-tokens-reset" data-v4studio-reset-confirmation>
							<?php
							/* translators: %s: token group name, such as Type Scale. */
							$v4studio_reset_label = sprintf( __( 'Reset %s', 'v4studio' ), $section[0] );
							/* translators: %s: token group name, such as Type Scale. */
							$v4studio_confirm_label = sprintf( __( 'Confirm: show the shipped %s values', 'v4studio' ), $section[0] );
							?>
							<button type="button" class="v4studio-icon-button is-reset" data-v4studio-request-reset="tokens-<?php echo esc_attr( $key ); ?>" data-tooltip="<?php esc_attr_e( 'Show the default values. Nothing is saved until you press Add to Variables.', 'v4studio' ); ?>" data-tooltip-disabled="<?php esc_attr_e( 'Already at the default values.', 'v4studio' ); ?>" aria-label="<?php echo esc_attr( $v4studio_reset_label ); ?>"><span class="v4studio-icon-button-glyph" aria-hidden="true"></span></button>
							<button type="button" class="v4studio-icon-button v4studio-reset-confirm" data-v4studio-tokens-defaults data-tooltip="<?php esc_attr_e( 'Yes, show the defaults', 'v4studio' ); ?>" aria-label="<?php echo esc_attr( $v4studio_confirm_label ); ?>"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span></button>
							<button type="button" class="v4studio-icon-button v4studio-reset-cancel" data-v4studio-cancel-reset data-tooltip="<?php esc_attr_e( 'Cancel', 'v4studio' ); ?>" aria-label="<?php esc_attr_e( 'Cancel reset', 'v4studio' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
						</span>
					</div>
				</header>
			<?php endforeach; ?>
			<div class="v4studio-tokens">
				<aside class="v4studio-tokens-nav v4studio-screen-box">
					<?php /* Describes every Viewport field, and is the Viewport's tooltip (render_tokens_controls()). */ ?>
					<?php $this->help_source( 'v4studio-tokens-viewport-range', $this->viewport_help() ); ?>
					<?php /* Describe Add to Variables, Add All To Variables and Reset all, below. */ ?>
					<?php $this->help_source( 'v4studio-tokens-help-apply', $apply_help ); ?>
					<?php $this->help_source( 'v4studio-tokens-help-apply-all', $apply_all_help ); ?>
					<?php $this->help_source( 'v4studio-tokens-help-reset-all', $reset_all_help ); ?>
					<?php /* Shown only while tokens edited in Elementor's Variables manager differ from V4 Studio's copy (tokens.js). */ ?>
					<div class="v4studio-tokens-elementor-changes" data-v4studio-tokens-elementor hidden>
						<p data-v4studio-tokens-elementor-text></p>
						<button type="button" class="button button-primary" data-v4studio-tokens-elementor-keep><?php esc_html_e( 'Keep Elementor\'s Values', 'v4studio' ); ?></button>
						<button type="button" class="button" data-v4studio-tokens-elementor-restore><?php esc_html_e( 'Restore V4 Studio\'s Values', 'v4studio' ); ?></button>
						<span class="v4studio-tokens-status" data-v4studio-tokens-elementor-status role="status" aria-live="polite"></span>
					</div>
					<div class="v4studio-tokens-accordions">
						<?php foreach ( $sections as $key => $section ) : ?>
							<?php $open = $first === $key; ?>
							<section class="v4studio-tokens-section<?php echo $open ? ' is-open' : ''; ?>" data-v4studio-tokens-section="<?php echo esc_attr( $key ); ?>">
								<?php /* The tooltip beside the item is the section's description; screen readers hear it as the button's description, not its name. */ ?>
								<?php $this->help_source( 'v4studio-tokens-help-' . $key, $section[1] ); ?>
								<button type="button" class="v4studio-tokens-toggle" id="v4studio-tokens-toggle-<?php echo esc_attr( $key ); ?>" data-v4studio-tokens-toggle aria-expanded="<?php echo $open ? 'true' : 'false'; ?>" aria-controls="v4studio-tokens-body-<?php echo esc_attr( $key ); ?>" aria-describedby="v4studio-tokens-help-<?php echo esc_attr( $key ); ?>" data-tooltip="<?php echo esc_attr( $section[1] ); ?>" data-tooltip-placement="right">
									<span class="v4studio-tokens-nav-icon" aria-hidden="true"><?php echo wp_kses( Category_Icons::svg( $key ), Category_Icons::allowed_html() ); ?></span>
									<span class="v4studio-tokens-title"><?php echo esc_html( $section[0] ); ?></span>
									<span class="v4studio-tokens-badge" data-v4studio-tokens-badge hidden></span>
									<i aria-hidden="true"></i>
								</button>
								<div class="v4studio-tokens-body" id="v4studio-tokens-body-<?php echo esc_attr( $key ); ?>"<?php echo $open ? '' : ' hidden'; ?>>
									<?php $this->render_tokens_controls( $key ); ?>
									<div class="v4studio-tokens-section-actions">
										<?php /* Shown only while the section has changes (tokens.js). */ ?>
										<button type="button" class="button v4studio-save-button v4studio-button-outline" data-v4studio-tokens-apply hidden data-tooltip="<?php echo esc_attr( $apply_help ); ?>" aria-describedby="v4studio-tokens-help-apply"><?php esc_html_e( 'Add to Variables', 'v4studio' ); ?></button>
										<button type="button" class="button-link" data-v4studio-tokens-discard><?php esc_html_e( 'Undo Changes', 'v4studio' ); ?></button>
										<span class="v4studio-tokens-status" data-v4studio-tokens-status role="status" aria-live="polite"></span>
									</div>
								</div>
							</section>
						<?php endforeach; ?>
					</div>
					<div class="v4studio-tokens-all-actions">
						<?php /* Shown only while any section has changes (tokens.js). */ ?>
						<button type="button" class="button button-primary v4studio-save-button" data-v4studio-tokens-apply-all hidden data-tooltip="<?php echo esc_attr( $apply_all_help ); ?>" aria-describedby="v4studio-tokens-help-apply-all"><?php esc_html_e( 'Add All To Variables', 'v4studio' ); ?></button>
						<span class="v4studio-tokens-status" data-v4studio-tokens-all-status role="status" aria-live="polite"></span>
						<span class="screen-reader-text" data-v4studio-tokens-unsaved role="status" aria-live="polite"></span>
						<?php /* Says when an edited alias stops following its token (tokens.js). */ ?>
						<span class="screen-reader-text" data-v4studio-tokens-announce role="status" aria-live="polite"></span>
					</div>
					<?php /* Full width, under Add All To Variables when that shows: Reset all (neutral: it asks first). */ ?>
					<div class="v4studio-tokens-site-actions">
						<button type="button" class="button v4studio-button-danger" data-v4studio-tokens-reset-all data-tooltip="<?php echo esc_attr( $reset_all_help ); ?>" data-tooltip-placement="right" aria-describedby="v4studio-tokens-help-reset-all"><?php esc_html_e( 'Reset All to Defaults', 'v4studio' ); ?></button>
					</div>
				</aside>
				<div class="v4studio-tokens-panels">
					<?php foreach ( $sections as $key => $section ) : ?>
						<section class="v4studio-tokens-panel v4studio-screen-box" data-v4studio-tokens-panel="<?php echo esc_attr( $key ); ?>" aria-labelledby="v4studio-tokens-title-<?php echo esc_attr( $key ); ?>"<?php echo $first === $key ? '' : ' hidden'; ?>>
							<?php if ( $section[2] ) : ?>
								<?php /* The labels again, for the stacked layout, where this row is hidden and each field shows its own (tokens.js). */ ?>
								<div class="v4studio-tokens-columns" data-v4studio-columns="<?php echo esc_attr( (string) wp_json_encode( array_values( array_map( 'strval', $section[2] ) ) ) ); ?>">
									<?php foreach ( $section[2] as $index => $column ) : ?>
										<?php if ( 'type' === $key && 2 === $index ) : ?>
											<span class="v4studio-tokens-columns-devices">
												<span aria-hidden="true"><?php echo esc_html( $column ); ?></span>
												<span class="v4studio-tokens-devices" role="group" aria-label="<?php esc_attr_e( 'Font preview size', 'v4studio' ); ?>">
													<?php
													// Each device: its name, and its tooltip.
													$v4studio_devices = [
														'desktop' => [ __( 'Desktop preview', 'v4studio' ), __( 'Show the sizes on a desktop', 'v4studio' ) ],
														'tablet'  => [ __( 'Tablet preview', 'v4studio' ), __( 'Show the sizes on a tablet', 'v4studio' ) ],
														'mobile'  => [ __( 'Mobile preview', 'v4studio' ), __( 'Show the sizes on a phone', 'v4studio' ) ],
													];
													foreach ( $v4studio_devices as $v4studio_device => $v4studio_device_text ) :
														$v4studio_active = 'desktop' === $v4studio_device;
														?>
														<button type="button" class="v4studio-tokens-device<?php echo $v4studio_active ? ' is-active' : ''; ?>" data-v4studio-type-device="<?php echo esc_attr( $v4studio_device ); ?>" data-tooltip="<?php echo esc_attr( $v4studio_device_text[1] ); ?>" aria-label="<?php echo esc_attr( $v4studio_device_text[0] ); ?>" aria-pressed="<?php echo $v4studio_active ? 'true' : 'false'; ?>"><span data-v4studio-tool-field-icon="<?php echo esc_attr( $v4studio_device ); ?>" aria-hidden="true"></span></button>
													<?php endforeach; ?>
												</span>
											</span>
										<?php elseif ( isset( $column_help[ $key ][ $index ] ) ) : ?>
											<?php
											/*
											 * A label with help: one keyboard stop for the whole column. Its tooltip opens on
											 * hover and on focus, and screen readers hear the text once, here; the fields in
											 * the rows carry no copy of it.
											 */
											?>
											<span tabindex="0" class="v4studio-tokens-column-help" data-tooltip="<?php echo esc_attr( $column_help[ $key ][ $index ][1] ); ?>" aria-describedby="<?php echo esc_attr( 'v4studio-tokens-help-' . $key . '-' . $column_help[ $key ][ $index ][0] ); ?>"><?php echo esc_html( $column ); ?></span>
											<?php $this->help_source( 'v4studio-tokens-help-' . $key . '-' . $column_help[ $key ][ $index ][0], $column_help[ $key ][ $index ][1] ); ?>
										<?php else : ?>
											<span aria-hidden="true"><?php echo esc_html( $column ); ?></span>
										<?php endif; ?>
									<?php endforeach; ?>
									<?php if ( 'fonts' === $key ) : ?>
										<?php /* Adds a font of the site's own (tokens.js), above the delete column of the rows. */ ?>
										<button type="button" class="v4studio-tokens-font-add" data-v4studio-font-add aria-label="<?php esc_attr_e( 'Add font', 'v4studio' ); ?>" data-tooltip="<?php esc_attr_e( 'Add another font. Pick it in the new row.', 'v4studio' ); ?>"><span data-v4studio-inline-icon="add" aria-hidden="true"></span></button>
									<?php endif; ?>
								</div>
							<?php endif; ?>
							<div class="v4studio-tokens-preview" data-v4studio-tokens-preview></div>
						</section>
						<?php
						// Colors: the contrast check, in a card of its own right after the Colors card, closed by default.
						if ( 'palette' === $key ) {
							$this->render_contrast_card( $first !== $key );
						}
						?>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * The contrast check's card: its own card right after the Colors card, shown and hidden with it, closed by
	 * default. The header names it and says how many pairs are below AA, so a problem shows without opening it;
	 * tokens.js fills the summary and the table, and draws them again on every colour change.
	 */
	private function render_contrast_card( bool $hidden ): void {
		?>
		<section class="v4studio-tokens-panel v4studio-tokens-companion v4studio-screen-box v4studio-contrast-card" data-v4studio-tokens-panel="palette" data-v4studio-tokens-card="contrast" aria-labelledby="v4studio-contrast-toggle"<?php echo $hidden ? ' hidden' : ''; ?>>
			<div class="v4studio-tokens-card-header">
				<h3 class="v4studio-tokens-card-title">
					<button type="button" id="v4studio-contrast-toggle" class="v4studio-tokens-card-toggle" data-v4studio-contrast-toggle aria-expanded="false" aria-controls="v4studio-contrast-body">
						<span class="v4studio-tokens-card-toggle-label"><?php esc_html_e( 'Contrast', 'v4studio' ); ?></span>
						<span class="v4studio-contrast-summary" data-v4studio-contrast-summary></span>
						<i aria-hidden="true"></i>
					</button>
				</h3>
			</div>
			<div id="v4studio-contrast-body" class="v4studio-tokens-card-body v4studio-contrast" data-v4studio-contrast hidden>
				<div data-v4studio-contrast-content></div>
				<p class="v4studio-tokens-status v4studio-contrast-status" data-v4studio-contrast-status role="status" aria-live="polite"></p>
			</div>
		</section>
		<?php
	}

	/**
	 * The generator controls of one Tokens section. Their values only shape the preview in the
	 * browser; what is saved is the typed rows built from that preview.
	 */
	private function render_tokens_controls( string $key ): void {
		/*
		 * A control's help: no note under it; its tooltip opens beside it when the pointer
		 * is over the group or focus is in it, and its fields are described by the same text, printed after
		 * the controls (so no hidden element sits between two fields). $help records the text for
		 * that and returns it for the tooltip, which is escaped where it is printed.
		 */
		$sources = [];
		$help    = static function ( string $id, string $text ) use ( &$sources ): string {
			$sources[ $id ] = $text;

			return $text;
		};
		$pair = static function ( string $label, int $min, int $max, int $value_min, int $value_max, string $help_id, string $help_text ): void {
			?>
			<div class="v4studio-tokens-field" data-tooltip="<?php echo esc_attr( $help_text ); ?>" data-tooltip-placement="right">
				<span class="v4studio-tokens-label"><?php echo esc_html( $label ); ?></span>
				<span class="v4studio-tokens-pair">
					<label class="v4studio-tokens-icon-input"><span class="screen-reader-text"><?php echo esc_html( $label . ' ' . __( '(small screens)', 'v4studio' ) ); ?></span><input type="number" data-v4studio-tokens-base="min" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" step="1" value="<?php echo esc_attr( (string) $value_min ); ?>" aria-describedby="<?php echo esc_attr( $help_id ); ?>"><i data-v4studio-tool-field-icon="mobile" aria-hidden="true"></i></label>
					<label class="v4studio-tokens-icon-input"><span class="screen-reader-text"><?php echo esc_html( $label . ' ' . __( '(large screens)', 'v4studio' ) ); ?></span><input type="number" data-v4studio-tokens-base="max" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" step="1" value="<?php echo esc_attr( (string) $value_max ); ?>" aria-describedby="<?php echo esc_attr( $help_id ); ?>"><i data-v4studio-tool-field-icon="desktop" aria-hidden="true"></i></label>
				</span>
			</div>
			<?php
		};

		/*
		 * The Viewport row (editable): the screen widths where the section's fluid
		 * values reach their min and max. tokens.js fills the fields from the section's tokens, puts a
		 * changed range onto all of them, and writes the note when they disagree or the range is not valid.
		 */
		$viewport_help = $this->viewport_help();
		$viewport      = static function () use ( $viewport_help ): void {
			$bounds = [
				'min'  => (string) Design_Token_Value::VIEWPORT_LOWEST,
				'max'  => (string) Design_Token_Value::VIEWPORT_HIGHEST,
				'step' => '1',
			];
			?>
			<div class="v4studio-tokens-field v4studio-tokens-viewport" data-v4studio-tokens-viewport data-tooltip="<?php echo esc_attr( $viewport_help ); ?>" data-tooltip-placement="right">
				<span class="v4studio-tokens-label"><?php esc_html_e( 'Viewport', 'v4studio' ); ?></span>
				<span class="v4studio-tokens-pair">
					<label class="v4studio-tokens-icon-input"><span class="screen-reader-text"><?php esc_html_e( 'Minimum viewport', 'v4studio' ); ?></span><input type="number" min="<?php echo esc_attr( $bounds['min'] ); ?>" max="<?php echo esc_attr( $bounds['max'] ); ?>" step="<?php echo esc_attr( $bounds['step'] ); ?>" value="<?php echo esc_attr( (string) Design_Token_Value::VIEWPORT_MIN ); ?>" data-v4studio-tokens-viewport-edge="min" aria-describedby="v4studio-tokens-viewport-range"><i data-v4studio-tool-field-icon="mobile" aria-hidden="true"></i></label>
					<label class="v4studio-tokens-icon-input"><span class="screen-reader-text"><?php esc_html_e( 'Maximum viewport', 'v4studio' ); ?></span><input type="number" min="<?php echo esc_attr( $bounds['min'] ); ?>" max="<?php echo esc_attr( $bounds['max'] ); ?>" step="<?php echo esc_attr( $bounds['step'] ); ?>" value="<?php echo esc_attr( (string) Design_Token_Value::VIEWPORT_MAX ); ?>" data-v4studio-tokens-viewport-edge="max" aria-describedby="v4studio-tokens-viewport-range"><i data-v4studio-tool-field-icon="desktop" aria-hidden="true"></i></label>
				</span>
				<span class="v4studio-tokens-viewport-note" data-v4studio-tokens-viewport-note role="status" aria-live="polite"></span>
			</div>
			<?php
		};

		switch ( $key ) {
			case 'palette':
				?>
				<?php $v4studio_help = $help( 'v4studio-tokens-help-harmony', __( 'Pick a color or type its hex code, then choose a harmony. Your brand, text, background, surface and border colors are built from it.', 'v4studio' ) ); ?>
				<div class="v4studio-tokens-field" data-tooltip="<?php echo esc_attr( $v4studio_help ); ?>" data-tooltip-placement="right">
					<span class="v4studio-tokens-label"><?php esc_html_e( 'Color Harmony from Hex', 'v4studio' ); ?></span>
					<span class="v4studio-tokens-harmony-row">
						<?php /* tokens.js describes the hex field it draws here with the same help. */ ?>
						<span class="v4studio-tokens-hex-control" data-v4studio-palette-hex-control></span>
						<select data-v4studio-palette-harmony aria-label="<?php esc_attr_e( 'Color harmony', 'v4studio' ); ?>" aria-describedby="v4studio-tokens-help-harmony">
							<option value="monochromatic"><?php esc_html_e( 'Monochromatic', 'v4studio' ); ?></option>
							<option value="analogous"><?php esc_html_e( 'Analogous', 'v4studio' ); ?></option>
							<option value="complementary"><?php esc_html_e( 'Complementary', 'v4studio' ); ?></option>
							<option value="split-complementary"><?php esc_html_e( 'Split Complementary', 'v4studio' ); ?></option>
							<option value="triadic"><?php esc_html_e( 'Triadic', 'v4studio' ); ?></option>
							<option value="tetradic"><?php esc_html_e( 'Square', 'v4studio' ); ?></option>
						</select>
					</span>
				</div>
				<?php $v4studio_help = $help( 'v4studio-tokens-help-image', __( 'Choose an image to build a palette from its main colors.', 'v4studio' ) ); ?>
				<div class="v4studio-tokens-field" data-tooltip="<?php echo esc_attr( $v4studio_help ); ?>" data-tooltip-placement="right">
					<span class="v4studio-tokens-label"><?php esc_html_e( 'Image Upload', 'v4studio' ); ?></span>
					<label class="v4studio-file-upload">
						<input type="file" accept="image/*" data-v4studio-palette-image aria-describedby="v4studio-tokens-help-image">
						<span class="v4studio-file-upload-button"><?php esc_html_e( 'Choose Image', 'v4studio' ); ?></span>
						<span class="v4studio-file-upload-name" data-v4studio-palette-image-name><?php esc_html_e( 'No file selected', 'v4studio' ); ?></span>
					</label>
				</div>
				<?php $v4studio_help = $help( 'v4studio-tokens-help-random', __( 'Picks a ready-made palette at random. Press again for another.', 'v4studio' ) ); ?>
				<div class="v4studio-tokens-field" data-tooltip="<?php echo esc_attr( $v4studio_help ); ?>" data-tooltip-placement="right">
					<span class="v4studio-tokens-label"><?php esc_html_e( 'Color Generator', 'v4studio' ); ?></span>
					<button type="button" class="button v4studio-tokens-random" data-v4studio-palette-random aria-describedby="v4studio-tokens-help-random"><span class="v4studio-tokens-random-icon" data-v4studio-inline-icon="space-bar" aria-hidden="true"></span><span><?php esc_html_e( 'Generate Random Colors', 'v4studio' ); ?></span></button>
				</div>
				<?php
				break;
			case 'type':
				?>
				<?php $v4studio_help = $help( 'v4studio-tokens-help-preset', __( 'How much bigger each text size is than the one below. Studio Default keeps V4 Studio’s own sizes.', 'v4studio' ) ); ?>
				<label class="v4studio-tokens-field" data-tooltip="<?php echo esc_attr( $v4studio_help ); ?>" data-tooltip-placement="right">
					<span class="v4studio-tokens-label"><?php esc_html_e( 'Preset', 'v4studio' ); ?></span>
					<select data-v4studio-type-preset aria-describedby="v4studio-tokens-help-preset">
						<option value="studio-default" selected><?php esc_html_e( 'Studio Default', 'v4studio' ); ?></option>
						<option value="1.06"><?php esc_html_e( '1.06 - Minor Second', 'v4studio' ); ?></option>
						<option value="1.12"><?php esc_html_e( '1.12 - Major Second', 'v4studio' ); ?></option>
						<option value="1.19"><?php esc_html_e( '1.19 - Minor Third', 'v4studio' ); ?></option>
						<option value="1.26"><?php esc_html_e( '1.26 - Major Third', 'v4studio' ); ?></option>
						<option value="1.33"><?php esc_html_e( '1.33 - Perfect Fourth', 'v4studio' ); ?></option>
						<option value="1.41"><?php esc_html_e( '1.41 - Tritone', 'v4studio' ); ?></option>
						<option value="1.50"><?php esc_html_e( '1.50 - Perfect Fifth', 'v4studio' ); ?></option>
						<option value="metric"><?php esc_html_e( 'Metric', 'v4studio' ); ?></option>
					</select>
				</label>
				<div class="v4studio-tokens-fieldset" data-v4studio-type-scale-fields hidden>
					<?php $pair( __( 'Base Size', 'v4studio' ), 8, 72, 16, 18, 'v4studio-tokens-help-base-type', $help( 'v4studio-tokens-help-base-type', __( 'Your body text size on phones and on large screens. The other sizes grow or shrink from it.', 'v4studio' ) ) ); ?>
					<?php $v4studio_help = $help( 'v4studio-tokens-help-metric', __( 'Each size is Step Unit px bigger than the one below. After every Module Size steps, each jump grows by one more Step Unit.', 'v4studio' ) ); ?>
					<div class="v4studio-tokens-field" data-v4studio-type-metric-fields hidden data-tooltip="<?php echo esc_attr( $v4studio_help ); ?>" data-tooltip-placement="right">
						<span class="v4studio-tokens-label"><?php esc_html_e( 'Module Size / Step Unit', 'v4studio' ); ?></span>
						<span class="v4studio-tokens-pair">
							<label class="v4studio-tokens-icon-input"><span class="screen-reader-text"><?php esc_html_e( 'Module size', 'v4studio' ); ?></span><input type="number" data-v4studio-type-module min="1" max="12" step="1" value="4" aria-describedby="v4studio-tokens-help-metric"></label>
							<label class="v4studio-tokens-icon-input"><span class="screen-reader-text"><?php esc_html_e( 'Step unit', 'v4studio' ); ?></span><input type="number" data-v4studio-type-step min="1" max="24" step="1" value="8" aria-describedby="v4studio-tokens-help-metric"><i aria-hidden="true">px</i></label>
						</span>
					</div>
				</div>
				<?php
				// After the base size, and shown with every preset.
				$viewport();
				break;
			case 'spacing':
				$viewport();
				$pair( __( 'Base Spacing', 'v4studio' ), 1, 1000, 16, 40, 'v4studio-tokens-help-base-spacing', $help( 'v4studio-tokens-help-base-spacing', __( 'Each row is this size times its multiplier, on phones and on large screens. Changing it updates every row.', 'v4studio' ) ) );
				break;
			case 'radius':
				$viewport();
				$pair( __( 'Base Radius', 'v4studio' ), 1, 1000, 4, 8, 'v4studio-tokens-help-base-radius', $help( 'v4studio-tokens-help-base-radius', __( 'Each row is this size times its multiplier, on phones and on large screens. Changing it updates every row.', 'v4studio' ) ) );
				break;
			// Fluid Size has the Viewport too: its sizes scale on the same
			// curve as the text and spacing around them.
			case 'size':
				$viewport();
				break;
			// Fonts, Layout Width and Aliases have only their button. How the Fonts and Aliases
			// panels work is described at fontsHtml() and aliasRowHtml() in tokens.js.
			case 'fonts':
			case 'layout':
			case 'aliases':
				break;
		}

		foreach ( $sources as $id => $text ) {
			$this->help_source( $id, $text );
		}
	}

	/**
	 * The Viewport's help: its tooltip, and the description of its fields.
	 */
	private function viewport_help(): string {
		/* translators: 1: smallest allowed width, 2: largest allowed width, 3: smallest allowed difference, all in pixels. */
		return sprintf( __( 'Sizes grow between these two screen widths, from the phone size to the large-screen size. Use %1$d to %2$d px, at least %3$d apart.', 'v4studio' ), Design_Token_Value::VIEWPORT_LOWEST, Design_Token_Value::VIEWPORT_HIGHEST, Design_Token_Value::VIEWPORT_GAP );
	}

	/**
	 * The column labels that have a tooltip, by section and column index: the id suffix of the help source
	 * that describes the label (one keyboard stop per column), and the text.
	 *
	 * @return array<string, array<int, array{0: string, 1: string}>>
	 */
	private function column_help(): array {
		// Type Scale's sliders stop at 128px; the shared table's grow with the screen and drag as far as they reach.
		$sizes = __( 'The size on large screens and on phones, as the icons show. Drag a slider or type a number.', 'v4studio' );
		$value = __( 'The CSS value Elementor gets. It updates as you change the row.', 'v4studio' );

		return [
			/* translators: %d: how far a slider can be dragged, in pixels. */
			'type'    => [ 1 => [ 'measure', sprintf( __( 'The size on large screens and on phones, as the icons show. Drag up to %d px, or type a bigger number.', 'v4studio' ), 128 ) ] ],
			'fonts'   => [ 2 => [ 'fallback', __( 'The kind of font shown while yours loads, or if it can’t load.', 'v4studio' ) ] ],
			'spacing' => [
				1 => [ 'multiplier', __( 'Each row is the base spacing times this number.', 'v4studio' ) ],
				2 => [ 'measure', $sizes ],
				3 => [ 'value', $value ],
			],
			'size'    => [
				1 => [ 'measure', $sizes ],
				2 => [ 'value', $value ],
			],
			'radius'  => [
				1 => [ 'multiplier', __( 'Each row is the base radius times this number.', 'v4studio' ) ],
				2 => [ 'measure', __( 'The corner size on large screens and on phones, as the icons show.', 'v4studio' ) ],
				3 => [ 'value', $value ],
			],
			'aliases' => [
				1 => [ 'target', __( 'The token this one follows. Choose Custom to set a value of its own.', 'v4studio' ) ],
				2 => [ 'measure', $sizes ],
				3 => [ 'value', $value ],
			],
		];
	}

	/**
	 * A help text other elements point at with aria-describedby; never shown itself (the tooltip shows it).
	 */
	private function help_source( string $id, string $text ): void {
		echo '<span hidden id="' . esc_attr( $id ) . '" data-v4studio-help>' . esc_html( $text ) . '</span>';
	}

	/** The options row that holds the Tokens save lock (a token and the time it expires). Removed on uninstall. */
	public const SAVE_LOCK_OPTION = 'v4studio_tokens_save_lock';

	/** How long a lock is honoured, in seconds, if the request that took it never released it. */
	private const SAVE_LOCK_SECONDS = 120;

	/** @var string The lock row's value while this request holds the Tokens save lock, '' otherwise. */
	private static $held_save_lock = '';

	/**
	 * Take the Tokens save lock; false while another save holds it.
	 *
	 * The lock is a row in the options table, inserted with ONE `INSERT IGNORE` statement, so the unique option name
	 * lets exactly one request win. Not add_option(): core reads first and then inserts with ON DUPLICATE KEY
	 * UPDATE, so two requests can both "win". The row holds a token and the time it expires; a row left by a
	 * request that died is removed, by that exact value, once it has expired, and the insert is tried once more.
	 */
	public static function acquire_save_lock(): bool {
		$value = bin2hex( random_bytes( 6 ) ) . '|' . ( time() + self::SAVE_LOCK_SECONDS );

		if ( self::insert_lock_row( $value ) ) {
			self::$held_save_lock = $value;
			return true;
		}

		$current = self::read_lock_row();
		$expires = (int) substr( (string) strrchr( (string) $current, '|' ), 1 );

		if ( null !== $current && $expires < time() && self::delete_lock_row( $current ) && self::insert_lock_row( $value ) ) {
			self::$held_save_lock = $value;
			return true;
		}

		return false;
	}

	/** Release the lock, only the row this request inserted (the shutdown hook and the finally block both call this). */
	public static function release_save_lock(): void {
		if ( '' === self::$held_save_lock ) {
			return;
		}

		$value                = self::$held_save_lock;
		self::$held_save_lock = '';
		self::delete_lock_row( $value );
	}

	/** @return bool Whether this request inserted the row. */
	private static function insert_lock_row( string $value ): bool {
		global $wpdb;

		if ( ! self::has_database() ) {
			// No database layer (an in-process option store, where add_option() is atomic).
			return add_option( self::SAVE_LOCK_OPTION, $value, '', false );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic insert-if-absent is the lock; no core API does it.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::SAVE_LOCK_OPTION, $value ) );

		return self::read_lock_row() === $value;
	}

	private static function read_lock_row(): ?string {
		global $wpdb;

		if ( ! self::has_database() ) {
			$value = get_option( self::SAVE_LOCK_OPTION, null );

			return is_string( $value ) ? $value : null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock row is read past the options cache on purpose.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::SAVE_LOCK_OPTION ) );

		return is_string( $value ) ? $value : null;
	}

	/** Remove the lock row only if it still holds this value. */
	private static function delete_lock_row( string $value ): bool {
		global $wpdb;

		if ( ! self::has_database() ) {
			if ( get_option( self::SAVE_LOCK_OPTION, null ) !== $value ) {
				return false;
			}

			return delete_option( self::SAVE_LOCK_OPTION );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional on the value, so only this request's own (or an expired) row is removed.
		return (bool) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::SAVE_LOCK_OPTION, $value ) );
	}

	private static function has_database(): bool {
		global $wpdb;

		return isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) && isset( $wpdb->options );
	}

	public function ajax_save_variables(): void {
		$this->verify_ajax();

		// Refused while Elementor's atomic editor is off: Elementor would reject the tokens and V4 Studio's source would be saved alone.
		if ( false === $this->service->atomic_editor_active() ) {
			wp_send_json_error( [ 'message' => Elementor_Design_System_Service::atomic_editor_off_message(), 'atomic_editor_off' => true ], 409 );
		}

		/*
		 * One Tokens save at a time, compared inside the lock: two saves that both passed the check before either
		 * wrote could otherwise both write. A held lock answers 409 and writes nothing. The lock is released when
		 * the request ends, whichever answer it sends.
		 */
		if ( ! self::acquire_save_lock() ) {
			wp_send_json_error(
				[
					'code'    => 'variables_source_busy',
					'message' => __( 'Another save of the design tokens is still running, so nothing was saved. Wait a moment, then reload and try again.', 'v4studio' ),
				],
				409
			);
		}

		register_shutdown_function( [ self::class, 'release_save_lock' ] );

		try {
			$this->save_variables_locked();
		} finally {
			self::release_save_lock();
		}
	}

	/** The Tokens save itself, run while the save lock is held (ajax_save_variables()). */
	private function save_variables_locked(): void {
		// Read again inside the lock: this request may have read the settings before another save wrote them.
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( Plugin::OPTION_KEY, 'options' );
		}

		$settings = Plugin::get_settings();
		$css      = is_string( $settings['variables_css'] ?? null ) ? $settings['variables_css'] : '';

		if ( ! hash_equals( $this->variables_revision( $css ), $this->get_posted_key( 'revision' ) ) ) {
			wp_send_json_error(
				[
					'message'  => __( 'The design tokens changed in another tab, by an import, or with a plugin update since this page loaded, so nothing was saved. Reload the page to see the current values.', 'v4studio' ),
					'revision' => $this->variables_revision( $css ),
				],
				409
			);
		}

		$raw = $this->get_posted_string( 'rows' );

		if ( '' === $raw || strlen( $raw ) > self::$variable_form_max_bytes ) {
			wp_send_json_error( [ 'message' => __( 'There are no changes to save.', 'v4studio' ) ], 400 );
		}

		$rows = json_decode( $raw, true, 4 );

		if ( ! $this->is_row_list( $rows ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid request data.', 'v4studio' ) ], 400 );
		}

		$rows = $this->sanitize_rows( $rows );

		// A token changed in Elementor's Variables manager after this page loaded is never overwritten unseen.
		$stale = $this->variable_form_stale_rows( $rows );

		if ( ! empty( $stale ) ) {
			wp_send_json_error(
				[
					/* translators: %s: comma-separated variable names, such as "--font-heading, --color-primary". */
					'message' => sprintf( __( 'These tokens were changed in Elementor after this page loaded, so nothing was saved: %s. Reload the page to see Elementor\'s values.', 'v4studio' ), implode( ', ', $stale ) ),
					'stale'   => $stale,
				],
				409
			);
		}

		$applied = $this->apply_variable_form_rows( $css, $rows );

		if ( ! empty( $applied['errors'] ) || ( empty( $applied['changed'] ) && empty( $applied['deleted'] ) && empty( $applied['kept'] ) ) ) {
			wp_send_json_error(
				[
					'message' => empty( $applied['errors'] ) ? __( 'There are no changes to save.', 'v4studio' ) : __( 'Some values could not be saved. Nothing was changed.', 'v4studio' ),
					'errors'  => $applied['errors'],
				],
				400
			);
		}

		wp_send_json_success( $this->write_tokens( $css, $applied, $rows ) );
	}

	/**
	 * Writes a validated save. Shipped tokens it adds back that Elementor still holds are adopted first
	 * (adopt_held_shipped_variables()); the other rows then apply on top of the adopted source, and the
	 * adopted values are written to Elementor with them. Nothing is adopted unless every row passed.
	 *
	 * @return array<string,mixed> What the screen receives.
	 */
	private function write_tokens( string $css, array $applied, array $rows ): array {
		$adoption = $this->adopt_held_shipped_variables( $css, $applied );

		if ( ! empty( $adoption['adopted'] ) ) {
			$adopted = array_flip( $adoption['adopted'] );
			$rest    = array_values(
				array_filter(
					$rows,
					static function ( $row ) use ( $adopted ): bool {
						return ! isset( $adopted[ (string) ( $row['name'] ?? '' ) ] );
					}
				)
			);
			$css     = $adoption['css'];
			$applied = $this->apply_variable_form_rows( $css, $rest );
			$applied['changed'] = array_values( array_unique( array_merge( $applied['changed'], $adoption['adopted'] ) ) );
		}

		// No retirement stamp while an adopted token is in the source but not yet V4 Studio's to manage.
		$result = $this->write_variable_form_changes( $css, $applied, $adoption['converged'] );

		$result['kept']           = array_values( (array) ( $applied['kept'] ?? [] ) );
		$result['adopted']        = $adoption['adopted'];
		$result['adoptionFailed'] = $adoption['failed'];

		return $result;
	}

	/** A list (not a map) of at most the rows one save may carry. */
	/**
	 * Every string in the decoded rows, cleaned with sanitize_text_field(); numbers and the rows' shape are kept.
	 * Each field is then checked again for its own kind where it is used (Design_Token_Value).
	 */
	private function sanitize_rows( array $rows ): array {
		return map_deep(
			$rows,
			static function ( $value ) {
				return is_string( $value ) ? sanitize_text_field( $value ) : $value;
			}
		);
	}

	private function is_row_list( $rows ): bool {
		return is_array( $rows ) && array_values( $rows ) === $rows && count( $rows ) <= self::$variable_form_max_rows;
	}

	/** Capability, then a request token bound to the registered action, then the request's shape. */
	private function verify_ajax(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Administrators only.', 'v4studio' ) ], 403 );
		}

		$hook   = current_filter();
		$prefix = 'wp_ajax_v4studio_';
		$action = str_starts_with( $hook, $prefix ) ? substr( $hook, strlen( $prefix ) ) : '';

		if ( ! in_array( $action, $this->ajax_action_names(), true ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid request.', 'v4studio' ) ], 400 );
		}

		if ( ! is_string( $_POST['nonce'] ?? null ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid request token.', 'v4studio' ) ], 403 );
		}

		check_ajax_referer( 'v4studio_' . $action, 'nonce' );

		foreach ( [ 'rows', 'revision' ] as $key ) {
			if ( isset( $_POST[ $key ] ) && ! is_scalar( $_POST[ $key ] ) ) {
				wp_send_json_error( [ 'message' => __( 'Invalid request data.', 'v4studio' ) ], 400 );
			}
		}
	}
}
