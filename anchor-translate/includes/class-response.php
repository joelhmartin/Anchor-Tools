<?php
/**
 * Anchor Translate — turns the finished English page into the response the visitor gets.
 *
 * WordPress renders the page as usual inside our output buffer. At the very start of shutdown the page is
 * translated and sent. Nothing that may be about one visitor is ever sent to Google: see cache_only().
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Response {

    /** Before anything else on shutdown; WordPress flushes all buffers at 1. */
    const PRIORITY = -1000;

    /** With buying blocked, a page with at least this share of its phrases stored is sent anyway. */
    const ENOUGH = 0.9;

    /** Cookies of a visitor the site may greet by name. */
    const PERSONAL_COOKIE = '#^(?:wordpress_(?:logged_in|sec)_|woocommerce_items_in_cart|wp_woocommerce_session_|wp-postpass_|comment_author_|' . Anchor_Translate_Private_Visit::COOKIE . '$)#';

    /** Larger output than this is not collected: a download, or a page beyond any memory limit. */
    const MAX_BYTES = 4194304;

    private $language;
    private $lock;
    private $translator;
    /** @var bool What the visitor sent, judged on arrival: plugins may tidy it away later. */
    private $personal;
    /** @var bool WordPress or a plugin called nocache_headers(). */
    private $nocache = false;
    /** @var bool We are calling it ourselves. */
    private static $own_nocache = false;
    /** @var bool Our buffer is still on the stack. */
    private $open = false;
    /** @var bool finish() is taking the buffer, so its callback has nothing to do. */
    private $taking = false;
    private $level  = 0;
    /** @var bool Too much output to be a page we can translate: it goes straight on. */
    private $passing = false;

    /** Create after Anchor_Translate_Request::boot(). */
    public function __construct( Anchor_Translate_Language $language, array $options ) {
        $this->language   = $language;
        $this->personal   = self::is_personal_request();
        $this->lock       = new Anchor_Translate_Page_Lock( $language->get_current(), Anchor_Translate_Request::url() );
        $buyer            = new Anchor_Translate_Phrase_Buyer( $language->get_default(), [ $this->lock, 'claim' ] );
        $this->translator = new Anchor_Translate_Page_Translator( $language, $buyer, $options );
        add_filter( 'nocache_headers', [ $this, 'note_nocache' ] );
    }

    /** Before WordPress 6.8 the headers it sends for private pages do not say so; the call itself does. */
    public function note_nocache( $headers ) {
        $this->nocache = $this->nocache || ! self::$own_nocache;
        return $headers;
    }

    public function start(): void {
        // Not flushable, so a theme that "flushes early" cannot send half a page untranslated. Removable,
        // because file downloads throw every buffer away.
        $this->open  = ob_start( [ $this, 'buffer_closed' ], self::MAX_BYTES, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_REMOVABLE );
        $this->level = ob_get_level();
        add_action( 'shutdown', [ $this, 'finish' ], self::PRIORITY );
    }

    /** Runs on shutdown, so also after a template or plugin that calls exit. */
    public function finish(): void {
        remove_action( 'shutdown', [ $this, 'finish' ], self::PRIORITY );
        while ( $this->open && ob_get_level() > $this->level ) {
            if ( ! @ob_end_flush() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
                return; // A buffer that cannot be closed: PHP closes it, then ours, after shutdown.
            }
        }
        if ( ! $this->open || $this->passing ) {
            Anchor_Translate_Request::restore();
            return;
        }
        $this->taking = true;
        $html         = (string) ob_get_clean();
        $net          = new Anchor_Translate_Safety_Net( $html, Anchor_Translate_Request::url() );
        $net->open();
        $out = $this->output( $html, false, ! headers_sent() );
        $net->close();
        echo $out; // phpcs:ignore WordPress.Security.EscapeOutput -- the page itself.
    }

    /**
     * Output callback: other code closed our buffer, or it is full. PHP forbids buffering in here, which an
     * HTTP request may use, so nothing is bought.
     */
    public function buffer_closed( string $html, int $phase ): string {
        if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
            $this->open = false;
        }
        if ( $this->taking ) {
            return $html;
        }
        if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
            // Thrown away for good: whatever is printed instead goes out in English under this address.
            if ( ! $this->open && ! headers_sent() ) {
                self::prevent_caching();
            }
            return $html;
        }
        if ( $this->passing || ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
            // A long download, or a page far too large to translate. Keep nothing in memory.
            if ( ! $this->passing && ! headers_sent() && $this->is_html() ) {
                self::prevent_caching();
            }
            $this->passing = true;
            return $html;
        }
        $this->personal = true;
        return $this->output( $html, true, false );
    }

    /**
     * Decide, send the headers that go with it and return the body.
     *
     * @param bool $closed_early Called from the output callback.
     */
    public function output( string $html, bool $closed_early, bool $can_redirect ): string {
        try {
            $result = $this->decide( (int) ( http_response_code() ?: 200 ), $this->content_type(), $html );
        } catch ( Throwable $e ) {
            $result = self::english( $html, $e );
        }
        $url = Anchor_Translate_Request::url();
        Anchor_Translate_Request::restore();

        if ( 'pass' === $result['action'] ) {
            return $html;
        }
        if ( ! headers_sent() ) {
            header_remove( 'Content-Length' );
        }
        if ( 'redirect' === $result['action'] && $can_redirect && ! $closed_early ) {
            Anchor_Translate_Redirects::send( $url );
            return '';
        }
        if ( $result['uncached'] ) {
            self::prevent_caching();
        }
        return $result['html'];
    }

    /**
     * @return array{action: 'pass'|'send'|'redirect', html: string, uncached: bool, missing: int}
     *         pass: not a page, leave it alone. redirect: send the visitor to the English page (html is what
     *         there is, for when it is too late to redirect).
     */
    public function decide( int $status, string $content_type, string $html ): array {
        if ( ! $this->is_page( $status, $content_type, $html ) ) {
            return [ 'action' => 'pass', 'html' => $html, 'uncached' => false, 'missing' => 0 ];
        }
        $cache_only = $status >= 400 || $this->cache_only();
        try {
            $page = $this->translator->translate( $html, $this->language->get_current(), $cache_only );
        } catch ( Throwable $e ) {
            return self::english( $html, $e );
        } finally {
            $this->lock->release();
        }
        if ( $page['failed'] ) {
            return self::english( $html );
        }

        $stored = $page['total'] - $page['missing'];
        $action = $page['blocked'] && $stored < self::ENOUGH * $page['total'] ? 'redirect' : 'send';
        // A page too English to be sent here keeps pointing at the English address, should it be sent after all.
        $out = 'send' === $action ? ( new Anchor_Translate_Seo( $this->language ) )->localize_head( $page['html'], $this->language->get_current() ) : $page['html'];
        return [
            'action'   => $action,
            'html'     => Anchor_Translate_Missing_Notice::fill( $out, $page['missing'] ),
            // Missing on an ordinary visit without a block is final: those phrases cannot be bought.
            'uncached' => $page['missing'] > 0 && ( $page['blocked'] || $cache_only ),
            'missing'  => $page['missing'],
        ];
    }

    /**
     * Whether this page may only use stored translations. True for anything that could hold something about
     * the visitor: the clients are medical and dental, and a name must never leave the site.
     */
    public function cache_only(): bool {
        if ( $this->looks_personal() ) {
            return true;
        }
        /**
         * Whether this page may hold something about the visitor, so that nothing on it is sent to Google.
         * For plugins that show personal content on an ordinary-looking URL. Only asked when nothing else marked
         * the page, so it can add protection but never take it away.
         *
         * @param bool $personal Default false.
         */
        return (bool) apply_filters( 'anchor_translate_is_personal', false );
    }

    private function looks_personal(): bool {
        return $this->personal || $this->nocache
            || self::is_personal_request()
            || is_user_logged_in()
            // A visitor's first request may start a session that says nothing yet, as some themes always do.
            || ( ! empty( $_SESSION ) && isset( $_COOKIE[ session_name() ] ) )
            || is_search() || is_404() || is_preview() || is_customize_preview()
            || $this->is_personal_response();
    }

    private static function is_personal_request(): bool {
        if ( ! Anchor_Translate_Request::is_read() || ! empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only looked at.
            return true;
        }
        foreach ( array_keys( $_COOKIE ) as $name ) {
            if ( LOGGED_IN_COOKIE === $name || preg_match( self::PERSONAL_COOKIE, (string) $name ) ) {
                return true;
            }
        }
        parse_str( (string) wp_parse_url( Anchor_Translate_Request::url(), PHP_URL_QUERY ), $args );
        foreach ( $args as $name => $value ) {
            $is_page_number = in_array( $name, [ 'page', 'paged' ], true ) && is_string( $value ) && ctype_digit( $value );
            if ( ! $is_page_number && ! in_array( (string) $name, Anchor_Translate_Language::TRACKING_PARAMS, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pages reached by a secret path (signed agreements, certificates) have no telling cookie or query arg,
     * but they are sent as private. So are pages that give the visitor a personal cookie.
     */
    private function is_personal_response(): bool {
        if ( preg_match( '/\bprivate\b/i', implode( ',', $this->header_values( 'cache-control' ) ) ) ) {
            return true;
        }
        foreach ( $this->header_values( 'set-cookie' ) as $cookie ) {
            if ( preg_match( self::PERSONAL_COOKIE, $cookie ) ) {
                return true;
            }
        }
        return false;
    }

    private function is_page( int $status, string $content_type, string $html ): bool {
        $start = ltrim( substr( $html, 0, 1000 ), "\xEF\xBB\xBF \t\r\n" );
        return $status < 500
            && ( $status < 300 || $status >= 400 )
            && $this->is_html( $content_type )
            && ! array_diff( array_map( 'strtolower', $this->header_values( 'content-encoding' ) ), [ 'identity' ] )
            // Plugins answer with JSON or plain text and forget to say so. Gzipped bytes end up here too.
            && ( '<' === substr( $start, 0, 1 ) || false !== stripos( $html, '<html' ) );
    }

    private function is_html( ?string $content_type = null ): bool {
        return 'text/html' === strtolower( trim( explode( ';', $content_type ?? $this->content_type() )[0] ) );
    }

    private function content_type(): string {
        // PHP adds its default only when it sends the headers.
        return $this->header_values( 'content-type' )[0] ?? (string) ini_get( 'default_mimetype' );
    }

    /** @return string[] */
    private function header_values( string $name ): array {
        $values = [];
        foreach ( $this->headers() as $header ) {
            [ $key, $value ] = explode( ':', $header, 2 ) + [ '', '' ];
            if ( 0 === strcasecmp( $name, trim( $key ) ) ) {
                $values[] = trim( $value );
            }
        }
        return $values;
    }

    /** @return string[] Response headers so far. */
    protected function headers(): array {
        return headers_list();
    }

    /** Something broke: the page as WordPress made it, and no cache may keep it under this address. */
    private static function english( string $html, ?Throwable $e = null ): array {
        if ( $e && class_exists( 'Anchor_Schema_Logger' ) ) {
            Anchor_Schema_Logger::log( 'translate:response', [ 'error' => get_class( $e ) ] );
        }
        return [ 'action' => 'send', 'html' => Anchor_Translate_Missing_Notice::fill( $html, 0 ), 'uncached' => true, 'missing' => 0 ];
    }

    /** For the host's cache, the browser and page-cache plugins, which look at the constant. */
    public static function prevent_caching(): void {
        self::$own_nocache = true;
        nocache_headers();
        self::$own_nocache = false;
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
    }
}
