<?php
/**
 * WooShopResolver tests: shop page paper source (WO-005).
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooShopResolver;

/**
 * WooShopResolver Test.
 */
final class WooShopResolverTest extends TestCase {
	/**
	 * Titles by post id.
	 *
	 * @var array<int, string>
	 */
	private array $titles = [];

	/**
	 * Shop page id served by the stub.
	 *
	 * @var int
	 */
	private int $shopId = 0;

	/**
	 * Whether is_shop() reports the shop page.
	 *
	 * @var bool
	 */
	private bool $isShop = false;

	/**
	 * Queried object id for the fallback path.
	 *
	 * @var int
	 */
	private int $queriedId = 0;

	/**
	 * Whether wc_get_page_id is available in this test.
	 *
	 * @var bool
	 */
	private bool $withWcPageFn = true;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->titles       = [];
		$this->shopId       = 0;
		$this->isShop       = false;
		$this->queriedId    = 0;
		$this->withWcPageFn = true;

		WooGate::resetCache();
		WooShopResolver::resetCache();

		Functions\when( 'wc_get_page_id' )->alias( fn ( string $page ): int => $this->withWcPageFn && 'shop' === $page ? $this->shopId : 0 );
		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				return $fallback;
			}
		);
		Functions\when( 'is_shop' )->alias( fn (): bool => $this->isShop );
		Functions\when( 'get_queried_object_id' )->alias( fn (): int => $this->queriedId );
		Functions\when( 'get_the_title' )->alias(
			function ( int $postId ): string {
				return $this->titles[ $postId ] ?? '';
			}
		);
		Functions\when( 'get_permalink' )->alias(
			static fn ( int $postId ): string => 'https://example.com/?p=' . $postId
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooShopResolver::resetCache();
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Missing shop page reads as zero.
	 */
	public function test_missing_shop_reads_zero(): void {
		$this->assertSame( 0, WooShopResolver::shopPageId() );
	}

	/**
	 * Shop page id resolves through wc_get_page_id only.
	 */
	public function test_shop_page_id_resolves(): void {
		$this->shopId = 9;

		WooShopResolver::resetCache();

		$this->assertSame( 9, WooShopResolver::shopPageId() );
	}

	/**
	 * The shop conditional decides the shop page when available.
	 */
	public function test_is_shop_prefers_conditional(): void {
		$this->shopId = 9;

		WooShopResolver::resetCache();

		$this->assertFalse( WooShopResolver::isShopPage() );

		$this->isShop = true;

		$this->assertTrue( WooShopResolver::isShopPage() );
	}

	/**
	 * Products trail through the shop crumb with label and URL.
	 */
	public function test_product_gets_shop_crumb(): void {
		$this->shopId    = 9;
		$this->titles[9] = 'Shop';

		WooShopResolver::resetCache();

		$crumb = WooShopResolver::shopCrumb(
			[
				'id'     => 21,
				'type'   => 'product',
				'title'  => 'Widget',
				'parent' => 0,
			]
		);

		$this->assertSame(
			[
				'label' => 'Shop',
				'url'   => 'https://example.com/?p=9',
			],
			$crumb
		);
	}

	/**
	 * Non-products and missing shops get no crumb.
	 */
	public function test_non_product_gets_no_crumb(): void {
		$this->shopId = 9;

		WooShopResolver::resetCache();

		$this->assertNull(
			WooShopResolver::shopCrumb(
				[
					'id'     => 22,
					'type'   => 'post',
					'title'  => 'News',
					'parent' => 0,
				]
			)
		);

		$this->shopId = 0;

		WooShopResolver::resetCache();

		$this->assertNull(
			WooShopResolver::shopCrumb(
				[
					'id'     => 21,
					'type'   => 'product',
					'title'  => 'Widget',
					'parent' => 0,
				]
			)
		);
	}

	/**
	 * A closed gate yields no crumb.
	 */
	public function test_closed_gate_yields_no_crumb(): void {
		$this->shopId    = 9;
		$this->titles[9] = 'Shop';

		WooShopResolver::resetCache();
		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			static fn ( string $key, mixed $fallback = false ): mixed => $fallback
		);

		WooGate::resetCache();

		$this->assertNull(
			WooShopResolver::shopCrumb(
				[
					'id'     => 21,
					'type'   => 'product',
					'title'  => 'Widget',
					'parent' => 0,
				]
			)
		);
	}
}
