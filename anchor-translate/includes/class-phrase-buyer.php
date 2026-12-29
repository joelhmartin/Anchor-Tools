<?php
/**
 * Anchor Translate — turns segments into translations: from the phrase store first, else bought from the
 * Google Cloud Translation API.
 *
 * Money rules: characters are reserved in the ledger before each request; bought phrases are stored batch by
 * batch; and after any fault (request, response or storage) a breaker (Anchor_Translate_Breaker) stops buying, so a
 * broken site cannot pay for the same text on every view. Nothing logged here contains page text or the key.
 *
 * Time rules: this runs while a visitor waits and keeps a PHP worker busy, so there is a limit to how long one page
 * view may go on buying. What was bought by then is kept, and the next visit continues.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Phrase_Buyer {

    const ENDPOINT = 'https://translation.googleapis.com/language/translate/v2';

    const BATCH_STRINGS = 100;
    /** Google's recommended request size. Also keeps a batch within what one day's cap can reserve. */
    const BATCH_CHARS = 5000;
    /** Request body. A single string that cannot fit is never sent. */
    const BATCH_BYTES = 90000;

    /** Seconds one page view may spend buying, all requests together. */
    const PAGE_SECONDS = 8;
    /** Seconds for one request at most. */
    const REQUEST_SECONDS = 6;
    /** No further request is started with less than this left: Google would be billing for an answer nobody reads. */
    const LAST_START = 2;

    /** Seconds the settings screen's test may take, all languages together. */
    const TEST_SECONDS = 20;
    /** What the test buys in each language. */
    const TEST_PHRASE = 'Hello world';

    /** Reasons in Google's older error format that are about the key or the account, never about the language. */
    const ACCOUNT_REASONS = [
        'keyinvalid', 'keyexpired', 'accessnotconfigured', 'forbidden', 'iprefererblocked', 'billingnotenabled',
        'dailylimitexceeded', 'dailylimitexceededunreg', 'ratelimitexceeded', 'ratelimitexceededunreg',
        'userratelimitexceeded', 'userratelimitexceededunreg', 'quotaexceeded', 'servicelimitexceeded',
        'variabletermlimitexceeded',
    ];

    private $source;
    /** @var callable|null */
    private $may_buy;
    private $blocked = false;
    /** @var array Sentence wires whose bought translation did not fit: only their text runs are bought. */
    private $rejected = [];
    /** @var array wire => translation usable in this call. */
    private $have = [];
    /** @var array|null The one attempt a translate() call makes: key, target, start time, both breakers. */
    private $attempt = null;
    /** @var float Seconds spent buying by earlier calls. */
    private $used = 0.0;
    /** @var float The longest request so far, in seconds. */
    private $longest = 0.0;
    /** @var float|null Seconds this object may buy for. Null until the first purchase. */
    private $allowed = null;

    /**
     * One object serves one page view.
     *
     * @param string        $source  Language of the site's own text; empty lets Google detect it.
     * @param callable|null $may_buy Asked once per translate() call, just before its first paid request. False
     *                               counts as blocked.
     */
    public function __construct( string $source = '', ?callable $may_buy = null ) {
        $this->source  = $source;
        $this->may_buy = $may_buy;
    }

    /**
     * @param Anchor_Translate_Segment[] $segments   Under any keys.
     * @param bool                       $cache_only Use what is stored; never call Google.
     * @param Anchor_Translate_Segment[] $after      Under other keys: bought in the same requests, but only once all of
     *                                               $segments has had its turn.
     * @return array{found: array<int|string,string>, missing: array, blocked: bool}
     *         found: key => decoded output. missing: keys without a translation. A segment that is not
     *         translatable() is in neither: keep the original. blocked: something to buy was refused or
     *         buying stopped (cap, breaker, lock, time, no key, unknown language, error). A string too large to
     *         ever buy is only missing, so it cannot block its page forever.
     */
    public function translate( array $segments, string $lang, bool $cache_only, array $after = [] ): array {
        $this->blocked  = false;
        $this->rejected = [];
        $this->have     = [];

        [ $direct, $pieces ]             = self::to_buy( $segments );
        [ $direct_after, $pieces_after ] = self::to_buy( $after );
        $wanted                          = $direct + $pieces + $direct_after + $pieces_after;

        $this->have = $this->stored( $wanted, $lang );
        $rejected   = $this->rejected;
        try {
            // Sentences rejected earlier come first: that finishes what was already paid for.
            $this->fall_back( array_intersect_key( $direct, $this->rejected ), $lang, $cache_only );
            if ( ! $cache_only ) {
                $this->buy( array_diff_key( $wanted, $this->have, $this->rejected ), $lang );
            }
            $this->fall_back( array_diff_key( array_intersect_key( $direct_after, $rejected ), $direct ), $lang, $cache_only );
        } finally {
            $this->end_attempt();
        }
        $have = $this->have;

        $found   = [];
        $missing = [];
        foreach ( $segments + $after as $key => $segment ) {
            Anchor_Translate_Memory::check();
            if ( ! $segment->translatable() ) {
                continue;
            }
            $output = '' === $segment->wire
                ? $segment->assemble( $have )
                : ( isset( $have[ $segment->wire ] ) ? $segment->decode( $have[ $segment->wire ], $lang ) : null );
            if ( null === $output ) {
                $missing[] = $key;
            } else {
                $found[ $key ] = $output;
            }
        }

        return [ 'found' => $found, 'missing' => $missing, 'blocked' => $this->blocked ];
    }

    /** @return array [ wire => sentence bought whole, wire => text run of a sentence that cannot be ]. */
    private static function to_buy( array $segments ): array {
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
        return [ $direct, $pieces ];
    }

    /**
     * Stored translations that still fit their segment. A sentence marked as rejected is noted; any other
     * row that does not fit is treated as not bought.
     */
    private function stored( array $wanted, string $lang ): array {
        if ( ! $wanted ) {
            return [];
        }
        $have = Anchor_Translate_Phrase_Store::get_many( array_map( 'strval', array_keys( $wanted ) ), $lang );
        foreach ( $have as $wire => $translation ) {
            Anchor_Translate_Memory::check();
            if ( null !== $wanted[ $wire ]->decode( $translation ) ) {
                continue;
            }
            if ( Anchor_Translate_Segment::REJECTED === $translation ) {
                $this->rejected[ $wire ] = true;
            }
            unset( $have[ $wire ] );
        }
        return $have;
    }

    /**
     * For sentences whose tags came back broken: buy their text runs (unless $cache_only), put them between
     * the original tags and store that under the sentence in place of its rejection.
     */
    private function fall_back( array $sentences, string $lang, bool $cache_only ): void {
        if ( ! $sentences ) {
            return;
        }
        $runs = [];
        foreach ( $sentences as $sentence ) {
            foreach ( $sentence->runs() as $run ) {
                $runs[ $run->wire ] = $run;
            }
        }
        $this->have += $this->stored( array_diff_key( $runs, $this->have ), $lang );
        if ( ! $cache_only ) {
            $this->buy( array_diff_key( $runs, $this->have ), $lang );
        }

        $assembled = [];
        foreach ( $sentences as $wire => $sentence ) {
            $translation = $sentence->assemble_wire( $this->have );
            if ( null !== $translation && null !== $sentence->decode( $translation ) ) {
                $assembled[ $wire ] = $translation;
            }
        }
        $this->have += $assembled;
        if ( ! $cache_only && $assembled && Anchor_Translate_Phrase_Store::put_many( $assembled, $lang ) ) {
            $this->fault( 'store' );
        }
    }

    /**
     * Buy, store and add to $this->have, batch by batch, until something refuses.
     *
     * @param Anchor_Translate_Segment[] $wanted wire => segment.
     */
    private function buy( array $wanted, string $lang ): void {
        $batches = $this->blocked ? [] : $this->batches( array_map( 'strval', array_keys( $wanted ) ), $lang );
        $first   = null === $this->attempt;
        if ( ! $batches || ! $this->begin_attempt( $lang ) ) {
            return;
        }
        if ( $first ) {
            $this->reread( $wanted, $lang );
        }
        foreach ( $batches as $batch ) {
            Anchor_Translate_Memory::check();
            if ( $this->blocked || $this->attempt['site']->is_open() || $this->attempt['language']->is_open() ) {
                $this->blocked = true;
                return;
            }
            // A run bought by an earlier batch's fallback may be waiting in this one: never send it twice.
            $batch = array_values( array_filter( $batch, function ( $wire ) {
                return ! isset( $this->have[ $wire ] ) && ! isset( $this->rejected[ $wire ] );
            } ) );
            if ( $batch ) {
                $this->buy_batch( $batch, $wanted, $lang );
            }
        }
    }

    /**
     * Another request may have bought the same page between our first look and being allowed to buy: use what
     * it stored instead of paying again.
     */
    private function reread( array $wanted, string $lang ): void {
        $known       = $this->rejected;
        $this->have += $this->stored( $wanted, $lang );
        $this->fall_back( array_intersect_key( $wanted, array_diff_key( $this->rejected, $known ) ), $lang, false );
    }

    /**
     * One translate() call is one attempt as far as the breakers are concerned: only end_attempt() may clear them.
     *
     * @return bool False when nothing may be bought.
     */
    private function begin_attempt( string $lang ): bool {
        if ( $this->attempt ) {
            return true;
        }
        $this->blocked = true;
        $started       = microtime( true );
        $key           = self::api_key();
        $target        = Anchor_Translate_Target_Codes::canonical( $lang );
        if ( '' === $key || null === $target || ! Anchor_Translate_Schema::maybe_install() ) {
            return false;
        }
        $site     = new Anchor_Translate_Breaker();
        $language = new Anchor_Translate_Breaker( $target );
        if ( ! $site->enter() ) {
            return false;
        }
        if ( ! $language->enter() ) {
            $site->leave( false );
            return false;
        }
        if ( $this->may_buy && ! ( $this->may_buy )() ) {
            $language->leave( false );
            $site->leave( false );
            return false;
        }
        $this->attempt = [ 'key' => $key, 'target' => $target, 'site' => $site, 'language' => $language, 'started' => $started, 'succeeded' => false ];
        $this->blocked = false;
        return true;
    }

    private function end_attempt(): void {
        $attempt       = $this->attempt;
        $this->attempt = null;
        if ( $attempt ) {
            $this->used += microtime( true ) - $attempt['started'];
            $attempt['language']->leave( $attempt['succeeded'] );
            $attempt['site']->leave( $attempt['succeeded'] );
        }
    }

    /** Stop buying and pause: this language only, or everything. */
    private function fault( string $reason, bool $language_only = false ): void {
        $this->blocked = true;
        // Storing can also fail without a purchase, when there is no attempt.
        $breaker = $this->attempt[ $language_only ? 'language' : 'site' ] ?? new Anchor_Translate_Breaker();
        $breaker->open( $reason );
    }

    /** Seconds left to buy in. */
    private function time_left(): float {
        if ( null === $this->allowed ) {
            /**
             * Seconds one page view may spend buying translations while the visitor waits.
             *
             * @param float $seconds Default 8. At least 1.
             */
            $this->allowed = max( 1.0, (float) apply_filters( 'anchor_translate_buying_seconds', self::PAGE_SECONDS ) );
        }
        return $this->allowed - $this->used - ( $this->attempt ? microtime( true ) - $this->attempt['started'] : 0 );
    }

    /**
     * Whether there is time for another request. The first one always gets its chance, so every visit makes progress;
     * a later one is only started when it can be expected to finish, going by the slowest so far.
     */
    private function has_time(): bool {
        return ! $this->longest || $this->time_left() >= max( self::LAST_START, 1.5 * $this->longest );
    }

    /**
     * Split into requests. Strings that could never be bought are left out: too big for a request body, or
     * longer than a whole day's cap with no warm pool to cover it.
     */
    private function batches( array $wires, string $lang ): array {
        $limit     = Anchor_Translate_Spend_Ledger::limit();
        $max_chars = $limit > 0 ? min( self::BATCH_CHARS, $limit ) : self::BATCH_CHARS;
        $envelope  = strlen( $this->body( [], (string) Anchor_Translate_Target_Codes::canonical( $lang ) ) );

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

    private function buy_batch( array $batch, array $wanted, string $lang ): void {
        if ( ! $this->has_time() ) {
            $this->blocked = true;
            return;
        }
        $rows = $this->paid_request( $batch, $this->attempt['target'], $this->attempt['key'] );
        if ( is_wp_error( $rows ) ) {
            if ( 'anchor_translate_budget' !== $rows->get_error_code() ) {
                $this->fault( $rows->get_error_data()['reason'], $rows->get_error_data()['language_only'] );
                return;
            }
            // Buy the part that still fits, then stop. Only now is the ledger read, so this costs nothing
            // while there is room.
            $fits = $this->affordable( $batch );
            if ( $fits && count( $fits ) < count( $batch ) ) {
                $this->buy_batch( $fits, $wanted, $lang );
            }
            $this->blocked = true;
            return;
        }
        $this->attempt['succeeded'] = true;

        $store     = [];
        $sentences = [];
        foreach ( $batch as $index => $wire ) {
            $translation = $rows[ $index ];
            if ( null === $wanted[ $wire ]->decode( $translation ) ) {
                if ( ! $wanted[ $wire ]->is_leaf() ) {
                    $sentences[ $wire ]      = $wanted[ $wire ];
                    $this->rejected[ $wire ] = true;
                    $store[ $wire ]          = Anchor_Translate_Segment::REJECTED;
                    continue;
                }
                $translation = $wire; // Nothing came back for this text: keep the English rather than pay again.
            }
            $store[ $wire ]      = $translation;
            $this->have[ $wire ] = $translation;
        }

        if ( Anchor_Translate_Phrase_Store::put_many( $store, $lang ) ) {
            $this->fault( 'store' );
        }
        // Straight away, so a later refusal or fault cannot leave these sentences without their runs.
        $this->fall_back( $sentences, $lang, false );
    }

    /** The strings of a refused batch that one bucket can still take, in order. */
    private function affordable( array $batch ): array {
        $room = max(
            Anchor_Translate_Spend_Ledger::limit() - Anchor_Translate_Spend_Ledger::spent_today(),
            Anchor_Translate_Spend_Ledger::warm_remaining()
        );
        $fits = [];
        foreach ( $batch as $wire ) {
            $length = mb_strlen( $wire, 'UTF-8' );
            if ( $length <= $room ) {
                $fits[] = $wire;
                $room  -= $length;
            }
        }
        return $fits;
    }

    /**
     * Reserve, send, and refund when Google did not bill: a 4xx, or no connection to it.
     *
     * @return string[]|WP_Error Translations in the order of $texts.
     */
    private function paid_request( array $texts, string $target, string $key ) {
        $chars = 0;
        foreach ( $texts as $text ) {
            $chars += mb_strlen( $text, 'UTF-8' );
        }
        $bucket = Anchor_Translate_Spend_Ledger::reserve( $chars );
        if ( null === $bucket ) {
            return new WP_Error( 'anchor_translate_budget', __( 'The character budget does not allow this request.', 'anchor-schema' ) );
        }

        $started = microtime( true );
        [ $response, $unsent ] = Anchor_Translate_Connection::post( self::ENDPOINT, [
            'timeout'     => min( (float) self::REQUEST_SECONDS, max( 1.0, $this->time_left() ) ),
            'redirection' => 0,
            // In a header, not the URL, so it cannot show up in an error message or an access log.
            'headers'     => [ 'Content-Type' => 'application/json', 'X-Goog-Api-Key' => $key ],
            'body'        => $this->body( $texts, $target ),
        ] );
        $this->longest = max( $this->longest, microtime( true ) - $started );
        $status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
        self::log( 'translate:request', [ 'strings' => count( $texts ), 'characters' => $chars, 'status' => $status ] );

        // Anything else that went wrong, a request given up on included, may have been billed: it stays counted.
        if ( $unsent || ( $status >= 400 && $status < 500 ) ) {
            Anchor_Translate_Spend_Ledger::refund( $chars, $bucket );
        }
        if ( is_wp_error( $response ) ) {
            return self::failure( 'transport', $response->get_error_message(), $key );
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $status < 200 || $status >= 300 ) {
            $message = $data['error']['message'] ?? '';
            return self::failure( 'http_' . $status, is_string( $message ) ? $message : '', $key, 400 === $status && ! self::is_about_account( $data['error'] ?? [] ) );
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

    /**
     * Whether a 400 is about the key or the account, and so concerns every language. Google says so in one of:
     * - error.details[], ErrorInfo of the domain "googleapis.com": its reasons (API_KEY_INVALID, BILLING_DISABLED,
     *   ...) are all about the caller. https://github.com/googleapis/googleapis/blob/master/google/api/error_reason.proto
     * - error.errors[].reason, the older format: keyInvalid, keyExpired.
     *   https://developers.google.com/webmaster-tools/v1/errors
     * - the message only: v2 has answered a wrong key with the reason "badRequest" and "API key not valid."
     */
    private static function is_about_account( $error ): bool {
        $error = is_array( $error ) ? $error : [];
        foreach ( is_array( $error['details'] ?? null ) ? $error['details'] : [] as $detail ) {
            if ( 'googleapis.com' === ( $detail['domain'] ?? '' ) && ! empty( $detail['reason'] ) ) {
                return true;
            }
        }
        foreach ( is_array( $error['errors'] ?? null ) ? $error['errors'] : [] as $one ) {
            if ( is_string( $one['reason'] ?? null ) && in_array( strtolower( $one['reason'] ), self::ACCOUNT_REASONS, true ) ) {
                return true;
            }
        }
        return is_string( $error['message'] ?? null ) && preg_match( '/\bAPI[ _]?key\b/i', $error['message'] );
    }

    private static function failure( string $reason, string $detail, string $key, bool $language_only = false ): WP_Error {
        $message = sprintf( /* translators: %s: short error code */ __( 'Google Translation request failed (%s).', 'anchor-schema' ), $reason );
        $detail  = str_replace( $key, '***', $detail );
        return new WP_Error( 'anchor_translate_request', trim( $message . ' ' . $detail ), [ 'reason' => $reason, 'language_only' => $language_only ] );
    }

    private function body( array $texts, string $target ): string {
        $body   = [ 'q' => array_values( $texts ), 'target' => $target, 'format' => 'html' ];
        $source = Anchor_Translate_Target_Codes::canonical( $this->source );
        if ( null !== $source ) { // One Google does not know would fail every request; without it Google detects.
            $body['source'] = $source;
        }
        return (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    /**
     * A real request in each language for the settings screen: ignores stored phrases and pauses, and is metered like
     * any other. Lifts a language's pause when that language works, and the site's when any does and nothing is wrong
     * with the account. A failure pauses nothing. After a failure that concerns every language the rest are left out.
     *
     * @param string[] $targets Language codes.
     * @return array<string, string|WP_Error> code => translation. A code that was not tried is absent.
     */
    public function test( array $targets ): array {
        $key = self::api_key();
        if ( '' === $key ) {
            return array_fill_keys( array_slice( $targets, 0, 1 ), new WP_Error( 'anchor_translate_missing_key', __( 'Google Cloud API key is missing.', 'anchor-schema' ) ) );
        }
        if ( ! Anchor_Translate_Schema::maybe_install( true ) ) {
            return array_fill_keys( array_slice( $targets, 0, 1 ), new WP_Error( 'anchor_translate_not_ready', __( 'The translation tables could not be created.', 'anchor-schema' ) ) );
        }
        $this->allowed = self::TEST_SECONDS;
        $results       = [];
        $worked        = null;
        foreach ( $targets as $code ) {
            $target = Anchor_Translate_Target_Codes::canonical( $code );
            if ( null === $target ) {
                $results[ $code ] = new WP_Error( 'anchor_translate_unknown_code', Anchor_Translate_Target_Codes::explain( $code ) );
                continue;
            }
            if ( ! $this->has_time() ) {
                break;
            }
            $started     = microtime( true );
            $rows        = $this->paid_request( [ self::TEST_PHRASE ], $target, $key );
            $this->used += microtime( true ) - $started;
            if ( is_wp_error( $rows ) ) {
                $results[ $code ] = $rows;
                if ( 'anchor_translate_budget' === $rows->get_error_code() ) {
                    break; // Our own limit: what worked before it still counts.
                }
                if ( empty( $rows->get_error_data()['language_only'] ) ) {
                    return $results;
                }
                continue;
            }
            $text             = html_entity_decode( $rows[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            $results[ $code ] = '' !== $text ? $text : new WP_Error( 'anchor_translate_empty_test', __( 'Google Translation API returned an empty response.', 'anchor-schema' ) );
            if ( '' !== $text ) {
                delete_option( Anchor_Translate_Breaker::option( $target ) );
                $worked = [ $code => $rows[0] ];
            }
        }
        $paused = Anchor_Translate_Breaker::state();
        // Google answering does not prove that translations can be saved again: try that too.
        if ( $worked && $paused && ( 'store' !== $paused['reason'] || ! Anchor_Translate_Phrase_Store::put_many( [ self::TEST_PHRASE => reset( $worked ) ], (string) key( $worked ) ) ) ) {
            delete_option( Anchor_Translate_Breaker::option() );
        }
        return $results;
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
