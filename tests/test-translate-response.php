<?php
/**
 * Translate: what happens to a finished page, what may reach Google, redirects and the module's boot.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Response extends Anchor_Translate_TestCase {

	const OPTIONS = [
		'enabled'           => true,
		'default_language'  => 'en',
		'languages'         => "en:English\nes:Español\nfr:Français",
		'exclude_selectors' => '',
		'preserve_phrases'  => '',
	];

	/** @var mysqli|null */
	private $other_visitor;

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
		$this->set_permalink_structure( '/%postname%/' );
		delete_option( Anchor_Translate_Breaker::OPTION );
		$this->cap( 100000 );
		$_COOKIE                   = [];
		$_POST                     = [];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->stub_google( static function ( $text ) {
			return preg_replace_callback( '/(<[^>]*>)|([^<]+)/u', static function ( $m ) {
				return isset( $m[2] ) ? mb_strtoupper( $m[2] ) : $m[0];
			}, $text );
		} );
	}

	public function tear_down() {
		$_COOKIE = [];
		$_POST   = [];
		unset( $_SESSION );
		if ( $this->other_visitor ) {
			$this->other_visitor->close();
			$this->other_visitor = null;
		}
		parent::tear_down();
	}

	private function cap( int $value ): void {
		remove_all_filters( 'anchor_translate_daily_character_limit' );
		add_filter( 'anchor_translate_daily_character_limit', static function () use ( $value ) {
			return $value;
		} );
	}

	private function language(): Anchor_Translate_Language {
		return new Anchor_Translate_Language( self::OPTIONS );
	}

	/** Visit a URL the way the module does: prefix off, WordPress routes the English page. */
	private function visit( string $uri, array $headers = [] ): Anchor_Translate_Response {
		$_SERVER['REQUEST_URI'] = $uri;
		$language               = $this->language();
		$this->assertTrue( Anchor_Translate_Request::boot( $language ) );
		$this->go_to( $_SERVER['REQUEST_URI'] );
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

	private function a_page( array $args = [] ): string {
		$id = self::factory()->post->create( $args + [ 'post_type' => 'page', 'post_title' => 'About us', 'post_content' => 'a<!--nextpage-->b<!--nextpage-->c' ] );
		return '/es' . wp_parse_url( get_permalink( $id ), PHP_URL_PATH );
	}

	private static function html( string $body ): string {
		return '<!DOCTYPE html><html lang="en"><body>' . $body . '</body></html>';
	}

	/* ------------------------------------------------------------- what may reach Google */

	public function test_an_ordinary_visit_may_buy() {
		$url = $this->a_page();
		foreach ( [ '', '?utm_source=x&gclid=1', '?paged=2', '?page=3' ] as $query ) {
			$this->assertFalse( $this->visit( $url . $query )->cache_only(), $query );
		}
		$_SERVER['REQUEST_METHOD'] = 'HEAD';
		$this->assertFalse( $this->visit( $url )->cache_only() );
	}

	public function test_anything_that_may_be_personal_never_buys() {
		$url = $this->a_page();
		foreach ( [ '?foo=1', '?utm_source=x&name=Jane', '?paged=Jane', '?s=jane', '?preview=true' ] as $query ) {
			$this->assertTrue( $this->visit( $url . $query )->cache_only(), $query );
		}
		$this->assertTrue( $this->visit( '/es/no-such-page/jane-doe/' )->cache_only(), '404' );
		$this->assertTrue( $this->visit( '/es/search/jane/' )->cache_only(), 'Search' );

		foreach ( [ 'POST', 'PUT', 'DELETE' ] as $method ) {
			$_SERVER['REQUEST_METHOD'] = $method;
			$this->assertTrue( $this->visit( $url )->cache_only(), $method );
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';

		foreach ( [ 'woocommerce_items_in_cart', 'wp_woocommerce_session_abc', 'wp-postpass_abc', 'comment_author_abc', 'comment_author_email_abc', 'wordpress_logged_in_abc' ] as $cookie ) {
			$_COOKIE = [ $cookie => '1' ];
			$this->assertTrue( $this->visit( $url )->cache_only(), $cookie );
		}
		$_COOKIE = [ 'wp-settings-time-1' => '1', '_ga' => '1', 'anchor_consent' => '1' ];
		$this->assertFalse( $this->visit( $url )->cache_only(), 'Harmless cookies' );
		$_COOKIE = [];

		wp_set_current_user( self::factory()->user->create() );
		$this->assertTrue( $this->visit( $url )->cache_only(), 'Logged in' );
	}

	public function test_a_page_that_says_it_is_private_never_buys() {
		// Signed agreements and certificates are reached by a secret path, not a query arg or a cookie.
		$url = $this->a_page();
		$this->assertTrue( $this->visit( $url, [ 'Cache-Control: no-store, private, max-age=0' ] )->cache_only() );
		$this->assertTrue( $this->visit( $url, [ 'Set-Cookie: comment_author_1=Jane; path=/' ] )->cache_only() );
		foreach ( [ 'no-store', 'no-store, max-age=0', 'max-age=0, NO-STORE', 'no-store, no-cache, must-revalidate, max-age=0' ] as $value ) {
			$this->assertTrue( $this->visit( $url, [ 'Set-Cookie: _ga=1', 'Cache-Control: ' . $value ] )->cache_only(), $value );
		}
		foreach ( [ 'no-cache, must-revalidate, max-age=0', 'public, max-age=60' ] as $value ) {
			$this->assertFalse( $this->visit( $url, [ 'Cache-Control: ' . $value, 'Set-Cookie: _ga=1' ] )->cache_only(), $value );
		}
	}

	public function test_the_consent_banner_says_nothing_about_the_visitor() {
		$url    = $this->a_page();
		$sent   = 'Cache-Control: ' . Anchor_Compliance_Banner::NO_STORE;
		$banner = static function (): bool {
			return apply_filters( 'anchor_compliance_defer_donotcachepage', false, Anchor_Compliance_Banner::NO_STORE );
		};
		$this->assertFalse( $banner(), 'Without this module the banner defines the constant itself.' );
		$response = $this->visit( $url, [ $sent ] );
		$this->assertTrue( $banner() );
		$this->assertFalse( $response->cache_only() );
		$response = $this->visit( $url, [ $sent, 'Cache-Control: no-store' ] );
		$banner();
		$this->assertTrue( $response->cache_only(), "The page's own header still counts." );
	}

	public function test_what_php_sends_when_a_session_starts_says_nothing_about_the_visitor() {
		$url     = $this->a_page();
		$expires = 'Expires: Thu, 19 Nov 1981 08:52:00 GMT';
		$default = 'Cache-Control: no-store, no-cache, must-revalidate';
		$cookie  = 'Set-Cookie: ' . session_name() . '=abc; path=/';
		foreach ( [ [ $cookie, $expires, $default, 'Pragma: no-cache' ], [ $expires, 'Cache-Control: private, max-age=10800' ], [ $cookie, 'Cache-Control: private, max-age=10800' ] ] as $headers ) {
			$this->assertFalse( $this->visit( $url, $headers )->cache_only(), implode( "\n", $headers ) );
		}
		foreach ( [ [ $expires, 'Pragma: no-cache', $default ], [ $default ], [ $expires, 'Cache-Control: no-store' ] ] as $headers ) {
			$this->assertTrue( $this->visit( $url, $headers )->cache_only(), "The page's own: " . implode( "\n", $headers ) );
		}
		$_COOKIE = [ session_name() => 'abc' ];
		$this->assertTrue( $this->visit( $url, [ $expires, $default ] )->cache_only(), 'A visitor who came with a session.' );
	}

	public function test_a_visitor_with_something_in_their_session_never_buys() {
		$url      = $this->a_page();
		$_SESSION = [ 'name' => 'Maria' ];
		$this->assertFalse( $this->visit( $url )->cache_only(), 'First visit of a theme that always starts a session.' );
		$_COOKIE = [ session_name() => 'abc' ];
		$this->assertTrue( $this->visit( $url )->cache_only() );
		$_SESSION = [];
		$this->assertFalse( $this->visit( $url )->cache_only(), 'Nothing in it.' );
	}

	public function test_the_page_after_a_form_never_buys_whatever_carried_the_message() {
		// The thank-you page reads a transient named by the form plugin's own cookie.
		$url = $this->a_page();
		set_transient( 'flash_k1', 'Thank you Maria, we booked your root canal', 60 );
		$_COOKIE = [ 'my_form_key' => 'k1', Anchor_Translate_Private_Visit::COOKIE => '1' ];
		$result  = $this->visit( $url )->decide( 200, 'text/html', self::html( '<p>' . get_transient( 'flash_k1' ) . '</p>' ) );
		$this->assertSame( [], $this->google_calls() );
		$this->assertTrue( $result['uncached'] );
		$this->assertStringContainsString( 'Thank you Maria', $result['html'] );
	}

	private function private_visit(): Anchor_Translate_Private_Visit {
		return new class() extends Anchor_Translate_Private_Visit {
			public $sent    = [];
			public $headers = [];
			protected function send( array $options ): void {
				$this->sent[] = $options;
			}
			protected function headers(): array {
				return $this->headers;
			}
		};
	}

	public function test_a_form_answered_with_a_redirect_marks_the_visitor() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$visit                     = $this->private_visit();
		$this->assertSame( '/thanks/', $visit->redirecting( '/thanks/' ) );
		$visit->redirecting( '/thanks/' );
		$this->assertCount( 1, $visit->sent, 'Once per request.' );
		$this->assertEqualsWithDelta( time() + 900, $visit->sent[0]['expires'], 5 );
		$this->assertSame( [ true, 'Lax', false ], [ $visit->sent[0]['httponly'], $visit->sent[0]['samesite'], $visit->sent[0]['secure'] ] );

		$_SERVER['HTTPS'] = 'on';
		$visit            = $this->private_visit();
		$visit->headers   = [ 'X-A: b', 'location: /thanks/' ]; // header() and exit, without wp_redirect().
		$visit->finishing();
		$this->assertTrue( $visit->sent[0]['secure'] );
	}

	public function test_what_does_not_mark_the_visitor() {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$visit                     = $this->private_visit();
		$visit->redirecting( '/a/' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$visit->finishing(); // Answered with a page.
		$visit->redirecting( false );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$visit->redirecting( '/a/' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$was                = $GLOBALS['pagenow'] ?? null;
		$GLOBALS['pagenow'] = 'options.php';
		set_current_screen( 'options-general' );
		$visit->redirecting( '/a/' );
		$this->assertSame( [], $visit->sent );
		$GLOBALS['pagenow'] = 'admin-post.php'; // Where public forms are sent.
		$visit->redirecting( '/a/' );
		$this->assertCount( 1, $visit->sent );
		$GLOBALS['pagenow'] = $was;
		unset( $GLOBALS['current_screen'] );
	}

	public function test_the_cookie_is_disclosed_as_necessary() {
		$services = ( new Anchor_Translate_Private_Visit() )->disclose( [ 'x' => [] ] );
		$this->assertSame( 'necessary', $services['anchor_translate']['category'] );
		$this->assertSame( 'anchor_translate_private', $services['anchor_translate']['cookies'][0]['name'] );
	}

	public function test_a_filter_can_add_protection_but_never_remove_it() {
		$url = $this->a_page();
		add_filter( 'anchor_translate_is_personal', '__return_true' );
		$this->assertTrue( $this->visit( $url )->cache_only() );
		remove_all_filters( 'anchor_translate_is_personal' );
		add_filter( 'anchor_translate_is_personal', '__return_false' );
		$this->assertFalse( $this->visit( $url )->cache_only() );
		$_COOKIE = [ 'comment_author_x' => 'Jane' ];
		$this->assertTrue( $this->visit( $url )->cache_only() );
	}

	public function test_calling_nocache_headers_makes_a_page_private_on_every_wordpress() {
		$url      = $this->a_page();
		$response = $this->visit( $url );
		wp_get_nocache_headers(); // Its header has no "private" before WordPress 6.8, so the call is what counts.
		$this->assertTrue( $response->cache_only() );

		$response = $this->visit( $url );
		Anchor_Translate_Response::prevent_caching();
		$this->assertFalse( $response->cache_only(), 'Our own call says nothing about the visitor.' );
		$ours = 'Cache-Control: ' . Anchor_Translate_Public_Page::quietly( 'wp_get_nocache_headers' )['Cache-Control'];
		$this->assertFalse( $this->visit( $url, [ $ours ] )->cache_only(), 'Nor does the header it sent.' );
	}

	public function test_what_the_visitor_sent_counts_even_if_a_plugin_hides_it_later() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$response                  = $this->visit( $this->a_page() );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/about-us/';
		$this->assertTrue( $response->cache_only() );
	}

	public function test_a_form_response_never_sends_a_name_to_google() {
		$url = $this->a_page();
		$this->visit( $url )->decide( 200, 'text/html', self::html( '<p>Thank you</p>' ) );
		$before = count( $this->google_calls() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$result                    = $this->visit( $url )->decide( 200, 'text/html; charset=UTF-8', self::html( '<p>Thank you</p><p>Jane Doe, we will call you</p>' ) );

		$this->assertCount( $before, $this->google_calls() );
		$this->assertSame( 'send', $result['action'] );
		$this->assertTrue( $result['uncached'] );
		$this->assertStringContainsString( '<p>THANK YOU</p><p>Jane Doe, we will call you</p>', $result['html'] );
	}

	public function test_error_pages_never_buy() {
		$result = $this->visit( $this->a_page() )->decide( 403, 'text/html', self::html( '<p>No entry for Jane</p>' ) );
		$this->assertSame( [ 'send', [] ], [ $result['action'], $this->google_calls() ] );
	}

	/* ------------------------------------------------------------------------- decisions */

	public function test_what_is_not_a_page_passes_through() {
		$html = self::html( '<p>Hello there</p>' );
		foreach ( [
			[ 200, 'application/json', '{"a":"<p>Hello</p>"}' ],
			[ 200, 'text/plain; charset=UTF-8', $html ],
			[ 200, 'application/rss+xml', '<rss><title>Hello</title></rss>' ],
			[ 500, 'text/html', $html ],
			[ 503, 'text/html', $html ],
			[ 302, 'text/html', $html ],
			[ 200, 'text/html', '' ],
			[ 200, 'text/html', " \n" ],
			[ 200, 'text/html', gzencode( $html ) ],
			[ 200, 'text/html', '{"message":"Hello there"}' ],
		] as [ $status, $type, $body ] ) {
			$result = $this->visit( $this->a_page() )->decide( $status, $type, $body );
			$this->assertSame( [ 'pass', $body ], [ $result['action'], $result['html'] ], "$status $type" );
		}
		$this->assertSame( 'pass', $this->visit( $this->a_page(), [ 'Content-Encoding: br' ] )->decide( 200, 'text/html', '<p>Hello there</p>' )['action'] );
		$this->assertSame( [], $this->google_calls() );
	}

	public function test_blocked_buying_redirects_until_nine_tenths_are_stored() {
		$url  = $this->a_page();
		$ten  = static function ( int $new ) {
			$body = '';
			foreach ( [ 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten' ] as $i => $word ) {
				$body .= '<p>' . ( $i < $new ? 'New ' : 'Old ' ) . $word . '</p>';
			}
			return self::html( $body );
		};
		$this->assertSame( 'redirect', $this->blocked( $url, $ten( 0 ) )['action'], 'Nothing stored' );

		$bought = $this->visit( $url )->decide( 200, 'text/html', $ten( 0 ) );
		$this->assertSame( [ 'send', false ], [ $bought['action'], $bought['uncached'] ] );

		$this->assertSame( [ 'send', false ], array_values( array_intersect_key( $this->blocked( $url, $ten( 0 ) ), [ 'action' => 1, 'uncached' => 1 ] ) ), 'All stored' );
		$this->assertSame( 'redirect', $this->blocked( $url, $ten( 2 ) )['action'], '80%' );

		$nearly = $this->blocked( $url, $ten( 1 ) );
		$this->assertSame( [ 'send', true ], [ $nearly['action'], $nearly['uncached'] ], '90%' );
		$this->assertStringContainsString( '<p>New one</p><p>OLD TWO</p>', $nearly['html'] );
	}

	public function test_a_page_that_turns_out_private_offers_no_translations_even_when_all_is_stored() {
		$url   = $this->a_page();
		$block = Anchor_Translate_Seo::OPEN . '<link rel="alternate" hreflang="es" href="http://example.org/es/about-us/" />' . "\n" . Anchor_Translate_Seo::CLOSE;
		$html  = str_replace( '<body>', "<head>$block</head><body>", self::html( '<p>Hello there</p>' ) );
		$this->assertStringContainsString( 'hreflang', $this->visit( $url )->decide( 200, 'text/html', $html )['html'] );

		$private = $this->visit( $url, [ 'Cache-Control: private' ] )->decide( 200, 'text/html', $html );
		$this->assertStringContainsString( '<p>HELLO THERE</p>', $private['html'] );
		$this->assertStringNotContainsString( 'hreflang', $private['html'] );
		$this->assertTrue( $private['private'], 'No cache may store it.' );

		$_COOKIE = [ 'woocommerce_items_in_cart' => '1' ];
		$theirs  = $this->visit( $url )->decide( 200, 'text/html', $html );
		$this->assertStringContainsString( '<p>HELLO THERE</p>', $theirs['html'] );
		$this->assertStringContainsString( 'hreflang', $theirs['html'], 'The page is public; only this visitor is not.' );
		$this->assertFalse( $theirs['private'] );
	}

	public function test_a_page_with_an_unbought_body_is_not_the_translated_page_however_long_its_menu() {
		$url  = $this->a_page();
		$menu = '';
		for ( $i = 0; $i < 60; $i++ ) {
			$menu .= '<li><a href="#a">Item ' . chr( 97 + $i % 26 ) . $i . '</a></li>';
		}
		$this->visit( $url )->decide( 200, 'text/html', self::html( "<ul>$menu</ul>" ) );
		$html   = self::html( "<ul>$menu</ul>" . str_repeat( '<p>' . str_repeat( 'The whole article. ', 20 ) . '</p>', 1 ) . '<p>' . str_repeat( 'More of it. ', 20 ) . '</p>' );
		$result = $this->blocked( $url, $html );
		$this->assertSame( [ 'redirect', 2 ], [ $result['action'], $result['missing'] ], '60 of 62 phrases, a third of the text.' );
		$this->assertStringContainsString( '<html lang="en">', $result['html'] );

		$_COOKIE = [ 'comment_author_x' => 'Jane' ];
		$result  = $this->visit( $url )->decide( 200, 'text/html', $html );
		$this->assertSame( [ 'send', true ], [ $result['action'], $result['uncached'] ] );
		$this->assertStringContainsString( '<html lang="en">', $result['html'], 'Points at English.' );
	}

	private function blocked( string $url, string $html ): array {
		$this->cap( 0 );
		$result = $this->visit( $url )->decide( 200, 'text/html', $html );
		$this->cap( 100000 );
		return $result;
	}

	public function test_a_phrase_that_can_never_be_bought_does_not_keep_the_page_out_of_the_cache() {
		$this->cap( 20 );
		$result = $this->visit( $this->a_page() )->decide( 200, 'text/html', self::html( '<p>Short</p><p>' . str_repeat( 'long ', 20 ) . '</p>' ) );
		$this->assertSame( [ 'send', false, 1 ], [ $result['action'], $result['uncached'], $result['missing'] ] );
	}

	public function test_of_two_simultaneous_first_views_one_buys_and_the_other_redirects() {
		$url  = $this->a_page();
		$html = self::html( '<p>Hello there</p>' );
		$lock = Anchor_Translate_Buying_Permit::page_lock( 'es', home_url( substr( $url, 3 ) ) );
		$this->assertLessThanOrEqual( 64, strlen( $lock ) );

		[ $host, $port ]     = explode( ':', DB_HOST ) + [ '', 3306 ];
		$this->other_visitor = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port );
		$this->assertSame( '1', $this->other_visitor->query( "SELECT GET_LOCK('$lock', 0)" )->fetch_row()[0] );

		$this->assertSame( 'redirect', $this->visit( $url . '?utm_source=x' )->decide( 200, 'text/html', $html )['action'] );
		$this->assertSame( [], $this->google_calls() );

		$this->other_visitor->query( "SELECT RELEASE_LOCK('$lock')" );
		$this->assertSame( 'send', $this->visit( $url )->decide( 200, 'text/html', $html )['action'] );
		$this->assertCount( 1, $this->google_calls() );
		$this->assertSame( '1', $this->other_visitor->query( "SELECT GET_LOCK('$lock', 0)" )->fetch_row()[0], 'Released afterwards' );
		$this->assertSame( 'send', $this->visit( $url )->decide( 200, 'text/html', $html )['action'], 'Nothing to buy: no lock needed' );
	}

	public function test_at_most_two_pages_of_a_site_are_bought_at_the_same_time() {
		$html = self::html( '<p>Hello there</p>' );
		[ $host, $port ]     = explode( ':', DB_HOST ) + [ '', 3306 ];
		$this->other_visitor = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port );
		$ask                 = function ( string $function, string $lock, string $more = '' ) {
			return $this->other_visitor->query( "SELECT $function('$lock'$more)" )->fetch_row()[0];
		};
		[ $one, $two ] = [ Anchor_Translate_Buying_Permit::slot_lock( 1 ), Anchor_Translate_Buying_Permit::slot_lock( 2 ) ];
		$ask( 'GET_LOCK', $one, ', 0' );
		$ask( 'GET_LOCK', $two, ', 0' );

		$url     = $this->a_page();
		$started = microtime( true );
		$this->assertSame( 'redirect', $this->visit( $url )->decide( 200, 'text/html', $html )['action'] );
		$this->assertLessThan( 1, microtime( true ) - $started, 'It does not wait.' );
		$this->assertSame( [], $this->google_calls() );
		$this->assertSame( '1', $ask( 'IS_FREE_LOCK', Anchor_Translate_Buying_Permit::page_lock( 'es', home_url( substr( $url, 3 ) ) ) ), 'The page is free for the next visitor.' );

		add_filter( 'anchor_translate_buying_slots', static function ( $slots ) {
			return $slots + 1;
		} );
		$this->assertSame( 'send', $this->visit( $url )->decide( 200, 'text/html', $html )['action'], 'The number is a setting.' );
		remove_all_filters( 'anchor_translate_buying_slots' );

		$ask( 'RELEASE_LOCK', $two );
		$this->assertSame( 'send', $this->visit( $this->a_page() )->decide( 200, 'text/html', self::html( '<p>Another page</p>' ) )['action'] );
		$this->assertSame( '1', $ask( 'IS_FREE_LOCK', $two ), 'Released afterwards.' );
	}

	public function test_the_places_are_released_when_translation_breaks() {
		$this->stub_google( static function () {
			throw new RuntimeException( 'broken' );
		} );
		remove_all_filters( 'pre_http_request' );
		add_filter( 'pre_http_request', static function () {
			throw new RuntimeException( 'broken' );
		} );
		$url = $this->a_page();
		$this->visit( $url )->decide( 200, 'text/html', self::html( '<p>Hello there</p>' ) );
		[ $host, $port ]     = explode( ':', DB_HOST ) + [ '', 3306 ];
		$this->other_visitor = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port );
		foreach ( [ Anchor_Translate_Buying_Permit::slot_lock( 1 ), Anchor_Translate_Buying_Permit::page_lock( 'es', home_url( substr( $url, 3 ) ) ) ] as $lock ) {
			$this->assertSame( '1', $this->other_visitor->query( "SELECT IS_FREE_LOCK('$lock')" )->fetch_row()[0] );
		}
	}

	public function test_phrases_bought_while_waiting_for_permission_are_not_bought_again() {
		$buyer = new Anchor_Translate_Phrase_Buyer( 'en', static function () {
			Anchor_Translate_Phrase_Store::put_many( [ 'Hello there' => 'HOLA' ], 'es' );
			return true;
		} );
		$result = $buyer->translate( [ Anchor_Translate_Segment::encode( 'Hello there', [] ) ], 'es', false );
		$this->assertSame( [ 'HOLA' ], $result['found'] );
		$this->assertSame( [], $this->google_calls() );
	}

	public function test_permission_is_only_asked_when_there_is_something_to_buy() {
		$asked = 0;
		$buyer = new Anchor_Translate_Phrase_Buyer( 'en', static function () use ( &$asked ) {
			$asked++;
			return false;
		} );
		$segments = [ Anchor_Translate_Segment::encode( 'Hello there', [] ) ];
		$this->assertFalse( $buyer->translate( $segments, 'es', true )['blocked'] );
		$this->assertSame( 0, $asked );
		$this->assertTrue( $buyer->translate( $segments, 'es', false )['blocked'] );
		$this->assertSame( 1, $asked );
		$this->assertSame( [], $this->google_calls() );
	}

	public function test_a_failure_inside_translation_sends_the_english_page_uncached() {
		add_filter( 'anchor_translate_daily_character_limit', static function () {
			throw new RuntimeException( 'broken' );
		}, 99 );
		$html   = self::html( '<p>Hello there</p>' );
		$result = $this->visit( $this->a_page() )->decide( 200, 'text/html', $html );
		$this->assertSame( [ 'send', $html, true ], [ $result['action'], $result['html'], $result['uncached'] ] );
	}

	/* ----------------------------------------------------------------------- the buffer */

	/** Run a page through start() and finish() inside a buffer that stands in for a page cache. */
	private function through_page_cache( callable $page ): array {
		$url  = $this->a_page();
		$seen = [];
		ob_start( static function ( $html ) use ( &$seen ) {
			$seen[] = [ $_SERVER['REQUEST_URI'], $html ];
			return '';
		} );
		$level    = ob_get_level();
		$response = $this->visit( $url );
		$response->start();
		$page();
		$response->finish();
		$this->assertSame( $level, ob_get_level() );
		ob_end_flush();
		$this->assertSame( [ $url ], array_column( $seen, 0 ), 'A page cache must see the URL the visitor asked for.' );
		return [ $seen[0][1], $response ];
	}

	public function test_a_page_arrives_once_and_complete_despite_open_buffers() {
		[ $html, $response ] = $this->through_page_cache( static function () {
			echo '<html lang="en"><body><p>Hello there</p>';
			ob_start( static function ( $html ) {
				return str_replace( 'plugin', 'plugin that filters', $html );
			} );
			echo '<p>From a plugin</p>';
			ob_start();
			echo '</body></html>';
		} );
		$this->assertSame( '<html lang="es"><body><p>HELLO THERE</p><p>FROM A PLUGIN THAT FILTERS</p></body></html>', $html );
		$this->assertFalse( has_action( 'shutdown', [ $response, 'finish' ] ), 'Only once.' );
	}

	public function test_a_buffer_closed_by_someone_else_is_still_translated() {
		$this->visit( $this->a_page() )->decide( 200, 'text/html', '<html lang="en"><p>Hello there</p></html>' );
		$calls    = count( $this->google_calls() );
		[ $html ] = $this->through_page_cache( static function () {
			echo '<html lang="en"><p>Hello there</p><p>And more</p></html>';
			ob_end_flush();
		} );
		// Half stored and nothing bought: what is stored is shown, but the page does not claim to be Spanish.
		$this->assertSame( '<html lang="en"><p>HELLO THERE</p><p>And more</p></html>', $html );
		$this->assertCount( $calls, $this->google_calls(), 'No requests from inside an output callback.' );
	}

	public function test_the_buffer_can_be_thrown_away_but_not_flushed_early() {
		[ $html ] = $this->through_page_cache( static function () {
			echo '<p>Never sent</p>';
			ob_clean();
			echo '<html lang="en"><p>Hello';
			@ob_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- themes "flush early" like this.
			echo ' there</p></html>';
		} );
		$this->assertSame( '<html lang="es"><p>HELLO THERE</p></html>', $html );
	}

	public function test_a_long_download_is_not_kept_in_memory() {
		foreach ( [ 'application/zip' => 0, 'text/html' => 0 ] as $type => $unused ) {
			$response = $this->visit( $this->a_page(), [ 'Content-Type: ' . $type ] );
			$received = 0;
			ob_start( static function ( $chunk ) use ( &$received ) {
				$received += strlen( $chunk );
				return '';
			}, 1024 );
			$response->start();
			$before = memory_get_usage();
			for ( $i = 0; $i < 12; $i++ ) {
				echo str_repeat( 'x', 1048576 );
			}
			$this->assertGreaterThan( 4 * 1048576, $received, $type );
			$this->assertLessThan( 10 * 1048576, memory_get_usage() - $before, $type );
			$response->finish();
			while ( ob_get_level() > 1 ) {
				ob_end_flush();
			}
			$this->assertSame( 12 * 1048576, $received, $type );
		}
	}

	public function test_a_redirect_replaces_the_page() {
		$sent = [];
		add_filter( 'wp_redirect', static function ( $to, $status ) use ( &$sent ) {
			$sent[] = [ $to, $status ];
			return false; // No real headers in a test run.
		}, 10, 2 );
		( new Anchor_Translate_Redirects( $this->language() ) )->hook();
		$this->cap( 0 );
		$url  = $this->a_page();
		$html = '<html><p>Hello there</p></html>';
		$this->assertSame( '', $this->visit( $url . '?utm_source=x' )->output( $html, false, true ) );
		$this->assertSame( [ [ home_url( substr( $url, 3 ) . '?utm_source=x' ), 302 ] ], $sent );
		// Too late to redirect: a visitor still gets a page.
		$this->assertSame( '<html ><p>Hello there</p></html>', $this->visit( $url )->output( $html, false, false ), 'In English, so it claims no language.' );
	}

	/* ----------------------------------------------------------------------- the toolbar */

	public function test_staff_see_how_many_phrases_are_missing() {
		$bar = '<div id="wpadminbar"><a href="/about/">Howdy, Jane</a><ul><li id="wp-admin-bar-site"><b>Site</b></li>'
			. '<li role="group" id="wp-admin-bar-anchor-translate-missing"><div class="ab-item ab-empty-item">' . Anchor_Translate_Missing_Notice::PLACEHOLDER . '</div></li></ul></div>';

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$result = $this->visit( $this->a_page() )->decide( 200, 'text/html', self::html( $bar . '<p>One</p><p>Two</p>' ) );
		$this->assertSame( 2, $result['missing'], 'The toolbar itself does not count.' );
		$this->assertStringContainsString( '2 phrases not translated yet', $result['html'] );
		$this->assertStringContainsString( '>Howdy, Jane</a>', $result['html'] );
		$this->assertSame( [], $this->google_calls() );

		$result = $this->visit( $this->a_page() )->decide( 200, 'text/html', self::html( $bar ) );
		$this->assertStringNotContainsString( 'anchor-translate-missing', $result['html'] );
		$this->assertStringContainsString( '<li id="wp-admin-bar-site"><b>Site</b></li></ul>', $result['html'] );
	}

	public function test_only_staff_get_the_toolbar_note() {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		foreach ( [ 'subscriber' => null, 'editor' => Anchor_Translate_Missing_Notice::PLACEHOLDER ] as $role => $title ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
			$bar = new WP_Admin_Bar();
			Anchor_Translate_Missing_Notice::add_node( $bar );
			$node = $bar->get_node( 'anchor-translate-missing' );
			$this->assertSame( $title, $node ? $node->title : null, $role );
		}
	}

	/* ----------------------------------------------------------------------- redirects */

	public function test_wordpress_redirects_keep_the_language() {
		$_SERVER['REQUEST_URI'] = '/es/contact/';
		$language               = $this->language();
		Anchor_Translate_Request::boot( $language );
		$redirects = new Anchor_Translate_Redirects( $language );
		foreach ( [
			'http://example.org/about/'                 => 'http://example.org/es/about/',
			'http://example.org/about'                  => 'http://example.org/es/about',
			'http://example.org/about/?utm_source=x#f'  => 'http://example.org/es/about/?utm_source=x#f',
			'/about/?sent=1'                            => 'http://example.org/es/about/?sent=1',
			'?sent=1'                                   => '/es/contact/?sent=1',
			'http://example.org/es/about/'              => 'http://example.org/es/about/',
			'http://example.org/fr/about/'              => 'http://example.org/fr/about/',
			'https://partner.example/thanks/'           => 'https://partner.example/thanks/',
			'http://example.org/wp-login.php?a=b'       => 'http://example.org/wp-login.php?a=b',
			'http://example.org/wp-admin/'              => 'http://example.org/wp-admin/',
			'http://example.org/wp-content/a.pdf'       => 'http://example.org/wp-content/a.pdf',
			''                                          => '',
		] as $from => $to ) {
			$this->assertSame( $to, $redirects->localize( $from ), $from );
		}
	}

	public function test_our_own_redirect_to_english_is_not_localised() {
		$_SERVER['REQUEST_URI'] = '/es/contact/';
		$language               = $this->language();
		Anchor_Translate_Request::boot( $language );
		( new Anchor_Translate_Redirects( $language ) )->hook();
		$sent = [];
		add_filter( 'wp_redirect', static function ( $to ) use ( &$sent ) {
			$sent[] = $to;
			return false;
		}, PHP_INT_MAX );
		Anchor_Translate_Redirects::send( 'http://example.org/contact/' );
		wp_redirect( 'http://example.org/contact/' );
		$this->assertSame( [ 'http://example.org/contact/', 'http://example.org/es/contact/' ], $sent );
	}

	public function test_pages_about_the_visitor_are_english_only() {
		$protected = $this->a_page( [ 'post_password' => 'secret' ] );
		$pages     = [ $protected => true, $this->a_page() => false, '/es/' => false, '/es/nope/' => false ];
		foreach ( $pages as $url => $english_only ) {
			$this->visit( $url );
			$this->assertSame( $english_only, Anchor_Translate_Redirects::is_english_only(), $url );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$this->assertFalse( Anchor_Translate_Redirects::is_english_only(), 'POST ' . $url );
			$_SERVER['REQUEST_METHOD'] = 'GET';
		}
		if ( function_exists( 'is_cart' ) ) { // WooCommerce remembers its answer for the whole test run, so use its filters.
			foreach ( [ 'woocommerce_is_cart', 'woocommerce_is_checkout', 'woocommerce_is_account_page' ] as $filter ) {
				add_filter( $filter, '__return_true' );
				$this->visit( '/es/' );
				$this->assertTrue( Anchor_Translate_Redirects::is_english_only(), $filter );
				remove_filter( $filter, '__return_true' );
			}
			$this->assertFalse( Anchor_Translate_Redirects::is_english_only() );
		}
	}

	/* ---------------------------------------------------------------------------- boot */

	private function module( bool $supported = true ): Anchor_Translate_Module {
		if ( ! $supported ) {
			return new class() extends Anchor_Translate_Module {
				protected function supported(): bool {
					return false;
				}
			};
		}
		return new Anchor_Translate_Module();
	}

	public function test_an_old_wordpress_only_gets_the_settings_and_a_notice() {
		update_option( Anchor_Translate_Module::OPTION_KEY, self::OPTIONS, false );
		$_SERVER['REQUEST_URI'] = '/es/about/';
		$level                  = ob_get_level();
		$module                 = $this->module( false );

		$this->assertSame( '/es/about/', $_SERVER['REQUEST_URI'] );
		$this->assertSame( $level, ob_get_level() );
		foreach ( [ 'shutdown', 'wp_redirect', 'wp_after_insert_post', 'wp_head', 'KinstaCache/purgeImmediate' ] as $hook ) {
			$this->assertFalse( $this->has_translate_callback( $hook ), $hook );
		}
		$this->assertSame( '', do_shortcode( '[anchor_translate_switcher]' ) );

		$this->assertSame( 10, has_action( 'admin_notices', [ $module, 'print_unsupported_notice' ] ) );
		$notice = static function () use ( $module ) {
			ob_start();
			$module->print_unsupported_notice();
			return ob_get_clean();
		};
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertStringNotContainsString( '6.5', $notice() );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertStringContainsString( '6.5', $notice() );
	}

	private function has_translate_callback( string $hook ): bool {
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$owner = is_array( $callback['function'] ) ? $callback['function'][0] : null;
				$owner = is_object( $owner ) ? get_class( $owner ) : (string) $owner;
				if ( 0 === strpos( $owner, 'Anchor_Translate_' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public function test_a_translated_request_is_routed_and_buffered_at_boot() {
		update_option( Anchor_Translate_Module::OPTION_KEY, self::OPTIONS, false );
		$_SERVER['REQUEST_URI'] = '/es/about/';
		$level                  = ob_get_level();
		$this->module();
		$opened = ob_get_level() - $level;
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		$this->assertSame( 1, $opened );
		$this->assertSame( '/about/', $_SERVER['REQUEST_URI'] );
		$this->assertTrue( $this->has_translate_callback( 'shutdown' ) );
	}

	public function test_nothing_is_routed_while_inactive_or_for_an_api_request() {
		$level = ob_get_level();
		update_option( Anchor_Translate_Module::OPTION_KEY, [ 'enabled' => false ] + self::OPTIONS, false );
		$_SERVER['REQUEST_URI'] = '/es/about/';
		$this->module();
		$this->assertSame( '/es/about/', $_SERVER['REQUEST_URI'] );

		update_option( Anchor_Translate_Module::OPTION_KEY, self::OPTIONS, false );
		$_GET['rest_route'] = '/wp/v2/posts';
		$this->module();
		unset( $_GET['rest_route'] );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->module();
		$this->assertSame( '/es/about/', $_SERVER['REQUEST_URI'] );
		$this->assertSame( $level, ob_get_level() );
	}

	public function test_switching_on_grants_the_pool_and_switching_off_stops_the_daily_job() {
		global $wpdb;
		$this->module();
		delete_option( Anchor_Translate_Module::OPTION_KEY );
		update_option( Anchor_Translate_Module::OPTION_KEY, self::OPTIONS, false ); // The very first save adds the option.
		$this->assertSame( Anchor_Translate_Spend_Ledger::WARM_ALLOWANCE, Anchor_Translate_Spend_Ledger::warm_remaining() );

		$this->module()->schedule_prune();
		$this->assertNotFalse( wp_next_scheduled( Anchor_Translate_Schema::CRON_HOOK ) );
		update_option( Anchor_Translate_Module::OPTION_KEY, [ 'enabled' => false ] + self::OPTIONS, false );
		$this->assertFalse( wp_next_scheduled( Anchor_Translate_Schema::CRON_HOOK ) );
	}

	public function test_leftovers_of_the_old_version_are_removed_once() {
		global $wpdb;
		delete_option( Anchor_Translate_Legacy::DONE_OPTION );
		update_option( 'anchor_translate_rewrite_version', '4', false );
		set_transient( 'anchor_translate_render_x', 'old', 100 );
		set_transient( 'anchor_translate_api_x', 'old', 100 );
		set_transient( 'someone_elses', 'keep', 100 );
		Anchor_Translate_Legacy::hook();
		$this->assertSame( 10, has_action( 'wp_loaded', [ 'Anchor_Translate_Legacy', 'remove' ] ) );
		Anchor_Translate_Legacy::remove();
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%transient%anchor\\_translate\\_%'" ) );
		$this->assertFalse( get_option( 'anchor_translate_rewrite_version' ) );
		$this->assertSame( 'keep', get_transient( 'someone_elses' ) );

		remove_action( 'wp_loaded', [ 'Anchor_Translate_Legacy', 'remove' ] );
		Anchor_Translate_Legacy::hook();
		$this->assertFalse( has_action( 'wp_loaded', [ 'Anchor_Translate_Legacy', 'remove' ] ) );
	}

	/* ------------------------------------------------------------------------- switcher */

	public function test_the_switcher_marks_the_language_and_keeps_page_and_query() {
		update_option( Anchor_Translate_Module::OPTION_KEY, self::OPTIONS, false );
		$url = $this->a_page();
		$_SERVER['REQUEST_URI'] = $url . '?q=a%26b&utm_source=x';
		$language = $this->language();
		Anchor_Translate_Request::boot( $language );
		$this->go_to( $_SERVER['REQUEST_URI'] );
		$html = ( new Anchor_Translate_Shortcode( $language ) )->render( [ 'style' => 'both' ] );

		$this->assertStringContainsString( 'class="anchor-translate-link active" href="http://example.org' . $url . '?q=a%26b" data-lang="es"', $html );
		$this->assertStringContainsString( 'class="anchor-translate-link" href="http://example.org' . substr( $url, 3 ) . '?q=a%26b" data-lang="en"', $html );
		$this->assertSame( 1, substr_count( $html, ' active' ) );
	}
}
