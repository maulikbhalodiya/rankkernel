<?php
/**
 * WooTemplates tests: product templates and short description fallback.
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
use RankKernel\Modules\WooCommerce\WooProductDetector;
use RankKernel\Modules\WooCommerce\WooSettings;
use RankKernel\Modules\WooCommerce\WooShopResolver;
use RankKernel\Modules\WooCommerce\WooTemplates;

/**
 * WooTemplates Test.
 */
final class WooTemplatesTest extends TestCase {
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
	 * Stored WooCommerce settings option.
	 *
	 * @var array<string, mixed>
	 */
	private array $wooOption = [];

	/**
	 * Current shop page id for the is_shop stub.
	 *
	 * @var int
	 */
	private int $shopId = 0;

	/**
	 * Whether the current request is the shop page.
	 *
	 * @var bool
	 */
	private bool $isShop = false;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->postTypes = [];
		$this->excerpts  = [];
		$this->wooOption = [];
		$this->shopId    = 0;
		$this->isShop    = false;

		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooProductDetector::clearCache();
		WooShopResolver::resetCache();
		WooTemplates::setSettings( null );

		Functions\when( 'is_product' )->justReturn( true );
		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				if ( 'rankkernel_woocommerce' === $key ) {
					return $this->wooOption;
				}

				if ( 'woocommerce_shop_page_id' === $key ) {
					return $this->shopId;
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
		Functions\when( 'is_shop' )->alias( fn (): bool => $this->isShop );
		Functions\when( 'get_queried_object_id' )->alias( fn (): int => 0 );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooProductDetector::clearCache();
		WooShopResolver::resetCache();
		WooTemplates::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Product title template defaults to title plus site name.
	 */
	public function test_product_title_template_default(): void {
		$this->postTypes[11] = 'product';

		$this->assertSame( '%%title%% %%sep%% %%sitename%%', WooTemplates::titleTemplate( 11 ) );
	}

	/**
	 * Product description template defaults to the short description token.
	 */
	public function test_product_description_template_defaults_to_shortdesc(): void {
		$this->postTypes[11] = 'product';

		$this->assertSame( '%%wc_shortdesc%%', WooTemplates::descriptionTemplate( 11 ) );
	}

	/**
	 * Non-products get no product template.
	 */
	public function test_non_product_gets_no_product_template(): void {
		$this->postTypes[12] = 'post';

		$this->assertSame( '', WooTemplates::titleTemplate( 12 ) );
		$this->assertSame( '', WooTemplates::descriptionTemplate( 12 ) );
		$this->assertSame( '', WooTemplates::fallbackDescription( 12 ) );
	}

	/**
	 * Short description reads the excerpt, stripped and trimmed.
	 */
	public function test_short_description_from_excerpt(): void {
		$this->postTypes[13] = 'product';
		$this->excerpts[13]  = '  <b>Fine</b> widget  for sale. ';

		$this->assertSame( 'Fine widget for sale.', WooTemplates::shortDescription( 13 ) );
	}

	/**
	 * Missing short description reads as empty, never invented.
	 */
	public function test_missing_short_description_is_empty(): void {
		$this->postTypes[14] = 'product';

		$this->assertSame( '', WooTemplates::shortDescription( 14 ) );
		$this->assertSame( '', WooTemplates::fallbackDescription( 14 ) );
	}

	/**
	 * Overlong short descriptions cap on a word boundary.
	 */
	public function test_short_description_caps(): void {
		$this->postTypes[15] = 'product';
		$this->excerpts[15]  = str_repeat( 'word ', 200 );

		$short = WooTemplates::shortDescription( 15 );

		$this->assertLessThanOrEqual( WooTemplates::MAX_SHORTDESC_LENGTH, strlen( $short ) );
		$this->assertStringEndsNotWith( ' ', $short );
	}

	/**
	 * Shop title template resolves only on the shop page.
	 */
	public function test_shop_title_template_only_on_shop(): void {
		$this->assertSame( '', WooTemplates::shopTitleTemplate() );

		$this->isShop = true;

		$this->assertSame( '%%title%% %%sep%% %%sitename%%', WooTemplates::shopTitleTemplate() );
	}

	/**
	 * Stored settings override the defaults.
	 */
	public function test_stored_template_override(): void {
		$this->postTypes[16] = 'product';
		$this->wooOption     = [ 'product_title_template' => '%%title%% | Buy' ];

		$this->assertSame( '%%title%% | Buy', WooTemplates::titleTemplate( 16 ) );
	}

	/**
	 * A closed gate returns empty templates.
	 */
	public function test_closed_gate_returns_empty(): void {
		$this->postTypes[17] = 'product';
		$this->excerpts[17]  = 'Short.';

		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			static fn ( string $key, mixed $fallback = false ): mixed => $fallback
		);

		WooGate::resetCache();

		$this->assertSame( '', WooTemplates::titleTemplate( 17 ) );
		$this->assertSame( '', WooTemplates::fallbackDescription( 17 ) );
	}
}
