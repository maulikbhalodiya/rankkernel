<?php
/**
 * WooCommerce module gating tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\ModuleEnableMap;
use RankKernel\Modules\WooCommerce\WooCommerceModule;

require_once __DIR__ . '/WooPresenceStub.php';

/**
 * WooCommerce module gating matrix.
 */
final class WooCommerceModuleTest extends TestCase {
	/**
	 * Registered hooks.
	 *
	 * @var array<int, string>
	 */
	private array $hooks = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->hooks = [];

		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key && isset( $GLOBALS['rk_modules_map'] ) && is_array( $GLOBALS['rk_modules_map'] ) ) {
					return $GLOBALS['rk_modules_map'];
				}

				return $fallback;
			}
		);
		Functions\when( 'add_action' )->alias(
			function ( string $hook ): bool {
				$this->hooks[] = $hook;

				return true;
			}
		);
		Functions\when( 'add_filter' )->alias(
			function ( string $hook ): bool {
				$this->hooks[] = $hook;

				return true;
			}
		);
		Functions\when( 'register_meta' )->justReturn( true );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		unset( $GLOBALS['rk_modules_map'] );
		parent::tearDown();
	}

	/**
	 * Build an enable map double from a raw modules list.
	 *
	 * @param string[] $ids Enabled module ids.
	 * @return ModuleEnableMap The result.
	 */
	private static function mapWith( array $ids ): ModuleEnableMap {
		$GLOBALS['rk_modules_map'] = $ids;

		return new ModuleEnableMap();
	}

	/**
	 * Test module identity contract.
	 */
	public function test_identity_contract(): void {
		$module = new WooCommerceModule( self::mapWith( [] ) );

		$this->assertSame( 'woocommerce', $module->getId() );
		$this->assertSame( [ 'metadata' ], $module->dependsOn() );
		$this->assertIsInt( $module->getPriority() );
		$this->assertFalse( $module->isEnabled() );
	}

	/**
	 * Test disabled module boots zero hooks.
	 */
	public function test_disabled_module_boots_zero_hooks(): void {
		$module = new WooCommerceModule( self::mapWith( [] ) );

		$module->register();
		$module->boot();

		$this->assertSame( [], $this->hooks );
	}

	/**
	 * Test enabled module without WooCommerce boots zero hooks.
	 *
	 * Isolated: any stubbed wc_get_product shell from another suite in a
	 * shared process would flip the presence gate, so absence is only
	 * deterministic in a fresh process, mirroring the present test below.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enabled_without_woo_boots_zero_hooks(): void {
		$this->assertFalse( WooCommerceModule::isWooCommerceActive() );

		$module = new WooCommerceModule( self::mapWith( [ 'woocommerce', 'metadata', 'analysis', 'schema', 'sitemaps' ] ) );

		$this->assertTrue( $module->isEnabled() );

		$module->register();
		$module->boot();

		$this->assertSame( [], $this->hooks );
	}

	/**
	 * Test the enabled flag round trips through the modules map.
	 */
	public function test_enabled_flag_round_trips(): void {
		$off = new WooCommerceModule( self::mapWith( [] ) );
		$this->assertFalse( $off->isEnabled() );

		$on = new WooCommerceModule( self::mapWith( [ 'woocommerce' ] ) );
		$this->assertTrue( $on->isEnabled() );
	}

	/**
	 * Test enabled module with WooCommerce present registers the native suppression filter.
	 *
	 * The module stays lean: exactly one filter removes WooCommerce 9.4.5
	 * frontend Product and BreadcrumbList output when our replacement
	 * entity is valid. Isolated: the WooCommerce class alias would flip
	 * the presence gates of every other suite in a shared process.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enabled_with_woo_present_registers_zero_hooks(): void {
		if ( ! class_exists( '\WooCommerce', false ) ) {
			class_alias( WooPresenceStub::class, '\WooCommerce' );
		}

		$this->assertTrue( WooCommerceModule::isWooCommerceActive() );

		$module = new WooCommerceModule( self::mapWith( [ 'woocommerce', 'metadata' ] ) );

		$this->assertTrue( $module->isEnabled() );

		$module->register();
		$module->boot();

		$this->assertSame( [ 'woocommerce_structured_data_type_for_page' ], $this->hooks );
	}
}
