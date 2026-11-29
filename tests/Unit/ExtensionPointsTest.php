<?php

declare( strict_types=1 );

namespace CartRebound\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use CartRebound\Support\ExtensionPoints;
use CartRebound\Tests\TestCase;

/**
 * @covers \CartRebound\Support\ExtensionPoints
 */
final class ExtensionPointsTest extends TestCase {

	private const PAGES = array(
		'cart-rebound'          => array( 'Dashboard', '/' ),
		'cart-rebound-settings' => array( 'Settings', '/settings' ),
	);

	protected function set_up(): void {
		parent::set_up();

		Functions\when( 'trailingslashit' )->alias(
			static function ( $value ) {
				return rtrim( (string) $value, '/\\' ) . '/';
			}
		);
	}

	public function test_schedule_recovery_email_defaults_to_true(): void {
		$this->assertTrue( ExtensionPoints::schedule_recovery_email( array( 'id' => 3 ) ) );
	}

	public function test_schedule_recovery_email_follows_a_false_answer(): void {
		Filters\expectApplied( 'cart_rebound_schedule_recovery_email' )
			->once()
			->with( true, array( 'id' => 3 ) )
			->andReturn( false );

		$this->assertFalse( ExtensionPoints::schedule_recovery_email( array( 'id' => 3 ) ) );
	}

	public function test_schedule_recovery_email_treats_a_malformed_answer_as_true(): void {
		Filters\expectApplied( 'cart_rebound_schedule_recovery_email' )->andReturn( 0 );

		$this->assertTrue( ExtensionPoints::schedule_recovery_email( array( 'id' => 3 ) ) );
	}

	public function test_admin_pages_keeps_its_own_pages_unchanged_without_listeners(): void {
		$this->assertSame( self::PAGES, ExtensionPoints::admin_pages( self::PAGES ) );
	}

	public function test_admin_pages_appends_valid_pages_and_drops_bad_ones(): void {
		Filters\expectApplied( 'cart_rebound_admin_pages' )->andReturnUsing(
			static function ( array $pages ): array {
				$pages['cart-rebound-reports']  = array( 'Reports', '/reports' );
				$pages['cart-rebound-settings'] = array( 'Hijacked', '/elsewhere' );
				$pages['Bad Slug']              = array( 'Bad', '/bad' );
				$pages['cart-rebound-twin']     = array( 'Twin', '/settings' );
				$pages['cart-rebound-noroute']  = array( 'No route', 'reports' );

				return $pages;
			}
		);

		$this->assertSame(
			self::PAGES + array( 'cart-rebound-reports' => array( 'Reports', '/reports' ) ),
			ExtensionPoints::admin_pages( self::PAGES )
		);
	}

	public function test_admin_pages_can_place_a_page_between_its_own(): void {
		Filters\expectApplied( 'cart_rebound_admin_pages' )->andReturn(
			array(
				'cart-rebound-settings' => array( 'Settings', '/settings' ),
				'cart-rebound'          => array( 'Renamed', '/' ),
				'cart-rebound-reports'  => array( 'Reports', '/reports' ),
			)
		);

		$this->assertSame(
			array(
				'cart-rebound'          => array( 'Dashboard', '/' ),
				'cart-rebound-reports'  => array( 'Reports', '/reports' ),
				'cart-rebound-settings' => array( 'Settings', '/settings' ),
			),
			ExtensionPoints::admin_pages( self::PAGES )
		);
	}

	public function test_admin_boot_data_keeps_its_own_keys(): void {
		Filters\expectApplied( 'cart_rebound_admin_boot_data' )->andReturnUsing(
			static function ( array $data ): array {
				$data['nonce'] = 'replaced';
				$data['extra'] = array( 'on' => true );

				return $data;
			}
		);

		$this->assertSame(
			array(
				'nonce' => 'abc',
				'extra' => array( 'on' => true ),
			),
			ExtensionPoints::admin_boot_data( array( 'nonce' => 'abc' ) )
		);
	}

	public function test_admin_boot_data_ignores_a_malformed_answer(): void {
		Filters\expectApplied( 'cart_rebound_admin_boot_data' )->andReturn( 'nope' );

		$this->assertSame( array( 'nonce' => 'abc' ), ExtensionPoints::admin_boot_data( array( 'nonce' => 'abc' ) ) );
	}

	public function test_admin_asset_bundle_falls_back_when_the_manifest_is_missing(): void {
		$bundle = array(
			'url'      => 'https://shop.test/build/',
			'manifest' => __FILE__,
		);

		Filters\expectApplied( 'cart_rebound_admin_asset_bundle' )->andReturn(
			array(
				'url'      => 'https://shop.test/other/',
				'manifest' => '/does/not/exist.json',
			)
		);

		$this->assertSame( $bundle, ExtensionPoints::admin_asset_bundle( $bundle ) );
	}

	public function test_admin_asset_bundle_accepts_a_readable_build(): void {
		Filters\expectApplied( 'cart_rebound_admin_asset_bundle' )->andReturn(
			array(
				'url'      => 'https://shop.test/other',
				'manifest' => __FILE__,
			)
		);

		$this->assertSame(
			array(
				'url'      => 'https://shop.test/other/',
				'manifest' => __FILE__,
			),
			ExtensionPoints::admin_asset_bundle(
				array(
					'url'      => 'https://shop.test/build/',
					'manifest' => '/free/manifest.json',
				)
			)
		);
	}

	public function test_carts_deleted_fires_only_for_real_ids(): void {
		Actions\expectDone( 'cart_rebound_carts_deleted' )->once()->with( array( 4, 9 ) );

		ExtensionPoints::carts_deleted( array() );
		ExtensionPoints::carts_deleted( array( 4, 9 ) );

		$this->addToAssertionCount( 1 );
	}
}
