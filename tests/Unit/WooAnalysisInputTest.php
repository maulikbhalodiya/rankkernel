<?php
/**
 * WooAnalysisInput tests: short description plus content without double count.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooAnalysisInput;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Modules\WooCommerce\WooTemplates;

/**
 * WooAnalysisInput Test.
 */
final class WooAnalysisInputTest extends TestCase {
	/**
	 * Post types by id.
	 *
	 * @var array<int, string>
	 */
	private array $postTypes = [];

	/**
	 * Post excerpts by id.
	 *
	 * @var array<int, string>
	 */
	private array $excerpts = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->postTypes = [];
		$this->excerpts  = [];

		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooTemplates::setSettings( null );

		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				return $fallback;
			}
		);
		Functions\when( 'get_post_type' )->alias(
			function ( int $postId ): string|false {
				return $this->postTypes[ $postId ] ?? false;
			}
		);
		Functions\when( 'get_post_field' )->alias(
			function ( string $field, int $postId ): mixed {
				if ( 'post_excerpt' === $field ) {
					return $this->excerpts[ $postId ] ?? '';
				}

				return '';
			}
		);
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $s ): string => strip_tags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooTemplates::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Products merge the short description ahead of the content.
	 */
	public function test_product_merges_shortdesc_and_content(): void {
		$this->postTypes[21] = 'product';
		$this->excerpts[21]  = 'Short summary.';

		$html = WooAnalysisInput::htmlFor( 21, 'Long description here.' );

		$this->assertSame( "Short summary.\n\nLong description here.", $html );
	}

	/**
	 * A short description already inside the content is never counted twice.
	 */
	public function test_no_double_count_when_content_contains_shortdesc(): void {
		$this->postTypes[22] = 'product';
		$this->excerpts[22]  = 'Short summary.';

		$content = 'Intro. Short summary. More detail.';

		$this->assertSame( $content, WooAnalysisInput::htmlFor( 22, $content ) );
	}

	/**
	 * A missing short description leaves the content untouched.
	 */
	public function test_missing_shortdesc_leaves_content(): void {
		$this->postTypes[23] = 'product';

		$this->assertSame( 'Only content.', WooAnalysisInput::htmlFor( 23, 'Only content.' ) );
	}

	/**
	 * Non-products pass through untouched.
	 */
	public function test_non_product_passes_through(): void {
		$this->postTypes[24] = 'post';
		$this->excerpts[24]  = 'Short summary.';

		$this->assertSame( 'Body.', WooAnalysisInput::htmlFor( 24, 'Body.' ) );
	}

	/**
	 * An explicit HTML override (Elementor bridge, WO-040) always wins untouched.
	 */
	public function test_explicit_override_wins(): void {
		$this->postTypes[25] = 'product';
		$this->excerpts[25]  = 'Short summary.';

		$this->assertSame( '<p>Builder HTML.</p>', WooAnalysisInput::htmlFor( 25, 'Long description.', '<p>Builder HTML.</p>' ) );
	}

	/**
	 * A closed gate passes content and overrides through unchanged.
	 */
	public function test_closed_gate_passes_through(): void {
		$this->postTypes[26] = 'product';
		$this->excerpts[26]  = 'Short summary.';

		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			static fn ( string $key, mixed $fallback = false ): mixed => $fallback
		);

		WooGate::resetCache();

		$this->assertSame( 'Body.', WooAnalysisInput::htmlFor( 26, 'Body.' ) );
		$this->assertSame( 'Override.', WooAnalysisInput::htmlFor( 26, 'Body.', 'Override.' ) );
	}
}
