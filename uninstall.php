<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package CartRebound
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$cart_rebound_autoloader = __DIR__ . '/vendor/autoload.php';

if ( is_readable( $cart_rebound_autoloader ) ) {
	require_once $cart_rebound_autoloader;

	// The main plugin file is not loaded during uninstall, so set the base path here.
	CartRebound\Core\Application::get_instance( plugin_dir_path( __FILE__ ) );
	CartRebound\Core\Plugin::uninstall();
} else {
	// No autoloader (e.g. truncated install): mirror Plugin::uninstall() with direct $wpdb calls.
	$cart_rebound_uninstall_site = static function (): void {
		global $wpdb;

		$scheduled_hooks = array(
			'cart_rebound_scan_abandoned',
			'cart_rebound_cleanup_sessions',
			'cart_rebound_send_recovery_email',
		);

		foreach ( $scheduled_hooks as $scheduled_hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				// Omit args/group so one-off email jobs carrying a cart-id argument are cleared too.
				as_unschedule_all_actions( $scheduled_hook );
			}

			wp_unschedule_hook( $scheduled_hook );
		}

		$tables = array(
			$wpdb->prefix . 'cart_rebound_sessions',
			$wpdb->prefix . 'cart_rebound_logs',
			$wpdb->prefix . 'cart_rebound_unsubscribes',
		);

		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients with per-visitor names cannot be deleted one by one.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_cart_rebound_' ) . '%', $wpdb->esc_like( '_transient_timeout_cart_rebound_' ) . '%' ) );
	};

	if ( is_multisite() ) {
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $cart_rebound_site_id ) {
			switch_to_blog( (int) $cart_rebound_site_id );
			$cart_rebound_uninstall_site();
			restore_current_blog();
		}
	} else {
		$cart_rebound_uninstall_site();
	}
}
