<?php
/**
 * Anchor Translate — the visitor still gets a page when PHP dies while translating it.
 *
 * This runs on shutdown, and when a shutdown function dies PHP runs no further ones. Output callbacks do run, so
 * the net is a buffer around the work:
 * - after a timeout, any other fatal error or an exit, the callback returns the page as WordPress made it;
 * - when memory ran out PHP discards all output, whatever a callback returns, but still sends headers: the
 *   visitor is redirected to the English page.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Safety_Net {

    private $html;
    private $english;
    private $status;
    private $needed = true;
    /** @var string|null Memory for the callback to work with. */
    private $spare;

    /** @param string $english Address of the English page. */
    public function __construct( string $html, string $english ) {
        $this->html    = $html;
        $this->english = $english;
        $this->status  = (int) ( http_response_code() ?: 200 );
    }

    public function open(): void {
        $this->spare = str_repeat( ' ', 524288 );
        ob_start( [ $this, 'caught' ] );
    }

    /** The work is done: take the net away, with anything PHP printed into it meanwhile. */
    public function close(): void {
        $this->needed = false;
        ob_end_clean();
        $this->html = '';
        $this->spare = null;
    }

    /** Output callback. */
    public function caught( string $printed, int $phase ): string {
        if ( ! $this->needed ) {
            return '';
        }
        $this->needed = false;
        $this->spare  = null;
        Anchor_Translate_Request::restore();
        if ( ! headers_sent() ) {
            header_remove( 'Content-Length' );
            Anchor_Translate_Response::prevent_caching();
            if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
                header( 'Location: ' . $this->english, true, Anchor_Translate_Request::is_read() ? 302 : 303 );
            } else {
                // PHP has made a 200 a 500, as a complete status line that http_response_code() does not replace.
                header( wp_get_server_protocol() . ' ' . $this->status . ' ' . get_status_header_desc( $this->status ), true, $this->status );
            }
        }
        return Anchor_Translate_Missing_Notice::fill( $this->html, 0 );
    }
}
