<?php
/**
 * Cart snapshot + upsert data layer.
 *
 * @package CartRebound
 */

declare( strict_types=1 );

namespace CartRebound\Tracking;

defined( 'ABSPATH' ) || exit;

use CartRebound\Events\EventDispatcher;
use CartRebound\Models\CartSession;
use CartRebound\Recovery\RecoveryLink;
use CartRebound\Support\Settings;
use WC_Product;

/**
 * Captures the live WooCommerce cart into a tracked row and back-fills identity.
 *
 * @since 0.1.0
 */
final class CartTracker {

	/**
	 * Transient prefix for the per-IP capture counter.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	private const IP_BUCKET = 'cart_rebound_capture_ip_';

	/**
	 * Transient prefix for the per-email list of carts the address was attached to.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	private const EMAIL_BUCKET = 'cart_rebound_capture_email_';

	/**
	 * New email addresses one IP may attach to carts per hour, before filtering.
	 *
	 * @since 1.2.1
	 * @var int
	 */
	private const DEFAULT_IP_LIMIT = 20;

	/**
	 * Carts one email address may be attached to per day, before filtering.
	 *
	 * @since 1.2.1
	 * @var int
	 */
	private const DEFAULT_EMAIL_LIMIT = 3;

	/**
	 * User agents of crawlers, uptime checkers and HTTP libraries.
	 *
	 * `cubot` is a phone brand, so `bot` must not follow `cu`.
	 *
	 * @since 1.2.1
	 * @var string
	 */
	private const CRAWLER_PATTERN = '~(?<!cu)bot|crawl|spider|slurp|facebookexternalhit|mediapartners|bingpreview|headlesschrome|lighthouse|phantomjs|python-requests|python-urllib|curl/|wget|go-http-client|java/|okhttp|libwww|httpclient|scrapy|feedfetcher|ia_archiver~i';

	/**
	 * Session key resolver.
	 *
	 * @since 0.1.0
	 * @var SessionManager
	 */
	private $sessions;

	/**
	 * Settings store.
	 *
	 * @since 0.1.0
	 * @var Settings
	 */
	private $settings;

	/**
	 * Event dispatcher.
	 *
	 * @since 1.1.2
	 * @var EventDispatcher
	 */
	private $events;

	/**
	 * Whether cart writes are currently ignored.
	 *
	 * @since 1.1.2
	 * @var bool
	 */
	private $paused = false;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param SessionManager  $sessions Session key resolver.
	 * @param Settings        $settings Settings store.
	 * @param EventDispatcher $events   Event dispatcher.
	 */
	public function __construct( SessionManager $sessions, Settings $settings, EventDispatcher $events ) {
		$this->sessions = $sessions;
		$this->settings = $settings;
		$this->events   = $events;
	}

	/**
	 * Capture/refresh the current cart snapshot.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function track(): void {
		if ( $this->paused || ! $this->tracking_allowed() ) {
			return;
		}

		$key = $this->sessions->resolve_session_key();

		if ( '' === $key ) {
			return;
		}

		$this->upsert( $key, $this->snapshot() );
	}

	/**
	 * Whether the "Track carts" switch is on.
	 *
	 * @since 1.1.2
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) $this->settings->get( 'tracking_enabled' );
	}

	/**
	 * Run a callback with cart tracking paused.
	 *
	 * @since 1.1.2
	 *
	 * @param callable $callback Work to run untracked.
	 * @return mixed The callback's return value.
	 */
	public function without_tracking( callable $callback ) {
		$this->paused = true;

		try {
			return $callback();
		} finally {
			$this->paused = false;
		}
	}

