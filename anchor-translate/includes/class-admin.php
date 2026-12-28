<?php
/**
 * Anchor Translate — the settings tab: fields, status and buttons.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class Anchor_Translate_Admin {

    const GROUP = 'anchor_translate_group';

    private $supported;
    private $actions;

    public function __construct( bool $supported ) {
        $this->supported = $supported;
        $this->actions   = new Anchor_Translate_Admin_Actions();
    }

    public function hook(): void {
        add_filter( 'anchor_settings_tabs', [ $this, 'register_tab' ], 100 );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'anchor_settings_enqueue_translate', [ $this, 'enqueue' ] );
        $this->actions->hook();
    }

    public function register_tab( $tabs ) {
        $tabs['translate'] = [
            'label'    => __( 'Translate', 'anchor-schema' ),
            'callback' => [ $this, 'render_tab_content' ],
        ];
        return $tabs;
    }

    public function enqueue(): void {
        foreach ( [ 'css', 'js' ] as $type ) {
            $file    = "anchor-translate/assets/anchor-translate-admin.$type";
            $version = (string) filemtime( Anchor_Asset_Loader::path( $file ) );
            if ( 'css' === $type ) {
                wp_enqueue_style( 'anchor-translate-admin', Anchor_Asset_Loader::url( $file ), [], $version );
            } else {
                wp_enqueue_script( 'anchor-translate-admin', Anchor_Asset_Loader::url( $file ), [ 'jquery' ], $version, true );
            }
        }
    }

    public function register_settings() {
        register_setting( self::GROUP, Anchor_Translate_Module::OPTION_KEY, [
            'type'              => 'array',
            'sanitize_callback' => [ new Anchor_Translate_Settings_Input(), 'sanitize' ],
            'default'           => [],
        ] );

        $this->section( 'at_activation', __( 'Activation', 'anchor-schema' ), __( 'Translation is off until you switch it on. While it is off there are no translated addresses and nothing is sent to Google. Add the Google API key and use the test button above first.', 'anchor-schema' ) );
        $this->field( 'at_activation', 'enabled', __( 'Activate Translation', 'anchor-schema' ), 'field_enabled' );

        $this->section( 'at_languages', __( 'Languages', 'anchor-schema' ), __( 'The default language is the one the site is written in and keeps its normal addresses. Each other language gets addresses that start with its code, such as /es/.', 'anchor-schema' ) );
        $this->field( 'at_languages', 'default_language', __( 'Default Language Code', 'anchor-schema' ), 'field_text', [ 'placeholder' => 'en' ] );
        $this->field( 'at_languages', 'languages', __( 'Enabled Languages', 'anchor-schema' ), 'field_textarea', [
            'placeholder' => "en:English\nes:Español",
            'rows'        => 6,
            'description' => __( 'One per line, written as code:Name. Include the default language.', 'anchor-schema' ),
        ] );

        $this->section( 'at_exclusions', __( 'Exclusions', 'anchor-schema' ), __( 'Keep parts of the site as they are. One entry per line.', 'anchor-schema' ) );
        $this->field( 'at_exclusions', 'exclude_selectors', __( 'Exclude CSS Selectors', 'anchor-schema' ), 'field_textarea', [
            'placeholder' => ".my-brand-widget\n#untranslated-section",
            'rows'        => 4,
            'description' => __( 'One class (.name) or ID (#name) per line. What is inside those elements is not translated. Add anything whose text changes on every visit, such as a clock or a visitor counter: each new text is bought again.', 'anchor-schema' ),
        ] );
        $this->field( 'at_exclusions', 'preserve_phrases', __( 'Preserve Phrases', 'anchor-schema' ), 'field_textarea', [
            'placeholder' => "Acme Corp\nPowered by Widget™",
            'rows'        => 4,
            'description' => __( 'Brand names and other words that must never be translated.', 'anchor-schema' ),
        ] );
    }

    private function section( string $id, string $title, string $intro ): void {
        add_settings_section( $id, $title, static function () use ( $intro ) {
            echo '<p>' . esc_html( $intro ) . '</p>';
        }, Anchor_Translate_Module::PAGE_SLUG );
    }

    private function field( string $section, string $key, string $title, string $callback, array $args = [] ): void {
        add_settings_field( $key, $title, [ $this, $callback ], Anchor_Translate_Module::PAGE_SLUG, $section, [ 'key' => $key ] + $args );
    }

    public function field_enabled() {
        printf(
            '<label><input type="checkbox" name="%s[enabled]" value="1" %s /> %s</label>',
            esc_attr( Anchor_Translate_Module::OPTION_KEY ),
            checked( ! empty( Anchor_Translate_Module::options()['enabled'] ), true, false ),
            esc_html__( 'Show the site in the other languages', 'anchor-schema' )
        );
        echo '<p class="description">' . esc_html__( 'The [anchor_translate_switcher] shortcode only shows while this is on. Switching it on grants the first-run allowance.', 'anchor-schema' ) . '</p>';
    }

    public function field_text( $args ) {
        printf(
            '<input type="text" name="%s[%s]" value="%s" class="small-text" placeholder="%s" />',
            esc_attr( Anchor_Translate_Module::OPTION_KEY ),
            esc_attr( $args['key'] ),
            esc_attr( Anchor_Translate_Module::options()[ $args['key'] ] ?? '' ),
            esc_attr( $args['placeholder'] ?? '' )
        );
    }

    public function field_textarea( $args ) {
        printf(
            '<textarea name="%s[%s]" class="large-text" rows="%d" placeholder="%s">%s</textarea>',
            esc_attr( Anchor_Translate_Module::OPTION_KEY ),
            esc_attr( $args['key'] ),
            (int) ( $args['rows'] ?? 5 ),
            esc_attr( $args['placeholder'] ?? '' ),
            esc_textarea( Anchor_Translate_Module::options()[ $args['key'] ] ?? '' )
        );
        echo '<p class="description">' . esc_html( $args['description'] ?? '' ) . '</p>';
    }

    public function render_tab_content() {
        ( new Anchor_Translate_Status_Panel( Anchor_Translate_Module::options(), $this->supported ) )->render();
        ?>
        <form method="post" action="options.php">
            <?php
            settings_fields( self::GROUP );
            do_settings_sections( Anchor_Translate_Module::PAGE_SLUG );
            submit_button();
            ?>
        </form>

        <hr />
        <h2><?php esc_html_e( 'Shortcode', 'anchor-schema' ); ?></h2>
        <p><?php esc_html_e( 'Place this shortcode anywhere to display the language switcher:', 'anchor-schema' ); ?></p>
        <code>[anchor_translate_switcher]</code>
        <p class="description"><?php esc_html_e( 'Styles: flags (default), text, both, code, flags_code. Example: [anchor_translate_switcher style="both"]', 'anchor-schema' ); ?></p>

        <hr />
        <h2><?php esc_html_e( 'Deactivate &amp; Clean Up', 'anchor-schema' ); ?></h2>
        <p><?php esc_html_e( 'Switches translation off, deletes all stored translations and clears page caches. Stored translations cannot be brought back: switching on again buys them again. Today’s spending count is kept.', 'anchor-schema' ); ?></p>
        <?php
        Anchor_Translate_Admin_Actions::button( Anchor_Translate_Admin_Actions::CLEANUP, __( 'Deactivate & Clean Up', 'anchor-schema' ), __( 'Click again to deactivate', 'anchor-schema' ) );
    }
}
