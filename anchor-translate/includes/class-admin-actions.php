<?php
/**
 * Anchor Translate — the settings screen's buttons.
 *
 * Each is a POST to admin-post.php. The result is kept for the one person who pressed it and shown on the screen
 * after the redirect; nothing shown is ever read from the address. What cannot be undone or costs money takes a
 * second step: the button asks to be clicked again, and without JavaScript the screen asks.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Admin_Actions {

    const TEST    = 'anchor_translate_test_api';
    const CLEANUP = 'anchor_translate_deactivate_cleanup';
    const REFILL  = 'anchor_translate_refill';

    /** Transient prefix, followed by the user ID. */
    const NOTICE = 'anchor_translate_notice_';

    public function hook(): void {
        add_action( 'admin_post_' . self::TEST, [ $this, 'test_api' ] );
        add_action( 'admin_post_' . self::CLEANUP, [ $this, 'deactivate_cleanup' ] );
        add_action( 'admin_post_' . self::REFILL, [ $this, 'refill' ] );
    }

    /**
     * A button as its own form. With $armed the first click only changes the label to it.
     * $confirmed: this button is itself the second step.
     */
    public static function button( string $action, string $label, string $armed = '', bool $confirmed = false ): void {
        printf( '<form method="post" action="%s" class="at-action">', esc_url( admin_url( 'admin-post.php' ) ) );
        printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $action ) );
        printf( '<input type="hidden" name="_wpnonce" value="%s" />', esc_attr( wp_create_nonce( $action ) ) );
        if ( $armed || $confirmed ) {
            printf( '<input type="hidden" name="confirmed" value="%d" />', (int) $confirmed );
        }
        printf( '<button type="submit" class="button"%s>%s</button>', $armed ? ' data-armed="' . esc_attr( $armed ) . '"' : '', esc_html( $label ) );
        if ( $armed ) {
            echo '<span class="screen-reader-text" aria-live="polite"></span>';
        }
        echo '</form>';
    }

    /** Show, once, what the last button did. */
    public static function print_notice(): void {
        $key    = self::NOTICE . get_current_user_id();
        $notice = get_transient( $key );
        if ( ! is_array( $notice ) ) {
            return;
        }
        delete_transient( $key );
        $confirm = 'confirm' === $notice['type'];
        printf( '<div class="notice notice-%s inline at-result"><p>%s</p>', esc_attr( $confirm ? 'warning' : $notice['type'] ), esc_html( $notice['message'] ) );
        if ( $confirm ) {
            self::button( $notice['action'], $notice['label'], '', true );
            echo '<p></p>';
        }
        echo '</div>';
    }

    /** One request per language, so that a code Google refuses shows up beside those that work. */
    public function test_api(): void {
        $this->authorise( self::TEST );

        $language = new Anchor_Translate_Language( Anchor_Translate_Module::options() );
        $default  = $language->get_default();
        $targets  = $language->get_non_default_codes() ?: [ 'es' === $default ? 'en' : 'es' ];
        $before   = self::pauses( $targets );
        $results  = ( new Anchor_Translate_Phrase_Buyer( $default ) )->test( $targets );
        $after    = self::pauses( $targets );

        $works    = [];
        $problems = [];
        foreach ( $results as $code => $result ) {
            if ( ! is_wp_error( $result ) ) {
                $works[] = $code . ': ' . $result;
            } elseif ( ! empty( $result->get_error_data()['language_only'] ) ) {
                /* translators: 1: language code, 2: what is wrong */
                $problems[] = sprintf( __( '%1$s does not work: %2$s', 'anchor-schema' ), $code, self::explain( $result ) );
            } elseif ( 'anchor_translate_unknown_code' === $result->get_error_code() ) {
                $problems[] = $result->get_error_message();
            } else {
                $problems[] = self::explain( $result );
            }
        }
        $message = [];
        if ( $works ) {
            /* translators: %s: list such as "es: Hola Mundo; fr: Bonjour le monde" */
            $message[] = sprintf( $problems ? __( 'These languages work: %s.', 'anchor-schema' ) : __( 'It works. Google translated “Hello world” into %s.', 'anchor-schema' ), implode( '; ', $works ) );
        }
        $message = array_merge( $message, $problems );
        $untried = array_diff( $targets, array_map( 'strval', array_keys( $results ) ) );
        if ( $untried ) {
            /* translators: %s: language codes */
            $message[] = sprintf( __( 'Not tested: %s.', 'anchor-schema' ), implode( ', ', $untried ) );
        }
        $this->finish( $problems || $untried ? 'error' : 'success', implode( ' ', array_merge( $message, self::pause_news( $before, $after ) ) ) );
    }

    /** @return array<string, array> Language code, or '' for the whole site => pause. */
    private static function pauses( array $codes ): array {
        $pauses = [ '' => Anchor_Translate_Breaker::state() ];
        foreach ( $codes as $code ) {
            $target          = Anchor_Translate_Target_Codes::canonical( $code );
            $pauses[ $code ] = null === $target ? null : Anchor_Translate_Breaker::state( $target );
        }
        return array_filter( $pauses );
    }

    /** @return string[] Which pauses the test lifted, and which are still on. */
    private static function pause_news( array $before, array $after ): array {
        $news   = [];
        $lifted = array_diff_key( $before, $after );
        if ( isset( $lifted[''] ) ) {
            $news[] = __( 'Translation was paused; the pause has been lifted.', 'anchor-schema' );
            unset( $lifted[''] );
        }
        if ( $lifted ) {
            /* translators: %s: language codes */
            $news[] = sprintf( __( 'The pause has been lifted for: %s.', 'anchor-schema' ), implode( ', ', array_keys( $lifted ) ) );
        }
        foreach ( $after as $code => $pause ) {
            if ( $pause['open'] ) {
                $until  = Anchor_Translate_Status_Panel::when( $pause['until'] );
                $news[] = '' === $code
                    /* translators: %s: date and time */
                    ? sprintf( __( 'Translation is also paused until %s.', 'anchor-schema' ), $until )
                    /* translators: 1: language code, 2: date and time */
                    : sprintf( __( '%1$s is paused until %2$s.', 'anchor-schema' ), $code, $until );
            }
        }
        return $news;
    }

    /** Google's answer in words staff can act on. The key is already removed from the error. */
    private static function explain( WP_Error $error ): string {
        if ( 'anchor_translate_budget' === $error->get_error_code() ) {
            // Refused with room to spare: the ledger could not be written.
            if ( Anchor_Translate_Spend_Ledger::has_room( mb_strlen( Anchor_Translate_Phrase_Buyer::TEST_PHRASE ) ) ) {
                return __( 'The test was not run because the spending record could not be written. Ask your developer or host to check the database.', 'anchor-schema' );
            }
            /* translators: %s: date and time */
            return sprintf( __( 'The daily character limit is used up, so the test was not run. It resets at %s.', 'anchor-schema' ), Anchor_Translate_Status_Panel::daily_reset() );
        }
        $reason = (string) ( $error->get_error_data()['reason'] ?? '' );
        if ( '' === $reason ) {
            return $error->get_error_message();
        }
        $detail = strtolower( $error->get_error_message() );
        if ( 'transport' === $reason ) {
            return __( 'The website could not reach Google. Check the server’s internet connection and try again.', 'anchor-schema' );
        }
        if ( false !== strpos( $detail, 'referer' ) || false !== strpos( $detail, 'referrer' ) ) {
            return __( 'This API key only works from web browsers (it has an HTTP referrer restriction). Translation runs on the server, so use a key without that restriction.', 'anchor-schema' );
        }
        if ( false !== strpos( $detail, 'api key not valid' ) || false !== strpos( $detail, 'api key expired' ) || 'http_401' === $reason ) {
            return __( 'Google rejected the API key. Check the key in Anchor Tools > General.', 'anchor-schema' );
        }
        if ( false !== strpos( $detail, 'has not been used' ) || false !== strpos( $detail, 'is disabled' ) || false !== strpos( $detail, 'are blocked' ) ) {
            return __( 'The Cloud Translation API is not switched on for this key. Enable it in Google Cloud, and check the key is allowed to use it.', 'anchor-schema' );
        }
        if ( 'http_429' === $reason || false !== strpos( $detail, 'limit exceeded' ) || false !== strpos( $detail, 'quota' ) ) {
            return __( 'The account has reached a limit on Google’s side. Check the quota and billing in Google Cloud.', 'anchor-schema' );
        }
        /* translators: %s: HTTP status number and Google's message */
        return sprintf( __( 'Google refused the request (error %s).', 'anchor-schema' ), trim( str_replace( 'http_', '', $reason ) ) );
    }

    public function deactivate_cleanup(): void {
        $this->authorise( self::CLEANUP );
        $this->require_confirmation(
            self::CLEANUP,
            __( 'Deactivating deletes every stored translation. They would have to be bought again. Are you sure?', 'anchor-schema' ),
            __( 'Yes, deactivate and delete translations', 'anchor-schema' )
        );

        update_option( Anchor_Translate_Module::OPTION_KEY, [ 'enabled' => false ] + Anchor_Translate_Module::options(), false );

        // Saving only fires its hook when something changed, so do not rely on it. The spend ledger stays:
        // clearing it would hand back today's cap.
        wp_clear_scheduled_hook( Anchor_Translate_Schema::CRON_HOOK );
        Anchor_Translate_Legacy::remove( 10 ); // Whoever pressed the button can wait; later requests do what is left.
        Anchor_Translate_Phrase_Store::clear();
        Anchor_Translate_Large_Pages::clear();
        Anchor_Translate_Breaker::clear_all();
        Anchor_Translate_Cache_Purger::purge_everything();

        $this->finish( 'success', __( 'Translation is off and the stored translations are deleted. Addresses such as /es/ no longer show translated pages. Page caches may take a moment to clear.', 'anchor-schema' ) );
    }

    public function refill(): void {
        $this->authorise( self::REFILL );
        if ( empty( Anchor_Translate_Module::options()['enabled'] ) || ! Anchor_Translate_Schema::maybe_install( true ) ) {
            $this->finish( 'error', __( 'The allowance was not refilled: translation is not running.', 'anchor-schema' ) );
        }
        $this->require_confirmation(
            self::REFILL,
            /* translators: %s: price in dollars */
            sprintf( __( 'Refilling allows up to %s more of Google charges. Are you sure?', 'anchor-schema' ), Anchor_Translate_Status_Panel::refill_cost() ),
            __( 'Yes, refill the allowance', 'anchor-schema' )
        );
        if ( ! Anchor_Translate_Spend_Ledger::grant_warm_allowance() ) {
            $this->finish( 'error', __( 'The allowance was not refilled: the database did not accept the change. Please try again.', 'anchor-schema' ) );
        }
        /* translators: %s: number of characters */
        $this->finish( 'success', sprintf( __( 'First-run allowance refilled: %s characters.', 'anchor-schema' ), number_format_i18n( Anchor_Translate_Spend_Ledger::warm_remaining() ) ) );
    }

    private function authorise( string $action ): void {
        // admin-post.php also answers GET, and no link may act.
        if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do that.', 'anchor-schema' ) );
        }
        check_admin_referer( $action );
    }

    private function require_confirmation( string $action, string $question, string $label ): void {
        if ( '1' !== ( $_POST['confirmed'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- authorise() ran.
            $this->finish( 'confirm', $question, [ 'action' => $action, 'label' => $label ] );
        }
    }

    /** Keep the result for this person and go back to the screen. Ends the request. */
    private function finish( string $type, string $message, array $more = [] ): void {
        set_transient( self::NOTICE . get_current_user_id(), [ 'type' => $type, 'message' => $message ] + $more, 5 * MINUTE_IN_SECONDS );
        wp_safe_redirect( admin_url( 'options-general.php?page=anchor-schema&tab=translate' ) );
        exit;
    }
}
