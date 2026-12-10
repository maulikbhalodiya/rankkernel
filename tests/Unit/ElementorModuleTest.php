<?php
/**
 * Elementor module gating tests.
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
use RankKernel\Modules\Elementor\ElementorModule;
use RankKernel\Modules\ModuleEnableMap;

require_once __DIR__ . '/ElementorPresenceStub.php';

/**
 * Elementor module gating matrix.
 */
final class ElementorModuleTest extends TestCase {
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
		$module = new ElementorModule( self::mapWith( [] ) );

		$this->assertSame( 'elementor', $module->getId() );
		$this->assertSame( [ 'metadata' ], $module->dependsOn() );
		$this->assertIsInt( $module->getPriority() );
		$this->assertFalse( $module->isEnabled() );
	}

	/**
	 * Test disabled module boots zero hooks.
	 */
	public function test_disabled_module_boots_zero_hooks(): void {
		$module = new ElementorModule( self::mapWith( [] ) );

		$module->register();
		$module->boot();

		$this->assertSame( [], $this->hooks );
	}

	/**
	 * Test enabled module without Elementor boots zero hooks.
	 *
	 * No Elementor stub exists in this process, so presence fails and
	 * every consumer bridge stays unregistered.
	 */
	public function test_enabled_without_elementor_boots_zero_hooks(): void {
		$this->assertFalse( ElementorModule::isElementorActive() );

		$module = new ElementorModule( self::mapWith( [ 'elementor', 'analysis', 'schema', 'sitemaps', 'breadcrumbs' ] ) );

		$this->assertTrue( $module->isEnabled() );

		$module->register();
		$module->boot();

		$this->assertSame( [], $this->hooks );
	}

	/**
	 * Test enabled module with Elementor and consumers registers hooks.
	 *
	 * Isolated: the Elementor class alias would flip the presence
	 * gates of every other suite in a shared process.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enabled_with_elementor_registers_consumer_hooks(): void {
		if ( ! class_exists( '\Elementor\Plugin', false ) ) {
			class_alias( ElementorPresenceStub::class, '\Elementor\Plugin' );
		}

		$this->assertTrue( ElementorModule::isElementorActive() );

		$module = new ElementorModule( self::mapWith( [ 'elementor', 'analysis', 'schema', 'sitemaps', 'breadcrumbs' ] ) );

		$module->register();
		$module->boot();

		$this->assertContains( 'elementor/editor/after_enqueue_scripts', $this->hooks );
		$this->assertContains( 'elementor/document/after_save', $this->hooks );
		$this->assertContains( 'rankkernel/sitemap/post_images', $this->hooks );
		$this->assertContains( 'rankkernel/schema/graph', $this->hooks );
	}

	/**
	 * Test enabled module with Elementor but consumers off registers nothing.
	 *
	 * Isolated for the same global class reason as the hook test.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enabled_with_elementor_but_consumers_off_registers_nothing(): void {
		if ( ! class_exists( '\Elementor\Plugin', false ) ) {
			class_alias( ElementorPresenceStub::class, '\Elementor\Plugin' );
		}

		$module = new ElementorModule( self::mapWith( [ 'elementor' ] ) );

		$module->register();
		$module->boot();

		$this->assertSame( [], $this->hooks );
	}
}
