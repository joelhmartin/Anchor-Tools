<?php
/**
 * Anchor Translate — cleans what is saved on the settings screen and says what was wrong with it.
 *
 * Runs on every write of the option, so it must give the same answer when fed its own output. WordPress runs it
 * twice on the first save ever.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Settings_Input {

    /** Google's codes: es, haw, zh-CN, mni-Mtei. */
    const CODE = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/';

    /** What the page scanner can match: one class or one id. */
    const SELECTOR = '/^[.#][^\s.#>+~\[\]"\',]+$/';

    /** @return array The value to store. */
    public function sanitize( $input ): array {
        $input    = (array) $input;
        $previous = Anchor_Translate_Module::options();
        $kept     = self::parse( (string) $previous['languages'] )['languages'];

        $parsed    = self::parse( (string) ( $input['languages'] ?? $previous['languages'] ) );
        $languages = $parsed['languages'];
        foreach ( $parsed['problems'] as $problem ) {
            $this->report( $problem, 'error' );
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
        if ( $output['enabled'] && ! empty( $previous['enabled'] ) ) {
            $this->check_pool( array_diff( $others, array_keys( $kept ) ) );
        }
        return $output;
    }

    /** @return array{languages: array<string,string>, problems: string[]} */
    private static function parse( string $raw ): array {
        $languages = [];
        $problems  = [];
        $seen      = [];
        foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $number => $line ) {
            $line = trim( $line );
            if ( '' === $line ) {
                continue;
            }
            [ $code, $label ] = array_map( 'trim', explode( ':', $line, 2 ) ) + [ '', '' ];
            $label            = sanitize_text_field( $label );
            if ( ! preg_match( self::CODE, $code ) ) {
                $why = __( 'the part before the colon is not a language code such as es or zh-CN', 'anchor-schema' );
            } elseif ( '' === $label ) {
                $why = __( 'it has no name. Write it as code:Name, for example es:Español', 'anchor-schema' );
            } elseif ( isset( $seen[ strtolower( $code ) ] ) ) {
                $why = __( 'that language is already in the list', 'anchor-schema' );
            } else {
                $seen[ strtolower( $code ) ] = true;
                $languages[ $code ]          = $label;
                continue;
            }
            /* translators: 1: line number, 2: the line as typed, 3: reason */
            $problems[] = sprintf( __( 'Language line %1$d “%2$s” was left out: %3$s.', 'anchor-schema' ), $number + 1, $line, $why );
        }
        return [ 'languages' => $languages, 'problems' => $problems ];
    }

    /** @return array{0:string, 1:array<string,string>} The default language, and a list that contains it. */
    private function default_language( string $wanted, string $previous, array $languages, array $kept ): array {
        if ( isset( $languages[ $wanted ] ) ) {
            return [ $wanted, $languages ];
        }
        if ( isset( $languages[ $previous ] ) ) {
            /* translators: 1: code typed, 2: code kept */
            $this->report( sprintf( __( '“%1$s” is not in the language list, so the default language stays “%2$s”.', 'anchor-schema' ), $wanted, $previous ), 'warning' );
            return [ $previous, $languages ];
        }
        $code  = preg_match( self::CODE, $wanted ) ? $wanted : ( preg_match( self::CODE, $previous ) ? $previous : 'en' );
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

    /** A new language means the whole site is bought again in it. Say when the first-run pool cannot cover that. */
    private function check_pool( array $added ): void {
        if ( ! $added || get_option( Anchor_Translate_Schema::VERSION_OPTION ) !== Anchor_Translate_Schema::VERSION ) {
            return;
        }
        // The size of the site is what one language already needed; before any is stored, half a full pool.
        $stored = array_column( Anchor_Translate_Phrase_Store::counts(), 'characters' );
        $needed = $stored ? max( $stored ) : intdiv( Anchor_Translate_Spend_Ledger::allowance(), 2 );
        $left   = Anchor_Translate_Spend_Ledger::warm_remaining();
        if ( $left >= $needed ) {
            return;
        }
        $this->report( sprintf(
            /* translators: 1: characters left, 2: daily limit */
            __( 'New language added. Only %1$s first-run characters are left, which may not cover the whole site. Pages will be translated over several days, %2$s characters a day. To do it sooner, use “Refill first-run allowance” below.', 'anchor-schema' ),
            number_format_i18n( $left ),
            number_format_i18n( Anchor_Translate_Spend_Ledger::limit() )
        ), 'warning' );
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
