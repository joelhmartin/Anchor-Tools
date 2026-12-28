<?php
/**
 * Anchor Translate — the language codes Google can translate into.
 *
 * A code Google does not know costs a refused request on every try, so it is stopped before it is asked for.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Target_Codes {

    /**
     * Source: https://docs.cloud.google.com/translate/docs/languages, table "Neural Machine Translation model",
     * page last updated 2026-12-10, read 2026-12-28. That is the model the API used here (v2, "Basic") translates
     * with. The regional codes in the "Translation LLM" table (es-MX, zh-Hans) need the other API.
     *
     * The API's own list (GET /language/translate/v2/languages, read the same day) leaves out fil, fr-FR and
     * pt-BR, which that table has. They are kept as documented; no translation into them has been tried yet.
     */
    const CODES = 'ab ace ach af ak alz am ar as awa ay az ba ban bbc be bem bew bg bho bik bm bn br bs bts btx bua ca ceb cgg chm ckb cnh co crh crs cs cv cy '
        . 'da de din doi dov dv dz ee el en eo es et eu fa ff fi fil fj fr fr-CA fr-FR fy ga gaa gd gl gn gom gu ha haw he hi hil hmn hr hrx ht hu hy '
        . 'id ig ilo is it iw ja jv jw ka kk km kn ko kri ktu ku ky la lb lg li lij lmo ln lo lt ltg luo lus lv mai mak mg mi min mk ml mn mni-Mtei mr ms ms-Arab mt my '
        . 'ne new nl no nr nso nus ny oc om or pa pa-Arab pag pam pap pl ps pt pt-BR pt-PT qu rn ro rom ru rw sa scn sd sg shn si sk sl sm sn so sq sr ss st su sv sw szl '
        . 'ta te tet tg th ti tk tl tn tr ts tt ug uk ur uz vi xh yi yo yua yue zh zh-CN zh-TW zu';

    /** Common mistakes, mostly country codes => the language that was probably meant. */
    const MEANT = [
        'mx' => 'es', 'sp' => 'es', 'jp' => 'ja', 'cn' => 'zh-CN', 'zh-hans' => 'zh-CN', 'zh-sg' => 'zh-CN',
        'tw' => 'zh-TW', 'hk' => 'zh-TW', 'zh-hant' => 'zh-TW', 'zh-hk' => 'zh-TW', 'zh-mo' => 'zh-TW',
        'kr' => 'ko', 'gr' => 'el', 'dk' => 'da', 'cz' => 'cs', 'se' => 'sv', 'ua' => 'uk', 'vn' => 'vi',
        'us' => 'en', 'gb' => 'en', 'ph' => 'tl', 'ir' => 'fa', 'il' => 'he', 'al' => 'sq', 'rs' => 'sr', 'nb' => 'no', 'nn' => 'no',
    ];

    /** Codes that exist but are easily taken for a country: code => [ its language, what may have been meant ]. */
    const EASILY_MISTAKEN = [
        'br' => [ 'Breton', 'Brazilian Portuguese', 'pt-BR' ],
        'co' => [ 'Corsican', 'Spanish', 'es' ],
        'sa' => [ 'Sanskrit', 'Arabic', 'ar' ],
    ];

    /** Google's spelling of a code, whatever the case and with - or _. Null for one it does not translate into. */
    public static function canonical( string $code ): ?string {
        /**
         * Codes Google translates into, for one it has added since this list was made.
         *
         * @param string[] $codes As Google writes them.
         */
        $codes = (array) apply_filters( 'anchor_translate_target_codes', explode( ' ', self::CODES ) );
        $code  = self::normal( $code );
        foreach ( $codes as $known ) {
            if ( self::normal( (string) $known ) === $code ) {
                return (string) $known;
            }
        }
        return null;
    }

    public static function same( string $a, string $b ): bool {
        return self::normal( $a ) === self::normal( $b );
    }

    public static function normal( string $code ): string {
        return strtolower( str_replace( '_', '-', trim( $code ) ) );
    }

    /** What was probably meant by a code Google does not know. Null when there is no good guess. */
    public static function suggestion( string $code ): ?string {
        $code  = self::normal( $code );
        $guess = self::MEANT[ $code ] ?? strtok( $code, '-' );
        return is_string( $guess ) ? self::canonical( self::MEANT[ $guess ] ?? $guess ) : null;
    }

    /** A full sentence about a code that cannot be used, for staff. */
    public static function explain( string $code ): string {
        $guess = self::suggestion( $code );
        return null === $guess
            /* translators: %s: language code */
            ? sprintf( __( 'Google cannot translate into “%s”.', 'anchor-schema' ), $code )
            /* translators: 1: language code, 2: another language code */
            : sprintf( __( 'Google cannot translate into “%1$s”. Did you mean “%2$s”?', 'anchor-schema' ), $code, $guess );
    }
}
