<?php
/**
 * WooGate availability matrix tests.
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
use RankKernel\Modules\WooCommerce\WooGate;

/**
 * WooGate Test.
 */
final class WooGateTest extends TestCase {
	/**
	 * Modules map served by the get_option stub.
	 *
	 * @var mixed
	 */
	private mixed $modulesMap = [];

	/**
	 * Whether wc_get_product exists in this test.
	 *
	 * @var bool
	 */
	private bool $wooPresent = false;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->modulesMap = [];
		$this->wooPresent = false;

		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return $this->modulesMap;
				}

				return $fallback;
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Declare wc_get_product for presence tests.
	 */
	private function declareWoo(): void {
		if ( $this->wooPresent ) {
			return;
		}

		$this->wooPresent = true;

		Functions\when( 'wc_get_product' )->justReturn( false );
	}

	/**
	 * Closed when WooCommerce is absent, even with the module enabled.
	 *
	 * Isolated: stub shells persist process-wide once any other test
	 * defines them, so absence is only deterministic in a fresh process
	 * where no WooCommerce stub exists yet.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_closed_without_woo(): void {
		$this->modulesMap = [ 'woocommerce' ];

		WooGate::resetCache();

		$this->assertFalse( WooGate::active() );
	}

	/**
	 * Closed when the module is disabled, even with WooCommerce present.
	 */
	public function test_closed_when_module_disabled(): void {
		$this->declareWoo();
		$this->modulesMap = [ 'metadata' ];

		WooGate::resetCache();

		$this->assertFalse( WooGate::active() );
	}

	/**
	 * Open only when both signals agree.
	 */
	public function test_open_when_enabled_and_present(): void {
		$this->declareWoo();
		$this->modulesMap = [ 'woocommerce', 'metadata' ];

		WooGate::resetCache();

		$this->assertTrue( WooGate::active() );
	}

	/**
	 * A non-array modules map reads as disabled, never fatal.
	 */
	public function test_non_array_map_reads_disabled(): void {
		$this->declareWoo();
		$this->modulesMap = 'woocommerce';

		WooGate::resetCache();

		$this->assertFalse( WooGate::active() );
	}

	/**
	 * The verdict memoizes within the request.
	 */
	public function test_verdict_memoizes(): void {
		$this->declareWoo();
		$this->modulesMap = [ 'woocommerce' ];

		WooGate::resetCache();

		$this->assertTrue( WooGate::active() );

		$this->modulesMap = [];

		$this->assertTrue( WooGate::active() );

		WooGate::resetCache();

		$this->assertFalse( WooGate::active() );
	}
}
