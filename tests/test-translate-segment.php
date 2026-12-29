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

	/** What Google really answered on 2026-12-28: it puts a space between a closing tag and the mark after it. */
	public function captured_spaces(): array {
		return [
			'commas and a full stop' => [
				'We treat <a href="/tmj/">TMJ disorders</a>, <a href="/sleep/">sleep apnea</a> and <a href="/pain/">facial pain</a>.',
				'Tratamos <a id="1">trastornos de la articulación temporomandibular</a> , <a id="2">apnea del sueño</a> y <a id="3">dolor facial</a> .',
				'Tratamos <a href="/tmj/">trastornos de la articulación temporomandibular</a>, <a href="/sleep/">apnea del sueño</a> y <a href="/pain/">dolor facial</a>.',
			],
			'colons'                 => [
				'Step <span>1</span>: fill in <a href="/form/">the form</a>. Step <span>2</span>: <strong>relax</strong>.',
				'Paso <b id="1">1</b> : rellena <a id="2">el formulario</a> . Paso <b id="3">2</b> : <b id="4">relájate</b> .',
				'Paso <span>1</span>: rellena <a href="/form/">el formulario</a>. Paso <span>2</span>: <strong>relájate</strong>.',
			],
			'question mark'          => [
				'What&rsquo;s the difference between a <b>crown</b> and a <b>bridge</b>?',
				'¿Cuál es la diferencia entre una <b id="1">corona</b> y un <b id="2">puente</b> ?',
				'¿Cuál es la diferencia entre una <b>corona</b> y un <b>puente</b>?',
			],
			'preserved phrases'      => [
				'Try <span class="brand">SmartXide</span>, the laser by Acme Corp, for <span style="color:red">faster healing</span>.',
				'Pruebe <b id="1"><span translate="no" id="2">SmartXide</span></b> , el láser de <span translate="no" id="3">Acme Corp</span> , para <b id="4">una curación más rápida</b> .',
				'Pruebe <span class="brand">SmartXide</span>, el láser de Acme Corp, para <span style="color:red">una curación más rápida</span>.',
			],
		];
	}

	/** @dataProvider captured_spaces */
	public function test_a_space_google_puts_before_punctuation_is_removed( string $html, string $answer, string $expected ) {
		$this->assertSame( $expected, $this->encode( $html, [ 'Acme Corp', 'SmartXide' ] )->decode( $answer, 'es' ) );
	}

	public function test_only_a_space_that_does_not_belong_there_is_removed() {
		$segment = $this->encode( '<b>Why</b>? Read <a href="/x">this</a>, now.' );
		$answer  = '<b id="1">Un</b> ? Deux <a id="2">trois</a> , quatre.';
		$this->assertSame( '<b>Un</b>? Deux <a href="/x">trois</a>, quatre.', $segment->decode( $answer, 'es' ) );
		foreach ( [ 'fr', 'fr-FR', 'fr-CA', 'FR_ca' ] as $french ) {
			$this->assertSame( '<b>Un</b> ? Deux <a href="/x">trois</a>, quatre.', $segment->decode( $answer, $french ), $french );
		}
		$this->assertSame( "<b>Un</b>\u{00A0}: deux <a href=\"/x\">trois</a>.", $segment->decode( '<b id="1">Un</b>&nbsp;: deux <a id="2">trois</a> .', 'fr' ) );
		$this->assertSame( '<b>一</b>。<a href="/x">二</a>，三', $segment->decode( '<b id="1">一</b> 。<a id="2">二</a> ，三', 'zh-CN' ) );
		$this->assertSame( '<b>a</b>؟ <a href="/x">b</a>، c', $segment->decode( '<b id="1">a</b> ؟ <a id="2">b</a> ، c', 'ar' ) );

		foreach ( [ '<b id="1">a</b> .5 <a id="2">b</a> ...', '<b id="1">a</b> - <a id="2">b</a> (c)', 'a , <b id="1">b</b> c <a id="2">d</a>' ] as $kept ) {
			$this->assertSame( str_replace( [ ' id="1"', ' id="2"' ], [ '', ' href="/x"' ], $kept ), $segment->decode( $kept, 'es' ) );
		}

		$spaced = $this->encode( 'Hours <b>today</b> : nine to <a href="/x">five</a> .' );
		$this->assertSame( 'Horas <b>hoy</b> : de nueve a <a href="/x">cinco</a> .', $spaced->decode( 'Horas <b id="1">hoy</b> : de nueve a <a id="2">cinco</a> .', 'es' ), 'The page writes it like that itself.' );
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
		$this->assertSame( 'One<br id="1">two<br id="2">three', $segment->wire );
		$this->assertSame( 'Uno<br class="a">dos<!-- n -->tres', $segment->decode( 'Uno<br id="1">dos<br id="2">tres' ) );
		$this->assertNull( $segment->decode( 'Uno<br id="1">dos<b id="2">x</b>tres' ) );
	}

	public function test_skipped_elements_are_not_sent() {
		$segment = $this->encode( 'Run <code>rm -rf</code> or <span translate="no">Jane</span> now <svg viewBox="0 0 1 1"><title>Icon</title></svg> ok' );
		$this->assertSame( 'Run <br id="1"> or <br id="2"> now <br id="3"> ok', $segment->wire );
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

	public function test_an_address_is_never_translated_even_with_a_break_in_it() {
		$link    = '<a href="mailto:webforms@acme.com">webforms@<wbr>acme.com</a>';
		$segment = $this->encode( "<span>Need a hand</span><span>$link</span>" );
		$this->assertSame( '<b id="1">Need a hand</b><span translate="no" id="2">webforms@acme.com</span>', $segment->wire );
		$this->assertSame( "<span>Ayuda</span><span>$link</span>", $segment->decode( '<b id="1">Ayuda</b><span translate="no" id="2">Formularios web@ acme.com</span>' ) );

		$segment = $this->encode( 'Write to webforms@acme.com or see https://acme.com/free-visit.' );
		$this->assertSame( 'Write to <span translate="no" id="1">webforms@acme.com</span> or see <span translate="no" id="2">https://acme.com/free-visit</span>.', $segment->wire );
		$this->assertSame( 'Write to webforms@acme.com or see https://acme.com/free-visit.', $segment->decode( $segment->wire ) );

		$unbalanced = $this->encode( "</i>Call webforms@<wbr>acme.com" );
		$this->assertSame( [ 'Call' ], array_map( static function ( $run ) {
			return $run->wire;
		}, $unbalanced->runs() ) );
		$this->assertSame( '</i>Llame webforms@<wbr>acme.com', $unbalanced->assemble( [ 'Call' => 'Llame' ] ) );

		$this->assertFalse( $this->encode( $link )->translatable() );
		$this->assertSame( 'Really <b id="1">...</b> yes', $this->encode( 'Really <i>...</i> yes' )->wire, 'Dots are no address.' );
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

	public function test_a_link_can_never_end_up_inside_a_link() {
		$segment = $this->encode( 'See <a href="/a">this</a> and <a href="/b">that</a> now' );
		$this->assertNull( $segment->decode( 'Ve <a id="1">esto <a id="2">eso</a></a> ya' ) );
		$this->assertNull( $segment->decode( 'Ve <a id="1"><br> <a id="2">eso</a> esto</a> ya' ) );
		$deep = $this->encode( '<em>x</em> <a href="/a">y</a> <a href="/b">z</a>' );
		$this->assertNull( $deep->decode( '<a id="2"><b id="1">x <a id="3">z</a></b></a>' ) );
	}

	public function test_an_element_without_text_is_one_atom() {
		$picture = '<picture><source srcset="a.webp"> <img src="a.jpg" alt=""></picture>';
		$segment = $this->encode( 'See ' . $picture . ' our <i class="fa"></i> <!-- c --> work' );
		$this->assertSame( 'See <br id="1"> our <br id="2"> <br id="3"> work', $segment->wire );
		$this->assertSame( 'Ve ' . $picture . ' el <i class="fa"></i> <!-- c --> trabajo', $segment->decode( 'Ve <br id="1"> el <br id="2"> <br id="3"> trabajo' ) );
		$this->assertNull( $segment->decode( 'Ve <br id="1"> <b id="2">palabra</b> <br id="3">' ), 'Nothing can be put inside an icon.' );
		$this->assertSame( 'a <br id="1"> b', $this->encode( 'a <span> <code>x</code> </span> b' )->wire );
		$this->assertSame( 'a <br id="1"> b', $this->encode( 'a <!-- c --> b' )->wire );
	}

	public function test_a_malformed_tag_leaves_the_segment_alone() {
		foreach ( [ 'Hi <a href="x>there</a>', "Hi <a title='x>there", 'Hi <img src="x', 'Hi </a', 'Hi <!x', 'Hi <b' ] as $html ) {
			$segment = $this->encode( $html );
			$this->assertFalse( $segment->translatable(), $html );
			$this->assertSame( '', $segment->wire, $html );
		}
		$this->assertTrue( $this->encode( 'a < b, 3 <4 and <<' )->translatable() );
		$this->assertTrue( $this->encode( 'Say &lt;b to me' )->translatable() );
		$this->assertTrue( $this->encode( '<a data-x=a"b title = "c>d">Go</a>' )->translatable() );
	}

	public function test_very_long_whitespace_never_leaves_unescaped_text() {
		$space = str_repeat( " \u{00A0}", 60000 );
		foreach ( [
			'&lt;img src=x onerror=alert(1)&gt;' . $space . 'z',
			'z' . $space . '&lt;img src=x onerror=alert(1)&gt;',
			$space . '&lt;img onerror=1&gt; z ' . $space,
			'<em>&lt;img onerror=1&gt;' . $space . 'z</em>',
		] as $html ) {
			$segment = $this->encode( $html );
			$this->assertTrue( $segment->translatable() );
			$out = $segment->decode( $segment->wire );
			$this->assertStringNotContainsString( '<img', $out );
			$this->assertSame( $html, $out );
		}
	}

	public function test_a_failing_regex_engine_leaves_the_page_alone() {
		$html     = ' <p class="a">&lt;img onerror=1&gt;   <a href="/x">go</a></p> ';
		$good     = $this->encode( $html );
		$previous = [ ini_get( 'pcre.backtrack_limit' ), ini_get( 'pcre.jit' ) ];
		ini_set( 'pcre.jit', '0' );
		foreach ( [ 1, 2, 5, 10, 20, 50, 100 ] as $limit ) {
			ini_set( 'pcre.backtrack_limit', (string) $limit );
			$segment = $this->encode( $html, [ 'go' ] );
			$outputs = [
				$segment->translatable() && '' !== $segment->wire ? $segment->decode( $segment->wire ) : null,
				$segment->translatable() ? $segment->assemble( $this->echo_runs( $segment ) ) : null,
				$good->decode( $good->wire ),
			];
			ini_set( 'pcre.backtrack_limit', $previous[0] );
			foreach ( $outputs as $out ) {
				$this->assertTrue( null === $out || false === strpos( $out, '<img' ), "limit $limit: $out" );
			}
		}
		ini_set( 'pcre.jit', $previous[1] );
	}

	public function test_the_rejection_marker_is_never_printed() {
		foreach ( [ 'Hello', 'A <em>b</em>' ] as $html ) {
			$this->assertNull( $this->encode( $html )->decode( Anchor_Translate_Segment::REJECTED ) );
		}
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

	private function snippet( int $depth, bool $in_link = false ): string {
		$leaves = [ 'Hello', 'world', ' ', '  ', "\n\t", '.', ', ', '42', 'Acme Corp', 'Token Plus', 'Token', 'niño', '中文', 'We’re', '&amp;', '&lt;b&gt;', '"q"', '<br>', '<br/>', '<img src="a.png" alt="x > y">', '<i class="fa"></i>', '<!-- c -->', '<code>a &lt; b</code>', "<svg viewBox='0 0 1 1'><path d=\"M0\"/></svg>" ];
		$wraps  = [ [ '<em>', '</em>' ], [ '<strong class="x">', '</strong>' ], [ '<span data-v="<b>">', '</span>' ], [ '<a href="/a?x=1&amp;y=2">', '</a>' ] ];
		$out    = '';
		for ( $i = mt_rand( 1, 6 ); $i > 0; $i-- ) {
			if ( $depth < 3 && mt_rand( 0, 3 ) === 0 ) {
				[ $open, $close ] = $wraps[ mt_rand( 0, count( $wraps ) - ( $in_link ? 2 : 1 ) ) ];
				$out             .= $open . $this->snippet( $depth + 1, $in_link || '</a>' === $close ) . $close;
			} else {
				$out .= $leaves[ mt_rand( 0, count( $leaves ) - 1 ) ];
			}
		}
		return $out;
	}

	public function test_only_real_addresses_are_kept_from_translation() {
		foreach ( [ 'info@acme.com', 'First.Last+x@acme.co.uk', 'acme.com', 'Acme.com/Visit', 'www.acme.dental', '(info@acme.com)' ] as $address ) {
			$this->assertFalse( $this->encode( $address, [] )->translatable(), $address );
		}
		foreach ( [ 'Email:info@acme.com', 'Contact.Us', 'Open.De' ] as $words ) {
			$this->assertTrue( $this->encode( $words, [] )->translatable(), $words );
		}
	}
}
