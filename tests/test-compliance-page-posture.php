<?php
/**
 * Anchor Compliance — cache-friendly mode: the shared strict page, the
 * no-store rule, the posture bootstrap and the GET /posture route.
 */
class Test_Compliance_Page_Posture extends WP_UnitTestCase {

	public function tear_down() {
		unset( $_SERVER['HTTP_CF_IPCOUNTRY'], $_SERVER['HTTP_SEC_GPC'], $_COOKIE[ Anchor_Compliance_Consent_State::COOKIE ] );
		delete_option( Anchor_Compliance_Module::OPTION_KEY );
		parent::tear_down();
	}

	/** A valid consent cookie under the current policy version. */
	private function set_consent_cookie( array $cats ) {
		$_COOKIE[ Anchor_Compliance_Consent_State::COOKIE ] = Anchor_Compliance_Consent_State::encode( [
			'id' => 'c0ffee00-0000-4000-8000-000000000000', 'ts' => time(), 'v' => 1, 'cats' => $cats,
		] );
	}

	/** Fresh collaborators wired exactly as the module wires them. */
	private function wire() {
		$state   = new Anchor_Compliance_Consent_State();
		$geo     = new Anchor_Compliance_Geo();
		$posture = new Anchor_Compliance_Page_Posture( $geo, $state );
		$mode    = new Anchor_Compliance_Consent_Mode( $state, $posture );
		return [
			'state'   => $state,
			'geo'     => $geo,
			'posture' => $posture,
			'mode'    => $mode,
			'banner'  => new Anchor_Compliance_Banner( $state, $posture, new Anchor_Compliance_Service_Registry(), $mode ),
		];
	}

	private function settings( array $advanced ) {
		update_option( Anchor_Compliance_Module::OPTION_KEY, [ 'advanced' => $advanced ], false );
	}

	/* --- the setting -------------------------------------------------- */

	public function test_cache_friendly_defaults_on() {
		$this->assertTrue( Anchor_Compliance_Settings::defaults()['advanced']['cache_friendly'] );
		$this->assertTrue( Anchor_Compliance_Page_Posture::cache_friendly() );
	}

	public function test_sites_with_saved_settings_pick_the_new_default_up() {
		// A site that saved its settings before the key existed: get() merges
		// the stored section over the defaults, so the new key comes in on.
		update_option( Anchor_Compliance_Module::OPTION_KEY, [
			'advanced' => [ 'buffer_enabled' => true, 'consent_mode_enabled' => true, 'wait_for_update' => 500, 'honor_gpc' => true, 'debug' => false ],
		], false );
		$this->assertTrue( Anchor_Compliance_Settings::get()['advanced']['cache_friendly'] );
	}

	public function test_wait_for_update_defaults_to_1000_ms_but_a_stored_value_wins() {
		$this->assertSame( 1000, Anchor_Compliance_Settings::defaults()['advanced']['wait_for_update'] );
		$this->assertSame( 1000, Anchor_Compliance_Settings::sanitize( [ 'advanced' => [] ] )['advanced']['wait_for_update'] );

		// A site that saved its settings stores wait_for_update explicitly, so
		// the new default does not reach it; rollout has to set it.
		update_option( Anchor_Compliance_Module::OPTION_KEY, [ 'advanced' => [ 'wait_for_update' => 500 ] ], false );
		$this->assertSame( 500, (int) Anchor_Compliance_Settings::get()['advanced']['wait_for_update'] );
	}

	public function test_sanitize_treats_the_setting_as_a_checkbox() {
		$on  = Anchor_Compliance_Settings::sanitize( [ 'advanced' => [ 'cache_friendly' => '1' ] ] );
		$off = Anchor_Compliance_Settings::sanitize( [ 'advanced' => [] ] );
		$this->assertTrue( $on['advanced']['cache_friendly'] );
		$this->assertFalse( $off['advanced']['cache_friendly'], 'An unticked checkbox submits nothing; that means off.' );
	}

	public function test_disabled_module_is_never_cache_friendly() {
		update_option( Anchor_Compliance_Module::OPTION_KEY, [ 'general' => [ 'enabled' => false ] ], false );
		$this->assertFalse( Anchor_Compliance_Page_Posture::cache_friendly() );
	}

	/* --- the posture printed for an undecided visitor ------------------ */

