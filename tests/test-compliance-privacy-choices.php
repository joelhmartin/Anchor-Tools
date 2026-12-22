<?php
/**
 * Anchor Compliance — "Your Privacy Choices" (3.54.2): the opt-out region's
 * re-open label, its setting, and the shortcode marker the runtime relabels.
 * Behaviour in the browser (banner contents per region, pill label and icon)
 * is covered by e2e/compliance-privacy-choices.spec.js.
 */
class Test_Compliance_Privacy_Choices extends WP_UnitTestCase {

	public function tear_down() {
		unset( $_SERVER['HTTP_CF_IPCOUNTRY'] );
		delete_option( Anchor_Compliance_Module::OPTION_KEY );
		remove_all_filters( 'anchor_compliance_consent_link_text' );
		parent::tear_down();
	}

	private function banner() {
		$state = new Anchor_Compliance_Consent_State();
		$geo   = new Anchor_Compliance_Geo();
		return new Anchor_Compliance_Banner(
			$state,
			$geo,
			new Anchor_Compliance_Service_Registry(),
			new Anchor_Compliance_Consent_Mode( $state, $geo )
		);
	}

	public function test_choices_label_default_is_the_statutory_wording() {
		$this->assertSame( 'Your Privacy Choices', Anchor_Compliance_Settings::defaults()['content']['choices_label'] );
	}

	public function test_choices_label_is_plain_text_and_editable() {
		$out = Anchor_Compliance_Settings::sanitize( [ 'content' => [ 'choices_label' => 'Your California Privacy Choices <b>x</b>' ] ] );
		$this->assertSame( 'Your California Privacy Choices x', $out['content']['choices_label'] );
	}

	public function test_payload_ships_the_choices_label() {
		$this->assertSame( 'Your Privacy Choices', $this->banner()->payload()['i18n']['choices_label'] );
	}

	public function test_opt_out_render_keeps_the_preference_center_opt_out_in_statutory_wording() {
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'US';
		ob_start();
		$this->banner()->render();
		$html = ob_get_clean();

		$prefs = substr( $html, strpos( $html, 'id="anchor-cmp-prefs"' ) );
		$this->assertMatchesRegularExpression(
			'#anchor-cmp-prefs-actions.*data-anchor-action="reject-all">Do Not Sell or Share My Personal Information</button>#s',
			$prefs
		);
	}

	public function test_default_consent_link_is_marked_for_relabelling() {
		$html = do_shortcode( '[anchor_consent_link]' );
		$this->assertStringContainsString( 'data-acmp-choices="1"', $html );
		$this->assertStringContainsString( 'Cookie Preferences', $html );
	}

	public function test_custom_consent_link_wording_is_left_alone() {
		$this->assertStringNotContainsString( 'data-acmp-choices', do_shortcode( '[anchor_consent_link text="Privacy settings"]' ) );

		add_filter( 'anchor_compliance_consent_link_text', function () { return 'Manage cookies'; } );
		$this->assertStringNotContainsString( 'data-acmp-choices', do_shortcode( '[anchor_consent_link]' ) );
	}
}
