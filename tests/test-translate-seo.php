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

	/**
	 * Open a URL, with or without a language prefix, as the module would, and return what wp_head printed.
	 *
	 * @param array $with options: settings; headers: response headers sent; before: runs once the module is
	 *                    hooked, before wp_head; translator: another translation plugin is active.
	 */
	private function head( string $uri, array $with = [] ): string {
		$language               = $this->language( $with['options'] ?? [] );
		$_SERVER['REQUEST_URI'] = $uri;
		Anchor_Translate_Request::boot( $language );
		$this->visiting = $language;
		$this->go_to( $_SERVER['REQUEST_URI'] );
		remove_all_actions( 'wp_head', PHP_INT_MAX );
		$seo = new class( $language ) extends Anchor_Translate_Seo {
			public $sent    = [];
			public $foreign = false;
			protected function headers(): array {
				return $this->sent;
			}
			protected function another_translator(): bool {
				return $this->foreign;
			}
		};
		$seo->sent    = $with['headers'] ?? [];
		$seo->foreign = $with['translator'] ?? false;
		$seo->hook();
		if ( isset( $with['before'] ) ) {
			$with['before']();
		}
		ob_start();
		do_action( 'wp_head' );
		return ob_get_clean();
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
		$set = self::hreflang( $this->head( '/about/', [ 'options' => [ 'languages' => "en:English\npt-br:Português\nZH-tw:中文" ] ] ) );
		$this->assertSame( [ 'en', 'pt-BR', 'zh-TW', 'x-default' ], array_keys( $set ) );
		$this->assertSame( 'http://example.org/pt-br/about/', $set['pt-BR'] );
		$this->assertSame( 'http://example.org/ZH-tw/about/', $set['zh-TW'] );
	}

	public function test_permalinks_without_a_slash_and_plain_permalinks() {
		$id = $this->page();
		$this->set_permalink_structure( '/%postname%' );
		$this->assertSame( self::set( '/about' ), self::hreflang( $this->head( '/about' ) ) );

		$this->set_permalink_structure( '' );
		create_initial_taxonomies();
		$news = self::factory()->category->create( [ 'slug' => 'news' ] );
		$post = self::factory()->post->create( [ 'post_category' => [ $news ] ] );
		foreach ( [ "/?page_id=$id", "/?p=$post" ] as $uri ) {
			$this->assertSame( self::set( $uri ), self::hreflang( $this->head( "$uri&utm_source=a" ) ), $uri );
			$this->head( "/es$uri" );
			$this->assertFalse( $this->response()->cache_only(), "$uri can be bought, so it may be advertised." );
		}
		// Content named by any other query arg is never bought, so never advertised.
		$this->assertSame( [], self::hreflang( $this->head( "/?cat=$news" ) ) );
		$this->head( "/es/?cat=$news" );
		$this->assertTrue( $this->response()->cache_only() );
		$this->head( '/es/?p=jane' );
		$this->assertTrue( $this->response()->cache_only(), 'Not a number.' );
	}

	private function response(): Anchor_Translate_Response {
		return new Anchor_Translate_Response( $this->visiting, self::OPTIONS );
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
		$this->assertSame( [], self::hreflang( $this->head( '/about/', [ 'options' => [ 'languages' => 'en:English' ] ] ) ), 'One language.' );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		$this->assertSame( [], self::hreflang( $this->head( '/about/' ) ), 'noindex by core' );
	}

	/**
	 * Visit /about/ while a plugin passes $value through its filter during wp_head.
	 *
	 * @return bool Whether hreflang was printed.
	 */
	private function printed_with( string $filter, $value ): bool {
		$seen = null;
		$run  = static function () use ( $filter, $value, &$seen ) {
			$seen = apply_filters( $filter, $value, null );
		};
		add_action( 'wp_head', $run, 1 );
		$set = self::hreflang( $this->head( '/about/' ) );
		remove_action( 'wp_head', $run, 1 );
		$this->assertSame( $value, $seen, "$filter is only looked at." );
		if ( $set ) {
			$this->assertSame( self::set( '/about/' ), $set );
		}
		return (bool) $set;
	}

	private static function tsf( array $attributes ): array {
		return [ 'x' => [ 'attributes' => $attributes ] ];
	}

	public function test_noindex_as_each_seo_plugin_computes_it() {
		$this->page();
		$cases = [
			[ 'wpseo_robots', 'noindex, follow', false ],
			[ 'wpseo_robots', false, false ],
			[ 'wpseo_robots', 'index, follow, max-image-preview:large', true ],
			[ 'wpseo_robots_array', [ 'index' => 'noindex' ], false ],
			[ 'rank_math/frontend/robots', [ 'noindex' => 'noindex', 'follow' => 'follow' ], false ],
			[ 'rank_math/frontend/robots', [ 'index' => 'index' ], true ],
			[ 'aioseo_robots_meta', [ 'noindex' => 'noindex' ], false ],
			[ 'aioseo_robots_meta', [ 'noindex' => '', 'max-image-preview' => 'max-image-preview:none' ], true ],
			[ 'seopress_titles_robots', '<meta name="robots" content="follow, noindex">', false ],
			[ 'seopress_titles_robots', '<meta name="robots" content="index, follow">', true ],
			[ 'the_seo_framework_meta_render_data', self::tsf( [ 'name' => 'robots', 'content' => 'noindex,follow' ] ), false ],
			[ 'the_seo_framework_meta_render_data', self::tsf( [ 'name' => 'robots', 'content' => 'max-snippet:-1' ] ), true ],
		];
		foreach ( $cases as [ $filter, $value, $printed ] ) {
			$this->assertSame( $printed, $this->printed_with( $filter, $value ), $filter . wp_json_encode( $value ) );
		}
		// Yoast answers for other posts too (related posts, sitemaps): only the head of this page counts.
		$other = static function () {
			apply_filters( 'wpseo_robots', 'noindex', null );
			apply_filters( 'wpseo_canonical', home_url( '/other/' ), null );
		};
		$this->assertSame( self::set( '/about/' ), self::hreflang( $this->head( '/about/', [ 'before' => $other ] ) ) );
	}

	public function test_a_page_canonicalised_elsewhere_gets_none() {
		$this->page();
		foreach ( [ 'http://example.org/other/' => false, 'https://elsewhere.test/about/' => false, 'http://example.org/about/?v=2' => false, '/about/' => true ] as $url => $printed ) {
			foreach ( [ 'wpseo_canonical', 'rank_math/frontend/canonical', 'aioseo_canonical_url' ] as $filter ) {
				$this->assertSame( $printed, $this->printed_with( $filter, $url ), "$filter $url" );
			}
			$this->assertSame( $printed, $this->printed_with( 'seopress_titles_canonical', '<link rel="canonical" href="' . $url . '">' ), "SEOPress $url" );
			$this->assertSame( $printed, $this->printed_with( 'the_seo_framework_meta_render_data', self::tsf( [ 'rel' => 'canonical', 'href' => $url ] ) ), "TSF $url" );
		}
		add_filter( 'get_canonical_url', static function () {
			return home_url( '/other/' );
		} );
		$this->assertSame( [], self::hreflang( $this->head( '/about/' ) ), 'core filter' );
	}

	public function test_an_x_robots_tag_header() {
		$this->page();
		$cases = [
			'noindex'                                 => false,
			'follow, NONE'                            => false,
			'googlebot: noindex'                      => false,
			'max-image-preview:none'                  => true,
			'max-snippet:-1, max-image-preview:large' => true,
			'otherbot: noindex, nofollow'             => true,
			'max-image-preview:none, noindex'         => false,
		];
		foreach ( $cases as $value => $printed ) {
			$set = self::hreflang( $this->head( '/about/', [ 'headers' => [ "X-Robots-Tag: $value" ] ] ) );
			$this->assertSame( $printed ? self::set( '/about/' ) : [], $set, $value );
		}
	}

	public function test_another_translation_plugin_keeps_its_own_hreflang() {
		$this->page();
		$this->assertSame( [], self::hreflang( $this->head( '/about/', [ 'translator' => true ] ) ) );
	}

	public function test_a_code_google_does_not_know_is_not_advertised() {
		$this->page();
		$this->assertSame( [ 'en', 'es', 'x-default' ], array_keys( self::hreflang( $this->head( '/about/', [ 'options' => [ 'languages' => "en:English\nmx:Español\nes:Español" ] ] ) ) ) );
		$this->assertSame( [], self::hreflang( $this->head( '/about/', [ 'options' => [ 'languages' => "en:English\nmx:Español" ] ] ) ) );
	}

	public function test_the_consent_banner_does_not_cost_a_page_its_hreflang() {
		$this->page();
		$banner = static function () {
			apply_filters( 'anchor_compliance_defer_donotcachepage', false, Anchor_Compliance_Banner::NO_STORE );
		};
		$sent = [ 'Cache-Control: ' . Anchor_Compliance_Banner::NO_STORE ];
		$this->assertSame( self::set( '/about/' ), self::hreflang( $this->head( '/about/', [ 'before' => $banner, 'headers' => $sent ] ) ) );
		$sent[] = 'Cache-Control: no-store, max-age=0';
		$this->assertSame( [], self::hreflang( $this->head( '/about/', [ 'before' => $banner, 'headers' => $sent ] ) ), "The page's own." );
	}

	/** A page that is never bought is never advertised, whoever looks at it. */
	public function test_pages_that_cannot_be_bought_get_none() {
		$this->page();
		$private = [
			'headers' => [ 'headers' => [ 'Cache-Control: private, max-age=0' ] ],
			'no-store' => [ 'headers' => [ 'Cache-Control: no-store, max-age=0' ] ],
			'nocache' => [ 'before' => 'wp_get_nocache_headers' ],
			'filter'  => [ 'before' => static function () {
				add_filter( 'anchor_translate_is_personal', '__return_true' );
			} ],
		];
		foreach ( $private as $why => $with ) {
			$this->assertSame( [], self::hreflang( $this->head( '/about/', $with ) ), $why );
			$this->assertSame( [], self::hreflang( $this->head( '/es/about/', $with ) ), "$why /es/" );
			remove_all_filters( 'anchor_translate_is_personal' );
		}
		$_COOKIE = [ 'comment_author_x' => 'Jane' ];
		$this->assertSame( self::set( '/about/' ), self::hreflang( $this->head( '/about/' ) ), "This visitor's cookies say nothing about the page." );

		// Core sends no-cache headers to staff; a plugin's own call still counts.
		$_COOKIE = [];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$core = [ 'headers' => [ 'Cache-Control: ' . wp_get_nocache_headers()['Cache-Control'] ] ];
		$this->assertSame( self::set( '/about/' ), self::hreflang( $this->head( '/about/', $core ) ), 'staff' );
		$this->assertSame( [], self::hreflang( $this->head( '/about/', $private['nocache'] ) ), 'staff, plugin' );
	}

	/** PHP closes buffers by position, so one of ours in wp_head would break other plugins' buffers. */
	public function test_a_page_with_the_module_on_is_the_page_without_it_plus_the_hreflang_lines() {
		$this->page();
		$this->go_to( '/about/' );
		$_SERVER['REQUEST_URI'] = '/about/';

		$callback = static function ( $html ) {
			return str_replace( '{{name}}', 'filled in', $html );
		};
		$plugins  = [
			'closes its buffer early and opens another' => [
				5  => static function () use ( $callback ) {
					ob_end_flush();
					ob_start( $callback );
					echo '<meta name="a" content="{{name}}">';
				},
				'footer' => static function () {
					echo '<p>{{name}}</p>';
					ob_end_flush();
				},
			],
			'reads the whole head' => [
				9999 => static function () {
					echo strtoupper( (string) ob_get_clean() );
				},
			],
		];
		foreach ( $plugins as $name => $hooks ) {
			$this->assertSame( self::render( $hooks, false ), self::without_block( self::render( $hooks, true, $this->language() ) ), $name );
			$this->assertStringContainsString( 'hreflang="es"', self::render( $hooks, true, $this->language() ), $name );
		}
	}

	private static function render( array $hooks, bool $on, $language = null ): string {
		remove_all_actions( 'wp_head' );
		remove_all_actions( 'wp_footer' );
		foreach ( $hooks as $at => $hook ) {
			'footer' === $at ? add_action( 'wp_footer', $hook ) : add_action( 'wp_head', $hook, $at );
		}
		if ( $on ) {
			( new Anchor_Translate_Seo( $language ) )->hook();
		}
		ob_start(); // The test's own.
		ob_start(); // The plugin's, open since before wp_head.
		echo "<!DOCTYPE html>\n<head>\n";
		do_action( 'wp_head' );
		echo "</head><body>\n";
		do_action( 'wp_footer' );
		echo '</body>';
		return ob_get_clean(); // Each plugin has closed exactly one buffer.
	}

	private static function without_block( string $html ): string {
		$block = '#' . preg_quote( Anchor_Translate_Seo::OPEN, '#' ) . '.*?' . preg_quote( Anchor_Translate_Seo::CLOSE, '#' ) . '#si';
		return preg_replace( $block, '', $html );
	}

	public function test_cart_checkout_and_account_get_none() {
		$this->page();
		foreach ( [ 'woocommerce_is_cart', 'woocommerce_is_checkout', 'woocommerce_is_account_page' ] as $filter ) {
			if ( ! function_exists( 'is_cart' ) ) {
				$this->markTestSkipped( 'WooCommerce is not available.' );
			}
			add_filter( $filter, '__return_true' );
			$this->assertSame( [], self::hreflang( $this->head( '/about/' ) ), $filter );
			remove_filter( $filter, '__return_true' );
		}
	}

	public function test_a_custom_post_type_and_its_archive() {
		register_post_type( 'at_book', [ 'public' => true, 'has_archive' => true, 'rewrite' => [ 'slug' => 'books' ] ] );
		flush_rewrite_rules( false );
		self::factory()->post->create( [ 'post_type' => 'at_book', 'post_name' => 'dune' ] );
		foreach ( [ '/books/dune/', '/books/' ] as $path ) {
			$this->assertSame( self::set( $path ), self::hreflang( $this->head( $path ) ), $path );
		}
		unregister_post_type( 'at_book' );
	}

	public function test_a_subfolder_install() {
		update_option( 'home', 'http://example.org/sub' );
		$this->page();
		$expected = [ 'en' => 'http://example.org/sub/about/', 'es' => 'http://example.org/sub/es/about/', 'x-default' => 'http://example.org/sub/about/' ];
		$this->assertSame( $expected, self::hreflang( $this->head( '/sub/about/' ) ) );
		$this->assertSame( $expected, self::hreflang( $this->head( '/sub/es/about/' ) ) );
		$out = $this->localize( '<link rel="canonical" href="http://example.org/sub/about/">', '/sub/about/' );
		$this->assertSame( '<link rel="canonical" href="http://example.org/sub/es/about/">', $out );
	}

	public function test_three_languages_print_the_same_set() {
		$this->page();
		$with = [ 'options' => [ 'languages' => "en:English\nes:Español\nfr:Français" ] ];
		$set  = [ 'en' => 'http://example.org/about/', 'es' => 'http://example.org/es/about/', 'fr' => 'http://example.org/fr/about/', 'x-default' => 'http://example.org/about/' ];
		foreach ( [ '/about/', '/es/about/', '/fr/about/' ] as $uri ) {
			$this->assertSame( $set, self::hreflang( $this->head( $uri, $with ) ), $uri );
		}
	}

	/** On /es/ the finished page shows what no filter did: our block goes, the page's own tags stay. */
	public function test_the_finished_translated_page_can_withdraw_our_block() {
		$this->page();
		$ours  = $this->head( '/es/about/' );
		$other = '<link rel="alternate" hreflang="de" href="http://example.org/de/">';
		$self  = '<link rel="canonical" href="http://example.org/about/">';
		$this->assertSame( self::set( '/about/' ), self::hreflang( $this->localize( "<head>$self$ours</head>" ) ) );
		foreach ( [ '<meta name="robots" content="noindex">', '<link rel="canonical" href="http://example.org/other/">' ] as $tag ) {
			$this->assertSame( [], self::hreflang( $this->localize( "<head>$tag$ours</head>" ) ), $tag );
		}
		$this->assertSame( [ 'de' => 'http://example.org/de/' ], self::hreflang( $this->localize( "<head>$self$other$ours</head>" ) ) );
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
		foreach ( [ 'es' => 'es_ES', 'es-mx' => 'es_MX', 'pt-BR' => 'pt_BR', 'pt' => 'pt_BR', 'zh-Hant' => 'zh_TW', 'zh-Hans' => 'zh_CN', 'fr' => 'fr_FR', 'ca' => 'ca_ES', 'et' => 'et_EE', 'sq' => 'sq_AL', 'xx' => '' ] as $code => $locale ) {
			$this->assertSame( $locale, Anchor_Translate_Seo::og_locale( $code ), $code );
		}
		$unknown = '<meta property="og:locale" content="en_US"><meta property="og:locale:alternate" content="fr_FR">';
		$this->assertSame( $unknown, ( new Anchor_Translate_Seo( $this->language( [ 'languages' => "en:English\nxx:X" ] ) ) )->localize_head( $unknown, 'xx' ) );
		add_filter( 'anchor_translate_og_locale', static function ( $locale, $code ) {
			return 'es' === $code ? 'es_US' : $locale;
		}, 10, 2 );
		$this->assertSame( 'es_US', Anchor_Translate_Seo::og_locale( 'es' ) );
	}

	/** The whole response: the translated page is re-pointed, the English fallback is not. */
	public function test_only_translated_output_is_re_pointed() {
		$this->page();
		$ours     = $this->head( '/es/about/' );
		$response = $this->response();
		$html     = '<!DOCTYPE html><html lang="en-US"><head><link rel="canonical" href="http://example.org/about/">' . $ours . '</head><body><p>Hello there</p></body></html>';
		$spanish  = '<link rel="canonical" href="http://example.org/es/about/"';

		$out = $response->decide( 200, 'text/html', $html )['html'];
		$this->assertStringContainsString( $spanish, $out );
		$this->assertStringContainsString( '<html lang="es">', $out );
		$this->assertSame( $html, $response->decide( 200, 'application/json', $html )['html'] );

		// A visitor nothing is bought for, with what is stored: Spanish enough.
		$_COOKIE = [ 'comment_author_x' => 'Jane' ];
		$this->assertStringContainsString( $spanish, $this->response()->decide( 200, 'text/html', $html )['html'] );

		// With nothing stored it is the English page under another address, and must say so.
		Anchor_Translate_Phrase_Store::clear();
		$unstored = str_replace( 'Hello there', 'Something never bought', $html );
		$_COOKIE  = [ 'comment_author_x' => 'Jane' ];
		$cached   = $this->response()->decide( 200, 'text/html', $unstored );
		$_COOKIE  = [];
		add_filter( 'anchor_translate_daily_character_limit', '__return_zero' );
		$blocked = $this->response()->decide( 200, 'text/html', $unstored );

		$this->assertSame( [ 'send', 'redirect' ], [ $cached['action'], $blocked['action'] ] );
		$this->assertTrue( $cached['uncached'] );
		foreach ( [ $cached['html'], $blocked['html'] ] as $english ) {
			$this->assertStringContainsString( '<html lang="en-US">', $english );
			$this->assertStringContainsString( '<link rel="canonical" href="http://example.org/about/">', $english );
			$this->assertSame( [], self::hreflang( $english ) );
		}
	}
}
