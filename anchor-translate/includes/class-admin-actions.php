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

    /** Length of the phrase test_connection() buys. */
    const TEST_CHARACTERS = 11;

    /** Transient prefix, followed by the user ID. */
    const NOTICE = 'anchor_translate_notice_';

    private $purger;

    public function __construct( Anchor_Translate_Cache_Purger $purger ) {
        $this->purger = $purger;
    }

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

    public function test_api(): void {
        $this->authorise( self::TEST );

        $language = new Anchor_Translate_Language( Anchor_Translate_Module::options() );
        $default  = $language->get_default();
        $target   = $language->get_non_default_codes()[0] ?? ( 'es' === $default ? 'en' : 'es' );
        $paused   = Anchor_Translate_Phrase_Buyer::breaker();
        $result   = ( new Anchor_Translate_Phrase_Buyer() )->test_connection( $default, $target );

        if ( is_wp_error( $result ) ) {
            $message = self::explain( $result );
            $now     = Anchor_Translate_Phrase_Buyer::breaker();
            if ( $now && $now['open'] ) {
                /* translators: %s: date and time */
                $message .= ' ' . sprintf( __( 'Translation is also paused until %s.', 'anchor-schema' ), Anchor_Translate_Status_Panel::when( $now['until'] ) );
            }
            $this->finish( 'error', $message );
        }
        /* translators: 1: language code, 2: translated words */
        $message = sprintf( __( 'It works. Google translated “Hello world” into %1$s: %2$s', 'anchor-schema' ), $target, $result );
        if ( $paused ) {
            $message .= ' ' . __( 'Translation was paused; the pause has been lifted.', 'anchor-schema' );
        }
        $this->finish( 'success', $message );
    }

    /** Google's answer in words staff can act on. The key is already removed from the error. */
    private static function explain( WP_Error $error ): string {
        if ( 'anchor_translate_budget' === $error->get_error_code() ) {
            // Refused with room to spare: the ledger could not be written.
            if ( Anchor_Translate_Spend_Ledger::has_room( self::TEST_CHARACTERS ) ) {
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
        Anchor_Translate_Legacy::remove();
        Anchor_Translate_Phrase_Store::clear();
        Anchor_Translate_Large_Pages::clear();
        delete_option( Anchor_Translate_Phrase_Buyer::BREAKER_OPTION );
        $this->purger->purge_everything();

        $this->finish( 'success', __( 'Translation is off and the stored translations are deleted. Addresses such as /es/ no longer show translated pages. Page caches may take a moment to clear.', 'anchor-schema' ) );
    }

    public function refill(): void {
        $this->authorise( self::REFILL );
        if ( empty( Anchor_Translate_Module::options()['enabled'] ) || ! Anchor_Translate_Schema::maybe_install() ) {
            $this->finish( 'error', __( 'The allowance was not refilled: translation is not running.', 'anchor-schema' ) );
        }
        $this->require_confirmation(
            self::REFILL,
            /* translators: %s: price in dollars */
            sprintf( __( 'Refilling allows up to %s more of Google charges. Are you sure?', 'anchor-schema' ), Anchor_Translate_Status_Panel::refill_cost() ),
            __( 'Yes, refill the allowance', 'anchor-schema' )
        );
        Anchor_Translate_Spend_Ledger::grant_warm_allowance();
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
