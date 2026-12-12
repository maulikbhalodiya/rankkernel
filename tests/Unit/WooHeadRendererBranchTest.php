<?php
/**
 * HeadRenderer WooCommerce branch tests: robots, short description, product block.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\Metadata\Context;
use RankKernel\Modules\Metadata\HeadRenderer;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooGenerator;
use RankKernel\Modules\WooCommerce\WooOgProduct;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Modules\WooCommerce\WooProductDetector;
use RankKernel\Modules\WooCommerce\WooRobotsRules;
use RankKernel\Modules\WooCommerce\WooShopResolver;
use RankKernel\Modules\WooCommerce\WooSitemapRules;
use RankKernel\Modules\WooCommerce\WooTaxonomyDefaults;
use RankKernel\Modules\WooCommerce\WooTemplates;
use RankKernel\Settings\SettingsStore;
use RankKernel\Tests\Unit\Support\WooAdapterFakeProduct;
use WP_Query;

/**
 * WooHeadRendererBranch Test.
 */
final class WooHeadRendererBranchTest extends TestCase {
	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * Products served by the wc_get_product stub, keyed by id.
	 *
	 * @var array<int, object|false>
	 */
	private array $products = [];

	/**
	 * Whether the WooCommerce module reads as enabled.
	 *
	 * @var bool
	 */
	private bool $wooEnabled = true;

	/**
	 * Whether is_cart() reports a cart page.
	 *
	 * @var bool
	 */
	private bool $isCart = false;

	/**
	 * Settings overrides for rankkernel_settings.
	 *
	 * @var array<string, mixed>
	 */
	private array $settingsOverrides = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->products          = [];
		$this->wooEnabled        = true;
		$this->isCart            = false;
		$this->settingsOverrides = [];

		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooProductDetector::clearCache();
		WooShopResolver::resetCache();
		WooRobotsRules::setSettings( null );
		WooSitemapRules::setSettings( null );
		WooTaxonomyDefaults::setSettings( null );
		WooTemplates::setSettings( null );
		WooOgProduct::setSettings( null );
		WooGenerator::setSettings( null );

		$fake               = new WooAdapterFakeProduct( 81 );
		$fake->type         = 'simple';
		$fake->price        = '15.00';
		$fake->regularPrice = '20.00';
		$fake->salePrice    = '15.00';
		$fake->onSale       = true;
		$fake->stockStatus  = 'instock';
		$fake->sku          = 'SKU-81';

