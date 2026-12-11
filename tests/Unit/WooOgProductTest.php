<?php
/**
 * WooOgProduct tests: price, availability, SKU and gated gallery.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooOgProduct;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Tests\Unit\Support\WooAdapterFakeProduct;

/**
 * WooOgProduct Test.
 */
final class WooOgProductTest extends TestCase {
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
	 * Stored WooCommerce settings option.
	 *
	 * @var array<string, mixed>
	 */
	private array $wooOption = [];

	/**
	 * Attachment large URLs by id.
	 *
	 * @var array<int, string>
	 */
	private array $attachments = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->products    = [];
		$this->postTypes   = [];
		$this->wooOption   = [];
		$this->attachments = [];

		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooOgProduct::setSettings( null );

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
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		Functions\when( 'wp_get_post_terms' )->justReturn( [] );
		Functions\when( 'wp_get_attachment_image_url' )->alias(
			function ( int $attachmentId, string $size = '' ): string|false {
				unset( $size );

				return $this->attachments[ $attachmentId ] ?? false;
			}
		);
		Functions\when( 'esc_attr' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_url' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooOgProduct::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a context double.
	 *
	 * @param string $type Queried type.
	 * @param int    $id   Queried id.
	 * @return object Context double.
	 */
	private function context( string $type, int $id ): object {
		return new class( $type, $id ) {
			/**
			 * Constructor.
			 *
			 * @param string $type Queried type.
			 * @param int    $id   Queried id.
			 */
			public function __construct( private readonly string $type, private readonly int $id ) {
			}

			/**
			 * Queried type.
			 *
			 * @return string The result.
			 */
			public function queriedType(): string {
				return $this->type;
			}

			/**
			 * Queried id.
			 *
			 * @return int The result.
			 */
			public function queriedId(): int {
				return $this->id;
			}
		};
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
	 * Availability maps known statuses only.
	 */
	public function test_availability_mapping(): void {
		$this->assertSame( 'in stock', WooOgProduct::availabilityFor( 'instock' ) );
		$this->assertSame( 'out of stock', WooOgProduct::availabilityFor( 'outofstock' ) );
		$this->assertSame( 'available for order', WooOgProduct::availabilityFor( 'onbackorder' ) );
		$this->assertNull( WooOgProduct::availabilityFor( 'mystery' ) );
		$this->assertNull( WooOgProduct::availabilityFor( null ) );
	}

	/**
	 * Product block emits price, currency, availability and SKU.
	 */
	public function test_product_block_emits_all_lines(): void {
		$fake               = $this->simple( 61 );
		$fake->price        = '15.00';
		$fake->regularPrice = '20.00';
		$fake->salePrice    = '15.00';
		$fake->onSale       = true;
		$fake->stockStatus  = 'instock';
		$fake->sku          = 'SKU-OG';

		$out = $this->capture(
			function (): void {
				WooOgProduct::render( $this->context( 'post', 61 ) );
			}
		);

		$this->assertStringContainsString( '<meta property="product:price:amount" content="15.00" />', $out );
		$this->assertStringContainsString( '<meta property="product:price:currency" content="USD" />', $out );
		$this->assertStringContainsString( '<meta property="product:availability" content="in stock" />', $out );
		$this->assertStringContainsString( '<meta property="product:retailer_item_id" content="SKU-OG" />', $out );
		$this->assertStringNotContainsString( 'og:type', $out );
	}

	/**
	 * Unknown stock and missing price omit their lines, never invent.
	 */
	public function test_unknown_values_omit_lines(): void {
		$fake = $this->simple( 62 );

		$out = $this->capture(
			function (): void {
				WooOgProduct::render( $this->context( 'post', 62 ) );
			}
		);

		$this->assertStringNotContainsString( 'product:price:amount', $out );
		$this->assertStringNotContainsString( 'product:availability', $out );
	}

	/**
	 * Non-products render nothing.
	 */
	public function test_non_product_renders_nothing(): void {
		$this->postTypes[63] = 'post';

		$out = $this->capture(
			function (): void {
				WooOgProduct::render( $this->context( 'post', 63 ) );
			}
		);

		$this->assertSame( '', $out );
	}

	/**
	 * Gallery stays off unless explicitly enabled, then caps.
	 */
	public function test_gallery_gated_and_capped(): void {
		$fake          = $this->simple( 64 );
		$fake->price   = '9.99';
		$fake->imageId = 81;
		$fake->gallery = [ 82, 83, 84, 85, 86 ];

		foreach ( [ 81, 82, 83, 84, 85, 86 ] as $id ) {
			$this->attachments[ $id ] = 'https://example.com/img-' . $id . '.jpg';
		}

		$off = $this->capture(
			function (): void {
				WooOgProduct::render( $this->context( 'post', 64 ) );
			}
		);

		$this->assertStringNotContainsString( 'og:image', $off );

		$this->wooOption = [ 'og_gallery' => true ];

		WooOgProduct::setSettings( null );

		$on = $this->capture(
			function (): void {
				WooOgProduct::render( $this->context( 'post', 64 ) );
			}
		);

		$this->assertSame( WooOgProduct::MAX_GALLERY_IMAGES, substr_count( $on, '<meta property="og:image"' ) );
		$this->assertStringNotContainsString( 'img-81.jpg', $on );
	}

	/**
	 * The price toggle off drops price and availability but keeps the SKU.
	 */
	public function test_slack_price_off_keeps_sku(): void {
		$fake              = $this->simple( 65 );
		$fake->price       = '9.99';
		$fake->stockStatus = 'instock';
		$fake->sku         = 'SKU-SLACK';

		$this->wooOption = [ 'slack_price' => false ];

		$out = $this->capture(
			function (): void {
				WooOgProduct::render( $this->context( 'post', 65 ) );
			}
		);

		$this->assertStringNotContainsString( 'product:price:amount', $out );
		$this->assertStringNotContainsString( 'product:availability', $out );
		$this->assertStringContainsString( 'product:retailer_item_id', $out );
	}
}
