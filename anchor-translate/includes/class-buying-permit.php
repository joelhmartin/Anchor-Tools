<?php
/**
 * Anchor Translate — who may buy now: one visitor per page, so ten first views do not pay ten times, and few pages
 * per site, because a PHP worker that waits for Google serves nobody else.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Buying_Permit {

    /** Page views of this site that may buy at the same time. */
    const SLOTS = 2;

    private $page;
    /** @var Anchor_Translate_Named_Lock|null */
    private $slot = null;

    /** @param string $url Page address without its language prefix; tracking args make no difference. */
    public function __construct( string $lang, string $url ) {
        $this->page = new Anchor_Translate_Named_Lock( self::page_lock( $lang, $url ) );
    }

    public static function page_lock( string $lang, string $url ): string {
        return Anchor_Translate_Named_Lock::name( 'page', $lang, Anchor_Translate_Language::strip_tracking_params( $url ) );
    }

    public static function slot_lock( int $number ): string {
        return Anchor_Translate_Named_Lock::name( 'slot', (string) $number );
    }

    /** @return bool False when someone else is buying this page, or enough others are buying. Never waits. */
    public function claim(): bool {
        if ( $this->slot ) {
            return true;
        }
        if ( ! $this->page->claim() ) {
            return false;
        }
        /**
         * How many page views of this site may buy from Google at the same time.
         *
         * @param int $slots Default 2. At least 1.
         */
        $slots = max( 1, (int) apply_filters( 'anchor_translate_buying_slots', self::SLOTS ) );
        for ( $i = 1; $i <= $slots; $i++ ) {
            $slot = new Anchor_Translate_Named_Lock( self::slot_lock( $i ) );
            if ( $slot->claim() ) {
                $this->slot = $slot;
                return true;
            }
        }
        $this->page->release();
        return false;
    }

    public function release(): void {
        if ( $this->slot ) {
            $this->slot->release();
            $this->slot = null;
        }
        $this->page->release();
    }
}