		$this->products[81] = $fake;

		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'esc_url_raw' )->alias( static fn ( string $v ): string => filter_var( $v, FILTER_SANITIZE_URL ) ? filter_var( $v, FILTER_SANITIZE_URL ) : '' );
		Functions\when( 'absint' )->alias( static fn ( mixed $v ): int => abs( (int) $v ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $s ): string => strip_tags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'esc_attr' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_url' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'is_wp_error' )->alias( static fn ( mixed $v ): bool => $v instanceof \WP_Error );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'get_term_field' )->justReturn( '' );
		Functions\when( 'get_post_type' )->alias( static fn ( int $postId ): string|false => 81 === $postId ? 'product' : false );
		Functions\when( 'is_product' )->justReturn( true );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'wc_get_product' )->alias(
			function ( int $postId ): mixed {
				return $this->products[ $postId ] ?? false;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return $this->wooEnabled ? [ 'woocommerce' ] : [];
				}

				if ( 'rankkernel_settings' === $key ) {
					return array_merge( SettingsStore::defaults(), $this->settingsOverrides );
				}

				return $fallback;
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_term_meta' )->justReturn( [] );
		Functions\when( 'get_the_title' )->alias( static fn ( int $postId ): string => 81 === $postId ? 'Widget' : '' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->alias(
			static function ( string $field, int $postId ): mixed {
				if ( 'post_excerpt' === $field && 81 === $postId ) {
					return 'Short desc here.';
				}

				return '';
			}
		);
		Functions\when( 'get_permalink' )->alias( static fn ( int $postId ): string => 'https://example.com/?p=' . $postId );
		Functions\when( 'home_url' )->alias( static fn ( string $path = '' ): string => 'https://example.com' . $path );
		Functions\when( 'get_bloginfo' )->alias(
			static function ( string $show = '' ): string {
				if ( 'description' === $show ) {
					return '';
				}

				return 'My Site';
			}
		);
		Functions\when( 'get_the_date' )->justReturn( '2026-01-01T00:00:00+00:00' );
		Functions\when( 'get_the_modified_date' )->justReturn( '2026-02-01T00:00:00+00:00' );
		Functions\when( 'get_the_author' )->justReturn( '' );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_author_posts_url' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'date_i18n' )->justReturn( 'Jan 1, 2026' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( false );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		Functions\when( 'wp_get_post_terms' )->justReturn( [] );
		Functions\when( 'taxonomy_exists' )->justReturn( false );
		Functions\when( 'is_cart' )->alias( fn (): bool => $this->isCart );
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_account_page' )->justReturn( false );
		Functions\when( 'is_shop' )->justReturn( false );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );
		Functions\when( 'do_action' )->justReturn( null );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooProductDetector::clearCache();
		WooShopResolver::resetCache();
		WooRobotsRules::setSettings( null );
		WooSitemapRules::setSettings( null );
		WooTaxonomyDefaults::setSettings( null );
		WooTemplates::setSettings( null );
		WooOgProduct::setSettings( null );
		WooGenerator::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a singular product context for id 81.
	 *
	 * @return array{Context, SettingsStore} Context and settings.
	 */
	private function productContext(): array {
		$q = Mockery::mock( WP_Query::class );
		$q->shouldReceive( 'is_singular' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_author' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_date' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_post_type_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( 81 )->byDefault();
		$q->shouldReceive( 'get_queried_object' )->andReturn( (object) [ 'ID' => 81 ] )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		$settings = new SettingsStore();

		return [ new Context( $q, $settings ), $settings ];
	}

	/**
	 * Render head output for a context.
	 *
	 * @param Context       $ctx      Context.
	 * @param SettingsStore $settings Settings store.
	 * @return string Output.
	 */
	private function renderHead( Context $ctx, SettingsStore $settings ): string {
		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();

		return (string) ob_get_clean();
	}

	/**
	 * Product description falls back to the short description in head output.
	 */
	public function test_product_description_falls_back_to_shortdesc(): void {
		$this->settingsOverrides = [ 'description_template' => '' ];

		[ $ctx, $settings ] = $this->productContext();

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta name="description" content="Short desc here." />', $out );
	}

	/**
	 * Product head output carries the SKU, price and availability block.
	 */
	public function test_product_head_carries_og_product_block(): void {
		[ $ctx, $settings ] = $this->productContext();

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta property="product:price:amount" content="15.00" />', $out );
		$this->assertStringContainsString( '<meta property="product:availability" content="in stock" />', $out );
		$this->assertStringContainsString( '<meta property="product:retailer_item_id" content="SKU-81" />', $out );
		$this->assertStringNotContainsString( 'name="generator"', $out );
	}

	/**
	 * Product pages use the product vertical og:type, not article.
	 *
	 * The product:* block (WO-009) belongs to og:type product
	 * (Shopify/Etsy convention, Pinterest requires product), so the
	 * default type on a gated product page is product while every other
	 * tag stays identical.
	 */
	public function test_product_page_uses_product_og_type(): void {
		[ $ctx, $settings ] = $this->productContext();

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta property="og:type" content="product" />', $out );
		$this->assertStringNotContainsString( 'og:type" content="article"', $out );
		$this->assertStringContainsString( '<meta property="product:price:amount" content="15.00" />', $out );
		$this->assertStringContainsString( '<meta property="product:availability" content="in stock" />', $out );
		$this->assertStringContainsString( '<meta property="product:retailer_item_id" content="SKU-81" />', $out );
	}

	/**
	 * Product pages emit no article:* tags alongside the product block.
	 */
	public function test_product_page_emits_no_article_tags(): void {
		[ $ctx, $settings ] = $this->productContext();

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringNotContainsString( 'article:published_time', $out );
		$this->assertStringNotContainsString( 'article:modified_time', $out );
		$this->assertStringNotContainsString( 'article:author', $out );
	}

	/**
	 * A closed gate keeps the legacy article type on product pages.
	 */
	public function test_closed_gate_keeps_article_og_type_on_product(): void {
		$this->wooEnabled = false;

		WooGate::resetCache();

		[ $ctx, $settings ] = $this->productContext();

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta property="og:type" content="article" />', $out );
		$this->assertStringNotContainsString( 'og:type" content="product"', $out );
	}

	/**
	 * Cart pages noindex through the robots filter, merge-only.
	 */
	public function test_cart_noindexes_through_filter_robots(): void {
		$this->isCart = true;

		[ $ctx, $settings ] = $this->productContext();

		$renderer = new HeadRenderer( $settings, null, $ctx );
		$robots   = $renderer->filterRobots( [] );

		$this->assertTrue( $robots['noindex'] );

		$this->isCart = false;

		$renderer = new HeadRenderer( $settings, null, $ctx );

		$this->assertArrayNotHasKey( 'noindex', $renderer->filterRobots( [] ) );
	}

	/**
	 * A closed gate renders no WooCommerce product block.
	 *
	 * The description itself may still resolve through the core excerpt
	 * fallback, which reads the same post excerpt; only the WooCommerce
	 * owned product tags must be absent.
	 */
	public function test_closed_gate_renders_no_woo_output(): void {
		$this->wooEnabled        = false;
		$this->settingsOverrides = [ 'description_template' => '' ];

		WooGate::resetCache();

		[ $ctx, $settings ] = $this->productContext();

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringNotContainsString( 'product:price:amount', $out );
		$this->assertStringNotContainsString( 'product:availability', $out );
		$this->assertStringNotContainsString( 'product:retailer_item_id', $out );
	}

	/**
	 * A closed gate falls back to the generic title path.
	 *
	 * A stored product template holding wc_* tokens must never render Buy
	 * for artifacts while the module is disabled: the closed gate skips
	 * the product template branch entirely, stored templates and meta
	 * stay untouched, and the generic title wins.
	 */
	public function test_closed_gate_falls_back_to_generic_title(): void {
		$this->wooEnabled = false;

		WooGate::resetCache();
		WooTemplates::setSettings( null );

		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [];
				}

				if ( 'rankkernel_settings' === $key ) {
					return array_merge( SettingsStore::defaults(), $this->settingsOverrides );
				}

				if ( 'rankkernel_woocommerce' === $key ) {
					return [ 'product_title_template' => 'Buy %%title%% for %%wc_price%%' ];
				}

				return $fallback;
			}
		);

		WooGate::resetCache();

		[ $ctx, $settings ] = $this->productContext();

		$renderer = new HeadRenderer( $settings, null, $ctx );
		$title    = $renderer->title( 'Fallback' );

		$this->assertStringNotContainsString( 'Buy', (string) $title );
		$this->assertSame( 'Widget – My Site', (string) $title );
	}
}
