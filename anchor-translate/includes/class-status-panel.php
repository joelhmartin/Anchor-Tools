<?php
/**
 * Anchor Translate — what is happening now, at the top of the settings tab.
 *
 * Spend was once invisible here, which is how a runaway ran for two months before the cloud bill showed it.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Status_Panel {

    /** US dollars Google charges per million characters. */
    const PRICE_PER_MILLION = 20;

    private $options;
    private $supported;

    public function __construct( array $options, bool $supported ) {
        $this->options   = $options;
        $this->supported = $supported;
    }

    public function render(): void {
        $on    = ! empty( $this->options['enabled'] );
        $ready = ! $on || Anchor_Translate_Schema::maybe_install( true );

        echo '<h2>' . esc_html__( 'Status', 'anchor-schema' ) . '</h2>';
        $this->problems( $on, $ready );
        Anchor_Translate_Admin_Actions::print_notice();

        echo '<table class="widefat striped at-status"><tbody>';
        $this->spending();
        $this->pause();
        $this->phrases();
        $this->large_pages();
        echo '</tbody></table>';

        echo '<p class="description">' . esc_html__( 'Google charges for each character (letter or space), with the first 500,000 each month free across the whole Google billing account. A sentence is bought once; after an edit only the changed sentences are bought again.', 'anchor-schema' ) . '</p>';
        echo '<p class="description">' . esc_html__( 'Private, cart, checkout, account and password-protected pages are not sent to Google. Neither is anything seen by logged-in visitors, visitors with a cart, or in form replies and searches.', 'anchor-schema' ) . '</p>';

        $this->buttons( $on, $ready );
    }

    /** A moment in the site's time zone, such as "December 28, 2026 6:00 pm CST". */
    public static function when( int $time ): string {
        return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T', $time );
    }

    /** The daily limit is counted by UTC days. */
    public static function daily_reset(): string {
        return self::when( (int) strtotime( 'tomorrow 00:00:00 UTC' ) );
    }

    public static function refill_cost(): string {
        return self::cost( Anchor_Translate_Spend_Ledger::allowance() );
    }

    private function problems( bool $on, bool $ready ): void {
        $problems = [];
        if ( ! $this->supported ) {
            $problems[] = [ 'error', __( 'Nothing is being translated: this site needs WordPress 6.5 or newer.', 'anchor-schema' ) ];
        }
        $keys = (array) get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
        if ( '' === trim( (string) ( $keys['google_api_key'] ?? '' ) ) ) {
            $problems[] = [ 'error', __( 'There is no Google API key, so nothing new can be translated. Add one in Anchor Tools > General.', 'anchor-schema' ) ];
        }
        if ( ! $on ) {
            $problems[] = [ 'warning', __( 'Translation is switched off. Visitors see the site in its own language only.', 'anchor-schema' ) ];
        }
        if ( ! $ready ) {
            $problems[] = [ 'error', __( 'Nothing is being translated: the translation tables in the database could not be created or updated. Ask your developer or host to check that the database user may create tables.', 'anchor-schema' ) ];
        }
        foreach ( ( new Anchor_Translate_Language( $this->options ) )->get_non_default_codes() as $code ) {
            if ( null === Anchor_Translate_Target_Codes::canonical( $code ) ) {
                /* translators: %s: what is wrong, such as: Google cannot translate into "mx". Did you mean "es"? */
                $problems[] = [ 'error', sprintf( __( '%s Nothing is bought for that language and search engines are not told about it. Change it in the language list below.', 'anchor-schema' ), Anchor_Translate_Target_Codes::explain( $code ) ) ];
            }
        }
        foreach ( $problems as [ $type, $message ] ) {
            printf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
        }
    }

    private static function row( string $label, string $value ): void {
        printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( $value ) );
    }

    /** What this many characters cost at Google's list price. */
    public static function cost( int $chars ): string {
        return '$' . number_format_i18n( $chars * self::PRICE_PER_MILLION / 1000000, 2 );
    }

    private function spending(): void {
        $spent = Anchor_Translate_Spend_Ledger::spent_today();
        $pool  = Anchor_Translate_Spend_Ledger::pool_spent_today();
        $limit = Anchor_Translate_Spend_Ledger::limit();
        $warm  = Anchor_Translate_Spend_Ledger::warm_remaining();

        $today = sprintf(
            /* translators: 1: characters bought, 2: price, 3: bought under the daily limit, 4: the limit, 5: bought from the allowance */
            __( '%1$s characters, about %2$s at list price (%3$s of %4$s under the daily limit, %5$s from the first-run allowance)', 'anchor-schema' ),
            number_format_i18n( $spent + $pool ),
            self::cost( $spent + $pool ),
            number_format_i18n( $spent ),
            number_format_i18n( $limit ),
            number_format_i18n( $pool )
        );
        // A batch that does not fit is refused, so buying can stop with a little still showing.
        $room = max( $limit - $spent, $warm );
        if ( $room <= 0 ) {
            $today .= '. ' . __( 'The limit is used up: pages not yet translated show the original language until it resets.', 'anchor-schema' );
        } elseif ( $room < 0.05 * $limit ) {
            $today .= '. ' . __( 'The limit is nearly used up: some pages may show the original language until it resets.', 'anchor-schema' );
        }
        self::row( __( 'Bought today', 'anchor-schema' ), $today );
        self::row( __( 'Daily limit resets', 'anchor-schema' ), self::daily_reset() );
        self::row(
            __( 'First-run allowance left', 'anchor-schema' ),
            /* translators: %s: number of characters */
            sprintf( __( '%s characters. A one-time extra for translating the site the first time, used when the daily limit is not enough. Switching translation off and on again also refills it.', 'anchor-schema' ), number_format_i18n( $warm ) )
        );
    }

    private function pause(): void {
        $site = Anchor_Translate_Breaker::state();
        self::row( __( 'Calls to Google', 'anchor-schema' ), $site ? self::describe( $site, self::reason( $site['reason'] ) ) : __( 'Not paused', 'anchor-schema' ) );

        $language = new Anchor_Translate_Language( $this->options );
        foreach ( $language->get_non_default_codes() as $code ) {
            $target = Anchor_Translate_Target_Codes::canonical( $code );
            $state  = null === $target ? null : Anchor_Translate_Breaker::state( $target );
            if ( $state ) {
                /* translators: %s: name of a language */
                self::row( sprintf( __( 'Calls to Google for %s', 'anchor-schema' ), $language->get_enabled()[ $code ] ), self::describe( $state, __( 'Google refused a request for this language. Use “Test Translation API” to find out why', 'anchor-schema' ) ) );
            }
        }
    }

    private static function describe( array $state, string $reason ): string {
        return $state['open']
            /* translators: 1: reason, 2: date and time */
            ? sprintf( __( 'Paused because %1$s. They resume at %2$s.', 'anchor-schema' ), $reason, self::when( (int) $state['until'] ) )
            /* translators: %s: reason */
            : sprintf( __( 'The last try failed because %s. The next new page will try again.', 'anchor-schema' ), $reason );
    }

    private static function reason( string $reason ): string {
        if ( 'transport' === $reason ) {
            return __( 'the website could not reach Google', 'anchor-schema' );
        }
        if ( 'store' === $reason ) {
            return __( 'bought translations could not be saved in the database', 'anchor-schema' );
        }
        if ( 'bad_response' === $reason ) {
            return __( 'Google sent an answer that could not be read', 'anchor-schema' );
        }
        if ( 'http_429' === $reason ) {
            return __( 'Google said too many requests were made (a Google limit)', 'anchor-schema' );
        }
        if ( 0 === strpos( $reason, 'http_5' ) ) {
            return __( 'Google had a fault of its own', 'anchor-schema' );
        }
        return __( 'Google refused the request. Use “Test Translation API” to find out why', 'anchor-schema' );
    }

    private function phrases(): void {
        $language = new Anchor_Translate_Language( $this->options );
        $enabled  = $language->get_enabled();
        $counts   = Anchor_Translate_Phrase_Store::counts();
        $list     = [];
        foreach ( $language->get_non_default_codes() as $code ) {
            $list[] = $enabled[ $code ] . ': ' . number_format_i18n( $counts[ $code ]['phrases'] ?? 0 );
        }
        self::row( __( 'Stored phrases', 'anchor-schema' ), $list ? implode( ', ', $list ) : __( 'No other language is set up', 'anchor-schema' ) );
    }

    private function large_pages(): void {
        $paths = Anchor_Translate_Large_Pages::paths();
        if ( $paths ) {
            /* translators: %s: list of page addresses */
            self::row( __( 'Pages too large to translate', 'anchor-schema' ), sprintf( __( 'These stay in the original language because the server does not have enough memory for them: %s', 'anchor-schema' ), implode( ', ', $paths ) ) );
        }
    }

    private function buttons( bool $on, bool $ready ): void {
        echo '<div class="at-buttons">';
        Anchor_Translate_Admin_Actions::button( Anchor_Translate_Admin_Actions::TEST, __( 'Test Translation API', 'anchor-schema' ) );
        if ( $on && $ready && $this->supported && Anchor_Translate_Spend_Ledger::warm_remaining() < Anchor_Translate_Spend_Ledger::allowance() ) {
            Anchor_Translate_Admin_Actions::button( Anchor_Translate_Admin_Actions::REFILL, __( 'Refill first-run allowance', 'anchor-schema' ), __( 'Click again to refill', 'anchor-schema' ) );
            /* translators: %s: price in dollars */
            echo '<span class="description">' . esc_html( sprintf( __( 'Costs at most %s in Google charges.', 'anchor-schema' ), self::refill_cost() ) ) . '</span>';
        }
        echo '</div>';
    }
}
