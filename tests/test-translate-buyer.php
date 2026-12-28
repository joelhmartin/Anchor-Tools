<?php
/**
 * Translate: buying translations. Every request here costs the owner money in production.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Buyer extends Anchor_Translate_TestCase {

	/** @var array Requests seen by stub_status(). */
	private $status_calls = [];

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
		$this->status_calls = [];
		delete_option( Anchor_Translate_Breaker::OPTION );
		$this->cap( 100000 );
	}

	private function cap( int $value ): void {
		remove_all_filters( 'anchor_translate_daily_character_limit' );
		add_filter( 'anchor_translate_daily_character_limit', static function () use ( $value ) {
			return $value;
		} );
	}

	private function upper(): void {
		$this->stub_google( static function ( $text ) {
			return preg_replace_callback( '/(<[^>]*>)|(&\w+;)|([^<&]+)/u', static function ( $m ) {
				return isset( $m[3] ) ? mb_strtoupper( $m[3] ) : $m[0];
			}, $text );
		} );
	}

	/** Answer with a fixed status and body, or a transport error when $status is 0. */
	private function stub_status( int $status, string $body = '{"error":{"message":"Nope test-key"}}' ): void {
		remove_all_filters( 'pre_http_request' );
		$this->set_key( 'test-key' );
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $status, $body ) {
			$this->status_calls[] = [ $url, $args ];
			return $status
				? [ 'headers' => [], 'body' => $body, 'response' => [ 'code' => $status, 'message' => '' ], 'cookies' => [], 'filename' => null ]
				: new WP_Error( 'http_request_failed', 'Timed out: key=test-key' );
		}, 10, 3 );
	}

	private function set_key( string $key ): void {
		$settings                   = (array) get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
		$settings['google_api_key'] = $key;
		update_option( Anchor_Schema_Admin::OPTION_KEY, $settings, false );
	}

	private function buy( array $html, bool $cache_only = false ): array {
		$segments = array_map( static function ( $one ) {
			return $one instanceof Anchor_Translate_Segment ? $one : Anchor_Translate_Segment::encode( $one, [] );
		}, $html );
		return ( new Anchor_Translate_Phrase_Buyer( 'en' ) )->translate( $segments, 'es', $cache_only );
	}

	private function spent(): int {
		return Anchor_Translate_Spend_Ledger::spent_today();
	}

	private function expire_breaker(): void {
		$state          = get_option( Anchor_Translate_Breaker::OPTION );
		$state['until'] = time() - 1;
		update_option( Anchor_Translate_Breaker::OPTION, $state, false );
	}

	public function test_duplicates_are_sent_once_and_a_second_view_is_free() {
		$this->upper();
		$page = [ 'a' => 'Hello', 'b' => '<p>Hello</p>', 7 => 'Good <b>bye</b>', 'n' => '555', 'p' => Anchor_Translate_Segment::plain( 'Hello', [] ) ];

		$first = $this->buy( $page );
		$this->assertSame( [ 'a' => 'HELLO', 'b' => '<p>HELLO</p>', 7 => 'GOOD <b>BYE</b>', 'p' => 'HELLO' ], $first['found'] );
		$this->assertSame( [], $first['missing'] );
		$this->assertFalse( $first['blocked'] );
		$this->assertCount( 1, $this->google_calls() );
		$this->assertSame( [ 'Hello', 'Good <b id="1">bye</b>' ], $this->google_calls()[0]['q'] );
		$this->assertSame( 'html', $this->google_calls()[0]['format'] );
		$this->assertSame( 'es', $this->google_calls()[0]['target'] );
		$this->assertSame( 'en', $this->google_calls()[0]['source'] );
		$this->assertSame( mb_strlen( 'Hello' . 'Good <b id="1">bye</b>' ), $this->spent() );

		$this->assertSame( $first, $this->buy( $page ) );
		$this->assertCount( 1, $this->google_calls() );
	}

	public function test_batches_respect_the_string_character_and_byte_limits() {
		$this->upper();
		$page = [];
		for ( $i = 0; $i < 150; $i++ ) {
			$page[] = 'word ' . str_repeat( 'a', $i + 1 );
		}
		for ( $i = 0; $i < 5; $i++ ) {
			$page[] = 'long' . $i . ' ' . str_repeat( 'é', 3000 );
		}
		$page[] = 'huge ' . str_repeat( 'b', 9000 );

		$result = $this->buy( $page );
		$this->assertCount( 156, $result['found'] );
		foreach ( $this->google_calls() as $body ) {
			$this->assertLessThanOrEqual( 100, count( $body['q'] ) );
			$this->assertLessThanOrEqual( 90000, strlen( wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
			if ( count( $body['q'] ) > 1 ) {
				$this->assertLessThanOrEqual( 5000, array_sum( array_map( 'mb_strlen', $body['q'] ) ) );
			}
		}
	}

	public function test_a_string_too_big_to_send_is_missing_but_does_not_block() {
		$this->upper();
		$result = $this->buy( [ 'big' => str_repeat( 'a', 90001 ), 'ok' => 'fine' ] );
		$this->assertSame( [ 'ok' => 'FINE' ], $result['found'] );
		$this->assertSame( [ 'big' ], $result['missing'] );
		$this->assertFalse( $result['blocked'] );
		$this->assertSame( 4, $this->spent() );
	}

	public function test_a_string_over_the_daily_cap_is_missing_but_does_not_block() {
		$this->upper();
		$this->cap( 50 );
		$result = $this->buy( [ 'big' => str_repeat( 'a', 60 ), 'ok' => 'fine' ] );
		$this->assertSame( [ 'ok' => 'FINE' ], $result['found'] );
		$this->assertSame( [ 'big' ], $result['missing'] );
		$this->assertFalse( $result['blocked'] );
	}

	public function test_cache_only_never_calls_google() {
		$this->upper();
		$this->buy( [ 'Stored' ] );
		$result = $this->buy( [ 's' => 'Stored', 'm' => 'Missing', 'u' => 'Stored</i> gone' ], true );
		$this->assertSame( [ 's' => 'STORED' ], $result['found'] );
		$this->assertSame( [ 'm', 'u' ], $result['missing'] );
		$this->assertFalse( $result['blocked'] );
		$this->assertCount( 1, $this->google_calls() );
	}

	public function test_a_refusal_midway_keeps_what_was_bought() {
		$this->upper();
		$this->cap( 150 );
		$page   = [ 'first ' . str_repeat( 'a', 94 ), 'second ' . str_repeat( 'b', 93 ) ];
		$result = $this->buy( $page );

		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 1 ], $result['missing'] );
		$this->assertCount( 1, $this->google_calls() );
		$this->assertSame( [ 0 ], array_keys( $this->buy( $page, true )['found'] ) );
		$this->assertNull( Anchor_Translate_Breaker::state(), 'A cap is not a fault.' );
	}

	public function test_no_api_key_reserves_nothing_and_leaves_the_breaker_closed() {
		$this->stub_status( 200 );
		$this->set_key( '' );
		$result = $this->buy( [ 'Hello' ] );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 0 ], $result['missing'] );
		$this->assertSame( [], $this->status_calls );
		$this->assertSame( 0, $this->spent() );
		$this->assertNull( Anchor_Translate_Breaker::state() );
	}

	public function failures(): array {
		return [
			'403 is not billed'    => [ 403, '{}', 0, 'http_403' ],
			'500'                  => [ 500, '{}', 5, 'http_500' ],
			'transport'            => [ 0, '', 5, 'transport' ],
			'redirect'             => [ 302, '', 5, 'http_302' ],
			'not json'             => [ 200, '<html>', 5, 'bad_response' ],
			'wrong count'          => [ 200, '{"data":{"translations":[]}}', 5, 'bad_response' ],
			'row without a string' => [ 200, '{"data":{"translations":[{"x":1}]}}', 5, 'bad_response' ],
		];
	}

	/** @dataProvider failures */
	public function test_a_failure_opens_the_breaker_and_stops_all_requests( int $status, string $body, int $charged, string $reason ) {
		$this->stub_status( $status, $body );
		$result = $this->buy( [ 'Hello' ] );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 0 ], $result['missing'] );
		$this->assertSame( $charged, $this->spent() );

		$state = Anchor_Translate_Breaker::state();
		$this->assertSame( $reason, $state['reason'] );
		$this->assertTrue( $state['open'] );
		$this->assertEqualsWithDelta( time() + 300, $state['until'], 5 );

		$again = $this->buy( [ 'Hello' ] );
		$this->assertTrue( $again['blocked'] );
		$this->assertCount( 1, $this->status_calls );
		$this->assertSame( $charged, $this->spent() );
	}

	public function test_the_key_is_sent_in_a_header_not_the_url() {
		$this->stub_status( 500 );
		$this->buy( [ 'Hello' ] );
		$this->assertStringNotContainsString( 'test-key', $this->status_calls[0][0] );
		$this->assertSame( 'test-key', $this->status_calls[0][1]['headers']['X-Goog-Api-Key'] );
		$this->assertStringNotContainsString( 'test-key', wp_json_encode( get_option( Anchor_Translate_Breaker::OPTION ) ) );
	}

	public function test_the_breaker_doubles_to_an_hour_and_a_success_clears_it() {
		$this->stub_status( 500 );
		foreach ( [ 300, 600, 1200, 2400, 3600, 3600 ] as $i => $step ) {
			$this->buy( [ 'Hello' ] );
			$this->assertCount( $i + 1, $this->status_calls, 'One attempt once it expires.' );
			$this->assertSame( $step, Anchor_Translate_Breaker::state()['step'] );
			$this->expire_breaker();
		}

		remove_all_filters( 'pre_http_request' );
		$this->upper();
		$this->assertSame( [ 'HELLO' ], $this->buy( [ 'Hello' ] )['found'] );
		$this->assertNull( Anchor_Translate_Breaker::state() );
	}

	public function test_only_one_request_probes_an_expired_breaker() {
		global $wpdb;
		$this->stub_status( 500 );
		$this->buy( [ 'Hello' ] );
		$this->expire_breaker();

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Anchor_Translate_Breaker::trial_lock() ) ) );
		$result = $this->buy( [ 'Hello' ] );
		$other->close();

		$this->assertTrue( $result['blocked'] );
		$this->assertCount( 1, $this->status_calls );
	}

	public function test_translations_that_cannot_be_stored_are_used_but_open_the_breaker() {
		global $wpdb;
		$this->upper();
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'REPLACE INTO ' . Anchor_Translate_Schema::phrase_table() ) ? 'REPLACE INTO nowhere_at_all VALUES (1)' : $query;
		};
		add_filter( 'query', $break );
		$result = $this->buy( [ 'Hello' ] );
		remove_filter( 'query', $break );

		$this->assertSame( [ 'HELLO' ], $result['found'] );
		$this->assertSame( [], $result['missing'] );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( 'store', Anchor_Translate_Breaker::state()['reason'] );
	}

	public function test_a_mangled_translation_falls_back_to_text_runs_once() {
		$this->stub_google( static function ( $text ) {
			return false !== strpos( $text, '<' ) ? 'mangled' : mb_strtoupper( $text );
		} );
		$page = [ 'Call <b>today</b> now' ];

		$this->assertSame( [ 'CALL <b>TODAY</b> NOW' ], $this->buy( $page )['found'] );
		$this->assertCount( 2, $this->google_calls() );
		$this->assertSame( [ 'Call', 'today', 'now' ], $this->google_calls()[1]['q'] );
		$this->assertSame( [ 'CALL <b>TODAY</b> NOW' ], $this->buy( $page )['found'] );
		$this->assertCount( 2, $this->google_calls(), 'The assembled result was stored.' );
		$this->assertNull( Anchor_Translate_Breaker::state() );
	}

	public function test_unbalanced_segments_are_bought_run_by_run() {
		$this->upper();
		$result = $this->buy( [ 'text</span> more <b>x' ] );
		$this->assertSame( [ 'TEXT</span> MORE <b>X' ], $result['found'] );
		$this->assertSame( [ 'text', 'more', 'x' ], $this->google_calls()[0]['q'] );
	}

	public function test_an_empty_translation_keeps_the_english_and_is_paid_once() {
		$this->stub_google( static function () {
			return '';
		} );
		$this->assertSame( [ 'Hello' ], $this->buy( [ 'Hello' ] )['found'] );
		$this->assertSame( [ 'Hello' ], $this->buy( [ 'Hello' ] )['found'] );
		$this->assertCount( 1, $this->google_calls() );
	}

	public function test_a_tampered_stored_value_cannot_add_markup() {
		$this->upper();
		Anchor_Translate_Phrase_Store::put_many( [ 'Hi' => '<script>x()</script>' ], 'es' );
		$this->assertSame( [ '&lt;script&gt;x()&lt;/script&gt;' ], $this->buy( [ 'Hi' ] )['found'] );

		Anchor_Translate_Phrase_Store::put_many( [ 'A <b id="1">b</b>' => '<b id="1"><img src=x></b></b>' ], 'es' );
		$this->assertSame( [ 'A <em>B</em>' ], $this->buy( [ 'A <em>b</em>' ] )['found'], 'An invalid row is bought again.' );
	}

	/** Sentences with a tag come back without it; runs come back upper-cased. */
	private function mangle(): void {
		$this->stub_google( static function ( $text ) {
			return false !== strpos( $text, '<' ) ? 'mangled' : mb_strtoupper( $text );
		} );
	}

	private function sentences( int $count, int $padding = 0 ): array {
		$page = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$page[] = "Item $i " . str_repeat( 'a', $padding ) . " <b>bold$i</b> end$i";
		}
		return $page;
	}

	/** @return string[] Every string sent, in order. */
	private function sent(): array {
		return $this->google_calls() ? array_merge( ...array_column( $this->google_calls(), 'q' ) ) : [];
	}

	private function new_day(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Anchor_Translate_Schema::ledger_table() . " WHERE bucket <> 'warm'" );
	}

	private function assert_each_sentence_sent( int $count, int $times ): void {
		$sentences = array_filter( $this->sent(), static function ( $text ) {
			return false !== strpos( $text, '<' );
		} );
		$this->assertCount( $count * $times, $sentences );
		$this->assertCount( $count, array_unique( $sentences ) );
	}

	public function test_a_cap_refusal_never_buys_a_rejected_sentence_again() {
		$this->mangle();
		$this->cap( 600 );
		$page = $this->sentences( 30, 40 );

		for ( $day = 1; $day <= 12; $day++ ) {
			$result = $this->buy( $page );
			$this->assertLessThanOrEqual( 600, $this->spent() );
			if ( ! $result['missing'] ) {
				break;
			}
			$this->assertTrue( $result['blocked'] );
			$this->new_day();
		}

		$this->assertSame( [], $result['missing'] );
		$this->assertStringContainsString( '<b>BOLD29</b>', $result['found'][29] );
		$this->assert_each_sentence_sent( 30, 1 );
		$this->assertSame( count( $this->sent() ), count( array_unique( $this->sent() ) ), 'Nothing is paid for twice.' );
	}

	public function test_a_later_fault_never_buys_a_rejected_sentence_again() {
		$this->mangle();
		$page = $this->sentences( 40, 200 );
		$fail = function ( $pre ) {
			return 3 === count( $this->google_calls() ) ? [ 'headers' => [], 'body' => '{}', 'response' => [ 'code' => 500, 'message' => '' ], 'cookies' => [], 'filename' => null ] : $pre;
		};
		add_filter( 'pre_http_request', $fail, 20 );

		$this->assertTrue( $this->buy( $page )['blocked'] );
		$bought = count( $this->buy( $page, true )['found'] );
		$this->assertGreaterThan( 0, $bought, 'The first batch was completed before the second was bought.' );
		$failed = $this->google_calls()[2]['q'];

		$this->expire_breaker();
		$result = $this->buy( $page );
		$this->assertSame( [], $result['missing'] );
		$again = array_diff_assoc( $this->sent(), array_unique( $this->sent() ) );
		$this->assertSame( [], array_diff( $again, $failed ), 'Only the failed request is repeated.' );
	}

	public function test_an_empty_sentence_translation_is_remembered() {
		$this->stub_google( static function ( $text ) {
			return false !== strpos( $text, '<' ) ? '' : mb_strtoupper( $text );
		} );
		$this->cap( 30 );
		$page = [ 'Call <b>today</b> now' ];
		for ( $day = 0; $day < 4; $day++ ) {
			$result = $this->buy( $page );
			$this->new_day();
		}
		$this->assertSame( [ 'CALL <b>TODAY</b> NOW' ], $result['found'] );
		$this->assertCount( 1, array_keys( $this->sent(), 'Call <b id="1">today</b> now', true ) );
	}

	public function test_a_rejected_sentence_is_assembled_from_stored_runs_without_google() {
		$this->mangle();
		Anchor_Translate_Phrase_Store::put_many( [ 'A <b id="1">b</b>' => Anchor_Translate_Segment::REJECTED ], 'es' );
		$page = [ 'A <em>b</em>' ];
		$this->assertSame( [ 0 ], $this->buy( $page, true )['missing'] );
		Anchor_Translate_Phrase_Store::put_many( [ 'A' => 'Un', 'b' => 'be' ], 'es' );
		$this->assertSame( [ 'Un <em>be</em>' ], $this->buy( $page, true )['found'] );
		$this->assertSame( [], $this->google_calls() );
		$this->assertSame( [ 'Un <em>be</em>' ], $this->buy( $page )['found'] );
		$this->assertSame( [], $this->google_calls() );
	}

	public function test_a_breaker_opened_by_another_request_stops_this_one_and_stays() {
		global $wpdb;
		$this->upper();
		$this->assertNull( Anchor_Translate_Breaker::state() ); // Cached as absent, as in a live request.
		$other = static function ( $pre ) use ( $wpdb ) {
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				Anchor_Translate_Breaker::OPTION,
				serialize( [ 'until' => time() + 900, 'step' => 900, 'reason' => 'http_500' ] )
			) );
			return $pre;
		};
		add_filter( 'pre_http_request', $other, 5 );

		$result = $this->buy( [ str_repeat( 'a', 4000 ), str_repeat( 'b', 4000 ) ] );

		$this->assertCount( 1, $this->google_calls() );
		$this->assertTrue( $result['blocked'] );
		wp_cache_delete( Anchor_Translate_Breaker::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$this->assertSame( 900, Anchor_Translate_Breaker::state()['step'] );
	}

	public function test_a_storage_failure_after_a_good_purchase_still_doubles_the_breaker() {
		$this->mangle();
		update_option( Anchor_Translate_Breaker::OPTION, [ 'until' => time() - 1, 'step' => 300, 'reason' => 'store' ], false );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'REPLACE INTO ' ) && false !== strpos( $query, '<b id=' ) ? 'REPLACE INTO nowhere_at_all VALUES (1)' : $query;
		};
		add_filter( 'query', $break );
		$result = $this->buy( [ 'Call <b>today</b> now' ] );
		remove_filter( 'query', $break );

		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 'CALL <b>TODAY</b> NOW' ], $result['found'] );
		$this->assertSame( 600, Anchor_Translate_Breaker::state()['step'] );
	}

	public function test_the_part_of_a_batch_that_fits_the_budget_is_bought() {
		$this->upper();
		$this->cap( 200 );
		Anchor_Translate_Spend_Ledger::reserve( 100 );
		$result = $this->buy( [ str_repeat( 'a', 60 ), str_repeat( 'b', 60 ), str_repeat( 'c', 40 ) ] );

		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [ 1 ], $result['missing'] );
		$this->assertCount( 1, $this->google_calls() );
		$this->assertSame( 200, $this->spent() );
	}

	public function test_nothing_is_bought_before_the_tables_are_ready() {
		$this->upper();
		update_option( Anchor_Translate_Schema::VERSION_OPTION, '0', false );
		update_option( Anchor_Translate_Schema::LEGACY_BUDGET_OPTION, [ 'warm' => 5 ], false );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'INSERT IGNORE INTO ' . Anchor_Translate_Schema::ledger_table() ) ? 'SELECT nothing FROM nowhere_at_all' : $query;
		};
		add_filter( 'query', $break );
		$result = $this->buy( [ 'Hello' ] );
		remove_filter( 'query', $break );

		$this->assertTrue( $result['blocked'] );
		$this->assertSame( [], $this->google_calls() );
	}

	private function test_api( array $targets ): array {
		return ( new Anchor_Translate_Phrase_Buyer( 'en' ) )->test( $targets );
	}

	private function pause( string $option, string $reason = 'http_500' ): void {
		update_option( $option, [ 'until' => time() + 900, 'step' => 900, 'reason' => $reason ], false );
	}

	public function test_the_api_test_always_asks_google_and_is_metered() {
		$this->upper();
		$this->pause( 'anchor_translate_breaker' );
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello world' => 'stale' ], 'es' );

		$this->assertSame( [ 'es' => 'HELLO WORLD' ], $this->test_api( [ 'es' ] ) );
		$this->assertSame( [ 'es' => 'HELLO WORLD' ], $this->test_api( [ 'es' ] ) );
		$this->assertCount( 2, $this->google_calls() );
		$this->assertSame( 22, $this->spent() );
		$this->assertNull( Anchor_Translate_Breaker::state() );
	}

	public function test_api_test_errors_never_contain_the_key() {
		foreach ( [ 403, 500, 0, 200 ] as $status ) {
			$this->stub_status( $status );
			$error = $this->test_api( [ 'es' ] )['es'];
			$this->assertWPError( $error );
			$this->assertStringNotContainsString( 'test-key', wp_json_encode( [ $error->get_error_messages(), $error->get_error_data() ] ) );
		}
		$this->assertNull( Anchor_Translate_Breaker::state(), 'A test never takes the site down.' );
		$this->assertSame( 33, $this->spent(), 'Only the 403 is refunded.' );
	}

	public function test_the_api_test_without_a_key_or_budget() {
		$this->stub_status( 200 );
		$this->cap( 0 );
		$this->assertWPError( $this->test_api( [ 'es' ] )['es'] );
		$this->set_key( '' );
		$this->assertWPError( $this->test_api( [ 'es' ] )['es'] );
		$this->assertSame( [], $this->status_calls );
	}

	/* ------------------------------------------------------------- one language at a time */

	/** Google knows every language but these, for which it answers as given. */
	private function refuse( array $bodies ): void {
		$this->upper();
		add_filter( 'pre_http_request', function ( $pre, $args ) use ( $bodies ) {
			$target = json_decode( $args['body'], true )['target'];
			return isset( $bodies[ $target ] ) ? [ 'headers' => [], 'body' => $bodies[ $target ], 'response' => [ 'code' => 400, 'message' => '' ], 'cookies' => [], 'filename' => null ] : $pre;
		}, 20, 2 );
	}

	const REFUSED_LANGUAGE = '{"error":{"code":400,"message":"Invalid Value","errors":[{"message":"Invalid Value","domain":"global","reason":"invalid"}]}}';

	private function buy_in( string $lang, string $text ): array {
		return ( new Anchor_Translate_Phrase_Buyer( 'en' ) )->translate( [ Anchor_Translate_Segment::encode( $text, [] ) ], $lang, false );
	}

	public function test_a_refused_language_pauses_only_itself() {
		$this->refuse( [ 'fr' => self::REFUSED_LANGUAGE ] );
		$this->assertTrue( $this->buy_in( 'fr', 'Hello' )['blocked'] );
		$this->assertFalse( get_option( 'anchor_translate_breaker' ), 'The site goes on buying.' );
		$this->assertSame( [ 'HELLO' ], $this->buy_in( 'es', 'Hello' )['found'] );

		$calls = count( $this->google_calls() );
		$this->assertTrue( $this->buy_in( 'fr', 'Hello' )['blocked'] );
		$this->assertCount( $calls, $this->google_calls(), 'French is paused.' );
		$this->assertSame( 5, $this->spent(), 'The refusal was not billed.' );
		$this->assertSame( 300, get_option( 'anchor_translate_breaker_fr' )['step'] );
	}

	public function test_a_languages_pause_doubles_and_ends_like_the_sites() {
		$this->refuse( [ 'fr' => self::REFUSED_LANGUAGE ] );
		foreach ( [ 300, 600 ] as $step ) {
			$this->buy_in( 'fr', 'Hello' );
			$state = get_option( 'anchor_translate_breaker_fr' );
			$this->assertSame( $step, $state['step'] );
			update_option( 'anchor_translate_breaker_fr', [ 'until' => time() - 1 ] + $state, false );
		}
		remove_all_filters( 'pre_http_request' );
		$this->upper();
		$this->assertSame( [ 'HELLO' ], $this->buy_in( 'fr', 'Hello' )['found'] );
		$this->assertFalse( get_option( 'anchor_translate_breaker_fr' ) );
	}

	public function account_errors(): array {
		return [
			'details'        => [ '{"error":{"code":400,"message":"Bad","status":"INVALID_ARGUMENT","details":[{"@type":"type.googleapis.com/google.rpc.ErrorInfo","reason":"API_KEY_INVALID","domain":"googleapis.com"}]}}' ],
			'older format'   => [ '{"error":{"code":400,"message":"Bad Request","errors":[{"domain":"usageLimits","reason":"keyInvalid","message":"Bad Request"}]}}' ],
			'expired'        => [ '{"error":{"code":400,"message":"Bad Request","errors":[{"domain":"usageLimits","reason":"keyExpired"}]}}' ],
			'only a message' => [ '{"error":{"code":400,"message":"API key not valid. Please pass a valid API key.","errors":[{"reason":"badRequest"}]}}' ],
		];
	}

	/** @dataProvider account_errors */
	public function test_a_refused_key_is_a_400_that_pauses_everything( string $body ) {
		$this->refuse( [ 'fr' => $body ] );
		$this->buy_in( 'fr', 'Hello' );
		$this->assertSame( 'http_400', get_option( 'anchor_translate_breaker' )['reason'] );
		$this->assertFalse( get_option( 'anchor_translate_breaker_fr' ) );
		$this->assertTrue( $this->buy_in( 'es', 'Hello' )['blocked'] );
		$this->assertCount( 1, $this->google_calls() );
	}

	public function test_a_400_nobody_can_read_pauses_only_its_language() {
		foreach ( [ 'fr' => '<html>', 'de' => '{"error":"x"}', 'it' => '{"error":{"message":["x"],"errors":"x","details":[1]}}' ] as $lang => $body ) {
			$this->refuse( [ $lang => $body ] );
			$this->assertTrue( $this->buy_in( $lang, 'Hello' )['blocked'] );
			$this->assertFalse( get_option( 'anchor_translate_breaker' ), $lang );
			$this->assertNotFalse( get_option( "anchor_translate_breaker_$lang" ), $lang );
		}
	}

	public function test_a_code_google_does_not_know_is_never_bought() {
		$this->upper();
		$this->assertTrue( $this->buy_in( 'mx', 'Hello' )['blocked'] );
		$this->assertSame( [], $this->google_calls() );
		$this->assertSame( [ 'HELLO' ], $this->buy_in( 'zh_CN', 'Hello' )['found'], 'An odd spelling of a known one is.' );
		$this->assertSame( 'zh-CN', $this->google_calls()[0]['target'] );
		( new Anchor_Translate_Phrase_Buyer( 'en-US' ) )->translate( [ Anchor_Translate_Segment::encode( 'Bye', [] ) ], 'es', false );
		$this->assertArrayNotHasKey( 'source', $this->google_calls()[1], 'Google is left to detect it.' );
	}

	public function test_the_api_test_lifts_only_the_pauses_it_proved_wrong() {
		$this->refuse( [ 'fr' => self::REFUSED_LANGUAGE ] );
		foreach ( [ '', '_es', '_fr', '_de' ] as $scope ) {
			$this->pause( 'anchor_translate_breaker' . $scope );
		}
		$results = $this->test_api( [ 'mx', 'fr', 'es' ] );
		$this->assertSame( [ 'mx', 'fr', 'es' ], array_keys( $results ) );
		$this->assertWPError( $results['mx'] );
		$this->assertWPError( $results['fr'] );
		$this->assertSame( 'HELLO WORLD', $results['es'] );
		$this->assertCount( 2, $this->google_calls(), 'mx is known to be wrong.' );
		foreach ( [ '' => false, '_es' => false, '_fr' => true, '_de' => true ] as $scope => $stays ) {
			$this->assertSame( $stays, false !== get_option( 'anchor_translate_breaker' . $scope ), "'$scope'" );
		}
	}

	public function test_a_storage_pause_is_lifted_only_when_storing_works() {
		$this->upper();
		$this->pause( 'anchor_translate_breaker', 'store' );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'REPLACE INTO ' ) ? 'REPLACE INTO nowhere_at_all VALUES (1)' : $query;
		};
		add_filter( 'query', $break );
		$this->test_api( [ 'es' ] );
		remove_filter( 'query', $break );
		$this->assertNotNull( Anchor_Translate_Breaker::state() );
		$this->test_api( [ 'es' ] );
		$this->assertNull( Anchor_Translate_Breaker::state() );
	}

	public function test_the_api_test_stops_at_a_fault_of_the_account_and_at_the_budget() {
		$this->stub_status( 403 );
		$this->pause( 'anchor_translate_breaker' );
		$this->assertSame( [ 'es' ], array_keys( $this->test_api( [ 'es', 'fr', 'de' ] ) ) );
		$this->assertCount( 1, $this->status_calls );
		$this->assertNotNull( Anchor_Translate_Breaker::state() );

		remove_all_filters( 'pre_http_request' );
		$this->upper();
		$this->cap( 25 );
		$results = $this->test_api( [ 'es', 'fr', 'de', 'it' ] );
		$this->assertSame( 'anchor_translate_budget', $results['de']->get_error_code() );
		$this->assertArrayNotHasKey( 'it', $results );
		$this->assertSame( 22, $this->spent() );
		$this->assertNull( Anchor_Translate_Breaker::state(), 'Google answered twice: nothing is wrong with the account.' );

		$this->pause( 'anchor_translate_breaker' );
		$this->test_api( [ 'es' ] );
		$this->assertNotNull( Anchor_Translate_Breaker::state(), 'No budget and no answer: nothing is known.' );
	}

	/* ------------------------------------------------------------------ time */

	/** Google takes this long, and gives up when the caller would. */
	private function slow( float $seconds, array &$timeouts = [] ): void {
		add_filter( 'pre_http_request', static function ( $pre, $args ) use ( $seconds, &$timeouts ) {
			$timeouts[] = $args['timeout'];
			usleep( (int) ( 1e6 * min( $seconds, $args['timeout'] ) ) );
			return $seconds > $args['timeout'] ? new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) : $pre;
		}, 20, 2 );
	}

	private function seconds( float $seconds ): void {
		add_filter( 'anchor_translate_buying_seconds', static function () use ( $seconds ) {
			return $seconds;
		} );
	}

	/** Each a request of its own. */
	private function long_paragraphs( int $count ): array {
		return array_map( static function ( $i ) {
			return "Paragraph $i " . str_repeat( 'a', 4000 );
		}, range( 1, $count ) );
	}

	public function test_a_page_view_stops_buying_in_time_and_every_visit_makes_progress() {
		$this->upper();
		$timeouts = [];
		$this->slow( 0.8, $timeouts );
		$this->seconds( 3 );
		$page    = $this->long_paragraphs( 5 );
		$missing = [];
		for ( $visit = 1; $visit <= 3; $visit++ ) {
			$started   = microtime( true );
			$result    = $this->buy( $page );
			$missing[] = count( $result['missing'] );
			$this->assertLessThan( 3, microtime( true ) - $started );
			$this->assertSame( (bool) $result['missing'], $result['blocked'] );
		}
		$this->assertSame( [ 3, 1, 0 ], $missing );
		$this->assertCount( 5, $timeouts, 'Nothing is bought twice.' );
		$this->assertLessThanOrEqual( 3, max( $timeouts ) );
		$this->assertNull( Anchor_Translate_Breaker::state(), 'Running out of time is not a fault.' );
	}

	public function test_the_time_limit_covers_all_calls_of_one_page_view() {
		$this->upper();
		$this->slow( 0.8 );
		$this->seconds( 2.5 );
		$buyer = new Anchor_Translate_Phrase_Buyer( 'en' );
		foreach ( $this->long_paragraphs( 2 ) as $i => $text ) {
			$result = $buyer->translate( [ Anchor_Translate_Segment::encode( $text, [] ) ], 'es', false );
			$this->assertSame( (bool) $i, $result['blocked'] );
		}
	}

	public function test_the_defaults_are_eight_seconds_in_all_and_six_for_one_request() {
		$this->upper();
		$timeouts = [];
		$this->slow( 0, $timeouts );
		$this->buy( [ 'Hello' ] );
		$this->assertEqualsWithDelta( 6, $timeouts[0], 0.01 );
		$seen = 0;
		add_filter( 'anchor_translate_buying_seconds', static function ( $seconds ) use ( &$seen ) {
			$seen = $seconds;
			return 1.5;
		} );
		$this->buy( [ 'Bye' ] );
		$this->assertSame( 8, $seen );
		$this->assertEqualsWithDelta( 1.5, $timeouts[1], 0.2 );
	}

	public function test_a_hang_pauses_at_once_and_stays_counted() {
		$this->upper();
		$timeouts = [];
		$this->slow( 60, $timeouts );
		$this->seconds( 1 );
		$this->assertTrue( $this->buy( $this->long_paragraphs( 3 ) )['blocked'] );
		$this->assertCount( 1, $timeouts );
		$this->assertSame( 'transport', Anchor_Translate_Breaker::state()['reason'] );
		$this->assertGreaterThan( 4000, $this->spent(), 'Google may bill it.' );
		$this->buy( [ 'Hello' ] );
		$this->assertCount( 1, $timeouts );
	}

	public function test_a_server_that_never_answers_or_never_connects_is_given_up_on() {
		$silent = stream_socket_server( 'tcp://127.0.0.1:0' ); // Accepts connections and says nothing.
		$to     = 'http://' . stream_socket_get_name( $silent, false ) . '/';
		$this->set_key( 'test-key' );
		$this->seconds( 1 );
		$connect = null;
		add_action( 'requests-requests.before_request', static function ( &$url, &$headers, &$data, &$type, &$options ) use ( &$connect ) {
			$connect = $options['connect_timeout'];
		}, 20, 5 );
		$instead = static function ( $pre, $args, $url ) use ( &$instead, $to ) {
			remove_filter( 'pre_http_request', $instead );
			return wp_remote_post( $to, $args );
		};
		add_filter( 'pre_http_request', $instead, 10, 3 );
		$started = microtime( true );
		$this->assertTrue( $this->buy( [ 'Hello' ] )['blocked'] );
		$this->assertLessThan( 2, microtime( true ) - $started );
		$this->assertSame( 2, $connect );
		$this->assertSame( 'transport', Anchor_Translate_Breaker::state()['reason'] );
		wp_remote_get( $this->closed_port() );
		$this->assertNotEquals( 2, $connect, 'Other requests keep their own.' );
		fclose( $silent );
	}

	/** Send what is meant for Google to $to instead, through WordPress's real HTTP code. */
	private function send_to( string $to ): void {
		remove_all_filters( 'pre_http_request' );
		$this->set_key( 'test-key' );
		$this->seconds( 1 );
		add_action( 'requests-requests.before_request', static function ( &$url ) use ( $to ) {
			$url = $to;
		}, 20 );
	}

	/** An address of this machine that nobody listens on. */
	private function closed_port(): string {
		$server  = stream_socket_server( 'tcp://127.0.0.1:0' );
		$address = stream_socket_get_name( $server, false );
		fclose( $server );
		return 'http://' . $address . '/';
	}

	public function transports(): array {
		return [ 'cURL' => [ false ], 'without cURL' => [ true ] ];
	}

	private function without_curl( bool $without ): void {
		if ( $without ) {
			add_action( 'requests-requests.before_request', static function ( &$url, &$headers, &$data, &$type, &$options ) {
				$options['transport'] = 'WpOrg\Requests\Transport\Fsockopen';
			}, 20, 5 );
		}
	}

	/** @dataProvider transports */
	public function test_a_request_that_never_reached_google_is_not_counted( bool $without_curl ) {
		foreach ( [ 'refused' => $this->closed_port(), 'no such host' => 'http://translate.invalid/' ] as $what => $to ) {
			delete_option( Anchor_Translate_Breaker::OPTION );
			$this->send_to( $to );
			$this->without_curl( $without_curl );
			$this->assertTrue( $this->buy( [ 'Hello' ] )['blocked'], $what );
			$this->assertSame( 'transport', Anchor_Translate_Breaker::state()['reason'], $what );
			$this->assertSame( 0, $this->spent(), $what );
		}
	}

	public function test_a_long_outage_does_not_use_up_the_day_or_the_pool() {
		$this->cap( 12 );
		Anchor_Translate_Spend_Ledger::grant_warm_allowance();
		$pool = Anchor_Translate_Spend_Ledger::warm_remaining();
		$this->send_to( $this->closed_port() );
		for ( $i = 0; $i < 5; $i++ ) {
			delete_option( Anchor_Translate_Breaker::OPTION );
			$this->buy( [ 'Hello you' ] );
			delete_option( Anchor_Translate_Breaker::OPTION );
			$this->buy( [ 'Longer than a whole day' ] );
		}
		$this->assertSame( 0, $this->spent() );
		$this->assertSame( $pool, Anchor_Translate_Spend_Ledger::warm_remaining() );
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::pool_spent_today() );
	}

	/** @dataProvider transports */
	public function test_a_request_that_was_sent_and_not_answered_stays_counted( bool $without_curl ) {
		$silent = stream_socket_server( 'tcp://127.0.0.1:0' );
		$this->send_to( 'http://' . stream_socket_get_name( $silent, false ) . '/' );
		$this->without_curl( $without_curl );
		$this->assertTrue( $this->buy( [ 'Hello' ] )['blocked'] );
		$this->assertSame( 5, $this->spent() );
		fclose( $silent );
	}

	public function test_a_connection_that_times_out_is_not_counted() {
		// Nobody takes connections from a full queue, so the next one waits until it gives up.
		$server = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create( [ 'socket' => [ 'backlog' => 1 ] ] ) );
		$queue  = [];
		for ( $i = 0; $i < 300; $i++ ) {
			$queued = @stream_socket_client( 'tcp://' . stream_socket_get_name( $server, false ), $errno, $error, 0.2 );
			if ( ! $queued ) {
				break;
			}
			$queue[] = $queued;
		}
		if ( $queued ) {
			$this->markTestSkipped( 'This system keeps taking connections.' );
		}
		$this->send_to( 'http://' . stream_socket_get_name( $server, false ) . '/' );
		$result = $this->buy( [ 'Hello' ] );
		array_map( 'fclose', $queue );
		fclose( $server );
		$this->assertTrue( $result['blocked'] );
		$this->assertSame( 0, $this->spent() );
	}

	public function test_an_error_nobody_can_vouch_for_stays_counted() {
		// Another plugin may have sent the request its own way, whatever its message says.
		$this->set_key( 'test-key' );
		add_filter( 'pre_http_request', static function () {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		} );
		$this->buy( [ 'Hello' ] );
		$this->assertSame( 5, $this->spent() );
	}

	public function test_a_link_inside_a_link_completes_and_is_then_free() {
		$this->upper();
		$page  = [ '<a href="/1">one <a href="/2">two</a> three</a>' ];
		$first = $this->buy( $page );
		$this->assertSame( [], $first['missing'] );
		$this->assertSame( '<a href="/1">ONE <a href="/2">TWO</a> THREE</a>', $first['found'][0] );
		$calls = count( $this->google_calls() );
		$spent = $this->spent();
		$sent  = array_merge( ...array_column( $this->google_calls(), 'q' ) );
		$this->assertSame( [ 'one', 'two', 'three' ], $sent, 'A sentence that cannot decode is never bought.' );
		$this->assertSame( strlen( 'onetwothree' ), $spent );

		$this->assertSame( $first, $this->buy( $page ) );
		$this->assertCount( $calls, $this->google_calls() );
		$this->assertSame( $spent, $this->spent() );
	}

	public function test_a_string_bought_by_a_fallback_is_not_sent_again_by_a_later_batch() {
		$this->stub_google( static function ( $text ) {
			return preg_replace( '/<[^>]*>/', '', $text ); // Every sentence comes back without its tags.
		} );
		$result = $this->buy( [ 'Call <b>today</b> for more', str_repeat( 'a', 4995 ), 'today' ] );
		$this->assertSame( [], $result['missing'] );

		$sent = array_merge( ...array_column( $this->google_calls(), 'q' ) );
		$this->assertContains( 'today', $sent );
		$this->assertSame( array_values( array_unique( $sent ) ), $sent );
	}
}
