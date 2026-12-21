<?php
/**
 * Anchor_Icons — the plugin's one source of UI icons (close, previous, next).
 *
 * Front-end controls used to print text glyphs (×, ‹, ›). Those render in whatever font the
 * theme happens to load, so they sit off-centre, change weight between sites and look like
 * typing rather than controls. These are Font Awesome Free 6 solid icons (CC BY 4.0,
 * https://fontawesome.com/license/free) inlined as SVG, so no icon font is downloaded and
 * nothing can fall back to a stray character.
 *
 * PHP:  Anchor_Icons::svg( 'xmark' )
 * JS:   enqueue with the 'anchor-icons' dependency, then window.AnchorIcons.xmark
 *
 * Icons are sized in em (default 0.55em, about the visual size of the glyph they replace) and
 * painted with currentColor, so existing button font-size and color rules keep working.
 * To add an icon, add it to icons(); both PHP and JS pick it up.
 *
 * @package Anchor_Tools
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Anchor_Icons {

	const HANDLE = 'anchor-icons';

	/** @var array<string, array{0:int,1:int,2:string}> name => [viewBox width, viewBox height, path] */
	private static function icons() {
		return array(
			'xmark'         => array( 384, 512, 'M342.6 150.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0L192 210.7 86.6 105.4c-12.5-12.5-32.8-12.5-45.3 0s-12.5 32.8 0 45.3L146.7 256 41.4 361.4c-12.5 12.5-12.5 32.8 0 45.3s32.8 12.5 45.3 0L192 301.3 297.4 406.6c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L237.3 256 342.6 150.6z' ),
			'chevron-left'  => array( 320, 512, 'M9.4 233.4c-12.5 12.5-12.5 32.8 0 45.3l192 192c12.5 12.5 32.8 12.5 45.3 0s12.5-32.8 0-45.3L77.3 256 246.6 86.6c12.5-12.5 12.5-32.8 0-45.3s-32.8-12.5-45.3 0l-192 192z' ),
			'chevron-right' => array( 320, 512, 'M310.6 233.4c12.5 12.5 12.5 32.8 0 45.3l-192 192c-12.5 12.5-32.8 12.5-45.3 0s-12.5-32.8 0-45.3L242.7 256 73.4 86.6c-12.5-12.5-12.5-32.8 0-45.3s32.8-12.5 45.3 0l192 192z' ),
		);
	}

	/**
	 * Inline SVG markup for an icon, or '' for an unknown name.
	 *
	 * @param string $name Icon name (see icons()).
	 * @param float  $size Height in em.
	 * @return string
	 */
	public static function svg( $name, $size = 0.55 ) {
		$icons = self::icons();
		if ( ! isset( $icons[ $name ] ) ) {
			return '';
		}
		list( $w, $h, $path ) = $icons[ $name ];
		$height = round( (float) $size, 3 );
		$width  = round( $height * $w / $h, 3 );
		return sprintf(
			'<svg class="anchor-icon anchor-icon--%1$s" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %2$d %3$d" width="%4$sem" height="%5$sem" fill="currentColor" aria-hidden="true" focusable="false"><path d="%6$s"/></svg>',
			esc_attr( $name ),
			$w,
			$h,
			$width,
			$height,
			$path
		);
	}

	/** Every icon as markup, keyed by name: what window.AnchorIcons holds. */
	public static function all() {
		$out = array();
		foreach ( array_keys( self::icons() ) as $name ) {
			$out[ $name ] = self::svg( $name );
		}
		return $out;
	}

	/**
	 * Register the 'anchor-icons' handle (no file: it only carries window.AnchorIcons) on a
	 * WP_Scripts registry. Module scripts that build controls in JS list it as a dependency.
	 *
	 * Hooked to wp_default_scripts, which runs every time a registry is built (including when tests
	 * or other code reset $wp_scripts): WordPress drops a script whose dependency is not registered,
	 * so the handle must exist on every registry, not only the first one.
	 *
	 * @param WP_Scripts|null $scripts Registry; defaults to the global one.
	 */
	public static function register_script( $scripts = null ) {
		if ( ! $scripts instanceof WP_Scripts ) {
			$scripts = wp_scripts();
		}
		if ( isset( $scripts->registered[ self::HANDLE ] ) ) {
			return;
		}
		$scripts->add( self::HANDLE, false, array(), null ); // Inline-only handle: nothing to cache-bust.
		$scripts->add_data( self::HANDLE, 'group', 1 );      // Footer, with the scripts that use it.
		$scripts->add_inline_script( self::HANDLE, 'window.AnchorIcons = ' . wp_json_encode( self::all() ) . ';' );
	}
}

add_action( 'wp_default_scripts', array( 'Anchor_Icons', 'register_script' ) );
// Fallback for a registry built before this file loaded (its wp_default_scripts already fired).
add_action( 'init', array( 'Anchor_Icons', 'register_script' ), 0 );
