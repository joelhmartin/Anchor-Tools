<?php
/**
 * Anchor Translate — bought translations, kept while they are in use.
 *
 * A database error reads as "not found": the visitor sees English, never an error.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Phrase_Store {

    /** Part of every hash. Bump to stop reusing everything bought so far (it is all re-billed). */
    const HASH_VERSION = '1';

    const CHUNK = 500;

    /** last_used is rewritten only when older than this, so reads stay reads. */
    const REFRESH_DAYS = 30;

    const EXPIRY_DAYS = 180;

    /**
     * Exact bytes decide identity: case, accents and surrounding spaces all make a different phrase.
     * (Matching on the text itself would follow MySQL collation, where "Cafe" equals "café".)
     */
    public static function hash( $text ) {
        return md5( self::HASH_VERSION . "\0" . $text );
    }

    /**
     * Stored translations for the texts that have one, keyed by the original text.
     *
     * PHP turns a numeric key such as "123" into int 123. Look results up by key
     * (isset( $found[ $text ] )), do not compare array_keys() strictly, and do not array_merge() the result.
     *
     * @param string[] $texts
     * @return array text => translation
     */
    public static function get_many( array $texts, string $lang ): array {
        global $wpdb;

        $by_hash = [];
        foreach ( $texts as $text ) {
            $by_hash[ self::hash( $text ) ] = (string) $text;
        }

        $table  = Anchor_Translate_Schema::phrase_table();
        $cutoff = self::days_ago( self::REFRESH_DAYS );
        $found  = [];

        foreach ( array_chunk( array_keys( $by_hash ), self::CHUNK ) as $hashes ) {
            $in = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );

            Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $table, $in, $hashes, $lang, $cutoff, $by_hash, &$found ) {
                // phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT hash, translation, last_used FROM {$table} WHERE lang = %s AND hash IN ({$in})",
                    array_merge( [ $lang ], $hashes )
                ) );

                $stale = [];
                foreach ( (array) $rows as $row ) {
                    if ( ! isset( $by_hash[ $row->hash ] ) ) {
                        continue;
                    }
                    $found[ $by_hash[ $row->hash ] ] = $row->translation;
                    if ( $row->last_used < $cutoff ) {
                        $stale[] = $row->hash;
                    }
                }

                if ( $stale ) {
                    $stale_in = implode( ',', array_fill( 0, count( $stale ), '%s' ) );
                    $wpdb->query( $wpdb->prepare(
                        "UPDATE {$table} SET last_used = %s WHERE lang = %s AND hash IN ({$stale_in})",
                        array_merge( [ gmdate( 'Y-m-d' ), $lang ], $stale )
                    ) );
                }
                // phpcs:enable
            } );
        }

        return $found;
    }

    /**
     * @param array $map text => translation.
     * @return string[] Texts NOT stored: an empty or non-string translation, or a database failure. A caller
     *                  must stop buying when this is not empty, or it pays for the same text on every view.
     */
    public static function put_many( array $map, string $lang ): array {
        global $wpdb;

        $today    = gmdate( 'Y-m-d' );
        $unstored = [];
        $rows     = [];
        foreach ( $map as $text => $translation ) {
            if ( is_string( $translation ) && '' !== $translation ) {
                $rows[] = [ (string) $text, $wpdb->prepare( '(%s, %s, %s, %s)', $lang, self::hash( (string) $text ), $translation, $today ) ];
            } else {
                $unstored[] = (string) $text;
            }
        }

        $failed = self::store_rows( $rows );
        if ( $failed && class_exists( 'Anchor_Schema_Logger' ) ) {
            // Counts only: the texts are page content.
            Anchor_Schema_Logger::log( 'translate:phrases-not-stored', [ 'count' => count( $failed ) ] );
        }

        return array_merge( $unstored, $failed );
    }

    /**
     * @param array $rows [ text, prepared value tuple ] pairs.
     * @return string[] Texts whose rows could not be written.
     */
    private static function store_rows( array $rows ): array {
        $failed = [];
        foreach ( array_chunk( $rows, self::CHUNK ) as $index => $chunk ) {
            $result = self::replace_rows( array_column( $chunk, 1 ) );
            if ( 'stored' === $result ) {
                continue;
            }
            // One bad value fails the whole statement. Losing the other phrases would mean buying them
            // again on every visit, so store them one at a time.
            if ( 'bad-data' === $result ) {
                foreach ( $chunk as [ $text, $tuple ] ) {
                    if ( 'stored' !== self::replace_rows( [ $tuple ] ) ) {
                        $failed[] = $text;
                    }
                }
                continue;
            }
            // The table itself cannot be written: trying again only adds queries to a visitor's request.
            return array_merge( $failed, array_column( array_slice( $rows, $index * self::CHUNK ), 0 ) );
        }
        return $failed;
    }

    /**
     * @param string[] $tuples Prepared value tuples.
     * @return string 'stored', 'bad-data' (something in these rows was rejected) or 'failed' (anything else).
     */
    private static function replace_rows( array $tuples ): string {
        global $wpdb;
        $table = Anchor_Translate_Schema::phrase_table();
        $sql   = "REPLACE INTO {$table} (lang, hash, translation, last_used) VALUES " . implode( ', ', $tuples );

        return Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $table, $sql ) {
            if ( false !== $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
                return 'stored';
            }
            // wpdb's own refusal of invalid characters never reaches MySQL, and it gives the same message
            // when it cannot read the table, so check that the table answers.
            if ( __( 'WordPress database error: Could not perform query because it contains invalid data.' ) === $wpdb->last_error ) { // phpcs:ignore WordPress.WP.I18n
                return false !== $wpdb->query( "SELECT 1 FROM {$table} LIMIT 0" ) ? 'bad-data' : 'failed';
            }
            // Packet too large, incorrect string value, data too long.
            return in_array( mysqli_errno( $wpdb->dbh ), [ 1153, 1366, 1406 ], true ) ? 'bad-data' : 'failed';
        } );
    }

    /**
     * What is stored, per language. Markers for sentences to be bought in parts are not phrases.
     *
     * @return array lang => [ 'phrases' => int, 'characters' => int ]
     */
    public static function counts(): array {
        global $wpdb;
        $sql = $wpdb->prepare(
            'SELECT lang, COUNT(*) AS phrases, SUM(CHAR_LENGTH(translation)) AS characters FROM ' . Anchor_Translate_Schema::phrase_table() . ' WHERE translation <> %s GROUP BY lang',
            Anchor_Translate_Segment::REJECTED
        );
        $rows = Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql ) {
            return (array) $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
        } );

        $counts = [];
        foreach ( $rows as $row ) {
            $counts[ $row->lang ] = [ 'phrases' => (int) $row->phrases, 'characters' => (int) $row->characters ];
        }
        return $counts;
    }

    /** Delete phrases unused for EXPIRY_DAYS. @return int Rows removed. */
    public static function prune(): int {
        global $wpdb;
        $sql = $wpdb->prepare(
            'DELETE FROM ' . Anchor_Translate_Schema::phrase_table() . ' WHERE last_used < %s',
            self::days_ago( self::EXPIRY_DAYS )
        );

        return Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql ) {
            return (int) $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
        } );
    }

    /** Delete everything bought. It is all billed again if translation is switched back on. */
    public static function clear(): void {
        global $wpdb;
        Anchor_Translate_Schema::quietly( static function () use ( $wpdb ) {
            return $wpdb->query( 'DELETE FROM ' . Anchor_Translate_Schema::phrase_table() ); // phpcs:ignore WordPress.DB.PreparedSQL
        } );
    }

    private static function days_ago( int $days ): string {
        return gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
    }
}
