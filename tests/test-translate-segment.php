<?php
/**
 * Translate: turning inline HTML into a wire string and back. Output is printed into live pages, so
 * nothing a translation contains may become markup.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Segment extends Anchor_Translate_TestCase {

	private const SENTENCE = 'Call <strong class="x">today</strong> for a <a href="/x">free</a> visit.';

	private function encode( string $html, array $preserve = [] ): Anchor_Translate_Segment {
		return Anchor_Translate_Segment::encode( $html, $preserve );
	}

	/** Identity translations for every text run of a segment. */
	private function echo_runs( Anchor_Translate_Segment $segment ): array {
		$out = [];
		foreach ( $segment->runs() as $run ) {
			$out[ $run->wire ] = $run->wire;
		}
		return $out;
	}

	public function test_inline_tags_become_bare_numbered_placeholders() {
		$this->assertSame( 'Call <b id="1">today</b> for a <a id="2">free</a> visit.', $this->encode( self::SENTENCE )->wire );
	}

	public function test_a_reordered_translation_gets_the_original_tags_back() {
		$out = $this->encode( self::SENTENCE )->decode( 'Una visita <a id="2">gratis</a>: llame <b id="1">hoy</b>.' );
		$this->assertSame( 'Una visita <a href="/x">gratis</a>: llame <strong class="x">hoy</strong>.', $out );
	}

	public function test_broken_placeholders_are_rejected() {
		$segment = $this->encode( self::SENTENCE );
		foreach ( [
			'missing'        => 'Llame <b id="1">hoy</b>.',
			'duplicated'     => '<b id="1">a</b> <b id="1">b</b> <a id="2">c</a>',
			'crossed'        => '<b id="1">a <a id="2">b</b> c</a>',
			'unclosed'       => '<b id="1">a</b> <a id="2">c',
			'stray close'    => '<b id="1">a</b> <a id="2">c</a></a>',
			'wrong element'  => '<a id="1">a</a> <a id="2">c</a>',
			'unknown id'     => '<b id="1">a</b> <a id="2">c</a> <b id="3">d</b>',
			'no id'          => '<b>a</b> <a id="2">c</a> <b id="1">d</b>',
			'emptied link'   => '<b id="1">hoy</b> <a id="2"></a> gratis',
			'empty response' => '',
		] as $name => $response ) {
			$this->assertNull( $segment->decode( $response ), $name );
		}
	}

	public function test_markup_in_a_response_is_printed_as_text() {
		$out = $this->encode( self::SENTENCE )->decode( '<img src=x onerror=alert(1)> <b id="1" onclick="x()">hoy</b> <script>y()</script> <a id="2" href="javascript:z">g</a> &lt;iframe&gt;' );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $out );
		$this->assertStringContainsString( '&lt;script&gt;y()&lt;/script&gt;', $out );
		$this->assertStringContainsString( '&lt;iframe&gt;', $out );
		$this->assertStringContainsString( '<strong class="x">hoy</strong>', $out );
		$this->assertStringContainsString( '<a href="/x">g</a>', $out );
		$this->assertDoesNotMatchRegularExpression( '/<(img|script|iframe)|onclick|javascript:/', str_replace( '&lt;img src=x onerror=alert(1)&gt;', '', $out ) );
	}

	public function test_a_tagless_phrase_never_emits_markup() {
		$out = $this->encode( 'Hello there' )->decode( '<b id="9">Hola</b> <svg onload=x>&amp;' );
		$this->assertSame( 'Hola &lt;svg onload=x&gt;&amp;', $out );
	}

	public function test_void_elements_and_comments() {
		$segment = $this->encode( 'One<br class="a">two<!-- n -->three' );
		$this->assertSame( 'One<br id="1">two<b id="2"></b>three', $segment->wire );
		$this->assertSame( 'Uno<br class="a">dos<!-- n -->tres', $segment->decode( 'Uno<br id="1">dos<b id="2"></b>tres' ) );
		$this->assertNull( $segment->decode( 'Uno<br id="1">dos<b id="2">x</b>tres' ) );
	}

	public function test_skipped_elements_are_not_sent() {
		$segment = $this->encode( 'Run <code>rm -rf</code> or <span translate="no">Jane</span> now <svg viewBox="0 0 1 1"><title>Icon</title></svg> ok' );
		$this->assertSame( 'Run <b id="1"></b> or <b id="2"></b> now <b id="3"></b> ok', $segment->wire );
		$this->assertStringContainsString( '<span translate="no">Jane</span>', $segment->decode( $segment->wire ) );
	}

	public function test_edges_and_wrappers_stay_out_of_the_wire() {
		$html    = "\n  <a href=\"/b\" class=\"btn\"><i class=\"fa fa-x\"></i> <span>Book <em>now</em></span><br></a> ";
		$segment = $this->encode( $html );
		$this->assertSame( 'Book <b id="1">now</b>', $segment->wire );
		$this->assertSame( $html, $segment->decode( $segment->wire ) );
		$this->assertSame(
			"\n  <a href=\"/b\" class=\"btn\"><i class=\"fa fa-x\"></i> <span>Reserve <em>ya</em></span><br></a> ",
			$segment->decode( ' Reserve <b id="1">ya</b> ' )
		);
	}

	public function test_entities_and_literal_characters_make_one_phrase() {
		$this->assertSame( $this->encode( 'We’re open' )->wire, $this->encode( 'We&#8217;re open' )->wire );
		$this->assertSame( $this->encode( 'Tom &amp; Jerry' )->wire, Anchor_Translate_Segment::plain( 'Tom & Jerry', [] )->wire );
		$this->assertSame( $this->encode( '<h2>Our team</h2>' )->wire, Anchor_Translate_Segment::plain( ' Our team ', [] )->wire );
	}

	public function test_plain_decodes_to_unescaped_text() {
		$segment = Anchor_Translate_Segment::plain( ' Say "hi" <now> & go ', [] );
		$this->assertSame( 'Say "hi" &lt;now&gt; &amp; go', $segment->wire );
		$this->assertSame( ' Di "hola" <ya> & ve ', $segment->decode( 'Di &quot;hola&quot; &lt;ya&gt; &amp; ve' ) );
		$this->assertSame( ' <img src=x> ', $segment->decode( '<img src=x>' ), 'Plain output is the caller’s to escape.' );
	}

	public function test_preserved_phrases_return_verbatim() {
		$segment = $this->encode( 'Visit Acme Corp today', [ 'Acme Corp' ] );
		$this->assertSame( 'Visit <span translate="no" id="1">Acme Corp</span> today', $segment->wire );
		$this->assertSame( 'Hoy Acme Corp', $segment->decode( 'Hoy <span translate="no" id="1">Cumbre SA</span>' ) );
		$this->assertNull( $segment->decode( 'Hoy Acme Corp' ) );

		$plain = Anchor_Translate_Segment::plain( 'Visit Acme Corp today', [ 'Acme Corp' ] );
		$this->assertSame( $segment->wire, $plain->wire );
		$this->assertSame( 'Acme Corp hoy', $plain->decode( '<span id="1" translate="no">x</span> hoy' ) );
	}

	public function test_nested_preserve_phrases_leave_no_marker() {
		$segment = $this->encode( 'Get Token Plus or Token here', [ 'Token', 'Token Plus' ] );
		$this->assertSame( 'Get <span translate="no" id="1">Token Plus</span> or <span translate="no" id="2">Token</span> here', $segment->wire );
		$this->assertSame( 'Get Token Plus or Token here', $segment->decode( $segment->wire ) );
		$this->assertSame( 'token', $this->encode( 'token', [ 'Token' ] )->wire, 'Matching is case sensitive.' );
	}

	public function test_text_without_letters_is_nothing_to_translate() {
		foreach ( [ '(480) 555-1234', '<i class="fa"></i> ', '<span>24/7</span>', 'Acme Corp', '<code>abc</code>', '', "bad \xC3\x28 bytes" ] as $html ) {
			$segment = $this->encode( $html, [ 'Acme Corp' ] );
			$this->assertFalse( $segment->translatable(), $html );
			$this->assertSame( '', $segment->wire, $html );
			$this->assertSame( [], $segment->runs(), $html );
		}
		$this->assertTrue( $this->encode( 'שלום' )->translatable() );
		$this->assertTrue( $this->encode( '中文' )->translatable() );
	}

	public function test_unbalanced_input_translates_the_text_runs_and_keeps_every_tag() {
		$html    = 'text</span> more <b class="y">bold';
		$segment = $this->encode( $html );
		$this->assertSame( '', $segment->wire );
		$this->assertTrue( $segment->translatable() );
		$this->assertNull( $segment->decode( 'anything' ) );
		$this->assertSame( [ 'text', 'more', 'bold' ], array_column( $segment->runs(), 'wire' ) );
		$this->assertSame( 'texto</span> más <b class="y">negrita', $segment->assemble( [ 'text' => 'texto', 'more' => 'más', 'bold' => 'negrita' ] ) );
		$this->assertNull( $segment->assemble( [ 'text' => 'texto' ] ), 'A missing run means no result.' );
	}

	public function test_unbalanced_skipped_content_is_never_a_run() {
		$this->assertSame( [ 'Say' ], array_column( $this->encode( 'Say <code>secret' )->runs(), 'wire' ) );
		$this->assertSame( [ 'after' ], array_column( $this->encode( 'secret</code> after' )->runs(), 'wire' ) );
	}

	public function test_runs_can_be_assembled_into_a_valid_wire_translation() {
		$segment = $this->encode( self::SENTENCE );
		$wire    = $segment->assemble_wire( [ 'Call' => 'Llame', 'today' => 'hoy', 'for a' => 'para una', 'free' => 'gratis', 'visit.' => 'visita <img>.' ] );
		$this->assertSame( 'Llame <b id="1">hoy</b> para una <a id="2">gratis</a> visita &lt;img&gt;.', $wire );
		$this->assertSame( 'Llame <strong class="x">hoy</strong> para una <a href="/x">gratis</a> visita &lt;img&gt;.', $segment->decode( $wire ) );
	}

	public function test_generated_snippets_round_trip_exactly() {
		mt_srand( 1234 );
		$preserve = [ 'Acme Corp', 'Token Plus', 'Token' ];
		for ( $i = 0; $i < 3000; $i++ ) {
			$html    = $this->snippet( 0 );
			$segment = $this->encode( $html, $preserve );
			if ( ! $segment->translatable() ) {
				continue;
			}
			$this->assertSame( $html, $segment->decode( $segment->wire ), $html . ' => ' . $segment->wire );
			$this->assertSame( $html, $segment->assemble( $this->echo_runs( $segment ) ), $html );

			// Dropping one tag leaves an unbalanced run: every byte must still come back.
			$broken = preg_replace( '#</(?:em|strong|a|span)>#', '', $html, 1 );
			$other  = $this->encode( $broken, $preserve );
			if ( $broken !== $html && $other->translatable() ) {
				$this->assertSame( $broken, $other->assemble( $this->echo_runs( $other ) ), $broken );
			}
		}
		mt_srand();
	}

	private function snippet( int $depth ): string {
		$leaves = [ 'Hello', 'world', ' ', '  ', "\n\t", '.', ', ', '42', 'Acme Corp', 'Token Plus', 'Token', 'niño', '中文', 'We’re', '&amp;', '&lt;b&gt;', '"q"', '<br>', '<br/>', '<img src="a.png" alt="x > y">', '<i class="fa"></i>', '<!-- c -->', '<code>a &lt; b</code>', "<svg viewBox='0 0 1 1'><path d=\"M0\"/></svg>" ];
		$wraps  = [ [ '<em>', '</em>' ], [ '<strong class="x">', '</strong>' ], [ '<a href="/a?x=1&amp;y=2">', '</a>' ], [ '<span data-v="<b>">', '</span>' ] ];
		$out    = '';
		for ( $i = mt_rand( 1, 6 ); $i > 0; $i-- ) {
			if ( $depth < 3 && mt_rand( 0, 3 ) === 0 ) {
				[ $open, $close ] = $wraps[ mt_rand( 0, count( $wraps ) - 1 ) ];
				$out             .= $open . $this->snippet( $depth + 1 ) . $close;
			} else {
				$out .= $leaves[ mt_rand( 0, count( $leaves ) - 1 ) ];
			}
		}
		return $out;
	}
}
