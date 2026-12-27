<?php
/**
 * Translate: phrase table, schema install and the carry-over of the old budget option.
 *
 * @package Anchor\Translate\Tests
 */

class Test_Translate_Store extends Anchor_Translate_TestCase {

	public function set_up() {
		parent::set_up();
		$this->use_real_tables();
	}

	private function age( string $text, int $days ): void {
		global $wpdb;
		$wpdb->update(
			Anchor_Translate_Schema::phrase_table(),
			[ 'last_used' => gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ],
			[ 'hash' => Anchor_Translate_Phrase_Store::hash( $text ) ]
		);
	}

	private function last_used( string $text ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare(
			'SELECT last_used FROM ' . Anchor_Translate_Schema::phrase_table() . ' WHERE hash = %s',
			Anchor_Translate_Phrase_Store::hash( $text )
		) );
	}

	public function test_phrase_survives_an_object_cache_flush() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello' => 'Hola' ], 'es' );
		wp_cache_flush();

		$this->assertSame( [ 'Hello' => 'Hola' ], Anchor_Translate_Phrase_Store::get_many( [ 'Hello', 'Missing' ], 'es' ) );
		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [ 'Hello' ], 'fr' ) );
		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [], 'es' ) );
	}

	public function test_case_accent_and_space_variants_are_different_phrases() {
		$map = [ 'Café' => 'a', 'cafe' => 'b', 'Cafe' => 'c', 'cafe ' => 'd' ];
		Anchor_Translate_Phrase_Store::put_many( $map, 'es' );

		$this->assertEquals( $map, Anchor_Translate_Phrase_Store::get_many( array_keys( $map ), 'es' ) );
		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [ 'CAFÉ', ' cafe' ], 'es' ) );
	}

	public function test_numeric_looking_and_percent_texts_can_be_looked_up() {
		Anchor_Translate_Phrase_Store::put_many( [ '123' => 'uno', '0123' => 'dos', '1.5' => 'tres', '100% %s off' => "d'%d" ], 'es' );
		$found = Anchor_Translate_Phrase_Store::get_many( [ '123', '0123', '1.5', '100% %s off' ], 'es' );

		$this->assertCount( 4, $found );
		$this->assertSame( 'uno', $found['123'] );
		$this->assertSame( 'dos', $found['0123'] );
		$this->assertSame( 'tres', $found['1.5'] );
		$this->assertSame( "d'%d", $found['100% %s off'] );
	}

	public function test_a_later_put_replaces_the_translation() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Hi' => 'uno' ], 'es' );
		Anchor_Translate_Phrase_Store::put_many( [ 'Hi' => 'dos' ], 'es' );

		$this->assertSame( [ 'Hi' => 'dos' ], Anchor_Translate_Phrase_Store::get_many( [ 'Hi' ], 'es' ) );
	}

	public function test_more_than_one_chunk_round_trips_in_one_query_per_500() {
		global $wpdb;
		$map = [];
		for ( $i = 0; $i < 1201; $i++ ) {
			$map[ "Phrase $i" ] = "Frase $i";
		}
		Anchor_Translate_Phrase_Store::put_many( $map, 'es' );

		$before = $wpdb->num_queries;
		$found  = Anchor_Translate_Phrase_Store::get_many( array_keys( $map ), 'es' );

		$this->assertSame( 3, $wpdb->num_queries - $before );
		$this->assertEquals( $map, $found );
	}

	public function test_one_unstorable_phrase_does_not_lose_its_neighbours() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Good' => 'Bueno', 'Bad' => "\xC3\x28", 'Fine' => 'Bien' ], 'es' );

		$this->assertEquals(
			[ 'Good' => 'Bueno', 'Fine' => 'Bien' ],
			Anchor_Translate_Phrase_Store::get_many( [ 'Good', 'Bad', 'Fine' ], 'es' )
		);
	}

	public function test_database_errors_read_as_not_found_and_print_nothing() {
		global $wpdb;
		Anchor_Translate_Phrase_Store::put_many( [ 'Hello' => 'Hola' ], 'es' );
		$break = static function ( $query ) {
			return str_replace( 'anchor_translate_', 'anchor_missing_', $query );
		};
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors( false );
		$this->expectOutputString( '' );

		$this->assertSame( [], Anchor_Translate_Phrase_Store::get_many( [ 'Hello' ], 'es' ) );
		Anchor_Translate_Phrase_Store::put_many( [ 'Bye' => 'Adiós' ], 'es' );
		$this->assertSame( 0, Anchor_Translate_Phrase_Store::prune() );
		$this->assertNull( Anchor_Translate_Spend_Ledger::reserve( 1 ), 'No ledger means nothing may be spent.' );
		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::warm_remaining() );

		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );
	}

	public function test_prune_removes_only_phrases_unused_for_180_days() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Old' => 'a', 'Today' => 'b' ], 'es' );
		$this->age( 'Old', 181 );

		$this->assertSame( 1, Anchor_Translate_Phrase_Store::prune() );
		$this->assertSame( [ 'Today' => 'b' ], Anchor_Translate_Phrase_Store::get_many( [ 'Old', 'Today' ], 'es' ) );
	}

	public function test_reading_refreshes_last_used_only_when_older_than_30_days() {
		Anchor_Translate_Phrase_Store::put_many( [ 'Stale' => 'a', 'Recent' => 'b' ], 'es' );
		$this->age( 'Stale', 31 );
		$this->age( 'Recent', 29 );
		$recent = $this->last_used( 'Recent' );

		Anchor_Translate_Phrase_Store::get_many( [ 'Stale', 'Recent' ], 'es' );

		$this->assertSame( gmdate( 'Y-m-d' ), $this->last_used( 'Stale' ) );
		$this->assertSame( $recent, $this->last_used( 'Recent' ) );
	}

	private function old_option( int $chars, int $warm, string $date = '' ): void {
		update_option( 'anchor_translate_budget', [ 'date' => $date ?: gmdate( 'Y-m-d' ), 'chars' => $chars, 'warm' => $warm ], false );
		delete_option( Anchor_Translate_Schema::VERSION_OPTION );
	}

	public function test_first_install_carries_over_the_old_budget_exactly_once() {
		$this->old_option( 700, 5000 );
		Anchor_Translate_Schema::maybe_install();

		$this->assertSame( 700, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 5000, Anchor_Translate_Spend_Ledger::warm_remaining() );
		$this->assertFalse( get_option( 'anchor_translate_budget' ) );
		$this->assertSame( Anchor_Translate_Schema::VERSION, get_option( Anchor_Translate_Schema::VERSION_OPTION ) );

		// A second request that read the old option before the first one finished.
		Anchor_Translate_Spend_Ledger::reserve( 100 );
		$this->old_option( 700, 5000 );
		Anchor_Translate_Schema::maybe_install();

		$this->assertSame( 800, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 5000, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_yesterdays_spend_is_not_carried_but_the_warm_pool_is() {
		$this->old_option( 700, 5000, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) );
		Anchor_Translate_Schema::maybe_install();

		$this->assertSame( 0, Anchor_Translate_Spend_Ledger::spent_today() );
		$this->assertSame( 5000, Anchor_Translate_Spend_Ledger::warm_remaining() );
	}

	public function test_failed_carry_over_keeps_the_old_option_and_retries() {
		$this->old_option( 700, 5000 );
		$break = static function ( $query ) {
			return 0 === strpos( $query, 'INSERT IGNORE' ) ? 'SELECT broken FROM nowhere' : $query;
		};
		add_filter( 'query', $break );
		Anchor_Translate_Schema::maybe_install();
		remove_filter( 'query', $break );

		$this->assertNotFalse( get_option( 'anchor_translate_budget' ) );
		$this->assertFalse( get_option( Anchor_Translate_Schema::VERSION_OPTION ) );
	}

	public function test_installed_schema_costs_no_extra_queries() {
		global $wpdb;
		Anchor_Translate_Schema::maybe_install();
		get_option( Anchor_Translate_Schema::VERSION_OPTION );
		$before = $wpdb->num_queries;

		Anchor_Translate_Schema::maybe_install();

		$this->assertSame( 0, $wpdb->num_queries - $before );
	}
}
