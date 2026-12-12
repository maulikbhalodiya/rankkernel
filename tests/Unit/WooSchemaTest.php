<?php
/**
 * WooCommerce schema graph tests.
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
use RankKernel\Modules\Schema\Pieces\ArticlePiece;
use RankKernel\Modules\Schema\Pieces\ProductPiece;
use RankKernel\Modules\Schema\SchemaTypes;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooCommerceModule;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Modules\WooCommerce\WooSchemaSettings;
use RankKernel\Settings\SettingsStore;
use RankKernel\Tests\Unit\Support\WooAdapterFakeAttribute;
use RankKernel\Tests\Unit\Support\WooAdapterFakeBrandedProduct;
use RankKernel\Tests\Unit\Support\WooAdapterFakeProduct;
use WP_Query;

/**
 * WooCommerce schema graph coverage for the owned schema lane.
 */
final class WooSchemaTest extends TestCase {
	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * Products served by the wc_get_product stub, keyed by id.
	 *
	 * @var array<int, object>
	 */
	private array $products = [];

	/**
	 * Enabled modules for the get_option stub.
	 *
	 * @var string[]
	 */
	private array $modulesMap = [ 'woocommerce' ];

	/**
	 * Raw post meta payload for the context stub.
	 *
	 * @var array<string, mixed>
	 */
	private array $postMeta = [];

	/**
	 * Product meta values by key for the get_post_meta stub.
	 *
	 * @var array<string, mixed>
	 */
	private array $postMetaMap = [];

	/**
	 * Woo schema settings row for the get_option stub.
	 *
	 * @var array<string, mixed>
	 */
	private array $wooStored = [];

	/**
	 * Term slugs by taxonomy for the terms stub.
	 *
	 * @var array<string, list<string>>
	 */
	private array $termsMap = [];

	/**
	 * Attachment URLs by id for the image stub.
	 *
	 * @var array<int, string>
	 */
	private array $images = [];

	/**
	 * Comment rows for the get_comments stub.
	 *
	 * @var array<int, mixed>
	 */
	private array $comments = [];

	/**
	 * Last get_comments arguments seen by the stub.
	 *
	 * @var array<string, mixed>
	 */
	private array $commentArgs = [];

	/**
	 * Comment ratings by comment id.
	 *
	 * @var array<int, mixed>
	 */
	private array $ratings = [];

	/**
	 * Post statuses by id for the status stub.
	 *
	 * @var array<int, string>
	 */
	private array $statusMap = [];

	/**
	 * Term object for the get_term_by stub.
	 *
	 * @var object|null
	 */
	private ?object $termBy = null;

	/**
	 * Dimension unit for the option stub.
	 *
	 * @var string
	 */
	private string $dimUnit = 'cm';

