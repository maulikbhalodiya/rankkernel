<?php
/**
 * WooBrandTaxonomy tests: brand detection and primary category default (WO-006).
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
use RankKernel\Tests\Unit\Support\WooAdapterFakeBrandedProduct;

/**
 * WooBrandTaxonomy Test.
 */
final class WooBrandTaxonomyTest extends TestCase {
	/**
	 * Registered taxonomies.
	 *
	 * @var string[]
	 */
	private array $registered = [];

	/**
	 * Public taxonomies.
	 *
	 * @var string[]
	 */
	private array $public = [];

	/**
	 * Attached taxonomies by post type.
	 *
	 * @var array<string, string[]>
	 */
	private array $attached = [];

	/**
	 * Terms by post id and taxonomy.
	 *
	 * @var array<string, mixed>
	 */
	private array $terms = [];

	/**
	 * Stored schema settings option (foundation brand taxonomy pin).
	 *
	 * @var array<string, mixed>
	 */
	private array $schemaOption = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->registered   = [];
		$this->public       = [];
		$this->attached     = [];
		$this->terms        = [];
		$this->schemaOption = [];

		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooBrandTaxonomy::resetCache();
		WooBrandTaxonomy::setSettings( null );

		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				if ( 'rankkernel_woo_schema_settings' === $key ) {
					return $this->schemaOption;
				}

				return $fallback;
			}
		);
		Functions\when( 'taxonomy_exists' )->alias( fn ( string $tax ): bool => in_array( $tax, $this->registered, true ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $s ): string => strip_tags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'get_object_taxonomies' )->alias(
			function ( string $postType ): array {
				return $this->attached[ $postType ] ?? [];
			}
		);
		Functions\when( 'get_taxonomy' )->alias(
			function ( string $tax ): object|false {
				if ( ! in_array( $tax, $this->registered, true ) ) {
					return false;
				}

				$obj         = new \stdClass();
				$obj->public = in_array( $tax, $this->public, true );

				return $obj;
			}
		);
		Functions\when( 'wp_get_post_terms' )->alias(
			function ( int $postId, string $taxonomy, array $args = [] ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_get_post_terms signature.
				return $this->terms[ $postId . ':' . $taxonomy ] ?? [];
			}
		);
		Functions\when( 'get_the_terms' )->alias(
			function ( int $postId, string $taxonomy ): mixed {
				return $this->terms[ $postId . ':' . $taxonomy ] ?? false;
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		WooBrandTaxonomy::resetCache();
		WooBrandTaxonomy::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * No registered brand taxonomy resolves to empty.
	 */
	public function test_no_brand_taxonomy_is_empty(): void {
		$this->assertSame( '', WooBrandTaxonomy::brandTaxonomy() );
	}

	/**
	 * The candidate preference order wins when several are registered.
	 */
	public function test_candidate_preference_order_wins(): void {
		$this->registered = [ 'pa_brand', 'product_brand' ];

		WooBrandTaxonomy::resetCache();

		$this->assertSame( 'product_brand', WooBrandTaxonomy::brandTaxonomy() );

		$this->registered = [ 'pa_brand' ];

		WooBrandTaxonomy::resetCache();

		$this->assertSame( 'pa_brand', WooBrandTaxonomy::brandTaxonomy() );
	}

	/**
	 * The schema lane pin wins when it names a registered taxonomy.
	 */
	public function test_schema_pin_wins_when_registered(): void {
		$this->registered   = [ 'pa_brand', 'product_brand' ];
		$this->schemaOption = [ 'brand_taxonomy' => 'pa_brand' ];

		WooBrandTaxonomy::resetCache();

		$this->assertSame( 'pa_brand', WooBrandTaxonomy::brandTaxonomy() );
	}

	/**
	 * An unregistered schema pin falls back to the candidates.
	 */
	public function test_unregistered_schema_pin_falls_back(): void {
		$this->registered   = [ 'product_brand' ];
		$this->schemaOption = [ 'brand_taxonomy' => 'nope_brand' ];

		WooBrandTaxonomy::resetCache();

		$this->assertSame( 'product_brand', WooBrandTaxonomy::brandTaxonomy() );
	}

	/**
	 * Brand-like attributes never invent a brand here either.
	 */
	public function test_no_attribute_inference(): void {
		$this->assertSame( '', WooBrandTaxonomy::brandFor( 31 ) );
	}

	/**
	 * An explicit adapter brand wins over taxonomy terms.
	 */
	public function test_explicit_adapter_brand_wins(): void {
		$this->registered                = [ 'product_brand' ];
		$this->terms['32:product_brand'] = [ 'TermBrand' ];

		WooBrandTaxonomy::resetCache();

		$fake        = new WooAdapterFakeBrandedProduct( 32 );
		$fake->brand = 'Acme';

		$adapter = WooProductAdapter::from( 32, $fake );

		$this->assertNotNull( $adapter );
		$this->assertSame( 'Acme', WooBrandTaxonomy::brandFor( 32, $adapter ) );
	}

	/**
	 * Taxonomy terms supply the brand when the adapter has none.
	 */
	public function test_taxonomy_term_supplies_brand(): void {
		$this->registered                = [ 'product_brand' ];
		$this->terms['33:product_brand'] = [ 'TermBrand' ];

		WooBrandTaxonomy::resetCache();

		$this->assertSame( 'TermBrand', WooBrandTaxonomy::brandFor( 33 ) );
	}

	/**
	 * Products default to product_cat when usable.
	 */
	public function test_product_defaults_to_product_cat(): void {
		$term          = new \stdClass();
		$term->term_id = 7;

		$this->attached                = [ 'product' => [ 'product_cat', 'post_tag' ] ];
		$this->public                  = [ 'product_cat' ];
		$this->registered              = [ 'product_cat' ];
		$this->terms['41:product_cat'] = [ $term ];

		Functions\when( 'get_taxonomy' )->alias(
			function ( string $tax ): object|false {
				$obj         = new \stdClass();
				$obj->public = 'product_cat' === $tax;

				return $obj;
			}
		);

		$this->assertSame( 'product_cat', WooBrandTaxonomy::defaultPrimaryTaxonomy( 'product', 41 ) );
	}

	/**
	 * Other post types and termless products get no default.
	 */
	public function test_non_product_gets_no_default(): void {
		$this->assertSame( '', WooBrandTaxonomy::defaultPrimaryTaxonomy( 'post', 42 ) );
		$this->assertSame( '', WooBrandTaxonomy::defaultPrimaryTaxonomy( 'product', 0 ) );

		$this->attached = [ 'product' => [ 'product_cat' ] ];
		$this->public   = [ 'product_cat' ];

		$this->assertSame( '', WooBrandTaxonomy::defaultPrimaryTaxonomy( 'product', 43 ) );
	}
}
