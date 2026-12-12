<?php
/**
 * TagsReplacer wc_* branch tests: resolved when open, stripped when closed.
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
use RankKernel\Modules\Metadata\PrimaryTerm;
use RankKernel\Modules\Metadata\TagsReplacer;
use RankKernel\Modules\WooCommerce\WooBrandTaxonomy;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Modules\WooCommerce\WooProductDetector;
use RankKernel\Modules\WooCommerce\WooShopResolver;
use RankKernel\Modules\WooCommerce\WooTemplates;
use RankKernel\Settings\SettingsStore;
use RankKernel\Tests\Unit\Support\WooAdapterFakeProduct;
use WP_Query;

/**
 * WooTagsReplacerBranch Test.
 */
final class WooTagsReplacerBranchTest extends TestCase {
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
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->products   = [];
		$this->wooEnabled = true;

		PrimaryTerm::resetCache();
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooBrandTaxonomy::resetCache();
		WooProductDetector::clearCache();
		WooShopResolver::resetCache();
		WooTemplates::setSettings( null );

		Functions\when( 'is_product' )->justReturn( true );
		Functions\when( 'wc_get_product' )->alias(
			function ( int $postId ): mixed {
				return $this->products[ $postId ] ?? false;
			}
		);
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_term' )->justReturn( null );
		Functions\when( 'get_the_terms' )->justReturn( [] );
		Functions\when( '__' )->alias( static fn ( string $v, string $d = '' ): string => $v ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress __ signature.
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'esc_url_raw' )->alias( static fn ( string $v ): string => filter_var( $v, FILTER_SANITIZE_URL ) ? filter_var( $v, FILTER_SANITIZE_URL ) : '' );
		Functions\when( 'absint' )->alias( static fn ( mixed $v ): int => abs( (int) $v ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $s ): string => strip_tags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return $this->wooEnabled ? [ 'woocommerce' ] : [];
				}

				if ( 'rankkernel_settings' === $key ) {
					return SettingsStore::defaults();
				}

				return $fallback;
			}
		);
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'get_the_title' )->justReturn( 'My Title' );
		Functions\when( 'get_the_excerpt' )->justReturn( 'Excerpt here' );
		Functions\when( 'get_post_field' )->alias(
			static function ( string $field, int $postId ): mixed {
				if ( 'post_excerpt' === $field && 81 === $postId ) {
					return 'Short desc.';
				}

				return '';
			}
		);
		Functions\when( 'get_the_date' )->justReturn( '2026-01-01' );
		Functions\when( 'get_the_author' )->justReturn( 'Author' );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'date_i18n' )->justReturn( 'January 1, 2026' );
		Functions\when( 'get_post_type' )->alias( static fn ( int $postId ): string|false => 81 === $postId ? 'product' : false );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );
		Functions\when( 'wp_get_post_terms' )->justReturn( [] );
		Functions\when( 'taxonomy_exists' )->justReturn( false );
		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		PrimaryTerm::resetCache();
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
	 * Make a singular product context for id 81.
	 *
	 * @return Context The result.
	 */
	private function productContext(): Context {
		$q = Mockery::mock( WP_Query::class );
		$q->shouldReceive( 'is_singular' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( 81 )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );

		return new Context( $q, new SettingsStore() );
	}

	/**
	 * Product tokens resolve on products when the gate is open.
	 */
	public function test_wc_tokens_resolve_when_open(): void {
		$fake               = new WooAdapterFakeProduct( 81 );
		$fake->type         = 'simple';
		$fake->price        = '15.00';
		$fake->regularPrice = '20.00';
		$fake->salePrice    = '15.00';
		$fake->onSale       = true;
		$fake->sku          = 'SKU-81';

		$this->products[81] = $fake;

		$replacer = new TagsReplacer();

		$this->assertSame( 'Buy 15.00 SKU-81', $replacer->replace( $this->productContext(), 'Buy %%wc_price%% %%wc_sku%%', 'title' ) );
		$this->assertSame( 'Short desc.', $replacer->replace( $this->productContext(), '%%wc_shortdesc%%', 'desc' ) );
	}

	/**
	 * Product tokens strip to empty when the gate is closed.
	 */
	public function test_wc_tokens_strip_when_closed(): void {
		$this->wooEnabled = false;

		WooGate::resetCache();

		$this->assertSame( 'Buy  ', ( new TagsReplacer() )->replace( $this->productContext(), 'Buy %%wc_price%% %%wc_sku%%', 'title' ) );
	}

	/**
	 * Core tokens keep resolving alongside wc_* tokens.
	 */
	public function test_core_tokens_unaffected(): void {
		$fake        = new WooAdapterFakeProduct( 81 );
		$fake->type  = 'simple';
		$fake->price = '15.00';

		$this->products[81] = $fake;

		$this->assertSame( 'My Title: 15.00', ( new TagsReplacer() )->replace( $this->productContext(), '%%title%%: %%wc_price%%', 'title' ) );
	}

	/**
	 * Woo tokens never leak on non-product contexts, even with data present.
	 */
	public function test_wc_tokens_empty_on_non_product_context(): void {
		$fake        = new WooAdapterFakeProduct( 81 );
		$fake->type  = 'simple';
		$fake->price = '15.00';

		$this->products[81] = $fake;

		Functions\when( 'get_post_type' )->alias( static fn ( int $postId ): string|false => 'post' ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub forces a non-product type for every id.

		WooGate::resetCache();

		$this->assertSame( '', ( new TagsReplacer() )->replace( $this->productContext(), '%%wc_price%%', 'non_product_price' ) );
		$this->assertSame( 'X  Y', ( new TagsReplacer() )->replace( $this->productContext(), 'X %%wc_sku%% Y', 'non_product_sku' ) );
	}

	/**
	 * Woo tokens resolve empty with missing data, never leaking syntax.
	 */
	public function test_wc_tokens_empty_with_missing_data(): void {
		$this->products[81] = false;

		$this->assertSame( '', ( new TagsReplacer() )->replace( $this->productContext(), '%%wc_price%%', 'missing_price' ) );
		$this->assertSame( '', ( new TagsReplacer() )->replace( $this->productContext(), '%%WC_SKU%%', 'missing_sku_case' ) );
		$this->assertSame( 'A  B', ( new TagsReplacer() )->replace( $this->productContext(), 'A %%unknown123%% B', 'missing_unknown' ) );
	}

	/**
	 * Woo tokens resolve empty when the product adapter is missing.
	 *
	 * Covers the Woo deactivated and missing data shapes: no adapter means
	 * no value, and the token shape never leaks into generated output.
	 */
	public function test_wc_tokens_empty_with_missing_product_adapter(): void {
		$this->products[81] = false;

		Functions\when( 'wc_get_product' )->justReturn( false );

		WooGate::resetCache();
		WooProductAdapter::clearCache();

		$this->assertSame( '', ( new TagsReplacer() )->replace( $this->productContext(), '%%wc_shortdesc%%', 'deactivated_shortdesc' ) );
	}
}
