<?php
/**
 * A network of sites in sub-directories: /practice/ is another site, with its own languages. Runs with WP_MULTISITE=1.
 *
 * @group translate-network
 */

require_once __DIR__ . '/class-anchor-translate-testcase.php';

class Test_Translate_Network extends WP_UnitTestCase {

	const OPTIONS = [ 'enabled' => true, 'default_language' => 'en', 'languages' => "en:English\nes:Español" ];

	/** @var int */
	private $practice;

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs WP_MULTISITE=1.' );
		}
		require_once ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-translate/anchor-translate.php';
		Anchor_Translate_Module::load_includes();
		$this->set_permalink_structure( '/%postname%/' );
		update_site_option( 'active_sitewide_plugins', [ plugin_basename( ANCHOR_TOOLS_PLUGIN_FILE ) => time() ] );
		$this->practice = self::factory()->blog->create( [ 'path' => '/practice/' ] );
		$this->translates( $this->practice, self::OPTIONS );
		$this->translates( get_current_blog_id(), self::OPTIONS );
	}

	private function translates( int $blog, array $options, bool $module = true ): void {
		update_blog_option( $blog, Anchor_Translate_Module::OPTION_KEY, $options );
		update_blog_option( $blog, Anchor_Schema_Admin::OPTION_KEY, [ 'modules' => [ 'translate' => $module ] ] );
	}

	private function link( string $url, string $lang = 'es', string $base = '/about/', bool $exact = false ): string {
		return ( new Anchor_Translate_Language( self::OPTIONS ) )->localize_url( $url, $lang, $base, $exact );
	}

	public function links(): array {
		return [
			'its home'               => [ '/practice/', '/practice/es/' ],
			'its home, no slash'     => [ '/practice', '/practice/es/' ],
			'a page'                 => [ '/practice/pricing/?plan=a#top', '/practice/es/pricing/?plan=a#top' ],
			'whole address'          => [ 'http://example.org/practice/pricing/', '/practice/es/pricing/' ],
			'already translated'     => [ '/practice/es/pricing/', '/practice/es/pricing/' ],
			'its admin'              => [ '/practice/wp-admin/', '/practice/wp-admin/' ],
			'its files'              => [ '/practice/wp-content/a.png', '/practice/wp-content/a.png' ],
			'a page that starts so'  => [ '/practice-news/', '/es/practice-news/' ],
			'a page of this site'    => [ '/contact/', '/es/contact/' ],
			'below a page here'      => [ '/contact/practice/', '/es/contact/practice/' ],
		];
	}

	/** @dataProvider links */
	public function test_a_link_to_another_site_of_the_network( string $url, string $expected ) {
		$this->assertSame( $expected, $this->link( $url ) );
	}

	public function test_from_another_site_to_the_main_one() {
		switch_to_blog( $this->practice );
		$this->assertSame( '/es/contact/', $this->link( '/contact/', 'es', '/practice/about/' ) );
		$this->assertSame( '/practice/es/pricing/', $this->link( '/practice/pricing/', 'es', '/practice/about/' ) );
		restore_current_blog();
	}

	public function without(): array {
		return [
			'another language'  => [ [ 'languages' => "en:English\nfr:Français" ] + self::OPTIONS, true ],
			'switched off'      => [ [ 'enabled' => false ] + self::OPTIONS, true ],
			'the module is off' => [ self::OPTIONS, false ],
			'never set up'      => [ [], true ],
		];
	}

	/**
	 * It has no such page: the link must stay as it is, which works.
	 *
	 * @dataProvider without
	 */
	public function test_a_site_without_that_language( array $options, bool $module ) {
		$this->translates( $this->practice, $options, $module );
		$this->assertSame( '/practice/pricing/', $this->link( '/practice/pricing/' ) );
	}

	public function test_a_site_without_the_plugin() {
		update_site_option( 'active_sitewide_plugins', [] );
		$this->assertSame( '/practice/', $this->link( '/practice/' ) );
		update_blog_option( $this->practice, 'active_plugins', [ plugin_basename( ANCHOR_TOOLS_PLUGIN_FILE ) ] );
		$this->assertSame( '/practice/es/', $this->link( '/practice/' ) );
	}

	public function test_a_site_that_is_not_public_any_more() {
		update_blog_status( $this->practice, 'archived', '1' );
		$this->assertSame( '/practice/', $this->link( '/practice/' ) );
	}

	public function test_a_redirect_keeps_its_address_exactly() {
		$this->assertSame( 'http://example.org/practice/es/pricing?utm_source=a', $this->link( 'http://example.org/practice/pricing?utm_source=a', 'es', '', true ) );
	}

	public function test_many_links_ask_the_database_once_for_each_site() {
		$language = new Anchor_Translate_Language( self::OPTIONS );
		$language->localize_url( '/practice/', 'es', '/about/' );
		$language->localize_url( '/contact/', 'es', '/about/' );
		$before = get_num_queries();
		for ( $i = 0; $i < 50; $i++ ) {
			$language->localize_url( "/practice/$i/", 'es', '/about/' );
			$language->localize_url( "/contact/$i/", 'es', '/about/' );
		}
		$this->assertSame( $before, get_num_queries() );
	}
}
