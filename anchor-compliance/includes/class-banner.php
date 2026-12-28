<?php
/**
 * Anchor Compliance — consent banner, preference center, and the runtime
 * payload the front-end JS (Task 10) consumes.
 *
 * No styling here — Task 11 supplies anchor-compliance/assets/frontend.css.
 * This class only emits semantic, accessible markup and the data the runtime
 * needs to make decisions (categories, cookie patterns, REST URL, etc).
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Anchor_Compliance_Banner {

	/**
	 * Cache-Control of a consent-variant page. The s-maxage changes nothing for
	 * caches; it makes the value recognisable as this banner's, and not one the
	 * page itself sent.
	 */
	const NO_STORE = 'no-store, no-cache, must-revalidate, max-age=0, s-maxage=0';

	/** @var Anchor_Compliance_Consent_State */
	private $state;

	/**
	 * Posture source: the module passes Anchor_Compliance_Page_Posture (the
	 * posture this response's HTML carries); a raw Anchor_Compliance_Geo
	 * works too, since only posture()/is_strict() are used.
	 *
	 * @var Anchor_Compliance_Page_Posture|Anchor_Compliance_Geo
	 */
	private $geo;

	/** @var Anchor_Compliance_Service_Registry */
	private $registry;

	/** @var Anchor_Compliance_Consent_Mode */
	private $consent_mode;

	public function __construct( $state, $geo, $registry, $consent_mode ) {
		$this->state        = $state;
		$this->geo          = $geo;
		$this->registry     = $registry;
		$this->consent_mode = $consent_mode;
	}

	/**
	 * The close glyph for the preference center's close button.
	 *
	 * Anchor_Icons (includes/class-anchor-icons.php) arrived in 3.53.1 and is
	 * required by anchor-tools.php. During a plugin update opcache can still
	 * serve the OLD anchor-tools.php, which never loads it, beside this new
	 * file — an unguarded call then fatals every front-end page until the
	 * cache turns over (seen live 2026-12-22). The fallback is a plain
	 * &times; that is aria-hidden like the SVG; the button's own aria-label
	 * carries the name either way.
	 *
	 * @param string $icons_class The icon class to use; a parameter only so
	 *                            the fallback can be tested.
	 * @return string Markup, safe to print.
	 */
	public static function close_icon( $icons_class = 'Anchor_Icons' ) {
		if ( class_exists( $icons_class, false ) && method_exists( $icons_class, 'svg' ) ) {
			$svg = (string) call_user_func( [ $icons_class, 'svg' ], 'xmark' );
			if ( '' !== $svg ) {
				return $svg;
			}
		}
		return '<span class="anchor-cmp-close-glyph" aria-hidden="true">&times;</span>';
	}

	private function opts() {
		return Anchor_Compliance_Settings::get();
	}

	/**
	 * The effective category grant map for this request/response — the same
	 * default-grant rule used everywhere else in the module: opt-out regions
	 * default open, strict regions default closed.
	 */
	private function categories() {
		return $this->state->categories( ! $this->geo->is_strict() );
	}

	/**
	 * Human labels/descriptions for the four fixed categories. Not part of
	 * the `content` settings section (that holds banner copy, not per-category
	 * text), so they live here and are filterable for site-specific wording.
	 */
	private function category_labels() {
		return (array) apply_filters( 'anchor_compliance_category_labels', [
			'necessary'  => __( 'Necessary', 'anchor-schema' ),
			'functional' => __( 'Functional', 'anchor-schema' ),
			'analytics'  => __( 'Analytics', 'anchor-schema' ),
			'marketing'  => __( 'Marketing', 'anchor-schema' ),
		] );
	}

	private function category_descriptions() {
		return (array) apply_filters( 'anchor_compliance_category_descriptions', [
			'necessary'  => __( 'Required for the site to function and cannot be switched off.', 'anchor-schema' ),
			'functional' => __( 'Enables enhanced functionality such as live chat and embedded maps.', 'anchor-schema' ),
			'analytics'  => __( 'Helps us understand how visitors use the site so we can improve it.', 'anchor-schema' ),
			'marketing'  => __( 'Used to deliver more relevant ads and measure campaign performance.', 'anchor-schema' ),
		] );
	}

	/**
	 * The `AnchorComplianceData` payload the front-end runtime (Task 10) reads.
	 * Every key here is part of the documented contract in the task brief —
	 * do not rename, remove, or change the type of an existing key.
	 *
	 * @return array
	 */
	public function payload() {
		$opts       = $this->opts();
		$categories = $this->categories();

		$cookie_patterns  = [];
		$storage_patterns = [];
		foreach ( [ 'functional', 'analytics', 'marketing' ] as $cat ) {
			$cookie_patterns[ $cat ]  = $this->registry->cookie_patterns_for( [ $cat ] );
			$storage_patterns[ $cat ] = $this->registry->storage_patterns_for( [ $cat ] );
		}

		$services = $this->registry->all();
		$ctm      = isset( $services['calltrackingmetrics'] ) ? $services['calltrackingmetrics'] : null;

		// Gating rules for the runtime's client-side guards. Three sibling
		// modules build YouTube/Vimeo iframes in the browser, which never pass
		// through the output-buffer blocker, so the runtime has to recognise
		// them itself. Emitting the registry's own rules here keeps that list
		// from drifting away from the server's — a hardcoded JS copy would
		// silently stop matching the moment an admin adds a custom rule or
		// re-categorises a service.
		//
		// Two context-scoped sets, not one raw dump of active_rules():
		// iframeRules carries only patterns that can appear in an <iframe src>
		// and scriptRules only patterns that can appear in a <script src>, so
		// an inline-body-only pattern like 'fbq(' — which no URL can ever
		// contain — never ships to a consumer that only sees URLs.
		//
		// Only pattern + category are exposed: the runtime has no use for the
		// service key or label, and a smaller payload is on every page.
		// Duplicates are collapsed because several services legitimately share
		// a pattern once categories are overridden.
		$iframe_rules = $this->rules_payload_for_context( 'iframe' );
		$script_rules = $this->rules_payload_for_context( 'src' );

		return [
			'posture'          => $this->geo->posture(),
			// True on the shared strict page of cache-friendly mode: `posture`
			// above is then a placeholder, and the runtime resolves the real
			// one through window.AnchorCompliancePosture (assets/posture.js).
			'postureDeferred'  => $this->posture_deferred(),
			'gpc'              => $this->state->is_gpc(),
			'hasConsent'       => $this->state->has_stored_consent(),
			'categories'       => $categories,
			'policyVersion'    => (int) $opts['general']['policy_version'],
			'lifetimeDays'     => (int) $opts['general']['consent_lifetime_days'],
			'cookieName'       => Anchor_Compliance_Consent_State::COOKIE,
			'restUrl'          => rest_url( Anchor_Compliance_Rest::NAMESPACE . '/consent' ),
			'strictCountries'  => array_values( (array) $opts['regions']['strict_countries'] ),
			'allowClientRelax' => ! empty( $opts['regions']['allow_client_relax'] ),
			'consentMode'      => ! empty( $opts['advanced']['consent_mode_enabled'] ),
			'signalMap'        => Anchor_Compliance_Consent_Mode::signal_map(),
			'cookiePatterns'   => $cookie_patterns,
			// Web Storage keys the runtime removes when their category is
			// denied (sweepDeniedStorage), beside the cookie sweep.
			'storagePatterns'  => $storage_patterns,
			'iframeRules'      => $iframe_rules,
			'scriptRules'      => $script_rules,
			'ctm'              => [
				'enabled'  => $ctm ? (bool) $ctm['enabled'] : false,
				'category' => $ctm ? $ctm['category'] : 'marketing',
			],
			// Only the strings the runtime actually reads (via i18nText() /
			// applyNoticeCopy()). The other content strings (heading, body,
			// button labels) are server-rendered into the banner markup and
			// would ride along dead on every page if shipped here.
			'i18n'             => array_intersect_key(
				$opts['content'],
				array_flip( [
					'notice_body',
					'dns_label',
					// The re-open button's label in opt-out regions (3.54.2).
					'choices_label',
					'saved_message',
					'unblocked_message',
					'gpc_message',
					'dns_confirmation',
					'placeholder_text',
					'placeholder_button',
					// Read by the runtime's cookie-write verification (F010):
					// shown when the consent cookie provably failed to persist
					// (cookies blocked). Inert until class-settings.php ships a
					// content default under this key — array_intersect_key()
					// simply drops it meanwhile and the runtime falls back to
					// its built-in English string.
					'save_error',
				] )
			),
		];
	}

	/**
	 * One context's rules from the registry, reduced to pattern + category
	 * and de-duplicated, ready for the runtime payload.
	 *
	 * @param string $context 'iframe' or 'src' (see Service_Registry::RULE_CONTEXTS).
	 * @return array[]
	 */
	private function rules_payload_for_context( $context ) {
		$out  = [];
		$seen = [];
		foreach ( (array) $this->registry->rules_for_context( $context ) as $rule ) {
			$pattern = isset( $rule['pattern'] ) ? (string) $rule['pattern'] : '';
			if ( '' === $pattern ) {
				continue;
			}
			$key = $pattern . '|' . $rule['category'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = [
				'pattern'  => $pattern,
				'category' => $rule['category'],
			];
		}
		return $out;
	}

	/**
	 * Resolved brand colors: ['accent','surface','text']. When
	 * appearance.inherit_brand is on, reads Anchor Site Config's
	 * `anchor_site_config_options` option (which may not exist at all) and
	 * maps colors.primary -> accent, colors.ivory -> surface,
	 * colors.ink -> text, falling back to this module's own color_* settings
	 * for anything Site Config doesn't supply.
	 *
	 * @return array{accent:string,surface:string,text:string}
	 */
	public function brand_colors() {
		$appearance = $this->opts()['appearance'];

		$fallback = [
			'accent'  => $appearance['color_accent'],
			'surface' => $appearance['color_surface'],
			'text'    => $appearance['color_text'],
		];

		if ( empty( $appearance['inherit_brand'] ) ) {
			return $fallback;
		}

		$site_config = get_option( 'anchor_site_config_options' );
		$colors      = ( is_array( $site_config ) && isset( $site_config['colors'] ) && is_array( $site_config['colors'] ) )
			? $site_config['colors']
			: [];

		return [
			'accent'  => ! empty( $colors['primary'] ) ? $colors['primary'] : $fallback['accent'],
			'surface' => ! empty( $colors['ivory'] ) ? $colors['ivory'] : $fallback['surface'],
			'text'    => ! empty( $colors['ink'] ) ? $colors['ink'] : $fallback['text'],
		];
	}

	/**
	 * Black or white — whichever gives better WCAG contrast against $hex.
	 * Standard relative-luminance / contrast-ratio calculation (WCAG 2.x).
	 *
	 * @param string $hex e.g. "#bf8f43"
	 * @return string "#000000" or "#ffffff"
	 */
	private function contrast_ink( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#000000';
		}

		$channel = static function ( $c ) {
			$c = $c / 255;
			return $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		};

		$r = $channel( hexdec( substr( $hex, 0, 2 ) ) );
		$g = $channel( hexdec( substr( $hex, 2, 2 ) ) );
		$b = $channel( hexdec( substr( $hex, 4, 2 ) ) );

		$luminance = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;

		$contrast_with_white = 1.05 / ( $luminance + 0.05 );
		$contrast_with_black = ( $luminance + 0.05 ) / 0.05;

		return $contrast_with_white >= $contrast_with_black ? '#ffffff' : '#000000';
	}

	/**
	 * Re-validates a value as a CSS hex color, independent of whatever
	 * validation (if any) it already passed on the way in. `brand_colors()`
	 * can return a value pulled straight from Anchor Site Config's
	 * `anchor_site_config_options` option, which this module never sanitizes
	 * on write — so it must be treated as untrusted here, at the point it is
	 * interpolated into a CSS declaration, not assumed safe because it once
	 * passed through `sanitize_hex_color()` elsewhere.
	 *
	 * @param mixed  $value    Candidate color.
	 * @param string $fallback Known-safe hex to use when $value is not one.
	 * @return string A value `sanitize_hex_color()` accepts as-is.
	 */
	private function safe_hex( $value, $fallback ) {
		$clean = sanitize_hex_color( (string) $value );
		return $clean ? $clean : $fallback;
	}

	/**
	 * Cache-busting version for an asset: the file's mtime (of the variant the
	 * Asset Loader will actually serve), so every asset edit — and every
	 * release build's fresh .min files — busts caches automatically. Falls
	 * back to the module VERSION when the file can't be stat'd.
	 *
	 * @param string $relative Plugin-relative asset path.
	 * @return string
	 */
	private function asset_version( $relative ) {
		$path  = Anchor_Asset_Loader::path( $relative );
		$mtime = file_exists( $path ) ? filemtime( $path ) : false;
		return $mtime ? (string) $mtime : Anchor_Compliance_Module::VERSION;
	}

	/**
	 * Registers (does not print) the front-end assets and attaches the
	 * runtime payload. Hooked to wp_enqueue_scripts.
	 *
	 * Asset URLs go through Anchor_Asset_Loader (like the other modules) so a
	 * release ZIP serves the CI-built .min variants while a git checkout
	 * falls back to the committed sources.
	 */
	public function enqueue() {
		$opts = $this->opts();
		if ( empty( $opts['general']['enabled'] ) ) {
			return;
		}

		$css = 'anchor-compliance/assets/frontend.css';
		$js  = 'anchor-compliance/assets/frontend.js';

		$numbers = 'anchor-compliance/assets/numbers.js';

		wp_enqueue_style( 'anchor-compliance', Anchor_Asset_Loader::url( $css ), [], $this->asset_version( $css ) );
		// Records the page's phone numbers before the runtime can activate a
		// call-tracking script, so an opt-out can put them back (numbers.js).
		wp_register_script( 'anchor-compliance-numbers', Anchor_Asset_Loader::url( $numbers ), [], $this->asset_version( $numbers ), true );
		wp_enqueue_script( 'anchor-compliance', Anchor_Asset_Loader::url( $js ), [ 'anchor-compliance-numbers' ], $this->asset_version( $js ), true );
		// Moves the banner and pill off other fixed widgets (accessibility
		// launcher, chat bubbles, call bars). Cosmetic and separate from the
		// runtime so it can never break consent handling (placement.js).
		$placement = 'anchor-compliance/assets/placement.js';
		wp_enqueue_script( 'anchor-compliance-placement', Anchor_Asset_Loader::url( $placement ), [ 'anchor-compliance' ], $this->asset_version( $placement ), true );

		wp_add_inline_script(
			'anchor-compliance',
			'window.AnchorComplianceData=' . wp_json_encode( $this->payload() ) . ';',
			'before'
		);

		// The same brand tokens `render()` prints as an inline style on
		// #anchor-cmp, also registered at :root scope so contexts that render
		// outside that element (the blocked-iframe placeholder, the cookie
		// policy shortcode table, [anchor_consent_link]/[anchor_do_not_sell])
		// can resolve them instead of always falling back to currentColor.
		// The inline attribute on #anchor-cmp stays put and, being more
		// specific, still overrides this for anything inside it.
		//
		// Built defensively rather than interpolated directly: every value is
		// re-validated at the point of use (sanitize_hex_color()/int cast) so
		// a malformed stored value can't break out of the declaration.
		$colors     = $this->brand_colors();
		$accent_ink = $this->contrast_ink( $colors['accent'] );

		$root_vars = sprintf(
			':root{--acmp-accent:%s;--acmp-surface:%s;--acmp-text:%s;--acmp-radius:%dpx;--acmp-accent-ink:%s;}',
			$this->safe_hex( $colors['accent'], '#1a1a1a' ),
			$this->safe_hex( $colors['surface'], '#ffffff' ),
			$this->safe_hex( $colors['text'], '#1a1a1a' ),
			(int) $opts['appearance']['radius'],
			$this->safe_hex( $accent_ink, '#000000' )
		);

		wp_add_inline_style( 'anchor-compliance', $root_vars );
	}

	/** Whether the posture source says this HTML is the deferred strict variant. */
	private function posture_deferred() {
		return $this->geo instanceof Anchor_Compliance_Page_Posture && $this->geo->is_deferred();
	}

	/**
	 * Whether this response is consent-variant — i.e. its HTML bakes in a
	 * per-visitor consent decision that a shared full-page cache must not
	 * replay to a different visitor. Two things can vary the markup: the geo
	 * posture (strict vs opt-out changes the GCM defaults emit_defaults()
	 * prints and which copy/labels render) and the visitor's own consent
	 * cookie / GPC signal (which scripts the blocker neutralizes, the GPC
	 * notice).
	 *
	 * Cache-friendly mode (advanced.cache_friendly, the default): an undecided
	 * visitor always gets the strict variant (Anchor_Compliance_Page_Posture),
	 * so that HTML is identical for everyone and stays cacheable. Only a
	 * response personalised by the request itself is no-store:
	 *   - a valid stored consent cookie: the HTML follows that visitor's own
	 *     grants (scripts left live, granted defaults). Hosts such as Kinsta
	 *     do NOT bypass their page cache for an unknown cookie (checked on
	 *     anchorcorps.com: x-kinsta-cache HIT with an anchor_consent cookie),
	 *     so caching it would replay one visitor's grants to everyone;
	 *   - a Sec-GPC request (when honor_gpc is on): its payload and notice
	 *     assert GPC, which must not be replayed to visitors without it.
	 *
	 * Legacy mode (cache_friendly off): no-store while the visitor has no
	 * (valid) consent cookie, and always under strict posture; a consented
	 * opt-out visitor's page stays cacheable. That rule relies on the host
	 * cache excluding requests that carry the consent cookie.
	 *
	 * @return bool
	 */
	public function should_send_no_store() {
		$opts = $this->opts();
		if ( empty( $opts['general']['enabled'] ) ) {
			return false;
		}

		/**
		 * Filter whether Anchor Compliance may send no-store cache headers on
		 * consent-variant responses. Return false when the host cache is
		 * already configured to vary on / exclude the `anchor_consent` cookie
		 * (the safe alternative: exclude requests carrying that cookie from
		 * the page cache and cache the no-cookie variant per geo posture).
		 *
		 * @param bool $no_cache Default true.
		 */
		if ( ! apply_filters( 'anchor_compliance_no_cache', true ) ) {
			return false;
		}

		if ( Anchor_Compliance_Page_Posture::cache_friendly() ) {
			return $this->state->has_stored_consent() || $this->state->is_gpc();
		}

		return ! $this->state->has_stored_consent() || $this->geo->is_strict();
	}

	/**
	 * Sends `Cache-Control: no-store` (and defines DONOTCACHEPAGE for
	 * plugin-level page caches) when the response is consent-variant. Hooked
	 * to send_headers, so it runs before any output. See
	 * should_send_no_store() for the rule and the host-cache alternative.
	 */
	public function maybe_send_no_cache_headers() {
		if ( ! $this->should_send_no_store() ) {
			return;
		}

		/**
		 * This is about the visitor's consent choice only; the page may be
		 * perfectly public. A listener that has to tell the two apart (Anchor
		 * Translate) returns true and then MUST define DONOTCACHEPAGE itself
		 * before any output buffer is closed.
		 *
		 * @param bool   $defer  Default false.
		 * @param string $header The Cache-Control value sent here.
		 */
		$deferred = apply_filters( 'anchor_compliance_defer_donotcachepage', false, self::NO_STORE );
		if ( ! $deferred && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		if ( ! headers_sent() ) {
			header( 'Cache-Control: ' . self::NO_STORE );
		}
	}

	/**
	 * Prints the banner + preference-center markup into the footer.
	 * Hooked to wp_footer, priority 5 (ahead of most theme/plugin output).
	 */
	public function render() {
		$opts = $this->opts();
		if ( empty( $opts['general']['enabled'] ) ) {
			return;
		}

		$appearance = $opts['appearance'];
		$content    = $opts['content'];
		$colors     = $this->brand_colors();
		$radius     = (int) $appearance['radius'];
		$accent_ink = $this->contrast_ink( $colors['accent'] );

		$strict = $this->geo->is_strict();

		// D024 boundary: blank-is-blank is honored for every content string
		// EXCEPT the two the banner cannot be accessible without. The <h2> is
		// the dialog's aria-labelledby target — rendered empty, the dialog has
		// no accessible name at all — and a bodyless strict modal demands a
		// decision it never explains. Those fall back to the shipped defaults
		// at RENDER time only: storage keeps the admin's blank (the settings
		// screen still shows the field as cleared), and every other content
		// string (labels, dns_confirmation, etc.) still renders blank as blank.
		$content_defaults = Anchor_Compliance_Settings::defaults()['content'];
		$heading          = '' !== trim( (string) $content['heading'] ) ? $content['heading'] : $content_defaults['heading'];
		$body_copy        = $strict ? $content['body'] : $content['notice_body'];
		if ( '' === trim( (string) $body_copy ) ) {
			$body_copy = $strict ? $content_defaults['body'] : $content_defaults['notice_body'];
		}
		$reject_label = $strict ? $content['reject_label'] : $content['dns_label'];

		$categories = $this->categories();
		$labels     = $this->category_labels();
		$descs      = $this->category_descriptions();
		$cookies    = $this->registry->cookies_by_category();

		// Same safe_hex() treatment as enqueue(): brand_colors() can carry a
		// value straight from the never-sanitized anchor_site_config_options
		// option, and esc_attr() alone would still allow arbitrary injected
		// CSS declarations inside the style attribute.
		$root_style = sprintf(
			'--acmp-accent:%s;--acmp-surface:%s;--acmp-text:%s;--acmp-radius:%dpx;--acmp-accent-ink:%s;',
			$this->safe_hex( $colors['accent'], '#1a1a1a' ),
			$this->safe_hex( $colors['surface'], '#ffffff' ),
			$this->safe_hex( $colors['text'], '#1a1a1a' ),
			$radius,
			$this->safe_hex( $accent_ink, '#000000' )
		);

		// A forced color scheme ('light'|'dark') is emitted as the
		// [data-acmp-scheme] hook frontend.css keys its overrides off; 'auto'
		// emits nothing and leaves prefers-color-scheme in charge.
		$scheme_attr = in_array( $appearance['dark_mode'], [ 'light', 'dark' ], true )
			? sprintf( ' data-acmp-scheme="%s"', esc_attr( $appearance['dark_mode'] ) )
			: '';

		printf(
			'<div id="anchor-cmp" class="anchor-cmp anchor-cmp--%1$s anchor-cmp--%2$s" style="%3$s"%4$s hidden>',
			esc_attr( $appearance['layout'] ),
			esc_attr( $appearance['position'] ),
			esc_attr( $root_style ),
			$scheme_attr
		);

		// ── Banner panel ──────────────────────────────────────────────
		// aria-modal only in strict posture: that is the only posture where
		// the runtime actually traps focus and behaves modally. In opt-out
		// posture the banner is a passive notice, and telling screen readers
		// "modal" while the page stays freely browsable misdescribes it.
		printf(
			'<div id="anchor-cmp-banner" class="anchor-cmp-banner" role="dialog"%s aria-labelledby="anchor-cmp-heading">',
			$strict ? ' aria-modal="true"' : ''
		);

		$logo_id = (int) $appearance['logo_id'];
		if ( $logo_id ) {
			$logo_url = wp_get_attachment_image_url( $logo_id, 'medium' );
			if ( $logo_url ) {
				printf(
					'<img class="anchor-cmp-logo" src="%s" alt="" aria-hidden="true">',
					esc_url( $logo_url )
				);
			}
		}

		printf( '<h2 id="anchor-cmp-heading" class="anchor-cmp-heading">%s</h2>', wp_kses_post( $heading ) );

		// 2026-08 iteration: the body copy ends with a "Cookie Policy" link
		// when (and only when) general.cookie_policy_url is configured — no
		// URL, no dead link. The runtime's applyNoticeCopy() preserves this
		// element across its notice_body innerHTML swap.
		$cookie_policy_link = '';
		$cookie_policy_url  = trim( (string) $opts['general']['cookie_policy_url'] );
		if ( '' !== $cookie_policy_url ) {
			$cookie_policy_link = sprintf(
				' <a href="%1$s" class="anchor-cmp-cookie-policy-link">%2$s</a>',
				esc_url( $cookie_policy_url ),
				esc_html__( 'Cookie Policy', 'anchor-schema' )
			);
		}
		printf( '<div class="anchor-cmp-body">%s%s</div>', wp_kses_post( $body_copy ), $cookie_policy_link );

		if ( $this->state->is_gpc() ) {
			printf(
				'<p class="anchor-cmp-gpc-notice">%s</p>',
				esc_html__( 'Your Global Privacy Control signal has been honored.', 'anchor-schema' )
			);
		}

		// 2026-08 iteration: Customize / Reject All / Accept All, in that
		// order (owner reference layout). DOM order = visual order = focus
		// order; the two decision peers keep identical geometry (section 5 of
		// frontend.css) — Customize joining them as an equal-sized outlined
		// button is fine, the one-way ban is on DEMOTING reject.
		//
		// 3.54.3, tab layout only (owner reference: alaskadentalartsmuldoon.com):
		// Accept All, Reject All (strict only; the runtime hides it in opt-out
		// posture), then a Customize text link; the X follows the row in the
		// DOM (last in focus order) and frontend.css pins it to the strip's
		// top-right corner. The X is dismissBanner() in frontend.js: Accept
		// All in opt-out regions, necessary-only (= Reject All) in strict ones.
		$buttons = [
			'customize' => sprintf(
				'<button type="button" class="anchor-cmp-btn anchor-cmp-btn--customize" data-anchor-action="customize" aria-controls="anchor-cmp-prefs">%s</button>',
				wp_kses_post( $content['customize_label'] )
			),
			'reject'    => sprintf(
				'<button type="button" class="anchor-cmp-btn anchor-cmp-btn--reject" data-anchor-action="reject-all">%s</button>',
				wp_kses_post( $reject_label )
			),
			'accept'    => sprintf(
				'<button type="button" class="anchor-cmp-btn anchor-cmp-btn--accept" data-anchor-action="accept-all">%s</button>',
				wp_kses_post( $content['accept_label'] )
			),
		];
		echo '<div class="anchor-cmp-actions">';
		if ( 'tab' === $appearance['layout'] ) {
			echo $buttons['accept'] . $buttons['reject'] . $buttons['customize']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '</div>'; // .anchor-cmp-actions
			printf(
				'<button type="button" class="anchor-cmp-close" data-anchor-action="dismiss" aria-label="%s">%s</button>',
				esc_attr__( 'Close', 'anchor-schema' ),
				self::close_icon() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup.
			);
		} else {
			echo $buttons['customize'] . $buttons['reject'] . $buttons['accept']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '</div>'; // .anchor-cmp-actions
		}
		echo '</div>'; // #anchor-cmp-banner

		// ── Preference panel ──────────────────────────────────────────
		printf(
			'<div id="anchor-cmp-prefs" class="anchor-cmp-prefs" role="dialog" aria-modal="true" aria-labelledby="anchor-cmp-prefs-heading" hidden>'
		);
		printf( '<h2 id="anchor-cmp-prefs-heading">%s</h2>', esc_html( $content['customize_label'] ) );
		printf(
			'<button type="button" class="anchor-cmp-prefs-close" data-anchor-action="close" aria-label="%s">' . self::close_icon() . '</button>',
			esc_attr__( 'Close', 'anchor-schema' )
		);

		echo '<div class="anchor-cmp-categories">';
		foreach ( Anchor_Compliance_Consent_State::all_categories() as $cat ) {
			$is_necessary = ( 'necessary' === $cat );
			$checked      = $is_necessary || ! empty( $categories[ $cat ] );
			$desc_id      = 'anchor-cmp-cat-' . $cat . '-desc';
			$input_id     = 'anchor-cmp-cat-' . $cat;

			echo '<div class="anchor-cmp-category">';
			echo '<div class="anchor-cmp-category-header">';
			printf(
				'<input type="checkbox" id="%1$s" data-anchor-category="%2$s"%3$s%4$s aria-describedby="%5$s">',
				esc_attr( $input_id ),
				esc_attr( $cat ),
				$checked ? ' checked' : '',
				$is_necessary ? ' disabled' : '',
				esc_attr( $desc_id )
			);
			printf(
				' <label for="%1$s">%2$s</label>',
				esc_attr( $input_id ),
				esc_html( isset( $labels[ $cat ] ) ? $labels[ $cat ] : ucfirst( $cat ) )
			);
			echo '</div>'; // .anchor-cmp-category-header

			printf(
				'<p id="%1$s" class="anchor-cmp-category-desc">%2$s</p>',
				esc_attr( $desc_id ),
				esc_html( isset( $descs[ $cat ] ) ? $descs[ $cat ] : '' )
			);

			$rows = isset( $cookies[ $cat ] ) ? $cookies[ $cat ] : [];
			printf(
				'<details class="anchor-cmp-category-cookies"><summary>%s</summary>',
				esc_html(
					sprintf(
						/* translators: %d: number of cookies in this category. */
						_n( '%d cookie', '%d cookies', count( $rows ), 'anchor-schema' ),
						count( $rows )
					)
				)
			);
			echo '<table class="anchor-cmp-cookie-table"><thead><tr>'
				. '<th>' . esc_html__( 'Name', 'anchor-schema' ) . '</th>'
				. '<th>' . esc_html__( 'Provider', 'anchor-schema' ) . '</th>'
				. '<th>' . esc_html__( 'Purpose', 'anchor-schema' ) . '</th>'
				. '<th>' . esc_html__( 'Duration', 'anchor-schema' ) . '</th>'
				. '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr>'
					. '<td>' . esc_html( $row['name'] ) . '</td>'
					. '<td>' . esc_html( $row['provider'] ) . '</td>'
					. '<td>' . esc_html( $row['purpose'] ) . '</td>'
					. '<td>' . esc_html( $row['duration'] ) . '</td>'
					. '</tr>';
			}
			echo '</tbody></table></details>';

			echo '</div>'; // .anchor-cmp-category
		}
		echo '</div>'; // .anchor-cmp-categories

		$links = [
			'privacy_policy_url' => __( 'Privacy Policy', 'anchor-schema' ),
			'cookie_policy_url'  => __( 'Cookie Policy', 'anchor-schema' ),
			'terms_url'          => __( 'Terms', 'anchor-schema' ),
		];
		$link_markup = '';
		foreach ( $links as $key => $label ) {
			if ( '' === trim( (string) $opts['general'][ $key ] ) ) {
				continue;
			}
			$link_markup .= sprintf(
				'<a href="%1$s" class="anchor-cmp-footer-link">%2$s</a>',
				esc_url( $opts['general'][ $key ] ),
				esc_html( $label )
			);
		}
		if ( '' !== $link_markup ) {
			echo '<div class="anchor-cmp-footer-links">' . $link_markup . '</div>';
		}

		echo '<div class="anchor-cmp-prefs-actions">';
		printf(
			'<button type="button" class="anchor-cmp-btn anchor-cmp-btn--reject" data-anchor-action="reject-all">%s</button>',
			wp_kses_post( $reject_label )
		);
		printf(
			'<button type="button" class="anchor-cmp-btn anchor-cmp-btn--save" data-anchor-action="save-preferences">%s</button>',
			wp_kses_post( $content['save_label'] )
		);
		printf(
			'<button type="button" class="anchor-cmp-btn anchor-cmp-btn--accept" data-anchor-action="accept-all">%s</button>',
			wp_kses_post( $content['accept_label'] )
		);
		echo '</div>'; // .anchor-cmp-prefs-actions

		echo '</div>'; // #anchor-cmp-prefs

		// ── Floating re-entry pill (appearance.reopen = floating) ─────
		// Strict regions: the icon-only "Cookie Settings" button, only when
		// appearance.show_pill is on (F017). Opt-out regions (3.54.2): the
		// runtime turns it into the labelled "Your Privacy Choices" button
		// with the CPPA opt-out icon (applyChoicesLabel() in frontend.js).
		// That button is the alternative opt-out link of Cal. Code Regs.
		// tit. 11 § 7015, which must be conspicuous on every page, so it is
		// printed even with show_pill off — marked optout-only and hidden,
		// and the runtime shows it in opt-out posture only. The posture is
		// decided in the browser on a cached page, so the server cannot
		// leave it out by region.
		if ( 'floating' === $appearance['reopen'] ) {
			$pill_optout_only = empty( $appearance['show_pill'] );
			printf(
				'<button type="button" class="anchor-cmp-pill anchor-cmp-pill--%2$s" data-anchor-action="open-preferences" aria-label="%1$s"%3$s hidden><span class="anchor-cmp-sr-only">%1$s</span></button>',
				esc_attr__( 'Cookie Settings', 'anchor-schema' ),
				esc_attr( $appearance['pill_position'] ),
				$pill_optout_only ? ' data-acmp-optout-only="1"' : ''
			);
		}

		// Announcements for the JS runtime (e.g. "Preferences saved").
		echo '<div id="anchor-cmp-live" class="anchor-cmp-sr-only" aria-live="polite" aria-atomic="true"></div>';

		echo '</div>'; // #anchor-cmp

		if ( 'floating' !== $appearance['reopen'] ) {
			echo $this->reopen_link(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped markup.
		}
	}

	/**
	 * The default re-open control (3.54.2): an in-flow link, never fixed, so
	 * it cannot land under a chat launcher or accessibility button. Printed
	 * hidden OUTSIDE #anchor-cmp (the runtime hides that root once a choice
	 * exists); frontend.js moves it to the end of the site footer (or the end
	 * of <body>) and reveals it after the banner closes, unless the page
	 * already carries an [anchor_consent_link] / [anchor_do_not_sell]. It
	 * keeps data-acmp-choices, so in opt-out regions applyChoicesLabel()
	 * turns it into "Your Privacy Choices" with the CPPA icon.
	 *
	 * @return string Pre-escaped markup.
	 */
	private function reopen_link() {
		return sprintf(
			'<div id="anchor-cmp-reopen" class="anchor-cmp-reopen" hidden><button type="button" class="anchor-cmp-link anchor-cmp-reopen__link" data-anchor-action="open-preferences" data-acmp-choices="1" data-acmp-own="1">%s</button></div>',
			esc_html__( 'Cookie Settings', 'anchor-schema' )
		);
	}

	/**
	 * [anchor_consent_link] — a generic "manage my cookie preferences" link,
	 * for placement in a footer menu or a page.
	 */
	public function shortcode_consent_link( $atts ) {
		if ( empty( $this->opts()['general']['enabled'] ) ) {
			return '';
		}

		$atts = shortcode_atts(
			[ 'text' => __( 'Cookie Preferences', 'anchor-schema' ) ],
			(array) $atts,
			'anchor_consent_link'
		);
		$default_text = __( 'Cookie Preferences', 'anchor-schema' );
		$text         = apply_filters( 'anchor_compliance_consent_link_text', $atts['text'] );

		// A link still carrying the shipped wording is relabelled "Your
		// Privacy Choices" (with the CPPA icon) by the runtime in opt-out
		// regions; a site's own wording is left alone.
		return sprintf(
			'<button type="button" class="anchor-cmp-link" data-anchor-action="open-preferences"%2$s>%1$s</button>',
			esc_html( $text ),
			( $text === $default_text ) ? ' data-acmp-choices="1"' : ''
		);
	}

	/**
	 * [anchor_do_not_sell] — the CCPA/CPRA-style "Do Not Sell or Share My
	 * Personal Information" link.
	 */
	public function shortcode_do_not_sell( $atts ) {
		$opts = $this->opts();
		if ( empty( $opts['general']['enabled'] ) ) {
			return '';
		}

		$atts = shortcode_atts(
			[ 'text' => $opts['content']['dns_label'] ],
			(array) $atts,
			'anchor_do_not_sell'
		);

		return sprintf(
			'<button type="button" class="anchor-cmp-link" data-anchor-action="do-not-sell">%s</button>',
			esc_html( $atts['text'] )
		);
	}
}