	public function test_undecided_us_visitor_gets_the_strict_page() {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$w = $this->wire();

		$this->assertSame( 'optout', $w['geo']->posture(), 'Precondition: the visitor really is opt-out.' );
		$this->assertTrue( $w['posture']->is_deferred() );
		$this->assertSame( 'strict', $w['posture']->posture() );

		$defaults = $w['mode']->defaults_payload();
		foreach ( [ 'analytics_storage', 'ad_storage', 'ad_user_data', 'ad_personalization', 'functionality_storage' ] as $signal ) {
			$this->assertSame( 'denied', $defaults[ $signal ], "$signal must be denied on the shared page." );
		}
		$this->assertSame( 'granted', $defaults['security_storage'] );

		$p = $w['banner']->payload();
		$this->assertSame( 'strict', $p['posture'] );
		$this->assertTrue( $p['postureDeferred'] );
		$this->assertFalse( $p['categories']['analytics'] );
		$this->assertFalse( $p['categories']['marketing'] );
	}

	public function test_us_and_eu_undecided_pages_are_identical() {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$w = $this->wire();
		ob_start();
		$w['banner']->render();
		$us_html = ob_get_clean();
		$us_data = $w['banner']->payload();
		$us_gcm  = $w['mode']->defaults_payload();

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'DE';
		$w = $this->wire();
		ob_start();
		$w['banner']->render();
		$this->assertSame( $us_html, ob_get_clean(), 'Banner markup must not vary by country.' );
		$this->assertSame( $us_data, $w['banner']->payload(), 'Runtime payload must not vary by country.' );
		$this->assertSame( $us_gcm, $w['mode']->defaults_payload(), 'Consent Mode defaults must not vary by country.' );

		$this->assertStringContainsString( 'aria-modal="true"', $us_html, 'The shared page carries the strict banner.' );
	}

	public function test_undecided_us_visitor_has_marketing_snippets_neutralised() {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$state   = new Anchor_Compliance_Consent_State();
		$posture = new Anchor_Compliance_Page_Posture( new Anchor_Compliance_Geo(), $state );
		$blocker = new Anchor_Compliance_Script_Blocker( new Anchor_Compliance_Service_Registry(), $state, $posture );

		$out = $blocker->rewrite( '<html><body><script src="https://connect.facebook.net/en_US/fbevents.js"></script></body></html>' );
		$this->assertStringContainsString( 'data-anchor-src="https://connect.facebook.net/en_US/fbevents.js"', $out );
		$this->assertStringContainsString( 'data-anchor-consent="marketing"', $out );
	}

	public function test_a_stored_choice_follows_the_visitor_not_the_shared_page() {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$this->set_consent_cookie( [ 'necessary', 'analytics' ] );
		$w = $this->wire();

		$this->assertFalse( $w['posture']->is_deferred() );
		$this->assertSame( 'optout', $w['posture']->posture() );
		$p = $w['banner']->payload();
		$this->assertFalse( $p['postureDeferred'] );
		$this->assertTrue( $p['categories']['analytics'] );
		$this->assertFalse( $p['categories']['marketing'] );
	}

	public function test_turning_the_setting_off_restores_per_visitor_posture() {
		$this->settings( [ 'cache_friendly' => false, 'consent_mode_enabled' => true, 'buffer_enabled' => true ] );
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$w = $this->wire();

		$this->assertFalse( $w['posture']->is_deferred() );
		$this->assertSame( 'optout', $w['posture']->posture() );
		$this->assertSame( 'granted', $w['mode']->defaults_payload()['ad_storage'] );
		$this->assertFalse( $w['banner']->payload()['postureDeferred'] );
	}

	/* --- no-store ------------------------------------------------------- */

	public function test_no_store_matrix_in_cache_friendly_mode() {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$this->assertFalse( $this->wire()['banner']->should_send_no_store(), 'Undecided US visitor: the shared page is cacheable.' );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'DE';
		$this->assertFalse( $this->wire()['banner']->should_send_no_store(), 'Undecided EU visitor: the same shared page, cacheable.' );

		unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
		$this->assertFalse( $this->wire()['banner']->should_send_no_store(), 'Unknown country: still the shared page.' );

		$_SERVER['HTTP_SEC_GPC'] = '1';
		$this->assertTrue( $this->wire()['banner']->should_send_no_store(), 'A Sec-GPC page asserts GPC and must not be replayed.' );
		unset( $_SERVER['HTTP_SEC_GPC'] );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$this->set_consent_cookie( [ 'necessary', 'analytics', 'marketing' ] );
		$this->assertTrue( $this->wire()['banner']->should_send_no_store(), 'A consented page carries that visitor\'s grants: never cache it.' );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'DE';
		$this->assertTrue( $this->wire()['banner']->should_send_no_store() );
	}

