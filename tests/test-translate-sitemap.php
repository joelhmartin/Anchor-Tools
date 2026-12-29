<?php
/**
 * Translate: the sitemap of translated addresses.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Sitemap extends Anchor_Translate_TestCase {

	const OPTIONS = [
		'enabled'           => true,
		'default_language'  => 'en',
		'languages'         => "en:English\nes:Español\npt-br:Português",
		'exclude_selectors' => '',
		'preserve_phrases'  => '',
	];

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
		$this->set_permalink_structure( '/%postname%/' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/';
		foreach ( [ 'wpseo_titles', 'rank-math-options-titles', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id' ] as $option ) {
			delete_option( $option );
		}
		update_option( 'blog_public', '1' );
	}

	private function sitemap( array $options = [], bool $foreign = false ): Anchor_Translate_Sitemap {
		$language = new Anchor_Translate_Language( $options + self::OPTIONS );
		$seo      = new class( $language ) extends Anchor_Translate_Seo {
			public $foreign = false;
			protected function another_translator(): bool {
				return $this->foreign;
			}
		};
		$seo->foreign = $foreign;
		return new class( $language, $seo ) extends Anchor_Translate_Sitemap {
			const URLS = 4;
		};
	}

	private function add( string $slug, array $args = [], array $meta = [] ): int {
		return self::factory()->post->create( $args + [ 'post_type' => 'page', 'post_name' => $slug, 'post_title' => $slug, 'meta_input' => $meta ] );
	}

	private static function xml( ?string $document ): SimpleXMLElement {
		self::assertIsString( $document );
		$xml = simplexml_load_string( $document );
		self::assertInstanceOf( SimpleXMLElement::class, $xml );
		return $xml;
	}

	/** @return string[] Every address listed, in all the parts the index names. */
	private static function listed( Anchor_Translate_Sitemap $sitemap ): array {
		$urls = [];
		$index = $sitemap->index();
		$parts = null === $index ? 0 : count( self::xml( $index )->sitemap );
		for ( $part = 1; $part <= $parts; $part++ ) {
			$document = $sitemap->part( $part );
			foreach ( null === $document ? [] : self::xml( $document )->url as $url ) {
				$urls[] = str_replace( 'http://example.org', '', (string) $url->loc );
			}
		}
		return $urls;
	}

	public function test_each_public_post_in_each_language_with_its_alternates() {
		$this->add( 'about', [ 'post_date' => '2024-03-05 10:00:00' ] );
		$this->add( 'news', [ 'post_type' => 'post' ] );
		$xml = self::xml( $this->sitemap()->part( 1 ) );
		$this->assertSame( [ '/es/about/', '/pt-br/about/', '/es/news/', '/pt-br/news/' ], self::listed( $this->sitemap() ) );

		$url        = $xml->url[1];
		$alternates = [];
		foreach ( $url->children( 'http://www.w3.org/1999/xhtml' ) as $link ) {
			$alternates[ (string) $link->attributes()['hreflang'] ] = (string) $link->attributes()['href'];
		}
		$this->assertSame( [
			'en'        => 'http://example.org/about/',
			'es'        => 'http://example.org/es/about/',
			'pt-BR'     => 'http://example.org/pt-br/about/',
			'x-default' => 'http://example.org/about/',
		], $alternates );
		$this->assertSame( '2024-03-05T10:00:00+00:00', (string) $url->lastmod );
		// The schema has a fixed order, with other namespaces last.
		$this->assertSame( [ 'loc', 'lastmod', 'link' ], array_values( array_unique( array_map( static function ( $node ) {
			return $node->localName;
		}, iterator_to_array( dom_import_simplexml( $url )->childNodes ) ) ) ) );
	}

	public function test_what_is_not_public_is_not_listed() {
		$parent = $this->add( 'parent' );
		$this->add( 'child', [ 'post_parent' => $parent ] );
		foreach ( [ 'draft', 'pending', 'private', 'trash' ] as $status ) {
			$this->add( $status, [ 'post_status' => $status ] );
		}
		$this->add( 'later', [ 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ] );
		$this->add( 'secret', [ 'post_password' => 'x' ] );
		self::factory()->post->create( [ 'post_type' => 'attachment', 'post_status' => 'inherit' ] );
		register_post_type( 'hidden_thing', [ 'public' => false ] );
		register_post_type( 'gated_thing', [ 'public' => true ] );
		$this->add( 'hidden', [ 'post_type' => 'hidden_thing' ] );
		$this->add( 'gated', [ 'post_type' => 'gated_thing' ] );
		add_filter( 'wp_sitemaps_post_types', static function ( $types ) {
			unset( $types['gated_thing'] ); // As Anchor Courses does with its lessons.
			return $types;
		} );
		$listed = self::listed( $this->sitemap( [ 'languages' => "en:English\nes:Español" ] ) );
		unregister_post_type( 'hidden_thing' );
		unregister_post_type( 'gated_thing' );
		$this->assertSame( [ '/es/parent/', '/es/parent/child/' ], $listed );
	}

	public function test_noindex_of_yoast_and_rank_math() {
		$es = [ 'languages' => "en:English\nes:Español" ];
		$this->add( 'yoast', [], [ '_yoast_wpseo_meta-robots-noindex' => '1' ] );
		$this->add( 'rank-math', [], [ 'rank_math_robots' => [ 'noindex', 'nofollow' ] ] );
		$this->add( 'plain', [], [ '_yoast_wpseo_meta-robots-noindex' => '0' ] );
		$this->add( 'yoast-index', [], [ '_yoast_wpseo_meta-robots-noindex' => '2' ] );
		$this->add( 'rank-math-index', [], [ 'rank_math_robots' => [ 'index', 'nofollow' ] ] );
		$this->add( 'news', [ 'post_type' => 'post' ] );
		$this->assertSame( [ '/es/plain/', '/es/yoast-index/', '/es/rank-math-index/', '/es/news/' ], self::listed( $this->sitemap( $es ) ) );

		update_option( 'wpseo_titles', [ 'noindex-page' => true ] );
		$this->assertSame( [ '/es/yoast-index/', '/es/news/' ], self::listed( $this->sitemap( $es ) ), 'Yoast, all pages' );
		delete_option( 'wpseo_titles' );

		update_option( 'rank-math-options-titles', [ 'pt_page_custom_robots' => 'on', 'pt_page_robots' => [ 'noindex' ] ] );
		$this->assertSame( [ '/es/rank-math-index/', '/es/news/' ], self::listed( $this->sitemap( $es ) ), 'Rank Math, all pages' );
		update_option( 'rank-math-options-titles', [ 'robots_global' => [ 'noindex' ], 'pt_page_custom_robots' => 'on', 'pt_page_robots' => [ 'index' ] ] );
		$this->assertNotContains( '/es/news/', self::listed( $this->sitemap( $es ) ), 'Rank Math, whole site' );
		$this->assertContains( '/es/plain/', self::listed( $this->sitemap( $es ) ) );
	}

	public function test_a_page_that_names_another_as_the_original_is_not_listed() {
		$this->add( 'copy', [], [ '_yoast_wpseo_canonical' => 'http://example.org/about/' ] );
		$this->add( 'copy-two', [], [ 'rank_math_canonical_url' => 'https://partner.example/about/' ] );
		$this->add( 'itself', [], [ '_yoast_wpseo_canonical' => 'http://example.org/itself' ] );
		$this->assertSame( [ '/es/itself/' ], self::listed( $this->sitemap( [ 'languages' => "en:English\nes:Español" ] ) ) );
	}

	/** An empty list is not a valid sitemap. The index cannot know without reading every post. */
	public function test_a_part_without_a_single_address_does_not_exist() {
		foreach ( range( 1, 4 ) as $i ) {
			$this->add( "copy$i", [], [ '_yoast_wpseo_canonical' => 'http://example.org/about/' ] );
		}
		$this->add( 'about' );
		$sitemap = $this->sitemap( [ 'languages' => "en:English\nes:Español" ] ); // Four posts a part.
		$this->assertNull( $sitemap->part( 1 ) );
		$this->assertStringContainsString( '/es/about/', $sitemap->part( 2 ) );
	}

	public function test_a_site_can_leave_posts_out() {
		$this->add( 'about' );
		$members = $this->add( 'members' );
		add_filter( 'anchor_translate_sitemap_includes_post', static function ( $include, $post ) use ( $members ) {
			return $include && $post->ID !== $members;
		}, 10, 2 );
		$this->assertSame( [ '/es/about/' ], self::listed( $this->sitemap( [ 'languages' => "en:English\nes:Español" ] ) ) );
	}

	public function test_cart_checkout_and_account_are_not_listed() {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce.' );
		}
		foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
			update_option( "woocommerce_{$page}_page_id", $this->add( "shop-$page" ) );
		}
		$this->add( 'second-cart', [ 'post_content' => 'x [woocommerce_cart] x' ] );
		$this->add( 'second-account', [ 'post_content' => '[woocommerce_my_account order_count="5"]' ] );
		$this->add( 'block-checkout', [ 'post_content' => '<!-- wp:woocommerce/checkout {"a":1} -->' ] );
		$this->add( 'shop' );
		$this->assertSame( [ '/es/shop/', '/pt-br/shop/' ], self::listed( $this->sitemap() ) );
	}

	/** Content can be megabytes in all: only that of the posts being written out is loaded, 100 at a time. */
	public function test_no_query_searches_the_content_of_posts() {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce.' );
		}
		$this->add( 'about' );
		$queries = [];
		add_filter( 'query', static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		} );
		$sitemap = $this->sitemap();
		$this->assertNotNull( $sitemap->index() );
		$this->assertNotNull( $sitemap->part( 1 ) );
		$this->assertNotEmpty( $queries );
		$this->assertSame( [], preg_grep( '/post_content/', $queries ) );
	}

	public function test_a_full_part_starts_a_new_one_and_the_index_names_them_all() {
		foreach ( range( 1, 5 ) as $i ) {
			$this->add( "page-$i" ); // Two languages each, four addresses a part.
		}
		$locations = [];
		foreach ( self::xml( $this->sitemap()->index() )->sitemap as $entry ) {
			$locations[] = (string) $entry->loc;
		}
		$this->assertSame( [
			'http://example.org/anchor-translate-sitemap-1.xml',
			'http://example.org/anchor-translate-sitemap-2.xml',
			'http://example.org/anchor-translate-sitemap-3.xml',
		], $locations );
		$listed = self::listed( $this->sitemap() );
		$this->assertCount( 10, $listed );
		$this->assertSame( $listed, array_unique( $listed ) );
		$this->assertNull( $this->sitemap()->part( 4 ) );
		$this->assertNull( $this->sitemap()->part( 0 ) );
		$this->assertSame( 1000, Anchor_Translate_Sitemap::URLS );
	}

	public function test_nothing_to_offer_means_no_sitemap() {
		$this->assertNull( $this->sitemap()->index(), 'No posts' );
		$this->add( 'about' );
		$this->assertNotNull( $this->sitemap()->index() );
		$this->assertNull( $this->sitemap( [], true )->index(), 'Another plugin translates' );
		$this->assertNull( $this->sitemap( [ 'languages' => 'en:English' ] )->index(), 'One language' );
		update_option( 'blog_public', '0' );
		$this->assertNull( $this->sitemap()->index(), 'Search engines are asked to stay away' );
		$this->assertNull( $this->sitemap()->part( 1 ) );
	}

	public function test_a_large_site_takes_few_queries_and_little_memory() {
		global $wpdb;
		$this->set_permalink_structure( '/%category%/%postname%/' );
		create_initial_taxonomies();
		$parent = $this->add( 'parent', [ 'post_type' => 'page' ] );
		foreach ( range( 1, 350 ) as $i ) {
			$this->add( "p$i", [ 'post_type' => $i % 2 ? 'post' : 'page', 'post_parent' => $i % 2 ? 0 : $parent, 'post_content' => str_repeat( 'long text ', 10000 ) ] );
		}
		wp_cache_flush();
		$language = new Anchor_Translate_Language( [ 'languages' => "en:English\nes:Español" ] + self::OPTIONS );
		$sitemap  = new Anchor_Translate_Sitemap( $language, new Anchor_Translate_Seo( $language ) );
		$queries  = $wpdb->num_queries;
		$memory   = memory_get_usage();
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$xml = $sitemap->part( 1 );
		$this->assertSame( 351, substr_count( $xml, '<loc>' ) );
		$this->assertLessThan( 50, $wpdb->num_queries - $queries );
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			$this->assertLessThan( 25000000, memory_get_peak_usage() - $memory, 'All 350 pages together are 35 MB.' );
		}
	}

	public function test_plain_permalinks_list_only_what_can_be_translated() {
		$this->set_permalink_structure( '' );
		register_post_type( 'recipe', [ 'public' => true ] );
		$page = $this->add( 'about' );
		$this->add( 'soup', [ 'post_type' => 'recipe' ] ); // ?recipe=soup is never bought.
		$listed = self::listed( $this->sitemap( [ 'languages' => "en:English\nes:Español" ] ) );
		unregister_post_type( 'recipe' );
		$this->assertSame( [ "/es/?page_id=$page" ], $listed );
	}

	public function test_robots_txt_names_it_once() {
		remove_all_filters( 'robots_txt' ); // Core and WooCommerce add their own lines.
		$this->sitemap()->hook();
		$robots = apply_filters( 'robots_txt', "User-agent: *\nDisallow: /wp-admin/", true );
		$this->assertSame( "User-agent: *\nDisallow: /wp-admin/\n\nSitemap: http://example.org/anchor-translate-sitemap.xml\n", $robots );
		$this->assertSame( $robots, apply_filters( 'robots_txt', $robots, true ) );
		$this->assertSame( 'x', apply_filters( 'robots_txt', 'x', false ) );
	}

	private function booted( bool $enabled ): string {
		remove_all_filters( 'robots_txt' );
		update_option( Anchor_Translate_Module::OPTION_KEY, [ 'enabled' => $enabled ] + self::OPTIONS, false );
		new Anchor_Translate_Module();
		return apply_filters( 'robots_txt', '', true );
	}

	public function test_nothing_while_translation_is_off() {
		$this->assertStringContainsString( 'Sitemap:', $this->booted( true ) );
		$this->assertSame( '', $this->booted( false ) );
	}

	public function addresses(): array {
		return [
			'index'        => [ '/anchor-translate-sitemap.xml', 0 ],
			'with a query' => [ '/anchor-translate-sitemap.xml?x=1', 0 ],
			'a part'       => [ '/anchor-translate-sitemap-12.xml', 12 ],
			'zero'         => [ '/anchor-translate-sitemap-0.xml', null ],
			'elsewhere'    => [ '/blog/anchor-translate-sitemap.xml', null ],
			'something'    => [ '/anchor-translate-sitemap.xml/x', null ],
			'yoast'        => [ '/page-sitemap.xml', null ],
		];
	}

	/** @dataProvider addresses */
	public function test_which_addresses_are_ours( string $uri, ?int $part ) {
		$this->assertSame( $part, Anchor_Translate_Sitemap::requested( $uri ) );
	}

	public function test_no_other_plugin_sees_a_request_for_a_sitemap_of_its_own() {
		// Yoast and Rank Math claim every *-sitemap.xml and answer 404 for a name they do not know.
		$_SERVER['REQUEST_URI'] = '/anchor-translate-sitemap.xml';
		$wp                     = new WP();
		$wp->query_vars         = [ 'sitemap' => 'anchor-translate', 'error' => '404' ];
		$this->sitemap()->claim( $wp );
		$this->assertSame( [], $wp->query_vars );
		$this->assertFalse( apply_filters( 'redirect_canonical', 'http://example.org/x/', '' ) );
		$this->assertFalse( apply_filters( 'anchor_compliance_should_run', true ), 'The consent script blocker leaves XML alone.' );
	}
}
