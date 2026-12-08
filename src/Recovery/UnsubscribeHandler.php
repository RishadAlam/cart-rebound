<?php
/**
 * Unsubscribe link handler.
 *
 * @package CartRebound
 */

declare( strict_types=1 );

namespace CartRebound\Recovery;

defined( 'ABSPATH' ) || exit;

use CartRebound\Events\EventDispatcher;
use CartRebound\Models\CartSession;
use CartRebound\Models\Unsubscribe;
use CartRebound\Support\Branding;

/**
 * Intercepts a tokenised unsubscribe link and suppresses the address.
 *
 * @since 0.1.0
 */
final class UnsubscribeHandler {

	/**
	 * Recovery link builder (resolves unsubscribe tokens and builds the confirmation form action).
	 *
	 * @since 0.1.0
	 * @var RecoveryLink
	 */
	private $links;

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
	 * @since 0.1.0
	 *
	 * @param RecoveryLink    $links  Recovery link builder.
	 * @param EventDispatcher $events Event dispatcher.
	 */
	public function __construct( RecoveryLink $links, EventDispatcher $events ) {
		$this->links  = $links;
		$this->events = $events;
	}

	/**
	 * Handle a possible unsubscribe request on template_redirect.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( '1' !== $this->input( RecoveryLink::QUERY_UNSUBSCRIBE ) ) {
			return;
		}

		$token = $this->input( RecoveryLink::QUERY_TOKEN );

		if ( '' === $token ) {
			return;
		}

		$row   = $this->cart_for( $token );
		$email = is_array( $row ) ? (string) ( $row['email'] ?? '' ) : '';

		if ( is_array( $row ) ) {
			$token = $this->links->unsubscribe_token( (int) ( $row['id'] ?? 0 ) );
		}

		if ( ! $this->is_post() ) {
			// A GET may be a mail-client or scanner prefetch: never unsubscribe on it, only offer a confirmation.
			$this->render( '' !== $email ? 'confirm' : 'invalid', $token );
		}

		$result = '' !== $email ? Unsubscribe::suppress( $email ) : '';

		if ( Unsubscribe::ADDED === $result && is_array( $row ) ) {
			$this->events->unsubscribed( $row );
		}

		if ( '' !== $result ) {
			$this->render( 'done', $token );
		}

		$this->render( 'invalid', $token );
	}

	/**
	 * Find the cart row an unsubscribe link points at.
	 *
	 * Accepts the cart's stable unsubscribe token and, for emails sent before it existed, the
	 * cart's current recovery token or one a restore has since replaced.
	 *
	 * @since 1.2.1
	 *
	 * @param string $token Token from the link.
	 * @return array<string, mixed>|null
	 */
	private function cart_for( string $token ): ?array {
		$cart_id = $this->links->unsubscribe_cart_id( $token );

		if ( $cart_id > 0 ) {
			$row = CartSession::find( $cart_id );

			return is_array( $row ) ? $row : null;
		}

		$row = CartSession::query()->where( 'recovery_token', '=', $token )->first();

		if ( ! is_array( $row ) ) {
			$retired = RecoveryLink::retired_cart_id( $token );
			$row     = $retired > 0 ? CartSession::find( $retired ) : null;
		}

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Render the standalone, theme-independent unsubscribe page and stop.
	 *
	 * Bypasses wp_die(), whose wp_kses would strip the styled layout; the view escapes every
	 * dynamic value.
	 *
	 * @since 0.1.0
	 *
	 * @param string $state One of 'confirm', 'done', 'invalid'.
	 * @param string $token Unsubscribe or recovery token from the link.
	 * @return void
	 */
	private function render( string $state, string $token ): void {
		$view = defined( 'CART_REBOUND_PATH' )
			? CART_REBOUND_PATH . 'resources/views/unsubscribe.php'
			: '';

		if ( '' === $view || ! is_readable( $view ) ) {
			wp_die(
				esc_html__( 'Unsubscribe', 'cart-rebound' ),
				esc_html__( 'Unsubscribe', 'cart-rebound' ),
				array( 'response' => 200 )
			);
		}

		if ( ! headers_sent() ) {
			nocache_headers();
			status_header( 200 );
			header( 'Content-Type: text/html; charset=utf-8' );
		}

		// Variables consumed by the view.
		$form_action = $this->links->unsubscribe_url( $token );
		$field_flag  = RecoveryLink::QUERY_UNSUBSCRIBE;
		$field_token = RecoveryLink::QUERY_TOKEN;
		$home_url    = home_url( '/' );
		$store_name  = Branding::store_name();
		$store_email = (string) get_option( 'admin_email' );
		$logo        = Branding::logo();
		$colors      = Branding::colors();

		require $view;
		exit;
	}

	/**
	 * Whether the current request is a POST (the confirmation submit).
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private function is_post(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
			: 'GET';

		return 'POST' === $method;
	}

	/**
	 * Read a sanitised value from the POST body, falling back to the query.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private function input( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- authenticated by the unguessable link token, not a nonce (the shopper is logged out); only an explicit POST suppresses, so a scanner GET cannot act.
		if ( isset( $_POST[ $key ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see the authentication rationale above.
			return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see the authentication rationale above.
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}
}
