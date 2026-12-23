<?php
/**
 * Anchor Compliance — the re-open control setting (3.54.2): footer link by
 * default, the floating pill as an opt-in, and the rev-3 migration. Where the
 * link lands on the page is covered by e2e/compliance-reopen.spec.js.
 */
class Test_Compliance_Reopen_Control extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( Anchor_Compliance_Module::OPTION_KEY );
		parent::tear_down();
	}

	private function store( $value ) {
		update_option( Anchor_Compliance_Module::OPTION_KEY, $value, false );
	}

	private function stored() {
		return get_option( Anchor_Compliance_Module::OPTION_KEY );
	}

	private function render() {
		$state = new Anchor_Compliance_Consent_State();
		$geo   = new Anchor_Compliance_Geo();
		$banner = new Anchor_Compliance_Banner(
			$state,
			$geo,
			new Anchor_Compliance_Service_Registry(),
			new Anchor_Compliance_Consent_Mode( $state, $geo )
		);
		ob_start();
		$banner->render();
		return ob_get_clean();
	}

	public function test_default_is_the_footer_link() {
		$this->assertSame( 'footer', Anchor_Compliance_Settings::defaults()['appearance']['reopen'] );
		$this->assertSame( 'footer', Anchor_Compliance_Settings::get()['appearance']['reopen'] );
	}

	public function test_sanitize_accepts_both_modes_and_falls_back_to_footer() {
		foreach ( [ 'footer', 'floating' ] as $mode ) {
			$out = Anchor_Compliance_Settings::sanitize( [ 'appearance' => [ 'reopen' => $mode ] ] );
			$this->assertSame( $mode, $out['appearance']['reopen'] );
		}
		$out = Anchor_Compliance_Settings::sanitize( [ 'appearance' => [ 'reopen' => 'sideways' ] ] );
		$this->assertSame( 'footer', $out['appearance']['reopen'] );
	}

	public function test_default_render_prints_the_hidden_footer_link_outside_the_root_and_no_pill() {
		$html = $this->render();

		$this->assertStringNotContainsString( 'anchor-cmp-pill', $html );
		$this->assertMatchesRegularExpression(
			'#<div id="anchor-cmp-reopen" class="anchor-cmp-reopen" hidden><button type="button" class="anchor-cmp-link anchor-cmp-reopen__link" data-anchor-action="open-preferences" data-acmp-choices="1" data-acmp-own="1">Cookie Settings</button></div>#',
			$html
		);
		// After the root closes: the runtime hides #anchor-cmp once a choice exists.
		$this->assertMatchesRegularExpression( '#id="anchor-cmp-live"[^>]*></div></div><div id="anchor-cmp-reopen"#', $html );
		$this->assertSame( 1, substr_count( $html, 'id="anchor-cmp-reopen"' ) );
	}

	public function test_floating_render_prints_the_pill_and_no_footer_link() {
		$this->store( [ 'appearance' => [ 'reopen' => 'floating' ] ] );
		$html = $this->render();
		$this->assertStringContainsString( 'class="anchor-cmp-pill', $html );
		$this->assertStringNotContainsString( 'anchor-cmp-reopen', $html );
	}

	public function test_rev_2_site_moves_to_the_footer_link() {
		$this->store( [ '_rev' => 2, 'appearance' => [ 'layout' => 'bar', 'show_pill' => true, 'pill_position' => 'bottom-right' ] ] );

		$this->assertTrue( Anchor_Compliance_Settings::maybe_migrate() );

		$stored = $this->stored();
		$this->assertSame( Anchor_Compliance_Settings::OPTION_REV, $stored['_rev'] );
		$this->assertSame( 'footer', $stored['appearance']['reopen'] );
		$this->assertSame( 'bar', $stored['appearance']['layout'], 'The rev-2 step does not run again.' );
		$this->assertSame( 'bottom-right', $stored['appearance']['pill_position'], 'Pill choices are kept for a later switch back.' );
	}

	public function test_pre_rev_site_gets_both_steps() {
		$this->store( [ 'appearance' => [ 'layout' => 'floating', 'position' => 'bottom-left' ] ] );
		Anchor_Compliance_Settings::maybe_migrate();
		$stored = $this->stored();
		$this->assertSame( 'tab', $stored['appearance']['layout'] );
		$this->assertSame( 'footer', $stored['appearance']['reopen'] );
	}

	public function test_an_explicit_floating_choice_is_kept() {
		$this->store( [ '_rev' => 2, 'appearance' => [ 'reopen' => 'floating' ] ] );
		Anchor_Compliance_Settings::maybe_migrate();
		$this->assertSame( 'floating', $this->stored()['appearance']['reopen'] );
	}

	public function test_a_rev_3_floating_site_is_not_touched() {
		$this->store( Anchor_Compliance_Settings::sanitize( [ 'appearance' => [ 'reopen' => 'floating' ] ] ) );
		$this->assertFalse( Anchor_Compliance_Settings::maybe_migrate() );
		$this->assertSame( 'floating', $this->stored()['appearance']['reopen'] );
	}

	public function test_pill_warning_applies_only_to_a_floating_control_switched_off() {
		$this->assertFalse( Anchor_Compliance_Settings::pill_warning_applies( [ 'reopen' => 'footer', 'show_pill' => false ] ) );
		$this->assertFalse( Anchor_Compliance_Settings::pill_warning_applies( [ 'reopen' => 'floating', 'show_pill' => true ] ) );
		$this->assertTrue( Anchor_Compliance_Settings::pill_warning_applies( [ 'reopen' => 'floating', 'show_pill' => false ] ) );
	}
}
