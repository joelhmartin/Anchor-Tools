<?php
/**
 * Anchor Translate — database tables, install and the one-time carry-over of the old budget option.
 *
 * Phrases are bought with real money, so they live in a table rather than in transients (an object cache
 * flush used to delete them), and spend is counted in a table rather than an option (parallel requests
 * used to overwrite each other's tally and leak past the daily cap).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Schema {

    const VERSION        = '1';
    const VERSION_OPTION = 'anchor_translate_db_version';

    /** When the last install failed (Unix time). */
    const FAILED_OPTION = 'anchor_translate_install_failed';

    /** Daily WP-Cron hook for Anchor_Translate_Phrase_Store::prune(). */
    const CRON_HOOK = 'anchor_translate_prune_phrases';

    /** Option the previous budget class kept its tally in. */
    const LEGACY_BUDGET_OPTION = 'anchor_translate_budget';

    public static function phrase_table() {
        global $wpdb;
        return $wpdb->prefix . 'anchor_translate_phrases';
    }

    public static function ledger_table() {
        global $wpdb;
        return $wpdb->prefix . 'anchor_translate_ledger';
    }

    /**
     * Run install once, and whenever the schema version moves. One option read on the happy path. After a failure
     * it is tried again once an hour, not on every page view.
     *
     * @param bool $now Try again whatever happened before: for the settings screen.
     * @return bool Ready. When false the caller MUST NOT reserve or spend: today's old spend may not be in
     *              the ledger yet, and a row created now would make the retry ignore it.
     */
    public static function maybe_install( bool $now = false ): bool {
        if ( get_option( self::VERSION_OPTION ) === self::VERSION ) {
            return true;
        }
        if ( ! $now && time() - (int) get_option( self::FAILED_OPTION, 0 ) < HOUR_IN_SECONDS ) {
            return false;
        }
        $ready = self::install();
        if ( ! $ready ) {
            update_option( self::FAILED_OPTION, time(), false );
        } elseif ( get_option( self::FAILED_OPTION ) ) {
            delete_option( self::FAILED_OPTION );
        }
        return $ready;
    }

    /**
     * Safe to run from two requests at once. The version is recorded only after both tables answer and the
     * old budget is carried over, so a failure is retried: see maybe_install().
     *
     * @return bool As maybe_install().
     */
    public static function install(): bool {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $ready = self::quietly( static function () use ( $wpdb, $charset ) {
            $phrases = self::phrase_table();
            $ledger  = self::ledger_table();

            // Phrases are utf8mb4 whatever the site's default: behind a utf8 connection MySQL can silently store
            // ????? for Arabic or Chinese in a latin1 table, with no error to notice.
            // The loser of a simultaneous install gets "table exists", which is harmless.
            dbDelta( "CREATE TABLE {$phrases} (
                lang varchar(20) NOT NULL,
                hash char(32) NOT NULL,
                translation longtext NOT NULL,
                last_used date NOT NULL,
                PRIMARY KEY  (lang,hash),
                KEY last_used (last_used)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" );
            dbDelta( "CREATE TABLE {$ledger} (
                bucket varchar(10) NOT NULL,
                chars bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (bucket)
            ) {$charset};" );

            return false !== $wpdb->query( "SELECT 1 FROM {$phrases} LIMIT 0" )
                && false !== $wpdb->query( "SELECT 1 FROM {$ledger} LIMIT 0" );
        } );

        $ready = $ready && self::carry_over_budget();
        if ( $ready ) {
            if ( ! update_option( self::VERSION_OPTION, self::VERSION, false ) ) {
                // A simultaneous request wrote it first, and WordPress still remembers here that it does not exist.
                wp_cache_delete( self::VERSION_OPTION, 'options' );
                wp_cache_delete( 'notoptions', 'options' );
            }
        }
        return $ready;
    }

    /**
     * Move today's spend and the warm balance into the ledger. A site that is already translating gets the whole
     * warm pool instead of what was left: none of its old phrases can be kept, so all its text is bought again.
     *
     * INSERT IGNORE makes this happen once: the
     * first writer creates the rows, and a later or simultaneous one cannot overwrite what has been spent
     * since. So nothing may be reserved until this has succeeded (maybe_install() returns false until then):
     * a row for today created first would make the retry skip the old figure.
     *
     * @return bool False when the ledger could not be written (the old option is then kept).
     */
    private static function carry_over_budget() {
        global $wpdb;

        $old    = get_option( self::LEGACY_BUDGET_OPTION );
        $old    = is_array( $old ) ? $old : [];
        $active = ! empty( ( (array) get_option( 'anchor_translate_options' ) )['enabled'] );

        $rows  = [];
        $today = gmdate( 'Y-m-d' );
        if ( ( $old['date'] ?? '' ) === $today && (int) ( $old['chars'] ?? 0 ) > 0 ) {
            $rows[] = $wpdb->prepare( '(%s, %d)', $today, (int) $old['chars'] );
        }
        if ( $active || isset( $old['warm'] ) ) {
            $rows[] = $wpdb->prepare( '(%s, %d)', Anchor_Translate_Spend_Ledger::WARM, $active ? Anchor_Translate_Spend_Ledger::allowance() : max( 0, (int) $old['warm'] ) );
        }

        if ( $rows ) {
            $sql     = 'INSERT IGNORE INTO ' . self::ledger_table() . ' (bucket, chars) VALUES ' . implode( ', ', $rows );
            $written = self::quietly( static function () use ( $wpdb, $sql ) {
                return false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
            } );
            if ( ! $written ) {
                return false;
            }
        }

        delete_option( self::LEGACY_BUDGET_OPTION );
        return true;
    }

    /**
     * Run database work without wpdb printing errors into a visitor's page.
     *
     * @return mixed Whatever $work returns.
     */
    public static function quietly( callable $work ) {
        global $wpdb;
        $previous = $wpdb->suppress_errors( true );
        try {
            return $work();
        } finally {
            $wpdb->suppress_errors( $previous );
        }
    }
}
