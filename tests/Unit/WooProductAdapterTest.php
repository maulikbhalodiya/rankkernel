<?php
/**
 * WooProductAdapter and WooProductDetector tests over fakes, no Woo needed.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Modules\WooCommerce\WooProductDetector;
use RankKernel\Tests\Unit\Support\WooAdapterFakeAttribute;
use RankKernel\Tests\Unit\Support\WooAdapterFakeBrandedProduct;
use RankKernel\Tests\Unit\Support\WooAdapterFakeDate;
use RankKernel\Tests\Unit\Support\WooAdapterFakeProduct;

/**
 * WooProductAdapter Test.
 */
final class WooProductAdapterTest extends TestCase {
	/**
	 * Frozen contract key order asserted by testFrozenKeyContract.
	 *
	 * @var list<string>
	 */
	private const EXPECTED_KEYS = [
		'id',
		'type',
		'sku',
		'price',
		'regular_price',
		'sale_price',
		'price_valid_from',
		'price_valid_to',
		'currency',
		'stock_status',
		'stock_quantity',
		'backorders_allowed',
		'weight',
		'dimensions',
		'brand',
		'categories',
		'image_ids',
		'review_count',
		'rating_value',
		'attributes',
		'variants',
	];

	/**
	 * Products served by the wc_get_product stub, keyed by id.
	 *
	 * @var array<int, object|false>
	 */
	private array $products = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}

		$this->products = [];

		WooProductAdapter::clearCache();
		WooProductDetector::clearCache();
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooProductAdapter::clearCache();
		WooProductDetector::clearCache();
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub the Woo-adjacent functions with sane defaults.
	 */
	private function stubWooDefaults(): void {
		Functions\when( 'wc_get_product' )->alias(
			function ( int $postId ): mixed {
				return $this->products[ $postId ] ?? false;
			}
		);

		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );

		Functions\when( 'get_option' )->alias(
			function ( string $key ): mixed {
				if ( 'woocommerce_dimension_unit' === $key ) {
					return 'cm';
				}

				if ( 'woocommerce_weight_unit' === $key ) {
					return 'kg';
				}

				return false;
			}
		);

		Functions\when( 'wp_get_post_terms' )->justReturn( [] );
	}

	/**
	 * Build a stocked simple product fake.
	 *
	 * @param int $id Product id.
	 * @return WooAdapterFakeProduct Fake.
	 */
	private function simpleFake( int $id ): WooAdapterFakeProduct {
		$fake                = new WooAdapterFakeProduct( $id );
		$fake->type          = 'simple';
		$fake->sku           = 'SKU-1';
		$fake->price         = '20.00';
		$fake->regularPrice  = '25.00';
		$fake->stockStatus   = 'instock';
		$fake->manageStock   = true;
		$fake->stockQuantity = 7;
		$fake->weight        = '1.5';
		$fake->length        = '10';
		$fake->width         = '5';
		$fake->height        = '2';
		$fake->imageId       = 11;
		$fake->gallery       = [ 12, 13 ];
		$fake->reviewCount   = 3;
		$fake->averageRating = '4.5';
		$fake->attributes    = [ 'pa_color' => new WooAdapterFakeAttribute( 'pa_color', [ 'Red', 'Blue' ] ) ];

		return $fake;
	}

	/**
	 * The frozen key contract holds exactly, in order.
	 */
	public function testFrozenKeyContract(): void {
		$this->stubWooDefaults();
		$this->products[101] = $this->simpleFake( 101 );

		Functions\when( 'wp_get_post_terms' )->justReturn( [ 'shirts' ] );

		$adapter = WooProductAdapter::from( 101 );

		$this->assertNotNull( $adapter );
		$this->assertSame( self::EXPECTED_KEYS, array_keys( $adapter->toArray() ) );
	}

	/**
	 * A simple product maps to the normalized shape.
	 */
	public function testSimpleShape(): void {
		$this->stubWooDefaults();
		$this->products[101] = $this->simpleFake( 101 );

		Functions\when( 'wp_get_post_terms' )->justReturn( [ 'shirts', 'sale' ] );

		$data = WooProductAdapter::from( 101 )->toArray();

		$this->assertSame( 101, $data['id'] );
		$this->assertSame( 'simple', $data['type'] );
		$this->assertSame( 'SKU-1', $data['sku'] );
		$this->assertSame( '20.00', $data['price'] );
		$this->assertSame( '25.00', $data['regular_price'] );
		$this->assertNull( $data['sale_price'] );
		$this->assertNull( $data['price_valid_from'] );
		$this->assertNull( $data['price_valid_to'] );
		$this->assertSame( 'USD', $data['currency'] );
		$this->assertSame( 'instock', $data['stock_status'] );
		$this->assertSame( 7, $data['stock_quantity'] );
		$this->assertFalse( $data['backorders_allowed'] );
		$this->assertSame( '1.5', $data['weight'] );
		$this->assertSame(
			[
				'length' => '10',
				'width'  => '5',
				'height' => '2',
				'unit'   => 'cm',
			],
			$data['dimensions']
		);
		$this->assertNull( $data['brand'] );
		$this->assertSame( [ 'shirts', 'sale' ], $data['categories'] );
		$this->assertSame( [ 11, 12, 13 ], $data['image_ids'] );
		$this->assertSame( 3, $data['review_count'] );
		$this->assertSame( 4.5, $data['rating_value'] );
		$this->assertSame( [ 'pa_color' => 'Red, Blue' ], $data['attributes'] );
		$this->assertSame( [], $data['variants'] );
	}

	/**
	 * A variable product resolves bounded per-variant rows only on demand.
	 */
	public function testVariableShape(): void {
		$this->stubWooDefaults();

		$parent           = new WooAdapterFakeProduct( 201 );
		$parent->type     = 'variable';
		$parent->price    = '10.00';
		$parent->children = [ 301, 302 ];

		$childA              = new WooAdapterFakeProduct( 301 );
		$childA->sku         = 'VAR-A';
		$childA->price       = '10.00';
		$childA->stockStatus = 'instock';
		$childA->imageId     = 31;

		$childB              = new WooAdapterFakeProduct( 302 );
		$childB->sku         = 'VAR-B';
		$childB->price       = '12.00';
		$childB->stockStatus = 'outofstock';
		$childB->imageId     = 0;

		$this->products[201] = $parent;
		$this->products[301] = $childA;
		$this->products[302] = $childB;

		$adapter = WooProductAdapter::from( 201 );

		$this->assertNotNull( $adapter );
		$this->assertSame( 0, $parent->childrenCalls );

		$variants = $adapter->getVariants();

		$this->assertSame( 1, $parent->childrenCalls );
		$this->assertCount( 2, $variants );
		$this->assertSame(
			[
				'id'    => 301,
				'sku'   => 'VAR-A',
				'price' => '10.00',
				'stock' => 'instock',
				'image' => 31,
			],
			$variants[0]
		);
		$this->assertSame(
			[
				'id'    => 302,
				'sku'   => 'VAR-B',
				'price' => '12.00',
				'stock' => 'outofstock',
				'image' => null,
			],
			$variants[1]
		);

		$adapter->getVariants();

		$this->assertSame( 1, $parent->childrenCalls );
	}

	/**
	 * Sixty children cap at the variant bound.
	 */
	public function testVariantsAreBounded(): void {
		$this->stubWooDefaults();

		$parent           = new WooAdapterFakeProduct( 202 );
		$parent->type     = 'variable';
		$parent->children = range( 1000, 1059 );

		$this->products[202] = $parent;

		foreach ( range( 1000, 1059 ) as $childId ) {
			$child              = new WooAdapterFakeProduct( $childId );
			$child->type        = 'variation';
			$child->price       = '9.99';
			$child->stockStatus = 'instock';

			$this->products[ $childId ] = $child;
		}

		$variants = WooProductAdapter::from( 202 )->getVariants();

		$this->assertCount( WooProductAdapter::MAX_VARIANTS, $variants );
	}

	/**
	 * Grouped and external products expose no variants.
	 */
	public function testGroupedAndExternalShapes(): void {
		$this->stubWooDefaults();

		$grouped           = new WooAdapterFakeProduct( 401 );
		$grouped->type     = 'grouped';
		$grouped->children = [ 402 ];

		$linked       = new WooAdapterFakeProduct( 402 );
		$linked->type = 'simple';

		$external        = new WooAdapterFakeProduct( 501 );
		$external->type  = 'external';
		$external->price = '';

		$this->products[401] = $grouped;
		$this->products[402] = $linked;
		$this->products[501] = $external;

		$groupedAdapter = WooProductAdapter::from( 401 );

		$this->assertNotNull( $groupedAdapter );
		$this->assertSame( 'grouped', $groupedAdapter->getType() );
		$this->assertSame( [], $groupedAdapter->getVariants() );
		$this->assertSame( 0, $grouped->childrenCalls );

		$externalAdapter = WooProductAdapter::from( 501 );

		$this->assertNotNull( $externalAdapter );
		$this->assertSame( 'external', $externalAdapter->getType() );
		$this->assertNull( $externalAdapter->getPrice() );
		$this->assertSame( [], $externalAdapter->getVariants() );
	}

	/**
	 * An expired sale keeps its price but yields no validity window.
	 */
	public function testExpiredSaleHasNoValidity(): void {
		$this->stubWooDefaults();

		$fake               = new WooAdapterFakeProduct( 601 );
		$fake->type         = 'simple';
		$fake->price        = '20.00';
		$fake->regularPrice = '20.00';
		$fake->salePrice    = '15.00';
		$fake->onSale       = false;
		$fake->saleFrom     = new WooAdapterFakeDate( '2026-01-01' );
		$fake->saleTo       = new WooAdapterFakeDate( '2026-02-01' );

		$this->products[601] = $fake;

		$data = WooProductAdapter::from( 601 )->toArray();

		$this->assertSame( '15.00', $data['sale_price'] );
		$this->assertNull( $data['price_valid_from'] );
		$this->assertNull( $data['price_valid_to'] );
	}

	/**
	 * An active sale with a real schedule exposes its window.
	 */
	public function testActiveSaleExposesRealSchedule(): void {
		$this->stubWooDefaults();

		$fake               = new WooAdapterFakeProduct( 602 );
		$fake->type         = 'simple';
		$fake->price        = '15.00';
		$fake->regularPrice = '20.00';
		$fake->salePrice    = '15.00';
		$fake->onSale       = true;
		$fake->saleFrom     = new \DateTimeImmutable( '2026-11-01' );
		$fake->saleTo       = new \DateTimeImmutable( '2026-12-31' );

		$this->products[602] = $fake;

		$data = WooProductAdapter::from( 602 )->toArray();

		$this->assertSame( '15.00', $data['sale_price'] );
		$this->assertSame( '2026-11-01', $data['price_valid_from'] );
		$this->assertSame( '2026-12-31', $data['price_valid_to'] );
	}

	/**
	 * Zero is a valid price while missing reads as null.
	 */
	public function testZeroVersusMissingPrice(): void {
		$this->stubWooDefaults();

		$zero               = new WooAdapterFakeProduct( 701 );
		$zero->price        = '0';
		$zero->regularPrice = '0.00';

		$missing               = new WooAdapterFakeProduct( 702 );
		$missing->price        = '';
		$missing->regularPrice = '';

		$this->products[701] = $zero;
		$this->products[702] = $missing;

		$zeroAdapter = WooProductAdapter::from( 701 );

		$this->assertNotNull( $zeroAdapter );
		$this->assertSame( '0', $zeroAdapter->getPrice() );
		$this->assertSame( '0.00', $zeroAdapter->getRegularPrice() );

		$missingAdapter = WooProductAdapter::from( 702 );

		$this->assertNotNull( $missingAdapter );
		$this->assertNull( $missingAdapter->getPrice() );
		$this->assertNull( $missingAdapter->getRegularPrice() );
	}

	/**
	 * Out-of-stock stays out-of-stock with a real zero quantity.
	 */
	public function testOutOfStock(): void {
		$this->stubWooDefaults();

		$fake                = new WooAdapterFakeProduct( 801 );
		$fake->stockStatus   = 'outofstock';
		$fake->manageStock   = true;
		$fake->stockQuantity = 0;

		$this->products[801] = $fake;

		$data = WooProductAdapter::from( 801 )->toArray();

		$this->assertSame( 'outofstock', $data['stock_status'] );
		$this->assertSame( 0, $data['stock_quantity'] );
	}

	/**
	 * Unmanaged stock reads as null quantity, never zero.
	 */
	public function testUnmanagedStockQuantityIsNull(): void {
		$this->stubWooDefaults();

		$fake                = new WooAdapterFakeProduct( 802 );
		$fake->manageStock   = false;
		$fake->stockQuantity = 5;

		$this->products[802] = $fake;

		$adapter = WooProductAdapter::from( 802 );

		$this->assertNotNull( $adapter );
		$this->assertNull( $adapter->getStockQuantity() );
	}

	/**
	 * Invalid identifiers stay inert without touching Woo.
	 */
	public function testInvalidIdentifiers(): void {
		$calls = 0;

		Functions\when( 'wc_get_product' )->alias(
			function () use ( &$calls ): bool {
				$calls++;

				return false;
			}
		);

		$this->assertNull( WooProductAdapter::from( 0 ) );
		$this->assertNull( WooProductAdapter::from( -5 ) );
		$this->assertSame( 0, $calls );
	}

	/**
	 * Absent Woo keeps the adapter and the detector inert.
	 *
	 * Brain Monkey shells persist once stubbed elsewhere in the suite,
	 * so this mirrors the absent path the guards take: Woo reports no
	 * product (core returns false for unknown ids) and the conditional
	 * tag reports false, while the WooCommerce class stays unloaded.
	 */
	public function testAbsentWooInertness(): void {
		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'is_product' )->justReturn( false );

		$this->assertNull( WooProductAdapter::from( 123 ) );
		$this->assertNull( WooProductAdapter::from( 999 ) );
		$this->assertFalse( WooProductDetector::isProduct() );
		$this->assertFalse( WooProductDetector::isWooAvailable() );
	}

	/**
	 * The detector wraps is_product with a per-request memo.
	 */
	public function testDetectorMemoizesIsProduct(): void {
		$calls = 0;

		Functions\when( 'is_product' )->alias(
			function () use ( &$calls ): bool {
				$calls++;

				return true;
			}
		);

		$this->assertTrue( WooProductDetector::isProduct() );
		$this->assertTrue( WooProductDetector::isProduct() );
		$this->assertSame( 1, $calls );
	}

	/**
	 * The adapter memoizes one instance per product id per request.
	 */
	public function testAdapterMemoizesPerRequest(): void {
		$this->stubWooDefaults();
		$this->products[901] = $this->simpleFake( 901 );

		$first  = WooProductAdapter::from( 901 );
		$second = WooProductAdapter::from( 901 );

		$this->assertNotNull( $first );
		$this->assertSame( $first, $second );

		WooProductAdapter::clearCache();

		$this->assertNotSame( $first, WooProductAdapter::from( 901 ) );
	}

	/**
	 * Gallery and categories resolve lazily, then memoize, and cap.
	 */
	public function testGalleryAndCategoriesAreLazyAndBounded(): void {
		$this->stubWooDefaults();

		$fake          = new WooAdapterFakeProduct( 1001 );
		$fake->imageId = 99;
		$fake->gallery = [ 99, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 0, -4 ];

		$this->products[1001] = $fake;

		$termCalls = 0;

		Functions\when( 'wp_get_post_terms' )->alias(
			function () use ( &$termCalls ): array {
				$termCalls++;

				return [ 'cat-a', '', 'cat-b' ];
			}
		);

		$adapter = WooProductAdapter::from( 1001, $fake );

		$this->assertNotNull( $adapter );
		$this->assertSame( 0, $fake->galleryCalls );
		$this->assertSame( 0, $termCalls );

		$images = $adapter->getImageIds();

		$this->assertSame( 1, $fake->galleryCalls );
		$this->assertCount( WooProductAdapter::MAX_IMAGES, $images );
		$this->assertSame( 99, $images[0] );

		$adapter->getImageIds();

		$this->assertSame( 1, $fake->galleryCalls );

		$categories = $adapter->getCategories();

		$this->assertSame( 1, $termCalls );
		$this->assertSame( [ 'cat-a', 'cat-b' ], $categories );

		$adapter->getCategories();

		$this->assertSame( 1, $termCalls );
	}

	/**
	 * Brand never fabricates, even with a brand-like attribute present.
	 */
	public function testBrandHasNoInference(): void {
		$this->stubWooDefaults();

		$fake             = new WooAdapterFakeProduct( 1101 );
		$fake->attributes = [ 'pa_brand' => 'AcmeX' ];

		$this->products[1101] = $fake;

		$adapter = WooProductAdapter::from( 1101 );

		$this->assertNotNull( $adapter );
		$this->assertNull( $adapter->getBrand() );
		$this->assertSame( [ 'pa_brand' => 'AcmeX' ], $adapter->getAttributes() );
	}

	/**
	 * An explicit brand accessor passes through untouched.
	 */
	public function testExplicitBrandPassesThrough(): void {
		$this->stubWooDefaults();

		$fake        = new WooAdapterFakeBrandedProduct( 1102 );
		$fake->brand = 'Acme';

		$adapter = WooProductAdapter::from( 1102, $fake );

		$this->assertNotNull( $adapter );
		$this->assertSame( 'Acme', $adapter->getBrand() );
	}

	/**
	 * Ratings validate the 0 to 5 range and need real reviews.
	 */
	public function testRatingValidation(): void {
		$this->stubWooDefaults();

		$range                = new WooAdapterFakeProduct( 1201 );
		$range->reviewCount   = 2;
		$range->averageRating = '7.5';

		$lonely                = new WooAdapterFakeProduct( 1202 );
		$lonely->reviewCount   = 0;
		$lonely->averageRating = '4.5';

		$valid                = new WooAdapterFakeProduct( 1203 );
		$valid->reviewCount   = 4;
		$valid->averageRating = '4.5';

		$this->products[1201] = $range;
		$this->products[1202] = $lonely;
		$this->products[1203] = $valid;

		$rangeAdapter = WooProductAdapter::from( 1201 );

		$this->assertNotNull( $rangeAdapter );
		$this->assertNull( $rangeAdapter->getRatingValue() );

		$lonelyAdapter = WooProductAdapter::from( 1202 );

		$this->assertNotNull( $lonelyAdapter );
		$this->assertSame( 0, $lonelyAdapter->getReviewCount() );
		$this->assertNull( $lonelyAdapter->getRatingValue() );

		$validAdapter = WooProductAdapter::from( 1203 );

		$this->assertNotNull( $validAdapter );
		$this->assertSame( 4.5, $validAdapter->getRatingValue() );
	}

	/**
	 * Currency and stock status validate before passing through.
	 */
	public function testCurrencyAndStockValidation(): void {
		$this->stubWooDefaults();

		$fake              = new WooAdapterFakeProduct( 1301 );
		$fake->stockStatus = 'mystery';

		$this->products[1301] = $fake;

		Functions\when( 'get_woocommerce_currency' )->justReturn( 'XX' );

		$adapter = WooProductAdapter::from( 1301 );

		$this->assertNotNull( $adapter );
		$this->assertNull( $adapter->getCurrency() );
		$this->assertNull( $adapter->getStockStatus() );
	}
}
