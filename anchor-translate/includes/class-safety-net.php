<?php
/**
 * Anchor Translate — the visitor still gets a page when PHP dies while translating it.
 *
 * This runs on shutdown, and when a shutdown function dies PHP runs no further ones. What is left:
 * - After a timeout, any other fatal error or an exit PHP still runs output callbacks. The net is a buffer around the
 *   work whose callback returns the page as WordPress made it.
 * - When memory runs out PHP throws all output away, and since the fix for CVE-2026-109618 (October 2026) it no
 *   longer runs the callbacks either. It does send the headers that are set. So the headers of a redirect to the
 *   English page are set before the work starts, and taken back when it is done.
 * - At PHP's hard limit (by default twice memory_limit), and in some packages of PHP 8.1 at memory_limit itself, the
 *   process ends on the spot: the visitor gets the web server's error page, which is not cached. Nothing here can
 *   help then; Anchor_Translate_Memory is what keeps a page from getting there.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Safety_Net {

    /** Headers that would be wrong on the redirect: replaced or removed while the work goes on. */
    const REPLACED = [ 'cache-control', 'expires', 'pragma', 'last-modified', 'etag', 'location', 'content-length', 'vary' ];

    private $html;
    private $english;
    private $needed = true;
    /** @var bool The headers of the redirect are set. */
    private $armed = false;
    /** @var int Status of the page itself. */
    private $status;
    /** @var string[] Headers of the page itself. */
    private $headers;

    /** @param string $english Address of the English page. */
    public function __construct( string $html, string $english ) {
        $this->html    = $html;
        $this->english = $english;
        $this->status  = (int) ( http_response_code() ?: 200 );
        $this->headers = headers_list();
    }

    /** The page's own status, whatever is set for the moment. */
    public function status(): int {
        return $this->status;
    }

    /** @return string[] The page's own headers, whatever is set for the moment. */
    public function headers(): array {
        return $this->headers;
    }

    public function open(): void {
        ob_start( [ $this, 'caught' ] );
        if ( headers_sent() ) {
            return;
        }
        $this->armed = true;
        array_map( 'header_remove', self::REPLACED );
        header( 'Cache-Control: no-cache, must-revalidate, max-age=0, no-store, private' );
        Anchor_Translate_Public_Page::refuse_every_cache();
        header( 'Location: ' . $this->english, true, Anchor_Translate_Request::is_read() ? 302 : 303 );
    }

    /** The dangerous part is over: put the page's own status and headers back. */
    public function withdraw(): void {
        if ( ! $this->armed || headers_sent() ) {
            return;
        }
        $this->armed = false;
        array_map( 'header_remove', self::REPLACED );
        foreach ( $this->headers as $header ) {
            if ( in_array( strtolower( trim( explode( ':', $header, 2 )[0] ) ), self::REPLACED, true ) ) {
                header( $header, false );
            }
        }
        // A complete status line: http_response_code() does not replace one, and PHP or WordPress may have sent one.
        header( wp_get_server_protocol() . ' ' . $this->status . ' ' . get_status_header_desc( $this->status ), true, $this->status );
    }

    /** The work is done: take the net away, with anything PHP printed into it meanwhile. */
    public function close(): void {
        $this->needed = false;
        $this->withdraw();
        ob_end_clean();
        $this->html = '';
    }

    /** Output callback. */
    public function caught( string $printed, int $phase ): string {
        if ( ! $this->needed ) {
            return '';
        }
        $this->needed = false;
        Anchor_Translate_Request::restore();
        if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
            return ''; // Out of memory on an older PHP. The redirect is set already.
        }
        $this->withdraw();
        if ( ! headers_sent() ) {
            header_remove( 'Content-Length' );
            Anchor_Translate_Response::prevent_caching();
        }
        // An English page under a translated address must not offer translated addresses.
        return Anchor_Translate_Missing_Notice::fill( Anchor_Translate_Seo::without_block( $this->html ), 0 );
    }
}
