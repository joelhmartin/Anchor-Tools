<?php
/**
 * Translate: a whole page in place. What is not deliberately translated keeps its bytes.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Page extends Anchor_Translate_TestCase {

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
		delete_option( Anchor_Translate_Breaker::OPTION );
		remove_all_filters( 'anchor_translate_daily_character_limit' );
		add_filter( 'anchor_translate_daily_character_limit', static function () {
			return 10000000;
		} );
		$_SERVER['REQUEST_URI'] = '/about/';
	}

	private function identity(): void {
		$this->stub_google( static function ( $text ) {
			return $text;
		} );
	}

	private function upper(): void {
		$this->stub_google( static function ( $text ) {
			return preg_replace_callback( '/(<[^>]*>)|(&\w+;)|([^<&]+)/u', static function ( $m ) {
				return isset( $m[3] ) ? mb_strtoupper( $m[3] ) : $m[0];
			}, $text );
		} );
	}

	private function translator( array $options = [] ): Anchor_Translate_Page_Translator {
		$options += [
			'default_language'  => 'en',
			'languages'         => "en:English\nes:Español\nar:Arabic\nar-EG:Arabic\nhe:Hebrew\nfa:Persian\nur:Urdu",
			'exclude_selectors' => '',
			'preserve_phrases'  => '',
		];
		return new Anchor_Translate_Page_Translator( new Anchor_Translate_Language( $options ), new Anchor_Translate_Phrase_Buyer( 'en' ), $options );
	}

	private function fixture( string $name ): string {
		return file_get_contents( __DIR__ . '/fixtures/translate/' . $name . '.html' );
	}

	private function assert_only_lang_changes( string $html ): void {
		$this->identity();
		$result = $this->translator()->translate( $html, 'es', false );
		$this->assertSame( str_replace( '<html lang="en-US"', '<html lang="es"', $html ), $result['html'] );
		$this->assertSame( 0, $result['missing'] );
		$this->assertFalse( $result['blocked'] );
		$this->assertNotEmpty( $this->google_calls(), 'The page must really have gone through translation.' );
	}

	public function damage(): array {
		$names = [ 'conditional-comment', 'commented-script', 'alpine', 'svg', 'json-ld', 'utf8-before-charset', 'divi', 'woocommerce' ];
		return array_combine( $names, array_map( static function ( $name ) {
			return [ $name ];
		}, $names ) );
	}

	/** @dataProvider damage */
	public function test_identity_translation_leaves_every_byte( string $name ) {
		$this->assert_only_lang_changes( $this->fixture( $name ) );
	}

	/** @dataProvider damage */
	public function test_translating_never_touches_code( string $name ) {
		$this->upper();
		$html = $this->fixture( $name );
		$out  = $this->translator()->translate( $html, 'es', false )['html'];
		preg_match_all( '#<!--.*?-->|<script\b.*?</script>|<style\b.*?</style>|<svg\b.*?</svg>#s', $html, $blocks );
		foreach ( $blocks[0] as $block ) {
			$this->assertStringContainsString( $block, $out );
		}
		$this->assertNotSame( $html, $out );
	}

	public function test_a_three_megabyte_inline_script() {
		$script = '<script>var data = "' . str_repeat( '<p>x</p> ', 350000 ) . '";</script>';
		$this->assertGreaterThan( 3000000, strlen( $script ) );
		$this->assert_only_lang_changes( '<html lang="en-US"><body><p>Before</p>' . $script . '<p>After</p></body></html>' );
	}

	public function test_the_memory_estimate_is_enough_and_not_absurd() {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'Needs PHP 8.2 to measure.' );
		}
		$this->upper();
		foreach ( [
			'prose'  => '<div class="card c%1$d"><h2>Heading number %1$d here</h2><p>Some <strong>bold</strong> text %1$d with a <a href="/page-%1$d/">link</a> and more words.</p></div>',
			'links'  => '<li id="m%1$d" class="menu-item"><a href="/p%1$d/">Item %1$d</a></li>',
			'images' => '<img src="/i%1$d.jpg" alt="Photo %1$d of us" title="Title %1$d">',
			'text'   => '<p>' . str_repeat( 'Sentence %1$d with quite a lot of words in it. ', 40 ) . '</p>',
		] as $kind => $block ) {
			$html = '<!DOCTYPE html><html lang="en"><body>';
			for ( $i = 0; strlen( $html ) < 60000; $i++ ) {
				$html .= sprintf( $block, $i );
			}
			$before = memory_get_usage();
			memory_reset_peak_usage();
			$this->translator()->translate( $html . '</body></html>', 'es', false );
			$used = memory_get_peak_usage() - $before;
			$this->assertGreaterThan( $used, Anchor_Translate_Memory::needs( $html ), $kind );
			$this->assertLessThan( 4 * $used, Anchor_Translate_Memory::needs( $html ), $kind );
		}
	}

	public function test_hidden_form_fields_that_name_a_page_keep_the_language() {
		$this->identity();
		$fields = [
			'<input type="hidden" name="_wp_http_referer" value="/contact/?a=1&amp;b=2">' => '<input type="hidden" name="_wp_http_referer" value="/es/contact/?a=1&amp;b=2">',
			'<input type="hidden" name="redirect_to" value="http://example.org/event/x/" />' => '<input type="hidden" name="redirect_to" value="http://example.org/es/event/x/" />',
		];
		foreach ( [ 'name="redirect_to" value="https://partner.example/"', 'name="redirect_to" value="/wp-admin/"', 'name="redirect_to" value="refresh"', 'name="redirect_to" value=""', 'name="other" value="/contact/"' ] as $kept ) {
			$fields[ '<input type="hidden" ' . $kept . '>' ] = '<input type="hidden" ' . $kept . '>';
		}
		$fields['<input type="text" name="redirect_to" value="/contact/">'] = '<input type="text" name="redirect_to" value="/contact/">';
		foreach ( $fields as $from => $to ) {
			$this->assertStringContainsString( $to, $this->translator()->translate( '<html><body><form><p>Name</p>' . $from . '</form></body></html>', 'es', false )['html'] );
		}
	}

	public function test_block_text_and_attributes_are_translated() {
		$this->upper();
		$out = $this->translator()->translate( $this->fixture( 'coverage' ), 'es', false )['html'];

		foreach ( [
			'<html lang="es">',
			'<title>PAGE TITLE</title>',
			'<meta name="description" content="META DESCRIPTION">',
			'<meta property="og:title" content="SOCIAL TITLE">',
			'<meta property="og:description" content="SOCIAL DESCRIPTION">',
			'<meta name="twitter:title" content="BIRD TITLE">',
			'<meta name="twitter:description" content="BIRD DESCRIPTION">',
			'<h1>BLOCK HEADING</h1>',
			'<p title="PARA TITLE">CALL <strong title="STRONG TITLE">TODAY</strong> FOR A <a href="https://other.example.net/" aria-label="LINK LABEL">FREE VISIT</a>.</p>',
			'alt="PICTURE WORDS" title="PICTURE TITLE"',
			'placeholder="SEARCH WORDS" value="typed stays"',
			'<input type="submit" value="SEND NOW">',
			'<input type="button" name="b" value="PUSH ME">',
			'<input type="reset" value="START OVER">',
			'alt="GO IMAGE"',
			'value="button stays">PRESS HERE</button>',
			'<textarea placeholder="AREA HINT">textarea stays</textarea>',
			'title="MAP TITLE">fallback stays</iframe>',
			'aria-label="PICK LABEL"',
			'<option value="">CHOOSE ONE</option>',
			'<option value="Red apples">  RED   APPLES </option>',
			'<option value="g">GREEN PEARS</option>',
			'<p>BEFORE <span class="skiptranslate">skip stays</span> AFTER WORDS</p>',
			'<div data-class="my-widget" data-id="legal">DATA ATTRIBUTES TRANSLATE</div>',
			'<p>TAIL PARAGRAPH</p>',
		] as $expected ) {
			$this->assertStringContainsString( $expected, $out );
		}

		foreach ( [
			'content="leave keywords"',
			'<meta property="og:url" content="http://example.org/about/">',
			'<link rel="canonical" href="http://example.org/about/">',
			'<link rel="alternate" hreflang="en" href="http://example.org/about/">',
			'content:"style stays"',
			'var x = "script stays";',
			'value="hidden stays"',
			'value="mail stays"',
			'<input type="submit" name="action" value="keep submit">',
			'<code title="code title">code stays</code>',
			'<pre>pre stays</pre>',
			'<noscript><p>noscript stays</p></noscript>',
			'<svg aria-label="svg stays"><title>svg title stays</title><text>svg text stays</text></svg>',
			'<div class="box notranslate" title="nt title"><p>class stays</p><img alt="nt alt" src="x.png"><div>deeper stays</div>still stays</div>',
			'<p translate="no" aria-label="tn label">attr stays</p>',
		] as $expected ) {
			$this->assertStringContainsString( $expected, $out );
		}

		$this->assertCount( 1, $this->google_calls(), 'One provider call per page.' );
		$sent = wp_json_encode( $this->google_calls() );
		foreach ( [ 'style', 'script', 'typed', 'hidden', 'mail', 'button', 'textarea', 'fallback', 'code', 'pre', 'noscript', 'svg title', 'svg text', 'svg', 'class', 'deeper', 'still', 'skip', 'attr' ] as $word ) {
			$this->assertStringNotContainsString( $word . ' stays', $sent, 'Nothing excluded is sent.' );
		}
		$this->assertStringNotContainsString( 'keep submit', $sent );
		$this->assertStringNotContainsString( 'nt alt', $sent );
		$this->assertStringNotContainsString( 'tn label', $sent );
	}

	public function test_exclude_selectors_match_class_and_id_only() {
		$this->upper();
		$out = $this->translator( [ 'exclude_selectors' => ".my-widget\r\n#legal" ] )->translate( $this->fixture( 'coverage' ), 'es', false )['html'];
		$this->assertStringContainsString( '<div class="my-widget"><input type="submit" value="widget stays"><br><p>widget text stays</p></div>', $out );
		$this->assertStringContainsString( '<div id="legal"><select><option>legal stays</option></select></div>', $out );
		$this->assertStringContainsString( '>DATA ATTRIBUTES TRANSLATE</div>', $out );
		$this->assertStringContainsString( '<p>TAIL PARAGRAPH</p>', $out );
	}

	public function test_preserved_phrases() {
		$this->upper();
		$out = $this->translator( [ 'preserve_phrases' => "Acme Widget\n" ] )->translate( $this->fixture( 'coverage' ), 'es', false )['html'];
		$this->assertStringContainsString( '<p>USE Acme Widget DAILY</p>', $out );
	}

	public function rtl(): array {
		return [ [ 'ar', true ], [ 'ar-EG', true ], [ 'he', true ], [ 'fa', true ], [ 'ur', true ], [ 'es', false ] ];
	}

	/** @dataProvider rtl */
	public function test_document_direction( string $lang, bool $rtl ) {
		$this->identity();
		$out = $this->translator()->translate( '<html><head></head><body></body></html>', $lang, false )['html'];
		$this->assertStringContainsString( 'lang="' . $lang . '"', $out );
		$this->assertSame( $rtl, false !== strpos( $out, 'dir="rtl"' ) );
	}

	public function test_labels_of_options_and_their_groups_are_translated_and_values_are_not() {
		$this->upper();
		$html = '<select label="s t"><optgroup label="a b"><option value="c d" label="c d"></option><option label="e f">g h</option></optgroup></select><track label="i j">';
		$this->assertSame(
			'<select label="s t"><optgroup label="A B"><option value="c d" label="C D"></option><option value="g h" label="E F">G H</option></optgroup></select><track label="i j">',
			$this->translator()->translate_fragment( $html, 'es', false )
		);
		$this->assertGreaterThan( Anchor_Translate_Memory::needs( '<option xlabel="a">' ), Anchor_Translate_Memory::needs( '<option label="aa">' ), 'Counted for memory.' );
	}

	public function excluded_shapes(): array {
		return [
			'same name nested'     => [ '<div class="notranslate"><div>a b</div>c d</div><p>e f</p>', '<div class="notranslate"><div>a b</div>c d</div><p>E F</p>' ],
			'void inside'          => [ '<div translate="no"><br><img src="x"><input>a b</div><p>e f</p>', '<div translate="no"><br><img src="x"><input>a b</div><p>E F</p>' ],
			'void excluded'        => [ '<img class="notranslate" alt="a b"><p>e f</p>', '<img class="notranslate" alt="a b"><p>E F</p>' ],
			'self-closing svg'     => [ '<svg class="notranslate"><g/><path /></svg><p>e f</p>', '<svg class="notranslate"><g/><path /></svg><p>E F</p>' ],
			'svg self-closing title' => [ '<svg><title/><style/></svg><p>e f</p>', '<svg><title/><style/></svg><p>E F</p>' ],
			'parent closes it'     => [ '<div><span class="notranslate">a b</div><p>e f</p>', '<div><span class="notranslate">a b</div><p>E F</p>' ],
			'next list item'       => [ '<ul><li class="notranslate">a b<li>e f</ul>', '<ul><li class="notranslate">a b<li>E F</ul>' ],
			'next option group'    => [ '<select><optgroup class="notranslate"><option value="1">a b<optgroup><option value="2">e f</select>', '<select><optgroup class="notranslate"><option value="1">a b<optgroup><option value="2">E F</select>' ],
			'paragraph ends'       => [ '<p class="notranslate">a b<div>e f</div>', '<p class="notranslate">a b<div>E F</div>' ],
			'never closed'         => [ '<p>e f</p><div class="notranslate">a b</span><p>c d</p>', '<p>E F</p><div class="notranslate">a b</span><p>c d</p>' ],
			// A closing tag inside a table cell does not reach what is around the table.
			'stray div in a cell'  => [ '<div class="notranslate"><table><tr><td>a b</div>c d</td></tr></table>e f</div><p>g h</p>', '<div class="notranslate"><table><tr><td>a b</div>c d</td></tr></table>e f</div><p>G H</p>' ],
			'stray div in a header cell' => [ '<div class="notranslate"><table><tr><th>a b</div>c d</table></div><p>g h</p>', '<div class="notranslate"><table><tr><th>a b</div>c d</table></div><p>G H</p>' ],
			'stray div in a caption' => [ '<div class="notranslate"><table><caption>a b</div>c d</caption></table></div><p>g h</p>', '<div class="notranslate"><table><caption>a b</div>c d</caption></table></div><p>G H</p>' ],
			'stray div between cells' => [ '<div class="notranslate"><table><tr></div><td>c d</td></tr></table></div><p>g h</p>', '<div class="notranslate"><table><tr></div><td>c d</td></tr></table></div><p>G H</p>' ],
			'stray cell in an inner table' => [ '<table><tr><td class="notranslate"><table><tr></td><td>a b</td></tr></table>c d</td><td>e f</td></tr></table>', '<table><tr><td class="notranslate"><table><tr></td><td>a b</td></tr></table>c d</td><td>E F</td></tr></table>' ],
			'stray item in a cell' => [ '<ul><li class="notranslate"><table><tr><td>a b</li>c d</td></tr></table></li><li>e f</li></ul>', '<ul><li class="notranslate"><table><tr><td>a b</li>c d</td></tr></table></li><li>E F</li></ul>' ],
			'stray item in an inner list' => [ '<ul><li class="notranslate"><ul></li>a b</ul>c d</li><li>e f</li></ul>', '<ul><li class="notranslate"><ul></li>a b</ul>c d</li><li>E F</li></ul>' ],
			'new item in a cell'   => [ '<ul><li class="notranslate"><table><tr><td><li>a b</li></td></tr></table></li><li>e f</li></ul>', '<ul><li class="notranslate"><table><tr><td><li>a b</li></td></tr></table></li><li>E F</li></ul>' ],
			'the table itself closes its cells' => [ '<table class="notranslate"><tr><td><div>a b</table><p>e f</p>', '<table class="notranslate"><tr><td><div>a b</table><p>E F</p>' ],
			'the row closes its cell' => [ '<table><tr class="notranslate"><td><div>a b</tr><tr><td>e f</td></tr></table>', '<table><tr class="notranslate"><td><div>a b</tr><tr><td>E F</td></tr></table>' ],
			// Closing tags that a browser ignores, or that close less, or more, than their own element.
			'stray label' => [ '<label translate="no"><div>a b</label>c d</div></label><p>y z</p>', '<label translate="no"><div>a b</label>c d</div></label><p>Y Z</p>' ],
			'stray custom element' => [ '<x-card class="notranslate"><div>a b</x-card>c d</div></x-card><p>y z</p>', '<x-card class="notranslate"><div>a b</x-card>c d</div></x-card><p>Y Z</p>' ],
			'stray form' => [ '<form class="notranslate"><div>a b</form>c d</div><p>y z</p>', '<form class="notranslate"><div>a b</form>c d</div><p>Y Z</p>' ],
			'form ends around an open element' => [ '<form><div class="notranslate">a b</form>c d</div><p>y z</p>', '<form><div class="notranslate">a b</form>c d</div><p>Y Z</p>' ],
			'stray paragraph in a button' => [ '<p class="notranslate"><button>a b</p>c d</button></p><p>y z</p>', '<p class="notranslate"><button>a b</p>c d</button></p><p>Y Z</p>' ],
			'stray button' => [ '<div class="notranslate"><button>e f<button>e f</button>a b</button>c d</div><p>y z</p>', '<div class="notranslate"><button>e f<button>e f</button>a b</button>c d</div><p>Y Z</p>' ],
			'button closed by the next one' => [ '<button>e f<button>e f</button><section class="notranslate">a b</button>c d</section><p>y z</p>', '<button>E F<button>E F</button><section class="notranslate">a b</button>c d</section><p>Y Z</p>' ],
			'body and html closed early' => [ '<div class="notranslate">a b</body>c d</html>e f</div><p>y z</p>', '<div class="notranslate">a b</body>c d</html>e f</div><p>Y Z</p>' ],
			'new item inside a section' => [ '<ul><li class="notranslate"><section>a b<li>c d</section></li></ul><p>y z</p>', '<ul><li class="notranslate"><section>a b<li>c d</section></li></ul><p>Y Z</p>' ],
			'new term inside a section' => [ '<dl><dd class="notranslate"><section>a b<dt>c d</section></dl><p>y z</p>', '<dl><dd class="notranslate"><section>a b<dt>c d</section></dl><p>Y Z</p>' ],
			'a term does not end an item' => [ '<ul><li class="notranslate">a b<dd>c d<dt>e f</ul><p>y z</p>', '<ul><li class="notranslate">a b<dd>c d<dt>e f</ul><p>Y Z</p>' ],
			'bold left open' => [ '<div><p><b class="notranslate">a b</p>c d</b>e f</div><p>y z</p>', '<div><p><b class="notranslate">a b</p>c d</b>E F</div><p>Y Z</p>' ],
			'link left open' => [ '<div><a class="notranslate" href="#">a b</div><p>c d</p><p>e f</p></a><p>y z</p>', '<div><a class="notranslate" href="#">a b</div><p>c d</p><p>e f</p></a><p>Y Z</p>' ],
			'bold left open in a cell' => [ '<table><tr><td><b class="notranslate">a b</td><td>e f</td></tr></table><p>y z</p>', '<table><tr><td><b class="notranslate">a b</td><td>E F</td></tr></table><p>Y Z</p>' ],
			'italic closed by bold' => [ '<p><b><i class="notranslate">a b</b>c d</i>e f</p><p>y z</p>', '<p><b><i class="notranslate">a b</b>c d</i>E F</p><p>Y Z</p>' ],
			'second link closes the first' => [ '<a href="#">e f<a href="#">e f</a><span class="notranslate">a b</a>c d</span><p>y z</p>', '<a href="#">E F<a href="#">E F</a><span class="notranslate">a b</a>c d</span><p>Y Z</p>' ],
			'heading closed by another' => [ '<h2>e f</h3><section class="notranslate">a b</h2>c d</section><p>y z</p>', '<h2>E F</h3><section class="notranslate">a b</h2>c d</section><p>Y Z</p>' ],
			'html ends an svg' => [ '<svg><p class="notranslate">a b</svg>c d</p><p>y z</p>', '<svg><p class="notranslate">a b</svg>c d</p><p>Y Z</p>' ],
			'row without a table' => [ '<tr>e f<div class="notranslate">a b<tr>c d</div><p>y z</p>', '<tr>E F<div class="notranslate">a b<tr>c d</div><p>Y Z</p>' ],
			'second body' => [ '<p>a b</p><div><body class="notranslate"></div>c d', '<p>a b</p><div><body class="notranslate"></div>c d' ],
			'noscript ends whatever is in it' => [ '<noscript><div class="notranslate">a b</noscript><p>y z</p>', '<noscript><div class="notranslate">a b</noscript><p>Y Z</p>' ],
			'head without an end' => [ '<html><head><title>e f</title><body><p>y z</p>', '<html lang="es"><head><title>E F</title><body><p>Y Z</p>' ],
			'form around rows' => [ '<table><form class="notranslate"><tr><td>a b<table><tr><td>a b</td></tr></table>c d</td></tr></form><tr><td>e f</td></tr></table><p>y z</p>', '<table><form class="notranslate"><tr><td>a b<table><tr><td>a b</td></tr></table>c d</td></tr></form><tr><td>E F</td></tr></table><p>Y Z</p>' ],
			'form around rows, left open' => [ '<table><form class="notranslate"><tr><td>a b<table><tr><td>a b</td></tr></table>c d</td></tr></table><p>y z</p>', '<table><form class="notranslate"><tr><td>a b<table><tr><td>a b</td></tr></table>c d</td></tr></table><p>Y Z</p>' ],
			'stray inline closer'  => [ '<span class="notranslate"><div></span>a b</div></span><p>e f</p>', '<span class="notranslate"><div></span>a b</div></span><p>E F</p>' ],
		];
	}

	/** @dataProvider excluded_shapes */
	public function test_excluded_elements_end_where_the_browser_ends_them( string $html, string $expected ) {
		$this->upper();
		$this->assertSame( $expected, $this->translator()->translate_fragment( $html, 'es', false ) );
	}

	public function test_attributes_and_skipped_content_inside_a_sentence() {
		$this->upper();
		$html = '<p>Press <kbd>Ctrl</kbd> <img src="i.png" alt="the key"> or <code><a href="/x/">run</a></code> now <!-- note --> please</p>';
		$this->assertSame(
			'<p>PRESS <kbd>Ctrl</kbd> <img src="i.png" alt="THE KEY"> OR <code><a href="/es/x/">run</a></code> NOW <!-- note --> PLEASE</p>',
			$this->translator()->translate_fragment( $html, 'es', false )
		);
	}

	public function test_a_comment_inside_a_sentence_is_never_edited() {
		$this->upper();
		$this->assertSame(
			'<p>SEE <!-- <a href="/x/">old</a> --> <a href="/es/x/">THIS</a> NOW</p>',
			$this->translator()->translate_fragment( '<p>See <!-- <a href="/x/">old</a> --> <a href="/x/">this</a> now</p>', 'es', false )
		);
	}

	/** Upper-cases, and returns the first two tagged pieces of a sentence the other way round. */
	private function upper_and_reorder(): void {
		$this->stub_google( static function ( $text ) {
			$text = preg_replace_callback( '/(<[^>]*>)|([^<]+)/u', static function ( $m ) {
				return isset( $m[2] ) ? mb_strtoupper( $m[2] ) : $m[0];
			}, $text );
			return preg_replace( '#(<(a|b)\b[^>]*>.*?</\2>)(.*?)(<(a|b)\b[^>]*>.*?</\5>)#u', '$4$3$1', $text, 1 );
		} );
	}

	public function identical_tags(): array {
		$inert = '<a href=\'/x/\'>go</a><img src=q onerror=alert(1)>';
		return [
			'in an attribute, before' => [
				'<p>See <span data-tip="' . $inert . '">tip</span> and <a href=\'/x/\'>this</a> now</p>',
				'<p>SEE <span data-tip="' . $inert . '">TIP</span> AND <a href="/es/x/">THIS</a> NOW</p>',
			],
			'in an attribute, after'  => [
				'<p>See <a href=\'/x/\'>this</a> and <span data-tip="' . $inert . '">tip</span> now</p>',
				'<p>SEE <a href="/es/x/">THIS</a> AND <span data-tip="' . $inert . '">TIP</span> NOW</p>',
			],
			'in code, before'         => [
				'<p>See <code><a href="/x/" title="run me">k</a></code> and <a href="/x/" title="run me">this</a> now</p>',
				'<p>SEE <code><a href="/es/x/" title="run me">k</a></code> AND <a href="/es/x/" title="RUN ME">THIS</a> NOW</p>',
			],
			'in code, after'          => [
				'<p>See <a href="/x/" title="run me">this</a> or <code><a href="/x/" title="run me">k</a></code> now</p>',
				'<p>SEE <a href="/es/x/" title="RUN ME">THIS</a> OR <code><a href="/es/x/" title="run me">k</a></code> NOW</p>',
			],
			'in svg, after'           => [
				'<p>See <a href="/x/" title="run me">this</a> or <svg><a href="/x/" title="run me">k</a></svg> now</p>',
				'<p>SEE <a href="/es/x/" title="RUN ME">THIS</a> OR <svg><a href="/es/x/" title="run me">k</a></svg> NOW</p>',
			],
		];
	}

	/** @dataProvider identical_tags */
	public function test_only_the_tag_that_was_meant_is_changed( string $html, string $expected ) {
		$this->upper();
		$this->assertSame( $expected, $this->translator()->translate_fragment( $html, 'es', false ) );
	}

	public function test_changed_tags_follow_a_reordered_translation() {
		$this->upper_and_reorder();
		$this->assertSame(
			'<p>SEE <a href="/es/b/" title="TWO">SECOND</a> AND <a href="/es/a/" title="ONE">FIRST</a> <code><a href="/es/a/" title="one">k</a></code></p>',
			$this->translator()->translate_fragment(
				'<p>See <a href="/a/" title="one">first</a> and <a href="/b/" title="two">second</a> <code><a href="/a/" title="one">k</a></code></p>',
				'es',
				false
			)
		);
	}

	public function test_identical_tags_stay_identical_without_changes_to_make() {
		$this->identity();
		$html = '<p>See <a title="a" href="#x">one</a> and <a title="a" href="#x">one</a> <code><a title="a" href="#x">k</a></code></p>';
		$this->assertSame( $html, $this->translator()->translate_fragment( $html, 'es', false ) );
	}

	public function test_link_titles_are_not_touched() {
		$this->upper();
		$html = '<link rel="alternate" type="application/rss+xml" title="Site &raquo; Feed" href="/feed/"><link rel="stylesheet" title="Dark mode" href="x.css">';
		$this->assertSame( $html, $this->translator()->translate_fragment( $html, 'es', false ) );
		$this->assertSame( [], $this->google_calls() );
	}

	public function labels(): array {
		return [
			'a card'                     => [ '<a href="#x"><svg><path d="M0"/></svg> <span class="e">Healthcare</span> <span class="n">Anchor Your Practice</span> <span>Reviews &amp; reporting</span></a>', [ 'Healthcare', 'Anchor Your Practice', 'Reviews &amp; reporting' ] ],
			'a contact row'              => [ '<span>Careers</span><span>Join the operators</span><span><a href="mailto:jobs@acme.com">jobs@<wbr>acme.com</a></span>', [ 'Careers', 'Join the operators' ] ],
			'links with bars between'    => [ '<a href="#1">Terms</a> | <a href="#2">Privacy</a>', [ 'Terms', 'Privacy' ] ],
			'bold words in a sentence'   => [ 'Get <b>Better Care</b> <a href="#1">Every Day</a>', [ 'Get <b id="1">Better Care</b> <a id="2">Every Day</a>' ] ],
			'a heading in two styles'    => [ '<em>Growth,</em> <strong>operated by us</strong>', [ '<b id="1">Growth,</b> <b id="2">operated by us</b>' ] ],
			'a heading word by word'     => [ '<span>Growth</span> <span>Is</span> <span>Good</span>', [ '<b id="1">Growth</b> <b id="2">Is</b> <b id="3">Good</b>' ] ],
			'a numbered label'           => [ '<span>04</span> <span>Practice Growth</span>', [ 'Practice Growth' ] ],
			'a number and its words'     => [ '<b>25</b> <span>years of care</span>', [ '<b id="1">25</b> <b id="2">years of care</b>' ] ],
			'code between bold words'    => [ '<b>Run This</b> <code>npm</code> <b>Then That</b>', [ '<b id="1">Run This</b> <br id="2"> <b id="3">Then That</b>' ] ],
		];
	}

	/** @dataProvider labels */
	public function test_separate_labels_are_separate_sentences_and_a_sentence_stays_whole( string $html, array $sent ) {
		$this->stub_google( static function ( $text ) {
			return $text;
		} );
		$this->assertSame( "<div>$html</div>", $this->translator()->translate_fragment( "<div>$html</div>", 'es', false ) );
		$this->assertSame( $sent, array_merge( ...array_map( static function ( $call ) {
			return $call['q'];
		}, $this->google_calls() ) ) );
	}

	public function test_links_around_and_between_labels_keep_the_language() {
		$this->upper();
		$this->assertSame(
			'<a href="/es/about-us/"><span>HEALTH CARE</span> <span>FOR YOU</span></a> <a href="/es/contact/"><b>CONTACT</b></a>',
			$this->translator()->translate_fragment( '<a href="/about-us/"><span>Health Care</span> <span>For You</span></a> <a href="/contact/"><b>Contact</b></a>', 'es', false )
		);
	}

	public function test_addresses_alone_are_not_sent() {
		$this->upper();
		$html = '<p>info@example.com <a href="#x">www.example.com/x</a></p><p>https://example.net/a?b=1</p>'
			. '<p title="sales@example.co.uk">example.org</p><p>(info@example.com) | example.com.</p>';
		$this->assertSame( $html, $this->translator()->translate_fragment( $html, 'es', false ) );
		$this->assertSame( [], $this->google_calls() );
		$this->assertSame( '<p>WRITE TO info@example.com</p>', $this->translator()->translate_fragment( '<p>Write to info@example.com</p>', 'es', false ) );
		$this->assertSame( '<p>END.NEXT</p>', $this->translator()->translate_fragment( '<p>end.Next</p>', 'es', false ) );
	}

	public function test_entities_survive_an_identity_translation() {
		$this->identity();
		$html = '<p title="A &amp; B &hellip;">Fish &amp; chips &#8211; &quot;good&quot;&nbsp;value</p><select><option>Salt &amp; pepper</option></select>';
		$this->assertSame( $html, $this->translator()->translate_fragment( $html, 'es', false ) );
	}

	public function test_translations_cannot_add_markup() {
		$this->stub_google( static function () {
			return '"><script>x()</script>';
		} );
		$out = $this->translator()->translate_fragment( '<title>a b</title><p title="c d">e f</p><select><option>g h</option></select>', 'es', false );
		$this->assertStringNotContainsString( '<script', $out );
		$this->assertStringContainsString( '<option value="g h">', $out );
	}

	public function truncated(): array {
		return [
			'in a tag'       => [ '<p>a b</p><div class="x', '<p>A B</p><div class="x' ],
			'in a script'    => [ '<p>a b</p><script>var a = "<p>c d</p>";', '<p>A B</p><script>var a = "<p>c d</p>";' ],
			'in a comment'   => [ '<p>a b</p><!-- <p>c d</p>', '<p>A B</p><!-- <p>c d</p>' ],
			'open ends'      => [ '<div><p>a b <em>c d', '<div><p>A B <em>C D' ],
		];
	}

	/** @dataProvider truncated */
	public function test_truncated_documents_keep_their_tail( string $html, string $expected ) {
		$this->upper();
		$this->assertSame( $expected, $this->translator()->translate_fragment( $html, 'es', false ) );
	}

	public function test_nothing_usable_returns_the_original() {
		$this->upper();
		foreach ( [ '', '<', "\xff\xfe<p>\xe9</p>", '<!-- only -->' ] as $html ) {
			$this->assertSame( $html, $this->translator()->translate_fragment( $html, 'es', false ) );
		}
		$this->assertSame( 'A &lt; B', $this->translator()->translate_fragment( 'a < b', 'es', false ) );
		$this->assertSame( '<p>a</p>', $this->translator()->translate_fragment( '<p>a</p>', 'zz', false ) );
	}

	public function test_cache_only_reports_missing_and_buys_nothing() {
		$this->upper();
		$result = $this->translator()->translate( '<html><body><p title="c d">a b</p></body></html>', 'es', true );
		$this->assertSame( '<html lang="es"><body><p title="c d">a b</p></body></html>', $result['html'] );
		$this->assertSame( 2, $result['missing'] );
		$this->assertFalse( $result['blocked'] );
		$this->assertSame( [], $this->google_calls() );
	}

	public function test_a_blocked_page_keeps_english_and_says_so() {
		$this->upper();
		remove_all_filters( 'anchor_translate_daily_character_limit' );
		add_filter( 'anchor_translate_daily_character_limit', '__return_zero' );
		$options = get_option( Anchor_Schema_Admin::OPTION_KEY );
		unset( $options['google_api_key'] );
		update_option( Anchor_Schema_Admin::OPTION_KEY, $options, false );
		$result = $this->translator()->translate( '<html><body><p>a b</p></body></html>', 'es', false );
		$this->assertSame( '<html lang="es"><body><p>a b</p></body></html>', $result['html'] );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( 1, $result['missing'] );
	}

	public function test_three_thousand_rows_are_fast() {
		$html = '<html><body>';
		for ( $i = 0; $i < 3000; $i++ ) {
			$html .= '<div class="row"><a href="/item/' . $i . '/" title="Open item">Item <b>number</b> ' . $i . '</a></div>';
		}
		$html .= '</body></html>';
		$this->upper();
		$this->translator()->translate( $html, 'es', false );

		$start  = microtime( true );
		$result = $this->translator()->translate( $html, 'es', false );
		$took   = microtime( true ) - $start;
		fwrite( STDERR, sprintf( "3000 rows: %.3fs\n", $took ) );
		$this->assertSame( 0, $result['missing'] );
		$this->assertStringContainsString( '<a href="/es/item/2999/" title="OPEN ITEM">ITEM <b>NUMBER</b> 2999</a>', $result['html'] );
		$this->assertLessThan( 2.0, $took ); // About 0.45s locally; the room is for slow CI runners.
	}

	public function test_a_colon_that_came_back_encoded_is_not_the_same_url() {
		$same = new ReflectionMethod( Anchor_Translate_Page_Translator::class, 'only_encoded' );
		$same->setAccessible( true );
		$this->assertFalse( $same->invoke( null, '/es/a:b/', '/es/a%3Ab/' ) );
		$this->assertTrue( $same->invoke( null, '/es/a b/', '/es/a%20b/' ) );
	}
}
