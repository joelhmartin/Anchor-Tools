<?php
/**
 * Anchor Compliance — the posture baked into this response's HTML.
 *
 * Anchor_Compliance_Geo answers "where is this visitor?". This class answers
 * the narrower question every RENDER path actually asks: "which posture does
 * the HTML we are about to print carry?". The two differ in one case only:
 *
 * Cache-friendly mode (advanced.cache_friendly, default on) with no stored
 * consent cookie. There the HTML is ALWAYS the strict variant — denied Google
 * Consent Mode defaults, scripts neutralised by the blocker, strict copy —
 * whatever country the request came from. That makes the no-cookie page
 * identical for every visitor, so a shared full-page cache (Kinsta's) can
 * store and replay it safely: the worst a cached page can do is give a US
 * visitor an EU-style first paint, never the reverse. The browser runtime
 * (assets/frontend.js) then learns the visitor's real posture from the
 * uncached `GET anchor-compliance/v1/posture` route, which the head bootstrap
 * printed by emit_bootstrap() starts at parse time, and relaxes strict ->
 * opt-out only when that answer (or, if it is unknown, the timezone tier)
 * says so.
 *
 * It exposes the same posture()/is_strict() surface as the geo class, so the
 * module hands it to Consent_Mode, Script_Blocker, Snippets_Bridge and Banner
 * in place of the raw geo object; the REST audit log keeps the raw geo,
 * because it records where the visitor really is.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Anchor_Compliance_Page_Posture {

	/**
	 * sessionStorage key the head bootstrap caches an opt-out answer under,
	 * so later pages of the same session skip the round trip. Only an
	 * opt-out answer is ever written: storage is lawful on first paint in an
	 * opt-out posture, and a strict visitor gets no storage before consent.
	 */
	const SESSION_KEY = 'anchor_cmp_posture';

	/** @var Anchor_Compliance_Geo */
	private $geo;

	/** @var Anchor_Compliance_Consent_State */
	private $state;

	public function __construct( $geo, $state ) {
		$this->geo   = $geo;
		$this->state = $state;
	}

	/** Whether the module runs in cache-friendly mode on this site. */
	public static function cache_friendly() {
		$opts = Anchor_Compliance_Settings::get();
		return ! empty( $opts['general']['enabled'] ) && ! empty( $opts['advanced']['cache_friendly'] );
	}

	/**
	 * True when this response carries the shared strict variant and the
	 * runtime must resolve the real posture itself. A visitor with a valid
	 * stored choice is never deferred: their HTML follows their own cookie
	 * (and is sent no-store, see Banner::should_send_no_store()).
	 */
	public function is_deferred() {
		return self::cache_friendly() && ! $this->state->has_stored_consent();
	}

	/** @return string 'strict' | 'optout' */
	public function posture() {
		return $this->is_deferred() ? 'strict' : $this->geo->posture();
	}

	public function is_strict() {
		return 'strict' === $this->posture();
	}

	/**
	 * The Consent Mode update the head bootstrap pushes the moment the posture
	 * route answers opt-out, so Google tags read "granted" inside the
	 * wait_for_update window instead of after the footer runtime boots. It is
	 * exactly what the runtime itself pushes for an undecided opt-out visitor
	 * (every category default-granted), and the bootstrap only uses it when
	 * there is no consent cookie and no GPC signal; any other case waits for
	 * the runtime, which applies the visitor's cookie or GPC first.
	 *
	 * @return array<string,string>|null Null when Consent Mode is off.
	 */
	private function optout_update() {
		$opts = Anchor_Compliance_Settings::get();
		if ( empty( $opts['advanced']['consent_mode_enabled'] ) ) {
			return null;
		}
		return array_fill_keys( array_keys( Anchor_Compliance_Consent_Mode::signal_map() ), 'granted' );
	}

	/**
	 * The config the head bootstrap (assets/posture.js) reads.
	 *
	 * On a page whose posture the server decided (a stored choice, or
	 * cache-friendly mode off) `deferred` is false and `posture` carries the
	 * server's answer: the bootstrap then settles at once and asks nothing.
	 * It is printed there too because other scripts (Anchor Call Tracking)
	 * detect the consent layer by window.AnchorCompliancePosture.
	 *
	 * @return array
	 */
	public function bootstrap_config() {
		if ( ! $this->is_deferred() ) {
			return [
				'deferred' => false,
				'posture'  => $this->posture(),
			];
		}
		return [
			'deferred' => true,
			'url'      => rest_url( Anchor_Compliance_Rest::NAMESPACE . '/posture' ),
			'cookie'   => Anchor_Compliance_Consent_State::COOKIE,
			'key'      => self::SESSION_KEY,
			// The server saw Sec-GPC on this request. Such a response is sent
			// no-store, so this is only ever true on the visitor's own page.
			'gpc'      => $this->state->is_gpc(),
			'update'   => $this->optout_update(),
		];
	}

	/**
	 * Prints the head bootstrap on every page the module is on: it publishes
	 * window.AnchorCompliancePosture (the consent layer's detection signal),
	 * and on the shared strict page it also starts the posture request at
	 * parse time for the footer runtime. Hooked
	 * to wp_head priority 1, registered right after Consent_Mode::emit_defaults
	 * so any early `consent update` lands after the `consent default`.
	 */
	public function emit_bootstrap() {
		$opts = Anchor_Compliance_Settings::get();
		if ( empty( $opts['general']['enabled'] ) ) {
			return;
		}

		$path = Anchor_Asset_Loader::path( 'anchor-compliance/assets/posture.js' );
		$js   = is_readable( $path ) ? (string) file_get_contents( $path ) : '';
		if ( '' === trim( $js ) ) {
			return;
		}

		printf(
			"<!-- Anchor Compliance: posture bootstrap -->\n<script>window.AnchorCompliancePostureConfig=%s;\n%s</script>\n",
			wp_json_encode( $this->bootstrap_config() ),
			$js
		);
	}
}
