<?php
/**
 * Extension points other code can hook into.
 *
 * @package CartRebound
 */

declare( strict_types=1 );

namespace CartRebound\Support;

defined( 'ABSPATH' ) || exit;

use CartRebound\Core\Application;

/**
 * Fires every action and applies every filter that lets other code change what Cart Rebound decides.
 *
 * Callers go through this class instead of calling apply_filters() directly, so the full list of
 * extension points sits in one file. Each filter checks what a listener returns and falls back to
 * Cart Rebound's own value when the answer is malformed.
 *
 * @since 1.3.0
 */
final class ExtensionPoints {

	/**
	 * Announce that Cart Rebound has registered and booted its services.
	 *
	 * @since 1.3.0
	 *
	 * @param Application $app The booted application.
	 * @return void
	 */
	public static function loaded( Application $app ): void {
		/**
		 * Fires once Cart Rebound has registered and booted its services.
		 *
		 * Code that extends Cart Rebound can wait for this action before it calls Cart Rebound
		 * classes, so it never runs against a half-booted plugin.
		 *
		 * @since 1.3.0
		 *
		 * @param Application $app The booted application.
		 */
		do_action( 'cart_rebound_loaded', $app );
	}

	/**
	 * Decide where the admin screens load their compiled script and stylesheet from.
	 *
	 * @since 1.3.0
	 *
	 * @param array{url: string, manifest: string} $bundle Base URL of the build folder and the path of its Vite manifest.
	 * @return array{url: string, manifest: string}
	 */
	public static function admin_asset_bundle( array $bundle ): array {
		/**
		 * Filters the build the admin screens load.
		 *
		 * Return another base URL and the path of that build's Vite manifest to serve a different
		 * compiled admin. Cart Rebound keeps its own build when the manifest is not readable.
		 *
		 * @since 1.3.0
		 *
		 * @param array{url: string, manifest: string} $bundle Base URL of the build folder (with a trailing slash) and the manifest path.
		 */
		$filtered = apply_filters( 'cart_rebound_admin_asset_bundle', $bundle );

		if (
			! is_array( $filtered )
			|| ! isset( $filtered['url'], $filtered['manifest'] )
			|| ! is_string( $filtered['url'] )
			|| ! is_string( $filtered['manifest'] )
			|| '' === $filtered['url']
			|| ! is_readable( $filtered['manifest'] )
		) {
			return $bundle;
		}

		return array(
			'url'      => trailingslashit( $filtered['url'] ),
			'manifest' => $filtered['manifest'],
		);
	}

	/**
	 * Decide what the admin screens receive in window.CartRebound.
	 *
	 * Listeners may add keys. Cart Rebound's own keys always keep their value.
	 *
	 * @since 1.3.0
	 *
	 * @param array<string, mixed> $data The boot data Cart Rebound built.
	 * @return array<string, mixed>
	 */
	public static function admin_boot_data( array $data ): array {
		/**
		 * Filters the data passed to the admin screens as window.CartRebound.
		 *
		 * Add keys for code that extends the admin screens. Existing keys cannot be replaced.
		 *
		 * @since 1.3.0
		 *
		 * @param array<string, mixed> $data The boot data.
		 */
		$filtered = apply_filters( 'cart_rebound_admin_boot_data', $data );

		if ( ! is_array( $filtered ) ) {
			return $data;
		}

		return array_merge( $filtered, $data );
	}

	/**
	 * Decide which admin pages appear under the Cart Rebound menu.
	 *
	 * Cart Rebound's own pages always stay, unchanged and in their order. A listener may add pages
	 * and place each one after any of them.
	 *
	 * @since 1.3.0
	 *
	 * @param array<string, array{0: string, 1: string}> $pages Menu slug => array( title, app route ).
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function admin_pages( array $pages ): array {
		/**
		 * Filters the pages under the Cart Rebound admin menu.
		 *
		 * Each entry maps a menu slug to its title and its route in the admin app, for example
		 * 'cart-rebound-reports' => array( 'Reports', '/reports' ). A route must start with a slash.
		 * A new page shows after the Cart Rebound page it follows in the returned array.
		 *
		 * @since 1.3.0
		 *
		 * @param array<string, array{0: string, 1: string}> $pages Menu slug => array( title, app route ).
		 */
		$filtered = apply_filters( 'cart_rebound_admin_pages', $pages );

		if ( ! is_array( $filtered ) ) {
			return $pages;
		}

		$routes = array_column( $pages, 1 );
		$anchor = '';
		$added  = array( '' => array() );

		foreach ( $filtered as $slug => $page ) {
			if ( isset( $pages[ $slug ] ) ) {
				$anchor = $slug;
				continue;
			}

			if ( ! self::is_admin_page( $slug, $page ) || in_array( $page[1], $routes, true ) ) {
				continue;
			}

			$added[ $anchor ][ $slug ] = array( $page[0], $page[1] );
			$routes[]                  = $page[1];
		}

		$result = $added[''];

		foreach ( $pages as $slug => $page ) {
			$result[ $slug ] = $page;
			$result         += $added[ $slug ] ?? array();
		}

		return $result;
	}

	/**
	 * Decide whether an abandoned cart gets the scheduled recovery email.
	 *
	 * @since 1.3.0
	 *
	 * @param array<string, mixed> $row The abandoned cart row.
	 * @return bool
	 */
	public static function schedule_recovery_email( array $row ): bool {
		/**
		 * Filters whether Cart Rebound schedules its recovery email for a cart that was just abandoned.
		 *
		 * Return false to take over the reminder for this cart, for example to send it on another schedule.
		 *
		 * @since 1.3.0
		 *
		 * @param bool                 $schedule True to schedule the recovery email.
		 * @param array<string, mixed> $row      The abandoned cart row.
		 */
		$schedule = apply_filters( 'cart_rebound_schedule_recovery_email', true, $row );

		return false !== $schedule;
	}

	/**
	 * Announce that carts and their activity log entries were deleted.
	 *
	 * @since 1.3.0
	 *
	 * @param array<int, int> $ids Ids of the deleted carts.
	 * @return void
	 */
	public static function carts_deleted( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}

		/**
		 * Fires after carts and their activity log entries were deleted.
		 *
		 * Code that stores its own data per cart can delete that data here.
		 *
		 * @since 1.3.0
		 *
		 * @param array<int, int> $ids Ids of the deleted carts.
		 */
		do_action( 'cart_rebound_carts_deleted', $ids );
	}

	/**
	 * Whether a filtered admin page entry has a valid slug, title and route.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $slug The menu slug.
	 * @param mixed $page The page entry.
	 * @return bool
	 */
	private static function is_admin_page( $slug, $page ): bool {
		return is_string( $slug )
			&& sanitize_key( $slug ) === $slug
			&& is_array( $page )
			&& isset( $page[0], $page[1] )
			&& is_string( $page[0] )
			&& '' !== $page[0]
			&& is_string( $page[1] )
			&& 1 === preg_match( '#^/[a-z0-9\-/]*$#', $page[1] );
	}
}
