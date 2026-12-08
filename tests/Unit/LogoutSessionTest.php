<?php

declare( strict_types=1 );

namespace CartRebound\Tests\Unit;

use Brain\Monkey\Functions;
use CartRebound\Core\Application;
use CartRebound\Events\EventDispatcher;
use CartRebound\Providers\CartReboundServiceProvider;
use CartRebound\Recovery\RecoveryLink;
use CartRebound\Tests\TestCase;
use CartRebound\Tracking\SessionManager;

/**
 * @covers \CartRebound\Tracking\SessionManager
 * @covers \CartRebound\Providers\CartReboundServiceProvider
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class LogoutSessionTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();

		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'is_ssl' )->justReturn( false );
	}

	protected function tear_down(): void {
		unset( $_COOKIE[ SessionManager::COOKIE ] );
		parent::tear_down();
	}

	public function test_logout_forgets_the_previous_visitor_key(): void {
		$previous                          = str_repeat( 'p', 64 );
		$_COOKIE[ SessionManager::COOKIE ] = $previous;

		$session = new LogoutSessionStore( array( 'cart_rebound_browser_id' => $previous ) );
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => $session ) );
		Functions\when( 'wp_generate_password' )->justReturn( str_repeat( 'n', 64 ) );

		$sessions = new SessionManager( new EventDispatcher( new RecoveryLink() ) );
		$sessions->forget_on_logout();

		$this->assertArrayNotHasKey( SessionManager::COOKIE, $_COOKIE );
		$this->assertNull( $session->get( 'cart_rebound_browser_id' ) );
		$this->assertSame( str_repeat( 'n', 64 ), $sessions->resolve_session_key() );
	}

	public function test_logout_without_a_woocommerce_session_still_drops_the_cookie(): void {
		$_COOKIE[ SessionManager::COOKIE ] = str_repeat( 'p', 64 );
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => null ) );

		( new SessionManager( new EventDispatcher( new RecoveryLink() ) ) )->forget_on_logout();

		$this->assertArrayNotHasKey( SessionManager::COOKIE, $_COOKIE );
	}

	public function test_provider_clears_the_cookie_on_wp_logout(): void {
		$provider = new CartReboundServiceProvider( Application::get_instance( dirname( __DIR__, 3 ) . '/free' ) );
		$provider->boot();

		$this->assertNotFalse( has_action( 'wp_logout', array( $provider, 'forget_cart_on_logout' ) ) );
	}
}

// phpcs:disable -- lightweight test fixture.

class LogoutSessionStore {

	/** @var array<string, mixed> */
	private $data;

	/**
	 * @param array<string, mixed> $data Initial session data.
	 */
	public function __construct( array $data ) {
		$this->data = $data;
	}

	public function get( $key ) {
		return $this->data[ $key ] ?? null;
	}

	public function set( $key, $value ): void {
		$this->data[ $key ] = $value;
	}
}
