<?php

declare( strict_types=1 );

namespace CartRebound\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use CartRebound\Events\EventDispatcher;
use CartRebound\Models\CartSession;
use CartRebound\Recovery\RecoveryLink;
use CartRebound\Support\Settings;
use CartRebound\Tests\TestCase;
use CartRebound\Tracking\CartTracker;
use CartRebound\Tracking\SessionManager;

/**
 * @covers \CartRebound\Tracking\CartTracker
 */
final class CartTrackerTest extends TestCase {

	/** @var CartTrackerWpdb */
	private $wpdb;

	protected function set_up(): void {
		parent::set_up();

		$this->wpdb      = new CartTrackerWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wc_get_cart_url' )->justReturn( 'https://shop.test/cart' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://shop.test/cart?recover' );
	}

	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tear_down();
	}

	private function events(): EventDispatcher {
		return new EventDispatcher( new RecoveryLink() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_master_switch_gates_tracking(): void {
		Functions\when( 'WC' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );

		$enabled = array( 'tracking_enabled' => true );
		Functions\when( 'get_option' )->alias(
			static function () use ( &$enabled ) {
				return $enabled;
			}
		);

		$tracker = new CartTracker( new SessionManager( $this->events() ), new Settings(), $this->events() );
		$allowed = new \ReflectionMethod( $tracker, 'tracking_allowed' );
		$allowed->setAccessible( true );

		$this->assertTrue( $allowed->invoke( $tracker ) );

		$enabled = array( 'tracking_enabled' => false );

		$this->assertFalse( $allowed->invoke( $tracker ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider guest_agents
	 */
	public function test_guest_carts_from_crawlers_are_not_tracked( string $agent, bool $tracked ): void {
		Functions\when( 'WC' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn(
			array(
				'tracking_enabled' => true,
				'guest_tracking'   => true,
			)
		);
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		$_SERVER['HTTP_USER_AGENT'] = $agent;

		$tracker = new CartTracker( new SessionManager( $this->events() ), new Settings(), $this->events() );
		$allowed = new \ReflectionMethod( $tracker, 'tracking_allowed' );
		$allowed->setAccessible( true );

		$this->assertSame( $tracked, $allowed->invoke( $tracker ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function guest_agents(): array {
		return array(
			'chrome'      => array( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36', true ),
			'iphone'      => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', true ),
			'cubot phone' => array( 'Mozilla/5.0 (Linux; Android 10; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36', true ),
			'googlebot'   => array( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', false ),
			'ahrefs'      => array( 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', false ),
			'headless'    => array( 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0 Safari/537.36', false ),
			'curl'        => array( 'curl/8.5.0', false ),
			'python'      => array( 'python-requests/2.32.3', false ),
			'empty'       => array( '', false ),
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_store_can_overrule_crawler_detection(): void {
		Functions\when( 'WC' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn(
			array(
				'tracking_enabled' => true,
				'guest_tracking'   => true,
			)
		);
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Filters\expectApplied( 'cart_rebound_is_crawler' )->once()->with( true, 'curl/8.5.0' )->andReturn( false );

		$_SERVER['HTTP_USER_AGENT'] = 'curl/8.5.0';

		$tracker = new CartTracker( new SessionManager( $this->events() ), new Settings(), $this->events() );
		$allowed = new \ReflectionMethod( $tracker, 'tracking_allowed' );
		$allowed->setAccessible( true );

		$this->assertTrue( $allowed->invoke( $tracker ) );
	}

	public function test_returning_shopper_reopens_the_cart_but_keeps_its_abandonment_stamp(): void {
		$this->wpdb->rows[] = array(
			'id'                   => 7,
			'session_key'          => 'key-7',
			'status'               => CartSession::STATUS_ABANDONED,
			'abandoned_at'         => '2026-08-01 10:00:00',
			'abandonment_notified' => 1,
		);

		add_action( 'cart_rebound_cart_status_active', '__return_null' );
		Actions\expectDone( 'cart_rebound_cart_status_active' )->once()->with(
			\Mockery::on(
				static function ( $payload ): bool {
					return 7 === $payload['cart_id'] && CartSession::STATUS_ABANDONED === $payload['previous_status'];
				}
			)
		);

		$tracker = new CartTracker( new SessionManager( $this->events() ), new Settings(), $this->events() );

		$this->assertSame( 7, $tracker->upsert( 'key-7', array( 'items_count' => 2, 'cart_total' => 40.0 ) ) );

		$written = $this->wpdb->updated['data'];

		$this->assertSame( CartSession::STATUS_ACTIVE, $written['status'] );
		$this->assertSame( 0, $written['abandonment_notified'] );

		// OrderLinker reads abandoned_at to attribute a later paid order, so reopening must keep it.
		$this->assertArrayNotHasKey( 'abandoned_at', $written );
	}
}

// phpcs:disable -- lightweight custom-table test fixture.

class CartTrackerWpdb {

	public $prefix = 'wp_';

	/** @var array<int, array<string, mixed>> */
	public $rows = array();

	/** @var array{table: string, data: array<string, mixed>, where: array<string, mixed>} */
	public $updated = array(
		'table' => '',
		'data'  => array(),
		'where' => array(),
	);

	public function prepare( $query, $args = array() ) {
		return $query;
	}

	public function get_results( $query, $output ) {
		return $this->rows;
	}

	public function update( $table, $data, $where ) {
		$this->updated = array(
			'table' => $table,
			'data'  => $data,
			'where' => $where,
		);

		return 1;
	}
}
