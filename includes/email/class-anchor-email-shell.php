<?php
/**
 * The branded, table-based email layout every Anchor Tools email can share: a 600px
 * card on a tinted background, a logo header, body, footer. Ported from the events
 * module's default shell. No coloured rule across the top: the header is the logo, centred, over a hairline divider.
 *
 * @package AnchorTools
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class Anchor_Email_Shell {

	/**
	 * @param array $args {
	 *     @type string $title       Document title.
	 *     @type string $preheader   Hidden inbox preview text.
	 *     @type string $body        Body HTML (already sanitized and token-expanded).
	 *     @type string $footer      Footer HTML (address, unsubscribe).
	 *     @type string $brand_color Hex color for the header rule and links.
	 *     @type string $logo_url    Optional logo URL.
	 * }
	 * @return string Full HTML document.
	 */
	public static function render( array $args ) {
		$args  = wp_parse_args(
			$args,
			array( 'title' => '', 'preheader' => '', 'body' => '', 'footer' => '', 'brand_color' => '#1a4f48', 'logo_url' => '' )
		);
		$logo_url = '' !== (string) $args['logo_url'] ? (string) $args['logo_url'] : self::default_logo_url();

		$preheader = '' !== $args['preheader']
			? '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">' . esc_html( $args['preheader'] ) . '</div>'
			: '';
		$logo      = '' !== $logo_url
			? '<tr><td align="center" style="padding:28px 32px 24px;text-align:center;border-bottom:1px solid #eeeeee;"><img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) . '" width="200" style="display:block;margin:0 auto;max-width:200px;width:100%;height:auto;border:0;" /></td></tr>'
			: '';

		return '<!DOCTYPE html><html><head><meta charset="UTF-8" /><meta name="viewport" content="width=device-width,initial-scale=1" /><title>' . esc_html( $args['title'] ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f4f5f5;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">'
			. $preheader
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f5;padding:24px 12px;"><tr><td align="center">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;">'
			. $logo
			. '<tr><td style="padding:24px 32px;font-size:16px;line-height:1.6;color:#1f2a28;">' . $args['body'] . '</td></tr>'
			. '<tr><td style="padding:16px 32px 24px;border-top:1px solid #eeeeee;font-size:12px;line-height:1.5;color:#777777;">' . $args['footer'] . '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	/**
	 * The logo an email gets when its sender set none: the site logo from the
	 * Customizer (custom_logo), else empty (no header row).
	 *
	 * @return string
	 */
	public static function default_logo_url() {
		$id  = (int) get_theme_mod( 'custom_logo' );
		$url = $id ? (string) wp_get_attachment_image_url( $id, 'full' ) : '';
		/**
		 * Filter the default email logo URL.
		 *
		 * @param string $url Empty when the site has no logo.
		 */
		return (string) apply_filters( 'anchor_email_default_logo_url', $url );
	}
}
