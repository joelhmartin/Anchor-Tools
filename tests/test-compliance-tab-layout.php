<?php
/**
 * Anchor Compliance — the `tab` layout (3.54.1): setting, one-time migration
 * of the old untouched default, render hook, and the close-icon fallback.
 */
class Test_Compliance_Tab_Layout extends WP_UnitTestCase {

	private function store( $value ) {
		update_option( Anchor_Compliance_Module::OPTION_KEY, $value, false );
	}

	private function stored() {
		return get_option( Anchor_Compliance_Module::OPTION_KEY );
	}

	public function test_tab_is_an_accepted_layout_and_the_settings_screen_offers_it() {
		$out = Anchor_Compliance_Settings::sanitize( [ 'appearance' => [ 'layout' => 'tab' ] ] );
		$this->assertSame( 'tab', $out['appearance']['layout'] );

		foreach ( [ 'bar', 'floating', 'modal', 'corner' ] as $layout ) {
			$out = Anchor_Compliance_Settings::sanitize( [ 'appearance' => [ 'layout' => $layout ] ] );
			$this->assertSame( $layout, $out['appearance']['layout'], "{$layout} still selectable" );
		}
		$this->assertContains( 'tab', Anchor_Compliance_Settings::LAYOUTS );
	}

	public function test_sanitize_stamps_the_current_revision() {
		$out = Anchor_Compliance_Settings::sanitize( [ 'appearance' => [ 'layout' => 'floating' ] ] );
		$this->assertSame( Anchor_Compliance_Settings::OPTION_REV, $out['_rev'] );
	}

	public function test_fresh_install_gets_the_tab_without_a_write() {
		delete_option( Anchor_Compliance_Module::OPTION_KEY );
		$this->assertFalse( Anchor_Compliance_Settings::maybe_migrate() );
		$this->assertFalse( $this->stored(), 'No option is created for a fresh install.' );
		$this->assertSame( 'tab', Anchor_Compliance_Settings::get()['appearance']['layout'] );
	}

	public function test_old_untouched_default_moves_to_the_tab() {
		$this->store( [
			'general'    => [ 'policy_version' => 3 ],
			'appearance' => [ 'layout' => 'floating', 'position' => 'bottom-left', 'radius' => 12 ],
		] );

		$this->assertTrue( Anchor_Compliance_Settings::maybe_migrate() );

		$stored = $this->stored();
		$this->assertSame( 'tab', $stored['appearance']['layout'] );
		$this->assertSame( 'bottom-left', $stored['appearance']['position'] );
		$this->assertSame( 12, $stored['appearance']['radius'], 'Other appearance choices are kept.' );
		$this->assertSame( 3, $stored['general']['policy_version'], 'Other sections are kept.' );
		$this->assertSame( Anchor_Compliance_Settings::OPTION_REV, $stored['_rev'] );
		$this->assertSame( 'tab', Anchor_Compliance_Settings::get()['appearance']['layout'] );
	}

	public function test_appearance_without_layout_keys_counts_as_the_old_default() {
		$this->store( [ 'appearance' => [ 'radius' => 4 ] ] );
		Anchor_Compliance_Settings::maybe_migrate();
		$this->assertSame( 'tab', $this->stored()['appearance']['layout'] );
	}

	/** @dataProvider chosen_layouts */
	public function test_a_layout_the_site_chose_is_kept( $layout, $position ) {
		$this->store( [ 'appearance' => [ 'layout' => $layout, 'position' => $position ] ] );

		Anchor_Compliance_Settings::maybe_migrate();

		$stored = $this->stored();
		$this->assertSame( $layout, $stored['appearance']['layout'] );
		$this->assertSame( $position, $stored['appearance']['position'] );
		$this->assertSame( Anchor_Compliance_Settings::OPTION_REV, $stored['_rev'] );
	}

	public function chosen_layouts() {
		return [
			'floating moved right' => [ 'floating', 'bottom-right' ],
			'floating centred'     => [ 'floating', 'bottom-center' ],
			'bar'                  => [ 'bar', 'bottom-left' ],
			'corner'               => [ 'corner', 'bottom-left' ],
			'modal'                => [ 'modal', 'top' ],
		];
	}

	public function test_migration_runs_once() {
		$this->store( [ 'appearance' => [ 'layout' => 'floating', 'position' => 'bottom-left' ] ] );
		$this->assertTrue( Anchor_Compliance_Settings::maybe_migrate() );

		// The admin later picks the old card on purpose: it must stick.
		$stored = $this->stored();
		$stored['appearance']['layout'] = 'floating';
		$this->store( $stored );

		$this->assertFalse( Anchor_Compliance_Settings::maybe_migrate() );
		$this->assertSame( 'floating', $this->stored()['appearance']['layout'] );
	}

	public function test_a_settings_save_of_the_old_card_is_not_migrated() {
		$this->store( Anchor_Compliance_Settings::sanitize( [ 'appearance' => [ 'layout' => 'floating', 'position' => 'bottom-left' ] ] ) );
		$this->assertFalse( Anchor_Compliance_Settings::maybe_migrate() );
		$this->assertSame( 'floating', $this->stored()['appearance']['layout'] );
	}

	public function test_get_ignores_the_revision_key() {
		$this->store( [ '_rev' => 2, 'appearance' => [ 'layout' => 'bar' ] ] );
		$opts = Anchor_Compliance_Settings::get();
		$this->assertArrayNotHasKey( '_rev', $opts );
		$this->assertSame( 'bar', $opts['appearance']['layout'] );
	}

	public function test_render_marks_the_root_with_the_tab_class() {
		delete_option( Anchor_Compliance_Module::OPTION_KEY );
		ob_start();
		Anchor_Compliance_Module::instance()->banner->render();
		$html = ob_get_clean();

		$this->assertMatchesRegularExpression( '/<div id="anchor-cmp" class="[^"]*\banchor-cmp--tab\b/', $html );
		// The heading stays: it is the dialog's accessible name.
		$this->assertStringContainsString( 'aria-labelledby="anchor-cmp-heading"', $html );
		$this->assertStringContainsString( 'id="anchor-cmp-heading"', $html );
	}

	public function test_placement_script_is_enqueued_after_the_runtime() {
		Anchor_Compliance_Module::instance()->banner->enqueue();
		$this->assertTrue( wp_script_is( 'anchor-compliance-placement', 'enqueued' ) );
		$deps = wp_scripts()->registered['anchor-compliance-placement']->deps;
		$this->assertContains( 'anchor-compliance', $deps );
	}

	public function test_close_icon_uses_the_shared_svg_when_available() {
		$this->assertStringContainsString( '<svg', Anchor_Compliance_Banner::close_icon() );
	}

	/**
	 * During a plugin update opcache can serve the old anchor-tools.php,
	 * which never loads Anchor_Icons, next to this file: the banner must
	 * still render (seen live 2026-12-22).
	 */
	public function test_close_icon_falls_back_when_the_icon_class_is_missing() {
		$html = Anchor_Compliance_Banner::close_icon( 'Anchor_Icons_Not_Loaded' );
		$this->assertStringContainsString( '&times;', $html );
		$this->assertStringContainsString( 'aria-hidden="true"', $html );
		$this->assertStringNotContainsString( '<svg', $html );
	}
}
