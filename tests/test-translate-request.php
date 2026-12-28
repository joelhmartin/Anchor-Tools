<?php
/**
 * Language-prefix routing: /es/about/ is rewritten to /about/ before WordPress routes it.
 *
 * @package Anchor\Translate\Tests
 */

use Anchor_Translate_Request as R;

class Test_Translate_Request extends Anchor_Translate_TestCase {

	private const CODES = [ 'es', 'pt-br' ];

	private function language() {
		return new Anchor_Translate_Language( [ 'default_language' => 'en', 'languages' => "en:English\nes:Español" ] );
	}

	/** @dataProvider provide_routed */
	public function test_parse_strips_the_prefix( $uri, $home_path, $lang, $expected ) {
		$this->assertSame( [ 'lang' => $lang, 'uri' => $expected ], R::parse( $uri, $home_path, self::CODES ) );
	}

	public function provide_routed() {
		return [
			'page with query'       => [ '/es/about/?a=1', '/', 'es', '/about/?a=1' ],
			'bare code'             => [ '/es', '/', 'es', '/' ],
			'bare code with query'  => [ '/es?a=1', '/', 'es', '/?a=1' ],
			'subdirectory'          => [ '/site/pt-br/x/', '/site/', 'pt-br', '/site/x/' ],
			'encoded query'         => [ '/es/?s=AT%26T', '/', 'es', '/?s=AT%26T' ],
			'query left untouched'  => [ '/es/a/?q=a+b%20c&u=%2f?x&&', '/', 'es', '/a/?q=a+b%20c&u=%2f?x&&' ],
			'encoded path'          => [ '/es/caf%C3%A9/', '/', 'es', '/caf%C3%A9/' ],
			'slug starting wp-'     => [ '/es/wp-tips/', '/', 'es', '/wp-tips/' ],
			'no protocol-relative'  => [ '/es//evil.example/', '/', 'es', '/evil.example/' ],
		];
	}

	/** @dataProvider provide_ignored */
	public function test_parse_ignores( $uri, $home_path ) {
		$this->assertNull( R::parse( $uri, $home_path, self::CODES ) );
	}

	public function provide_ignored() {
		return [
			[ '/essential-care/', '/' ],
			[ '/about/es/', '/' ],
			[ '/?lang=/es/', '/' ],
			[ '/es/', '/site/' ],
			[ '/es/wp-login.php', '/' ],
			[ '/es/wp-cron.php?doing_wp_cron=1', '/' ],
			[ '/es/wp-admin/admin-ajax.php', '/' ],
			[ '/es/wp-admin', '/' ],
			[ '/es/wp-json/wp/v2/posts', '/' ],
			[ '/es/index.php/wp-json/wp/v2/posts', '/' ],
			[ '/es/wp-content/uploads/a.jpg', '/' ],
			[ '/es/wp-includes/js/jquery.js', '/' ],
			[ '/es//wp-login.php', '/' ],
			[ '/es/xmlrpc.php', '/' ],
		];
	}

	public function test_current_language_defaults_until_set() {
		$language = $this->language();
		$this->assertSame( 'en', $language->get_current() );
		$language->set_current( 'fr' );
		$this->assertSame( 'en', $language->get_current(), 'A code that is not enabled is ignored.' );
		$language->set_current( 'es' );
		$this->assertSame( 'es', $language->get_current() );
	}

