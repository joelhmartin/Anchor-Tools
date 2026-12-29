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

    /** With buying blocked, a page with at least this share of its text stored is sent anyway. */
    const ENOUGH = 0.9;

    /** Cookies of a visitor the site may greet by name. */
    const PERSONAL_COOKIE = '#^(?:wordpress_(?:logged_in|sec)_|woocommerce_items_in_cart|wp_woocommerce_session_|wp-postpass_|comment_author_|' . Anchor_Translate_Private_Visit::COOKIE . '$)#';

    /** Larger output than this is not collected: a download, or a page beyond any memory limit. */
    const MAX_BYTES = 4194304;

    private $language;
    private $permit;
    private $translator;
    /** @var bool What the visitor sent, judged on arrival: plugins may tidy it away later. */
    private $personal;
    /** @var Anchor_Translate_Public_Page */
    private $public_page;
    private $snippets;
    /** @var bool Our buffer is still on the stack. */
    private $open = false;
    /** @var bool finish() is taking the buffer, so its callback has nothing to do. */
    private $taking = false;
    private $level  = 0;
    /** @var bool Too much output to be a page we can translate: it goes straight on. */
    private $passing = false;
    /** @var Anchor_Translate_Safety_Net|null While a page is being translated. */
    private $net = null;
    /** @var bool What is going straight on is a page to list as too large. */
    private $oversize = false;

    /** Create after Anchor_Translate_Request::boot(). */
    public function __construct( Anchor_Translate_Language $language, array $options ) {
        $this->language   = $language;
        $this->personal   = self::is_personal_request();
        $this->permit     = new Anchor_Translate_Buying_Permit( $language->get_current(), Anchor_Translate_Request::url() );
        $buyer            = new Anchor_Translate_Phrase_Buyer( $language->get_default(), [ $this->permit, 'claim' ] );
        $this->translator = new Anchor_Translate_Page_Translator( $language, $buyer, $options );
        $this->public_page = new Anchor_Translate_Public_Page();
        $this->snippets    = new Anchor_Translate_Snippets();
        $this->snippets->hook();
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
            if ( $this->oversize ) {
                Anchor_Translate_Large_Pages::note( Anchor_Translate_Request::url() );
            }
            Anchor_Translate_Request::restore();
            return;
        }
        $this->taking = true;
        $html         = (string) ob_get_clean();
        $this->net    = new Anchor_Translate_Safety_Net( $html, Anchor_Translate_Request::url() );
        $this->net->open();
        $out = $this->output( $html, false, ! headers_sent() );
        $this->net->close();
        echo $out; // phpcs:ignore WordPress.Security.EscapeOutput -- the page itself.
    }

    /**
     * Output callback: other code closed our buffer, or it is full. PHP forbids buffering in here, which an
     * HTTP request may use, so nothing is bought.
     */
    public function buffer_closed( string $html, int $phase ): string {
        if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
            $this->open = false;
            Anchor_Translate_Public_Page::define_deferred(); // A page cache around us looks now.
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
            if ( ! $this->passing ) {
                Anchor_Translate_Public_Page::define_deferred();
                $html = $this->first_of_too_much( $html );
            }
            $this->passing = true;
            return Anchor_Translate_Missing_Notice::fill( $html, 0 );
        }
        $this->personal = true;
        return $this->output( $html, true, false );
    }

    /**
     * The start of output too large to collect, head included. If it is a page it is an English fallback like any
     * other: uncached, and offering no translated addresses.
     */
    private function first_of_too_much( string $html ): string {
        $status = (int) ( http_response_code() ?: 200 );
        $page   = $this->is_page( $status, $this->content_type(), $html );
        // Judged before our own no-cache headers, which would make any page look private. As in decide(), an
        // error page or a personal one is not one to list.
        $this->oversize = $page && $status < 400 && ! $this->cache_only();
        if ( ! headers_sent() && $this->is_html() ) {
            header_remove( 'Content-Length' );
            self::prevent_caching();
        }
        return $page ? Anchor_Translate_Seo::without_block( $html ) : $html;
    }

    /**
     * Decide, send the headers that go with it and return the body.
     *
     * @param bool $closed_early Called from the output callback.
     */
    public function output( string $html, bool $closed_early, bool $can_redirect ): string {
        try {
            $status = $this->net ? $this->net->status() : (int) ( http_response_code() ?: 200 );
            $result = $this->decide( $status, $this->content_type(), $html );
        } catch ( Throwable $e ) {
            $result = $this->english( $html, $e );
        }
        if ( $this->net ) {
            $this->net->withdraw();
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
        } elseif ( ! empty( $result['private'] ) && $status < 400 ) {
            // The host may know the English address of a private page (/account/) and not this one.
            Anchor_Translate_Public_Page::refuse_every_cache();
        }
        return $result['html'];
    }

    /**
     * @return array{action: 'pass'|'send'|'redirect', html: string, uncached: bool, missing: int, private?: bool}
     *         pass: not a page, leave it alone. redirect: send the visitor to the English page (html is what
     *         there is, for when it is too late to redirect).
     */
    public function decide( int $status, string $content_type, string $html ): array {
        if ( ! $this->is_page( $status, $content_type, $html ) ) {
            return [ 'action' => 'pass', 'html' => $html, 'uncached' => false, 'missing' => 0 ];
        }
        $cache_only = $status >= 400 || $this->cache_only();
        try {
            $page = $this->translator->translate( $html, $this->language->get_current(), $cache_only, $this->snippets );
        } catch ( Throwable $e ) {
            return $this->english( $html, $e );
        } finally {
            $this->permit->release();
        }
        if ( $page['failed'] ) {
            if ( ! empty( $page['too_large'] ) && ! $cache_only ) {
                Anchor_Translate_Large_Pages::note( Anchor_Translate_Request::url() );
            }
            return $this->english( $html );
        }

        $english = $page['stored_share'] < self::ENOUGH;
        $action  = $page['blocked'] && $english ? 'redirect' : 'send';
        $seo     = new Anchor_Translate_Seo( $this->language );
        // Mostly English for want of buying, sent here or not: it must not pass for the translated page.
        $out = $english && ( $page['blocked'] || $cache_only )
            ? $seo->disown( $page['html'], $html )
            : $seo->localize_head( $page['html'], $this->language->get_current() );
        $private = ! $this->public_page->may_be_bought( $this->headers() );
        if ( $private ) {
            // It may have turned private after its head was printed. (A visitor's own cookies do not count: the
            // page is still public.)
            $out = Anchor_Translate_Seo::without_block( $out );
        }
        return [
            'action'   => $action,
            'html'     => Anchor_Translate_Missing_Notice::fill( $out, $page['missing'] ),
            // Missing on an ordinary visit without a block is final: those phrases cannot be bought.
            'uncached' => $page['missing'] > 0 && ( $page['blocked'] || $cache_only ),
            'missing'  => $page['missing'],
            'private'  => $private,
        ];
    }

    /**
     * Whether this page may only use stored translations. True for anything that could hold something about
     * the visitor: the clients are medical and dental, and a name must never leave the site.
     */
    public function cache_only(): bool {
        return $this->looks_personal() || ! $this->public_page->may_be_bought( $this->headers() );
    }

    /** What is personal about this visit, whatever the page. */
    private function looks_personal(): bool {
        return $this->personal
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
            if ( ! Anchor_Translate_Public_Page::is_content_arg( $name, $value ) && ! in_array( (string) $name, Anchor_Translate_Language::TRACKING_PARAMS, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * A page that gives the visitor a personal cookie is about that visitor. (Pages sent as private are the
     * page's own matter: see Anchor_Translate_Public_Page.)
     */
    private function is_personal_response(): bool {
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

    /** @return string[] The page's response headers so far. */
    protected function headers(): array {
        return $this->net ? $this->net->headers() : headers_list();
    }

    /** Something broke: the page as WordPress made it, and no cache may keep it under this address. */
    private function english( string $html, ?Throwable $e = null ): array {
        if ( $e && class_exists( 'Anchor_Schema_Logger' ) ) {
            Anchor_Schema_Logger::log( 'translate:response', [ 'error' => get_class( $e ) ] );
        }
        try {
            // It must not offer translated addresses when it is not one itself.
            $html = ( new Anchor_Translate_Seo( $this->language ) )->disown( $html, $html );
        } catch ( Throwable $failed ) {
            unset( $failed ); // The page as it is beats no page.
        }
        return [ 'action' => 'send', 'html' => Anchor_Translate_Missing_Notice::fill( $html, 0 ), 'uncached' => true, 'missing' => 0 ];
    }

    /** For the host's cache, the browser and page-cache plugins, which look at the constant. */
    public static function prevent_caching(): void {
        Anchor_Translate_Public_Page::send_own_no_cache();
    }
}
