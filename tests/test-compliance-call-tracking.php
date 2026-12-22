<?php
/**
 * Anchor Compliance — Anchor Call Tracking in the service registry, Web
 * Storage disclosure and the deny-time storage sweep payload, and the
 * original-numbers script.
 */
class Test_Compliance_Call_Tracking extends WP_UnitTestCase {

	/** The keys the dashboard's anchor-tracking.js writes (origin/main, 2026-12-22). */
	const STORAGE_KEYS = [
		'anchor_attr', 'anchor_first_touch', 'anchor_visitor', 'anchor_touches', 'anchor_sess',
		'anchor_pv', 'anchor_journey', 'anchor_gfn', 'anchor_pool_*', 'anchor_swapcfg_*',
	];

	public function tear_down() {
		delete_option( Anchor_Compliance_Module::OPTION_KEY );
		parent::tear_down();
	}

	private function reg() {
		return new Anchor_Compliance_Service_Registry();
	}

	private function banner() {
		$state = new Anchor_Compliance_Consent_State();
		$geo   = new Anchor_Compliance_Geo();
		return new Anchor_Compliance_Banner( $state, $geo, $this->reg(), new Anchor_Compliance_Consent_Mode( $state, $geo ) );
	}

	public function test_anchor_call_tracking_is_a_marketing_service_by_anchor_corps() {
		$svc = $this->reg()->all()['anchor_call_tracking'];
		$this->assertSame( 'Anchor Call Tracking', $svc['name'] );
		$this->assertSame( 'Anchor Corps', $svc['provider'] );
		$this->assertSame( 'marketing', $svc['category'] );
		$this->assertSame( [], $svc['cookies'], 'It keeps its state in Web Storage, not cookies.' );
	}

	public function test_its_script_is_gated_on_any_dashboard_host() {
		$reg = $this->reg();
		$this->assertSame( 'marketing', $reg->category_for_url( 'https://dashboard.anchorcorps.com/tracking/anchor-tracking.js?clientId=abc' ) );
		$this->assertSame( 'marketing', $reg->category_for_url( 'https://anchor-staging-xyz.a.run.app/tracking/anchor-tracking.js?clientId=abc' ) );
		$this->assertNull( $reg->category_for_url( 'https://example.com/wp-content/themes/x/anchor-tracking.js' ), 'Only the dashboard route, not any file of that name.' );
		$this->assertNull( $reg->category_for_url( 'https://dashboard.anchorcorps.com/widgets/anchor-chat.js' ) );
	}

	public function test_registers_exactly_the_scripts_storage_keys() {
		$names = wp_list_pluck( $this->reg()->all()['anchor_call_tracking']['storage'], 'name' );
		$this->assertSame( self::STORAGE_KEYS, $names );
		foreach ( $this->reg()->all()['anchor_call_tracking']['storage'] as $item ) {
			$this->assertNotEmpty( $item['type'] );
			$this->assertNotEmpty( $item['purpose'] );
			$this->assertNotEmpty( $item['duration'] );
		}
	}

	public function test_storage_patterns_follow_the_category() {
		$reg = $this->reg();
		$this->assertSame( self::STORAGE_KEYS, $reg->storage_patterns_for( [ 'marketing' ] ) );
		$this->assertSame( [], $reg->storage_patterns_for( [ 'analytics' ] ) );

		update_option( Anchor_Compliance_Module::OPTION_KEY, [ 'services' => [ 'anchor_call_tracking' => [ 'category' => 'analytics' ] ] ], false );
		$this->assertSame( self::STORAGE_KEYS, $this->reg()->storage_patterns_for( [ 'analytics' ] ), 'A category override moves the sweep too.' );

		update_option( Anchor_Compliance_Module::OPTION_KEY, [ 'services' => [ 'anchor_call_tracking' => [ 'enabled' => false ] ] ], false );
		$this->assertSame( [], $this->reg()->storage_patterns_for( [ 'marketing' ] ) );
	}

	public function test_storage_keys_are_disclosed_in_the_cookie_policy_rows() {
		$rows = $this->reg()->cookies_by_category()['marketing'];
		$mine = array_values( array_filter( $rows, function ( $r ) { return 'Anchor Corps' === $r['provider']; } ) );
		$this->assertCount( count( self::STORAGE_KEYS ), $mine );
		$this->assertSame( 'anchor_attr (localStorage)', $mine[0]['name'] );
		$this->assertSame( '30 days', $mine[0]['duration'] );
	}

	public function test_filter_added_service_without_storage_is_normalized() {
		add_filter( 'anchor_compliance_services', $f = function ( $s ) {
			$s['bare'] = [ 'name' => 'Bare', 'provider' => 'X', 'category' => 'marketing', 'patterns' => [ 'bare.example' ] ];
			return $s;
		} );
		try {
			$this->assertSame( [], $this->reg()->all()['bare']['storage'] );
			$this->assertNotEmpty( $this->reg()->cookies_by_category() );
		} finally {
			remove_filter( 'anchor_compliance_services', $f );
		}
	}

	public function test_payload_carries_storage_patterns_per_category() {
		$payload = $this->banner()->payload();
		$this->assertSame( [ 'functional', 'analytics', 'marketing' ], array_keys( $payload['storagePatterns'] ) );
		$this->assertContains( 'anchor_pool_*', $payload['storagePatterns']['marketing'] );
		$this->assertArrayNotHasKey( 'necessary', $payload['storagePatterns'], 'Necessary storage is never swept.' );
	}

	public function test_numbers_script_loads_before_the_runtime() {
		wp_deregister_script( 'anchor-compliance' );
		wp_deregister_script( 'anchor-compliance-numbers' );
		$this->banner()->enqueue();
		try {
			$this->assertTrue( wp_script_is( 'anchor-compliance-numbers', 'registered' ) );
			$this->assertContains( 'anchor-compliance-numbers', wp_scripts()->registered['anchor-compliance']->deps );
			$this->assertStringEndsWith( 'anchor-compliance/assets/numbers.js', strtok( wp_scripts()->registered['anchor-compliance-numbers']->src, '?' ) );
		} finally {
			wp_dequeue_script( 'anchor-compliance' );
			wp_deregister_script( 'anchor-compliance' );
			wp_deregister_script( 'anchor-compliance-numbers' );
			wp_dequeue_style( 'anchor-compliance' );
			wp_deregister_style( 'anchor-compliance' );
		}
	}
}
