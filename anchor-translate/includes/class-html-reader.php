<?php
/**
 * Anchor Translate — WordPress's HTML Tag Processor, plus where each token sits in the document.
 *
 * Needs next_token() (WordPress 6.5); on anything older the class is not defined and pages stay as they are.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! method_exists( 'WP_HTML_Tag_Processor', 'next_token' ) ) {
    return;
}

class Anchor_Translate_Html_Reader extends WP_HTML_Tag_Processor {

    /** @return int[]|null [ first byte, byte after the last ] of the token just read. */
    public function span(): ?array {
        if ( ! $this->set_bookmark( 'here' ) ) {
            return null;
        }
        $start = $this->bookmarks['here']->start;
        $end   = $start + $this->bookmarks['here']->length;

        // WordPress 6.5 measures a tag up to, not including, its ">".
        if ( '#tag' === $this->get_token_type() && '>' !== $this->html[ $end - 1 ] ) {
            $closer = strpos( $this->html, '>', $end );
            $end    = false === $closer ? strlen( $this->html ) : $closer + 1;
        }
        return [ $start, $end ];
    }

    /**
     * Read what follows as SVG, MathML or HTML again. Inside the first two, <title/> and <style/> are complete
     * elements rather than the start of raw text. Only WordPress 6.7+ can tell them apart.
     */
    public function read_as( string $namespace ): bool {
        return method_exists( $this, 'change_parsing_namespace' ) && $this->change_parsing_namespace( $namespace );
    }
}
