<?php
/**
 * Translate: canonical, hreflang and the other head tags that decide what Google indexes.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Seo extends Anchor_Translate_TestCase {

	const OPTIONS = [
		'enabled'           => true,
		'default_language'  => 'en',
		'languages'         => "en:English\nes:Español",
		'exclude_selectors' => '',
		'preserve_phrases'  => '',
	];

	/** @var Anchor_Translate_Language The one the last visit booted. */
	private $visiting;

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies(); // Their pretty addresses follow the structure.
		$_COOKIE                   = [];
		$_POST                     = [];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->stub_google( 'strval' );
	}

	private function language( array $options = [] ): Anchor_Translate_Language {
		return new Anchor_Translate_Language( $options + self::OPTIONS );
	}

	private function page( array $args = [] ): int {
		return self::factory()->post->create( $args + [ 'post_type' => 'page', 'post_title' => 'About', 'post_name' => 'about' ] );
	}

	/** Open a URL, with or without a language prefix, as the module would, and return what wp_head printed. */
	private function head( string $uri, array $options = [] ): string {
		$language               = $this->language( $options );
		$_SERVER['REQUEST_URI'] = $uri;
		Anchor_Translate_Request::boot( $language );
		$this->visiting = $language;
		$this->go_to( $_SERVER['REQUEST_URI'] );
		remove_all_actions( 'wp_head', PHP_INT_MIN );
		remove_all_actions( 'wp_head', PHP_INT_MAX );
		( new Anchor_Translate_Seo( $language ) )->hook();
		$level = ob_get_level();
		ob_start();
		do_action( 'wp_head' );
		$head = ob_get_clean();
		$this->assertSame( $level, ob_get_level(), 'Buffers are left as they were.' );
		return $head;
	}

	/** @return array hreflang => href, in the order printed. */
	private static function hreflang( string $html ): array {
		preg_match_all( '#<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"#', $html, $m );
		return array_combine( $m[1], array_map( 'html_entity_decode', $m[2] ) );
	}

	private static function set( string $path ): array {
		return [ 'en' => "http://example.org$path", 'es' => "http://example.org/es$path", 'x-default' => "http://example.org$path" ];
	}

	private function localize( string $head, string $uri = '/about/', string $lang = 'es' ): string {
		$_SERVER['REQUEST_URI'] = $uri;
		return ( new Anchor_Translate_Seo( $this->language() ) )->localize_head( $head, $lang );
	}

	public function test_both_languages_print_the_same_set_and_tracking_args_never_appear() {
		$this->page();
		$this->assertSame( self::set( '/about/' ), self::hreflang( $this->head( '/about/?utm_source=a&foo=1' ) ) );
		$this->assertSame( self::set( '/about/' ), self::hreflang( $this->head( '/es/about/?gclid=1' ) ) );
	}

	public function test_codes_are_bcp47_while_urls_keep_the_configured_code() {
		$this->page();
		$set = self::hreflang( $this->head( '/about/', [ 'languages' => "en:English\npt-br:Português\nZH-hans:中文" ] ) );
		$this->assertSame( [ 'en', 'pt-BR', 'zh-Hans', 'x-default' ], array_keys( $set ) );
		$this->assertSame( 'http://example.org/pt-br/about/', $set['pt-BR'] );
		$this->assertSame( 'http://example.org/ZH-hans/about/', $set['zh-Hans'] );
	}

	public function test_permalinks_without_a_slash_and_plain_permalinks() {
		$id = $this->page();
		$this->set_permalink_structure( '/%postname%' );
		$this->assertSame( self::set( '/about' ), self::hreflang( $this->head( '/about' ) ) );
		$this->set_permalink_structure( '' );
		$this->assertSame( self::set( "/?page_id=$id" ), self::hreflang( $this->head( "/?page_id=$id&utm_source=a" ) ) );
	}

	public function test_home_posts_page_and_archives_pair_page_numbers() {
		update_option( 'posts_per_page', 1 );
		$news = self::factory()->category->create( [ 'slug' => 'news' ] );
		self::factory()->post->create_many( 2, [ 'post_category' => [ $news ], 'post_date' => '2024-03-05 10:00:00' ] );
		$this->assertSame( self::set( '/' ), self::hreflang( $this->head( '/' ) ) );
		foreach ( [ '/page/2/', '/category/news/', '/category/news/page/2/', '/2024/03/', '/2024/03/page/2/' ] as $path ) {
			$this->assertSame( self::set( $path ), self::hreflang( $this->head( $path ) ), $path );
			$this->assertSame( self::set( $path ), self::hreflang( $this->head( "/es$path" ) ), "/es$path" );
		}
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->page( [ 'post_name' => 'front' ] ) );
		update_option( 'page_for_posts', $this->page( [ 'post_name' => 'blog' ] ) );
		$this->assertSame( self::set( '/' ), self::hreflang( $this->head( '/es/' ) ) );
		$this->assertSame( self::set( '/blog/page/2/' ), self::hreflang( $this->head( '/blog/page/2/' ) ) );
	}

	public function test_none_where_there_is_nothing_to_index() {
		$this->page( [ 'post_name' => 'secret', 'post_password' => 'x' ] );
		$this->page();
		foreach ( [ '/no-such-page/', '/?s=about', '/feed/', '/about/?preview=true', '/about/embed/', '/secret/', '/es/secret/' ] as $uri ) {
			$this->assertSame( [], self::hreflang( $this->head( $uri ) ), $uri );
		}
		$this->assertSame( [], self::hreflang( $this->head( '/about/', [ 'languages' => 'en:English' ] ) ), 'One language.' );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		$this->assertSame( [], self::hreflang( $this->head( '/about/' ) ), 'noindex by core' );
	}

	/** SEO plugins print their own robots and canonical tags in wp_head; ours must obey them. */
	public function test_what_the_head_says_decides() {
		$this->page();
		$cases = [
			'<meta name="robots" content="follow, noindex"/>'                  => false,
			'<meta name="Robots" content="NONE">'                              => false,
			'<meta name="robots" content="index, follow">'                     => true,
			'<!-- <meta name="robots" content="noindex"> -->'                  => true,
			'<link rel="alternate" hreflang="de" href="http://example.org/de">' => false,
		];
		foreach ( $cases as $tag => $printed ) {
			$print = static function () use ( $tag ) {
				echo $tag;
			};
			add_action( 'wp_head', $print, 50 );
			$head = $this->head( '/about/' );
			$this->assertStringContainsString( $tag, $head );
			$this->assertSame( $printed ? self::set( '/about/' ) : [], array_diff_key( self::hreflang( $head ), [ 'de' => 0 ] ), $tag );
			remove_action( 'wp_head', $print, 50 );
		}
	}

	public function test_a_page_canonicalised_elsewhere_gets_none() {
		$this->page();
		remove_action( 'wp_head', 'rel_canonical' );
		foreach ( [ 'http://example.org/other/' => [], 'https://elsewhere.test/about/' => [], 'http://example.org/about/?v=2' => [], '/about/' => self::set( '/about/' ) ] as $canonical => $expected ) {
			$print = static function () use ( $canonical ) {
				echo '<link rel="canonical" href="' . esc_attr( $canonical ) . '" />';
			};
			add_action( 'wp_head', $print );
			$this->assertSame( $expected, self::hreflang( $this->head( '/about/' ) ), $canonical );
			remove_action( 'wp_head', $print );
		}
		add_filter( 'get_canonical_url', static function () {
			return home_url( '/other/' );
		} );
		$this->assertSame( [], self::hreflang( $this->head( '/about/' ) ), 'core filter, no tag printed' );
	}

	public function test_canonical_og_url_and_neighbours_are_localised() {
		$head = '<head><link rel="canonical" href="http://example.org/other/?utm_source=a" />'
			. "<meta property='og:url' content='http://example.org/about/' />"
			. '<link rel="prev" href="/about/"><link rel="next" href="//example.org/about/2/"></head>';
		$out  = $this->localize( $head );
		$this->assertStringContainsString( 'rel="canonical" href="http://example.org/es/other/"', $out );
		$this->assertStringContainsString( 'content="http://example.org/es/about/"', $out );
		$this->assertStringContainsString( 'rel="prev" href="http://example.org/es/about/"', $out );
		$this->assertStringContainsString( 'rel="next" href="http://example.org/es/about/2/"', $out );
		$this->assertSame( 1, substr_count( $out, 'canonical' ) );
		$this->assertStringContainsString( 'href="http://example.org/es/about/"', $this->localize( '<link rel="canonical" href="about/">', '/' ) );
	}

	public function test_nothing_else_changes() {
		$head = "<!DOCTYPE html><html><head>\n<!-- <link rel='canonical' href='http://example.org/about/'> -->"
			. '<script>var a = \'<link rel="canonical" href="http://example.org/about/">\';</script>'
			. '<template><link rel="canonical" href="http://example.org/about/"></template>'
			. '<link rel="canonical" href="https://elsewhere.test/about/"><meta property="og:url" content="https://elsewhere.test/">'
			. '<link rel="shortlink" href="http://example.org/?p=2"><link rel="EditURI" href="http://example.org/xmlrpc.php?rsd">'
			. '<link rel="alternate" type="application/rss+xml" href="http://example.org/feed/">'
			. '<link rel="alternate" type="application/json+oembed" href="http://example.org/wp-json/oembed/1.0/embed?url=x">'
			. '<link rel="alternate" hreflang="en" href="http://example.org/about/">'
			. '<script type="application/ld+json">{"url":"http://example.org/about/"}</script></head>'
			. '<body><link rel="canonical" href="http://example.org/about/"></body></html>';
		$this->assertSame( $head, $this->localize( $head ) );
		$this->assertSame( '<title>x</title>', $this->localize( '<title>x</title>' ), 'None is invented.' );
		$this->assertSame( '<link rel="canonical" href="/about/">', $this->localize( '<link rel="canonical" href="/about/">', '/about/', 'en' ) );
	}

	public function test_og_locale() {
		$out = $this->localize( '<meta property="og:locale:alternate" content="es_ES"><meta property="og:locale" content="en_US" /><meta property="og:locale:alternate" content="fr_FR">' );
		$this->assertSame( '<meta property="og:locale:alternate" content="en_US"><meta property="og:locale" content="es_ES" /><meta property="og:locale:alternate" content="fr_FR">', $out );
		foreach ( [ 'es' => 'es_ES', 'es-mx' => 'es_MX', 'pt-BR' => 'pt_BR', 'pt' => 'pt_BR', 'zh-Hant' => 'zh_TW', 'zh-Hans' => 'zh_CN', 'xx' => 'xx_XX' ] as $code => $locale ) {
			$this->assertSame( $locale, Anchor_Translate_Seo::og_locale( $code ), $code );
		}
		add_filter( 'anchor_translate_og_locale', static function ( $locale, $code ) {
			return 'es' === $code ? 'es_US' : $locale;
		}, 10, 2 );
		$this->assertSame( 'es_US', Anchor_Translate_Seo::og_locale( 'es' ) );
	}

	public function test_a_noindex_found_only_in_the_finished_page_removes_our_block_only() {
		$this->page();
		$head  = $this->head( '/es/about/' );
		$other = '<link rel="alternate" hreflang="de" href="http://example.org/de/">';
		$out   = $this->localize( '<head><meta name="robots" content="noindex">' . $head . $other . '</head>' );
		$this->assertSame( [ 'de' => 'http://example.org/de/' ], self::hreflang( $out ) );
	}

	/** The whole response: the translated page is re-pointed, the English fallback is not. */
	public function test_only_translated_output_is_re_pointed() {
		$this->page();
		$this->head( '/es/about/' );
		$response = new Anchor_Translate_Response( $this->visiting, self::OPTIONS );
		$html     = '<!DOCTYPE html><html><head><link rel="canonical" href="http://example.org/about/"></head><body><p>Hello there</p></body></html>';
		$spanish  = 'href="http://example.org/es/about/"';

		$this->assertStringContainsString( $spanish, $response->decide( 200, 'text/html', $html )['html'] );
		$this->assertSame( $html, $response->decide( 200, 'application/json', $html )['html'] );

		Anchor_Translate_Phrase_Store::clear();
		add_filter( 'anchor_translate_daily_character_limit', '__return_zero' );
		$blocked = $response->decide( 200, 'text/html', str_replace( 'Hello there', 'Something never bought', $html ) );
		$this->assertSame( 'redirect', $blocked['action'] );
		$this->assertStringNotContainsString( $spanish, $blocked['html'] );
	}
}
