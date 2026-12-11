<?php
/**
 * WO-039/040 verify-only: WooCommerce bridges never touch Elementor documents.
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
use RankKernel\Modules\WooCommerce\WooTokenResolver;
use RankKernel\Tests\Unit\Support\WooAdapterFakeProduct;

/**
 * WO-039/040 verify-only test.
 *
 * Template interplay is verify-only by construction: no WooCommerce file
 * calls into Elementor, and the one shared seam (analysis HTML) prefers an
 * explicit builder override over any WooCommerce append. These tests pin
 * that: with Elementor absent, every WooCommerce bridge resolves exactly
 * as documented, and an explicit override always wins.
 */
final class WooElementorInterplayTest extends TestCase {
	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooTemplates::setSettings( null );

		Functions\when( 'wc_get_product' )->alias(
			function ( int $postId ): mixed {
				if ( 71 === $postId ) {
					$fake       = new WooAdapterFakeProduct( 71 );
					$fake->type = 'simple';

					return $fake;
				}

				return false;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				return $fallback;
			}
		);
		Functions\when( 'get_post_type' )->alias( static fn ( int $postId ): string|false => 71 === $postId ? 'product' : false );
		Functions\when( 'get_post_field' )->alias( static fn ( string $field, int $postId ): mixed => 'post_excerpt' === $field && 71 === $postId ? 'Builder short.' : '' );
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
	 * Elementor is absent here, and no WooCommerce bridge requires it.
	 */
	public function test_no_elementor_dependency(): void {
		$this->assertFalse( class_exists( 'Elementor\Plugin', false ) );
		$this->assertTrue( WooGate::active() );
	}

	/**
	 * The builder HTML override wins over the WooCommerce merge (WO-040).
	 */
	public function test_builder_override_wins_over_woo_merge(): void {
		$this->assertSame(
			'<p>Elementor content.</p>',
			WooAnalysisInput::htmlFor( 71, 'Post content.', '<p>Elementor content.</p>' )
		);
	}

	/**
	 * Tokens resolve without any Elementor document data.
	 */
	public function test_tokens_resolve_without_elementor(): void {
		$this->assertSame( 'Builder short.', WooTokenResolver::resolve( 'wc_shortdesc', 71 ) );
	}
}
