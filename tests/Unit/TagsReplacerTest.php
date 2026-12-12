<?php
/**
 * TagsReplacer tests.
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
use RankKernel\Settings\SettingsStore;
use WP_Query;

/**
 * Tags Replacer Test.
 */
final class TagsReplacerTest extends TestCase {
	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		PrimaryTerm::resetCache();

		// The primary term resolver runs inside token resolution, so every
		// category token test needs its API surface stubbed. Defaults deny
		// everything, preserving the historical fallback behavior.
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
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Make Query.
	 *
	 * @param int    $id   Id.
	 * @param string $type Type.
	 * @return WP_Query The result.
	 */
	private function makeQuery( int $id = 1, string $type = 'home' ): WP_Query {
		$q = Mockery::mock( WP_Query::class );
		$q->shouldReceive( 'is_singular' )->andReturn( 'post' === $type )->byDefault();
		$q->shouldReceive( 'is_search' )->andReturn( 'search' === $type )->byDefault();
		$q->shouldReceive( 'is_404' )->andReturn( '404' === $type )->byDefault();
		$q->shouldReceive( 'is_feed' )->andReturn( 'feed' === $type )->byDefault();
		$q->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_home' )->andReturn( 'home' === $type )->byDefault();
		$q->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( $id )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();
		return $q;
	}

	/**
	 * Test the date token never calls get_the_date with a zero id.
	 *
	 * On a date or custom post type archive there is no queried post, so the
	 * id is zero. Core resolves a missing post to the loop global, which put
	 * an unrelated post date into the page title.
	 */
	public function test_date_token_on_archive_does_not_leak_the_loop_post_date(): void {
		$seen = [];

		Functions\when( 'get_the_date' )->alias(
			static function ( string $format = '', $post = null ) use ( &$seen ): mixed {
				$seen[] = $post;

				// Core returns the global post date when given no post.
				return 0 === $post ? 'September 28, 2026' : '2026-01-01';
			}
		);

		$ctx = $this->makeContext( $this->makeQuery( 0, 'archive' ) );

		$this->assertSame( '', ( new TagsReplacer() )->replace( $ctx, '%%date%%', 'title' ) );
		$this->assertNotContains( 0, $seen, 'get_the_date must never be called with id zero' );
	}

	/**
	 * Test the author token never falls back to the global authordata on an archive.
	 *
	 * The author accessor reads the global authordata, which on an archive is
	 * whichever post the loop last set.
	 */
	public function test_author_token_on_archive_does_not_leak_the_loop_post_author(): void {
		$called = false;

		Functions\when( 'get_the_author' )->alias(
			static function () use ( &$called ): string {
				$called = true;

				return 'Loop Post Author';
			}
		);

		$ctx = $this->makeContext( $this->makeQuery( 0, 'archive' ) );

		$this->assertSame( '', ( new TagsReplacer() )->replace( $ctx, '%%author%%', 'title' ) );
		$this->assertFalse( $called, 'get_the_author must not be called without a queried post' );
	}

	/**
	 * Make Context.
	 *
	 * @param WP_Query $query Query.
	 * @return Context The result.
	 */
	private function makeContext( WP_Query $query ): Context {
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'get_the_title' )->justReturn( 'My Title' );
		Functions\when( 'get_the_excerpt' )->justReturn( 'Excerpt here' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_the_date' )->justReturn( '2026-01-01' );
		Functions\when( 'get_the_author' )->justReturn( 'Author' );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'date_i18n' )->justReturn( 'January 1, 2026' );
		Functions\when( 'is_feed' )->justReturn( false );