	/**
	 * Back-fill identity fields (email/name/phone) onto the current cart row.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $fields Raw identity fields.
	 * @return void
	 */
	public function capture_identity( array $fields ): void {
		if ( ! $this->tracking_allowed() ) {
			return;
		}

		$key = $this->sessions->resolve_session_key();

		if ( '' === $key ) {
			return;
		}

		$data = $this->sanitise_identity( $fields );

		if ( array() === $data ) {
			return;
		}

		$existing = CartSession::query()->where( 'session_key', '=', $key )->first();

		if ( ! is_array( $existing ) || $this->is_terminal( (string) ( $existing['status'] ?? '' ) ) ) {
			return;
		}

		$cart_id        = (int) ( $existing['id'] ?? 0 );
		$captured_email = (string) ( $data['email'] ?? '' );
		$stored_email   = (string) ( $existing['email'] ?? '' );
		$email_changed  = '' !== $captured_email && $captured_email !== $stored_email;

		// Unknown visitors can post any address, so cap how often one is attached; the caller still reports success.
		if ( $email_changed && ! $this->admit_email( $cart_id, $captured_email ) ) {
			unset( $data['email'] );
			$email_changed = false;
		}

		if ( array() === $data ) {
			return;
		}

		$data['last_activity'] = gmdate( 'Y-m-d H:i:s' );

		CartSession::update( $cart_id, $data );

		if ( $email_changed ) {
			$this->events->captured( array_merge( $existing, $data ) );
		}
	}

	/**
	 * Insert or update the cart row for a session key.
	 *
	 * @since 0.1.0
	 *
	 * @param string               $key  Stable session key.
	 * @param array<string, mixed> $data Snapshot columns.
	 * @return int The affected row id (0 on failure).
	 */
	public function upsert( string $key, array $data ): int {
		$existing = CartSession::query()->where( 'session_key', '=', $key )->first();
		$now      = gmdate( 'Y-m-d H:i:s' );
		$is_empty = (int) ( $data['items_count'] ?? 0 ) < 1;

		if ( is_array( $existing ) ) {
			$id     = (int) ( $existing['id'] ?? 0 );
			$status = (string) ( $existing['status'] ?? '' );

			if ( ! $this->is_terminal( $status ) ) {
				// WooCommerce empties the cart when an order is placed; while that order awaits
				// payment, keep the last snapshot so the unpaid order can still drive recovery.
				if ( $is_empty && $this->order_in_progress() ) {
					return $id;
				}

				$update = array_merge( $data, array( 'last_activity' => $now ) );

				if ( CartSession::STATUS_ABANDONED === $status ) {
					// `abandoned_at` deliberately stays: OrderLinker reads it to attribute a later paid
					// order as recovered, and the revenue and product reports bucket on it.
					$update['status']               = CartSession::STATUS_ACTIVE;
					$update['abandonment_notified'] = 0;
				}

				if ( CartSession::update( $id, $update ) ) {
					$this->events->status_changed( array_merge( $existing, $update ), $status );
				}

				return $id;
			}

			// Free the UNIQUE session_key slot while staying within varchar(64).
			CartSession::update( $id, array( 'session_key' => hash( 'sha256', $key . '|archived|' . $id ) ) );
		}

		// WooCommerce fires `woocommerce_cart_updated` with an empty cart on ordinary
		// page loads, so never open a new row for one.
		if ( $is_empty ) {
			return 0;
		}

		$insert = array_merge(
			$data,
			$this->logged_in_identity(),
			array(
				'session_key'    => $key,
				'user_id'        => get_current_user_id(),
				'status'         => CartSession::STATUS_ACTIVE,
				'recovery_token' => RecoveryLink::generate_token(),
				'created_at'     => $now,
				'last_activity'  => $now,
			)
		);

		$id = CartSession::create( $insert );

		if ( ! is_int( $id ) ) {
			return 0;
		}

		$created = array_merge( $insert, array( 'id' => $id ) );

		$this->events->created( $created );
		$this->events->captured( $created );

		return $id;
	}

