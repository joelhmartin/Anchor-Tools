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

    /** @param array $map text => translation. Empty translations are not stored. */
    public static function put_many( array $map, string $lang ): void {
        global $wpdb;

        $today = gmdate( 'Y-m-d' );
        $rows  = [];
        foreach ( $map as $text => $translation ) {
            if ( is_string( $translation ) && '' !== $translation ) {
                $rows[] = $wpdb->prepare( '(%s, %s, %s, %s)', $lang, self::hash( (string) $text ), $translation, $today );
            }
        }

        foreach ( array_chunk( $rows, self::CHUNK ) as $chunk ) {
            if ( self::replace_rows( $chunk ) ) {
                continue;
            }
            // wpdb refuses a whole statement over one bad value (invalid UTF-8). Losing the other
            // phrases would mean buying them again on every visit, so store them one at a time.
            foreach ( $chunk as $row ) {
                self::replace_rows( [ $row ] );
            }
        }
    }

    /** @param string[] $rows Prepared value tuples. */
    private static function replace_rows( array $rows ): bool {
        global $wpdb;
        $sql = 'REPLACE INTO ' . Anchor_Translate_Schema::phrase_table() . ' (lang, hash, translation, last_used) VALUES ' . implode( ', ', $rows );

        return Anchor_Translate_Schema::quietly( static function () use ( $wpdb, $sql ) {
            return false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
        } );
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

    private static function days_ago( int $days ): string {
        return gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
    }
}
