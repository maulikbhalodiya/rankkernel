<?php
/**
 * WooTokenResolver tests: price semantics, SKU, short description, brand.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooBrandTaxonomy;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Modules\WooCommerce\WooProductDetector;
use RankKernel\Modules\WooCommerce\WooShopResolver;
use RankKernel\Modules\WooCommerce\WooTemplates;
use RankKernel\Modules\WooCommerce\WooTokenResolver;
use RankKernel\Tests\Unit\Support\WooAdapterFakeProduct;

/**
 * WooTokenResolver Test.
 */
final class WooTokenResolverTest extends TestCase {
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

		$this->products  = [];
		$this->postTypes = [];
		$this->excerpts  = [];

		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooBrandTaxonomy::resetCache();
		WooProductDetector::clearCache();
		WooTemplates::setSettings( null );

		Functions\when( 'is_product' )->justReturn( true );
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
					return [];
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
		Functions\when( 'get_post_field' )->alias(
			function ( string $field, int $postId ): mixed {
				if ( 'post_excerpt' === $field ) {
					return $this->excerpts[ $postId ] ?? '';
				}

				return '';
			}
		);
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $s ): string => strip_tags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'taxonomy_exists' )->justReturn( false );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooBrandTaxonomy::resetCache();
		WooProductDetector::clearCache();
		WooShopResolver::resetCache();
		WooTemplates::setSettings( null );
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
	 * Unknown tokens are not handled.
	 */
	public function test_unknown_token_not_handled(): void {
		$this->assertFalse( WooTokenResolver::handles( 'title' ) );
		$this->assertFalse( WooTokenResolver::handles( 'wc_nonsense' ) );
		$this->assertTrue( WooTokenResolver::handles( 'wc_price' ) );
	}

	/**
	 * The sale price wins when the product reports the sale as current.
	 */
	public function test_sale_price_wins_when_active(): void {
		$fake               = $this->simple( 101 );
		$fake->price        = '15.00';
		$fake->regularPrice = '20.00';
		$fake->salePrice    = '15.00';
		$fake->onSale       = true;

		$this->assertSame( '15.00', WooTokenResolver::resolve( 'wc_price', 101 ) );
	}

	/**
	 * The current price wins when no sale is active.
	 */
	public function test_current_price_wins_without_sale(): void {
		$fake               = $this->simple( 102 );
		$fake->price        = '20.00';
		$fake->regularPrice = '20.00';

		$this->assertSame( '20.00', WooTokenResolver::resolve( 'wc_price', 102 ) );
	}

	/**
	 * Zero is a valid price, missing reads as empty.
	 */
	public function test_zero_price_preserved_missing_empty(): void {
		$zero        = $this->simple( 103 );
		$zero->price = '0';

		$this->assertSame( '0', WooTokenResolver::resolve( 'wc_price', 103 ) );

		$missing        = $this->simple( 104 );
		$missing->price = '';

		$this->assertSame( '', WooTokenResolver::resolve( 'wc_price', 104 ) );
	}

	/**
	 * DOCUMENTED CHOICE: variable products resolve to the minimum variant price.
	 */
	public function test_variable_resolves_minimum_variant_price(): void {
		$parent           = $this->simple( 201 );
		$parent->type     = 'variable';
		$parent->children = [ 301, 302 ];

		$childA              = new WooAdapterFakeProduct( 301 );
		$childA->price       = '12.00';
		$childA->stockStatus = 'instock';

		$childB              = new WooAdapterFakeProduct( 302 );
		$childB->price       = '10.00';
		$childB->stockStatus = 'outofstock';

		$this->products[201] = $parent;
		$this->products[301] = $childA;
		$this->products[302] = $childB;

		$this->assertSame( '10.00', WooTokenResolver::resolve( 'wc_price', 201 ) );
	}

	/**
	 * SKU passes through, missing reads as empty.
	 */
	public function test_sku_passthrough(): void {
		$fake      = $this->simple( 105 );
		$fake->sku = 'SKU-9';

		$this->assertSame( 'SKU-9', WooTokenResolver::resolve( 'wc_sku', 105 ) );

		$plain = $this->simple( 106 );

		$this->assertSame( '', WooTokenResolver::resolve( 'wc_sku', $plain->id ) );
	}

	/**
	 * Short description resolves from the excerpt.
	 */
	public function test_shortdesc_from_excerpt(): void {
		$this->simple( 107 );
		$this->excerpts[107] = 'A fine widget.';

		$this->assertSame( 'A fine widget.', WooTokenResolver::resolve( 'wc_shortdesc', 107 ) );
	}

	/**
	 * Brand-like attributes never invent a brand without a brand taxonomy.
	 */
	public function test_brand_has_no_inference(): void {
		$fake             = $this->simple( 108 );
		$fake->attributes = [ 'pa_brand' => 'AcmeX' ];

		$this->assertSame( '', WooTokenResolver::resolve( 'wc_brand', 108 ) );
	}

	/**
	 * Non-products resolve to empty and never touch the adapter.
	 */
	public function test_non_product_resolves_empty(): void {
		$this->postTypes[109] = 'post';

		$this->assertSame( '', WooTokenResolver::resolve( 'wc_price', 109 ) );
		$this->assertSame( '', WooTokenResolver::resolve( 'wc_sku', 109 ) );
	}

	/**
	 * A closed gate resolves everything to empty.
	 */
	public function test_closed_gate_resolves_empty(): void {
		$this->simple( 110 );

		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			static fn ( string $key, mixed $fallback = false ): mixed => $fallback
		);

		WooGate::resetCache();

		$this->assertSame( '', WooTokenResolver::resolve( 'wc_price', 110 ) );
	}
}
