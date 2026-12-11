<?php
/**
 * WooTaxonomyDefaults tests: category snippet defaults and brand sitemap toggle.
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
use RankKernel\Modules\WooCommerce\WooTaxonomyDefaults;

/**
 * WooTaxonomyDefaults Test.
 */
final class WooTaxonomyDefaultsTest extends TestCase {
	/**
	 * Stored WooCommerce settings option.
	 *
	 * @var array<string, mixed>
	 */
	private array $wooOption = [];

	/**
	 * Registered taxonomies.
	 *
	 * @var string[]
	 */
	private array $registered = [];

	/**
	 * Term descriptions by id.
	 *
	 * @var array<int, string>
	 */
	private array $termDescs = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->wooOption  = [];
		$this->registered = [];
		$this->termDescs  = [];

		WooGate::resetCache();
		WooBrandTaxonomy::resetCache();
		WooBrandTaxonomy::setSettings( null );
		WooTaxonomyDefaults::setSettings( null );

		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				if ( 'rankkernel_woocommerce' === $key ) {
					return $this->wooOption;
				}

				return $fallback;
			}
		);
		Functions\when( 'taxonomy_exists' )->alias( fn ( string $tax ): bool => in_array( $tax, $this->registered, true ) );
		Functions\when( 'get_term_field' )->alias(
			function ( string $field, int $termId ): mixed {
				if ( 'description' === $field ) {
					return $this->termDescs[ $termId ] ?? '';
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
		WooBrandTaxonomy::resetCache();
		WooBrandTaxonomy::setSettings( null );
		WooTaxonomyDefaults::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Product catalog taxonomies are recognised.
	 */
	public function test_product_taxonomies_recognised(): void {
		$this->assertTrue( WooTaxonomyDefaults::isProductTaxonomy( 'product_cat' ) );
		$this->assertTrue( WooTaxonomyDefaults::isProductTaxonomy( 'product_tag' ) );
		$this->assertFalse( WooTaxonomyDefaults::isProductTaxonomy( 'category' ) );
	}

	/**
	 * Category title defaults to title plus site name.
	 */
	public function test_category_title_default(): void {
		$this->assertSame( '%%title%% %%sep%% %%sitename%%', WooTaxonomyDefaults::titleTemplate( 'product_cat' ) );
		$this->assertSame( '', WooTaxonomyDefaults::titleTemplate( 'category' ) );
	}

	/**
	 * Category description defaults to empty: native term description wins.
	 */
	public function test_category_description_defaults_empty(): void {
		$this->assertSame( '', WooTaxonomyDefaults::descriptionTemplate( 'product_tag' ) );
		$this->assertSame( '', WooTaxonomyDefaults::descriptionTemplate( 'post_tag' ) );
	}

	/**
	 * Stored category templates override the defaults.
	 */
	public function test_stored_category_templates(): void {
		$this->wooOption = [
			'category_title_template'       => 'Shop %%title%%',
			'category_description_template' => 'Buy %%title%%',
		];

		$this->assertSame( 'Shop %%title%%', WooTaxonomyDefaults::titleTemplate( 'product_cat' ) );
		$this->assertSame( 'Buy %%title%%', WooTaxonomyDefaults::descriptionTemplate( 'product_tag' ) );
	}

	/**
	 * Term description returns the native description, never invented text.
	 */
	public function test_term_description_native_only(): void {
		$this->termDescs[21] = '<p>Summer <b>sale</b> picks.</p>';

		$this->assertSame( 'Summer sale picks.', WooTaxonomyDefaults::termDescription( 21 ) );
		$this->assertSame( '', WooTaxonomyDefaults::termDescription( 22 ) );
		$this->assertSame( '', WooTaxonomyDefaults::termDescription( 0 ) );
	}

	/**
	 * Brand sitemap on keeps every taxonomy set.
	 */
	public function test_brand_sitemap_on_keeps_sets(): void {
		$this->registered = [ 'product_brand' ];

		WooBrandTaxonomy::resetCache();

		$sets = [ 'product_cat', 'product_brand' ];

		$this->assertSame( $sets, WooTaxonomyDefaults::filterSitemapTaxonomies( $sets ) );
	}

	/**
	 * Brand sitemap off drops only the brand taxonomy.
	 */
	public function test_brand_sitemap_off_drops_brand(): void {
		$this->registered = [ 'product_brand' ];
		$this->wooOption  = [ 'brand_sitemap' => false ];

		WooBrandTaxonomy::resetCache();

		$this->assertSame( [ 'product_cat' ], WooTaxonomyDefaults::filterSitemapTaxonomies( [ 'product_cat', 'product_brand' ] ) );
	}
}
