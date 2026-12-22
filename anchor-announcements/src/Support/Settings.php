<?php
declare(strict_types=1);

namespace Anchor\Announcements\Support;

if ( ! \defined( 'ABSPATH' ) ) { exit; }

/** The module's one option: sender identity, required footer address, brand, batch size. */
final class Settings {

	public const OPTION = 'anchor_announcements_settings';

	public static function defaults(): array {
		return [
			'from_name'      => (string) \get_bloginfo( 'name' ),
			'from_email'     => '',
			'reply_to'       => '',
			'footer_address' => '',
			'brand_color'    => '#1a4f48',
			'logo_id'        => 0,
			'logo_url'       => '',
			'batch_size'     => 50,
		];
	}

	public static function get(): array {
		$stored = \get_option( self::OPTION, [] );
		$s      = \array_merge( self::defaults(), \is_array( $stored ) ? $stored : [] );
		// An uploaded logo wins over a typed URL (kept for sites saved before the picker existed).
		$url = (int) $s['logo_id'] ? (string) \wp_get_attachment_image_url( (int) $s['logo_id'], 'full' ) : '';
		if ( '' !== $url ) {
			$s['logo_url'] = $url;
		}
		return $s;
	}

	public static function save( array $raw ): array {
		$color = \sanitize_hex_color( (string) ( $raw['brand_color'] ?? '' ) );
		$clean = [
			'from_name'      => \sanitize_text_field( (string) ( $raw['from_name'] ?? '' ) ),
			'from_email'     => (string) \sanitize_email( (string) ( $raw['from_email'] ?? '' ) ),
			// A list: replies can go to a whole team. Anything that is not an address is dropped.
			'reply_to'       => \implode( ', ', \array_values( \array_unique( \array_filter( \array_map(
				static function ( $a ) { return (string) \sanitize_email( \trim( $a ) ); },
				\preg_split( '/[,;\s]+/', (string) ( $raw['reply_to'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY )
			) ) ) ) ),
			'footer_address' => \sanitize_textarea_field( (string) ( $raw['footer_address'] ?? '' ) ),
			'brand_color'    => $color ? $color : '#1a4f48',
			'logo_id'        => self::image_id( $raw['logo_id'] ?? 0 ),
			'logo_url'       => \esc_url_raw( (string) ( $raw['logo_url'] ?? '' ) ),
			'batch_size'     => \max( 1, \min( 500, (int) ( $raw['batch_size'] ?? 50 ) ) ),
		];
		if ( '' === $clean['from_name'] ) {
			$clean['from_name'] = (string) \get_bloginfo( 'name' );
		}
		if ( $clean['logo_id'] ) {
			$clean['logo_url'] = ''; // The upload is the logo; get() resolves its URL.
		}
		\update_option( self::OPTION, $clean, false );
		return $clean;
	}

	/** An attachment id that is really an image, else 0. */
	private static function image_id( $raw ): int {
		$id = \absint( $raw );
		return $id && \wp_attachment_is_image( $id ) ? $id : 0;
	}
}
