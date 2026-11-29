<?php

declare( strict_types=1 );

namespace CartRebound\Tests\Unit;

use Brain\Monkey\Functions;
use CartRebound\Admin\ReviewPrompt;
use CartRebound\Events\EventDispatcher;
use CartRebound\Mail\RecoveryMailer;
use CartRebound\Mail\TemplateStore;
use CartRebound\Recovery\RecoveryLink;
use CartRebound\Support\Settings;
use CartRebound\Tests\TestCase;
use WP_Error;

/**
 * @covers \CartRebound\Mail\RecoveryMailer
 */
final class RecoveryMailerTest extends TestCase {

	/** @var RecoveryMailerWpdb */
	private $wpdb;

	protected function set_up(): void {
		parent::set_up();

		Functions\when( 'sanitize_hex_color' )->alias(
			static function ( $color ) {
				return preg_match( '/^#[0-9a-f]{6}$/i', (string) $color ) ? $color : null;
			}
		);

		$this->wpdb      = new RecoveryMailerWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
			}
		);
		Functions\when( 'sanitize_email' )->returnArg();

		Functions\when( 'number_format_i18n' )->alias(
			static function ( $number, $decimals = 0 ) {
				return number_format( (float) $number, (int) $decimals );
			}
		);
		Functions\when( 'mysql2date' )->justReturn( '1 January 2026' );
		Functions\when( 'wp_date' )->justReturn( '2026' );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'get_user_by' )->justReturn( false );
	}

	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tear_down();
	}

	public function test_send_now_explains_an_invalid_recipient(): void {
		$this->wpdb->results = array(
			array(
				'id'          => 7,
				'email'       => 'invalid-address',
				'items_count' => 1,
				'order_id'    => 0,
			),
		);

		$mailer = $this->mailer();

		$this->assertFalse( $mailer->send_now( 7 ) );
		$this->assertSame( 'This cart does not have a valid email address.', $mailer->get_last_error() );
	}

	public function test_send_now_explains_an_empty_cart(): void {
		$this->wpdb->results = array(
			array(
				'id'          => 7,
				'email'       => 'shopper@example.com',
				'items_count' => 0,
				'order_id'    => 0,
			),
		);

		$mailer = $this->mailer();

		$this->assertFalse( $mailer->send_now( 7 ) );
		$this->assertSame( 'This cart has no items to recover.', $mailer->get_last_error() );
	}

	public function test_send_now_explains_an_order_link(): void {
		$this->wpdb->results = array(
			array(
				'id'          => 7,
				'email'       => 'shopper@example.com',
				'items_count' => 1,
				'order_id'    => 99,
			),
		);

		$mailer = $this->mailer();

		$this->assertFalse( $mailer->send_now( 7 ) );
		$this->assertSame( 'This cart is already linked to an order.', $mailer->get_last_error() );
	}

	public function test_send_now_refuses_an_unsubscribed_address(): void {
		$this->wpdb->unsubscribed = true;
		$this->wpdb->results      = array(
			array(
				'id'          => 7,
				'email'       => 'shopper@example.com',
				'items_count' => 1,
				'order_id'    => 0,
			),
		);

		$mailer = $this->mailer();

		$this->assertFalse( $mailer->send_now( 7 ) );
		$this->assertSame( 'This address has unsubscribed from recovery emails.', $mailer->get_last_error() );
	}

	public function test_mail_error_preserves_the_transport_message(): void {
		$mailer = $this->mailer();

		$mailer->capture_mail_error( new WP_Error( 'wp_mail_failed', 'SMTP authentication failed.' ) );

		$this->assertSame(
			'WordPress could not send the email: SMTP authentication failed.',
			$mailer->get_last_error()
		);
	}

	public function test_send_now_distinguishes_a_mail_transport_failure(): void {
		$this->wpdb->results = array(
			array(
				'id'             => 7,
				'email'          => 'shopper@example.com',
				'first_name'     => 'Shopper',
				'items_count'    => 1,
				'order_id'       => 0,
				'cart_contents'  => '[]',
				'recovery_token' => 'token',
			),
		);

		Functions\when( 'get_option' )->justReturn( null );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'template-id' );
		Functions\when( 'wpautop' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wc_get_cart_url' )->justReturn( 'https://shop.test/cart' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://shop.test/cart?recover' );
		Functions\when( 'home_url' )->justReturn( 'https://shop.test/' );
		Functions\when( 'wp_mail' )->justReturn( false );

		$mailer = $this->mailer();

		$this->assertFalse( $mailer->send_now( 7 ) );
		$this->assertSame(
			'WordPress could not send the email. Check the site SMTP or mail transport configuration and try again.',
			$mailer->get_last_error()
		);
	}

	public function test_deliver_refuses_while_recovery_emails_are_off(): void {
		$this->stub_delivery( false );

		$mailer = $this->mailer();

		$this->assertFalse( $mailer->deliver( 7, array() ) );
		$this->assertSame( 'Recovery emails are turned off in Settings.', $mailer->get_last_error() );
	}

	public function test_deliver_refuses_a_cart_that_is_no_longer_abandoned(): void {
		$this->stub_delivery( true );
		$this->wpdb->results = array( $this->abandoned_row( array( 'status' => 'recovered' ) ) );

		$mailer = $this->mailer();

		$this->assertFalse( $mailer->deliver( 7, array() ) );
		$this->assertSame( 'This cart is no longer abandoned.', $mailer->get_last_error() );
	}

	public function test_deliver_refuses_an_unsubscribed_address(): void {
		$this->stub_delivery( true );
		$this->wpdb->unsubscribed = true;
		$this->wpdb->results      = array( $this->abandoned_row() );

		$mailer = $this->mailer();

		$this->assertFalse( $mailer->deliver( 7, array() ) );
		$this->assertSame( 'This address has unsubscribed from recovery emails.', $mailer->get_last_error() );
	}

	public function test_deliver_sends_again_after_the_first_email_and_passes_its_context(): void {
		$this->stub_delivery( true );
		$this->wpdb->results = array( $this->abandoned_row( array( 'email_sent' => 1 ) ) );

		Functions\expect( 'wp_mail' )->once()->andReturn( true );
		\Brain\Monkey\Actions\expectDone( 'cart_rebound_email_sent' )
			->once()
			->with( 7, \Mockery::type( 'array' ), \Mockery::type( 'array' ), array( 'step' => 2 ) );

		$this->assertTrue( $this->mailer()->deliver( 7, array(), array( 'step' => 2 ) ) );
	}

	private function stub_delivery( bool $emails_on ): void {
		$this->stub_rendering();

		Functions\when( 'get_option' )->alias(
			static function ( $name ) use ( $emails_on ) {
				return Settings::OPTION === $name ? array( 'recovery_email_enabled' => $emails_on ) : null;
			}
		);
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_generate_uuid4' )->justReturn( 'template-id' );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);
	}

	/**
	 * @param array<string, mixed> $overrides Columns to change.
	 * @return array<string, mixed>
	 */
	private function abandoned_row( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'             => 7,
				'email'          => 'shopper@example.com',
				'first_name'     => 'Shopper',
				'status'         => 'abandoned',
				'items_count'    => 1,
				'order_id'       => 0,
				'email_sent'     => 0,
				'cart_contents'  => '[]',
				'recovery_token' => 'token',
			),
			$overrides
		);
	}

	public function test_blank_first_name_leaves_no_dangling_comma(): void {
		$this->stub_rendering();

		$row      = array(
			'first_name'     => '',
			'recovery_token' => 'token',
			'cart_contents'  => '[]',
		);
		$template = array(
			'subject' => '{first_name}, your cart at {store_name} is saved',
			'body'    => '<p>Hi {first_name},</p>',
			'coupon'  => 'SAVE10',
		);

		$this->assertSame( 'Your cart at Test Store is saved', $this->call( 'subject', $template, $row ) );
		$this->assertStringContainsString( '<p>Hi,</p>', $this->call( 'build_body', $row, $template ) );
	}

	public function test_subject_keeps_its_own_casing_when_nothing_was_stripped(): void {
		$this->stub_rendering();

		$this->assertSame(
			'iPhone case still in your cart',
			$this->call( 'subject', array( 'subject' => 'iPhone case still in your cart' ), array( 'cart_contents' => '[]' ) )
		);
	}

	public function test_coupon_paragraph_is_dropped_without_a_coupon(): void {
		$this->stub_rendering();

		$row      = array(
			'first_name'     => 'Ben',
			'recovery_token' => 'token',
			'cart_contents'  => '[]',
		);
		$template = array( 'body' => "<p>Hi {first_name},</p>\n<p>Use the code <strong>{coupon_code}</strong> at checkout.</p>\n<p>Thanks</p>" );

		$without = $this->call( 'build_body', $row, $template + array( 'coupon' => '' ) );
		$with    = $this->call( 'build_body', $row, $template + array( 'coupon' => 'SAVE10' ) );

		$this->assertStringNotContainsString( 'Use the code', $without );
		$this->assertStringContainsString( '<p>Thanks</p>', $without );
		$this->assertStringContainsString( '<strong>SAVE10</strong>', $with );
	}

	public function test_standalone_product_table_is_not_wrapped_in_a_paragraph(): void {
		$this->stub_rendering();
		Functions\when( 'wpautop' )->alias(
			static function ( $text ) {
				return '<p>' . trim( (string) $text ) . '</p>';
			}
		);

		$body = $this->call( 'build_body', array( 'recovery_token' => 'token', 'cart_contents' => '[]' ), array( 'body' => '{products_table}' ) );

		$this->assertStringNotContainsString( '<p>', $body );
	}

	public function test_recovery_button_tag_places_the_button_inline(): void {
		$this->stub_rendering();

		$row      = array( 'recovery_token' => 'token', 'cart_contents' => '[]' );
		$template = array(
			'body'   => "<p>Top</p>\n{recovery_button}\n<p>Bottom</p>",
			'button' => array( 'text' => 'Finish checkout', 'background' => '#f97316' ),
		);

		$body = $this->call( 'build_body', $row, $template );

		$this->assertSame( 1, substr_count( $body, 'Finish checkout' ) );
		$this->assertLessThan( strpos( $body, 'Bottom' ), strpos( $body, 'Finish checkout' ) );
		$this->assertStringNotContainsString( '{recovery_button}', $body );
	}

	public function test_disabled_button_renders_nothing(): void {
		$this->stub_rendering();

		$body = $this->call(
			'build_body',
			array( 'recovery_token' => 'token', 'cart_contents' => '[]' ),
			array(
				'body'   => '<p>Hi</p>',
				'button' => array( 'enabled' => false ),
			)
		);

		$this->assertStringNotContainsString( 'Complete your order', $body );
	}

	private function stub_rendering(): void {
		Functions\when( 'get_option' )->justReturn( null );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wpautop' )->returnArg();
		Functions\when( 'wc_get_cart_url' )->justReturn( 'https://shop.test/cart' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://shop.test/cart?recover' );
		Functions\when( 'home_url' )->justReturn( 'https://shop.test/' );
	}

	/**
	 * @param mixed ...$args Method arguments.
	 * @return mixed
	 */
	private function call( string $method, ...$args ) {
		$reflection = new \ReflectionMethod( RecoveryMailer::class, $method );
		$reflection->setAccessible( true );

		return $reflection->invoke( $this->mailer(), ...$args );
	}

	private function mailer(): RecoveryMailer {
		$settings = new Settings();

		return new RecoveryMailer( $settings, new RecoveryLink(), new TemplateStore( $settings ), new EventDispatcher( new RecoveryLink() ), new ReviewPrompt() );
	}
}

// phpcs:disable -- Lightweight database fixture for model lookups.
class RecoveryMailerWpdb {

	/** @var string */
	public $prefix = 'wp_';

	/** @var array<int, array<string, mixed>> */
	public $results = array();

	/** @var bool */
	public $unsubscribed = false;

	public function prepare( $query, $args = array() ) {
		$flat = is_array( $args ) ? $args : array( $args );

		return (string) preg_replace_callback(
			'/%[isd]/',
			static function () use ( &$flat ) {
				return (string) array_shift( $flat );
			},
			(string) $query
		);
	}

	public function get_results( $query, $output ) {
		unset( $output );

		if ( is_string( $query ) && false !== strpos( $query, 'cart_rebound_unsubscribes' ) ) {
			return $this->unsubscribed
				? array( array( 'id' => 1, 'email' => 'shopper@example.com' ) )
				: array();
		}

		return $this->results;
	}
}
