<?php
/**
 * Translate: the settings screen tells the truth.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Admin extends Anchor_Translate_TestCase {

	const OPTION = 'anchor_translate_options';

	const OPTIONS = [
		'enabled'           => true,
		'default_language'  => 'en',
		'languages'         => "en:English\nes:Español",
		'exclude_selectors' => '',
		'preserve_phrases'  => '',
	];

	/** @var Anchor_Translate_Module */
	private $module;

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$this->use_real_tables();
		$this->set_permalink_structure( '/%postname%/' );
		delete_option( Anchor_Translate_Breaker::OPTION );
		delete_option( Anchor_Translate_Large_Pages::OPTION );
		delete_option( self::OPTION );
		$GLOBALS['wp_settings_errors'] = [];
		$_COOKIE                       = [];
		$_POST                         = [];
		$_SERVER['REQUEST_METHOD']     = 'GET';
		$this->api_key( 'test-key' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->module = new Anchor_Translate_Module();
	}

	public function tear_down() {
		$_GET = $_POST = $_REQUEST = $_COOKIE = [];
		$GLOBALS['wp_settings_errors'] = [];
		parent::tear_down();
	}

	private function api_key( string $key ): void {
		$settings                   = (array) get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
		$settings['google_api_key'] = $key;
		update_option( Anchor_Schema_Admin::OPTION_KEY, $settings, false );
	}

	private function admin(): Anchor_Translate_Admin {
		return new Anchor_Translate_Admin( true, new Anchor_Translate_Cache_Purger( new Anchor_Translate_Language( self::OPTIONS ) ) );
	}

	private function save( array $input ): array {
		$GLOBALS['wp_settings_errors'] = [];
		return ( new Anchor_Translate_Settings_Input() )->sanitize( $input + self::OPTIONS );
	}

	private function messages( string $type = '' ): string {
		$out = [];
		foreach ( get_settings_errors() as $error ) {
			if ( '' === $type || $type === $error['type'] ) {
				$out[] = html_entity_decode( $error['message'], ENT_QUOTES, 'UTF-8' );
			}
		}
		return implode( "\n", $out );
	}

	private function screen(): string {
		ob_start();
		$this->admin()->render_tab_content();
		return ob_get_clean();
	}

	private function panel(): string {
		return html_entity_decode( wp_strip_all_tags( $this->screen() ), ENT_QUOTES, 'UTF-8' );
	}

	/** Run an admin-post handler as a POST with a good nonce. @return array|null The stored result. */
	private function act( string $handler, string $action, array $post = [] ): ?array {
		$_POST                     = $post + [ '_wpnonce' => wp_create_nonce( $action ) ];
		$_REQUEST                  = $_POST;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$stop                      = static function ( $location ) {
			throw new RuntimeException( $location );
		};
		add_filter( 'wp_redirect', $stop, 1 );
		try {
			( new Anchor_Translate_Admin_Actions() )->$handler();
			$this->fail( 'No redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( admin_url( 'options-general.php?page=anchor-schema&tab=translate' ), $e->getMessage(), 'The result is not in the URL' );
		} finally {
			remove_filter( 'wp_redirect', $stop, 1 );
			$_SERVER['REQUEST_METHOD'] = 'GET';
		}
		return get_transient( Anchor_Translate_Admin_Actions::NOTICE . get_current_user_id() ) ?: null;
	}

	/* ------------------------------------------------------------------- saving */

	public function test_the_first_ever_save_grants_the_warm_pool() {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->assertSame( Anchor_Translate_Spend_Ledger::WARM_ALLOWANCE, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_each_unusable_line_is_named_and_the_good_ones_are_kept() {
		$saved = $this->save( [ 'languages' => "en:English\n!!:Bad\nfr\nde:\nes:Español\nes:Again\n\n  pt-BR : Português " ] );
		$this->assertSame( "en:English\nfr:FR\nde:DE\nes:Español\npt-BR:Português", $saved['languages'] );
		$errors = $this->messages( 'error' );
		foreach ( [ '“!!:Bad”', 'not a language code', '“es:Again”', 'already in the list' ] as $part ) {
			$this->assertStringContainsString( $part, $errors );
		}
		$this->assertStringContainsString( '“fr” had no name, so it was saved as “fr:FR”', $this->messages( 'warning' ) );
		$this->assertStringContainsString( '“de:DE”', $this->messages( 'warning' ) );
	}

	public function test_lines_the_site_already_serves_keep_their_address() {
		$stored = "en:English\nES:Español\nzh_CN:中文\nde";
		update_option( self::OPTION, [ 'languages' => $stored ] + self::OPTIONS, false );
		$saved = $this->save( [ 'languages' => $stored ] );
		$this->assertSame( "en:English\nES:Español\nzh_CN:中文\nde:DE", $saved['languages'] );
		$this->assertSame( '', $this->messages( 'error' ) );
	}

	public function test_a_new_code_must_be_one_google_can_translate_into() {
		foreach ( [ 'mx' => 'es', 'jp' => 'ja', 'cn' => 'zh-CN', 'kr' => 'ko', 'es-MX' => 'es', 'zh-Hans' => 'zh-CN', 'gr' => 'el' ] as $wrong => $right ) {
			$saved = $this->save( [ 'languages' => "en:English\nes:Español\n$wrong:Name" ] );
			$this->assertSame( "en:English\nes:Español", $saved['languages'], $wrong );
			$this->assertStringContainsString( "“{$wrong}”. Did you mean “{$right}”?", $this->messages( 'error' ) );
		}
		$this->save( [ 'languages' => "en:English\nqq:Name" ] );
		$this->assertStringContainsString( 'cannot translate into “qq”.', $this->messages( 'error' ) );
		$this->assertStringNotContainsString( 'Did you mean', $this->messages( 'error' ) );
	}

	public function test_breton_is_saved_with_a_hint_that_brazil_is_pt_br() {
		$this->assertSame( "en:English\nbr:Português", $this->save( [ 'languages' => "en:English\nbr:Português" ] )['languages'] );
		$this->assertStringContainsString( '“br” is the code for Breton. For Brazilian Portuguese use “pt-BR”.', $this->messages( 'warning' ) );
	}

	public function test_case_and_underscores_do_not_matter() {
		$input = [ 'default_language' => 'EN', 'languages' => "EN:English\nPT_br:Português\nZH-tw:中文\npt-BR:Again" ];
		$saved = $this->save( $input );
		$this->assertSame( [ 'en', "en:English\npt-BR:Português\nzh-TW:中文" ], [ $saved['default_language'], $saved['languages'] ] );
		$this->assertStringContainsString( '“PT_br:Português” was saved as “pt-BR:Português”', $this->messages( 'warning' ) );
		$this->assertStringContainsString( 'already in the list', $this->messages( 'error' ) );
		$this->assertSame( $saved, $this->save( $saved ), 'Its own output is accepted as it is.' );
	}

	public function test_a_stored_unknown_code_stays_and_is_reported() {
		$stored = "en:English\nmx:Español\nes:Español";
		update_option( self::OPTION, [ 'languages' => $stored ] + self::OPTIONS, false );
		$this->assertSame( $stored, $this->save( [ 'languages' => $stored ] )['languages'] );
		$this->assertSame( '', $this->messages( 'error' ) );
		$this->assertStringContainsString( 'cannot translate into “mx”. Did you mean “es”? Nothing is bought for that language', $this->panel() );
	}

	public function test_clean_up_does_not_rewrite_the_language_list() {
		$stored = "en:English\nes\n!!:Odd";
		update_option( self::OPTION, [ 'languages' => $stored ] + self::OPTIONS, false );
		$this->admin()->register_settings(); // As on admin-post.php: every write is sanitised.
		$this->act( 'deactivate_cleanup', 'anchor_translate_deactivate_cleanup', [ 'confirmed' => '1' ] );
		unregister_setting( 'anchor_translate_group', self::OPTION );
		$this->assertSame( [ false, $stored ], [ get_option( self::OPTION )['enabled'], get_option( self::OPTION )['languages'] ] );
	}

	public function test_a_list_with_nothing_usable_never_replaces_a_working_one() {
		update_option( self::OPTION, self::OPTIONS, false );
		foreach ( [ '', "!!:Bad\n??" ] as $list ) {
			$this->assertSame( "en:English\nes:Español", $this->save( [ 'languages' => $list ] )['languages'] );
			$this->assertStringContainsString( 'previous list was kept', $this->messages( 'error' ) );
		}
	}

	public function test_the_default_language_stays_in_the_list() {
		update_option( self::OPTION, self::OPTIONS, false );
		$saved = $this->save( [ 'default_language' => 'de' ] );
		$this->assertSame( 'en', $saved['default_language'] );
		$this->assertStringContainsString( 'stays “en”', $this->messages() );

		$saved = $this->save( [ 'languages' => 'es:Español' ] );
		$this->assertSame( [ 'en', "en:English\nes:Español" ], [ $saved['default_language'], $saved['languages'] ] );
		$this->assertStringContainsString( '“en:English” was added', $this->messages() );
	}

	public function test_a_code_that_hides_content_is_warned_about_and_saved() {
		self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'es', 'post_title' => 'Especialidades' ] );
		register_post_type( 'at_thing', [ 'public' => true, 'label' => 'Things', 'rewrite' => [ 'slug' => 'fr' ] ] );
		$parent = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'about' ] );
		self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'de', 'post_parent' => $parent ] );
		self::factory()->category->create( [ 'slug' => 'it', 'name' => 'Italy' ] );

		$saved = $this->save( [ 'languages' => "en:English\nes:Español\nfr:Français\nde:Deutsch\nit:Italiano" ] );
		unregister_post_type( 'at_thing' );

		$this->assertSame( 5, count( explode( "\n", $saved['languages'] ) ) );
		$warnings = $this->messages( 'warning' );
		$this->assertStringContainsString( 'Especialidades', $warnings );
		$this->assertStringContainsString( '/es/', $warnings );
		$this->assertStringContainsString( 'Things', $warnings );
		$this->assertStringNotContainsString( '/de/', $warnings, 'A child page is not hidden' );
		$this->assertStringNotContainsString( '/it/', $warnings, 'A category lives under /category/' );
		$this->assertSame( '', $this->messages( 'error' ) );
	}

	public function test_many_harmless_matches_do_not_hide_a_conflict() {
		self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'es', 'post_title' => 'Especialidades', 'post_date' => '2020-01-01 00:00:00' ] );
		for ( $i = 0; $i < 21; $i++ ) {
			$parent = self::factory()->post->create( [ 'post_type' => 'page' ] );
			self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'es', 'post_parent' => $parent ] );
		}
		$found = Anchor_Translate_Slug_Conflicts::find( [ 'es' ] );
		$this->assertCount( 1, $found );
		$this->assertStringContainsString( 'Especialidades', $found[0] );
	}

	public function test_an_archive_with_an_address_of_its_own_is_found() {
		register_post_type( 'at_product', [ 'public' => true, 'label' => 'Products', 'rewrite' => [ 'slug' => 'products' ], 'has_archive' => 'es' ] );
		register_post_type( 'at_hidden', [ 'public' => true, 'label' => 'Unrouted', 'rewrite' => false, 'has_archive' => 'es' ] );
		$found = Anchor_Translate_Slug_Conflicts::find( [ 'es' ] );
		unregister_post_type( 'at_product' );
		unregister_post_type( 'at_hidden' );
		$this->assertCount( 1, $found );
		$this->assertStringContainsString( 'Products', $found[0] );
	}

	public function test_one_save_shows_one_set_of_messages() {
		self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'es', 'post_title' => 'Especialidades' ] );
		$this->admin()->register_settings();
		$GLOBALS['wp_settings_errors'] = [];
		update_option( self::OPTION, [ 'languages' => "en:English\nes:Español\n!!:Bad" ] + self::OPTIONS, false ); // First save: sanitised twice.
		$codes = wp_list_pluck( get_settings_errors(), 'message' );
		$this->assertCount( 3, $codes, 'Settings saved, one error, one warning' );
		$this->assertStringContainsString( 'Settings saved.', implode( ' ', $codes ) );
		$this->assertSame( $codes, array_unique( $codes ) );
		unregister_setting( 'anchor_translate_group', self::OPTION );
	}

	public function test_selectors_and_phrases_survive_and_unusable_selectors_are_named() {
		$saved = $this->save( [ 'exclude_selectors' => ".brand\n#top\ndiv > p\n[data-x=\"1\"]", 'preserve_phrases' => "Smith & Sons\nSmile™" ] );
		$this->assertSame( ".brand\n#top\ndiv > p\n[data-x=\"1\"]", $saved['exclude_selectors'] );
		$this->assertSame( "Smith & Sons\nSmile™", $saved['preserve_phrases'] );
		$warnings = $this->messages( 'warning' );
		$this->assertStringContainsString( 'div > p', $warnings );
		$this->assertStringContainsString( '[data-x="1"]', $warnings );
		$this->assertStringNotContainsString( '.brand', $warnings );
	}

	private function pool( int $chars ): void {
		global $wpdb;
		$wpdb->update( Anchor_Translate_Schema::ledger_table(), [ 'chars' => $chars ], [ 'bucket' => 'warm' ] );
	}

	private function add_french(): array {
		return $this->save( [ 'languages' => "en:English\nes:Español\nfr:Français" ] );
	}

	public function test_adding_a_language_always_says_what_will_be_bought() {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->save( [] );
		$this->assertSame( '', $this->messages() );

		$this->add_french();
		$this->assertStringContainsString( 'about 150,000 characters', $this->messages( 'info' ) );
		$this->assertStringContainsString( '$3.00', $this->messages( 'info' ) );
		$this->assertSame( '', $this->messages( 'warning' ) );

		$this->save( [ 'enabled' => false, 'languages' => "en:English\nes:Español\nfr:Français" ] );
		$this->assertStringContainsString( 'until translation is switched on', $this->messages( 'info' ) );
	}

	public function test_the_estimate_covers_all_added_languages_together() {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->pool( 200000 ); // Enough for one.
		$this->save( [ 'languages' => "en:English\nes:Español\nfr:Français\nde:Deutsch" ] );
		$this->assertStringContainsString( 'about 300,000 characters, or $6.00', $this->messages( 'warning' ) );
		$this->assertStringContainsString( 'Only 200,000 first-run characters are left', $this->messages( 'warning' ) );
	}

	public function test_a_short_pool_is_warned_about_with_the_refill_and_not_refilled() {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->pool( 500 );
		$saved = $this->add_french();
		$this->assertStringContainsString( 'Only 500 first-run characters are left', $this->messages( 'warning' ) );
		$this->assertStringContainsString( 'Refill first-run allowance', $this->messages( 'warning' ) );
		update_option( self::OPTION, $saved, false );
		$this->assertSame( 500, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_the_warning_does_not_point_to_a_button_that_is_not_there() {
		update_option( self::OPTION, self::OPTIONS, false );
		add_filter( 'anchor_translate_warm_allowance', static function () {
			return 10;
		} );
		$this->pool( 10 ); // Full, so there is no refill button, and still too little for this site.
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello there' => 'Hola, muy buenos días' ], 'es' );
		$this->add_french();
		$this->assertStringContainsString( 'several days', $this->messages( 'warning' ) );
		$this->assertStringNotContainsString( 'Refill', $this->messages() );
		$this->assertStringNotContainsString( 'Refill first-run allowance', $this->screen() );
	}

	/* ------------------------------------------------------------------- actions */

	public function actions(): array {
		return [
			[ 'test_api', 'anchor_translate_test_api' ],
			[ 'deactivate_cleanup', 'anchor_translate_deactivate_cleanup' ],
			[ 'refill', 'anchor_translate_refill' ],
		];
	}

	/** @dataProvider actions */
	public function test_every_action_needs_the_capability_and_its_nonce( string $handler, string $action ) {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->pool( 500 );
		$this->stub_google( 'strtoupper' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$target = new Anchor_Translate_Admin_Actions();
		foreach ( [ 'no nonce' => [ 'administrator', '' ], 'wrong nonce' => [ 'administrator', 'other' ], 'editor' => [ 'editor', $action ] ] as $case => [ $role, $nonce ] ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
			$_POST    = [ 'confirmed' => '1' ] + ( $nonce ? [ '_wpnonce' => wp_create_nonce( $nonce ) ] : [] );
			$_REQUEST = $_POST;
			try {
				$target->$handler();
				$this->fail( $case );
			} catch ( WPDieException $e ) {
				$this->assertNotEmpty( $case );
			}
		}
		$this->assertTrue( (bool) get_option( self::OPTION )['enabled'] );
		$this->assertSame( [], $this->google_calls() );
		$this->assertSame( 500, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	/** @dataProvider actions */
	public function test_every_action_is_a_post( string $handler, string $action ) {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->pool( 500 );
		$this->stub_google( 'strtoupper' );
		$_GET     = [ '_wpnonce' => wp_create_nonce( $action ), 'confirmed' => '1' ];
		$_REQUEST = $_GET;
		try {
			( new Anchor_Translate_Admin_Actions() )->$handler();
			$this->fail( 'A link must not act.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( [], $this->google_calls() );
		}
		$this->assertTrue( (bool) get_option( self::OPTION )['enabled'] );
		$this->assertSame( 500, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_a_broken_spending_record_is_not_called_a_used_up_limit() {
		$this->stub_google( 'strtoupper' );
		$break = static function ( $query ) {
			return preg_match( '/^(UPDATE|INSERT IGNORE INTO) \S*anchor_translate_ledger/', $query ) ? 'SELECT nothing FROM at_missing_table' : $query;
		};
		add_filter( 'query', $break );
		$notice = $this->act( 'test_api', 'anchor_translate_test_api' );
		remove_filter( 'query', $break );
		$this->assertStringContainsString( 'spending record could not be written', $notice['message'] );
		$this->assertStringNotContainsString( 'daily character limit', $notice['message'] );
	}

	private function google_answers( $response ): void {
		add_filter( 'pre_http_request', static function () use ( $response ) {
			return is_wp_error( $response ) ? $response : [ 'headers' => [], 'body' => wp_json_encode( [ 'error' => [ 'message' => $response[1] ] ] ), 'response' => [ 'code' => $response[0], 'message' => '' ], 'cookies' => [], 'filename' => null ];
		} );
	}

	public function failures(): array {
		return [
			'rejected key' => [ [ 400, 'API key not valid. Please pass a valid API key: SECRETKEY123' ], 'Google rejected the API key' ],
			'api disabled' => [ [ 403, 'Cloud Translation API has not been used in project 1 before or it is disabled.' ], 'is not switched on' ],
			'referrer'     => [ [ 403, 'Requests from referer <empty> are blocked.' ], 'referrer' ],
			'quota'        => [ [ 429, 'Quota exceeded' ], 'limit on Google’s side' ],
			'other'        => [ [ 418, 'Teapot SECRETKEY123' ], 'error 418' ],
			'offline'      => [ new WP_Error( 'http_request_failed', 'cURL error 28: SECRETKEY123' ), 'could not reach Google' ],
		];
	}

	/** @dataProvider failures */
	public function test_the_api_test_explains_a_failure_without_the_key( $response, string $expected ) {
		$this->api_key( 'SECRETKEY123' );
		$this->google_answers( $response );
		$notice = $this->act( 'test_api', 'anchor_translate_test_api' );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( $expected, $notice['message'] );
		$this->assertStringNotContainsString( 'SECRETKEY123', $notice['message'] );
	}

	public function test_the_api_test_reports_success_limit_and_pause() {
		$this->stub_google( 'strtoupper' );
		update_option( Anchor_Translate_Breaker::OPTION, [ 'until' => time() + 600, 'step' => 600, 'reason' => 'transport' ], false );
		$notice = $this->act( 'test_api', 'anchor_translate_test_api' );
		$this->assertSame( 'success', $notice['type'] );
		$this->assertStringContainsString( 'pause has been lifted', $notice['message'] );
		$this->assertNull( Anchor_Translate_Breaker::state() );

		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Anchor_Translate_Schema::ledger_table() );
		add_filter( 'anchor_translate_daily_character_limit', '__return_zero' );
		$notice = $this->act( 'test_api', 'anchor_translate_test_api' );
		$this->assertStringContainsString( 'daily character limit', $notice['message'] );
	}

	public function test_the_api_test_reports_every_language() {
		update_option( self::OPTION, [ 'languages' => "en:English\nes:Español\nfr:Français\nmx:Mexico" ] + self::OPTIONS, false );
		$this->stub_google( 'strtoupper' );
		add_filter( 'pre_http_request', static function ( $pre, $args ) {
			return 'fr' === json_decode( $args['body'], true )['target']
				? [ 'headers' => [], 'body' => '{"error":{"code":400,"message":"Invalid Value"}}', 'response' => [ 'code' => 400, 'message' => '' ], 'cookies' => [], 'filename' => null ]
				: $pre;
		}, 20, 2 );
		$pause = [ 'until' => time() + 600, 'step' => 600, 'reason' => 'http_400' ];
		foreach ( [ '', '_es', '_fr' ] as $scope ) {
			update_option( 'anchor_translate_breaker' . $scope, $pause, false );
		}
		$this->assertStringContainsString( 'Calls to Google for Français', $this->panel() );

		$notice = $this->act( 'test_api', 'anchor_translate_test_api' );
		$this->assertSame( 'error', $notice['type'] );
		foreach ( [ 'These languages work: es: HELLO WORLD.', 'fr does not work: Google refused the request (error 400)', 'cannot translate into “mx”', 'the pause has been lifted', 'lifted for: es', 'fr is paused until' ] as $part ) {
			$this->assertStringContainsString( $part, $notice['message'] );
		}
		foreach ( [ '' => false, '_es' => false, '_fr' => true ] as $scope => $stays ) {
			$this->assertSame( $stays, false !== get_option( 'anchor_translate_breaker' . $scope ), "'$scope'" );
		}
	}

	public function test_clean_up_ends_every_pause() {
		foreach ( [ '', '_es' ] as $scope ) {
			update_option( 'anchor_translate_breaker' . $scope, [ 'until' => time() + 600, 'step' => 600, 'reason' => 'http_400' ], false );
		}
		$this->act( 'deactivate_cleanup', 'anchor_translate_deactivate_cleanup', [ 'confirmed' => '1' ] );
		$this->assertFalse( get_option( 'anchor_translate_breaker' ) );
		$this->assertFalse( get_option( 'anchor_translate_breaker_es' ) );
	}

	public function test_the_exclude_field_mentions_text_that_changes_on_every_visit() {
		$this->admin()->register_settings();
		$this->assertStringContainsString( 'changes on every visit', $this->screen() );
		unregister_setting( 'anchor_translate_group', self::OPTION );
	}

	public function test_a_failed_test_while_paused_says_so() {
		$this->google_answers( [ 400, 'API key not valid.' ] );
		update_option( Anchor_Translate_Breaker::OPTION, [ 'until' => time() + 600, 'step' => 600, 'reason' => 'http_400' ], false );
		$this->assertStringContainsString( 'paused until', $this->act( 'test_api', 'anchor_translate_test_api' )['message'] );
	}

	public function test_clean_up_asks_again_unless_confirmed() {
		update_option( self::OPTION, self::OPTIONS, false );
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello' => 'Hola' ], 'es' );

		$notice = $this->act( 'deactivate_cleanup', 'anchor_translate_deactivate_cleanup' );
		$this->assertSame( 'confirm', $notice['type'] );
		$this->assertTrue( (bool) get_option( self::OPTION )['enabled'] );
		$this->assertNotEmpty( Anchor_Translate_Phrase_Store::get_many( [ 'Hello' ], 'es' ) );
		$screen = $this->screen();
		$this->assertStringContainsString( 'name="confirmed" value="1"', $screen );
		$this->assertStringContainsString( 'bought again', $screen );

		$this->assertSame( 'success', $this->act( 'deactivate_cleanup', 'anchor_translate_deactivate_cleanup', [ 'confirmed' => '1' ] )['type'] );
		$this->assertFalse( (bool) get_option( self::OPTION )['enabled'] );
		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [ 'Hello' ], 'es' ) );
	}

	public function test_refill_needs_a_second_step_and_translation_to_be_on() {
		update_option( self::OPTION, self::OPTIONS, false );
		global $wpdb;
		$wpdb->update( Anchor_Translate_Schema::ledger_table(), [ 'chars' => 500 ], [ 'bucket' => 'warm' ] );

		$screen = $this->screen();
		$this->assertStringContainsString( 'Refill first-run allowance', $screen );
		$this->assertStringContainsString( '$6.00', $screen );
		$this->assertSame( 'confirm', $this->act( 'refill', 'anchor_translate_refill' )['type'] );
		$this->assertSame( 500, Anchor_Translate_Spend_Ledger::warm_remaining() );

		$this->assertSame( 'success', $this->act( 'refill', 'anchor_translate_refill', [ 'confirmed' => '1' ] )['type'] );
		$this->assertSame( Anchor_Translate_Spend_Ledger::WARM_ALLOWANCE, Anchor_Translate_Spend_Ledger::warm_remaining() );
		$this->assertStringNotContainsString( 'Refill first-run allowance', $this->screen(), 'Full pool: nothing to refill' );

		update_option( self::OPTION, [ 'enabled' => false ] + self::OPTIONS, false );
		$wpdb->update( Anchor_Translate_Schema::ledger_table(), [ 'chars' => 500 ], [ 'bucket' => 'warm' ] );
		$this->assertSame( 'error', $this->act( 'refill', 'anchor_translate_refill', [ 'confirmed' => '1' ] )['type'] );
		$this->assertSame( 500, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_a_refill_the_database_refuses_is_reported() {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->pool( 500 );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'INSERT INTO ' . Anchor_Translate_Schema::ledger_table() ) ? 'INSERT INTO nowhere_at_all VALUES (1)' : $query;
		};
		add_filter( 'query', $break );
		$notice = $this->act( 'refill', 'anchor_translate_refill', [ 'confirmed' => '1' ] );
		remove_filter( 'query', $break );
		$this->assertSame( 'error', $notice['type'] );
		$this->assertStringContainsString( 'not refilled', $notice['message'] );
		$this->assertSame( 500, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_a_result_is_shown_once_and_never_taken_from_the_url() {
		$_GET = [ 'anchor_translate_api_test' => 'success', 'anchor_translate_message' => 'Forged message' ];
		$this->assertStringNotContainsString( 'Forged message', $this->screen() );

		set_transient( Anchor_Translate_Admin_Actions::NOTICE . get_current_user_id(), [ 'type' => 'success', 'message' => 'Real message' ], 60 );
		$this->assertStringContainsString( 'Real message', $this->screen() );
		$this->assertStringNotContainsString( 'Real message', $this->screen() );
	}

	public function test_actions_are_posts_and_nothing_uses_a_browser_dialog() {
		update_option( self::OPTION, self::OPTIONS, false );
		$screen = $this->screen();
		$this->assertStringNotContainsString( 'action=anchor_translate', $screen );
		$this->assertStringNotContainsString( 'onclick', $screen );
		foreach ( array_merge( glob( ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-translate/includes/*.php' ), glob( ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-translate/assets/*.js' ) ) as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/(?<![\w>.$])(?:window\.)?(?:confirm|alert|prompt)\s*\(/', file_get_contents( $file ), basename( $file ) );
		}
	}

	public function test_assets_load_on_the_translate_tab_only() {
		$this->admin()->hook();
		$this->assertFalse( wp_script_is( 'anchor-translate-admin' ) );
		do_action( 'anchor_settings_enqueue_translate', 'settings_page_anchor-schema' );
		$this->assertTrue( wp_script_is( 'anchor-translate-admin' ) );
		$this->assertTrue( wp_style_is( 'anchor-translate-admin' ) );
		wp_dequeue_script( 'anchor-translate-admin' );
		wp_dequeue_style( 'anchor-translate-admin' );
	}

	/* ------------------------------------------------------------------- status panel */

	public function test_the_panel_shows_spend_phrases_and_times_in_the_site_time_zone() {
		update_option( 'timezone_string', 'America/Chicago' );
		update_option( self::OPTION, self::OPTIONS, false );
		Anchor_Translate_Spend_Ledger::reserve( 1234 );
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello' => 'Hola', 'Bye' => 'Adiós', 'Broken' => Anchor_Translate_Segment::REJECTED ], 'es' );
		$until = time() + 600;
		update_option( Anchor_Translate_Breaker::OPTION, [ 'until' => $until, 'step' => 600, 'reason' => 'http_403' ], false );

		$panel = $this->panel();
		foreach ( [
			'1,234 of 20,000',
			'300,000',
			'Español: 2',
			'Google refused the request',
			wp_date( get_option( 'time_format' ), $until ),
			wp_date( get_option( 'time_format' ) . ' T', strtotime( 'tomorrow 00:00:00 UTC' ) ),
			'not sent to Google',
		] as $part ) {
			$this->assertStringContainsString( $part, $panel );
		}
		$this->assertStringNotContainsString( 'UTC', $panel );
	}

	public function test_the_panel_counts_what_came_from_the_first_run_allowance() {
		update_option( self::OPTION, self::OPTIONS, false );
		Anchor_Translate_Spend_Ledger::reserve( 20000 );
		Anchor_Translate_Spend_Ledger::reserve( 130000 ); // From the pool.
		$panel = $this->panel();
		$this->assertStringContainsString( '150,000 characters, about $3.00', $panel );
		$this->assertStringContainsString( '20,000 of 20,000 under the daily limit', $panel );
		$this->assertStringContainsString( '130,000 from the first-run allowance', $panel );
	}

	public function test_the_panel_says_when_the_limit_is_nearly_used_up() {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->pool( 100 );
		Anchor_Translate_Spend_Ledger::reserve( 18000 );
		$this->assertStringNotContainsString( 'used up', $this->panel() );
		Anchor_Translate_Spend_Ledger::reserve( 1500 );
		$this->assertStringContainsString( 'nearly used up', $this->panel() );
	}

	public function test_the_panel_states_what_stops_translation() {
		update_option( self::OPTION, [ 'enabled' => false ] + self::OPTIONS, false );
		$this->api_key( '' );
		$panel = $this->panel();
		$this->assertStringContainsString( 'Translation is switched off', $panel );
		$this->assertStringContainsString( 'no Google API key', $panel );

		$old = new Anchor_Translate_Admin( false, new Anchor_Translate_Cache_Purger( new Anchor_Translate_Language( self::OPTIONS ) ) );
		ob_start();
		$old->render_tab_content();
		$this->assertStringContainsString( 'WordPress 6.5', ob_get_clean() );
	}

	public function test_the_panel_says_when_the_tables_are_missing() {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->assertStringNotContainsString( 'Nothing is being translated', $this->panel() );
		delete_option( Anchor_Translate_Schema::VERSION_OPTION );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'SELECT 1 FROM' ) ? 'SELECT 1 FROM at_missing_table' : $query;
		};
		add_filter( 'query', $break );
		$panel = $this->panel();
		remove_filter( 'query', $break );
		$this->assertStringContainsString( 'Nothing is being translated', $panel );
		$this->assertStringContainsString( 'database', $panel );
	}

	/* ------------------------------------------------------------------- large pages, fallback */

	public static function out_of_room(): int {
		throw new Anchor_Translate_Too_Large( 'Not enough memory to translate this page.' );
	}

	private function too_large( string $path, array $cookies = [] ): void {
		$this->go_to( home_url( '/' ) );
		wp_set_current_user( 0 ); // Logged-in staff never buy, and are never listed.
		$_COOKIE                = $cookies;
		$_SERVER['REQUEST_URI'] = '/es' . $path;
		$language               = new Anchor_Translate_Language( self::OPTIONS );
		Anchor_Translate_Request::boot( $language );
		$response = new Anchor_Translate_Response( $language, self::OPTIONS );
		// As the memory guard does part way through a page too large for the server.
		add_filter( 'anchor_translate_daily_character_limit', [ __CLASS__, 'out_of_room' ] );
		$this->stub_google( 'strtoupper' );
		try {
			$result = $response->decide( 200, 'text/html', '<!DOCTYPE html><html lang="en"><body><p>Hello</p></body></html>' );
		} finally {
			remove_filter( 'anchor_translate_daily_character_limit', [ __CLASS__, 'out_of_room' ] );
			Anchor_Translate_Request::restore();
			$_COOKIE = [];
		}
		$this->assertTrue( $result['uncached'] );
	}

	public function test_pages_too_large_to_translate_are_listed_by_path_only() {
		update_option( self::OPTION, self::OPTIONS, false );
		$this->too_large( '/huge/?utm_source=ad' );
		$this->too_large( '/secret/', [ 'woocommerce_items_in_cart' => '1' ] );
		$this->too_large( '/searched/?s=maria' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( [ '/huge/' ], Anchor_Translate_Large_Pages::paths() );
		$this->assertStringContainsString( '/huge/', $this->panel() );
	}

	public function test_output_too_big_to_collect_is_listed() {
		$this->go_to( home_url( '/' ) );
		wp_set_current_user( 0 );
		$_SERVER['REQUEST_URI'] = '/es/enormous/';
		$language               = new Anchor_Translate_Language( self::OPTIONS );
		Anchor_Translate_Request::boot( $language );
		$response = new Anchor_Translate_Response( $language, self::OPTIONS );
		ob_start();
		$response->start();
		echo '<!DOCTYPE html><html><body>', str_repeat( 'a', Anchor_Translate_Response::MAX_BYTES ), '</body></html>';
		$response->finish();
		ob_end_flush();
		ob_end_clean();
		$this->assertSame( [ '/enormous/' ], Anchor_Translate_Large_Pages::paths() );
	}

	private function count_writes( int &$writes ): void {
		add_filter( 'pre_update_option_' . Anchor_Translate_Large_Pages::OPTION, static function ( $value, $old ) use ( &$writes ) {
			$writes += (int) ( $value !== $old );
			return $value;
		}, 10, 2 );
	}

	public function test_the_large_page_list_keeps_the_latest_five_and_writes_each_path_once_a_day() {
		$writes = 0;
		$this->count_writes( $writes );
		foreach ( range( 1, 3 ) as $round ) {
			foreach ( range( 1, 7 ) as $i ) {
				Anchor_Translate_Large_Pages::note( "http://example.org/p$i/?name=x" );
			}
		}
		$this->assertSame( 7, $writes );
		$this->assertSame( [ '/p7/', '/p6/', '/p5/', '/p4/', '/p3/' ], Anchor_Translate_Large_Pages::paths() );
	}

	public function test_the_large_page_list_is_written_at_most_twenty_times_a_day() {
		$writes = 0;
		$this->count_writes( $writes );
		foreach ( range( 1, 30 ) as $i ) {
			Anchor_Translate_Large_Pages::note( "http://example.org/p$i/" );
		}
		$this->assertSame( 20, $writes );
		$this->assertSame( '/p20/', Anchor_Translate_Large_Pages::paths()[0] );

		$stored        = get_option( Anchor_Translate_Large_Pages::OPTION );
		$stored['day'] = '2000-01-01';
		update_option( Anchor_Translate_Large_Pages::OPTION, $stored, false );
		Anchor_Translate_Large_Pages::note( 'http://example.org/new/' );
		$this->assertSame( [ '/new/', '/p20/' ], array_slice( Anchor_Translate_Large_Pages::paths(), 0, 2 ) );
	}

	public function test_an_english_fallback_page_does_not_offer_translations() {
		$block = Anchor_Translate_Seo::OPEN . '<link rel="alternate" hreflang="es" href="http://example.org/es/" />' . "\n" . Anchor_Translate_Seo::CLOSE;
		$html  = "<!DOCTYPE html><html lang='en'><head>$block</head><body><p>Hello there</p></body></html>";
		add_filter( 'anchor_translate_daily_character_limit', static function () {
			throw new RuntimeException( 'broken' );
		} );
		$this->stub_google( 'strtoupper' );
		$this->go_to( home_url( '/' ) );
		wp_set_current_user( 0 );
		$_SERVER['REQUEST_URI'] = '/es/';
		$language               = new Anchor_Translate_Language( self::OPTIONS );
		Anchor_Translate_Request::boot( $language );
		$result = ( new Anchor_Translate_Response( $language, self::OPTIONS ) )->decide( 200, 'text/html', $html );
		Anchor_Translate_Request::restore();
		$this->assertSame( str_replace( $block, '', $html ), $result['html'] );
		$this->assertTrue( $result['uncached'] );
	}
}
