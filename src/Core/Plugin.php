<?php
/**
 * Plugin lifecycle hooks (activation, deactivation, uninstall).
 *
 * @package CartRebound
 */

declare( strict_types=1 );

namespace CartRebound\Core;

defined( 'ABSPATH' ) || exit;

use CartRebound\Cron\AbandonmentDetector;
use CartRebound\Cron\Janitor;
use CartRebound\Cron\Scheduler;
use CartRebound\Database\Migrator;
use CartRebound\Mail\RecoveryMailer;
use CartRebound\Support\Requirements;

/**
 * Centralises activation, deactivation and uninstall behaviour.
 *
 * @since 0.1.0
 */
final class Plugin {

	/**
	 * Run on plugin activation.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( ! Requirements::has_woocommerce() ) {
			wp_die(
				esc_html__( 'Cart Rebound requires WooCommerce to be installed and active.', 'cart-rebound' ),
				esc_html__( 'Plugin dependency missing', 'cart-rebound' ),
				array( 'back_link' => true )
			);
		}

		$app = Application::get_instance();

		$app->make( Migrator::class )->run();

		/**
		 * Fires after CartRebound has finished its activation routine.
		 *
		 * @since 0.1.0
		 *
		 * @param Application $app The application instance.
		 */
		do_action( 'cart_rebound_activated', $app );
	}

	/**
	 * Run on plugin deactivation.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		$app = Application::get_instance();

		self::clear_scheduled_actions( $app );

		/**
		 * Fires after CartRebound has finished its deactivation routine.
		 *
		 * @since 0.1.0
		 *
		 * @param Application $app The application instance.
		 */
		do_action( 'cart_rebound_deactivated', $app );
	}

	/**
	 * Run on plugin uninstall.
	 *
	 * On multisite every site keeps its own tables, options and jobs, so each one is cleaned.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public static function uninstall(): void {
		$app = Application::get_instance();

		if ( ! is_multisite() ) {
			self::uninstall_site( $app );

			return;
		}

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );

			try {
				self::uninstall_site( $app );
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Remove the current site's jobs, tables and options.
	 *
	 * @since 1.2.1
	 *
	 * @param Application $app Application container.
	 * @return void
	 */
	private static function uninstall_site( Application $app ): void {
		self::clear_scheduled_actions( $app );

		$app->make( Migrator::class )->rollback();

		$options = array(
			'cart_rebound_settings',
			'cart_rebound_email_templates',
			'cart_rebound_db_version',
			'cart_rebound_migrations',
			'cart_rebound_lifetime_abandoned',
			'cart_rebound_lifetime_recovered',
			'cart_rebound_review_prompt',
		);

		foreach ( $options as $option ) {
			delete_option( $option );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients with per-visitor names cannot be deleted one by one.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_cart_rebound_' ) . '%', $wpdb->esc_like( '_transient_timeout_cart_rebound_' ) . '%' ) );

		/**
		 * Fires after CartRebound has finished its uninstall routine.
		 *
		 * On multisite it fires once per site, while that site is switched to.
		 *
		 * @since 0.1.0
		 *
		 * @param Application $app The application instance.
		 */
		do_action( 'cart_rebound_uninstalled', $app );
	}

	/**
	 * Remove every recurring and one-off job owned by the plugin.
	 *
	 * Called directly because service providers may not have booted during lifecycle requests.
	 *
	 * @since 0.1.0
	 *
	 * @param Application $app Application container.
	 * @return void
	 */
	private static function clear_scheduled_actions( Application $app ): void {
		$scheduler = $app->make( Scheduler::class );

		$scheduler->clear( AbandonmentDetector::HOOK );
		$scheduler->clear( Janitor::HOOK );
		$scheduler->clear( RecoveryMailer::HOOK );
	}
}