		$settings = new SettingsStore();
		return new Context( $query, $settings );
	}

	/**
	 * Test memoization same ctx field invokes filter once.
	 */
	public function test_memoization_same_ctx_field_invokes_filter_once(): void {
		$query    = $this->makeQuery( 1, 'home' );
		$ctx      = $this->makeContext( $query );
		$replacer = new TagsReplacer();

		$callCount = 0;
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( &$callCount ) {
				if ( 'rankkernel/tokens' === $hook ) {
					++$callCount;
				}
				return $value;
			}
		);

		$a = $replacer->replace( $ctx, '%%title%% %%sep%% %%sitename%%', 'title' );
		$b = $replacer->replace( $ctx, '%%title%% %%sep%% %%sitename%%', 'title' );

		$this->assertSame( $a, $b );
		$this->assertSame( 1, $callCount, 'apply_filters should be called once due to memoization' );
	}

	/**
	 * Test memoization different field separate.
	 */
	public function test_memoization_different_field_separate(): void {
		$query    = $this->makeQuery( 2, 'home' );
		$ctx      = $this->makeContext( $query );
		$replacer = new TagsReplacer();

		$callCount = 0;
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $value ) use ( &$callCount ) {
				if ( 'rankkernel/tokens' === $hook ) {
					++$callCount;
				}
				return $value;
			}
		);

		$replacer->replace( $ctx, '%%title%%', 'title' );
		$replacer->replace( $ctx, '%%title%%', 'description' );

		$this->assertSame( 2, $callCount );
	}

	/**
	 * Test unknown token stripped.
	 */
	public function test_unknown_token_stripped(): void {
		$query    = $this->makeQuery( 3, 'home' );
		$ctx      = $this->makeContext( $query );
		$replacer = new TagsReplacer();

		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );

		$result = $replacer->replace( $ctx, 'Hello %%unknown%% world', 'field' );

		$this->assertSame( 'Hello  world', $result );
	}

	/**
	 * Registered-token syntax never leaks, even in uppercase or with digits.
	 *
	 * Unknown names in token shape resolve empty, while deliberate literal
	 * text without the token shape stays literal.
	 */
	public function test_token_contract_never_leaks_registered_syntax(): void {
		$query    = $this->makeQuery( 6, 'post' );
		$ctx      = $this->makeContext( $query );
		$replacer = new TagsReplacer();

		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );

		$this->assertSame( 'My Title', $replacer->replace( $ctx, '%%TITLE%%', 'case_title' ) );
		$this->assertSame( '', $replacer->replace( $ctx, '%%FOOBAR%%', 'case_unknown' ) );
		$this->assertSame( '', $replacer->replace( $ctx, '%%title2%%', 'digit_unknown' ) );
		$this->assertSame( 'Save 50%% today', $replacer->replace( $ctx, 'Save 50%% today', 'literal_percent' ) );
		$this->assertSame( '%% not a token %%', $replacer->replace( $ctx, '%% not a token %%', 'literal_spaced' ) );
		$this->assertSame( '%%wc-price%%', $replacer->replace( $ctx, '%%wc-price%%', 'literal_dash' ) );
	}

	/**
	 * Different templates on the same field resolve independently.
	 *
	 * The memo key includes the template, so a product template resolving
	 * empty never blocks the generic template fallback on the same field.
	 */
	public function test_memo_includes_template_for_same_field(): void {
		$query    = $this->makeQuery( 7, 'post' );
		$ctx      = $this->makeContext( $query );
		$replacer = new TagsReplacer();

		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );

		$empty = $replacer->replace( $ctx, '%%unknown%%', 'description' );

		$this->assertSame( '', $empty );
		$this->assertSame( 'My Title', $replacer->replace( $ctx, '%%title%%', 'description' ) );
	}

	/**
	 * Test custom token via filter resolves.
	 */
	public function test_custom_token_via_filter_resolves(): void {
		$query    = $this->makeQuery( 4, 'home' );
		$ctx      = $this->makeContext( $query );
		$replacer = new TagsReplacer();

		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, $map ) {
				if ( 'rankkernel/tokens' === $hook && is_array( $map ) ) {
					$map['custom'] = 'CustomVal';
					return $map;
				}
				return $map;
			}
		);

		$result = $replacer->replace( $ctx, 'X %%custom%% Y', 'field2' );

		$this->assertSame( 'X CustomVal Y', $result );
	}

	/**
	 * Test token caching reuses individual token values across different fields.
	 */
	public function test_token_caching_across_different_fields(): void {
		$query    = $this->makeQuery( 5, 'post' );
		$ctx      = $this->makeContext( $query );
		$replacer = new TagsReplacer();

		$categoryCallCount = 0;
		Functions\when( 'get_the_category' )->alias(
			static function () use ( &$categoryCallCount ) {
				++$categoryCallCount;
				return [ (object) [ 'name' => 'News' ] ];
			}
		);

		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, $map ) => $map );

		$res1 = $replacer->replace( $ctx, 'Cat: %%category%%', 'field1' );
		$res2 = $replacer->replace( $ctx, 'Category: %%category%%', 'field2' );

		$this->assertSame( 'Cat: News', $res1 );
		$this->assertSame( 'Category: News', $res2 );
		$this->assertSame( 1, $categoryCallCount, 'get_the_category should be invoked only once due to token caching' );
	}

	/**
	 * Test cached token values stay isolated between contexts.
	 */
	public function test_cached_token_values_stay_isolated_between_contexts(): void {
		$replacer = new TagsReplacer();
		$ctxA     = $this->makeContext( $this->makeQuery( 10, 'post' ) );
		$ctxB     = $this->makeContext( $this->makeQuery( 20, 'post' ) );

		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );
		Functions\when( 'get_the_category' )->alias(
			static fn ( int $id ): array => [ (object) [ 'name' => 10 === $id ? 'News' : 'Sports' ] ]
		);

		$this->assertSame( 'News', $replacer->replace( $ctxA, '%%category%%', 'title' ) );
		$this->assertSame( 'Sports', $replacer->replace( $ctxB, '%%category%%', 'title' ) );
		$this->assertSame( 'News', $replacer->replace( $ctxA, '%%category%%', 'description' ) );
	}

	/**
	 * Test clear memo also drops the cached token values.
	 */
	public function test_clear_memo_drops_the_cached_token_values(): void {
		$replacer = new TagsReplacer();
		$ctx      = $this->makeContext( $this->makeQuery( 10, 'post' ) );

		$categoryCallCount = 0;

		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );
		Functions\when( 'get_the_category' )->alias(
			static function () use ( &$categoryCallCount ): array {
				++$categoryCallCount;

				return [ (object) [ 'name' => 'News' ] ];
			}
		);

		$replacer->replace( $ctx, '%%category%%', 'title' );
		$replacer->replace( $ctx, '%%category%%', 'description' );

		$this->assertSame( 1, $categoryCallCount, 'A second field on the same context must reuse the cached token value.' );

		$replacer->clearMemo();

		$replacer->replace( $ctx, '%%category%%', 'title' );

		$this->assertSame( 2, $categoryCallCount, 'Clearing the memo must drop the cached token values as well.' );
	}

	/**
	 * Make a term archive query.
	 *
	 * @param int    $id   Term id.
	 * @param string $name Term name.
	 * @return WP_Query The result.
	 */
	private function makeTermQuery( int $id = 9, string $name = 'News' ): WP_Query {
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
	private function makeAuthorQuery( int $id = 5 ): WP_Query {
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
		$q->shouldReceive( 'get_queried_object_id' )->andReturn( $id )->byDefault();
		$q->shouldReceive( 'get_queried_object' )->andReturn( (object) [ 'ID' => $id ] )->byDefault();
		$q->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		return $q;
	}

	/**
	 * Test the author token on an author archive returns the author name.
	 */
	public function test_author_token_on_author_archive_returns_display_name(): void {
		$ctx = $this->makeContext( $this->makeAuthorQuery( 5 ) );

		Functions\when( 'get_the_author_meta' )->alias(
			static fn ( string $field, int $id ): string => 'display_name' === $field && 5 === $id ? 'Jane Doe' : ''
		);
		// The colliding post author must never win on an author archive.
		Functions\when( 'get_post_field' )->alias(
			static fn ( string $field, int $id ): string => 'post_author' === $field && $id > 0 ? '77' : ''
		);

		$replacer = new TagsReplacer();

		$this->assertSame( 'Jane Doe', $replacer->replace( $ctx, '%%author%%', 'title' ) );
	}

	/**
	 * Test the category token on a term archive returns the term name.
	 */
	public function test_category_token_on_term_archive_returns_term_name(): void {
		$ctx = $this->makeContext( $this->makeTermQuery( 9, 'News' ) );

		Functions\when( 'get_the_category' )->alias(
			static fn ( int $id ): array => $id > 0 ? [ (object) [ 'name' => 'Colliding Category' ] ] : []
		);

		$replacer = new TagsReplacer();

		$this->assertSame( 'News', $replacer->replace( $ctx, '%%category%%', 'title' ) );
	}

	/**
	 * Test the author token on a term archive never reads the term id as a post id.
	 *
	 * Term and post ids both start at 1, so the collision fires on the
	 * default configuration sitewide.
	 */
	public function test_author_token_on_term_archive_never_reads_the_term_id_as_a_post_id(): void {
		$ctx = $this->makeContext( $this->makeTermQuery( 9, 'News' ) );

		$postLookups = [];

		Functions\when( 'get_post_field' )->alias(
			static function ( string $field, int $id ) use ( &$postLookups ): string {
				$postLookups[] = $id;

				// The colliding post author must never win on a term archive.
				return 'post_author' === $field && $id > 0 ? '77' : '';
			}
		);
		Functions\when( 'get_the_author_meta' )->justReturn( 'Colliding Author' );

		$replacer = new TagsReplacer();

		$this->assertSame( '', $replacer->replace( $ctx, '%%author%%', 'title' ) );
		$this->assertNotContains( 9, $postLookups, 'The term id must never be read as a post id' );
	}

	/**
	 * Test the author token on a singular post is unchanged.
	 */
	public function test_author_token_on_singular_post_unchanged(): void {
		$ctx = $this->makeContext( $this->makeQuery( 42, 'post' ) );

		Functions\when( 'get_post_field' )->alias(
			static fn ( string $field, int $id ): string => 'post_author' === $field && 42 === $id ? '7' : ''
		);
		Functions\when( 'get_the_author_meta' )->alias(
			static fn ( string $field, int $id ): string => 'display_name' === $field && 7 === $id ? 'Post Author' : ''
		);

		$replacer = new TagsReplacer();

		$this->assertSame( 'Post Author', $replacer->replace( $ctx, '%%author%%', 'title' ) );
	}

	/**
	 * Test the category token on a singular post is unchanged.
	 */
	public function test_category_token_on_singular_post_unchanged(): void {
		$ctx = $this->makeContext( $this->makeQuery( 42, 'post' ) );

		Functions\when( 'get_the_category' )->alias(
			static fn ( int $id ): array => 42 === $id ? [ (object) [ 'name' => 'Tech' ] ] : []
		);

		$replacer = new TagsReplacer();

		$this->assertSame( 'Tech', $replacer->replace( $ctx, '%%category%%', 'title' ) );
	}

	/**
	 * Every supported token resolves a real value in its correct context.
	 *
	 * One assertion per built in token proves the backend resolves each
	 * token the editor advertises, including %%currentdate%% which the
	 * editor previously did not offer.
	 */
	public function test_every_supported_token_resolves_a_real_value(): void {
		$ctx = $this->makeContext( $this->makeQuery( 42, 'post' ) );

		Functions\when( 'get_the_title' )->justReturn( 'Real Title' );
		Functions\when( 'get_the_excerpt' )->justReturn( 'Real excerpt' );
		Functions\when( 'get_the_date' )->justReturn( '2026-01-01' );
		Functions\when( 'get_the_author' )->justReturn( 'Real Author' );
		Functions\when( 'get_the_category' )->justReturn( [ (object) [ 'name' => 'News' ] ] );
		Functions\when( 'get_query_var' )->alias(
			static function ( string $queryVar, mixed $fallback = '' ): mixed {
				if ( 'paged' === $queryVar ) {
					return 2;
				}

				if ( 'max_num_pages' === $queryVar ) {
					return 5;
				}

				return $fallback;
			}
		);
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );

		$expected = [
			'title'       => 'Real Title',
			'sitename'    => 'My Site',
			'sep'         => '–',
			'excerpt'     => 'Real excerpt',
			'date'        => '2026-01-01',
			'author'      => 'Real Author',
			'category'    => 'News',
			'page'        => 'Page 2 of 5',
			'currentdate' => 'January 1, 2026',
		];

		// The canonical backend list must cover every expectation exactly.
		$this->assertSame( array_keys( $expected ), TagsReplacer::SUPPORTED_TOKENS );

		$replacer = new TagsReplacer();

		foreach ( $expected as $token => $value ) {
			$this->assertSame( $value, $replacer->replace( $ctx, '%%' . $token . '%%', 'field_' . $token ), 'token ' . $token );
		}
	}

	/**
	 * Test selective token resolution skips unused tokens like category or author.
	 *
	 * @return void
	 */
	public function test_selective_token_resolution_skips_unused_tokens(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$categoryCallCount = 0;
		$authorCallCount   = 0;

		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'get_the_category' )->alias(
			static function () use ( &$categoryCallCount ): array {
				++$categoryCallCount;

				return [ (object) [ 'name' => 'Should Not Be Called' ] ];
			}
		);
		Functions\when( 'get_the_author' )->alias(
			static function () use ( &$authorCallCount ): string {
				++$authorCallCount;

				return 'Should Not Be Called';
			}
		);

		Functions\when( 'get_the_title' )->justReturn( 'Title Only' );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value = null ): mixed => $value );

		$result = $replacer->replace( $ctx, '%%title%% %%sep%% %%sitename%%', 'title' );

		$this->assertSame( 'Title Only – My Site', $result );
		$this->assertSame( 0, $categoryCallCount, 'Unused token %category% must not be evaluated when not in template.' );
		$this->assertSame( 0, $authorCallCount, 'Unused token %author% must not be evaluated when not in template.' );
	}

	/**
	 * Test a registered token filter receives the complete supported token map.
	 *
	 * Selective resolution must never shrink what a filter callback sees, so a
	 * registered callback switches the replacer back to full resolution.
	 *
	 * @return void
	 */
	public function test_registered_token_filter_receives_complete_supported_map(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$captured = null;

		Functions\when( 'has_filter' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value = null ) use ( &$captured ): mixed {
				if ( 'rankkernel/tokens' === $hook && is_array( $value ) ) {
					$captured = $value;
				}

				return $value;
			}
		);

		$result = $replacer->replace( $ctx, '%%title%%', 'title' );

		$this->assertSame( 'My Title', $result );
		$this->assertIsArray( $captured, 'The token filter must be applied.' );
		$this->assertSame(
			TagsReplacer::SUPPORTED_TOKENS,
			array_keys( $captured ),
			'A registered token filter must receive the complete supported token map.'
		);
	}

	/**
	 * Test an all hook callback receives the complete supported token map.
	 *
	 * WordPress runs `all` callbacks for every filter in apply_filters(), so a
	 * callback on that hook can observe the map and must see it complete too.
	 *
	 * @return void
	 */
	public function test_all_hook_callback_receives_complete_supported_map(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$captured = null;

		Functions\when( 'has_filter' )->alias(
			static fn ( string $hook ): bool => 'all' === $hook
		);
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value = null ) use ( &$captured ): mixed {
				if ( 'rankkernel/tokens' === $hook && is_array( $value ) ) {
					$captured = $value;
				}

				return $value;
			}
		);

		$result = $replacer->replace( $ctx, '%%title%%', 'title' );

		$this->assertSame( 'My Title', $result );
		$this->assertIsArray( $captured, 'The token filter must be applied.' );
		$this->assertSame(
			TagsReplacer::SUPPORTED_TOKENS,
			array_keys( $captured ),
			'A callback on the all hook must still receive the complete supported token map.'
		);
	}

	/**
	 * Test delimiterless template skips filter and token resolution when unobserved.
	 *
	 * @return void
	 */
	public function test_delimiterless_template_skips_filter_and_resolvers_when_unobserved(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$filterCalled = false;
		$titleCalled  = false;

		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value = null ) use ( &$filterCalled ): mixed {
				if ( 'rankkernel/tokens' === $hook ) {
					$filterCalled = true;
				}

				return $value;
			}
		);
		Functions\when( 'get_the_title' )->alias(
			static function () use ( &$titleCalled ): string {
				$titleCalled = true;

				return 'Title';
			}
		);

		$template = 'Plain Static Title Without Delimiters';
		$result   = $replacer->replace( $ctx, $template, 'title' );

		$this->assertSame( $template, $result );
		$this->assertFalse( $filterCalled, 'apply_filters must not be called when template lacks delimiters and no filter is registered.' );
		$this->assertFalse( $titleCalled, 'Token resolvers must not be called when template lacks delimiters.' );
	}

	/**
	 * Test delimiterless template executes token filter when registered.
	 *
	 * @return void
	 */
	public function test_delimiterless_template_runs_filter_when_observed(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$filterCalled = false;

		Functions\when( 'has_filter' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value = null ) use ( &$filterCalled ): mixed {
				if ( 'rankkernel/tokens' === $hook ) {
					$filterCalled = true;
				}

				return $value;
			}
		);

		$template = 'Plain Static Title Without Delimiters';
		$result   = $replacer->replace( $ctx, $template, 'title' );

		$this->assertSame( $template, $result );
		$this->assertTrue( $filterCalled, 'apply_filters must run when a token filter is registered even if template lacks delimiters.' );
	}

	/**
	 * Test page token resolution is translatable and uses rankkernel text domain.
	 *
	 * @return void
	 */
	public function test_page_token_is_translatable(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$textDomainUsed = null;

		Functions\when( 'get_query_var' )->alias(
			static function ( string $queryVar, mixed $fallback = '' ): mixed {
				if ( 'paged' === $queryVar ) {
					return 3;
				}

				if ( 'max_num_pages' === $queryVar ) {
					return 10;
				}

				return $fallback;
			}
		);

		Functions\when( '__' )->alias(
			static function ( string $text, string $domain = 'default' ) use ( &$textDomainUsed ): string {
				$textDomainUsed = $domain;

				return $text;
			}
		);

		$result = $replacer->replace( $ctx, '%%page%%', 'page_field' );

		$this->assertSame( 'Page 3 of 10', $result );
		$this->assertSame( 'rankkernel', $textDomainUsed, 'The __() translation helper must be invoked with text domain rankkernel.' );
	}

	/**
	 * A selected primary category replaces core return order in the token.
	 */
	public function test_category_token_prefers_valid_primary_term(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$this->stubPrimaryTerm(
			[ 'category' => 7 ],
			$this->termObject( 7, 'category', 'Chosen' ),
			[ $this->termObject( 7, 'category', 'Chosen' ), $this->termObject( 3, 'category', 'Tech' ) ]
		);
		Functions\when( 'get_the_category' )->alias(
			static fn ( int $id ): array => 42 === $id ? [ (object) [ 'name' => 'Tech' ] ] : []
		);

		$this->assertSame( 'Chosen', $replacer->replace( $ctx, '%%category%%', 'title' ) );
	}

	/**
	 * An unassigned primary category falls back to core return order.
	 */
	public function test_category_token_ignores_unassigned_primary_term(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$this->stubPrimaryTerm(
			[ 'category' => 77 ],
			$this->termObject( 77, 'category', 'Ghost' ),
			[ $this->termObject( 3, 'category', 'Tech' ) ]
		);
		Functions\when( 'get_the_category' )->alias(
			static fn ( int $id ): array => 42 === $id ? [ (object) [ 'name' => 'Tech' ] ] : []
		);

		$this->assertSame( 'Tech', $replacer->replace( $ctx, '%%category%%', 'title' ) );
	}

	/**
	 * A missing primary term falls back instead of breaking the token.
	 */
	public function test_category_token_ignores_missing_primary_term(): void {
		$ctx      = $this->makeContext( $this->makeQuery( 42, 'post' ) );
		$replacer = new TagsReplacer();

		$this->stubPrimaryTerm( [ 'category' => 4242 ], null, [ $this->termObject( 3, 'category', 'Tech' ) ] );
		Functions\when( 'get_the_category' )->alias(
			static fn ( int $id ): array => 42 === $id ? [ (object) [ 'name' => 'Tech' ] ] : []
		);

		$this->assertSame( 'Tech', $replacer->replace( $ctx, '%%category%%', 'title' ) );
	}

	/**
	 * Make a term double.
	 *
	 * @param int    $id       Term id.
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $name     Term name.
	 * @return object The result.
	 */
	private function termObject( int $id, string $taxonomy, string $name ): object {
		return (object) [
			'term_id'  => $id,
			'taxonomy' => $taxonomy,
			'name'     => $name,
			'slug'     => 'term-' . $id,
		];
	}

	/**
	 * Stub the WordPress APIs the primary term resolver reads.
	 *
	 * @param array<string, int> $prefs    Stored preference map.
	 * @param object|null        $term     Term returned by id, null for missing.
	 * @param object[]           $assigned Terms assigned to the post.
	 */
	private function stubPrimaryTerm( array $prefs, mixed $term, array $assigned ): void {
		PrimaryTerm::resetCache();

		Functions\when( 'get_post' )->alias(
			static function ( int $id ): mixed {
				return 42 === $id ? (object) [
					'ID'        => 42,
					'post_type' => 'post',
				] : null;
			}
		);
		Functions\when( 'get_object_taxonomies' )->alias(
			static fn ( string $postType ): array => 'post' === $postType ? [ 'category', 'post_tag' ] : []
		);
		Functions\when( 'get_taxonomy' )->alias(
			static function ( string $taxonomy ): mixed {
				if ( ! in_array( $taxonomy, [ 'category', 'post_tag' ], true ) ) {
					return false;
				}

				return (object) [
					'name'   => $taxonomy,
					'public' => true,
				];
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $postId, string $key, bool $single ) use ( $prefs ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress get_post_meta signature.
				if ( PrimaryTerm::META_KEY === $key ) {
					return $prefs;
				}

				return [];
			}
		);
		Functions\when( 'get_term' )->alias( static fn ( int $id ): mixed => $term ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress get_term signature.
		Functions\when( 'get_the_terms' )->alias(
			static function ( int $postId, string $taxonomy ) use ( $assigned ): mixed {
				return 42 === $postId && 'category' === $taxonomy ? $assigned : [];
			}
		);
	}
}
