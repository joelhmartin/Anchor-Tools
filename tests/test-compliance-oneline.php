<?php
/**
 * Anchor Compliance — the one-line tab banner (3.54.3): the shorter opt-out
 * notice default and its rev-4 migration, and the tab's control order + X.
 * Layout and the X's behaviour in the browser: e2e/compliance-oneline.spec.js.
 */
class Test_Compliance_Oneline extends WP_UnitTestCase {

	const OLD = 'We use cookies and similar technologies. You may opt out of the sale or sharing of your personal information.';
	const NEW = 'We use cookies to run this site and measure our ads. You can opt out under Customize.';

	public function tear_down() {
		delete_option( Anchor_Compliance_Module::OPTION_KEY );
		unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
		parent::tear_down();
	}

	private function store( $value ) {
		update_option( Anchor_Compliance_Module::OPTION_KEY, $value, false );
	}

	private function stored() {
		return get_option( Anchor_Compliance_Module::OPTION_KEY );
	}

	private function render() {
		$state  = new Anchor_Compliance_Consent_State();
		$geo    = new Anchor_Compliance_Geo();
		$banner = new Anchor_Compliance_Banner( $state, $geo, new Anchor_Compliance_Service_Registry(), new Anchor_Compliance_Consent_Mode( $state, $geo ) );
		ob_start();
		$banner->render();
		return ob_get_clean();
	}

	public function test_new_default_notice_text() {
		$this->assertSame( self::NEW, Anchor_Compliance_Settings::defaults()['content']['notice_body'] );
		$this->assertContains( self::OLD, Anchor_Compliance_Settings::OLD_NOTICE_BODIES );
	}

	public function test_rev_3_site_with_the_old_default_gets_the_new_one() {
		$this->store( [ '_rev' => 3, 'content' => [ 'notice_body' => self::OLD, 'body' => 'Our own strict text.' ], 'appearance' => [ 'reopen' => 'floating' ] ] );
		$this->assertTrue( Anchor_Compliance_Settings::maybe_migrate() );
		$stored = $this->stored();
		$this->assertSame( self::NEW, $stored['content']['notice_body'] );
		$this->assertSame( 'Our own strict text.', $stored['content']['body'] );
		$this->assertSame( 'floating', $stored['appearance']['reopen'] );
		$this->assertSame( 4, $stored['_rev'] );
	}

	public function test_old_default_with_stray_whitespace_counts() {
		$this->store( [ '_rev' => 3, 'content' => [ 'notice_body' => self::OLD . "\n" ] ] );
		Anchor_Compliance_Settings::maybe_migrate();
		$this->assertSame( self::NEW, $this->stored()['content']['notice_body'] );
	}

	public function test_custom_notice_text_is_never_overwritten() {
		foreach ( [ 'We use cookies. Opt out below.', self::OLD . ' Call us with questions.', '' ] as $custom ) {
			$this->store( [ '_rev' => 3, 'content' => [ 'notice_body' => $custom ] ] );
			Anchor_Compliance_Settings::maybe_migrate();
			$this->assertSame( $custom, $this->stored()['content']['notice_body'], "Kept: {$custom}" );
		}
	}

	public function test_site_without_stored_text_follows_the_default_without_a_content_key() {
		$this->store( [ '_rev' => 3, 'appearance' => [ 'layout' => 'tab' ] ] );
		Anchor_Compliance_Settings::maybe_migrate();
		$this->assertArrayNotHasKey( 'content', $this->stored() );
		$this->assertSame( self::NEW, Anchor_Compliance_Settings::get()['content']['notice_body'] );
	}

	public function test_rev_4_is_not_migrated_again() {
		$this->store( [ '_rev' => 4, 'content' => [ 'notice_body' => self::OLD ] ] );
		$this->assertFalse( Anchor_Compliance_Settings::maybe_migrate() );
		$this->assertSame( self::OLD, $this->stored()['content']['notice_body'], 'A site that typed the old text back keeps it.' );
	}

	public function test_tab_row_is_accept_reject_customize_then_the_x() {
		$html = $this->render();
		preg_match( '#<div class="anchor-cmp-actions">(.*?)</div>(.*?)</div>#s', $html, $m );
		preg_match_all( '#data-anchor-action="([a-z-]+)"#', $m[1], $actions );
		$this->assertSame( [ 'accept-all', 'reject-all', 'customize' ], $actions[1] );
		// The X follows the row (last in focus order), outside it: a corner control.
		$this->assertMatchesRegularExpression( '#^<button type="button" class="anchor-cmp-close" data-anchor-action="dismiss" aria-label="Close">#', $m[2] );
	}

	public function test_other_layouts_keep_their_order_and_have_no_x() {
		$this->store( [ 'appearance' => [ 'layout' => 'floating', 'position' => 'bottom-right' ] ] );
		$html = $this->render();
		preg_match( '#<div class="anchor-cmp-actions">(.*?)</div>#s', $html, $m );
		preg_match_all( '#data-anchor-action="([a-z-]+)"#', $m[1], $actions );
		$this->assertSame( [ 'customize', 'reject-all', 'accept-all' ], $actions[1] );
	}
}
