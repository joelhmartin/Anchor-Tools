<?php
/**
 * Pure unit test: Anchor_Icons, the plugin's one source of control icons.
 *
 * @package Anchor_Tools\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'add_action' ) ) {
	function add_action( ...$args ) {} // phpcs:ignore
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { // phpcs:ignore
		return htmlspecialchars( (string) $s, ENT_QUOTES );
	}
}
require_once dirname( __DIR__, 2 ) . '/includes/class-anchor-icons.php';

/** @group icons-unit */
class Test_Anchor_Icons extends TestCase {

	public function test_every_control_icon_exists() {
		foreach ( array( 'xmark', 'chevron-left', 'chevron-right' ) as $name ) {
			$svg = Anchor_Icons::svg( $name );
			$this->assertStringStartsWith( '<svg class="anchor-icon anchor-icon--' . $name . '"', $svg );
			$this->assertStringContainsString( '<path d="M', $svg );
		}
	}

	public function test_icons_are_decorative_and_take_the_button_colour() {
		$svg = Anchor_Icons::svg( 'xmark' );
		$this->assertStringContainsString( 'aria-hidden="true"', $svg );
		$this->assertStringContainsString( 'focusable="false"', $svg );
		$this->assertStringContainsString( 'fill="currentColor"', $svg );
	}

	public function test_width_keeps_the_viewbox_aspect_ratio() {
		// chevron viewBox is 320x512, so at 0.8em tall it is 0.5em wide.
		$svg = Anchor_Icons::svg( 'chevron-right', 0.8 );
		$this->assertStringContainsString( 'width="0.5em" height="0.8em"', $svg );
	}

	public function test_unknown_icon_is_empty_not_a_text_glyph() {
		$this->assertSame( '', Anchor_Icons::svg( 'nope' ) );
	}

	public function test_js_map_matches_php_markup() {
		$all = Anchor_Icons::all();
		$this->assertSame( array( 'xmark', 'chevron-left', 'chevron-right' ), array_keys( $all ) );
		$this->assertSame( Anchor_Icons::svg( 'xmark' ), $all['xmark'] );
	}
}
