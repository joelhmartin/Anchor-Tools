<?php
/**
 * Translate: the spend ledger. Characters are billed, so these are money tests.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Budget extends Anchor_Translate_TestCase {

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
		$this->cap( 100 );
	}

	private function cap( $value ): void {
		remove_all_filters( 'anchor_translate_daily_character_limit' );
		add_filter( 'anchor_translate_daily_character_limit', static function () use ( $value ) {
			return $value;
		} );
	}

	private function warm( int $chars ): void {
		remove_all_filters( 'anchor_translate_warm_allowance' );
		add_filter( 'anchor_translate_warm_allowance', static function () use ( $chars ) {
			return $chars;
		} );
		Anchor_Translate_Spend_Ledger::grant_warm_allowance();
	}

	private function today(): string {
		return gmdate( 'Y-m-d' );
	}

	public function test_reserve_stops_at_the_daily_cap() {
		$this->assertSame( $this->today(), Anchor_Translate_Spend_Ledger::reserve( 60 ) );
		$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 60 ) );
		$this->assertSame( 60, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( $this->today(), Anchor_Translate_Spend_Ledger::reserve( 40 ), 'Exactly reaching the cap is allowed.' );
		$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 1 ) );
	}

	public function test_warm_pool_is_used_after_the_day_is_spent() {
		$this->warm( 50 );
		Anchor_Translate_Spend_Ledger::reserve( 100 );

		$this->assertSame( 'warm', Anchor_Translate_Spend_Ledger::reserve( 50 ) );
		$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 1 ) );
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::warm_remaining() );
		$this->assertSame( 100, Anchor_Translate_Spend_Ledger::spent_today() );
	}

	public function test_a_reservation_is_never_split_across_buckets() {
		$this->warm( 50 );
		Anchor_Translate_Spend_Ledger::reserve( 80 );

		$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 60 ) );
		$this->assertSame( 80, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 50, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_grant_sets_the_pool_instead_of_adding_to_it() {
		$this->warm( 50 );
		$this->warm( 50 );
		$this->assertSame( 50, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_nothing_is_reserved_or_granted_until_the_schema_is_current() {
		$this->warm( 50 );
		foreach ( [ false, '0' ] as $version ) {
			false === $version ? delete_option( Anchor_Translate_Schema::VERSION_OPTION ) : update_option( Anchor_Translate_Schema::VERSION_OPTION, $version, false );
			$this->warm( 900 );
			$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 1 ) );
			$this->assertSame( 0, Anchor_Translate_Spend_Ledger::spent_today() );
			$this->assertSame( 50, Anchor_Translate_Spend_Ledger::warm_remaining() );
		}
	}

	public function test_default_limit_and_allowance() {
		remove_all_filters( 'anchor_translate_daily_character_limit' );
		remove_all_filters( 'anchor_translate_warm_allowance' );
		Anchor_Translate_Spend_Ledger::grant_warm_allowance();

		$this->assertSame( 20000, Anchor_Translate_Spend_Ledger::limit() );
		$this->assertSame( 300000, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_zero_or_negative_cap_spends_nothing_daily() {
		foreach ( [ 0, -5, '0' ] as $value ) {
			$this->cap( $value );
			$this->assertSame( 0, Anchor_Translate_Spend_Ledger::limit() );
			$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 1 ) );
		}
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::spent_today() );

		foreach ( [ null, false, 'lots' ] as $value ) {
			$this->cap( $value );
			$this->assertSame( 20000, Anchor_Translate_Spend_Ledger::limit() );
		}
	}

	public function test_zero_or_negative_reservations_charge_nothing() {
		$this->warm( 50 );

		$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 0 ) );
		$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( -500 ) );
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 50, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_refund_restores_the_bucket_and_never_goes_below_zero() {
		$bucket = Anchor_Translate_Spend_Ledger::reserve( 60 );
		Anchor_Translate_Spend_Ledger::refund( 20, $bucket );
		$this->assertSame( 40, Anchor_Translate_Spend_Ledger::spent_today() );

		Anchor_Translate_Spend_Ledger::refund( -20, $bucket );
		$this->assertSame( 40, Anchor_Translate_Spend_Ledger::spent_today() );

		Anchor_Translate_Spend_Ledger::refund( 500, $bucket );
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::spent_today() );
	}

	public function test_warm_refund_restores_the_pool_but_cannot_mint_more_than_the_grant() {
		$this->warm( 50 );
		$this->cap( 0 );
		Anchor_Translate_Spend_Ledger::reserve( 30 );

		Anchor_Translate_Spend_Ledger::refund( 10, 'warm' );
		$this->assertSame( 30, Anchor_Translate_Spend_Ledger::warm_remaining() );

		Anchor_Translate_Spend_Ledger::refund( 500, 'warm' );
		$this->assertSame( 50, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	/**
	 * Six separate PHP processes each reserve 5,000 at the same moment.
	 *
	 * @return string[] What each one got: the bucket charged, or "refused".
	 */
	private function race( int $cap ): array {
		global $wpdb;
		$wpdb->query( 'COMMIT' ); // The workers are separate connections.

		return $this->run_workers( array_fill( 0, 6, [ __DIR__ . '/translate-reserve-worker.php', (string) $cap, '5000' ] ) );
	}

	/** Committed rows outlive the test transaction, so remove them by hand. */
	private function empty_ledger(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Anchor_Translate_Schema::ledger_table() );
		$wpdb->query( 'COMMIT' );
	}

	private function assert_four_of_six( string $bucket, array $results ): void {
		$this->assertSame( 4, count( array_keys( $results, $bucket, true ) ), implode( ',', $results ) );
		$this->assertSame( 2, count( array_keys( $results, 'refused', true ) ), implode( ',', $results ) );
	}

	public function test_parallel_processes_cannot_exceed_the_cap() {
		$this->empty_ledger();
		$results = $this->race( 20000 );
		$spent   = Anchor_Translate_Spend_Ledger::spent_today();
		$this->empty_ledger();

		$this->assert_four_of_six( gmdate( 'Y-m-d' ), $results );
		$this->assertSame( 20000, $spent );
	}

	public function test_parallel_processes_cannot_overdraw_the_warm_pool() {
		$this->empty_ledger();
		$this->warm( 20000 );
		$results = $this->race( 0 );
		$left    = Anchor_Translate_Spend_Ledger::warm_remaining();
		$this->empty_ledger();

		$this->assert_four_of_six( 'warm', $results );
		$this->assertSame( 0, $left );
	}

	public function test_purchases_from_the_pool_are_counted_for_the_day() {
		$this->warm( 50 );
		Anchor_Translate_Spend_Ledger::reserve( 100 );
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::pool_spent_today() );

		Anchor_Translate_Spend_Ledger::reserve( 30 );
		Anchor_Translate_Spend_Ledger::reserve( 30 ); // Refused: not counted.
		$this->assertSame( [ 30, 20, 100 ], [ Anchor_Translate_Spend_Ledger::pool_spent_today(), Anchor_Translate_Spend_Ledger::warm_remaining(), Anchor_Translate_Spend_Ledger::spent_today() ] );

		Anchor_Translate_Spend_Ledger::refund( 10, 'warm' );
		$this->assertSame( [ 20, 30 ], [ Anchor_Translate_Spend_Ledger::pool_spent_today(), Anchor_Translate_Spend_Ledger::warm_remaining() ] );
		Anchor_Translate_Spend_Ledger::refund( 500, 'warm' );
		$this->assertSame( [ 0, 50 ], [ Anchor_Translate_Spend_Ledger::pool_spent_today(), Anchor_Translate_Spend_Ledger::warm_remaining() ] );
	}

	public function test_parallel_processes_are_all_counted_as_pool_purchases() {
		$this->empty_ledger();
		$this->warm( 20000 );
		$results = $this->race( 0 );
		$counted = Anchor_Translate_Spend_Ledger::pool_spent_today();
		$this->empty_ledger();

		$this->assert_four_of_six( 'warm', $results );
		$this->assertSame( 20000, $counted );
	}

	public function test_refund_goes_to_the_day_that_was_charged() {
		global $wpdb;
		$yesterday = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$wpdb->insert( Anchor_Translate_Schema::ledger_table(), [ 'bucket' => $yesterday, 'chars' => 500 ] );
		Anchor_Translate_Spend_Ledger::reserve( 60 );

		Anchor_Translate_Spend_Ledger::refund( 200, $yesterday );

		$this->assertSame( 60, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( '300', $wpdb->get_var( $wpdb->prepare( 'SELECT chars FROM ' . Anchor_Translate_Schema::ledger_table() . ' WHERE bucket = %s', $yesterday ) ) );
	}
}
