<?php
/**
 * Translate: popups and mega menus, whose HTML reaches the page as JSON inside a script.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Snippets extends Anchor_Translate_TestCase {

	const OPTIONS = [
		'enabled'           => true,
		'default_language'  => 'en',
		'languages'         => "en:English\nes:Español",
		'exclude_selectors' => '',
		'preserve_phrases'  => '',
	];
	const POPUP = '<div class="offer"><h2 title="Big news">Free <b>checkup</b> today</h2><a href="/book/">Book "now"</a><script>var t = "Free checkup today";</script></div>';
	const MENU  = '<ul><li><a href="/implants/">Dental implants</a></li></ul>';
	const CSS   = '.offer:after{content:"Free checkup today"}';
	const JS    = 'alert("Free checkup today"); var x = {"html":"<p>Our services</p>"};';

	private $memory;

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
		$this->set_permalink_structure( '/%postname%/' );
		delete_option( Anchor_Translate_Breaker::OPTION );
		$this->cap( 100000 );
		$_COOKIE                   = [];
		$_POST                     = [];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->memory              = ini_get( 'memory_limit' );
		remove_all_filters( 'anchor_tools_snippet_html' );
		require_once ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-universal-popups/anchor-universal-popups.php';
		require_once ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-mega-menu/anchor-mega-menu.php';
		$this->stub_google( static function ( $text ) {
			return preg_replace_callback( '/(<[^>]*>)|([^<]+)/u', static function ( $m ) {
				return isset( $m[2] ) ? mb_strtoupper( $m[2] ) : $m[0];
			}, $text );
		} );
		self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'about', 'post_title' => 'About' ] );
	}

	public function tear_down() {
		ini_set( 'memory_limit', $this->memory ); // phpcs:ignore WordPress.PHP.IniSet
		$_COOKIE = [];
		parent::tear_down();
	}

	private function cap( int $value ): void {
		remove_all_filters( 'anchor_translate_daily_character_limit' );
		add_filter( 'anchor_translate_daily_character_limit', static function () use ( $value ) {
			return $value;
		} );
	}

	private function popup( array $meta = [] ): int {
		$id = self::factory()->post->create( [ 'post_type' => Anchor_Universal_Popups_Module::CPT, 'post_title' => 'Offer' ] );
		foreach ( $meta + [ 'html' => self::POPUP, 'css' => self::CSS, 'js' => self::JS ] as $key => $value ) {
			update_post_meta( $id, 'up_' . $key, wp_slash( $value ) );
		}
		return $id;
	}

	private function menu( array $meta = [] ): int {
		$id = self::factory()->post->create( [ 'post_type' => Anchor_Mega_Menu_Module::CPT, 'post_title' => 'Menu' ] );
		foreach ( $meta + [ 'html' => self::MENU, 'css' => self::CSS, 'js' => self::JS, 'trigger_class' => 'services' ] as $key => $value ) {
			update_post_meta( $id, 'mm_' . $key, wp_slash( $value ) );
		}
		return $id;
	}

	/** Prepare a request: null for an English page, where the module makes no response. */
	private function visit( string $uri, array $headers = [] ): ?Anchor_Translate_Response {
		$_SERVER['REQUEST_URI'] = $uri;
		$language               = new Anchor_Translate_Language( self::OPTIONS );
		$translated             = Anchor_Translate_Request::boot( $language );
		$this->go_to( $_SERVER['REQUEST_URI'] );
		if ( ! $translated ) {
			return null;
		}
		return new class( $language, self::OPTIONS, $headers ) extends Anchor_Translate_Response {
			private $headers;
			public function __construct( $language, $options, $headers ) {
				$this->headers = $headers;
				parent::__construct( $language, $options );
			}
			protected function headers(): array {
				return $this->headers;
			}
		};
	}

	/** The page as WordPress and both modules make it. */
	private function render( string $body = '<p>Hello there</p>' ): string {
		foreach ( [ 'up-frontend', 'mm-frontend' ] as $handle ) {
			wp_deregister_script( $handle );
			wp_deregister_style( $handle );
		}
		ob_start();
		( new Anchor_Universal_Popups_Module() )->frontend_assets();
		( new Anchor_Mega_Menu_Module() )->frontend_assets();
		wp_scripts()->print_extra_script( 'up-frontend' );
		wp_scripts()->print_extra_script( 'mm-frontend' );
		return '<!DOCTYPE html><html lang="en"><body>' . $body . ob_get_clean() . '</body></html>';
	}

	/** What the modules' own scripts will read, by variable name. */
	private static function data( string $html ): array {
		$found = [];
		foreach ( [ 'UP_SNIPPETS', 'MM_SNIPPETS' ] as $name ) {
			if ( preg_match( "/var $name = (.*);\n/", $html, $m ) ) {
				$found[ $name ] = json_decode( $m[1], true );
				self::assertIsArray( $found[ $name ], "$name is valid JSON." );
			}
		}
		return $found;
	}

	private function sent(): string {
		return wp_json_encode( array_column( $this->google_calls(), 'q' ), JSON_UNESCAPED_SLASHES );
	}

	public function test_popups_and_menus_are_translated_and_nothing_else_in_them_changes() {
		$this->popup();
		$this->menu();
		$response = $this->visit( '/es/about/' );
		$page     = $this->render();
		$result   = $response->decide( 200, 'text/html', $page );
		$before   = self::data( $page );
		$after    = self::data( $result['html'] );

		$this->assertSame( self::POPUP, $before['UP_SNIPPETS'][0]['html'] );
		$this->assertSame(
			'<div class="offer"><h2 title="BIG NEWS">FREE <b>CHECKUP</b> TODAY</h2><a href="/es/book/">BOOK "NOW"</a><script>var t = "Free checkup today";</script></div>',
			$after['UP_SNIPPETS'][0]['html']
		);
		$this->assertSame( '<ul><li><a href="/es/implants/">DENTAL IMPLANTS</a></li></ul>', $after['MM_SNIPPETS'][0]['html'] );
		$this->assertSame( self::CSS, $after['UP_SNIPPETS'][0]['css'] );
		$this->assertSame( self::JS, $after['MM_SNIPPETS'][0]['js'] );

		$before['UP_SNIPPETS'][0]['html'] = $after['UP_SNIPPETS'][0]['html'];
		$before['MM_SNIPPETS'][0]['html'] = $after['MM_SNIPPETS'][0]['html'];
		$this->assertSame( $before, $after );
		$this->assertStringContainsString( '<p>HELLO THERE</p>', $result['html'] );
		$this->assertFalse( $result['uncached'] );
		$this->assertCount( 1, $this->google_calls(), 'Bought together with the page.' );

		$this->assertSame( $result['html'], $this->visit( '/es/about/' )->decide( 200, 'text/html', $this->render() )['html'] );
		$this->assertCount( 1, $this->google_calls(), 'And only once.' );
	}

	public function test_a_popup_with_a_shortcode_only() {
		$this->popup( [ 'mode' => 'shortcode', 'shortcode' => '<p>Rendered [e2e_no_such] text</p>', 'html' => '' ] );
		$response = $this->visit( '/es/about/' );
		$html     = $response->decide( 200, 'text/html', $this->render() )['html'];
		$this->assertSame( '<p>RENDERED [E2E_NO_SUCH] TEXT</p>', self::data( $html )['UP_SNIPPETS'][0]['shortcode_content'] );
	}

	public function test_english_pages_and_sites_without_translate_get_the_same_bytes() {
		$this->popup();
		$this->menu();
		update_option( Anchor_Translate_Module::OPTION_KEY, self::OPTIONS, false );
		$this->assertNull( $this->visit( '/about/' ) );
		new Anchor_Translate_Module();
		$this->assertFalse( has_filter( 'anchor_tools_snippet_html' ) );
		$page = self::data( $this->render() );
		$this->assertSame( self::POPUP, $page['UP_SNIPPETS'][0]['html'] );
		$this->assertSame( self::MENU, $page['MM_SNIPPETS'][0]['html'] );
		$this->assertSame( [], $this->google_calls() );
	}

	public function private_visits(): array {
		return [
			'the page says so at the end' => [ '/es/about/', [ 'Cache-Control: no-store, private' ], [] ],
			'personal query'              => [ '/es/about/?name=jane', [], [] ],
			'visitor with a cart'         => [ '/es/about/', [], [ 'woocommerce_items_in_cart' => '1' ] ],
			'missing page'                => [ '/es/no-such-page/', [], [] ],
		];
	}

	/** @dataProvider private_visits */
	public function test_nothing_is_sent_for_a_private_visit( string $uri, array $headers, array $cookies ) {
		$this->popup();
		$_COOKIE  = $cookies;
		$response = $this->visit( $uri, $headers );
		$result   = $response->decide( 200, 'text/html', $this->render() );
		$this->assertSame( [], $this->google_calls() );
		$this->assertStringContainsString( 'Free <b>checkup</b> today', self::data( $result['html'] )['UP_SNIPPETS'][0]['html'] );
		$this->assertTrue( $result['uncached'] );
	}

	public function test_the_page_comes_first_and_a_popup_that_cannot_be_bought_stays_english() {
		$this->popup();
		$this->cap( 15 );
		$response = $this->visit( '/es/about/' );
		$result   = $response->decide( 200, 'text/html', $this->render() );
		$this->assertSame( 'send', $result['action'], 'The page itself is complete.' );
		$this->assertTrue( $result['uncached'], 'So that the next visit buys the rest.' );
		$this->assertStringContainsString( '<p>HELLO THERE</p>', $result['html'] );
		$this->assertStringContainsString( 'Free <b>checkup</b> today', self::data( $result['html'] )['UP_SNIPPETS'][0]['html'] );
		$this->assertLessThanOrEqual( 15, Anchor_Translate_Spend_Ledger::spent_today() );

		$this->cap( 100000 );
		$result = $this->visit( '/es/about/' )->decide( 200, 'text/html', $this->render() );
		$this->assertStringContainsString( 'FREE <b>CHECKUP</b> TODAY', self::data( $result['html'] )['UP_SNIPPETS'][0]['html'] );
		$this->assertFalse( $result['uncached'] );
	}

	public function test_a_translated_popup_does_not_make_up_for_an_english_page() {
		$this->popup();
		$this->visit( '/es/about/' )->decide( 200, 'text/html', $this->render( '' ) );
		$this->cap( 0 );
		$this->assertSame( 'redirect', $this->visit( '/es/about/' )->decide( 200, 'text/html', $this->render() )['action'] );
	}

	public function test_a_popup_left_off_this_page_is_not_bought() {
		$this->popup( [ 'exclude_urls' => '/about/' ] );
		$response = $this->visit( '/es/about/' );
		$page     = $this->render();
		$this->assertStringNotContainsString( 'UP_SNIPPETS', $page );
		$response->decide( 200, 'text/html', $page );
		$this->assertStringNotContainsString( 'checkup', $this->sent() );
	}

	public function encodings(): array {
		return [
			'WordPress before 6.9' => [ 0 ],
			'WordPress 6.9'        => [ JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ],
			'unescaped'            => [ JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ],
		];
	}

	/** @dataProvider encodings */
	public function test_however_the_json_is_written( int $flags ) {
		$html     = "<p title='a \\ b'>Café “menu” \\\"x\\\" </p>\n<a href=\"/x/\">Go</a>";
		$response = $this->visit( '/es/about/' );
		$this->assertSame( $html, apply_filters( 'anchor_tools_snippet_html', $html, 'mega_menu' ), 'Nothing is decided while the page renders.' );
		$other = wp_json_encode( [ [ 'html' => '<p>Not a snippet</p>', 'n' => 1 ] ], $flags );
		$page  = '<!DOCTYPE html><html><body><p>Hi</p><script>var A = ' . $other . '; var MM_SNIPPETS = ' . wp_json_encode( [ [ 'html' => $html, 'css' => $html ] ], $flags ) . ";\n</script></body></html>";
		$out   = $response->decide( 200, 'text/html', $page )['html'];
		$this->assertStringContainsString( 'var A = ' . $other . ';', $out );
		$this->assertSame( [ [ 'html' => "<p title=\"A \\ B\">CAFÉ “MENU” \\\"X\\\" </p>\n<a href=\"/es/x/\">GO</a>", 'css' => $html ] ], self::data( $out )['MM_SNIPPETS'] );
	}

	public function test_a_translation_cannot_end_the_script() {
		remove_all_filters( 'pre_http_request' );
		$this->stub_google( static function ( $text ) {
			return 'x &lt;/script&gt; " \\ ' . "\u{2028}" . ' ' . $text;
		} );
		$response = $this->visit( '/es/about/' );
		apply_filters( 'anchor_tools_snippet_html', '<p>Hello</p>', 'mega_menu' );
		$page = '<html><body><script>var MM_SNIPPETS = [{"html":"<p>Hello</p>"}];' . "\n" . '</script><p>555</p></body></html>';
		$out  = $response->decide( 200, 'text/html', $page )['html'];
		$this->assertSame( 1, substr_count( $out, '</script' ) );
		$this->assertStringContainsString( 'Hello</p>', self::data( $out )['MM_SNIPPETS'][0]['html'] );
	}

	public function test_only_scripts_count_and_not_excluded_ones() {
		$response = $this->visit( '/es/about/' );
		apply_filters( 'anchor_tools_snippet_html', '<p>Hello</p>', 'mega_menu' );
		$json = '"html":"<p>Hello</p>"';
		$page = '<html><body><p>5</p><code>' . esc_html( $json ) . '</code><!-- ' . $json . ' --><div class="notranslate"><script>var a = {' . $json . '};</script></div></body></html>';
		$this->assertSame( str_replace( '<html>', '<html lang="es">', $page ), $response->decide( 200, 'text/html', $page )['html'] );
		$this->assertSame( [], $this->google_calls() );
	}

	public function test_the_memory_estimate_counts_the_snippets() {
		ini_set( 'memory_limit', (string) ( memory_get_usage() + 64000000 ) ); // phpcs:ignore WordPress.PHP.IniSet
		$this->assertTrue( Anchor_Translate_Memory::fits( '<p>a</p>', [ '<p>b</p>' ] ) );
		$this->assertFalse( Anchor_Translate_Memory::fits( '<p>a</p>', [ '<p>b</p>', str_repeat( '<', 100000 ) ] ) );
	}

	public function test_snippets_too_large_for_the_memory_left_stay_english_and_the_page_does_not() {
		if ( -1 === wp_convert_hr_to_bytes( WP_MAX_MEMORY_LIMIT ) ) {
			$this->markTestSkipped( 'No limit here.' );
		}
		$response = $this->visit( '/es/about/' );
		$page     = '<html><body><p>Hi there</p><script>var MM_SNIPPETS = [{"html":"<p>Hello</p>"}];</script></body></html>';
		apply_filters( 'anchor_tools_snippet_html', '<p>Hello</p>', 'mega_menu' );
		apply_filters( 'anchor_tools_snippet_html', str_repeat( '<', 2000000 ), 'mega_menu' );
		ini_set( 'memory_limit', WP_MAX_MEMORY_LIMIT ); // phpcs:ignore WordPress.PHP.IniSet
		$out = $response->decide( 200, 'text/html', $page )['html'];
		$this->assertSame( str_replace( [ '<html>', 'Hi there' ], [ '<html lang="es">', 'HI THERE' ], $page ), $out );
	}
}