	/**
	 * Weight unit for the option stub.
	 *
	 * @var string
	 */
	private string $weightUnit = 'kg';

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}

		$this->products    = [];
		$this->postMeta    = [];
		$this->postMetaMap = [];
		$this->modulesMap  = [ 'woocommerce' ];
		$this->wooStored   = [];
		$this->termsMap    = [];
		$this->images      = [];
		$this->comments    = [];
		$this->commentArgs = [];
		$this->ratings     = [];
		$this->statusMap   = [];
		$this->termBy      = null;
		$this->dimUnit     = 'cm';
		$this->weightUnit  = 'kg';

		WooGate::resetCache();
		WooProductAdapter::clearCache();

		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'esc_url_raw' )->alias( static fn ( string $v ): string => trim( $v ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $s ): string => strip_tags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'absint' )->alias( static fn ( mixed $v ): int => abs( (int) $v ) );
		Functions\when( 'mysql2date' )->alias(
			static fn ( string $format, string $date ): string => (string) gmdate( $format, (int) strtotime( $date ) )
		);
		Functions\when( '__' )->alias( static fn ( string $v ): string => $v ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress __ signature.
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_front_page' )->justReturn( false );
		Functions\when( 'is_author' )->justReturn( false );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value ): mixed => $value );
		Functions\when( 'home_url' )->alias( static fn ( string $path = '/' ): string => 'https://example.com' . $path );
		Functions\when( 'trailingslashit' )->alias( static fn ( string $v ): string => rtrim( $v, '/' ) . '/' );
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/product/test/' );
		Functions\when( 'get_the_title' )->justReturn( 'Test Product' );
		Functions\when( 'get_the_excerpt' )->justReturn( 'A fine product.' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_post_type' )->justReturn( 'product' );
		Functions\when( 'get_the_date' )->justReturn( '2026-01-01T00:00:00+00:00' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'single_post_title' )->justReturn( '' );
		Functions\when( 'single_term_title' )->justReturn( '' );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/bob/' );
		Functions\when( 'get_the_author_meta' )->justReturn( 'Bob' );
		Functions\when( 'is_product' )->justReturn( false );
		Functions\when( 'is_shop' )->justReturn( false );
		Functions\when( 'is_product_taxonomy' )->justReturn( false );
		Functions\when( 'is_post_type_archive' )->justReturn( false );
		Functions\when( 'update_option' )->justReturn( true );

		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return $this->modulesMap;
				}

				if ( 'rankkernel_settings' === $key ) {
					return [];
				}

				if ( 'rankkernel_woo_schema_settings' === $key ) {
					return $this->wooStored;
				}

				if ( 'woocommerce_dimension_unit' === $key ) {
					return $this->dimUnit;
				}

				if ( 'woocommerce_weight_unit' === $key ) {
					return $this->weightUnit;
				}

				return $fallback;
			}
		);

		Functions\when( 'wc_get_product' )->alias(
			function ( int $postId ): mixed {
				return $this->products[ $postId ] ?? false;
			}
		);

		Functions\when( 'get_woocommerce_currency' )->justReturn( 'USD' );

		Functions\when( 'wp_get_post_terms' )->alias(
			function ( int $postId, string $taxonomy ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_get_post_terms signature.
				return $this->termsMap[ $taxonomy ] ?? [];
			}
		);

		Functions\when( 'wp_get_attachment_image_url' )->alias(
			function ( int $id ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress wp_get_attachment_image_url signature.
				return $this->images[ $id ] ?? '';
			}
		);

		Functions\when( 'get_post_meta' )->alias(
			function ( int $id, string $key, bool $single ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress get_post_meta signature.
				if ( '_rankkernel_meta_data' === $key ) {
					return $this->postMeta;
				}

				return $this->postMetaMap[ $key ] ?? '';
			}
		);

		Functions\when( 'get_comments' )->alias(
			function ( array $args ): mixed {
				$this->commentArgs = $args;

				return $this->comments;
			}
		);

		Functions\when( 'get_comment_meta' )->alias(
			function ( int $id ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress get_comment_meta signature.
				return $this->ratings[ $id ] ?? '';
			}
		);

		Functions\when( 'get_term_by' )->alias(
			function (): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress get_term_by signature.
				return $this->termBy;
			}
		);

		Functions\when( 'get_post_status' )->alias(
			function ( int $id ): mixed {
				return $this->statusMap[ $id ] ?? 'publish';
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooProductAdapter::clearCache();
		unset( $GLOBALS['wp_query'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test resets the global query double.
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a query mock for a scenario.
	 *
	 * @param array<string, mixed> $flags Method to return value overrides.
	 * @param int                  $id    Id.
	 * @return WP_Query The result.
	 */
	private function makeQuery( array $flags = [], int $id = 101 ): WP_Query {
		$defaults = [
			'is_singular'           => false,
			'is_search'             => false,
			'is_404'                => false,
			'is_feed'               => false,
			'is_preview'            => false,
			'is_category'           => false,
			'is_tag'                => false,
			'is_tax'                => false,
			'is_home'               => false,
			'is_front_page'         => false,
			'is_archive'            => false,
			'is_author'             => false,
			'is_date'               => false,
			'is_post_type_archive'  => false,
			'get_queried_object_id' => $id,
			'get'                   => 0,
		];

		$query = Mockery::mock( WP_Query::class );

		foreach ( array_merge( $defaults, $flags ) as $method => $value ) {
			$query->shouldReceive( $method )->andReturn( $value )->byDefault();
		}

		return $query;
	}

	/**
	 * Build a piece with fresh settings bound to the current stubs.
	 *
	 * @return ProductPiece The result.
	 */
	private function piece(): ProductPiece {
		return new ProductPiece( new SettingsStore(), new WooSchemaSettings() );
	}

	/**
	 * Schema Context for a product id.
	 *
	 * @param array<string, mixed> $schema Raw schema payload.
	 * @param int                  $id     Product id.
	 * @return Context The result.
	 */
	private function schemaContext( array $schema, int $id = 101 ): Context {
		$this->postMeta = [ 'schema' => $schema ];

		return new Context( $this->makeQuery( [ 'is_singular' => true ], $id ), new SettingsStore() );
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
		$fake->gallery       = [ 12, 999 ];
		$fake->reviewCount   = 4;
		$fake->averageRating = '4.5';
		$fake->attributes    = [ 'pa_color' => new WooAdapterFakeAttribute( 'pa_color', [ 'Red' ] ) ];

		return $fake;
	}

	/**
	 * Test is_product detection stays inert without Woo.
	 */
	public function test_is_product_page_inert_without_woo(): void {
		$this->assertFalse( SchemaTypes::isProductPage() );
		$this->assertFalse( SchemaTypes::mapsToProduct( 'Article' ) );
		$this->assertTrue( SchemaTypes::mapsToProduct( 'Product' ) );
		$this->assertFalse( SchemaTypes::mapsToProduct( 'Recipe' ) );
	}

	/**
	 * Test is_product detection gates the automatic article mapping.
	 */
	public function test_is_product_maps_automatic_article(): void {
		Functions\when( 'is_product' )->justReturn( true );

		$this->assertTrue( SchemaTypes::isProductPage() );
		$this->assertTrue( SchemaTypes::mapsToProduct( 'Article' ) );
		$this->assertTrue( SchemaTypes::mapsToProduct( 'BlogPosting' ) );
		$this->assertFalse( SchemaTypes::mapsToProduct( 'WebPage' ) );
		$this->assertFalse( SchemaTypes::mapsToProduct( 'Recipe' ) );
	}

	/**
	 * Test article family and explicit selection helpers.
	 */
	public function test_article_family_and_explicit_selection_helpers(): void {
		$this->assertTrue( SchemaTypes::isArticleFamily( 'Article' ) );
		$this->assertTrue( SchemaTypes::isArticleFamily( 'BlogPosting' ) );
		$this->assertTrue( SchemaTypes::isArticleFamily( 'NewsArticle' ) );
		$this->assertFalse( SchemaTypes::isArticleFamily( 'Product' ) );
		$this->assertFalse( SchemaTypes::isArticleFamily( 'Recipe' ) );

		$this->assertTrue( SchemaTypes::hasExplicitSelection( 'Article', '' ) );
		$this->assertTrue( SchemaTypes::hasExplicitSelection( '', 'Article' ) );
		$this->assertTrue( SchemaTypes::hasExplicitSelection( 'Recipe', '' ) );
		$this->assertFalse( SchemaTypes::hasExplicitSelection( '', '' ) );
		$this->assertFalse( SchemaTypes::hasExplicitSelection( '', 'CarouselRide' ) );
		$this->assertFalse( SchemaTypes::hasExplicitSelection( 'Unknown', '' ) );
	}

	/**
	 * Test explicit article payload yields our product node.
	 *
	 * An explicit manual Article on a product page wins, so our graph
	 * carries no Product node. The valid entity still suppresses native
	 * Product output, keeping single ownership on the page.
	 */
	public function test_explicit_article_payload_yields_product_node(): void {
		$this->products[101] = $this->simpleFake( 101 );

		Functions\when( 'is_product' )->justReturn( true );

		$ctx   = $this->schemaContext( [ 'type' => 'Article' ] );
		$piece = $this->piece();

		$this->assertFalse( $piece->isNeeded( $ctx ) );
		$this->assertFalse( $piece->shouldSuppressAutomaticArticle( $ctx ) );
		$this->assertTrue( $piece->shouldSuppressNative( $ctx ) );
	}

	/**
	 * Test explicit per post type default yields our product node.
	 */
	public function test_explicit_default_article_yields_product_node(): void {
		$this->products[101] = $this->simpleFake( 101 );

		Functions\when( 'is_product' )->justReturn( true );
		Functions\when( 'post_type_exists' )->justReturn( true );

		$settings = new SettingsStore();
		$settings->set( [ 'schema_default_product' => 'Article' ] );

		$piece = new ProductPiece( $settings, new WooSchemaSettings() );
		$ctx   = $this->schemaContext( [] );

		$this->assertFalse( $piece->isNeeded( $ctx ) );
		$this->assertFalse( $piece->shouldSuppressAutomaticArticle( $ctx ) );
	}

	/**
	 * Test automatic article verdict follows our valid entity.
	 *
	 * With no explicit selection on a product page our valid product
	 * renders, so the automatic Article must be suppressed. An
	 * explicit Product payload keeps our node and needs no Article
	 * suppression verdict.
	 */
	public function test_automatic_article_verdict_follows_valid_entity(): void {
		$this->products[101] = $this->simpleFake( 101 );

		Functions\when( 'is_product' )->justReturn( true );

		$ctx   = $this->schemaContext( [] );
		$piece = $this->piece();

		$this->assertTrue( $piece->isNeeded( $ctx ) );
		$this->assertSame( 'Product', $piece->build( $ctx )['@type'] );
		$this->assertTrue( $piece->shouldSuppressAutomaticArticle( $ctx ) );

		$explicit = $this->schemaContext( [ 'type' => 'Product' ] );

		$this->assertTrue( $piece->isNeeded( $explicit ) );
		$this->assertFalse( $piece->shouldSuppressAutomaticArticle( $explicit ) );
	}

	/**
	 * Test automatic article verdict stays false for an invalid ours.
	 *
	 * Without a valid product entity native output must survive, so
	 * the verdict never suppresses the Article fallback.
	 */
	public function test_automatic_article_verdict_false_for_invalid_entity(): void {
		$fake                = $this->simpleFake( 108 );
		$fake->price         = '';
		$fake->averageRating = '';
		$fake->reviewCount   = 0;

		$this->products[108] = $fake;

		Functions\when( 'is_product' )->justReturn( true );

		$ctx   = $this->schemaContext( [], 108 );
		$piece = $this->piece();

		$this->assertFalse( $piece->isNeeded( $ctx ) );
		$this->assertSame( [], $piece->build( $ctx ) );
		$this->assertFalse( $piece->shouldSuppressNative( $ctx ) );
		$this->assertFalse( $piece->shouldSuppressAutomaticArticle( $ctx ) );
	}

	/**
	 * Test the automatic Article yields to our valid product entity.
	 *
	 * The guard in ArticlePiece keeps explicit selections and
	 * non-product contexts untouched.
	 */
	public function test_article_piece_yields_to_valid_product_entity(): void {
		$this->products[101] = $this->simpleFake( 101 );

		Functions\when( 'is_product' )->justReturn( true );

		$ctx = $this->schemaContext( [] );

		$this->assertFalse( ( new ArticlePiece() )->isNeeded( $ctx ) );

		$explicit = $this->schemaContext( [ 'type' => 'Article' ] );

		$this->assertTrue( ( new ArticlePiece() )->isNeeded( $explicit ) );
	}

	/**
	 * Test product post type keeps the generic fallback.
	 */
	public function test_product_post_type_keeps_generic_fallback(): void {
		$this->assertSame( 'Article', SchemaTypes::defaultForPostType( 'product' ) );
		$this->assertSame( 'BlogPosting', SchemaTypes::defaultForPostType( 'post' ) );
	}

	/**
	 * Test GTIN validation vectors.
	 */
	public function test_gtin_validation_vectors(): void {
		$this->assertTrue( ProductPiece::isValidGtin( '96385074' ) );
		$this->assertTrue( ProductPiece::isValidGtin( '036000291452' ) );
		$this->assertTrue( ProductPiece::isValidGtin( '4006381333931' ) );
		$this->assertTrue( ProductPiece::isValidGtin( '10012345678902' ) );
		$this->assertTrue( ProductPiece::isValidGtin( '4006 3813 33931' ) );
		$this->assertFalse( ProductPiece::isValidGtin( '4006381333932' ) );
		$this->assertFalse( ProductPiece::isValidGtin( 'ABC-123' ) );
		$this->assertFalse( ProductPiece::isValidGtin( '123' ) );
		$this->assertFalse( ProductPiece::isValidGtin( '' ) );
		$this->assertSame( 'gtin8', ProductPiece::gtinProperty( '96385074' ) );
		$this->assertSame( 'gtin12', ProductPiece::gtinProperty( '036000291452' ) );
		$this->assertSame( 'gtin13', ProductPiece::gtinProperty( '4006381333931' ) );
		$this->assertSame( 'gtin14', ProductPiece::gtinProperty( '10012345678902' ) );
	}

	/**
	 * Test ISBN validation vectors.
	 */
	public function test_isbn_validation_vectors(): void {
		$this->assertTrue( ProductPiece::isValidIsbn( '0306406152' ) );
		$this->assertTrue( ProductPiece::isValidIsbn( '9780306406157' ) );
		$this->assertFalse( ProductPiece::isValidIsbn( '0306406153' ) );
		$this->assertFalse( ProductPiece::isValidIsbn( 'not-an-isbn' ) );
	}

	/**
	 * Test availability mapping never fabricates unknown states.
	 */
	public function test_availability_mapping_strict(): void {
		$this->assertSame( 'https://schema.org/InStock', ProductPiece::availabilityUrlFor( 'instock' ) );
		$this->assertSame( 'https://schema.org/OutOfStock', ProductPiece::availabilityUrlFor( 'outofstock' ) );
		$this->assertSame( 'https://schema.org/BackOrder', ProductPiece::availabilityUrlFor( 'onbackorder' ) );
		$this->assertNull( ProductPiece::availabilityUrlFor( 'mystery' ) );
		$this->assertNull( ProductPiece::availabilityUrlFor( '' ) );
	}

	/**
	 * Test variesBy allows exact keys only, case-insensitive.
	 *
	 * Label case (Size) must match the slug opt-in (size) exactly after
	 * folding, while substrings (my_size, size2) and cross keys
	 * (color vs pa_color) stay rejected.
	 */
	public function test_varies_by_exact_allowlist(): void {
		$this->assertSame( [ 'color' ], ProductPiece::variesByFor( [ 'pa_color' ], [ 'pa_color' ] ) );
		$this->assertSame( [], ProductPiece::variesByFor( [ 'pa_color' ], [ 'pa_size' ] ) );
		$this->assertSame( [], ProductPiece::variesByFor( [ 'color' ], [ 'pa_color' ] ) );
		$this->assertSame( [], ProductPiece::variesByFor( [ 'pa_weight' ], [ 'pa_weight' ] ) );
		$this->assertSame( [ 'color', 'size' ], ProductPiece::variesByFor( [ 'pa_color', 'pa_size', 'pa_color' ], [ 'pa_color', 'pa_size' ] ) );
		$this->assertSame( [ 'size' ], ProductPiece::variesByFor( [ 'Size' ], [ 'size' ] ) );
		$this->assertSame( [ 'size' ], ProductPiece::variesByFor( [ 'size' ], [ 'Size' ] ) );
		$this->assertSame( [ 'size' ], ProductPiece::variesByFor( [ 'PA_SIZE' ], [ 'pa_size' ] ) );
		$this->assertSame( [], ProductPiece::variesByFor( [ 'my_size' ], [ 'size' ] ) );
		$this->assertSame( [], ProductPiece::variesByFor( [ 'size2' ], [ 'size' ] ) );
	}

	/**
	 * Test native types survive when our printing modules are off.
	 *
	 * A disabled schema module means our replacement entity can never
	 * print, so the suppression filter must leave the native Product
	 * and BreadcrumbList types untouched.
	 */
	public function test_native_types_survive_when_printing_modules_off(): void {
		$this->products[101] = $this->simpleFake( 101 );
		$this->postMeta      = [ 'schema' => [ 'type' => 'Product' ] ];

		$GLOBALS['wp_query'] = $this->makeQuery( [ 'is_singular' => true ], 101 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test sets the global query double the suppression filter reads, restored in tearDown.

		WooGate::resetCache();

		$this->assertSame( [ 'product', 'breadcrumblist' ], WooCommerceModule::filterNativeTypes( [ 'product', 'breadcrumblist' ] ) );
	}

	/**
	 * Test native Product type is suppressed when our schema prints.
	 *
	 * With the schema module on and a valid replacement entity, the
	 * native Product type is removed while the BreadcrumbList type
	 * survives because the breadcrumbs module stays off.
	 */
	public function test_native_product_suppressed_when_schema_prints(): void {
		$this->products[101] = $this->simpleFake( 101 );
		$this->postMeta      = [ 'schema' => [ 'type' => 'Product' ] ];
		$this->modulesMap    = [ 'woocommerce', 'schema' ];

		$GLOBALS['wp_query'] = $this->makeQuery( [ 'is_singular' => true ], 101 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test sets the global query double the suppression filter reads, restored in tearDown.

		WooGate::resetCache();

		$this->assertSame( [ 'breadcrumblist' ], WooCommerceModule::filterNativeTypes( [ 'product', 'breadcrumblist' ] ) );
	}

	/**
	 * Test variant matching needs one exact match.
	 */
	public function test_match_variant_needs_one_exact_match(): void {
		$variants = [
			[
				'id'         => 301,
				'attributes' => [ 'pa_color' => 'Red' ],
			],
			[
				'id'         => 302,
				'attributes' => [ 'pa_color' => 'Blue' ],
			],
		];

		$this->assertSame( 301, ProductPiece::matchVariantId( $variants, [ 'pa_color' => ' Red ' ] ) );
		$this->assertNull( ProductPiece::matchVariantId( $variants, [ 'pa_color' => 'Green' ] ) );
		$this->assertNull( ProductPiece::matchVariantId( $variants, [] ) );
		$this->assertNull(
			ProductPiece::matchVariantId(
				[
					[
						'id'         => 301,
						'attributes' => [ 'pa_color' => 'Red' ],
					],
					[
						'id'         => 302,
						'attributes' => [ 'pa_color' => 'Red' ],
					],
				],
				[ 'pa_color' => 'Red' ]
			)
		);
	}

	/**
	 * Test simple product renders the full factual graph.
	 */
	public function test_simple_product_renders_full_graph(): void {
		$this->products[101] = $this->simpleFake( 101 );
		$this->images        = [
			11 => 'https://example.com/img-11.jpg',
			12 => 'https://example.com/img-12.jpg',
		];
		$this->termsMap      = [ 'product_cat' => [ 'shirts' ] ];
		$this->termBy        = (object) [ 'name' => 'Shirts' ];
		$this->wooStored     = [ 'custom_brand' => 'AcmeCustom' ];
		$this->comments      = [
			[
				'comment_ID'      => '1',
				'comment_author'  => 'Amy',
				'comment_date'    => '2026-06-01 10:00:00',
				'comment_content' => 'Great product.',
			],
			[
				'comment_ID'      => '2',
				'comment_author'  => 'Bo',
				'comment_date'    => '2026-06-02 10:00:00',
				'comment_content' => 'Good value.',
			],
			[
				'comment_ID'      => '3',
				'comment_author'  => 'Cy',
				'comment_date'    => 'not-a-date',
				'comment_content' => '  Spacious   review   body.  ',
			],
			[
				'comment_ID'      => '4',
				'comment_author'  => '',
				'comment_date'    => '2026-06-04 10:00:00',
				'comment_content' => 'No name review.',
			],
			[
				'comment_ID'      => '2',
				'comment_author'  => 'Bo Duplicate',
				'comment_date'    => '2026-06-02 10:00:00',
				'comment_content' => 'Duplicate row.',
			],
			[
				'comment_ID'      => '5',
				'comment_author'  => 'Dee',
				'comment_date'    => '2026-06-05 10:00:00',
				'comment_content' => 'Fifth review.',
			],
			[
				'comment_ID'      => '6',
				'comment_author'  => 'Eli',
				'comment_date'    => '2026-06-06 10:00:00',
				'comment_content' => 'Beyond the cap.',
			],
		];
		$this->ratings       = [
			1 => '5',
			2 => '4',
			3 => '9',
			5 => '3',
		];

		$ctx   = $this->schemaContext( [ 'type' => 'Product' ] );
		$piece = $this->piece();

		$this->assertTrue( $piece->isNeeded( $ctx ) );

		$node = $piece->build( $ctx );

		$this->assertSame( 'Product', $node['@type'] );
		$this->assertSame( 'https://example.com/product/test/#product', $node['@id'] );
		$this->assertSame( 'https://example.com/product/test/', $node['mainEntityOfPage'] );
		$this->assertSame( 'Test Product', $node['name'] );
		$this->assertSame( 'SKU-1', $node['sku'] );
		$this->assertSame( 'https://example.com/product/test/#product', $node['@id'] );
		$this->assertSame( '20.00', $node['offers']['price'] );
		$this->assertSame( 'USD', $node['offers']['priceCurrency'] );
		$this->assertSame( 'https://schema.org/InStock', $node['offers']['availability'] );
		$this->assertArrayNotHasKey( 'priceValidUntil', $node['offers'] );
		$this->assertSame( 'Brand', $node['brand']['@type'] );
		$this->assertSame( 'AcmeCustom', $node['brand']['name'] );
		$this->assertSame( 'Shirts', $node['category'] );
		$this->assertSame( 'KGM', $node['weight']['unitCode'] );
		$this->assertSame( '1.5', $node['weight']['value'] );
		$this->assertSame( 'CMT', $node['width']['unitCode'] );
		$this->assertSame( '10', $node['depth']['value'] );
		$this->assertSame(
			[ 'https://example.com/img-11.jpg', 'https://example.com/img-12.jpg' ],
			$node['image']
		);
		$this->assertSame( '4.5', $node['aggregateRating']['ratingValue'] );
		$this->assertSame( 4, $node['aggregateRating']['reviewCount'] );
		$this->assertCount( 5, $node['review'] );
		$this->assertSame( 'https://example.com/product/test/#review-1', $node['review'][0]['@id'] );
		$this->assertSame( 'Amy', $node['review'][0]['author']['name'] );
		$this->assertSame( '5', $node['review'][0]['reviewRating']['ratingValue'] );
		$this->assertArrayNotHasKey( 'reviewRating', $node['review'][2] );
		$this->assertArrayNotHasKey( 'author', $node['review'][3] );
		$this->assertArrayNotHasKey( 'datePublished', $node['review'][2] );
		$this->assertSame( 'Spacious review body.', $node['review'][2]['reviewBody'] );

		$ids = array_column( $node['review'], '@id' );

		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
		$this->assertSame( 'approve', $this->commentArgs['status'] );
		$this->assertSame( 'review', $this->commentArgs['type'] );
		$this->assertSame( 5, $this->commentArgs['number'] );
		$this->assertTrue( $piece->shouldSuppressNative( $ctx ) );
	}

	/**
	 * Test active sale schedule feeds priceValidUntil only.
	 */
	public function test_active_sale_feeds_price_valid_until(): void {
		$fake            = $this->simpleFake( 102 );
		$fake->price     = '15.00';
		$fake->salePrice = '15.00';
		$fake->onSale    = true;
		$fake->saleFrom  = new \DateTimeImmutable( '2026-11-01' );
		$fake->saleTo    = new \DateTimeImmutable( '2026-12-31' );

		$this->products[102] = $fake;

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 102 ) );

		$this->assertSame( '15.00', $node['offers']['price'] );
		$this->assertSame( '2026-12-31', $node['offers']['priceValidUntil'] );
	}

	/**
	 * Test expired sale keeps its price with no validity window.
	 */
	public function test_expired_sale_keeps_price_without_validity(): void {
		$fake            = $this->simpleFake( 103 );
		$fake->salePrice = '15.00';
		$fake->onSale    = false;

		$this->products[103] = $fake;

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 103 ) );

		$this->assertSame( '20.00', $node['offers']['price'] );
		$this->assertArrayNotHasKey( 'priceValidUntil', $node['offers'] );
	}

	/**
	 * Test zero price is valid while a missing price omits the offer.
	 */
	public function test_zero_price_valid_missing_price_omits(): void {
		$zero        = $this->simpleFake( 104 );
		$zero->price = '0';

		$this->products[104] = $zero;

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 104 ) );

		$this->assertSame( '0', $node['offers']['price'] );

		$missing        = $this->simpleFake( 105 );
		$missing->price = '';

		$this->products[105] = $missing;

		$ctx   = $this->schemaContext( [ 'type' => 'Product' ], 105 );
		$piece = $this->piece();

		$node = $piece->build( $ctx );

		$this->assertArrayNotHasKey( 'offers', $node );
		$this->assertSame( '4.5', $node['aggregateRating']['ratingValue'] );

		$missing->reviewCount   = 0;
		$missing->averageRating = '';

		WooProductAdapter::clearCache();

		$ctx   = $this->schemaContext( [ 'type' => 'Product' ], 105 );
		$piece = $this->piece();

		$this->assertFalse( $piece->isNeeded( $ctx ) );
		$this->assertSame( [], $piece->build( $ctx ) );
		$this->assertFalse( $piece->shouldSuppressNative( $ctx ) );
	}

	/**
	 * Test payload values win over every Woo source.
	 */
	public function test_payload_wins_over_woo(): void {
		$this->products[101] = $this->simpleFake( 101 );
		$this->wooStored     = [ 'custom_brand' => 'AcmeCustom' ];

		$node = $this->piece()->build(
			$this->schemaContext(
				[
					'type'   => 'Product',
					'fields' => [
						'price'         => '9.99',
						'priceCurrency' => 'EUR',
						'sku'           => 'FIELD-9',
						'brand'         => 'FieldBrand',
						'availability'  => 'out_of_stock',
					],
				]
			)
		);

		$this->assertSame( '9.99', $node['offers']['price'] );
		$this->assertSame( 'EUR', $node['offers']['priceCurrency'] );
		$this->assertSame( 'FIELD-9', $node['sku'] );
		$this->assertSame( 'FieldBrand', $node['brand']['name'] );
		$this->assertSame( 'https://schema.org/OutOfStock', $node['offers']['availability'] );
	}

	/**
	 * Test brand chain falls through custom, taxonomy, then adapter.
	 */
	public function test_brand_chain_order(): void {
		$branded        = new WooAdapterFakeBrandedProduct( 106 );
		$branded->type  = 'simple';
		$branded->price = '10.00';
		$branded->brand = 'AcmeAdapter';

		$this->products[106] = $branded;
		$this->termsMap      = [ 'product_brand' => [ 'AcmeTax' ] ];

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 106 ) );

		$this->assertSame( 'AcmeTax', $node['brand']['name'] );

		$this->termsMap = [];
		WooProductAdapter::clearCache();

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 106 ) );

		$this->assertSame( 'AcmeAdapter', $node['brand']['name'] );
	}

	/**
	 * Test manufacturer is never inferred and never duplicates brand.
	 */
	public function test_manufacturer_never_inferred(): void {
		$this->products[101] = $this->simpleFake( 101 );
		$this->wooStored     = [
			'custom_brand' => 'Acme',
			'manufacturer' => 'acme',
		];

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertArrayNotHasKey( 'manufacturer', $node );

		$this->wooStored = [ 'manufacturer' => 'Acme Factory' ];

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertSame( 'Acme Factory', $node['manufacturer']['name'] );
		$this->assertSame( 'Organization', $node['manufacturer']['@type'] );
	}

	/**
	 * Test seller stays distinct from brand and manufacturer.
	 */
	public function test_seller_stays_distinct(): void {
		$this->products[101] = $this->simpleFake( 101 );
		$this->wooStored     = [
			'custom_brand' => 'Acme',
			'retailer'     => 'Acme',
		];

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertSame( [ '@id' => 'https://example.com/#organization' ], $node['seller'] );

		$this->wooStored = [ 'retailer' => 'Shop Inc' ];

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertSame( 'Shop Inc', $node['seller']['name'] );

		$this->wooStored = [];

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertArrayNotHasKey( 'seller', $node );
	}

	/**
	 * Test GTIN validates with the payload first and the meta key next.
	 */
	public function test_gtin_payload_then_meta_key(): void {
		$this->products[101] = $this->simpleFake( 101 );

		$node = $this->piece()->build(
			$this->schemaContext(
				[
					'type'   => 'Product',
					'fields' => [ 'gtin' => '4006381333931' ],
				]
			)
		);

		$this->assertSame( '4006381333931', $node['gtin13'] );

		$this->postMetaMap = [ '_global_unique_id' => '96385074' ];

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertSame( '96385074', $node['gtin8'] );
		$this->assertArrayNotHasKey( 'gtin13', $node );

		$node = $this->piece()->build(
			$this->schemaContext(
				[
					'type'   => 'Product',
					'fields' => [ 'gtin' => 'ABC-123' ],
				]
			)
		);

		$this->assertArrayNotHasKey( 'gtin8', $node );
		$this->assertArrayNotHasKey( 'gtin13', $node );

		$this->wooStored   = [ 'gtin_meta_key' => '_mpn' ];
		$this->postMetaMap = [ '_mpn' => '96385074' ];

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertArrayNotHasKey( 'gtin8', $node );
	}

	/**
	 * Test MPN never feeds the GTIN reader.
	 */
	public function test_mpn_never_becomes_gtin(): void {
		$this->products[101] = $this->simpleFake( 101 );

		$node = $this->piece()->build(
			$this->schemaContext(
				[
					'type'   => 'Product',
					'fields' => [ 'mpn' => 'ABC-123' ],
				]
			)
		);

		$this->assertSame( 'ABC-123', $node['mpn'] );
		$this->assertArrayNotHasKey( 'gtin8', $node );
		$this->assertArrayNotHasKey( 'gtin13', $node );
	}

	/**
	 * Test weight and dimensions need real units.
	 */
	public function test_weight_dims_need_real_units(): void {
		$this->products[101] = $this->simpleFake( 101 );

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertSame( 'KGM', $node['weight']['unitCode'] );

		$this->weightUnit = 'stone';

		WooProductAdapter::clearCache();

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertArrayNotHasKey( 'weight', $node );

		$this->weightUnit = 'kg';
		$this->dimUnit    = 'furlong';

		WooProductAdapter::clearCache();

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ] ) );

		$this->assertArrayNotHasKey( 'width', $node );
		$this->assertArrayNotHasKey( 'depth', $node );
		$this->assertArrayNotHasKey( 'height', $node );
	}

	/**
	 * Test variable product renders one ProductGroup with variants.
	 */
	public function test_variable_renders_product_group(): void {
		$parent           = new WooAdapterFakeProduct( 201 );
		$parent->type     = 'variable';
		$parent->sku      = 'GROUP-1';
		$parent->price    = '10.00';
		$parent->children = [ 301, 302, 303 ];

		$childA              = new WooAdapterFakeProduct( 301 );
		$childA->type        = 'variation';
		$childA->sku         = 'VAR-A';
		$childA->price       = '10.00';
		$childA->stockStatus = 'instock';
		$childA->imageId     = 31;

		$childB              = new WooAdapterFakeProduct( 302 );
		$childB->type        = 'variation';
		$childB->sku         = 'VAR-B';
		$childB->price       = '12.00';
		$childB->stockStatus = 'outofstock';

		$childC              = new WooAdapterFakeProduct( 303 );
		$childC->type        = 'variation';
		$childC->sku         = 'VAR-C';
		$childC->price       = '';
		$childC->stockStatus = 'instock';

		$this->products[201] = $parent;
		$this->products[301] = $childA;
		$this->products[302] = $childB;
		$this->products[303] = $childC;
		$this->statusMap     = [ 302 => 'draft' ];
		$this->images        = [ 31 => 'https://example.com/img-31.jpg' ];
		$this->wooStored     = [ 'attribute_allowlist' => [ 'pa_color', 'pa_weight' ] ];

		$parent->attributes = [
			'pa_color'  => new WooAdapterFakeAttribute( 'pa_color', [ 'Red', 'Blue' ] ),
			'pa_weight' => new WooAdapterFakeAttribute( 'pa_weight', [ 'Heavy' ] ),
		];

		$ctx   = $this->schemaContext( [ 'type' => 'Product' ], 201 );
		$piece = $this->piece();

		$this->assertTrue( $piece->isNeeded( $ctx ) );

		$node = $piece->build( $ctx );

		$this->assertSame( 'ProductGroup', $node['@type'] );
		$this->assertSame( 'https://example.com/product/test/#productgroup', $node['@id'] );
		$this->assertSame( 'GROUP-1', $node['productGroupID'] );
		$this->assertSame( [ 'color' ], $node['variesBy'] );
		$this->assertSame( 'AggregateOffer', $node['offers']['@type'] );
		$this->assertSame( '10.00', $node['offers']['lowPrice'] );
		$this->assertSame( 1, $node['offers']['offerCount'] );
		$this->assertArrayNotHasKey( 'highPrice', $node['offers'] );
		$this->assertCount( 2, $node['hasVariant'] );
		$this->assertSame( 'https://example.com/product/test/#variant-301', $node['hasVariant'][0]['@id'] );
		$this->assertSame( '10.00', $node['hasVariant'][0]['offers']['price'] );
		$this->assertSame( 'https://example.com/img-31.jpg', $node['hasVariant'][0]['image'] );
		$this->assertArrayNotHasKey( 'offers', $node['hasVariant'][1] );
		$this->assertArrayNotHasKey( 'aggregateRating', $node['hasVariant'][0] );
		$this->assertTrue( $piece->shouldSuppressNative( $ctx ) );
	}

	/**
	 * Test variable price range reports low and high.
	 */
	public function test_variable_range_reports_low_and_high(): void {
		$parent           = new WooAdapterFakeProduct( 202 );
		$parent->type     = 'variable';
		$parent->price    = '10.00';
		$parent->children = [ 311, 312 ];

		$childA        = new WooAdapterFakeProduct( 311 );
		$childA->type  = 'variation';
		$childA->price = '10.00';

		$childB        = new WooAdapterFakeProduct( 312 );
		$childB->type  = 'variation';
		$childB->price = '14.50';

		$this->products[202] = $parent;
		$this->products[311] = $childA;
		$this->products[312] = $childB;

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 202 ) );

		$this->assertSame( 'ProductGroup', $node['@type'] );
		$this->assertSame( '10.00', $node['offers']['lowPrice'] );
		$this->assertSame( '14.50', $node['offers']['highPrice'] );
		$this->assertSame( 2, $node['offers']['offerCount'] );
	}

	/**
	 * Test ISBN to Book only behind the explicit setting.
	 */
	public function test_isbn_to_book_behind_setting(): void {
		$this->products[101] = $this->simpleFake( 101 );

		$payload = [
			'type'   => 'Product',
			'fields' => [ 'isbn' => '9780306406157' ],
		];

		$node = $this->piece()->build( $this->schemaContext( $payload ) );

		$this->assertSame( 'Product', $node['@type'] );

		$this->wooStored = [ 'isbn_to_book' => true ];

		$ctx   = $this->schemaContext( $payload );
		$piece = $this->piece();
		$node  = $piece->build( $ctx );

		$this->assertSame( 'Book', $node['@type'] );
		$this->assertSame( 'https://example.com/product/test/#book', $node['@id'] );
		$this->assertSame( '9780306406157', $node['isbn'] );
		$this->assertArrayNotHasKey( 'offers', $node );
		$this->assertTrue( $piece->shouldSuppressNative( $ctx ) );
	}

	/**
	 * Test archive list only on a supported listing.
	 */
	public function test_archive_list_only_supported(): void {
		$items = [
			[
				'@type' => 'Product',
				'name'  => 'First',
			],
			[ 'name' => 'Typeless' ],
			[
				'@type' => 'Product',
				'name'  => 'Second',
			],
		];

		$ctx = $this->schemaContext( [ 'type' => 'Product' ] );

		$this->assertSame( [], $this->piece()->archiveList( $ctx, $items ) );

		Functions\when( 'is_shop' )->justReturn( true );

		$node = $this->piece()->archiveList( $ctx, $items );

		$this->assertSame( 'ItemList', $node['@type'] );
		$this->assertCount( 2, $node['itemListElement'] );
		$this->assertSame( 1, $node['itemListElement'][0]['position'] );
		$this->assertSame( 'First', $node['itemListElement'][0]['item']['name'] );
	}

	/**
	 * Test archive list caps at the bound.
	 */
	public function test_archive_list_caps_items(): void {
		Functions\when( 'is_shop' )->justReturn( true );

		$items = [];

		for ( $i = 1; $i <= 12; $i++ ) {
			$items[] = [
				'@type' => 'Product',
				'name'  => 'Item ' . $i,
			];
		}

		$node = $this->piece()->archiveList( $this->schemaContext( [ 'type' => 'Product' ] ), $items );

		$this->assertCount( ProductPiece::MAX_ARCHIVE_ITEMS, $node['itemListElement'] );
	}

	/**
	 * Test out of stock stays an indexable explicit fact.
	 */
	public function test_out_of_stock_stays_explicit(): void {
		$fake              = $this->simpleFake( 107 );
		$fake->stockStatus = 'outofstock';

		$this->products[107] = $fake;

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 107 ) );

		$this->assertSame( 'Product', $node['@type'] );
		$this->assertSame( 'https://schema.org/OutOfStock', $node['offers']['availability'] );

		$fake->stockStatus = 'onbackorder';

		WooProductAdapter::clearCache();

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 107 ) );

		$this->assertSame( 'https://schema.org/BackOrder', $node['offers']['availability'] );
	}

	/**
	 * Test is_product fallback maps automatic articles to Product.
	 */
	public function test_is_product_fallback_maps_automatic(): void {
		$this->products[101] = $this->simpleFake( 101 );

		Functions\when( 'is_product' )->justReturn( true );

		$ctx   = $this->schemaContext( [] );
		$piece = $this->piece();

		$this->assertTrue( $piece->isNeeded( $ctx ) );
		$this->assertSame( 'Product', $piece->build( $ctx )['@type'] );
	}

	/**
	 * Test variant nodes cap while the aggregate counts every variant.
	 */
	public function test_variant_nodes_cap_at_bound(): void {
		$parent           = new WooAdapterFakeProduct( 203 );
		$parent->type     = 'variable';
		$parent->price    = '9.99';
		$parent->children = range( 1000, 1029 );

		$this->products[203] = $parent;

		foreach ( range( 1000, 1029 ) as $childId ) {
			$child              = new WooAdapterFakeProduct( $childId );
			$child->type        = 'variation';
			$child->price       = '9.99';
			$child->stockStatus = 'instock';

			$this->products[ $childId ] = $child;
		}

		$node = $this->piece()->build( $this->schemaContext( [ 'type' => 'Product' ], 203 ) );

		$this->assertSame( 'ProductGroup', $node['@type'] );
		$this->assertCount( ProductPiece::MAX_VARIANT_NODES, $node['hasVariant'] );
		$this->assertSame( 30, $node['offers']['offerCount'] );
		$this->assertArrayNotHasKey( 'highPrice', $node['offers'] );

		$ids = array_merge(
			[ $node['@id'] ],
			array_column( $node['hasVariant'], '@id' )
		);

		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
	}
}