	public function test_sec_gpc_is_ignored_for_caching_when_gpc_is_not_honored() {
		$this->settings( [ 'honor_gpc' => false, 'consent_mode_enabled' => true, 'buffer_enabled' => true, 'cache_friendly' => true ] );
		$_SERVER['HTTP_SEC_GPC'] = '1';
		$this->assertFalse( $this->wire()['banner']->should_send_no_store(), 'Unhonored GPC does not change the HTML.' );
	}

	public function test_legacy_no_store_matrix_when_the_setting_is_off() {
		$this->settings( [ 'cache_friendly' => false ] );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$this->assertTrue( $this->wire()['banner']->should_send_no_store(), 'Legacy: undecided visitor => no-store.' );

		$this->set_consent_cookie( [ 'necessary' ] );
		$this->assertFalse( $this->wire()['banner']->should_send_no_store(), 'Legacy: consented opt-out visitor stays cacheable.' );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'DE';
		$this->assertTrue( $this->wire()['banner']->should_send_no_store(), 'Legacy: strict posture => no-store.' );
	}

	public function test_no_cache_filter_still_wins_in_both_modes() {
		$this->set_consent_cookie( [ 'necessary' ] );
		add_filter( 'anchor_compliance_no_cache', '__return_false' );
		try {
			$this->assertFalse( $this->wire()['banner']->should_send_no_store() );
			$this->settings( [ 'cache_friendly' => false ] );
			$_SERVER['HTTP_CF_IPCOUNTRY'] = 'DE';
			$this->assertFalse( $this->wire()['banner']->should_send_no_store() );
		} finally {
			remove_filter( 'anchor_compliance_no_cache', '__return_false' );
		}
	}

	/* --- head bootstrap -------------------------------------------------- */

	private function bootstrap_html( $posture ) {
		ob_start();
		$posture->emit_bootstrap();
		return ob_get_clean();
	}

	public function test_bootstrap_is_printed_on_the_shared_page() {
		$w    = $this->wire();
		$html = $this->bootstrap_html( $w['posture'] );

		$this->assertStringContainsString( 'window.AnchorCompliancePostureConfig=', $html );
		$this->assertStringContainsString( 'AnchorCompliancePosture', $html );

		$cfg = $w['posture']->bootstrap_config();
		$this->assertTrue( $cfg['deferred'] );
		$this->assertStringEndsWith( 'anchor-compliance/v1/posture', $cfg['url'] );
		$this->assertSame( Anchor_Compliance_Consent_State::COOKIE, $cfg['cookie'] );
		$this->assertFalse( $cfg['gpc'] );
		$this->assertSame(
			array_fill_keys( array_keys( Anchor_Compliance_Consent_Mode::signal_map() ), 'granted' ),
			$cfg['update'],
			'The early update is the undecided opt-out grant set.'
		);
	}

	public function test_server_decided_pages_get_the_settled_bootstrap_without_a_request() {
		// A consented visitor: the server decided, so posture.js only
		// publishes the detection signal (contract point 1) and asks nothing.
		$this->set_consent_cookie( [ 'necessary' ] );
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$w   = $this->wire();
		$cfg = $w['posture']->bootstrap_config();
		$this->assertSame( [ 'deferred' => false, 'posture' => 'optout' ], $cfg );
		$this->assertStringContainsString( 'AnchorCompliancePosture', $this->bootstrap_html( $w['posture'] ) );

		// Legacy mode, undecided DE visitor.
		unset( $_COOKIE[ Anchor_Compliance_Consent_State::COOKIE ] );
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'DE';
		$this->settings( [ 'cache_friendly' => false ] );
		$w = $this->wire();
		$this->assertSame( [ 'deferred' => false, 'posture' => 'strict' ], $w['posture']->bootstrap_config() );
		$this->assertStringContainsString( '"deferred":false', $this->bootstrap_html( $w['posture'] ) );
	}

	public function test_bootstrap_is_not_printed_when_the_module_is_off() {
		update_option( Anchor_Compliance_Module::OPTION_KEY, [ 'general' => [ 'enabled' => false ] ], false );
		$this->assertSame( '', $this->bootstrap_html( $this->wire()['posture'] ) );
	}

