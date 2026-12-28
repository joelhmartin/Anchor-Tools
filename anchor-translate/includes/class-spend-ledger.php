<?php
/**
 * Anchor Translate — spend ledger. The Cloud Translation API bills per character, so characters are metered.
 *
 * Characters are RESERVED before a batch is sent, each attempt being one conditional UPDATE, so any number of
 * simultaneous requests cannot together exceed a limit. Never read a balance and then write it.
 *
 * Ledger rows: a 'Y-m-d' bucket (UTC) holds characters SPENT that day; the 'warm' bucket holds the characters
 * LEFT in the one-time pool used to translate a whole site the first time, and a 'wYmd' bucket holds what was
 * bought FROM that pool that day, moved in the same statement as the pool itself.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Spend_Ledger {

    const WARM = 'warm';

    /**
     * Daily ceiling: about 100 edits or a couple of new pages, and a month of it stays near Google's
     * 500k free tier.
     */
    const DEFAULT_LIMIT = 20000;

    /**
     * One-time pool for first translating an entire site (a 72-URL site measured 145,377 characters).
     * Granted when translation is switched on; drawn only when the day cannot cover a batch.
     */
    const WARM_ALLOWANCE = 300000;

    /**
     * Charge a batch to today, else to the warm pool. Never split between the two.
     *
     * @return string|null The bucket charged (pass it to refund()), or null when NOTHING was charged:
     *                     no room, a database error, $chars of zero or less, or a schema that is not current.
     */
    public static function reserve( int $chars ): ?string {
        if ( $chars <= 0 || ! self::ready() ) {
            return null;
        }

        $table = Anchor_Translate_Schema::ledger_table();
        $today = gmdate( 'Y-m-d' );
        $limit = self::limit();

        if ( $chars <= $limit ) {
            self::write( "INSERT IGNORE INTO {$table} (bucket, chars) VALUES (%s, 0)", [ $today ] );
            if ( 1 === self::write( "UPDATE {$table} SET chars = chars + %d WHERE bucket = %s AND chars + %d <= %d", [ $chars, $today, $chars, $limit ] ) ) {
                return $today;
            }
        }

        $counter = self::pool_bucket();
        self::write( "INSERT IGNORE INTO {$table} (bucket, chars) VALUES (%s, 0)", [ $counter ] );
        // Two rows changed: taken from the pool and counted, or neither.
        if ( 2 === self::write(
            "UPDATE {$table} pool, {$table} counter SET pool.chars = pool.chars - %d, counter.chars = counter.chars + %d WHERE pool.bucket = %s AND counter.bucket = %s AND pool.chars >= %d",
            [ $chars, $chars, self::WARM, $counter, $chars ]
        ) ) {
            return self::WARM;
        }

        if ( class_exists( 'Anchor_Schema_Logger' ) ) {
            Anchor_Schema_Logger::log( 'translate:budget-refused', [ 'requested' => $chars, 'limit' => $limit ] );
        }
        return null;
    }

    /**
     * Give back a reservation that was not billed, to the bucket reserve() named. A day never drops below
     * zero and the warm pool never rises above the grant.
     * A warm refund that lands after a re-grant adds to the new pool (still capped at the grant): accepted.
     */
    public static function refund( int $chars, string $bucket ): void {
        if ( $chars <= 0 ) {
            return;
        }

        $table = Anchor_Translate_Schema::ledger_table();
        if ( self::WARM === $bucket ) {
            // A refund follows its reservation within seconds, so today's counter is the one it was added to.
            $counter = self::pool_bucket();
            self::write( "INSERT IGNORE INTO {$table} (bucket, chars) VALUES (%s, 0)", [ $counter ] );
            self::write(
                "UPDATE {$table} pool, {$table} counter SET pool.chars = LEAST(pool.chars + %d, GREATEST(pool.chars, %d)), counter.chars = IF(counter.chars > %d, counter.chars - %d, 0) WHERE pool.bucket = %s AND counter.bucket = %s",
                [ $chars, self::allowance(), $chars, $chars, self::WARM, $counter ]
            );
            return;
        }
        // IF() rather than GREATEST(chars - n, 0): the column is unsigned, so the subtraction itself errors.
        self::write( "UPDATE {$table} SET chars = IF(chars > %d, chars - %d, 0) WHERE bucket = %s", [ $chars, $chars, $bucket ] );
    }

    public static function spent_today(): int {
        return self::balance( gmdate( 'Y-m-d' ) );
    }

    public static function warm_remaining(): int {
        return self::balance( self::WARM );
    }

    /** Characters bought from the pool today. spent_today() counts only what the daily limit paid for. */
    public static function pool_spent_today(): int {
        return self::balance( self::pool_bucket() );
    }

    /** Whether the balances, as read now, could take this many characters. */
    public static function has_room( int $chars ): bool {
        return $chars <= max( self::limit() - self::spent_today(), self::warm_remaining() );
    }

    private static function pool_bucket(): string {
        return 'w' . gmdate( 'Ymd' ); // Fits the column.
    }

    /**
     * Set (not add to) the one-time pool. Called when translation is switched on. Does nothing until the
     * schema is current: run Anchor_Translate_Schema::maybe_install() first.
     *
     * @return bool Whether the pool is full now.
     */
    public static function grant_warm_allowance(): bool {
        if ( ! self::ready() ) {
            return false;
        }
        $table     = Anchor_Translate_Schema::ledger_table();
        $allowance = self::allowance();
        return null !== self::attempt(
            "INSERT INTO {$table} (bucket, chars) VALUES (%s, %d) ON DUPLICATE KEY UPDATE chars = %d",
            [ self::WARM, $allowance, $allowance ]
        );
    }

    /** A row written before the old tally is carried over would make the carry-over skip it. */
    private static function ready(): bool {
        return get_option( Anchor_Translate_Schema::VERSION_OPTION ) === Anchor_Translate_Schema::VERSION;
    }

    /** Daily ceiling. A filtered 0 or less means nothing daily may be spent. */
    public static function limit(): int {
        return self::filtered( 'anchor_translate_daily_character_limit', self::DEFAULT_LIMIT );
    }

    public static function allowance(): int {
        return self::filtered( 'anchor_translate_warm_allowance', self::WARM_ALLOWANCE );
    }

    /** Only a non-numeric filter result falls back to the default. */
    private static function filtered( string $filter, int $default ): int {
        $value = apply_filters( $filter, $default );
        return is_numeric( $value ) ? max( 0, (int) $value ) : $default;
    }

    private static function balance( string $bucket ): int {
        global $wpdb;
        $sql = $wpdb->prepare( 'SELECT chars FROM ' . Anchor_Translate_Schema::ledger_table() . ' WHERE bucket = %s', $bucket );

        return Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql ) {
            return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
        } );
    }

    /** @return int Affected rows; 0 on a database error, so a broken ledger refuses all spending. */
    private static function write( string $sql, array $args ): int {
        return (int) self::attempt( $sql, $args );
    }

    /** @return int|null Rows changed, which is 0 when they were like that already; null when the database refused. */
    private static function attempt( string $sql, array $args ): ?int {
        global $wpdb;
        return Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql, $args ) {
            $changed = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL
            return false === $changed ? null : (int) $changed;
        } );
    }
}
