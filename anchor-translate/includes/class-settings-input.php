<?php
/**
 * Anchor Translate — cleans what is saved on the settings screen and says what was wrong with it.
 *
 * Runs on every write of the option, so it must give the same answer when fed its own output. WordPress runs it
 * twice on the first save ever.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Settings_Input {

    /** What looks like a language code: es, haw, zh-CN, mni_Mtei. Whether Google knows it is another matter. */
    const CODE = '/^[a-z]{2,3}([-_][a-z0-9]{2,8})?$/i';

    /** What the page scanner can match: one class or one id. */
    const SELECTOR = '/^[.#][^\s.#>+~\[\]"\',]+$/';

    /** @return array The value to store. */
    public function sanitize( $input ): array {
        $input    = (array) $input;
        $previous = Anchor_Translate_Module::options();
        // Only switched off (clean-up does this): store it as asked, language list untouched.
        if ( empty( $input['enabled'] ) && array_diff_key( $input, [ 'enabled' => 0 ] ) === array_diff_key( $previous, [ 'enabled' => 0 ] ) ) {
            return [ 'enabled' => false ] + $input;
        }
        // What the engine serves now, however it was written.
        $kept = ( new Anchor_Translate_Language( $previous ) )->get_enabled();

        $parsed    = self::parse( (string) ( $input['languages'] ?? $previous['languages'] ), $kept );
        $languages = $parsed['languages'];
        foreach ( [ 'problems' => 'error', 'changes' => 'warning' ] as $list => $type ) {
            foreach ( $parsed[ $list ] as $message ) {
                $this->report( $message, $type );
            }
        }
        if ( ! $languages ) {
            $languages = $kept ?: [ 'en' => 'English' ];
            $this->report( __( 'The language list had no usable line, so the previous list was kept.', 'anchor-schema' ), 'error' );
        }

        [ $default, $languages ] = $this->default_language(
            sanitize_text_field( $input['default_language'] ?? $previous['default_language'] ),
            (string) $previous['default_language'],
            $languages,
            $kept
        );

        $output = [
            'enabled'           => ! empty( $input['enabled'] ),
            'default_language'  => $default,
            'languages'         => self::lines_of( $languages ),
            'exclude_selectors' => sanitize_textarea_field( $input['exclude_selectors'] ?? '' ),
            'preserve_phrases'  => sanitize_textarea_field( $input['preserve_phrases'] ?? '' ),
        ];

        $this->check_selectors( $output['exclude_selectors'] );
        $others = array_values( array_diff( array_keys( $languages ), [ $default ] ) );
        foreach ( Anchor_Translate_Slug_Conflicts::find( $others ) as $warning ) {
            $this->report( $warning, 'warning' );
        }
        $this->announce_languages( array_diff( $others, array_keys( $kept ) ), $output['enabled'], ! empty( $previous['enabled'] ) );
        return $output;
    }

    /**
     * @param array $kept code => name of the languages already served: their codes are accepted as they are,
     *                    so that no address changes. New ones must be codes Google can translate into.
     * @return array{languages: array<string,string>, problems: string[], changes: string[]}
     */
    private static function parse( string $raw, array $kept ): array {
        $languages = [];
        $problems  = [];
        $changes   = [];
        $seen      = [];
        foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $number => $line ) {
            $line = trim( $line );
            if ( '' === $line ) {
                continue;
            }
            [ $code, $label ] = array_map( 'trim', explode( ':', $line, 2 ) ) + [ '', '' ];
            $code             = sanitize_text_field( $code );
            $label            = sanitize_text_field( $label );
            $served           = isset( $kept[ $code ] );
            $known            = $served ? $code : Anchor_Translate_Target_Codes::canonical( $code );
            if ( '' === $code || ( ! $served && ! preg_match( self::CODE, $code ) ) ) {
                $why = __( 'The part before the colon is not a language code such as es or zh-CN.', 'anchor-schema' );
            } elseif ( null === $known ) {
                $why = Anchor_Translate_Target_Codes::explain( $code );
            } elseif ( isset( $languages[ $known ] ) || ( ! $served && isset( $seen[ Anchor_Translate_Target_Codes::normal( $known ) ] ) ) ) {
                $why = __( 'That language is already in the list.', 'anchor-schema' );
            } else {
                if ( '' === $label ) {
                    $label = strtoupper( $known );
                    /* translators: 1: line number, 2: the line as typed, 3: the line as saved */
                    $changes[] = sprintf( __( 'Language line %1$d “%2$s” had no name, so it was saved as “%3$s”.', 'anchor-schema' ), $number + 1, $line, "$known:$label" );
                } elseif ( $known !== $code ) {
                    /* translators: 1: line number, 2: the line as typed, 3: the line as saved */
                    $changes[] = sprintf( __( 'Language line %1$d “%2$s” was saved as “%3$s”, the way Google writes the code.', 'anchor-schema' ), $number + 1, $line, "$known:$label" );
                }
                $mistake = $served ? null : Anchor_Translate_Target_Codes::EASILY_MISTAKEN[ $known ] ?? null;
                if ( $mistake ) {
                    /* translators: 1: code, 2: its language, 3: another language, 4: that language's code */
                    $changes[] = sprintf( __( '“%1$s” is the code for %2$s. For %3$s use “%4$s”.', 'anchor-schema' ), $known, $mistake[0], $mistake[1], $mistake[2] );
                }
                $seen[ Anchor_Translate_Target_Codes::normal( $known ) ] = true;
                $languages[ $known ] = $label;
                continue;
            }
            /* translators: 1: line number, 2: the line as typed, 3: reason, a full sentence */
            $problems[] = sprintf( __( 'Language line %1$d “%2$s” was left out. %3$s', 'anchor-schema' ), $number + 1, $line, $why );
        }
        return [ 'languages' => $languages, 'problems' => $problems, 'changes' => $changes ];
    }

    /** @return array{0:string, 1:array<string,string>} The default language, and a list that contains it. */
    private function default_language( string $wanted, string $previous, array $languages, array $kept ): array {
        foreach ( isset( $languages[ $wanted ] ) ? [ $wanted ] : array_keys( $languages ) as $code ) {
            if ( Anchor_Translate_Target_Codes::same( (string) $code, $wanted ) ) {
                return [ (string) $code, $languages ];
            }
        }
        if ( isset( $languages[ $previous ] ) ) {
            /* translators: 1: code typed, 2: code kept */
            $this->report( sprintf( __( '“%1$s” is not in the language list, so the default language stays “%2$s”.', 'anchor-schema' ), $wanted, $previous ), 'warning' );
            return [ $previous, $languages ];
        }
        $code  = Anchor_Translate_Target_Codes::canonical( $wanted ) ?? ( preg_match( self::CODE, $previous ) ? $previous : 'en' );
        $label = $kept[ $code ] ?? ( 'en' === $code ? 'English' : strtoupper( $code ) );
        /* translators: %s: the line added, such as en:English */
        $this->report( sprintf( __( 'The default language must be in the list, so “%s” was added to it.', 'anchor-schema' ), "$code:$label" ), 'warning' );
        return [ $code, [ $code => $label ] + $languages ];
    }

    private static function lines_of( array $languages ): string {
        $lines = [];
        foreach ( $languages as $code => $label ) {
            $lines[] = "$code:$label";
        }
        return implode( "\n", $lines );
    }

    private function check_selectors( string $selectors ): void {
        $unusable = array_filter( array_map( 'trim', explode( "\n", $selectors ) ), static function ( $line ) {
            return '' !== $line && ! preg_match( self::SELECTOR, $line );
        } );
        foreach ( $unusable as $line ) {
            /* translators: %s: the line as typed */
            $this->report( sprintf( __( 'Exclude line “%s” does nothing. Each line must be one class (.name) or one ID (#name).', 'anchor-schema' ), $line ), 'warning' );
        }
    }

    /** A new language means the whole site is bought again in it: say so, and whether the pool can cover it. */
    private function announce_languages( array $added, bool $on, bool $was_on ): void {
        if ( ! $added ) {
            return;
        }
        // The size of the site is what one language already needed, and each new one needs that again.
        $stored = array_column( Anchor_Translate_Phrase_Store::counts(), 'characters' );
        $needed = ( $stored ? max( $stored ) : 150000 ) * count( $added );

        $message = sprintf(
            /* translators: 1: language codes, 2: characters, 3: price */
            __( 'New language added (%1$s). Its pages will be bought from Google as they are visited: about %2$s characters, or %3$s at list price.', 'anchor-schema' ),
            implode( ', ', $added ),
            number_format_i18n( $needed ),
            Anchor_Translate_Status_Panel::cost( $needed )
        );
        if ( ! $stored ) {
            $message .= ' ' . __( 'This is a guess based on a site of about 70 pages.', 'anchor-schema' );
        }
        if ( ! $on ) {
            $this->report( $message . ' ' . __( 'Nothing is bought until translation is switched on.', 'anchor-schema' ), 'info' );
            return;
        }

        $allowance = Anchor_Translate_Spend_Ledger::allowance();
        $left      = $was_on ? Anchor_Translate_Spend_Ledger::warm_remaining() : $allowance; // Switching on fills it.
        if ( $left >= $needed ) {
            $this->report( $message, 'info' );
            return;
        }
        $message .= ' ' . sprintf(
            /* translators: 1: characters left, 2: daily limit */
            __( 'Only %1$s first-run characters are left, so this may take several days at %2$s characters a day.', 'anchor-schema' ),
            number_format_i18n( $left ),
            number_format_i18n( Anchor_Translate_Spend_Ledger::limit() )
        );
        // The button is only there while the pool is below full.
        if ( $was_on && $left < $allowance && get_option( Anchor_Translate_Schema::VERSION_OPTION ) === Anchor_Translate_Schema::VERSION ) {
            $message .= ' ' . __( 'To do it sooner, use “Refill first-run allowance” below.', 'anchor-schema' );
        }
        $this->report( $message, 'warning' );
    }

    /** Once, however often the value is sanitised. */
    private function report( string $message, string $type ): void {
        if ( ! function_exists( 'add_settings_error' ) ) {
            return;
        }
        $said = wp_list_pluck( get_settings_errors( Anchor_Translate_Module::OPTION_KEY ), 'message' );
        // WordPress leaves out its own "Settings saved." when there is any other message.
        if ( ! $said ) {
            add_settings_error( Anchor_Translate_Module::OPTION_KEY, 'at_saved', esc_html__( 'Settings saved.', 'anchor-schema' ), 'success' );
        }
        $message = esc_html( $message ); // WordPress prints it as HTML.
        if ( in_array( $message, $said, true ) ) {
            return;
        }
        add_settings_error( Anchor_Translate_Module::OPTION_KEY, 'at_' . md5( $message ), $message, $type );
    }
}
