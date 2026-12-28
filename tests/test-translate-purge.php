<?php
/**
 * Translate: telling page caches that a translated page changed.
 *
 * @package Anchor\Translate\Tests
 */

if ( ! function_exists( 'rocket_clean_files' ) ) {
	function rocket_clean_files( $urls ) {
		$GLOBALS['anchor_translate_purged'][] = (array) $urls;
	}
}

class Test_Translate_Purge extends Anchor_Translate_TestCase {

	private $purger;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies(); // Their addresses follow the structure only when registered after it.
		$this->purger = new Anchor_Translate_Cache_Purger( new Anchor_Translate_Language( [ 'default_language' => 'en', 'languages' => "en:English\nes:Español\nfr:Français" ] ) );
		$this->purger->hook();
		$GLOBALS['anchor_translate_purged'] = [];
	}

	public function tear_down() {
		unset( $GLOBALS['anchor_translate_purged'], $GLOBALS['kinsta_cache'] );
		parent::tear_down();
	}

	/** Everything but the listings a post appears in, which have a test of their own. */
	private function purged(): array {
		return array_values( array_filter( $this->all_purged(), static function ( $url ) {
			return ! preg_match( '#^http://example\.org/(?:es|fr)/(?:$|category/|tag/|author/|blog/|things/$)#', $url );
		} ) );
	}

	private function all_purged(): array {
		$this->purger->flush();
		$urls = array_merge( [], ...$GLOBALS['anchor_translate_purged'] );
		$GLOBALS['anchor_translate_purged'] = [];
		sort( $urls );
		return $urls;
	}

	private static function both( string $slug ): array {
		return [ "http://example.org/es/$slug/", "http://example.org/fr/$slug/" ];
	}

	public function test_saving_trashing_and_deleting_purge_the_post_in_each_language() {
		$id = self::factory()->post->create( [ 'post_name' => 'news' ] );
		$this->assertSame( self::both( 'news' ), $this->purged() );
		wp_update_post( [ 'ID' => $id, 'post_content' => 'Edited' ] );
		$this->assertSame( self::both( 'news' ), $this->purged() );
		$this->assertSame( [], $this->purged(), 'Once.' );

		wp_update_post( [ 'ID' => $id, 'post_name' => 'events' ] );
		$this->assertSame( [ 'http://example.org/es/events/', 'http://example.org/es/news/', 'http://example.org/fr/events/', 'http://example.org/fr/news/' ], $this->purged(), 'Old and new address.' );
		wp_trash_post( $id );
		$this->assertSame( self::both( 'events' ), $this->purged() );
		wp_untrash_post( $id );
		wp_publish_post( $id );
		$this->purged();
		wp_delete_post( $id, true );
		$this->assertSame( self::both( 'events' ), $this->purged() );
	}

	/** WP Rocket and the like purge the English listings, and do not know the translated ones. */
	public function test_the_listings_a_post_appears_in_are_purged_in_each_language() {
		$front  = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'welcome' ] );
		$blog   = self::factory()->post->create( [ 'post_type' => 'page', 'post_name' => 'blog' ] );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		update_option( 'page_for_posts', $blog );
		$parent = self::factory()->category->create( [ 'slug' => 'news' ] );
		$child  = self::factory()->category->create( [ 'slug' => 'local', 'parent' => $parent ] );
		self::factory()->tag->create( [ 'slug' => 'lasers', 'name' => 'lasers' ] );
		$author = self::factory()->user->create( [ 'user_nicename' => 'jo' ] );
		$post   = [ 'post_name' => 'opening', 'post_category' => [ $child ], 'tags_input' => [ 'lasers' ], 'post_author' => $author ];
		$this->all_purged();

		$expected = [];
		foreach ( [ 'es', 'fr' ] as $code ) {
			foreach ( [ '', 'author/jo/', 'blog/', 'category/news/', 'category/news/local/', 'opening/', 'tag/lasers/' ] as $path ) {
				$expected[] = "http://example.org/$code/$path";
			}
		}
		$id = self::factory()->post->create( $post );
		$this->assertSame( $expected, $this->all_purged(), 'Published' );
		wp_update_post( [ 'ID' => $id, 'post_title' => 'Edited' ] );
		$this->assertSame( $expected, $this->all_purged(), 'Edited' );
		wp_trash_post( $id );
		$this->assertSame( $expected, $this->all_purged(), 'Trashed' );

		register_post_type( 'at_thing', [ 'public' => true, 'has_archive' => true, 'rewrite' => [ 'slug' => 'things' ], 'supports' => [ 'title' ] ] );
		$GLOBALS['wp_rewrite']->flush_rules();
		self::factory()->post->create( [ 'post_type' => 'at_thing', 'post_name' => 'one' ] );
		$urls = $this->all_purged();
		unregister_post_type( 'at_thing' );
		$this->assertContains( 'http://example.org/es/things/', $urls );
		$this->assertNotContains( 'http://example.org/es/blog/', $urls, 'Posts only.' );
	}

	public function test_what_nobody_can_view_purges_nothing() {
		register_post_type( 'at_registration', [ 'public' => false ] );
		$id = self::factory()->post->create( [ 'post_type' => 'at_registration' ] );
		wp_update_post( [ 'ID' => $id, 'post_title' => 'x' ] );
		wp_delete_post( $id, true );
		$draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		wp_update_post( [ 'ID' => $draft, 'post_title' => 'x' ] );
		wp_save_post_revision( self::factory()->post->create( [ 'post_status' => 'private' ] ) );
		_unregister_post_type( 'at_registration' );
		$this->assertSame( [], $this->purged() );
	}

	public function test_kinsta_purges_each_language_where_it_purges_english() {
		$out = apply_filters( 'KinstaCache/purgeImmediate', [
			'group|singular_post'  => 'example.org/about/',
			'single|home_page'     => 'example.org/',
			'single|term|category' => 'example.org/category/news/',
			'group|custom'         => 'example.org/brochure.pdf',
			'group|elsewhere'      => 'cdn.example.net/about/',
		] );
		$this->assertSame( 'example.org/about/', $out['group|singular_post'] );
		$this->assertSame( 'example.org/es/about/', $out['group|singular_post|es'] );
		$this->assertSame( 'example.org/fr/about/', $out['group|singular_post|fr'] );
		$this->assertSame( 'example.org/es/', $out['single|home_page|es'] );
		$this->assertSame( 'example.org/es/category/news/', $out['single|term|category|es'] );
		$this->assertCount( 11, $out );

		$this->assertSame( 'example.org/es/sitemap', apply_filters( 'KinstaCache/purgeThrottled', [ 'group|sitemap' => 'example.org/sitemap' ] )['group|sitemap|es'] );
	}

	private function kinsta(): object {
		$purge = new class() {
			public $kinsta_cache;
			public $calls = [];
			public function send_cache_purge_request( $to, $body ) {
				$this->calls[] = [ $to, array_values( $body ), array_keys( $body )[0] ];
			}
			public function purge_complete_site_cache() {
				$this->calls[] = 'site';
			}
			public function purge_complete_cdn_cache() {
				$this->calls[] = 'cdn';
			}
			public function purge_complete_caches() {
				$this->calls[] = 'everything, object cache included';
			}
		};
		$purge->kinsta_cache     = (object) [ 'config' => [ 'immediate_path' => 'https://localhost/immediate' ] ];
		$GLOBALS['kinsta_cache'] = (object) [ 'kinsta_cache_purge' => $purge ];
		return $purge;
	}

	public function test_kinsta_is_told_directly_when_it_did_not_purge_by_itself() {
		$kinsta = $this->kinsta();
		$id     = self::factory()->post->create( [ 'post_name' => 'news' ] );
		$this->purger->flush();
		$this->assertSame( [ [ 'https://localhost/immediate', [ 'example.org/es/news/', 'example.org/fr/news/' ], 'group|anchor_translate_0' ] ], $kinsta->calls );

		$kinsta->calls = [];
		add_action( 'wp_insert_post', static function () {
			apply_filters( 'KinstaCache/purgeImmediate', [ 'group|singular_post' => 'example.org/news/' ] );
		} );
		wp_update_post( [ 'ID' => $id, 'post_title' => 'x' ] );
		$this->purger->flush();
		$this->assertSame( [], $kinsta->calls );
	}

	public function test_kinstas_own_switch_for_post_changes_is_respected() {
		$kinsta = $this->kinsta();
		update_option( 'kinsta_kmp_cache_autopurge', [ 'wp_post_controller' => false ] );
		self::factory()->post->create();
		$this->purger->flush();
		$this->assertSame( [], $kinsta->calls );
	}

	/** The settings as WordPress announces them, then the end of that request. */
	private function modules( array $old, array $new ): void {
		remove_all_actions( 'shutdown' );
		do_action( 'update_option_' . Anchor_Schema_Admin::OPTION_KEY, [ 'modules' => $old ], [ 'modules' => $new ], Anchor_Schema_Admin::OPTION_KEY );
	}

	public function test_switching_the_module_off_or_deactivating_the_plugin_purges_all_pages() {
		$kinsta = $this->kinsta();
		update_option( 'anchor_translate_options', [ 'enabled' => true ], false );
		$this->modules( [ 'translate' => true ], [ 'translate' => false ] );
		$this->assertSame( [], $kinsta->calls, 'Once the setting has taken effect.' );
		do_action( 'shutdown' );
		$this->assertSame( [ 'site', 'cdn' ], $kinsta->calls );

		remove_all_actions( 'shutdown' );
		do_action( 'deactivate_' . plugin_basename( ANCHOR_TOOLS_PLUGIN_FILE ) );
		do_action( 'shutdown' );
		$this->assertSame( [ 'site', 'cdn', 'site', 'cdn' ], $kinsta->calls );
	}

	public function test_nothing_is_purged_when_there_was_nothing_to_purge() {
		$kinsta = $this->kinsta();
		update_option( 'anchor_translate_options', [ 'enabled' => true ], false );
		$this->modules( [ 'translate' => true ], [ 'translate' => true, 'blocks' => false ] );
		do_action( 'shutdown' );
		update_option( 'anchor_translate_options', [ 'enabled' => false ], false );
		$this->modules( [ 'translate' => true ], [] );
		do_action( 'shutdown' );
		$this->assertSame( [], $kinsta->calls );
	}

	public function test_a_settings_change_purges_pages_but_never_the_object_cache() {
		$kinsta = $this->kinsta();
		wp_cache_set( 'canary', 'alive', 'at_test' );
		Anchor_Translate_Cache_Purger::purge_everything();
		$this->assertSame( [ 'site', 'cdn' ], $kinsta->calls );
		$id = self::factory()->post->create();
		wp_update_post( [ 'ID' => $id, 'post_title' => 'x' ] );
		$this->purger->flush();
		$this->assertSame( 'alive', wp_cache_get( 'canary', 'at_test' ) );
	}
}
