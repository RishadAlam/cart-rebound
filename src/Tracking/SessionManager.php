<?php
/**
 * Stable per-visitor session key resolution.
 *
 * @package CartRebound
 */

declare( strict_types=1 );

namespace CartRebound\Tracking;

defined( 'ABSPATH' ) || exit;

use CartRebound\Events\EventDispatcher;
use CartRebound\Models\CartSession;

/**
 * Resolves a stable, unguessable key that identifies a visitor's cart.
 *
 * The key is never derived from a predictable WordPress user or WooCommerce customer id.
 *
 * @since 0.1.0
 */
final class SessionManager {

	/**
	 * First-party cookie name holding the stable key.
	 *
	 * @var string
	 */
	public const COOKIE = 'cart_rebound_ref';

	/**
	 * WooCommerce session slot used when the browser rejects our cookie.
	 *
	 * @var string
	 */
	private const WC_SESSION_KEY = 'cart_rebound_browser_id';

	/**
	 * Length of a generated alphanumeric browser identifier.
	 *
	 * @var int
	 */
	private const KEY_LENGTH = 64;

	/**
	 * Event dispatcher.
	 *
	 * @since 1.1.2
	 * @var EventDispatcher
	 */
	private $events;

	/**
	 * Constructor.
	 *
	 * @since 1.1.2
	 *
	 * @param EventDispatcher $events Event dispatcher.
	 */
	public function __construct( EventDispatcher $events ) {
		$this->events = $events;
	}

	/**
	 * Resolve the stable session key for the current visitor.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty string when no WooCommerce session exists yet.
	 */
	public function resolve_session_key(): string {
		$cookie = $this->read_cookie();

		if ( '' !== $cookie ) {
			return $cookie;
		}

		$key = $this->woocommerce_session_key();

		if ( '' === $key ) {
			return '';
		}

		$this->persist_cookie( $key );

		return $key;
	}

	/**
	 * Merge a guest's tracked cart into the user identity on login.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id The user that just logged in.
	 * @return void
	 */
	public function merge_guest_into_user( int $user_id ): void {
		$key = $this->read_cookie();

		if ( '' === $key || $user_id <= 0 ) {
			return;
		}

		$row = CartSession::query()->where( 'session_key', '=', $key )->first();

		if ( ! is_array( $row ) || 0 !== (int) ( $row['user_id'] ?? 0 ) ) {
			return;
		}

		$update = array(
			'user_id'       => $user_id,
			'last_activity' => gmdate( 'Y-m-d H:i:s' ),
		);

		$user = get_userdata( $user_id );

		if ( false !== $user && '' === (string) ( $row['email'] ?? '' ) ) {
			$update['email']      = $user->user_email;
			$update['first_name'] = (string) get_user_meta( $user_id, 'first_name', true );
			$update['last_name']  = (string) get_user_meta( $user_id, 'last_name', true );
		}

		CartSession::update( (int) ( $row['id'] ?? 0 ), $update );

		if ( isset( $update['email'] ) ) {
			$this->events->captured( array_merge( $row, $update ) );
		}
	}

	/**
	 * Forget the current visitor's tracking session after their cart converts.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function clear(): void {
		// In wp-admin or cron the cookie and WooCommerce session belong to someone else;
		// CartTracker archives the converted key on the next cart regardless.
		if ( is_admin() || wp_doing_cron() ) {
			return;
		}

		// Once output has started the cookie can no longer be expired; bail before
		// touching the WooCommerce session too, so the two never diverge.
		if ( headers_sent() ) {
			return;
		}

		if ( function_exists( 'WC' ) ) {
			$wc = WC();

			if ( is_object( $wc ) && null !== $wc->session ) {
				$wc->session->set( self::WC_SESSION_KEY, null );
			}
		}

		unset( $_COOKIE[ self::COOKIE ] );

		setcookie( self::COOKIE, '', $this->cookie_options( time() - DAY_IN_SECONDS ) );
	}

	/**
	 * Forget the visitor's tracking session when they log out.
	 *
	 * The cookie outlives the login, so without this the next person on a shared browser would
	 * keep writing to the previous user's cart row.
	 *
	 * @since 1.2.1
	 *
	 * @return void
	 */
	public function forget_on_logout(): void {
		unset( $_COOKIE[ self::COOKIE ] );

		$wc = $this->woocommerce();

		if ( null !== $wc ) {
			$wc->session->set( self::WC_SESSION_KEY, null );
		}

		if ( ! headers_sent() ) {
			setcookie( self::COOKIE, '', $this->cookie_options( time() - DAY_IN_SECONDS ) );
		}
	}