	/**
	 * Build a snapshot of the live WooCommerce cart.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	private function snapshot(): array {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;

		if ( null === $cart ) {
			return array(
				'cart_contents' => '[]',
				'cart_total'    => 0,
				'currency'      => '',
				'items_count'   => 0,
				'coupons'       => '[]',
				'checkout_url'  => '',
			);
		}

		$lines = array();

		foreach ( $cart->get_cart() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$product = ( isset( $item['data'] ) && $item['data'] instanceof WC_Product ) ? $item['data'] : null;

			$lines[] = array(
				'product_id'   => (int) ( $item['product_id'] ?? 0 ),
				'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
				'variation'    => ( isset( $item['variation'] ) && is_array( $item['variation'] ) ) ? $item['variation'] : array(),
				'quantity'     => (int) ( $item['quantity'] ?? 0 ),
				'name'         => $product instanceof \WC_Product ? $product->get_name() : '',
				'price'        => $product instanceof \WC_Product ? (float) $product->get_price() : 0.0,
				'line_total'   => (float) ( $item['line_total'] ?? 0 ),
			);
		}

		return array(
			'cart_contents' => $this->encode( $lines ),
			'cart_total'    => (float) $cart->get_total( 'edit' ),
			'currency'      => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'items_count'   => (int) $cart->get_cart_contents_count(),
			'coupons'       => $this->encode( array_values( $cart->get_applied_coupons() ) ),
			'checkout_url'  => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '',
		);
	}

	/**
	 * Identity fields for the current logged-in user (empty for guests).
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	private function logged_in_identity(): array {
		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return array();
		}

		$user = get_userdata( $user_id );

		if ( false === $user ) {
			return array();
		}

		return array(
			'email'      => $user->user_email,
			'first_name' => (string) get_user_meta( $user_id, 'first_name', true ),
			'last_name'  => (string) get_user_meta( $user_id, 'last_name', true ),
		);
	}

	/**
	 * Sanitise inbound identity fields, keeping only valid ones.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $fields Raw fields.
	 * @return array<string, string>
	 */
	private function sanitise_identity( array $fields ): array {
		$out = array();

		if ( isset( $fields['email'] ) ) {
			$email = sanitize_email( (string) $fields['email'] );

			if ( is_email( $email ) ) {
				$out['email'] = $email;
			}
		}

		foreach ( array( 'first_name', 'last_name', 'phone' ) as $field ) {
			if ( ! isset( $fields[ $field ] ) || '' === (string) $fields[ $field ] ) {
				continue;
			}

			$value = sanitize_text_field( (string) $fields[ $field ] );

			if ( 'phone' !== $field ) {
				$value = $this->strip_links( $value );
			}

			if ( '' !== $value ) {
				$out[ $field ] = $value;
			}
		}

		return $out;
	}

	/**
	 * Remove anything that looks like a link from a name, which emails print as text.
	 *
	 * @since 1.2.1
	 *
	 * @param string $value Sanitised name.
	 * @return string
	 */
	private function strip_links( string $value ): string {
		$stripped = preg_replace(
			array(
				'~[a-z][a-z0-9+.\-]*://\S*~i',
				'~\bwww\.\S*~i',
				'~\b(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)+[a-z]{2,}[/:?#]\S*~i',
				// A bare domain counts only with a lowercase TLD, so names such as "St.Clair" or "Mr.Bean" survive.
				'~\b(?i:(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)+)[a-z]{2,}\b~',
				'~\b(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)+(?:com|net|org|info|biz|io|co|xyz|top|site|online|shop|store|app|club|link|click|live|ru|cn)(?:\.[a-z]{2})?\b~i',
			),
			' ',
			$value
		);

		return trim( (string) preg_replace( '~\s+~', ' ', (string) $stripped ) );
	}