	public function test_boot_sets_language_without_rewrite_rules() {
		$this->set_permalink_structure( '/%postname%/' );
		$page = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'about' ] );

		$_SERVER['REQUEST_URI'] = '/es/about/?a=1';
		$language               = $this->language();
		R::boot( $language );
		$this->assertSame( '/about/?a=1', $_SERVER['REQUEST_URI'] );

		$this->go_to( home_url( $_SERVER['REQUEST_URI'] ) );
		$this->assertTrue( is_page( $page ) );
		$this->assertSame( 'es', $language->get_current() );
	}

	/** WordPress prefers PATH_INFO over REQUEST_URI, so both must lose the prefix. */
	public function test_boot_adjusts_path_info_so_wordpress_routes_the_page() {
		$this->set_permalink_structure( '/%postname%/' );
		self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'about' ] );

		$_SERVER['REQUEST_URI'] = '/es/about/';
		$_SERVER['PATH_INFO']   = '/es/about/';
		R::boot( $this->language() );
		$this->assertSame( '/about/', $_SERVER['PATH_INFO'] );

		$wp = new WP();
		$wp->parse_request();
		$this->assertSame( 'about', $wp->request );
	}

	public function test_boot_handles_a_subdirectory_install() {
		add_filter(
			'home_url',
			static function ( $url, $path ) {
				return 'http://example.org/site/' . ltrim( (string) $path, '/' );
			},
			10,
			2
		);
		$_SERVER['REQUEST_URI'] = '/site/es/about/';
		$_SERVER['PATH_INFO']   = '/es/about/'; // relative to index.php, so no home path.
		$language               = $this->language();
		R::boot( $language );

		$this->assertSame( '/site/about/', $_SERVER['REQUEST_URI'] );
		$this->assertSame( '/about/', $_SERVER['PATH_INFO'] );
		$this->assertSame( 'es', $language->get_current() );
	}

	public function test_boot_leaves_other_requests_alone() {
		$_SERVER['REQUEST_URI'] = '/en/about/'; // the default language is never prefixed.
		$language               = $this->language();
		R::boot( $language );
		$this->assertSame( '/en/about/', $_SERVER['REQUEST_URI'] );
		$this->assertSame( 'en', $language->get_current() );
	}

	public function test_stub_google_translates_and_records_requests() {
		$this->stub_google( 'strtoupper' );
		$this->use_real_tables();
		$bought = ( new Anchor_Translate_Phrase_Buyer( 'en' ) )->translate( [ Anchor_Translate_Segment::encode( 'hello', [] ) ], 'es', false );

		$this->assertSame( [ 'HELLO' ], $bought['found'] );
		$this->assertCount( 1, $this->google_calls() );
		$this->assertSame( [ 'hello' ], $this->google_calls()[0]['q'] );
	}

	public function misplaced(): array {
		return [
			[ '/es/wp-login.php?a=b', '/', '/wp-login.php?a=b' ],
			[ '/es/wp-json/wp/v2/posts', '/', '/wp-json/wp/v2/posts' ],
			[ '/es/wp-admin/', '/', '/wp-admin/' ],
			[ '/es/xmlrpc.php', '/', '/xmlrpc.php' ],
			[ '/es/about/photo.JPG?x=1', '/', '/about/photo.JPG?x=1' ],
			[ '/es//evil.example/x.pdf', '/', '/evil.example/x.pdf' ],
			[ '/site/es/docs/form.docx', '/site/', '/site/docs/form.docx' ],
			[ '/es/style.css', '/', '/style.css' ],
			[ '/es/about/', '/', null ],
			[ '/es/wp-tips/', '/', null ],
			[ '/es/page.html', '/', null ],
			[ '/es/old.htm', '/', null ],
			[ '/es/old.php', '/', null ],
			[ '/es/about/?file=a.pdf', '/', null ],
			[ '/about/photo.jpg', '/', null ],
			[ '/fr/photo.jpg', '/', null ],
		];
	}

	/** @dataProvider misplaced */
	public function test_endpoints_and_files_lose_the_prefix( string $uri, string $home, ?string $expected ) {
		$this->assertSame( $expected, Anchor_Translate_Request::misplaced( $uri, $home, [ 'es' ] ) );
	}

	public function test_restore_puts_back_what_arrived() {
		$_SERVER['REQUEST_URI'] = '/es/about/?a=1';
		$_SERVER['PATH_INFO']   = '/es/about/';
		$this->assertTrue( Anchor_Translate_Request::boot( new Anchor_Translate_Language( [ 'default_language' => 'en', 'languages' => "en:English\nes:Español" ] ) ) );
		$this->assertSame( [ '/about/?a=1', '/about/' ], [ $_SERVER['REQUEST_URI'], $_SERVER['PATH_INFO'] ] );
		Anchor_Translate_Request::restore();
		$this->assertSame( [ '/es/about/?a=1', '/es/about/' ], [ $_SERVER['REQUEST_URI'], $_SERVER['PATH_INFO'] ] );
	}
}
