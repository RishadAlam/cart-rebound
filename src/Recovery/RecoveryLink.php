<?php
/**
 * Recovery link builder.
 *
 * @package CartRebound
 */

declare( strict_types=1 );

namespace CartRebound\Recovery;

defined( 'ABSPATH' ) || exit;

use CartRebound\Models\CartSession;

/**
 * Builds tokenised cart-recovery URLs.
 *
 * The URL carries only the recovery token, never the session key.
 *
 * @since 0.1.0
 */
final class RecoveryLink {

	/**
	 * Query var that flags a recovery request.
	 *
	 * @var string
	 */
	public const QUERY_FLAG = 'cart_rebound_recover';

	/**
	 * Query var carrying the recovery token.
	 *
	 * @var string
	 */
	public const QUERY_TOKEN = 'cart_rebound_token';

	/**
	 * Query var that flags an unsubscribe request.
	 *
	 * @var string
	 */
	public const QUERY_UNSUBSCRIBE = 'cart_rebound_unsubscribe';

	/**
	 * Length of a generated recovery token, matching the `recovery_token` column.
	 *
	 * @since 1.2.1
	 * @var int
	 */
	public const TOKEN_LENGTH = 32;

	/**
	 * How long a replaced recovery token still leads unsubscribe links already sent to its cart.
	 *
	 * @since 1.2.1
	 * @var int
	 */
	public const RETIRED_TOKEN_TTL = 60 * DAY_IN_SECONDS;

	/**
	 * Transient prefix mapping a replaced recovery token's hash to its cart id.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	private const RETIRED_TOKEN_PREFIX = 'cart_rebound_retired_';

	/**
	 * Per-request memo of unsubscribe tokens keyed by the token they were derived from.
	 *
	 * @since 1.2.1
	 * @var array<string, string>
	 */
	private $unsubscribe_tokens = array();

	/**
	 * Generate a fresh, unguessable recovery token.
	 *
	 * @since 1.2.1
	 *
	 * @return string
	 */
	public static function generate_token(): string {
		return wp_generate_password( self::TOKEN_LENGTH, false );
	}

	/**
	 * Remember which cart a replaced recovery token belonged to.
	 *
	 * Emails sent before unsubscribe tokens existed carry the recovery token in their unsubscribe
	 * link, so that link must still find the cart after a restore replaces the token.
	 *
	 * @since 1.2.1
	 *
	 * @param string $token   The replaced recovery token.
	 * @param int    $cart_id Cart row id.
	 * @return void
	 */
	public static function retire_token( string $token, int $cart_id ): void {
		if ( '' === $token || $cart_id <= 0 ) {
			return;
		}

		set_transient( self::retired_token_key( $token ), $cart_id, self::RETIRED_TOKEN_TTL );
	}

	/**
	 * The cart a replaced recovery token belonged to.
	 *
	 * @since 1.2.1
	 *
	 * @param string $token Candidate replaced recovery token.
	 * @return int The cart id, or zero when the token was never replaced or has expired.
	 */
	public static function retired_cart_id( string $token ): int {
		if ( '' === $token ) {
			return 0;
		}

		$cart_id = get_transient( self::retired_token_key( $token ) );

		return is_numeric( $cart_id ) ? max( 0, (int) $cart_id ) : 0;
	}

	/**
	 * Transient name for a replaced token, hashed so the token itself is not stored.
	 *
	 * @since 1.2.1
	 *
	 * @param string $token Recovery token.
	 * @return string
	 */
	private static function retired_token_key( string $token ): string {
		return self::RETIRED_TOKEN_PREFIX . substr( hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Build the recovery URL for a token.
	 *
	 * @since 0.1.0
	 *
	 * @param string $token The row's recovery token.
	 * @return string
	 */
	public function url( string $token ): string {
		$base = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' );

		return add_query_arg(
			array(
				self::QUERY_FLAG  => '1',
				self::QUERY_TOKEN => rawurlencode( $token ),
			),
			$base
		);
	}

	/**
	 * Build the one-click unsubscribe URL for a token.
	 *
	 * A recovery token is swapped for the cart's unsubscribe token, which survives the recovery
	 * token being rotated when the cart is restored.
	 *
	 * @since 0.1.0
	 *
	 * @param string $token The row's recovery token, or an unsubscribe token.
	 * @return string
	 */
	public function unsubscribe_url( string $token ): string {
		return add_query_arg(
			array(
				self::QUERY_UNSUBSCRIBE => '1',
				self::QUERY_TOKEN       => rawurlencode( $this->unsubscribe_token_for( $token ) ),
			),
			home_url( '/' )
		);
	}

	/**
	 * The stable unsubscribe token for a cart row: its id plus a site-keyed HMAC of that id.
	 *
	 * @since 1.2.1
	 *
	 * @param int $cart_id Cart row id.
	 * @return string
	 */
	public function unsubscribe_token( int $cart_id ): string {
		$signature = hash_hmac( 'sha256', 'cart_rebound_unsubscribe|' . $cart_id, wp_salt( 'auth' ) );

		return $cart_id . '-' . substr( $signature, 0, self::TOKEN_LENGTH );
	}

	/**
	 * Resolve the cart row id an unsubscribe token was issued for.
	 *
	 * @since 1.2.1
	 *
	 * @param string $token Candidate unsubscribe token.
	 * @return int The cart id, or zero when the token is not a valid unsubscribe token.
	 */
	public function unsubscribe_cart_id( string $token ): int {
		if ( 1 !== preg_match( '/\A([1-9][0-9]{0,19})-[a-f0-9]{32}\z/', $token, $matches ) ) {
			return 0;
		}

		$cart_id = (int) $matches[1];

		return hash_equals( $this->unsubscribe_token( $cart_id ), $token ) ? $cart_id : 0;
	}

	/**
	 * Swap a recovery token for its cart's unsubscribe token.
	 *
	 * Falls back to the given token when no cart holds it, so preview emails keep a link.
	 *
	 * @since 1.2.1
	 *
	 * @param string $token Recovery or unsubscribe token.
	 * @return string
	 */
	private function unsubscribe_token_for( string $token ): string {
		if ( '' === $token || $this->unsubscribe_cart_id( $token ) > 0 ) {
			return $token;
		}

		if ( ! isset( $this->unsubscribe_tokens[ $token ] ) ) {
			$row     = CartSession::query()->where( 'recovery_token', '=', $token )->first();
			$cart_id = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;

			$this->unsubscribe_tokens[ $token ] = $cart_id > 0 ? $this->unsubscribe_token( $cart_id ) : $token;
		}

		return $this->unsubscribe_tokens[ $token ];
	}
}
