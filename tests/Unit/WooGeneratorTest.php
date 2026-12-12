<?php
/**
 * WooGenerator tests: strictly opt-in generator cleanup (WO-032).
 *
 * Cleanup enabled removes the native WooCommerce generator output with no
 * replacement duplicate; every other generator tag stays untouched.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooGenerator;

/**
 * WooGenerator Test.
 */
final class WooGeneratorTest extends TestCase {
	/**
	 * Stored WooCommerce settings option.
	 *
	 * @var array<string, mixed>
	 */
	private array $wooOption = [];

	/**
	 * Removed filters, collected by the remove_filter stub.
	 *
	 * @var array<int, array{hook: string, callback: mixed, priority: int}>
	 */
	private array $removed = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->wooOption = [];
		$this->removed   = [];

		WooGate::resetCache();
		WooGenerator::setSettings( null );

		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				if ( 'rankkernel_woocommerce' === $key ) {
					return $this->wooOption;
				}

				return $fallback;
			}
		);
		Functions\when( 'remove_filter' )->alias(
			function ( string $hook, mixed $callback, int $priority = 10 ): bool {
				$this->removed[] = [
					'hook'     => $hook,
					'callback' => $callback,
					'priority' => $priority,
				];

				return true;
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooGenerator::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Capture echoed output.
	 *
	 * @param callable $callback Callback.
	 * @return string Output.
	 */
	private function capture( callable $callback ): string {
		ob_start();

		$callback();

		return (string) ob_get_clean();
	}

	/**
	 * Off by default: no removal, no output, tag stays empty.
	 */
	public function test_off_by_default(): void {
		$this->assertSame( '', WooGenerator::tag() );

		$out = $this->capture(
			static function (): void {
				WooGenerator::render();
			}
		);

		$this->assertSame( '', $out );
		$this->assertSame( [], $this->removed );
	}

	/**
	 * Opt-in removes the native Woo output with no replacement duplicate.
	 */
	public function test_opt_in_removes_native_without_duplicate(): void {
		$this->wooOption = [ 'generator' => true ];

		$this->assertSame( '', WooGenerator::tag() );

		$out = $this->capture(
			static function (): void {
				WooGenerator::render();
			}
		);

		$this->assertSame( '', $out );
		$this->assertSame(
			[
				[
					'hook'     => 'get_the_generator_html',
					'callback' => 'wc_generator_tag',
					'priority' => 10,
				],
				[
					'hook'     => 'get_the_generator_xhtml',
					'callback' => 'wc_generator_tag',
					'priority' => 10,
				],
			],
			$this->removed
		);
	}

	/**
	 * A closed gate removes nothing even when opted in.
	 */
	public function test_closed_gate_removes_nothing(): void {
		$this->wooOption = [ 'generator' => true ];

		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			static fn ( string $key, mixed $fallback = false ): mixed => $fallback
		);

		WooGate::resetCache();

		$this->assertSame( '', WooGenerator::tag() );

		WooGenerator::render();

		$this->assertSame( [], $this->removed );
	}
}
