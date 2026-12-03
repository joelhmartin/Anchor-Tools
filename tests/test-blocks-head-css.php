<?php
/**
 * Anchor Blocks: "Load CSS early" prints a block's CSS in <head> (no unstyled first paint / layout shift)
 * and the footer then skips it.
 *
 * @package Anchor\Tools\Tests
 */
class Test_Blocks_Head_Css extends WP_UnitTestCase {

	private $mod;

	public function set_up() {
		parent::set_up();
		$this->mod = new Anchor_Blocks_Module(); // Re-registers [anchor_block] to this instance.
	}

	private function block( $slug, $css, $head, $status = 'publish' ) {
		$id = self::factory()->post->create( [ 'post_type' => 'anchor_block', 'post_name' => $slug, 'post_status' => $status ] );
		update_post_meta( $id, 'ab_html', '<div class="' . $slug . '">x</div>' );
		update_post_meta( $id, 'ab_css', $css );
		update_post_meta( $id, 'ab_css_head', $head ? '1' : '' );
		return $id;
	}

	public function test_only_flagged_blocks_with_css_are_selected() {
		$hero  = $this->block( 'hero', '.hero{color:red}', true );
		$other = $this->block( 'other', '.other{color:blue}', false );
		$empty = $this->block( 'empty', '', true );
		$draft = $this->block( 'drafty', '.d{}', true, 'draft' );

		$content = '[anchor_block slug="hero"] [anchor_block id="' . $other . '"] [anchor_block id=' . $empty . '] [anchor_block slug="drafty"] [anchor_block slug="hero"]';
		$this->assertSame( [ $hero => '.hero{color:red}' ], $this->mod->head_css_blocks( $content ) );
	}

	public function test_selection_resolves_numeric_ids() {
		$hero = $this->block( 'hero', '.hero{}', true );
		$this->assertSame( [ $hero ], array_keys( $this->mod->head_css_blocks( '[anchor_block id="' . $hero . '"]' ) ) );
		$this->assertSame( [ $hero ], array_keys( $this->mod->head_css_blocks( '[anchor_block id=' . $hero . ']' ) ) );
	}

	public function test_head_prints_flagged_css_and_footer_skips_it() {
		$hero  = $this->block( 'hero', '.hero{color:red}', true );
		$this->block( 'other', '.other{color:blue}', false );
		$page = self::factory()->post->create( [ 'post_type' => 'page', 'post_content' => '[anchor_block slug="hero"][anchor_block slug="other"]' ] );
		$this->go_to( get_permalink( $page ) );

		ob_start();
		$this->mod->print_head_css();
		$head = ob_get_clean();
		$this->assertStringContainsString( '<style id="anchor-block-css-' . $hero . '">', $head );
		$this->assertStringContainsString( '.hero{color:red}', $head );
		$this->assertStringNotContainsString( '.other', $head );

		do_shortcode( get_post_field( 'post_content', $page ) ); // Render queues both blocks.
		ob_start();
		$this->mod->print_footer_assets();
		$foot = ob_get_clean();
		$this->assertStringNotContainsString( '.hero{color:red}', $foot, 'already in <head>' );
		$this->assertStringContainsString( '.other{color:blue}', $foot );
	}

	public function test_nothing_in_head_off_singular_views() {
		$this->block( 'hero', '.hero{}', true );
		$this->go_to( home_url( '/?s=x' ) );
		ob_start();
		$this->mod->print_head_css();
		$this->assertSame( '', ob_get_clean() );
	}
}