	/**
	 * Resolve or create the plugin-specific key stored in WooCommerce's session.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private function woocommerce_session_key(): string {
		$wc = $this->woocommerce();

		if ( null === $wc ) {
			return '';
		}

		$key = $this->stored_key( $wc );

		if ( '' !== $key ) {
			return $key;
		}

		$key = wp_generate_password( self::KEY_LENGTH, false, false );
		$wc->session->set( self::WC_SESSION_KEY, $key );

		return $key;
	}

	/**
	 * Get the visitor's existing session key without creating or storing one.
	 *
	 * @since 1.1.2
	 *
	 * @return string Empty string when the visitor has no key yet.
	 */
	public function existing_session_key(): string {
		$cookie = $this->read_cookie();

		if ( '' !== $cookie ) {
			return $cookie;
		}

		$wc = $this->woocommerce();

		return null === $wc ? '' : $this->stored_key( $wc );
	}

	/**
	 * Get WooCommerce when its session is available.
	 *
	 * @since 1.1.2
	 *
	 * @return \WooCommerce|null
	 */
	private function woocommerce() {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$wc = WC();

		return is_object( $wc ) && null !== $wc->session ? $wc : null;
	}

	/**
	 * Read and validate the key stored in the WooCommerce session.
	 *
	 * @since 1.1.2
	 *
	 * @param \WooCommerce $wc WooCommerce with an active session.
	 * @return string Empty string when no valid key is stored.
	 */
	private function stored_key( $wc ): string {
		$stored = $wc->session->get( self::WC_SESSION_KEY );

		return is_string( $stored ) ? $this->validated_key( $stored ) : '';
	}

	/**
	 * Read the first-party cookie value (sanitised).
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private function read_cookie(): string {
		if ( ! isset( $_COOKIE[ self::COOKIE ] ) || ! is_string( $_COOKIE[ self::COOKIE ] ) ) {
			return '';
		}

		return $this->validated_key( sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
	}

	/**
	 * Accept only keys generated by this class's alphanumeric format.
	 *
	 * A forged short value such as a numeric WordPress user id must never become
	 * a database session key.
	 *
	 * @since 0.1.0
	 *
	 * @param string $value Candidate key.
	 * @return string Valid key, or an empty string.
	 */
	private function validated_key( string $value ): string {
		return 1 === preg_match( '/\A[A-Za-z0-9]{64}\z/', $value ) ? $value : '';
	}

	/**
	 * Persist the stable key into a ~30-day first-party cookie.
	 *
	 * @since 0.1.0
	 *
	 * @param string $value The stable key to store.
	 * @return void
	 */
	private function persist_cookie( string $value ): void {
		if ( headers_sent() ) {
			return;
		}

		setcookie( self::COOKIE, $value, $this->cookie_options( time() + ( 30 * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Build the cookie option array shared by the set and clear paths.
	 *
	 * The expiring cookie must match the original's path/secure/samesite scope or the browser
	 * keeps the old cookie.
	 *
	 * @since 0.1.0
	 *
	 * @param int $expires Unix expiry timestamp.
	 * @return array<string, mixed>
	 */
	private function cookie_options( int $expires ): array {
		return array(
			'expires'  => $expires,
			'path'     => defined( 'COOKIEPATH' ) && '' !== COOKIEPATH ? COOKIEPATH : '/',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);
	}
}
