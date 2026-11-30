<?php
/**
 * Context tests.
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
use RankKernel\Modules\Metadata\TagsReplacer;
use RankKernel\Settings\SettingsStore;
use WP_Query;

/**
 * Context Test.
 */
final class ContextTest extends TestCase {
	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'esc_url_raw' )->alias( static fn ( string $v ): string => filter_var( $v, FILTER_SANITIZE_URL ) ? filter_var( $v, FILTER_SANITIZE_URL ) : '' );
		Functions\when( 'absint' )->alias( static fn ( mixed $v ): int => abs( (int) $v ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $s ): string => strip_tags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Make Query Singular.
	 *
	 * @param int $id Id.
	 * @return WP_Query The result.
	 */
	private function makeQuerySingular( int $id = 42 ): WP_Query {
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
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( $id )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();
		return $q;
	}

	/**
	 * Test meta performs exactly one get post meta.
	 */
	public function test_meta_performs_exactly_one_get_post_meta(): void {
		$query = $this->makeQuerySingular( 7 );
		Functions\when( 'get_query_var' )->justReturn( 0 );

		$settings = new SettingsStore();
		Functions\when( 'get_option' )->justReturn( [] );

		Functions\expect( 'get_post_meta' )->once()->with( 7, '_rankkernel_meta_data', true )->andReturn( [ 'title' => 'Hello' ] );

		$ctx = new Context( $query, $settings );
		$a   = $ctx->meta();
		$b   = $ctx->meta();

		$this->assertSame( $a, $b );
		$this->assertSame( 'Hello', $a['title'] );
	}

	/**
	 * Test meta term performs one get term meta.
	 */
	public function test_meta_term_performs_one_get_term_meta(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 99 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		Functions\expect( 'get_term_meta' )->once()->with( 99, '_rankkernel_term_data', true )->andReturn( [ 'title' => 'Term Title' ] );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );
		$meta     = $ctx->meta();

		$this->assertSame( 'Term Title', $meta['title'] );

		// Second call should not trigger another get_term_meta.
		$meta2 = $ctx->meta();
		$this->assertSame( $meta, $meta2 );
	}

	/**
	 * Test hash stable.
	 */
	public function test_hash_stable(): void {
		$query = $this->makeQuerySingular( 1 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( $ctx->hash(), $ctx->hash() );
	}

	/**
	 * Test og image fallback chain payload image.
	 */
	public function test_og_image_fallback_chain_payload_image(): void {
		$query = $this->makeQuerySingular( 5 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\expect( 'get_post_meta' )->once()->andReturn(
			[
				'og' => [
					'image'    => 'https://example.com/payload.jpg',
					'image_id' => 0,
				],
			]
		);

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/payload.jpg', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId() );
	}

	/**
	 * Test og image fallback chain attachment id.
	 */
	public function test_og_image_fallback_chain_attachment_id(): void {
		$query = $this->makeQuerySingular( 6 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\expect( 'get_post_meta' )->once()->andReturn(
			[
				'og' => [
					'image'    => '',
					'image_id' => 123,
				],
			]
		);
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/attach.jpg' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/attach.jpg', $ctx->ogImage() );
		$this->assertSame( 123, $ctx->ogImageAttachmentId() );
	}

	/**
	 * Test og image fallback featured.
	 */
	public function test_og_image_fallback_featured(): void {
		$query = $this->makeQuerySingular( 8 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\expect( 'get_post_meta' )->once()->andReturn(
			[
				'og' => [
					'image'    => '',
					'image_id' => 0,
				],
			]
		);
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 999 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/featured.jpg' );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/featured.jpg', $ctx->ogImage() );
		$this->assertSame( 999, $ctx->ogImageAttachmentId() );
	}

	/**
	 * Test og image custom url with featured dims not paired.
	 */
	public function test_og_image_custom_url_with_featured_dims_not_paired(): void {
		$query = $this->makeQuerySingular( 9 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\expect( 'get_post_meta' )->once()->andReturn(
			[
				'og' => [
					'image'    => 'https://example.com/custom.jpg',
					'image_id' => 123,
				],
			]
		);
		// wp_get_attachment_image_url should NOT be called for custom URL case (id ignored).
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/should-not-be-used.jpg' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 999 );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/custom.jpg', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId(), 'custom URL must have attachment id 0' );
	}

	/**
	 * Test og image both set prefers custom url.
	 */
	public function test_og_image_both_set_prefers_custom_url(): void {
		$query = $this->makeQuerySingular( 10 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\expect( 'get_post_meta' )->once()->andReturn(
			[
				'og' => [
					'image'    => 'https://example.com/custom2.jpg',
					'image_id' => 55,
				],
			]
		);
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/from-id.jpg' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		// Custom URL wins, id must be 0.
		$this->assertSame( 'https://example.com/custom2.jpg', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId() );
	}

	/**
	 * Test permalink author archive.
	 */
	public function test_permalink_author_archive(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_author' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_date' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_post_type_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 7 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( null )->byDefault();
		$query->shouldReceive( 'get_queried_object' )->andReturn( (object) [ 'ID' => 7 ] )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/john/' );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/author/john/', $ctx->permalink() );
		$this->assertSame( 'archive', $ctx->queriedType() );
	}

	/**
	 * Test permalink home for home type.
	 */
	public function test_permalink_home_for_home_type(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 0 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( null )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/', $ctx->permalink() );
	}

	/**
	 * Test posts page permalink returns page for posts.
	 */
	public function test_posts_page_permalink_returns_page_for_posts(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 0 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( null )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) {
				if ( 'page_for_posts' === $key ) {
					return 42;
				}
				return $fallback;
			}
		);
		Functions\when( 'get_permalink' )->alias(
			static function ( int $id ): string {
				if ( 42 === $id ) {
					return 'https://example.com/blog/';
				}
				return '';
			}
		);
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertSame( 'https://example.com/blog/', $ctx->permalink() );
	}

	/**
	 * Test resolved memoized by hash field.
	 */
	public function test_resolved_memoized_by_hash_field(): void {
		$query = $this->makeQuerySingular( 1 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'get_the_title' )->justReturn( 'Title' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_the_date' )->justReturn( '2026-01-01' );
		Functions\when( 'get_the_author' )->justReturn( 'Author' );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'date_i18n' )->justReturn( 'Jan 1' );

		$callCount = 0;
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $val ) use ( &$callCount ) {
				if ( 'rankkernel/tokens' === $hook ) {
					++$callCount;
				}
				return $val;
			}
		);

		$settings = new SettingsStore();
		$replacer = new TagsReplacer();
		$ctx      = new Context( $query, $settings, $replacer );

		$a = $ctx->resolved( 'title', '%%title%%' );
		$b = $ctx->resolved( 'title', '%%title%%' );

		$this->assertSame( $a, $b );
		$this->assertSame( 1, $callCount );
	}

	/**
	 * Make a term archive query.
	 *
	 * @param int    $id   Term id.
	 * @param string $name Term name.
	 * @return WP_Query The result.
	 */
	private function makeQueryTerm( int $id = 9, string $name = 'News' ): WP_Query {
		$q = Mockery::mock( WP_Query::class );
		$q->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_category' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_author' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( $id )->byDefault();
		$q->shouldReceive( 'get_queried_object' )->andReturn( (object) [ 'name' => $name ] )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		return $q;
	}

	/**
	 * Make an author archive query.
	 *
	 * @param int $id Author id.
	 * @return WP_Query The result.
	 */
	private function makeQueryAuthor( int $id = 5 ): WP_Query {
		$q = Mockery::mock( WP_Query::class );
		$q->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_author' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_post_type_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( $id )->byDefault();
		$q->shouldReceive( 'get_queried_object' )->andReturn( (object) [ 'ID' => $id ] )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		return $q;
	}

	/**
	 * Test title on a term archive returns the term name, never a colliding post title.
	 */
	public function test_title_on_term_archive_returns_term_name(): void {
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		// A post with this id exists and would win the old buggy path.
		Functions\when( 'get_the_title' )->justReturn( 'Colliding Post Title' );

		$settings = new SettingsStore();
		$ctx      = new Context( $this->makeQueryTerm( 9, 'News' ), $settings );

		$this->assertSame( 'term', $ctx->queriedType() );
		$this->assertSame( 'News', $ctx->title() );
	}

	/**
	 * Test title on an author archive returns the author display name.
	 */
	public function test_title_on_author_archive_returns_display_name(): void {
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_the_title' )->justReturn( 'Colliding Post Title' );
		Functions\when( 'get_the_author_meta' )->alias(
			static fn ( string $field, int $id ): string => 'display_name' === $field && 5 === $id ? 'Jane Doe' : ''
		);

		$settings = new SettingsStore();
		$ctx      = new Context( $this->makeQueryAuthor( 5 ), $settings );

		$this->assertSame( 'Jane Doe', $ctx->authorDisplayName() );
		$this->assertSame( 'Jane Doe', $ctx->title() );
	}

	/**
	 * Test title on a singular post still resolves the post title.
	 */
	public function test_title_on_singular_post_unchanged(): void {
		$query = $this->makeQuerySingular( 42 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_the_title' )->justReturn( 'Post Title' );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'Post Title', $ctx->title() );
	}

	/**
	 * Test a JSON string meta row decodes through meta() with one read.
	 */
	public function test_meta_decodes_json_string_row(): void {
		$query = $this->makeQuerySingular( 7 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- unit tests run without WordPress loaded, wp_json_encode is unavailable here.
		$raw = (string) json_encode( [ 'title' => 'From JSON' ] );

		Functions\expect( 'get_post_meta' )->once()->with( 7, '_rankkernel_meta_data', true )->andReturn( $raw );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'From JSON', $ctx->meta()['title'] );
		$this->assertSame( 'From JSON', $ctx->meta()['title'] );
	}

	/**
	 * Test a serialized string meta row decodes through meta().
	 */
	public function test_meta_decodes_serialized_string_row(): void {
		$query = $this->makeQuerySingular( 8 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		$raw = serialize( [ 'title' => 'From Serialized' ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- test fixture uses the existing stored serialization format.

		Functions\when( 'get_post_meta' )->justReturn( $raw );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'From Serialized', $ctx->meta()['title'] );
	}

	/**
	 * Test a term archive never reads a post excerpt.
	 *
	 * The queried id is a term id here. Reading it as a post id resolves an
	 * unrelated post that shares the number and publishes its body text as
	 * the taxonomy archive meta description.
	 */
	public function test_excerpt_is_empty_on_a_term_archive(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 7 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		// Post 7 exists on a real site. Reading it here is the defect.
		Functions\expect( 'get_the_excerpt' )->never();
		Functions\expect( 'get_post_field' )->never();

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'term', $ctx->queriedType() );
		$this->assertSame( 7, $ctx->queriedId(), 'the id is a term id, not a post id' );
		$this->assertSame( '', $ctx->excerpt() );
	}

	/**
	 * Test an author archive never reads a post excerpt.
	 */
	public function test_excerpt_is_empty_on_an_author_archive(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 3 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		Functions\expect( 'get_the_excerpt' )->never();
		Functions\expect( 'get_post_field' )->never();

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'archive', $ctx->queriedType() );
		$this->assertSame( '', $ctx->excerpt() );
	}

	/**
	 * Test a singular post still resolves its excerpt.
	 */
	public function test_excerpt_still_resolves_on_a_singular_post(): void {
		$query = $this->makeQuerySingular( 42 );

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_the_excerpt' )->justReturn( 'The real excerpt.' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( string $t ): string => $t );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'The real excerpt.', $ctx->excerpt() );
	}

	/**
	 * Make a static front page query: a singular page that is also the front.
	 *
	 * @param int $id Page id.
	 * @return WP_Query The result.
	 */
	private function makeQueryFrontPage( int $id = 67 ): WP_Query {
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
		$q->shouldReceive( 'is_front_page' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( $id )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();
		return $q;
	}

	/**
	 * Test a static front page types as home, not as a post.
	 */
	public function test_static_front_page_types_as_home(): void {
		$query = $this->makeQueryFrontPage();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'home', $ctx->queriedType() );
	}

	/**
	 * Test the front page title drops the CMS page title.
	 */
	public function test_front_page_title_drops_cms_page_title(): void {
		$query = $this->makeQueryFrontPage();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_the_title' )->justReturn( 'Home' );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( '', $ctx->title() );
	}

	/**
	 * Make a post type archive query.
	 *
	 * @param string $postType Post type.
	 * @return WP_Query The result.
	 */
	private function makeQueryPostTypeArchive( string $postType = 'project' ): WP_Query {
		$q = Mockery::mock( WP_Query::class );
		$q->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_post_type_archive' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( 0 )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();
		$q->shouldReceive( 'get' )->with( 'post_type' )->andReturn( $postType )->byDefault();
		return $q;
	}

	/**
	 * Test a post type archive title uses the post type label.
	 */
	public function test_post_type_archive_title_uses_post_type_label(): void {
		$query = $this->makeQueryPostTypeArchive( 'project' );

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_post_type_object' )->alias(
			static function (): object {
				return (object) [
					'labels'      => (object) [ 'name' => 'Work' ],
					'label'       => 'Projects',
					'has_archive' => true,
				];
			}
		);

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'archive', $ctx->queriedType() );
		$this->assertSame( 'Work', $ctx->title() );
	}

	/**
	 * Test repeated query helpers hit the query once for both home and singular queries.
	 */
	public function test_repeated_query_helpers_hit_the_query_once(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_preview' )->once()->andReturn( false );
		$query->shouldReceive( 'is_feed' )->once()->andReturn( false );
		$query->shouldReceive( 'is_search' )->once()->andReturn( false );
		$query->shouldReceive( 'is_404' )->once()->andReturn( false );
		$query->shouldReceive( 'is_home' )->once()->andReturn( true );
		$query->shouldReceive( 'get_queried_object_id' )->once()->andReturn( 0 );

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertSame( 0, $ctx->queriedId() );
		$this->assertSame( 0, $ctx->queriedId() );

		// Singular query test case verifying strict once() call on is_singular and delegation.
		$singularQuery = Mockery::mock( WP_Query::class );
		$singularQuery->shouldReceive( 'is_preview' )->once()->andReturn( false );
		$singularQuery->shouldReceive( 'is_feed' )->once()->andReturn( false );
		$singularQuery->shouldReceive( 'is_search' )->once()->andReturn( false );
		$singularQuery->shouldReceive( 'is_404' )->once()->andReturn( false );
		$singularQuery->shouldReceive( 'is_home' )->once()->andReturn( false );
		$singularQuery->shouldReceive( 'is_front_page' )->once()->andReturn( false );
		$singularQuery->shouldReceive( 'is_singular' )->once()->andReturn( true );
		$singularQuery->shouldReceive( 'get_queried_object_id' )->once()->andReturn( 42 );

		$ctxSingular = new Context( $singularQuery, $settings );

		$this->assertSame( 'post', $ctxSingular->queriedType() );
		$this->assertSame( 'post', $ctxSingular->queriedType() );
		$this->assertTrue( $ctxSingular->isSingular() );
		$this->assertTrue( $ctxSingular->isSingular() );
		$this->assertSame( 42, $ctxSingular->queriedId() );
		$this->assertSame( 42, $ctxSingular->queriedId() );
	}

	/**
	 * Build a settings store fed by a get_option stub with the given overrides.
	 *
	 * @param array<string, mixed> $overrides Stored setting overrides.
	 * @return SettingsStore The result.
	 */
	private function makeSettingsWithOverrides( array $overrides = [] ): SettingsStore {
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( $overrides ) {
				if ( 'rankkernel_settings' === $key ) {
					return $overrides;
				}

				return $fallback;
			}
		);

		return new SettingsStore();
	}

	/**
	 * Make a latest posts homepage query.
	 *
	 * @return WP_Query The result.
	 */
	private function makeQueryHome(): WP_Query {
		$q = Mockery::mock( WP_Query::class );
		$q->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_home' )->andReturn( true )->byDefault();
		$q->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( 0 )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		return $q;
	}

	/**
	 * M-5 case 1: a valid global URL resolves even when the id key is zero.
	 */
	public function test_global_default_image_url_resolves_with_zero_id(): void {
		$query = $this->makeQuerySingular( 5 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\expect( 'wp_get_attachment_image_url' )->never();

		$settings = $this->makeSettingsWithOverrides(
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 0,
			]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/default.jpg', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId(), 'a URL only default must carry attachment id 0' );
	}

	/**
	 * M-5 case 2: a valid global URL resolves when the id key is absent.
	 */
	public function test_global_default_image_url_resolves_with_id_key_absent(): void {
		$query = $this->makeQuerySingular( 6 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$settings = $this->makeSettingsWithOverrides(
			[ 'social_default_image' => 'https://example.com/no-id.jpg' ]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/no-id.jpg', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId() );
	}

	/**
	 * M-5 case 3: an external HTTPS image URL is accepted as the global default.
	 */
	public function test_global_default_image_external_https_url(): void {
		$query = $this->makeQuerySingular( 7 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$settings = $this->makeSettingsWithOverrides(
			[ 'social_default_image' => 'https://cdn.example.org/social/og-card.png' ]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://cdn.example.org/social/og-card.png', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId() );
	}

	/**
	 * M-5 case 4: a media library style URL resolves without an attachment id.
	 */
	public function test_global_default_image_media_url_without_attachment_id(): void {
		$query = $this->makeQuerySingular( 8 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$url      = 'https://example.com/wp-content/uploads/2026/01/social-card.jpg';
		$settings = $this->makeSettingsWithOverrides( [ 'social_default_image' => $url ] );
		$ctx      = new Context( $query, $settings );

		$this->assertSame( $url, $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId(), 'no attachment id is reverse looked up from a media URL' );
	}

	/**
	 * M-5 case 5: a global URL plus a positive id keeps the existing id behavior.
	 */
	public function test_global_default_image_url_with_positive_id_keeps_id(): void {
		$query = $this->makeQuerySingular( 9 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/default.jpg' );
		Functions\expect( 'wp_get_attachment_image_url' )->never();

		$settings = $this->makeSettingsWithOverrides(
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 42,
			]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/default.jpg', $ctx->ogImage() );
		$this->assertSame( 42, $ctx->ogImageAttachmentId() );
	}

	/**
	 * M-5 case 6: an empty URL and empty id keep the empty fallback.
	 */
	public function test_global_default_image_empty_url_and_empty_id(): void {
		$query = $this->makeQuerySingular( 10 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$settings = $this->makeSettingsWithOverrides(
			[
				'social_default_image'    => '',
				'social_default_image_id' => 0,
			]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( '', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId() );
	}

	/**
	 * M-5 case 7: a deleted per post attachment falls through to the URL only default.
	 */
	public function test_global_default_image_reached_when_per_post_attachment_is_deleted(): void {
		$query = $this->makeQuerySingular( 11 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn(
			[
				'og' => [
					'image'    => '',
					'image_id' => 505,
				],
			]
		);
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( '' );

		$settings = $this->makeSettingsWithOverrides(
			[ 'social_default_image' => 'https://example.com/fallback.jpg' ]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/fallback.jpg', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId() );
	}

	/**
	 * M-5 case 8: a per post custom URL wins over the global default.
	 */
	public function test_per_post_custom_url_precedes_global_default(): void {
		$query = $this->makeQuerySingular( 12 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn(
			[
				'og' => [
					'image'    => 'https://example.com/personal.jpg',
					'image_id' => 0,
				],
			]
		);
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$settings = $this->makeSettingsWithOverrides(
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 42,
			]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/personal.jpg', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId() );
	}

	/**
	 * M-5 case 9: a per post attachment wins over the global default.
	 */
	public function test_per_post_attachment_precedes_global_default(): void {
		$query = $this->makeQuerySingular( 13 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn(
			[
				'og' => [
					'image'    => '',
					'image_id' => 77,
				],
			]
		);
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/post-attachment.jpg' );

		$settings = $this->makeSettingsWithOverrides(
			[ 'social_default_image' => 'https://example.com/default.jpg' ]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/post-attachment.jpg', $ctx->ogImage() );
		$this->assertSame( 77, $ctx->ogImageAttachmentId() );
	}

	/**
	 * M-5 case 10: a featured image wins over the global default.
	 */
	public function test_featured_image_precedes_global_default(): void {
		$query = $this->makeQuerySingular( 14 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 999 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/featured.jpg' );

		$settings = $this->makeSettingsWithOverrides(
			[ 'social_default_image' => 'https://example.com/default.jpg' ]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/featured.jpg', $ctx->ogImage() );
		$this->assertSame( 999, $ctx->ogImageAttachmentId() );
	}

	/**
	 * M-5 case 11: the URL only default resolves on home, posts and pages alike.
	 */
	public function test_global_default_url_only_resolves_on_home_post_and_page(): void {
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );

		$lookups = 0;
		Functions\when( 'wp_get_attachment_image_url' )->alias(
			static function () use ( &$lookups ): string {
				++$lookups;

				return '';
			}
		);

		$settings = $this->makeSettingsWithOverrides(
			[ 'social_default_image' => 'https://example.com/site-default.jpg' ]
		);

		$queries = [
			'home' => $this->makeQueryHome(),
			'post' => $this->makeQuerySingular( 15 ),
			'page' => $this->makeQuerySingular( 16 ),
		];

		foreach ( $queries as $type => $query ) {
			$ctx = new Context( $query, $settings );

			$this->assertSame( 'https://example.com/site-default.jpg', $ctx->ogImage(), $type );
			$this->assertSame( 0, $ctx->ogImageAttachmentId(), $type );
		}

		$this->assertSame( 0, $lookups, 'a URL only default must never trigger an attachment lookup' );
	}

	/**
	 * M-7: paged() reads the paged query variable from get_query_var.
	 */
	public function test_paged_reads_query_var(): void {
		Functions\when( 'get_query_var' )->alias(
			static function ( string $key, mixed $fallback = 0 ) {
				return 'paged' === $key ? 3 : $fallback;
			}
		);
		Functions\when( 'get_option' )->justReturn( [] );

		$ctx = new Context( $this->makeQueryHome(), new SettingsStore() );

		$this->assertSame( 3, $ctx->paged() );
	}

	/**
	 * M-7: paged() falls back to the injected query's paged variable.
	 */
	public function test_paged_falls_back_to_query_get(): void {
		$query = $this->makeQueryHome();
		$query->shouldReceive( 'get' )->with( 'paged' )->andReturn( 2 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		$ctx = new Context( $query, new SettingsStore() );

		$this->assertSame( 2, $ctx->paged() );
	}

	/**
	 * M-7: paged() bounds a negative value to zero.
	 */
	public function test_paged_bounds_negative_to_zero(): void {
		Functions\when( 'get_query_var' )->alias(
			static function ( string $key, mixed $fallback = 0 ) {
				return 'paged' === $key ? -5 : $fallback;
			}
		);
		Functions\when( 'get_option' )->justReturn( [] );

		$ctx = new Context( $this->makeQueryHome(), new SettingsStore() );

		$this->assertSame( 0, $ctx->paged() );
	}

	/**
	 * M-7: paginated() still reports true only above page 1.
	 */
	public function test_paginated_uses_paged_accessor(): void {
		Functions\when( 'get_option' )->justReturn( [] );

		foreach ( [
			0 => false,
			1 => false,
			2 => true,
			4 => true,
		] as $paged => $expected ) {
			Functions\when( 'get_query_var' )->alias(
				static function ( string $key, mixed $fallback = 0 ) use ( $paged ) {
					return 'paged' === $key ? $paged : $fallback;
				}
			);
			$ctx = new Context( $this->makeQueryHome(), new SettingsStore() );

			$this->assertSame( $expected, $ctx->paginated(), 'paged=' . (string) $paged );
		}
	}

	/**
	 * M-7 edge: paged() must weigh both the global and the injected query.
	 *
	 * The old paginated() fallback reported pagination when either source
	 * exceeded 1. A global value of 1 must not mask an injected query value
	 * of 2. Both sources are bounded and the larger usable page wins. Only
	 * the paged variable is read, never page or cpage.
	 */
	public function test_paged_uses_max_of_global_and_query_sources(): void {
		Functions\when( 'get_option' )->justReturn( [] );

		$cases = [
			'global one, query two'  => [ 1, 2, 2 ],
			'global two, query zero' => [ 2, 0, 2 ],
			'both zero'              => [ 0, 0, 0 ],
			'negative global'        => [ -5, 0, 0 ],
		];

		foreach ( $cases as $label => [ $global, $fromQuery, $expected ] ) {
			Functions\when( 'get_query_var' )->alias(
				static function ( string $key, mixed $fallback = 0 ) use ( $global ) {
					return 'paged' === $key ? $global : $fallback;
				}
			);

			$query = $this->makeQueryHome();
			$query->shouldReceive( 'get' )->with( 'paged' )->andReturn( $fromQuery );

			$ctx = new Context( $query, new SettingsStore() );

			$this->assertSame( $expected, $ctx->paged(), $label );
		}
	}

	/**
	 * M-7: a latest-posts homepage is a posts index.
	 */
	public function test_is_posts_index_true_for_latest_posts_home(): void {
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		$ctx = new Context( $this->makeQueryHome(), new SettingsStore() );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertTrue( $ctx->isPostsIndex() );
	}

	/**
	 * M-7: a separate posts page is a posts index even though is_front_page is false.
	 */
	public function test_is_posts_index_true_for_separate_posts_page(): void {
		$query = $this->makeQueryHome();
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		$ctx = new Context( $query, new SettingsStore() );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertFalse( (bool) $query->is_front_page() );
		$this->assertTrue( $ctx->isPostsIndex() );
	}

	/**
	 * M-7: a static front page is not a posts index.
	 */
	public function test_is_posts_index_false_for_static_front_page(): void {
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );

		$ctx = new Context( $this->makeQueryFrontPage(), new SettingsStore() );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertFalse( $ctx->isPostsIndex() );
	}

	/**
	 * RK-P2-16: a default URL that does not match its stored attachment id
	 * must discard the id so no wrong-image metadata can be derived.
	 */
	public function test_rkp216_mismatched_default_attachment_id_is_discarded(): void {
		$query = $this->makeQuerySingular( 5 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/other.jpg' );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/other-large.jpg' );

		$settings = $this->makeSettingsWithOverrides(
			[
				'social_default_image'    => 'https://example.com/configured.jpg',
				'social_default_image_id' => 91,
			]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 'https://example.com/configured.jpg', $ctx->ogImage() );
		$this->assertSame( 0, $ctx->ogImageAttachmentId(), 'an unmatched attachment id must be untrusted' );
		$this->assertSame( '', $ctx->ogImageAlt(), 'alt from an unmatched attachment must not leak' );
	}

	/**
	 * RK-P2-16: a configured URL matching the original attachment URL keeps
	 * the id.
	 */
	public function test_rkp216_matching_original_default_url_keeps_id(): void {
		$query = $this->makeQuerySingular( 5 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/default.jpg' );
		Functions\when( 'wp_get_attachment_image_url' )->alias(
			static fn ( int $id, string $size ): string => 'full' === $size
				? 'https://example.com/default.jpg'
				: 'https://example.com/default-large.jpg'
		);

		$settings = $this->makeSettingsWithOverrides(
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 42,
			]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 42, $ctx->ogImageAttachmentId() );
	}

	/**
	 * RK-P2-16: a configured URL matching only the large rendition keeps the
	 * id, validation is memoized, and a missing attachment discards it.
	 */
	public function test_rkp216_matching_large_default_url_and_memoization(): void {
		$query = $this->makeQuerySingular( 5 );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\expect( 'wp_get_attachment_url' )->once()->with( 42 )->andReturn( 'https://example.com/default-original.jpg' );
		Functions\expect( 'wp_get_attachment_image_url' )->twice()->andReturnUsing(
			static fn ( int $id, string $size ): string => 'large' === $size
				? 'https://example.com/default-large.jpg'
				: 'https://example.com/default-full.jpg'
		);

		$settings = $this->makeSettingsWithOverrides(
			[
				'social_default_image'    => 'https://example.com/default-large.jpg',
				'social_default_image_id' => 42,
			]
		);
		$ctx      = new Context( $query, $settings );

		$this->assertSame( 42, $ctx->ogImageAttachmentId() );
		$this->assertSame( 42, $ctx->ogImageAttachmentId(), 'validation must be memoized per context' );
	}
}