	public function test_bootstrap_has_no_early_update_without_consent_mode() {
		$this->settings( [ 'consent_mode_enabled' => false, 'cache_friendly' => true ] );
		$this->assertNull( $this->wire()['posture']->bootstrap_config()['update'] );
	}

	public function test_bootstrap_reports_a_server_seen_gpc_signal() {
		$_SERVER['HTTP_SEC_GPC'] = '1';
		$this->assertTrue( $this->wire()['posture']->bootstrap_config()['gpc'] );
	}

	public function test_module_prints_the_bootstrap_after_the_consent_defaults() {
		$module = Anchor_Compliance_Module::instance();
		$this->assertInstanceOf( Anchor_Compliance_Module::class, $module );

		$defaults  = has_action( 'wp_head', [ $module->consent_mode, 'emit_defaults' ] );
		$bootstrap = has_action( 'wp_head', [ $module->page_posture, 'emit_bootstrap' ] );
		if ( false === $defaults || false === $bootstrap ) {
			$this->markTestSkipped( 'Front-end hooks are only added outside wp-admin.' );
		}
		$this->assertSame( $defaults, $bootstrap, 'Same priority; registration order puts the update after the default.' );

		$order = array_keys( $GLOBALS['wp_filter']['wp_head']->callbacks[ $defaults ] );
		$this->assertLessThan(
			array_search( _wp_filter_build_unique_id( 'wp_head', [ $module->page_posture, 'emit_bootstrap' ], $defaults ), $order, true ),
			array_search( _wp_filter_build_unique_id( 'wp_head', [ $module->consent_mode, 'emit_defaults' ], $defaults ), $order, true )
		);
	}

	/* --- GET /posture ---------------------------------------------------- */

	private function get_posture( $geo = null ) {
		$rest = new Anchor_Compliance_Rest( new Anchor_Compliance_Consent_Log(), $geo ? $geo : new Anchor_Compliance_Geo() );
		return $rest->handle_posture();
	}

	public function test_posture_route_is_registered_for_get() {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$routes = $wp_rest_server->get_routes();
		$this->assertArrayHasKey( '/anchor-compliance/v1/posture', $routes );
		$this->assertArrayHasKey( 'GET', $routes['/anchor-compliance/v1/posture'][0]['methods'] );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$res = $wp_rest_server->dispatch( new WP_REST_Request( 'GET', '/anchor-compliance/v1/posture' ) );
		$this->assertSame( 200, $res->get_status(), 'Anonymous visitors can read it.' );
		$wp_rest_server = null;
	}

	public function test_posture_route_answers_from_the_edge_header() {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$this->assertSame( [ 'posture' => 'optout', 'known' => true ], $this->get_posture()->get_data() );

		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'DE';
		$this->assertSame( [ 'posture' => 'strict', 'known' => true ], $this->get_posture()->get_data() );
	}

	public function test_posture_route_reports_unknown_with_the_configured_fallback() {
		$this->assertSame( [ 'posture' => 'strict', 'known' => false ], $this->get_posture()->get_data() );

		update_option( Anchor_Compliance_Module::OPTION_KEY, [ 'regions' => [ 'unknown_fallback' => 'optout' ] ], false );
		$this->assertSame( [ 'posture' => 'optout', 'known' => false ], $this->get_posture()->get_data() );
	}

	public function test_posture_route_is_never_cacheable() {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		$headers = $this->get_posture()->get_headers();
		$this->assertArrayHasKey( 'Cache-Control', $headers );
		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_posture_route_never_calls_the_metered_ip_api() {
		update_option( Anchor_Compliance_Module::OPTION_KEY, [
			'regions' => [ 'ip_api_provider' => 'ipinfo', 'ip_api_token' => 'test-token' ],
		], false );
		$calls = 0;
		$mock  = function () use ( &$calls ) {
			$calls++;
			return [ 'headers' => [], 'body' => 'US', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
		};
		add_filter( 'pre_http_request', $mock );
		try {
			$data = $this->get_posture()->get_data();
		} finally {
			remove_filter( 'pre_http_request', $mock );
		}
		$this->assertSame( 0, $calls, 'A public route must not mint tier-2 lookups.' );
		$this->assertFalse( $data['known'] );
	}
}
