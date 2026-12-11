<?php
/**
 * WooGenerator tests: strictly opt-in generator tag (WO-032).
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
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->wooOption = [];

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
		Functions\when( 'esc_attr' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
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
	 * Off by default: no tag, no output.
	 */
	public function test_off_by_default(): void {
		$this->assertSame( '', WooGenerator::tag() );

		$out = $this->capture(
			static function (): void {
				WooGenerator::render();
			}
		);

		$this->assertSame( '', $out );
	}

	/**
	 * Opt-in emits the WooCommerce tag.
	 */
	public function test_opt_in_emits_tag(): void {
		$this->wooOption = [ 'generator' => true ];

		$this->assertSame( '<meta name="generator" content="WooCommerce" />', WooGenerator::tag() );

		$out = $this->capture(
			static function (): void {
				WooGenerator::render();
			}
		);

		$this->assertStringContainsString( '<meta name="generator" content="WooCommerce" />', $out );
	}

	/**
	 * A closed gate emits nothing even when opted in.
	 */
	public function test_closed_gate_emits_nothing(): void {
		$this->wooOption = [ 'generator' => true ];

		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			static fn ( string $key, mixed $fallback = false ): mixed => $fallback
		);

		WooGate::resetCache();

		$this->assertSame( '', WooGenerator::tag() );
	}
}