	/**
	 * Whether a newly captured email may be attached to a cart, counting it when it may.
	 *
	 * @since 1.2.1
	 *
	 * @param int    $cart_id Cart row id.
	 * @param string $email   Validated email address.
	 * @return bool
	 */
	private function admit_email( int $cart_id, string $email ): bool {
		// Signed-in shoppers skip the IP cap: behind a proxy that hides visitor IPs it would otherwise stop capture store-wide.
		$ip_limit    = get_current_user_id() > 0 ? 0 : $this->capture_rate_limit( self::DEFAULT_IP_LIMIT );
		$email_limit = $this->capture_email_limit( self::DEFAULT_EMAIL_LIMIT, $email );
		$member      = (string) $cart_id;
		$email_key   = self::EMAIL_BUCKET . $this->bucket_hash( 'email|' . strtolower( $email ) );
		$carts       = $email_limit > 0 ? $this->bucket( $email_key ) : null;
		$new_cart    = null !== $carts && ! in_array( $member, $carts['members'], true );

		if ( null !== $carts && $new_cart && count( $carts['members'] ) >= $email_limit ) {
			return false;
		}

		if ( $ip_limit > 0 ) {
			$ip_key = self::IP_BUCKET . $this->bucket_hash( 'ip|' . $this->client_ip() );
			$ip     = $this->bucket( $ip_key );

			if ( count( $ip['members'] ) >= $ip_limit ) {
				return false;
			}

			$ip['members'][] = $member . '|' . $this->bucket_hash( $email );
			$this->save_bucket( $ip_key, $ip, HOUR_IN_SECONDS );
		}

		if ( null !== $carts && $new_cart ) {
			$carts['members'][] = $member;
			$this->save_bucket( $email_key, $carts, DAY_IN_SECONDS );
		}

		return true;
	}

	/**
	 * Read a rate-limit bucket.
	 *
	 * @since 1.2.1
	 *
	 * @param string $key Transient name.
	 * @return array{started: int, members: array<int, string>}
	 */
	private function bucket( string $key ): array {
		$stored = get_transient( $key );

		if ( ! is_array( $stored ) || ! isset( $stored['started'], $stored['members'] ) || ! is_array( $stored['members'] ) ) {
			return array(
				'started' => time(),
				'members' => array(),
			);
		}

		return array(
			'started' => (int) $stored['started'],
			'members' => array_values( array_map( 'strval', $stored['members'] ) ),
		);
	}

	/**
	 * Save a rate-limit bucket until the end of the window it opened.
	 *
	 * @since 1.2.1
	 *
	 * @param string                                           $key    Transient name.
	 * @param array{started: int, members: array<int, string>} $bucket Bucket to store.
	 * @param int                                              $window Window length in seconds.
	 * @return void
	 */
	private function save_bucket( string $key, array $bucket, int $window ): void {
		set_transient( $key, $bucket, max( 1, $bucket['started'] + $window - time() ) );
	}

