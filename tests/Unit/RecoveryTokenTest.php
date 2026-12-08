<?php

declare( strict_types=1 );

namespace CartRebound\Tests\Unit;

use Brain\Monkey\Functions;
use CartRebound\Events\EventDispatcher;
use CartRebound\Recovery\RecoveryHandler;
use CartRebound\Recovery\RecoveryLink;
use CartRebound\Recovery\UnsubscribeHandler;
use CartRebound\Support\Settings;
use CartRebound\Tests\TestCase;
use CartRebound\Tracking\CartTracker;
use CartRebound\Tracking\SessionManager;

/**
 * @covers \CartRebound\Recovery\RecoveryLink
 * @covers \CartRebound\Recovery\RecoveryHandler
 * @covers \CartRebound\Recovery\UnsubscribeHandler
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RecoveryTokenTest extends TestCase {

	/** @var RecoveryTokenWpdb */
	private $wpdb;

	protected function set_up(): void {
		parent::set_up();

		$this->wpdb      = new RecoveryTokenWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'home_url' )->justReturn( 'https://shop.test/' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( array $args, string $url ): string {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'wp_generate_password' )->justReturn( str_repeat( 'N', 32 ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'get_option' )->justReturn( array( 'tracking_enabled' => false ) );
	}

	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'], $_GET[ RecoveryLink::QUERY_FLAG ], $_GET[ RecoveryLink::QUERY_TOKEN ] );
		parent::tear_down();
	}

	public function test_unsubscribe_token_round_trips_to_its_cart(): void {
		$links = new RecoveryLink();
		$token = $links->unsubscribe_token( 42 );

		$this->assertMatchesRegularExpression( '/\A42-[a-f0-9]{32}\z/', $token );
		$this->assertSame( 42, $links->unsubscribe_cart_id( $token ) );
	}

	public function test_a_forged_unsubscribe_token_is_rejected(): void {
		$links  = new RecoveryLink();
		$forged = '43-' . substr( $links->unsubscribe_token( 42 ), 3 );

		$this->assertSame( 0, $links->unsubscribe_cart_id( $forged ) );
		$this->assertSame( 0, $links->unsubscribe_cart_id( str_repeat( 'a', 32 ) ) );
		$this->assertSame( 0, $links->unsubscribe_cart_id( '' ) );
	}

	public function test_unsubscribe_url_swaps_the_recovery_token_for_the_stable_cart_token(): void {
		$this->wpdb->rows = array( array( 'id' => 42 ) );
		$links            = new RecoveryLink();

		$url = $links->unsubscribe_url( 'recoverytoken' );

		$this->assertStringContainsString( 'cart_rebound_token=' . $links->unsubscribe_token( 42 ), $url );
		$this->assertStringNotContainsString( 'recoverytoken', $url );
	}

	public function test_unsubscribe_url_keeps_a_token_no_cart_holds(): void {
		$url = ( new RecoveryLink() )->unsubscribe_url( 'sample-token' );

		$this->assertStringContainsString( 'cart_rebound_token=sample-token', $url );
	}

	public function test_unsubscribe_link_finds_its_cart_after_the_recovery_token_rotated(): void {
		$links            = new RecoveryLink();
		$this->wpdb->rows = array(
			array(
				'id'             => 42,
				'email'          => 'shopper@example.com',
				'recovery_token' => 'rotated',
			),
		);

		$row = $this->call_private( new UnsubscribeHandler( $links, new EventDispatcher( $links ) ), 'cart_for', $links->unsubscribe_token( 42 ) );

		$this->assertSame( 42, $row['id'] );
		$this->assertSame( array( 'wp_cart_rebound_sessions', 'id', 42, 1 ), $this->wpdb->last_args );
	}

	public function test_unsubscribe_link_still_accepts_a_legacy_recovery_token(): void {
		$links            = new RecoveryLink();
		$this->wpdb->rows = array( array( 'id' => 42 ) );

		$row = $this->call_private( new UnsubscribeHandler( $links, new EventDispatcher( $links ) ), 'cart_for', 'legacytoken' );

		$this->assertSame( 42, $row['id'] );
		$this->assertContains( 'legacytoken', $this->wpdb->last_args );
	}

	public function test_unsubscribe_link_finds_its_cart_after_a_restore_replaced_its_recovery_token(): void {
		$links                   = new RecoveryLink();
		$this->wpdb->result_sets = array(
			array(),
			array(
				array(
					'id'    => 42,
					'email' => 'shopper@example.com',
				),
			),
		);

		Functions\expect( 'get_transient' )
			->once()
			->with( \Mockery::pattern( '/\Acart_rebound_retired_[a-f0-9]{32}\z/' ) )
			->andReturn( '42' );

		$row = $this->call_private( new UnsubscribeHandler( $links, new EventDispatcher( $links ) ), 'cart_for', 'oldtoken' );

		$this->assertSame( 42, $row['id'] );
		$this->assertSame( array( 'wp_cart_rebound_sessions', 'id', 42, 1 ), $this->wpdb->last_args );
	}

	public function test_an_unknown_unsubscribe_token_finds_no_cart(): void {
		$links                   = new RecoveryLink();
		$this->wpdb->result_sets = array( array() );

		Functions\expect( 'get_transient' )->once()->andReturn( false );

		$this->assertNull( $this->call_private( new UnsubscribeHandler( $links, new EventDispatcher( $links ) ), 'cart_for', 'unknown' ) );
	}

	public function test_restoring_claims_and_rotates_the_token(): void {
		$this->wpdb->affected = 1;

		Functions\expect( 'set_transient' )
			->once()
			->with( \Mockery::pattern( '/\Acart_rebound_retired_[a-f0-9]{32}\z/' ), 7, RecoveryLink::RETIRED_TOKEN_TTL )
			->andReturn( true );

		$claimed = $this->call_private( $this->handler(), 'claim_token', 7, 'oldtoken' );

		$this->assertTrue( $claimed );
		$this->assertStringStartsWith( 'UPDATE %i SET %i = %s WHERE', $this->wpdb->last_query );
		$this->assertSame(
			array( 'wp_cart_rebound_sessions', 'recovery_token', str_repeat( 'N', 32 ), 'id', 7, 'recovery_token', 'oldtoken' ),
			$this->wpdb->last_args
		);
	}

	public function test_a_token_already_used_cannot_be_claimed_again(): void {
		$this->wpdb->affected = 0;

		Functions\expect( 'set_transient' )->never();

		$this->assertFalse( $this->call_private( $this->handler(), 'claim_token', 7, 'oldtoken' ) );
	}

	public function test_a_second_open_of_a_used_link_restores_nothing(): void {
		$_GET[ RecoveryLink::QUERY_FLAG ]  = '1';
		$_GET[ RecoveryLink::QUERY_TOKEN ] = 'oldtoken';
		$this->wpdb->rows                  = array( $this->row() );
		$this->wpdb->affected              = 0;

		$wc = new RecoveryTokenWc();
		Functions\when( 'WC' )->justReturn( $wc );

		$this->handler()->handle();

		$this->assertSame( 0, $wc->cart->emptied );
		$this->assertSame( array(), $this->wpdb->updates );
	}

	public function test_a_failed_restore_puts_the_old_token_back(): void {
		$_GET[ RecoveryLink::QUERY_FLAG ]  = '1';
		$_GET[ RecoveryLink::QUERY_TOKEN ] = 'oldtoken';
		$this->wpdb->rows                  = array( $this->row() );
		$this->wpdb->affected              = 1;

		Functions\when( 'set_transient' )->justReturn( true );

		$wc       = new RecoveryTokenWc();
		$wc->cart = null;
		Functions\when( 'WC' )->justReturn( $wc );

		$this->handler()->handle();

		$this->assertSame( array( array( 'recovery_token' => 'oldtoken' ) ), array_column( $this->wpdb->updates, 'data' ) );
	}

	public function test_prefill_skips_a_visitor_logged_in_as_someone_else(): void {
		$customer = new RecoveryTokenCustomer();
		Functions\when( 'WC' )->justReturn( (object) array( 'customer' => $customer ) );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 9 );

		$this->call_private( $this->handler(), 'prefill_customer', $this->row( array( 'user_id' => 3 ) ) );

		$this->assertSame( array(), $customer->written );
		$this->assertFalse( $customer->saved );
	}

	public function test_prefill_fills_only_empty_fields(): void {
		$customer                           = new RecoveryTokenCustomer();
		$customer->values['billing_email']  = 'own@example.com';
		$customer->values['billing_phone']  = '+1 555 0100';
		Functions\when( 'WC' )->justReturn( (object) array( 'customer' => $customer ) );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'is_email' )->justReturn( true );

		$this->call_private( $this->handler(), 'prefill_customer', $this->row() );

		$this->assertArrayNotHasKey( 'billing_email', $customer->written );
		$this->assertArrayNotHasKey( 'billing_phone', $customer->written );
		$this->assertSame( 'Ada', $customer->written['billing_first_name'] );
		$this->assertTrue( $customer->saved );
	}

	private function handler(): RecoveryHandler {
		$events   = new EventDispatcher( new RecoveryLink() );
		$sessions = new SessionManager( $events );

		return new RecoveryHandler( $sessions, $events, new CartTracker( $sessions, new Settings(), $events ) );
	}

	/**
	 * @param array<string, mixed> $overrides Column overrides.
	 * @return array<string, mixed>
	 */
	private function row( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'             => 7,
				'status'         => 'abandoned',
				'user_id'        => 0,
				'email'          => 'shopper@example.com',
				'first_name'     => 'Ada',
				'last_name'      => 'Lovelace',
				'phone'          => '+44 20 0000',
				'recovery_token' => 'oldtoken',
				'cart_contents'  => '[{"product_id":5,"quantity":1}]',
				'coupons'        => '[]',
			),
			$overrides
		);
	}

	/**
	 * @param object $object Instance.
	 * @param string $method Private method.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function call_private( $object, string $method, ...$args ) {
		$reflection = new \ReflectionMethod( $object, $method );
		$reflection->setAccessible( true );

		return $reflection->invoke( $object, ...$args );
	}
}

// phpcs:disable -- lightweight test fixtures.

class RecoveryTokenWpdb {

	public $prefix = 'wp_';

	/** @var array<int, array<string, mixed>> */
	public $rows = array();

	/** @var array<int, array<int, array<string, mixed>>> One result set per get_results() call, before falling back to $rows. */
	public $result_sets = array();

	/** @var int */
	public $affected = 0;

	/** @var string */
	public $last_query = '';

	/** @var array<int, mixed> */
	public $last_args = array();

	/** @var array<int, array{data: array<string, mixed>, where: array<string, mixed>}> */
	public $updates = array();

	public function prepare( $query, $args = array() ) {
		$this->last_query = $query;
		$this->last_args  = is_array( $args ) ? $args : array( $args );

		return $query;
	}

	public function get_results( $query, $output ) {
		if ( array() !== $this->result_sets ) {
			return array_shift( $this->result_sets );
		}

		return $this->rows;
	}

	public function query( $query ) {
		return $this->affected;
	}

	public function update( $table, $data, $where ) {
		$this->updates[] = array(
			'data'  => $data,
			'where' => $where,
		);

		return 1;
	}
}

class RecoveryTokenCart {

	/** @var int */
	public $emptied = 0;

	public function empty_cart(): void {
		++$this->emptied;
	}

	public function add_to_cart( $product_id, $quantity, $variation_id, $variation ) {
		return 'line';
	}
}

class RecoveryTokenWc {

	/** @var RecoveryTokenCart|null */
	public $cart;

	/** @var null */
	public $session = null;

	/** @var null */
	public $customer = null;

	public function __construct() {
		$this->cart = new RecoveryTokenCart();
	}
}

class RecoveryTokenCustomer {

	/** @var array<string, string> */
	public $values = array();

	/** @var array<string, string> */
	public $written = array();

	/** @var bool */
	public $saved = false;

	public function __call( $name, $arguments ) {
		$property = substr( $name, 4 );

		if ( 0 === strpos( $name, 'get_' ) ) {
			return $this->values[ $property ] ?? '';
		}

		$this->values[ $property ]  = (string) $arguments[0];
		$this->written[ $property ] = (string) $arguments[0];

		return null;
	}

	public function save(): void {
		$this->saved = true;
	}
}
