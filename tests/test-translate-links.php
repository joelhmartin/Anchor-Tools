<?php
/**
 * Translate: links under a language prefix.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Links extends Anchor_Translate_TestCase {

	private function language(): Anchor_Translate_Language {
		return new Anchor_Translate_Language( [ 'default_language' => 'en', 'languages' => "en:English\nes:Español\nfr:French" ] );
	}

	private function localize( string $url, string $base = '/services/' ): string {
		return $this->language()->localize_url( $url, 'es', $base );
	}

	public function localised(): array {
		return [
			'rooted'              => [ '/about/', '/es/about/' ],
			'absolute'            => [ 'http://example.org/about/', '/es/about/' ],
			'other scheme, host case' => [ 'HTTPS://Example.ORG/about/', '/es/about/' ],
			'protocol relative'   => [ '//example.org/about/', '/es/about/' ],
			'home'                => [ 'http://example.org', '/es/' ],
			'root'                => [ '/', '/es/' ],
			'query only'          => [ '?page=2', '/es/services/?page=2' ],
			'relative'            => [ 'team/', '/es/services/team/' ],
			'dot relative'        => [ '../about/', '/es/about/' ],
			'already prefixed'    => [ '/es/about/', '/es/about/' ],
			'other language'      => [ '/fr/about/', '/es/about/' ],
			'fragment kept'       => [ '/about/#team', '/es/about/#team' ],
			'query bytes kept'    => [ '/a/?q=a%20b+c&x[]=1&y#f?g', '/es/a/?q=a%20b+c&x[]=1&y#f?g' ],
			'tracking removed'    => [ '/a/?utm_source=x&id=a%2Fb&gclid=1#f', '/es/a/?id=a%2Fb#f' ],
			'only tracking'       => [ '/a/?fbclid=1', '/es/a/' ],
			'surrounding space'   => [ " /about/\n", '/es/about/' ],
			'slug with a dot'     => [ '/release-2.0/', '/es/release-2.0/' ],
		];
	}

	/** @dataProvider localised */
	public function test_localised( string $url, string $expected ) {
		$this->assertSame( $expected, $this->localize( $url ) );
	}

	public function untouched(): array {
		$urls = [
			'sms:+15551234567', 'skype:someone?call', 'whatsapp://send?text=hi', 'data:text/plain,hi', 'tel:+1555', 'mailto:a@example.org',
			'javascript:void(0)', "java\tscript:alert(1)", '#x', '', 'https://other.example.net/about/', '//other.example.net/about/',
			'http://example.org:8080/about/', '/wp-login.php', '/wp-comments-post.php', '/wp-json/', '/wp-json/wp/v2/posts', '/wp-admin/',
			'http://example.org/wp-content/uploads/a', '/files/brochure.pdf', 'image.JPG', '/sitemap.xml?x=1', '{{ item.url }}', '/q?t={term}',
			'\\\\other.example.net\\x', 'http://user@example.org/about/', 'http:about',
		];
		return array_map( static function ( $url ) {
			return [ $url ];
		}, $urls );
	}

	/** @dataProvider untouched */
	public function test_untouched( string $url ) {
		$this->assertSame( $url, $this->localize( $url ) );
	}

	public function test_subdirectory_install() {
		add_filter( 'home_url', static function ( $url, $path ) {
			return 'http://example.org/site' . ( $path ? '/' . ltrim( $path, '/' ) : '' );
		}, 10, 2 );
		$base = '/site/services/';
		$this->assertSame( '/site/es/about/', $this->localize( '/site/about/', $base ) );
		$this->assertSame( '/site/es/about/', $this->localize( 'http://example.org/site/about/', $base ) );
		$this->assertSame( '/site/es/', $this->localize( '/site', $base ) );
		$this->assertSame( '/site/es/services/team/', $this->localize( 'team/', $base ) );
		$this->assertSame( '/about/', $this->localize( '/about/', $base ), 'Outside WordPress.' );
		$this->assertSame( '/siteX/about/', $this->localize( '/siteX/about/', $base ) );
		$this->assertSame( '/site/wp-login.php', $this->localize( '/site/wp-login.php', $base ) );
	}

	public function test_trailing_slash_follows_the_permalink_structure() {
		$this->set_permalink_structure( '/%postname%/' );
		$this->assertSame( '/es/about/', $this->localize( '/about' ) );
		$this->assertSame( '/es/services/?page=2', $this->localize( '?page=2' ) );
		$this->assertSame( '/es/services?page=2', $this->localize( '?page=2', '/services' ) );
		$this->set_permalink_structure( '/%postname%' );
		$this->assertSame( '/es/about', $this->localize( '/about/' ) );
		$this->assertSame( '/es/', $this->localize( '/' ) );
		$this->set_permalink_structure( '' );
		$this->assertSame( '/es/about', $this->localize( '/about' ) );
		$this->assertSame( '/es/about/', $this->localize( '/about/' ) );
	}

	public function test_html_permalinks() {
		$this->set_permalink_structure( '/%postname%.html' );
		$this->assertSame( '/es/about.html', $this->localize( '/about.html' ) );
		$this->assertSame( '/es/about.htm', $this->localize( '/about.htm' ) );
		$this->assertSame( '/a.pdf', $this->localize( '/a.pdf' ) );
		$this->set_permalink_structure( '' );
		$this->assertSame( '/about.html', $this->localize( '/about.html' ) );
	}

	public function test_without_a_base_the_result_is_absolute_as_before() {
		$language = $this->language();
		$this->assertSame( 'http://example.org/es/about/', $language->localize_url( 'http://example.org/about/', 'es' ) );
		$this->assertSame( 'http://example.org/about/', $language->localize_url( 'http://example.org/es/about/', 'en' ) );
		$this->assertSame( 'http://example.org/es/', $language->localize_url( 'http://example.org/', 'es' ) );
		$this->assertSame( 'http://example.org/es/?s=a', $language->localize_url( 'http://example.org/?s=a&utm_id=1', 'es' ) );
		$this->assertSame( 'sms:1', $language->localize_url( 'sms:1', 'es' ) );
		$this->assertSame( '/about/', $language->localize_url( '/about/', 'zz' ) );
	}

	private function page( string $html ): string {
		$this->use_real_tables();
		$this->stub_google( static function ( $text ) {
			return $text;
		} );
		$language = $this->language();
		return ( new Anchor_Translate_Page_Translator( $language, new Anchor_Translate_Phrase_Buyer( 'en' ), [ 'exclude_selectors' => '.mine' ] ) )->translate_fragment( $html, 'es', true );
	}

	public function test_links_in_a_page() {
		$_SERVER['REQUEST_URI'] = '/services/?x=1';
		$html = '<a href="/about/">a</a><area href="team/"><form action="?page=2"></form><form action=""></form><form></form>'
			. '<a class="btn anchor-translate-link" href="/about/">b</a><a class="notranslate" href="/about/">c</a>'
			. '<div class="mine"><a href="/about/" title="t">d</a></div><svg><a href="/about/">e</a></svg><a href="sms:+1">f</a>'
			. '<link rel="canonical" href="/about/"><p>Read <a href="/about/">this</a> and <a href="/a?b=1&amp;c=2">that</a>.</p>';
		$this->assertSame( // WordPress 6.5 writes the ampersand as &amp;, later versions as &#038;.
			'<a href="/es/about/">a</a><area href="/es/services/team/"><form action="/es/services/?page=2"></form><form action=""></form><form></form>'
			. '<a class="btn anchor-translate-link" href="/about/">b</a><a class="notranslate" href="/es/about/">c</a>'
			. '<div class="mine"><a href="/es/about/" title="t">d</a></div><svg><a href="/es/about/">e</a></svg><a href="sms:+1">f</a>'
			. '<link rel="canonical" href="/about/"><p>Read <a href="/es/about/">this</a> and <a href="/es/a?b=1&#038;c=2">that</a>.</p>',
			str_replace( 'b=1&amp;c', 'b=1&#038;c', $this->page( $html ) )
		);
	}

	public function test_a_url_wordpress_would_mangle_is_left_alone() {
		$_SERVER['REQUEST_URI'] = '/services/';
		$html = '<a href="/a/?q=^x" title="t">a</a>';
		$out  = $this->page( $html );
		$this->assertTrue( $html === $out || false !== strpos( $out, 'href="/es/a?q=^x"' ) || false !== strpos( $out, 'href="/es/a/?q=^x"' ), $out );
		// WordPress 6.5 keeps the space as typed; later versions encode it.
		$this->assertSame( '<a href="/es/a?s=x%20y">a</a>', str_replace( 'x y', 'x%20y', $this->page( '<a href="/a?s=x y">a</a>' ) ) );
	}

	public function array_parameters(): array {
		return [
			'link'     => [ '<a href="/shop/?f[]=red&amp;f[]=blue">a</a>', '#<a href="/es/shop/\?f(\[\]|%5B%5D)=red(&\#038;|&amp;)f(\[\]|%5B%5D)=blue">a</a>#' ],
			'form'     => [ '<form action="/search?cat[]=1"></form>', '#<form action="/es/search\?cat(\[\]|%5B%5D)=1"></form>#' ],
			'fragment' => [ '<a href="/a/#x[1]">a</a>', '#<a href="/es/a/\#x(\[|%5B)1(\]|%5D)">a</a>#' ],
			'braces'   => [ '<a href="/a/?q=x|y!z*">a</a>', '#<a href="/es/a/\?q=x(\||%7C)y!z\*">a</a>#' ],
		];
	}

	/** @dataProvider array_parameters */
	public function test_urls_wordpress_merely_encodes_are_localised( string $html, string $pattern ) {
		$_SERVER['REQUEST_URI'] = '/services/';
		$this->assertMatchesRegularExpression( $pattern, $this->page( $html ) );
	}

	public function test_a_foreign_base_keeps_same_host_links_on_this_site() {
		$_SERVER['REQUEST_URI'] = '/services/';
		$this->assertSame(
			'<base href="https://cdn.example.net/"><a href="http://example.org/es/about/">a</a><a href="http://example.org/es/b/">b</a><a href="/about/">c</a><a href="?x=1">d</a>',
			$this->page( '<base href="https://cdn.example.net/"><a href="http://example.org/about/">a</a><a href="//example.org/b/">b</a><a href="/about/">c</a><a href="?x=1">d</a>' )
		);
	}

	public function test_an_encoded_first_character_is_a_path_not_a_placeholder() {
		$this->assertSame( '/es/services/%C3%A9tude/', $this->localize( '%C3%A9tude/' ) );
		$this->assertSame( '%%permalink%%', $this->localize( '%%permalink%%' ) );
		foreach ( [ '%url%', '%date%', '%category%/x/', '%FACEBOOK_URL%' ] as $placeholder ) {
			$this->assertSame( $placeholder, $this->localize( $placeholder ) );
		}
	}

	public function test_the_default_language_code_is_an_ordinary_slug() {
		$this->assertSame( '/es/en/about/', $this->localize( '/en/about/' ) );
		$this->assertSame( 'http://example.org/en/', $this->language()->localize_url( 'http://example.org/en/', 'en' ) );
	}

	public function test_a_base_element_decides_what_relative_links_mean() {
		$_SERVER['REQUEST_URI'] = '/services/';
		$this->assertSame(
			'<base href="http://example.org/docs/"><a href="/es/docs/a/">a</a>',
			$this->page( '<base href="http://example.org/docs/"><a href="a/">a</a>' )
		);
		$this->assertSame(
			'<base href="https://cdn.example.net/"><a href="a/">a</a>',
			$this->page( '<base href="https://cdn.example.net/"><a href="a/">a</a>' )
		);
	}
}
