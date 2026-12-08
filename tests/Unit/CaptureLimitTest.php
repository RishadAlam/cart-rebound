<?php

declare( strict_types=1 );

namespace CartRebound\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use CartRebound\Events\EventDispatcher;
use CartRebound\Recovery\RecoveryLink;
use CartRebound\Support\Settings;
use CartRebound\Tests\TestCase;
use CartRebound\Tracking\CartTracker;
use CartRebound\Tracking\SessionManager;

defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );

/**
 * @covers \CartRebound\Tracking\CartTracker
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CaptureLimitTest extends TestCase {

	/** @var CaptureLimitWpdb */
	private $wpdb;

	/** @var array<string, mixed> */
	private $transients = array();

	protected function set_up(): void {
		parent::set_up();

		$this->wpdb      = new CaptureLimitWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		$_COOKIE[ SessionManager::COOKIE ] = str_repeat( 'k', 64 );
		$_SERVER['REMOTE_ADDR']            = '203.0.113.5';
		$_SERVER['HTTP_USER_AGENT']        = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

		Functions\when( 'get_option' )->justReturn(
			array(
				'tracking_enabled' => true,
				'guest_tracking'   => true,
			)
		);
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => null ) );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( string $key ) {
				return $this->transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ): bool {
				$this->transients[ $key ] = $value;

				return true;
			}
		);
	}

	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'], $_COOKIE[ SessionManager::COOKIE ], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] );
		parent::tear_down();
	}

	public function test_an_email_is_attached_to_at_most_three_carts_a_day(): void {
		for ( $cart = 1; $cart <= 3; ++$cart ) {
			$this->capture_on_cart( $cart, array( 'email' => 'victim@example.com' ) );

			$this->assertSame( 'victim@example.com', $this->wpdb->updated['data']['email'] ?? null, "cart {$cart}" );
		}

		$this->capture_on_cart( 4, array( 'email' => 'victim@example.com' ) );

		$this->assertSame( array(), $this->wpdb->updated );
	}

	public function test_recapturing_on_the_same_cart_does_not_use_up_the_email_allowance(): void {
		for ( $attempt = 1; $attempt <= 5; ++$attempt ) {
			$this->capture_on_cart( 1, array( 'email' => 'shopper@example.com' ) );
		}

		$this->capture_on_cart( 2, array( 'email' => 'shopper@example.com' ) );

		$this->assertSame( 'shopper@example.com', $this->wpdb->updated['data']['email'] ?? null );
	}

	public function test_one_ip_address_can_only_attach_the_filtered_number_of_emails_per_hour(): void {
		Filters\expectApplied( 'cart_rebound_capture_rate_limit' )->andReturn( 2 );

		$this->capture_on_cart( 1, array( 'email' => 'a@example.com' ) );
		$this->capture_on_cart( 2, array( 'email' => 'b@example.com' ) );
		$this->capture_on_cart( 3, array( 'email' => 'c@example.com' ) );

		$this->assertSame( array(), $this->wpdb->updated );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$this->capture_on_cart( 4, array( 'email' => 'c@example.com' ) );

		$this->assertSame( 'c@example.com', $this->wpdb->updated['data']['email'] ?? null );
	}

	public function test_a_refused_email_still_lets_the_name_through(): void {
		Filters\expectApplied( 'cart_rebound_capture_rate_limit' )->andReturn( 0 );
		Filters\expectApplied( 'cart_rebound_capture_email_limit' )->andReturn( 1 );

		$this->capture_on_cart( 1, array( 'email' => 'victim@example.com' ) );
		$this->capture_on_cart(
			2,
			array(
				'email'      => 'victim@example.com',
				'first_name' => 'Ada',
			)
		);

		$this->assertSame( array( 'first_name' ), array_values( array_diff( array_keys( $this->wpdb->updated['data'] ), array( 'last_activity' ) ) ) );
	}

	public function test_a_limit_turned_off_keeps_no_bucket(): void {
		Filters\expectApplied( 'cart_rebound_capture_rate_limit' )->andReturn( 0 );
		Filters\expectApplied( 'cart_rebound_capture_email_limit' )->andReturn( 0 );

		$this->capture_on_cart( 1, array( 'email' => 'shopper@example.com' ) );

		$this->assertSame( 'shopper@example.com', $this->wpdb->updated['data']['email'] ?? null );
		$this->assertSame( array(), $this->transients );
	}

	public function test_signed_in_shoppers_skip_the_ip_limit(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Filters\expectApplied( 'cart_rebound_capture_rate_limit' )->never();

		for ( $cart = 1; $cart <= 3; ++$cart ) {
			$this->capture_on_cart( $cart, array( 'email' => "shopper{$cart}@example.com" ) );

			$this->assertSame( "shopper{$cart}@example.com", $this->wpdb->updated['data']['email'] ?? null, "cart {$cart}" );
		}

		$this->assertCount( 3, $this->transients );
	}

	public function test_rate_limit_buckets_store_no_raw_ip_or_email(): void {
		$this->capture_on_cart( 1, array( 'email' => 'shopper@example.com' ) );

		$stored = (string) json_encode( $this->transients );

		$this->assertCount( 2, $this->transients );
		$this->assertStringNotContainsString( '203.0.113.5', $stored );
		$this->assertStringNotContainsString( 'shopper@example.com', $stored );
	}

	/**
	 * @dataProvider names_with_links
	 */
	public function test_links_are_stripped_from_captured_names( string $raw, string $expected ): void {
		$this->capture_on_cart(
			1,
			array(
				'first_name' => $raw,
				'phone'      => '+1 555 0100',
			)
		);

		$data = $this->wpdb->updated['data'];

		if ( '' === $expected ) {
			$this->assertArrayNotHasKey( 'first_name', $data );
		} else {
			$this->assertSame( $expected, $data['first_name'] );
		}

		$this->assertSame( '+1 555 0100', $data['phone'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function names_with_links(): array {
		return array(
			'scheme url'    => array( 'Win https://spam.example/claim?x=1 now', 'Win now' ),
			'www host'      => array( 'Bob www.spam.example', 'Bob' ),
			'bare domain'   => array( 'cheap-pills.shop', '' ),
			'domain + path' => array( 'Go spam.example/offer', 'Go' ),
			'plain name'    => array( "Mary-Jane O'Neil", "Mary-Jane O'Neil" ),
			'initials'      => array( 'J.R. Smith', 'J.R. Smith' ),
			'dotted name'   => array( 'St.Clair', 'St.Clair' ),
			'dotted title'  => array( 'Mr.Bean', 'Mr.Bean' ),
			'mixed case'    => array( 'Visit Evil.com', 'Visit' ),
			'upper case'    => array( 'EVIL.CO.UK', '' ),
		);
	}

	/**
	 * Run a capture against a cart row with the given id.
	 *
	 * @param int                  $cart_id Cart row id.
	 * @param array<string, mixed> $fields  Identity fields.
	 * @return void
	 */
	private function capture_on_cart( int $cart_id, array $fields ): void {
		$this->wpdb->rows    = array(
			array(
				'id'          => $cart_id,
				'session_key' => str_repeat( 'k', 64 ),
				'status'      => 'active',
				'email'       => '',
			),
		);
		$this->wpdb->updated = array();

		$events  = new EventDispatcher( new RecoveryLink() );
		$tracker = new CartTracker( new SessionManager( $events ), new Settings(), $events );

		$tracker->capture_identity( $fields );
	}
}

// phpcs:disable -- lightweight custom-table test fixture.

class CaptureLimitWpdb {

	public $prefix = 'wp_';

	/** @var array<int, array<string, mixed>> */
	public $rows = array();

	/** @var array<string, mixed> */
	public $updated = array();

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