	/**
	 * Salted hash naming a rate-limit bucket, so no raw IP or email address is stored.
	 *
	 * @since 1.2.1
	 *
	 * @param string $value Value to hash.
	 * @return string
	 */
	private function bucket_hash( string $value ): string {
		return substr( hash_hmac( 'sha256', $value, wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * The connecting client's IP address.
	 *
	 * Forwarded-for headers are ignored because a visitor can set them to dodge the limit.
	 *
	 * @since 1.2.1
	 *
	 * @return string
	 */
	private function client_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip     = false !== filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';

		return $this->capture_client_ip( $ip );
	}

	/**
	 * How many new email addresses one IP address may attach to tracked carts per hour.
	 *
	 * @since 1.2.1
	 *
	 * @param int $limit Cart Rebound's default.
	 * @return int Zero turns the limit off.
	 */
	private function capture_rate_limit( int $limit ): int {
		/**
		 * Filters how many new email addresses one IP address may attach to tracked carts per hour.
		 *
		 * Further addresses from that IP are ignored until the hour is over. Return 0 to turn the limit off.
		 *
		 * @since 1.2.1
		 *
		 * @param int $limit Addresses per IP address per hour.
		 */
		$filtered = apply_filters( 'cart_rebound_capture_rate_limit', $limit );

		return is_numeric( $filtered ) ? max( 0, (int) $filtered ) : $limit;
	}

	/**
	 * How many tracked carts one email address may be attached to per day.
	 *
	 * @since 1.2.1
	 *
	 * @param int    $limit Cart Rebound's default.
	 * @param string $email The captured email address.
	 * @return int Zero turns the limit off.
	 */
	private function capture_email_limit( int $limit, string $email ): int {
		/**
		 * Filters how many tracked carts one email address may be attached to per day.
		 *
		 * Stops a stranger from typing someone else's address into many carts so the store emails
		 * them repeatedly. Return 0 to turn the limit off.
		 *
		 * @since 1.2.1
		 *
		 * @param int    $limit Carts per email address per day.
		 * @param string $email The captured email address.
		 */
		$filtered = apply_filters( 'cart_rebound_capture_email_limit', $limit, $email );

		return is_numeric( $filtered ) ? max( 0, (int) $filtered ) : $limit;
	}

	/**
	 * The client IP address the capture rate limit counts against.
	 *
	 * @since 1.2.1
	 *
	 * @param string $ip The connecting address (REMOTE_ADDR), or an empty string.
	 * @return string
	 */
	private function capture_client_ip( string $ip ): string {
		/**
		 * Filters the client IP address the capture rate limit counts against.
		 *
		 * Sites behind a proxy or CDN can return the visitor address their proxy reports.
		 *
		 * @since 1.2.1
		 *
		 * @param string $ip The connecting address (REMOTE_ADDR), or an empty string.
		 */
		$filtered = apply_filters( 'cart_rebound_capture_client_ip', $ip );

		return is_string( $filtered ) && false !== filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : $ip;
	}

	/**
	 * Whether tracking is enabled for the current request/visitor.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private function tracking_allowed(): bool {
		if ( ! function_exists( 'WC' ) || ! $this->settings->get( 'tracking_enabled' ) ) {
			return false;
		}

		if ( get_current_user_id() > 0 ) {
			return true;
		}

		return (bool) $this->settings->get( 'guest_tracking' ) && ! $this->is_crawler();
	}

	/**
	 * Whether the current guest request comes from a crawler or script.
	 *
	 * Crawlers that follow add-to-cart links would otherwise leave one cart per visit.
	 *
	 * @since 1.2.1
	 *
	 * @return bool
	 */
	private function is_crawler(): bool {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		/**
		 * Filters whether the current guest request comes from a crawler. Crawler carts are not tracked.
		 *
		 * @since 1.2.1
		 *
		 * @param bool   $is_crawler True when the user agent is empty or names a crawler or script.
		 * @param string $agent      The request's user agent.
		 */
		return (bool) apply_filters(
			'cart_rebound_is_crawler',
			'' === $agent || 1 === preg_match( self::CRAWLER_PATTERN, $agent ),
			$agent
		);
	}

	/**
	 * Whether a checkout order was placed earlier in this request.
	 *
	 * Uses the `*_order_processed` actions, not the session's `order_awaiting_payment`, which
	 * the Store API checkout never sets.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private function order_in_progress(): bool {
		return did_action( 'woocommerce_checkout_order_processed' ) > 0
			|| did_action( 'woocommerce_store_api_checkout_order_processed' ) > 0;
	}

	/**
	 * Whether a status is terminal (no further tracking for that row).
	 *
	 * @since 0.1.0
	 *
	 * @param string $status Status value.
	 * @return bool
	 */
	private function is_terminal( string $status ): bool {
		return in_array(
			$status,
			array(
				CartSession::STATUS_PENDING_PAYMENT,
				CartSession::STATUS_RECOVERED,
				CartSession::STATUS_COMPLETED,
				CartSession::STATUS_LOST,
			),
			true
		);
	}

	/**
	 * JSON-encode a value, never returning false.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value to encode.
	 * @return string
	 */
	private function encode( $value ): string {
		$json = wp_json_encode( $value );

		return is_string( $json ) ? $json : '[]';
	}
}
