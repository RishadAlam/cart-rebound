<?php

declare( strict_types=1 );

namespace CartRebound\Tests\Unit;

use Brain\Monkey\Functions;
use CartRebound\Admin\ReviewPrompt;
use CartRebound\Cron\Scheduler;
use CartRebound\Events\EventDispatcher;
use CartRebound\Mail\RecoveryMailer;
use CartRebound\Mail\TemplateStore;
use CartRebound\Models\CartSession;
use CartRebound\Recovery\OrderLinker;
use CartRebound\Recovery\RecoveryLink;
use CartRebound\Support\Settings;
use CartRebound\Tests\TestCase;
use CartRebound\Tracking\SessionManager;

/**
 * @covers \CartRebound\Recovery\OrderLinker
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class OrderLinkerTest extends TestCase {

	/** @var OrderLinkerWpdb */
	private $wpdb;

	/** @var array<int, OrderLinkerOrder> */
	private $orders = array();

	/** @var int */
	private $cleared_jobs = 0;

	protected function set_up(): void {
		parent::set_up();

		$this->wpdb      = new OrderLinkerWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wc_get_order' )->alias(
			function ( $order_id ) {
				return $this->orders[ (int) $order_id ] ?? false;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function (): int {
				++$this->cleared_jobs;

				return 1;
			}
		);
	}

	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tear_down();
	}

	public function test_cancelling_an_old_order_leaves_a_cart_recovered_by_a_newer_order_alone(): void {
		$this->order( 100, 7 );
		$this->cart( 7, CartSession::STATUS_RECOVERED, 200 );

		$this->linker()->on_status_changed( 100, 'failed', 'cancelled' );

		$this->assertSame( array(), $this->wpdb->updates );
		$this->assertSame( array(), $this->orders[100]->notes );
	}

	public function test_cancelling_an_old_order_does_not_reopen_a_cart_pending_for_a_newer_order(): void {
		$this->order( 100, 7 );
		$this->cart( 7, CartSession::STATUS_PENDING_PAYMENT, 200 );

		$this->linker()->on_status_changed( 100, 'pending', 'cancelled' );

		$this->assertSame( array(), $this->wpdb->updates );
	}

	public function test_cancelling_the_cart_own_order_still_reopens_it(): void {
		$this->order( 100, 7 );
		$this->cart( 7, CartSession::STATUS_PENDING_PAYMENT, 100 );

		$this->linker()->on_status_changed( 100, 'pending', 'cancelled' );

		$this->assertSame( CartSession::STATUS_ACTIVE, $this->wpdb->updates[0]['data']['status'] );
		$this->assertSame( 0, $this->wpdb->updates[0]['data']['order_id'] );
	}

	public function test_refunding_the_cart_own_order_still_marks_it_lost(): void {
		$this->order( 100, 7 );
		$this->cart( 7, CartSession::STATUS_COMPLETED, 100 );

		$this->linker()->on_status_changed( 100, 'completed', 'refunded' );

		$this->assertSame( CartSession::STATUS_LOST, $this->wpdb->updates[0]['data']['status'] );
		$this->assertCount( 1, $this->orders[100]->notes );
	}

	public function test_a_late_payment_does_not_take_over_a_cart_pending_for_another_order(): void {
		$this->order( 100, 7 );
		$this->cart( 7, CartSession::STATUS_PENDING_PAYMENT, 200, '2026-08-01 10:00:00' );

		$this->linker()->on_status_changed( 100, 'pending', 'processing' );

		$this->assertSame( array(), $this->wpdb->updates );
		$this->assertSame( array(), $this->wpdb->queries );
		$this->assertSame( 0, $this->cleared_jobs );
	}

	public function test_payment_for_the_cart_own_order_completes_it(): void {
		$this->order( 100, 7 );
		$this->cart( 7, CartSession::STATUS_PENDING_PAYMENT, 100 );

		$this->linker()->on_status_changed( 100, 'pending', 'processing' );

		$this->assertSame( CartSession::STATUS_COMPLETED, $this->wpdb->updates[0]['data']['status'] );
		$this->assertSame( 100, $this->wpdb->updates[0]['data']['order_id'] );
	}

	public function test_payment_links_a_cart_no_order_holds(): void {
		$this->order( 100, 7 );
		$this->cart( 7, CartSession::STATUS_ACTIVE, 0 );

		$this->linker()->on_status_changed( 100, 'pending', 'processing' );

		$this->assertSame( CartSession::STATUS_COMPLETED, $this->wpdb->updates[0]['data']['status'] );
	}

	private function linker(): OrderLinker {
		$links    = new RecoveryLink();
		$events   = new EventDispatcher( $links );
		$settings = new Settings();
		$review   = new ReviewPrompt();
		$mailer   = new RecoveryMailer( $settings, $links, new TemplateStore( $settings ), $events, $review );

		return new OrderLinker( $events, new SessionManager( $events ), new Scheduler(), $mailer, $settings, $review );
	}

	private function order( int $order_id, int $cart_id ): void {
		$order                                      = new OrderLinkerOrder();
		$order->id                                  = $order_id;
		$order->meta[ OrderLinker::META_CART ]      = (string) $cart_id;
		$this->orders[ $order_id ]                  = $order;
	}

	private function cart( int $cart_id, string $status, int $order_id, string $abandoned_at = '' ): void {
		$this->wpdb->rows = array(
			array(
				'id'           => $cart_id,
				'status'       => $status,
				'order_id'     => $order_id,
				'abandoned_at' => $abandoned_at,
			),
		);
	}
}

// phpcs:disable -- lightweight test fixtures.

class OrderLinkerOrder extends \WC_Order {

	/** @var int */
	public $id = 0;

	/** @var array<string, string> */
	public $meta = array();

	/** @var array<int, string> */
	public $notes = array();

	public function get_id() {
		return $this->id;
	}

	public function get_meta( $key ) {
		return $this->meta[ $key ] ?? '';
	}

	public function add_order_note( $note ) {
		$this->notes[] = $note;

		return 1;
	}
}

class OrderLinkerWpdb {

	public $prefix = 'wp_';

	/** @var array<int, array<string, mixed>> */
	public $rows = array();

	/** @var array<int, array{data: array<string, mixed>, where: array<string, mixed>}> */
	public $updates = array();

	/** @var array<int, string> */
	public $queries = array();

	public function prepare( $query, $args = array() ) {
		return $query;
	}

	public function get_results( $query, $output ) {
		return $this->rows;
	}

	public function query( $query ) {
		$this->queries[] = $query;

		return 1;
	}

	public function update( $table, $data, $where ) {
		$this->updates[] = array(
			'data'  => $data,
			'where' => $where,
		);

		return 1;
	}
}
