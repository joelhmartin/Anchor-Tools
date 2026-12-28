<?php
/**
 * Anchor Translate — the pause after a fault, so that a broken site does not ask Google on every view.
 *
 * There is one for the whole site and one per language: Google refusing one language says nothing about the others.
 * Each fault in a row doubles the pause. When it is over, one request makes one trial; the others wait for it.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Breaker {

    /** [ 'until' => int, 'step' => seconds, 'reason' => string ]. A language's own has _{code} after the name. */
    const OPTION = 'anchor_translate_breaker';
    const FIRST  = 300;
    const MAX    = 3600;

    private $lang;
    /** @var array|null What it said when this attempt began. */
    private $before = null;
    /** @var bool A fault was recorded during this attempt. */
    private $faulted = false;
    /** @var Anchor_Translate_Named_Lock|null Held while this attempt is the trial. */
    private $trial = null;

    /** @param string $lang Google's code for one language, or empty for the whole site. */
    public function __construct( string $lang = '' ) {
        $this->lang = $lang;
    }

    public static function option( string $lang = '' ): string {
        return self::OPTION . ( '' === $lang ? '' : '_' . strtolower( $lang ) );
    }

    public static function trial_lock( string $lang = '' ): string {
        return Anchor_Translate_Named_Lock::name( 'probe', strtolower( $lang ) );
    }

    /**
     * @return array{until:int, step:int, reason:string, open:bool}|null Null when there has been no fault
     *         since the last success. 'open' false means the next purchase is the one trial.
     */
    public static function state( string $lang = '' ): ?array {
        $state = get_option( self::option( $lang ) );
        if ( ! is_array( $state ) || ! isset( $state['until'], $state['step'], $state['reason'] ) ) {
            return null;
        }
        return $state + [ 'open' => $state['until'] > time() ];
    }

    /** End every pause. */
    public static function clear_all(): void {
        global $wpdb;
        $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OPTION ) . '%' ) );
        array_map( 'delete_option', $names );
    }

    /** Whether it is open according to the database: another request may have changed it. */
    public function is_open(): bool {
        $state = $this->fresh();
        return $state && $state['open'];
    }

    /**
     * Begin an attempt to buy. Every true must be followed by leave().
     *
     * @return bool False while paused, and when another request is making the trial.
     */
    public function enter(): bool {
        $this->faulted = false;
        $this->before  = $this->fresh();
        if ( ! $this->before ) {
            return true;
        }
        if ( $this->before['open'] ) {
            return false;
        }
        $trial = new Anchor_Translate_Named_Lock( self::trial_lock( $this->lang ) );
        if ( ! $trial->claim() ) {
            return false;
        }
        // Someone may have tried, failed and let go since.
        $this->before = $this->fresh();
        if ( $this->before && $this->before['open'] ) {
            $trial->release();
            return false;
        }
        $this->trial = $trial;
        return true;
    }

    /** End the attempt. A success clears only the pause it began under, never one another request opened since. */
    public function leave( bool $succeeded ): void {
        if ( $succeeded && ! $this->faulted && $this->before && $this->fresh() === $this->before ) {
            delete_option( self::option( $this->lang ) );
        }
        if ( $this->trial ) {
            $this->trial->release();
            $this->trial = null;
        }
    }

    /** Record a fault: pause, twice as long as the last time. */
    public function open( string $reason ): void {
        $this->faulted = true;
        $state         = $this->fresh();
        if ( $state && $state['open'] ) {
            return; // A request running alongside this one already counted the fault.
        }
        $step = $state ? min( self::MAX, 2 * (int) $state['step'] ) : self::FIRST;
        update_option( self::option( $this->lang ), [ 'until' => time() + $step, 'step' => $step, 'reason' => $reason ], false );
        if ( class_exists( 'Anchor_Schema_Logger' ) ) {
            Anchor_Schema_Logger::log( 'translate:breaker', [ 'reason' => $reason, 'seconds' => $step, 'language' => $this->lang ] );
        }
    }

    private function fresh(): ?array {
        $option = self::option( $this->lang );
        wp_cache_delete( $option, 'options' );
        $absent = wp_cache_get( 'notoptions', 'options' );
        if ( isset( $absent[ $option ] ) ) {
            unset( $absent[ $option ] );
            wp_cache_set( 'notoptions', $absent, 'options' );
        }
        return self::state( $this->lang );
    }
}
