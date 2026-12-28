<?php
/**
 * Anchor Translate — sends one paid request and tells whether it can have reached Google at all.
 *
 * WordPress reports every transport error alike, and its message is no proof. PHP's HTTP code is watched instead:
 * only when it never had a connection is it certain that nothing was sent, and so nothing billed.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Connection {

    /** Seconds. WordPress has no setting for this; without it a connection may take 10 seconds to fail. */
    const CONNECT_SECONDS = 2;

    /** CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT. */
    const NEVER_CONNECTED = [ 5, 6, 7 ];
    /** CURLE_OPERATION_TIMEDOUT: of any phase. */
    const TIMED_OUT = 28;

    /** @var int Requests PHP started, and how many of them certainly had no connection. */
    private $started = 0;
    private $unsent  = 0;
    /** @var resource|CurlHandle|null */
    private $handle = null;

    private function __construct() {}

    /** @return array{0: array|WP_Error, 1: bool} The response, and whether it is certain that nothing was sent. */
    public static function post( string $url, array $args ): array {
        $watch = new self();
        $hooks = [
            'requests-requests.before_request' => 'limit_connecting',
            'requests-curl.before_send'        => 'curl_starts',
            'requests-curl.after_send'         => 'curl_ended',
            'requests-fsockopen.remote_socket' => 'socket_starts',
            'requests-fsockopen.before_send'   => 'socket_sends',
        ];
        foreach ( $hooks as $hook => $method ) {
            add_action( $hook, [ $watch, $method ], 10, 'limit_connecting' === $method ? 5 : 1 );
        }
        try {
            $response = wp_remote_post( $url, $args );
        } finally {
            foreach ( $hooks as $hook => $method ) {
                remove_action( $hook, [ $watch, $method ], 10 );
            }
            $watch->handle = null;
        }
        // A plugin may answer for WordPress or send more than one request: then all of them must have failed so.
        return [ $response, is_wp_error( $response ) && $watch->started > 0 && $watch->started === $watch->unsent ];
    }

    public function limit_connecting( &$url, &$headers, &$data, &$type, &$options ): void {
        $options['connect_timeout'] = self::CONNECT_SECONDS;
    }

    public function curl_starts( &$handle ): void {
        $this->started++;
        $this->handle = $handle;
    }

    public function curl_ended(): void {
        $error = $this->handle ? curl_errno( $this->handle ) : 0;
        if ( in_array( $error, self::NEVER_CONNECTED, true )
            || ( self::TIMED_OUT === $error && ! curl_getinfo( $this->handle, CURLINFO_CONNECT_TIME ) && ! curl_getinfo( $this->handle, CURLINFO_REQUEST_SIZE ) ) ) {
            $this->unsent++;
        }
        $this->handle = null;
    }

    /** Servers without cURL: about to connect. */
    public function socket_starts(): void {
        $this->started++;
        $this->unsent++;
    }

    /** Connected: what follows is sent. */
    public function socket_sends(): void {
        $this->unsent--;
    }
}
