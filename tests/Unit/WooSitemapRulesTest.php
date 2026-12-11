<?php
/**
 * WooSitemapRules tests: opt-in exclusions and capped gallery merge.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Modules\WooCommerce\WooSitemapRules;
use RankKernel\Tests\Unit\Support\WooAdapterFakeProduct;

/**
 * WooSitemapRules Test.
 */
final class WooSitemapRulesTest extends TestCase {
	/**
	 * Products served by the wc_get_product stub, keyed by id.
	 *
	 * @var array<int, object|false>
	 */
	private array $products = [];

	/**
	 * Post types by id.
	 *
	 * @var array<int, string>
	 */
	private array $postTypes = [];

	/**
	 * Visibility slugs by post id.
	 *
	 * @var array<int, string[]>
	 */
	private array $visibility = [];

	/**
	 * Attachment URLs by id.
	 *
	 * @var array<int, string>
	 */
	private array $attachments = [];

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

		$this->products    = [];
		$this->postTypes   = [];
		$this->visibility  = [];
		$this->attachments = [];
		$this->wooOption   = [];

		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooSitemapRules::setSettings( null );

		Functions\when( 'wc_get_product' )->alias(
			function ( int $postId ): mixed {
				return $this->products[ $postId ] ?? false;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				if ( 'rankkernel_woocommerce' === $key ) {
					return $this->wooOption;
				}

				if ( 'woocommerce_dimension_unit' === $key ) {
					return 'cm';
				}

				if ( 'woocommerce_weight_unit' === $key ) {
					return 'kg';
				}

				return $fallback;
			}
		);
		Functions\when( 'get_post_type' )->alias(
			function ( int $postId ): string|false {
				return $this->postTypes[ $postId ] ?? false;
			}
		);
		Functions\when( 'wp_get_post_terms' )->alias(
			function ( int $postId, string $taxonomy, array $args = [] ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_get_post_terms signature.
				if ( 'product_visibility' === $taxonomy ) {
					return $this->visibility[ $postId ] ?? [];
				}

				return [];
			}
		);
		Functions\when( 'wp_get_attachment_url' )->alias(
			function ( int $attachmentId ): string|false {
				return $this->attachments[ $attachmentId ] ?? false;
			}
		);
		Functions\when( 'home_url' )->alias( static fn ( string $path = '' ): string => 'https://example.com' . $path );
		Functions\when( 'wp_parse_url' )->alias(
			static function ( string $url, int $component = -1 ): mixed {
				$parts = parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- unit test double for wp_parse_url, result strictly checked at the call site.

				return false === $parts ? null : $parts;
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooSitemapRules::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Register a simple product.
	 *
	 * @param int $id Product id.
	 * @return WooAdapterFakeProduct Fake.
	 */
	private function simple( int $id ): WooAdapterFakeProduct {
		$fake                   = new WooAdapterFakeProduct( $id );
		$fake->type             = 'simple';
		$this->products[ $id ]  = $fake;
		$this->postTypes[ $id ] = 'product';

		return $fake;
	}

	/**
	 * Defaults exclude nothing and load nothing.
	 */
	public function test_defaults_exclude_nothing(): void {
		$fake              = $this->simple( 51 );
		$fake->stockStatus = 'outofstock';

		$this->visibility[51] = [ 'exclude-from-catalog' ];

		$this->assertFalse( WooSitemapRules::isProductExcluded( 51 ) );
	}

	/**
	 * Hidden products exclude only when the opt-in is on.
	 */
	public function test_hidden_opt_in(): void {
		$this->simple( 52 );

		$this->visibility[52] = [ 'exclude-from-catalog' ];
		$this->wooOption      = [ 'exclude_hidden' => true ];

		$this->assertTrue( WooSitemapRules::isProductExcluded( 52 ) );

		$this->visibility[53] = [ 'visible' ];

		$this->simple( 53 );

		$this->assertFalse( WooSitemapRules::isProductExcluded( 53 ) );
	}

	/**
	 * Out-of-stock products exclude only when the opt-in is on.
	 */
	public function test_outofstock_opt_in(): void {
		$fake              = $this->simple( 54 );
		$fake->stockStatus = 'outofstock';

		$this->wooOption = [ 'exclude_outofstock' => true ];

		$this->assertTrue( WooSitemapRules::isProductExcluded( 54 ) );

		$stocked              = $this->simple( 55 );
		$stocked->stockStatus = 'instock';

		$this->assertFalse( WooSitemapRules::isProductExcluded( 55 ) );
	}

	/**
	 * Non-products are never excluded here.
	 */
	public function test_non_product_never_excluded(): void {
		$this->wooOption     = [
			'exclude_hidden'     => true,
			'exclude_outofstock' => true,
		];
		$this->postTypes[56] = 'post';

		$this->assertFalse( WooSitemapRules::isProductExcluded( 56 ) );
	}

	/**
	 * Gallery merge appends resolved URLs, deduped and capped.
	 */
	public function test_gallery_merge_appends_and_caps(): void {
		$fake          = $this->simple( 57 );
		$fake->imageId = 71;
		$fake->gallery = [ 72, 73, 0 ];

		$this->attachments[71] = 'https://example.com/uploads/a.jpg';
		$this->attachments[72] = 'https://example.com/uploads/b.jpg';
		$this->attachments[73] = 'https://example.com/uploads/a.jpg';

		$merged = WooSitemapRules::mergeProductGallery( 57, [ 'https://example.com/uploads/a.jpg' ] );

		$this->assertSame(
			[
				'https://example.com/uploads/a.jpg',
				'https://example.com/uploads/b.jpg',
			],
			$merged
		);
	}

	/**
	 * Gallery merge skips missing, data URI and external URLs.
	 */
	public function test_gallery_merge_skips_unusable(): void {
		$fake          = $this->simple( 58 );
		$fake->imageId = 74;
		$fake->gallery = [ 75, 76 ];

		$this->attachments[74] = 'data:image/gif;base64,AAA';
		$this->attachments[75] = 'https://cdn.example.net/x.jpg';
		$this->attachments[76] = 'https://example.com/uploads/c.jpg';

		$merged = WooSitemapRules::mergeProductGallery( 58, [] );

		$this->assertSame( [ 'https://example.com/uploads/c.jpg' ], $merged );
	}

	/**
	 * Gallery contribution caps at MAX_GALLERY_URLS.
	 */
	public function test_gallery_merge_caps_contribution(): void {
		$fake = $this->simple( 59 );

		$ids = [];

		for ( $i = 101; $i < 101 + WooSitemapRules::MAX_GALLERY_URLS + 5; $i++ ) {
			$ids[]                   = $i;
			$this->attachments[ $i ] = 'https://example.com/uploads/' . $i . '.jpg';
		}

		$fake->imageId = $ids[0];
		$fake->gallery = array_slice( $ids, 1 );

		$merged = WooSitemapRules::mergeProductGallery( 59, [] );

		$this->assertCount( WooSitemapRules::MAX_GALLERY_URLS, $merged );
	}

	/**
	 * A closed gate returns inputs untouched.
	 */
	public function test_closed_gate_is_passthrough(): void {
		$this->simple( 60 );

		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			static fn ( string $key, mixed $fallback = false ): mixed => $fallback
		);

		WooGate::resetCache();

		$this->assertFalse( WooSitemapRules::isProductExcluded( 60 ) );
		$this->assertSame( [ 'https://example.com/x.jpg' ], WooSitemapRules::mergeProductGallery( 60, [ 'https://example.com/x.jpg' ] ) );
	}
}
