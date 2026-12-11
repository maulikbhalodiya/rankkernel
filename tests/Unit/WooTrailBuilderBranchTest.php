<?php
/**
 * TrailBuilder WooCommerce branch tests: shop prepend and primary category default.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\Breadcrumbs\BreadcrumbsSettings;
use RankKernel\Modules\Breadcrumbs\TrailBuilder;
use RankKernel\Modules\Metadata\Context;
use RankKernel\Modules\Metadata\PrimaryTerm;
use RankKernel\Modules\WooCommerce\WooBrandTaxonomy;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooShopResolver;
use RankKernel\Settings\SettingsStore;
use WP_Query;

/**
 * WooTrailBuilderBranch Test.
 */
final class WooTrailBuilderBranchTest extends TestCase {
	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * Whether the WooCommerce module reads as enabled.
	 *
	 * @var bool
	 */
	private bool $wooEnabled = true;

	/**
	 * Shop page id served by the stub.
	 *
	 * @var int
	 */
	private int $shopId = 9;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->wooEnabled = true;
		$this->shopId     = 9;

		PrimaryTerm::resetCache();
		WooGate::resetCache();
		WooBrandTaxonomy::resetCache();
		WooBrandTaxonomy::setSettings( null );
		WooShopResolver::resetCache();

		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_front_page' )->justReturn( false );
		Functions\when( 'is_home' )->justReturn( false );
		Functions\when( 'is_search' )->justReturn( false );
		Functions\when( 'is_404' )->justReturn( false );
		Functions\when( 'is_post_type_archive' )->justReturn( false );
		Functions\when( 'is_author' )->justReturn( false );
		Functions\when( 'is_date' )->justReturn( false );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return $this->wooEnabled ? [ 'woocommerce' ] : [];
				}

				return $fallback;
			}
		);
		Functions\when( 'wc_get_page_id' )->alias( fn ( string $page ): int => 'shop' === $page ? $this->shopId : 0 );
		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'is_shop' )->justReturn( false );
		Functions\when( 'get_queried_object_id' )->alias( static fn (): int => 0 );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'sanitize_key' )->alias( static fn ( string $v ): string => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', $v ) ) );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );
		Functions\when( 'esc_url_raw' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'absint' )->alias( static fn ( mixed $v ): int => abs( (int) $v ) );
		Functions\when( 'home_url' )->alias( static fn ( string $path = '' ): string => 'https://example.com' . $path );
		Functions\when( 'get_permalink' )->alias( static fn ( int $postId ): string => 'https://example.com/?p=' . $postId );
		Functions\when( 'get_the_title' )->alias(
			static function ( int $postId ): string {
				if ( 9 === $postId ) {
					return 'Shop';
				}

				if ( 91 === $postId ) {
					return 'Widget';
				}

				return '';
			}
		);
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_term_meta' )->justReturn( [] );
		Functions\when( 'get_post' )->alias(
			static function ( int $postId ): ?object {
				if ( 91 !== $postId ) {
					return null;
				}

				$post             = new \stdClass();
				$post->ID         = 91;
				$post->post_type  = 'product';
				$post->post_title = 'Widget';

				return $post;
			}
		);
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 0 );
		Functions\when( 'get_queried_object' )->alias(
			static function (): object {
				$obj              = new \stdClass();
				$obj->ID          = 91;
				$obj->post_type   = 'product';
				$obj->post_title  = 'Widget';
				$obj->post_parent = 0;

				return $obj;
			}
		);
		Functions\when( 'is_post_type_hierarchical' )->justReturn( false );
		Functions\when( 'get_post_type_object' )->alias(
			static function ( string $type ): ?object {
				if ( 'product' !== $type ) {
					return null;
				}

				$obj              = new \stdClass();
				$obj->has_archive = true;
				$obj->label       = 'Products';
				$labels           = new \stdClass();
				$labels->name     = 'Products';
				$obj->labels      = $labels;

				return $obj;
			}
		);
		Functions\when( 'get_post_type_archive_link' )->alias( static fn ( string $type ): string => 'https://example.com/' . $type . '/' );
		Functions\when( 'get_object_taxonomies' )->alias(
			static function ( string $type, mixed $output = 'names' ): array {
				$slugs = 'product' === $type ? [ 'product_cat', 'post_tag' ] : [];

				if ( 'objects' === $output ) {
					return array_map(
						static function ( string $slug ): object {
							$obj         = new \stdClass();
							$obj->name   = $slug;
							$obj->public = true;

							return $obj;
						},
						$slugs
					);
				}

				return $slugs;
			}
		);
		Functions\when( 'get_taxonomy' )->alias(
			static function ( string $tax ): ?object {
				$obj         = new \stdClass();
				$obj->name   = $tax;
				$obj->public = true;

				return $obj;
			}
		);
		Functions\when( 'get_the_terms' )->alias(
			static function ( int $postId, string $taxonomy ): mixed {
				if ( 91 !== $postId ) {
					return false;
				}

				if ( 'product_cat' === $taxonomy ) {
					$term           = new \stdClass();
					$term->term_id  = 5;
					$term->name     = 'Cats';
					$term->slug     = 'cats';
					$term->taxonomy = 'product_cat';

					return [ $term ];
				}

				return [];
			}
		);
		Functions\when( 'is_taxonomy_hierarchical' )->justReturn( true );
		Functions\when( 'get_ancestors' )->justReturn( [] );
		Functions\when( 'get_term_link' )->alias( static fn ( int $termId ): string => 'https://example.com/cat-' . $termId . '/' );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		PrimaryTerm::resetCache();
		WooGate::resetCache();
		WooBrandTaxonomy::resetCache();
		WooBrandTaxonomy::setSettings( null );
		WooShopResolver::resetCache();
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a product singular trail.
	 *
	 * @return array<int, string> Crumb labels.
	 */
	private function productTrail(): array {
		$q = Mockery::mock( WP_Query::class );
		$q->shouldReceive( 'is_singular' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_author' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_date' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_post_type_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( 91 )->byDefault();
		$q->shouldReceive( 'get_queried_object' )->andReturn(
			(object) [
				'ID'          => 91,
				'post_type'   => 'product',
				'post_title'  => 'Widget',
				'post_parent' => 0,
			]
		)->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		$ctx      = new Context( $q, new SettingsStore() );
		$settings = new BreadcrumbsSettings();
		$trail    = ( new TrailBuilder( $ctx, $settings ) )->build();

		return array_map( static fn ( $item ): string => $item->label(), $trail );
	}

	/**
	 * Product trail runs Home, Shop, archive, category, title.
	 */
	public function test_product_trail_includes_shop_and_category(): void {
		$this->assertSame( [ 'Home', 'Shop', 'Products', 'Cats', 'Widget' ], $this->productTrail() );
	}

	/**
	 * The product_cat default beats taxonomy registration order.
	 *
	 * Both taxonomies carry terms but post_tag registers first, so the
	 * core fallback would pick post_tag while the WooCommerce default
	 * keeps product_cat.
	 */
	public function test_primary_category_default_beats_registration_order(): void {
		Functions\when( 'get_object_taxonomies' )->alias(
			static function ( string $type, mixed $output = 'names' ): array {
				$slugs = 'product' === $type ? [ 'post_tag', 'product_cat' ] : [];

				if ( 'objects' === $output ) {
					return array_map(
						static function ( string $slug ): object {
							$obj         = new \stdClass();
							$obj->name   = $slug;
							$obj->public = true;

							return $obj;
						},
						$slugs
					);
				}

				return $slugs;
			}
		);
		Functions\when( 'get_the_terms' )->alias(
			static function ( int $postId, string $taxonomy ): mixed {
				if ( 91 !== $postId ) {
					return false;
				}

				$term           = new \stdClass();
				$term->taxonomy = $taxonomy;

				if ( 'post_tag' === $taxonomy ) {
					$term->term_id = 6;
					$term->name    = 'Tags';
					$term->slug    = 'tags';

					return [ $term ];
				}

				$term->term_id = 5;
				$term->name    = 'Cats';
				$term->slug    = 'cats';

				return [ $term ];
			}
		);

		$this->assertSame( [ 'Home', 'Shop', 'Products', 'Cats', 'Widget' ], $this->productTrail() );

		$this->wooEnabled = false;

		WooGate::resetCache();

		$this->assertSame( [ 'Home', 'Products', 'Tags', 'Widget' ], $this->productTrail() );
	}

	/**
	 * A closed gate keeps the core trail without the shop crumb.
	 */
	public function test_closed_gate_skips_shop_crumb(): void {
		$this->wooEnabled = false;

		WooGate::resetCache();

		$this->assertSame( [ 'Home', 'Products', 'Cats', 'Widget' ], $this->productTrail() );
	}

	/**
	 * A missing shop page keeps the core trail.
	 */
	public function test_missing_shop_keeps_core_trail(): void {
		$this->shopId = 0;

		WooShopResolver::resetCache();

		$this->assertSame( [ 'Home', 'Products', 'Cats', 'Widget' ], $this->productTrail() );
	}
}
