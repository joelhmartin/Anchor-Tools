<?php
/**
 * Anchor Translate — turns segments into translations: from the phrase store first, else bought from the
 * Google Cloud Translation API.
 *
 * Money rules: characters are reserved in the ledger before each request; bought phrases are stored batch by
 * batch; and after any fault (request, response or storage) a breaker stops all buying, so a broken site
 * cannot pay for the same text on every view. Nothing logged here contains page text or the key.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Phrase_Buyer {

    const ENDPOINT = 'https://translation.googleapis.com/language/translate/v2';

    const BATCH_STRINGS = 100;
    /** Google's recommended request size. Also keeps a batch within what one day's cap can reserve. */
    const BATCH_CHARS = 5000;
    /** Request body. A single string that cannot fit is never sent. */
    const BATCH_BYTES = 90000;

    /** [ 'until' => int, 'step' => seconds, 'reason' => string ] */
    const BREAKER_OPTION = 'anchor_translate_breaker';
    const BREAKER_FIRST  = 300;
    const BREAKER_MAX    = 3600;

    private $source;
    private $blocked = false;
    /** @var array Wires whose bought translation did not fit their placeholders. */
    private $rejected = [];

    /** @param string $source Language of the site's own text; empty lets Google detect it. */
    public function __construct( string $source = '' ) {
        $this->source = $source;
    }

    /**
     * @param Anchor_Translate_Segment[] $segments   Under any keys.
     * @param bool                       $cache_only Use what is stored; never call Google.
     * @return array{found: array<int|string,string>, missing: array, blocked: bool}
     *         found: key => decoded output. missing: keys without a translation. A segment that is not
     *         translatable() is in neither: keep the original. blocked: something to buy was refused or
     *         buying stopped (cap, breaker, lock, no key, error). A string too large to ever buy is only
     *         missing, so it cannot block its page forever.
     */
    public function translate( array $segments, string $lang, bool $cache_only ): array {
        $this->blocked  = false;
        $this->rejected = [];

        $direct = [];
        $pieces = [];
        foreach ( $segments as $segment ) {
            if ( '' !== $segment->wire ) {
                $direct[ $segment->wire ] = $segment;
                continue;
            }
            foreach ( $segment->runs() as $run ) {
                $pieces[ $run->wire ] = $run;
            }
        }

        $have = $this->stored( $direct + $pieces, $lang );
        if ( ! $cache_only ) {
            $have += $this->buy( array_diff_key( $direct + $pieces, $have ), $lang );
            $have += $this->fall_back( array_intersect_key( $direct, $this->rejected ), $have, $lang );
        }

        $found   = [];
        $missing = [];
        foreach ( $segments as $key => $segment ) {
            if ( ! $segment->translatable() ) {
                continue;
            }
            $output = '' === $segment->wire
                ? $segment->assemble( $have )
                : ( isset( $have[ $segment->wire ] ) ? $segment->decode( $have[ $segment->wire ] ) : null );
            if ( null === $output ) {
                $missing[] = $key;
            } else {
                $found[ $key ] = $output;
            }
        }

        return [ 'found' => $found, 'missing' => $missing, 'blocked' => $this->blocked ];
    }

    /** Stored translations that still fit their segment. A row that does not is treated as not bought. */
    private function stored( array $wanted, string $lang ): array {
        if ( ! $wanted ) {
            return [];
        }
        $have = Anchor_Translate_Phrase_Store::get_many( array_map( 'strval', array_keys( $wanted ) ), $lang );
        foreach ( $have as $wire => $translation ) {
            if ( null === $wanted[ $wire ]->decode( $translation ) ) {
                unset( $have[ $wire ] );
            }
        }
        return $have;
    }

    /**
     * For sentences whose tags came back broken: buy their text runs, put them between the original tags and
     * store that under the sentence, so it is not bought again on the next view.
     */
    private function fall_back( array $segments, array $have, string $lang ): array {
        $runs = [];
        foreach ( $segments as $segment ) {
            foreach ( $segment->runs() as $run ) {
                $runs[ $run->wire ] = $run;
            }
        }
        $runs  = array_diff_key( $runs, $have );
        $have += $this->stored( $runs, $lang );
        $have += $this->buy( array_diff_key( $runs, $have ), $lang );

        $assembled = [];
        foreach ( $segments as $wire => $segment ) {
            $translation = $segment->assemble_wire( $have );
            if ( null !== $translation ) {
                $assembled[ $wire ] = $translation;
            }
        }
        if ( $assembled && Anchor_Translate_Phrase_Store::put_many( $assembled, $lang ) ) {
            $this->open_breaker( 'store' );
            $this->blocked = true;
        }
        return $assembled;
    }

    /**
     * @param Anchor_Translate_Segment[] $wanted wire => segment.
     * @return array wire => translation, for those bought and usable.
     */
    private function buy( array $wanted, string $lang ): array {
        $batches = $this->blocked ? [] : $this->batches( array_map( 'strval', array_keys( $wanted ) ), $lang );
        if ( ! $batches ) {
            return [];
        }

        $key = self::api_key();
        if ( '' === $key || ! Anchor_Translate_Schema::maybe_install() ) {
            $this->blocked = true;
            return [];
        }

        $probe = null !== self::breaker();
        if ( $probe && ! $this->claim_probe() ) {
            $this->blocked = true;
            return [];
        }

        $bought = [];
        try {
            foreach ( $batches as $batch ) {
                if ( ! $this->buy_batch( $batch, $wanted, $lang, $key, $bought ) ) {
                    $this->blocked = true;
                    break;
                }
            }
        } finally {
            if ( $probe ) {
                $this->release_probe();
            }
        }
        return $bought;
    }

    /**
     * Split into requests. Strings that could never be bought are left out: too big for a request body, or
     * longer than a whole day's cap with no warm pool to cover it.
     */
    private function batches( array $wires, string $lang ): array {
        $limit     = Anchor_Translate_Spend_Ledger::limit();
        $max_chars = $limit > 0 ? min( self::BATCH_CHARS, $limit ) : self::BATCH_CHARS;
        $envelope  = strlen( $this->body( [], $lang ) );

        $batches = [];
        $batch   = [];
        $chars   = 0;
        $bytes   = $envelope;
        foreach ( $wires as $wire ) {
            $length = mb_strlen( $wire, 'UTF-8' );
            $size   = strlen( (string) wp_json_encode( $wire, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) + 1;
            if ( $envelope + $size > self::BATCH_BYTES
                || ( $limit > 0 && $length > $limit && $length > Anchor_Translate_Spend_Ledger::warm_remaining() ) ) {
                continue;
            }
            if ( $batch && ( count( $batch ) >= self::BATCH_STRINGS || $chars + $length > $max_chars || $bytes + $size > self::BATCH_BYTES ) ) {
                $batches[] = $batch;
                $batch     = [];
                $chars     = 0;
                $bytes     = $envelope;
            }
            $batch[] = $wire;
            $chars  += $length;
            $bytes  += $size;
        }
        if ( $batch ) {
            $batches[] = $batch;
        }
        return $batches;
    }

    /** @return bool False when buying must stop. Translations already paid for are added to $bought either way. */
    private function buy_batch( array $batch, array $wanted, string $lang, string $key, array &$bought ): bool {
        $rows = $this->paid_request( $batch, $lang, $key );
        if ( is_wp_error( $rows ) ) {
            if ( 'anchor_translate_budget' !== $rows->get_error_code() ) {
                $this->open_breaker( $rows->get_error_data()['reason'] );
            }
            return false;
        }

        $store = [];
        foreach ( $batch as $index => $wire ) {
            $translation = $rows[ $index ];
            if ( null === $wanted[ $wire ]->decode( $translation ) ) {
                if ( ! $wanted[ $wire ]->is_leaf() ) {
                    $this->rejected[ $wire ] = true;
                    continue;
                }
                $translation = $wire; // Nothing came back for this text: keep the English rather than pay again.
            }
            $store[ $wire ] = $translation;
        }
        $bought += $store;

        if ( $store && Anchor_Translate_Phrase_Store::put_many( $store, $lang ) ) {
            $this->open_breaker( 'store' );
            return false;
        }
        delete_option( self::BREAKER_OPTION );
        return true;
    }

    /**
     * Reserve, send, and refund when Google did not bill (a 4xx).
     *
     * @return string[]|WP_Error Translations in the order of $texts.
     */
    private function paid_request( array $texts, string $lang, string $key ) {
        $chars = 0;
        foreach ( $texts as $text ) {
            $chars += mb_strlen( $text, 'UTF-8' );
        }
        $bucket = Anchor_Translate_Spend_Ledger::reserve( $chars );
        if ( null === $bucket ) {
            return new WP_Error( 'anchor_translate_budget', __( 'The character budget does not allow this request.', 'anchor-schema' ) );
        }

        $response = wp_remote_post( self::ENDPOINT, [
            'timeout'     => 25,
            'redirection' => 0,
            // In a header, not the URL, so it cannot show up in an error message or an access log.
            'headers'     => [ 'Content-Type' => 'application/json', 'X-Goog-Api-Key' => $key ],
            'body'        => $this->body( $texts, $lang ),
        ] );
        $status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
        self::log( 'translate:request', [ 'strings' => count( $texts ), 'characters' => $chars, 'status' => $status ] );

        if ( $status >= 400 && $status < 500 ) {
            Anchor_Translate_Spend_Ledger::refund( $chars, $bucket );
        }
        if ( is_wp_error( $response ) ) {
            return self::failure( 'transport', $response->get_error_message(), $key );
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $status < 200 || $status >= 300 ) {
            $message = $data['error']['message'] ?? '';
            return self::failure( 'http_' . $status, is_string( $message ) ? $message : '', $key );
        }

        $rows = $data['data']['translations'] ?? null;
        $out  = [];
        foreach ( is_array( $rows ) ? array_values( $rows ) : [] as $row ) {
            if ( is_string( $row['translatedText'] ?? null ) ) {
                $out[] = $row['translatedText'];
            }
        }
        return count( $out ) === count( $texts ) && count( $rows ) === count( $texts )
            ? $out
            : self::failure( 'bad_response', '', $key );
    }

    private static function failure( string $reason, string $detail, string $key ): WP_Error {
        $message = sprintf( /* translators: %s: short error code */ __( 'Google Translation request failed (%s).', 'anchor-schema' ), $reason );
        $detail  = str_replace( $key, '***', $detail );
        return new WP_Error( 'anchor_translate_request', trim( $message . ' ' . $detail ), [ 'reason' => $reason ] );
    }

    private function body( array $texts, string $lang ): string {
        $body = [ 'q' => array_values( $texts ), 'target' => $lang, 'format' => 'html' ];
        if ( '' !== $this->source ) {
            $body['source'] = $this->source;
        }
        return (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /**
     * A real request for the settings screen: ignores stored phrases and the breaker, is metered like any
     * other, and clears the breaker when it works. A failure does not open it.
     *
     * @return string|WP_Error
     */
    public function test_connection( string $source, string $target ) {
        $key = self::api_key();
        if ( '' === $key ) {
            return new WP_Error( 'anchor_translate_missing_key', __( 'Google Cloud API key is missing.', 'anchor-schema' ) );
        }
        if ( ! Anchor_Translate_Schema::maybe_install() ) {
            return new WP_Error( 'anchor_translate_not_ready', __( 'The translation tables could not be created.', 'anchor-schema' ) );
        }

        $this->source = $source;
        $rows         = $this->paid_request( [ 'Hello world' ], $target, $key );
        if ( is_wp_error( $rows ) ) {
            return $rows;
        }
        delete_option( self::BREAKER_OPTION );

        $text = html_entity_decode( $rows[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return '' !== $text ? $text : new WP_Error( 'anchor_translate_empty_test', __( 'Google Translation API returned an empty response.', 'anchor-schema' ) );
    }

    /**
     * @return array{until:int, step:int, reason:string, open:bool}|null Null when there has been no fault
     *         since the last success. 'open' false means the next purchase is the one trial.
     */
    public static function breaker(): ?array {
        $state = get_option( self::BREAKER_OPTION );
        if ( ! is_array( $state ) || ! isset( $state['until'], $state['step'], $state['reason'] ) ) {
            return null;
        }
        return $state + [ 'open' => $state['until'] > time() ];
    }

    private function open_breaker( string $reason ): void {
        $state = self::breaker();
        if ( $state && $state['open'] ) {
            return; // A request running alongside this one already counted the fault.
        }
        $step = $state ? min( self::BREAKER_MAX, 2 * (int) $state['step'] ) : self::BREAKER_FIRST;
        update_option( self::BREAKER_OPTION, [ 'until' => time() + $step, 'step' => $step, 'reason' => $reason ], false );
        self::log( 'translate:breaker', [ 'reason' => $reason, 'seconds' => $step ] );
    }

    /** MySQL lock name, per site. */
    public static function probe_lock(): string {
        global $wpdb;
        return 'anchor_translate_probe_' . md5( DB_NAME . $wpdb->prefix );
    }

    /** True when this request may make the one trial purchase of an expired breaker. */
    private function claim_probe(): bool {
        global $wpdb;
        if ( self::breaker()['open'] ?? false ) {
            return false;
        }
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::probe_lock() ) ) ) {
            return false;
        }
        // Someone may have tried, failed and let go since this request first read the option.
        wp_cache_delete( self::BREAKER_OPTION, 'options' );
        if ( self::breaker()['open'] ?? false ) {
            $this->release_probe();
            return false;
        }
        return true;
    }

    private function release_probe(): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::probe_lock() ) );
    }

    private static function api_key(): string {
        if ( ! class_exists( 'Anchor_Schema_Admin' ) ) {
            return '';
        }
        $options = get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
        return trim( (string) ( $options['google_api_key'] ?? '' ) );
    }

    private static function log( string $event, array $context ): void {
        if ( class_exists( 'Anchor_Schema_Logger' ) ) {
            Anchor_Schema_Logger::log( $event, $context );
        }
    }
}
