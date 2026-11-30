<?php
/**
 * HeadRenderer tests, single-pass, escaping, fallback chains, feed early-return.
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
use RankKernel\Modules\Metadata\MetaPayload;
use RankKernel\Modules\Metadata\MetadataModule;
use RankKernel\Modules\Metadata\TagsReplacer;
use RankKernel\Modules\ModuleEnableMap;
use RankKernel\Settings\SettingsStore;
use WP_Query;

/**
 * Head Renderer Test.
 */
final class HeadRendererTest extends TestCase {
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
		// Escaping stubs, return value escaped for test verification (simple pass-through with htmlspecialchars).
		Functions\when( 'esc_attr' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_url' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'is_wp_error' )->alias( static fn ( mixed $v ): bool => $v instanceof \WP_Error );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'get_term_field' )->justReturn( '' );
		// Default: the queried object is not an attachment. Tests that render an
		// attachment page override this. It cannot live in the test bootstrap,
		// because Patchwork cannot redefine a function the bootstrap declares.
		Functions\when( 'get_post_type' )->justReturn( false );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wp_rewrite'] );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Make a metadata context.
	 *
	 * @param string $type              Context type.
	 * @param int    $id                Queried object id.
	 * @param array  $metaPayload       Meta Payload.
	 * @param array  $settingsOverrides Settings Overrides.
	 * @return array{Context, SettingsStore, WP_Query}
	 */
	private function makeContext(
		string $type = 'post',
		int $id = 1,
		array $metaPayload = [],
		array $settingsOverrides = []
	): array {
		$isPost            = 'post' === $type;
		$isSingular        = in_array( $type, [ 'post', 'front_page' ], true );
		$isHome            = in_array( $type, [ 'home', 'posts_page' ], true );
		$isFrontPage       = in_array( $type, [ 'home', 'front_page' ], true );
		$isCategory        = in_array( $type, [ 'term', 'category' ], true );
		$isTag             = 'tag' === $type;
		$isTax             = 'tax' === $type;
		$isAuthor          = 'author' === $type;
		$isDate            = 'date' === $type;
		$isPostTypeArchive = 'cpt_archive' === $type;
		$isArchive         = in_array( $type, [ 'archive', 'date', 'author', 'cpt_archive' ], true );
		$query             = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( $isSingular )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( 'search' === $type )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( '404' === $type )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( $isCategory )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( $isTag )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( $isTax )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( $isHome )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( $isFrontPage )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( $isArchive )->byDefault();
		$query->shouldReceive( 'is_author' )->andReturn( $isAuthor )->byDefault();
		$query->shouldReceive( 'is_date' )->andReturn( $isDate )->byDefault();
		$query->shouldReceive( 'is_post_type_archive' )->andReturn( $isPostTypeArchive )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( $id )->byDefault();
		$query->shouldReceive( 'get_queried_object' )->andReturn( (object) [ 'ID' => $id ] )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_author' )->justReturn( $isAuthor );
		Functions\when( 'is_date' )->justReturn( $isDate );
		Functions\when( 'is_post_type_archive' )->justReturn( $isPostTypeArchive );
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'get_the_title' )->justReturn( $isSingular ? 'Post Title' : 'Archive Title' );
		Functions\when( 'get_the_excerpt' )->justReturn( $isSingular ? 'Excerpt text for description fallback that is trimmed' : '' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_permalink' )->justReturn( $isSingular ? 'https://example.com/post/' : 'https://example.com/archive/' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'get_the_date' )->justReturn( $isSingular ? '2026-01-01T00:00:00+00:00' : '' );
		Functions\when( 'get_the_modified_date' )->justReturn( $isSingular ? '2026-02-01T00:00:00+00:00' : '' );
		Functions\when( 'get_the_author' )->justReturn( $isSingular ? 'Author' : '' );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_author_posts_url' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'date_i18n' )->justReturn( 'Jan 1, 2026' );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( false );

		$defaults = SettingsStore::defaults();
		$stored   = array_merge( $defaults, $settingsOverrides );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( $stored ) {
				if ( 'rankkernel_settings' === $key ) {
					return $stored;
				}
				if ( 'rankkernel_modules' === $key ) {
					return [ 'metadata' ];
				}
				return $fallback;
			}
		);

		Functions\when( 'get_post_meta' )->justReturn( $isPost ? $metaPayload : [] );
		Functions\when( 'get_term_meta' )->justReturn( [] );
		// A term fixture calls Context::permalink(), which resolves through
		// get_term_link(). Stub it here so the test is order independent.
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/category/' );
		Functions\when( 'apply_filters' )->alias( static fn ( string $h, mixed $v ) => $v );
		Functions\when( 'do_action' )->justReturn( null );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );

		return [ $ctx, $settings, $query ];
	}

	/**
	 * Make Singular Context.
	 *
	 * @param array $metaPayload       Meta Payload.
	 * @param array $settingsOverrides Settings Overrides.
	 * @return array{Context, SettingsStore, WP_Query}
	 */
	private function makeSingularContext( array $metaPayload = [], array $settingsOverrides = [] ): array {
		return $this->makeContext( 'post', 1, $metaPayload, $settingsOverrides );
	}

	/**
	 * Render a context and return its head output.
	 *
	 * @param Context       $context  Metadata context.
	 * @param SettingsStore $settings Settings store.
	 * @return string Rendered output.
	 */
	private function renderHead( Context $context, SettingsStore $settings ): string {
		$renderer = new HeadRenderer( $settings, null, $context );

		ob_start();
		$renderer->render();

		return (string) ob_get_clean();
	}

	/**
	 * Assert social tags have content and are emitted once.
	 *
	 * @param string $output Rendered output.
	 */
	private function assertSocialTagsHaveUniqueNonEmptyContent( string $output ): void {
		preg_match_all(
			'/<meta\s+(property|name)="((?:og|twitter|article):[^"]+)"\s+content="([^"]*)"\s*\/>/',
			$output,
			$matches,
			PREG_SET_ORDER
		);

		$this->assertNotEmpty( $matches );
		$seen = [];

		foreach ( $matches as $match ) {
			$tag = $match[2];

			$this->assertNotSame( '', $match[3], $tag . ' must not be empty' );
			$this->assertArrayNotHasKey( $tag, $seen, $tag . ' must not be emitted twice' );

			$seen[ $tag ] = true;
		}
	}

	/**
	 * Password-protected posts force noindex through wp_robots.
	 *
	 * The renderer emits no tags for password posts, but core still prints the
	 * wp_robots tag from filterRobots(), so the directive itself must carry
	 * the noindex or the protected URL stays indexable.
	 */
	public function test_password_protected_post_forces_noindex(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		Functions\when( 'post_password_required' )->justReturn( true );

		$robots = $renderer->filterRobots( [] );

		$this->assertTrue( $robots['noindex'] );
		$this->assertArrayNotHasKey( 'nofollow', $robots );
	}

	/**
	 * Test render omits robots for clean index follow.
	 */
	public function test_render_omits_robots_for_clean_index_follow(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		Functions\when( 'do_action' )->justReturn( null );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( 'name="robots"', $out );
	}

	/**
	 * Test render never emits its own robots tag and the directive rides wp_robots.
	 */
	public function test_render_emits_robots_with_noindex(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'robots' => [
					'index'  => false,
					'follow' => true,
				],
			]
		);
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		// Exactly one robots concept: none printed by render, core owns the tag.
		$this->assertStringNotContainsString( 'name="robots"', $out );

		$robots = $renderer->filterRobots( [] );

		$this->assertTrue( $robots['noindex'] );
	}

	/**
	 * Test filter robots keeps the tighter max snippet budget.
	 */
	public function test_render_robots_max_snippet(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'robots' => [
					'index'       => true,
					'follow'      => true,
					'max_snippet' => 120,
				],
			]
		);
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( 'name="robots"', $out );

		$robots = $renderer->filterRobots( [] );

		$this->assertSame( 120, $robots['max-snippet'] );
	}

	/**
	 * Test filter robots keeps a core noindex when RankKernel says nothing.
	 */
	public function test_filter_robots_keeps_core_noindex_when_rankerkernel_says_nothing(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		$robots = $renderer->filterRobots( [ 'noindex' => true ] );

		$this->assertTrue( $robots['noindex'] );
	}

	/**
	 * Test filter robots adds a noindex when core says nothing.
	 */
	public function test_filter_robots_adds_noindex_when_core_says_nothing(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[ 'robots' => [ 'index' => false ] ]
		);
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		$robots = $renderer->filterRobots( [] );

		$this->assertTrue( $robots['noindex'] );
	}

	/**
	 * Test filter robots keeps the tighter of a no limit and a numeric snippet budget.
	 */
	public function test_filter_robots_keeps_tighter_max_snippet(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[ 'robots' => [ 'max_snippet' => 120 ] ]
		);
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		$this->assertSame( 120, $renderer->filterRobots( [ 'max-snippet' => -1 ] )['max-snippet'] );
		$this->assertSame( 80, $renderer->filterRobots( [ 'max-snippet' => 80 ] )['max-snippet'] );
	}

	/**
	 * Test filter robots keeps the tighter of large and standard image preview.
	 */
	public function test_filter_robots_keeps_tighter_image_preview(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[ 'robots' => [ 'max_image_preview' => 'standard' ] ]
		);
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		$this->assertSame( 'standard', $renderer->filterRobots( [ 'max-image-preview' => 'large' ] )['max-image-preview'] );

		[ $ctx2, $settings2 ] = $this->makeSingularContext(
			[ 'robots' => [ 'max_image_preview' => 'large' ] ]
		);
		$renderer2            = new HeadRenderer( $settings2, null, $ctx2 );

		$this->assertSame( 'standard', $renderer2->filterRobots( [ 'max-image-preview' => 'standard' ] )['max-image-preview'] );
	}

	/**
	 * Test render description omitted when empty.
	 */
	public function test_render_description_omitted_when_empty(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'description' => '' ], [ 'description_template' => '' ] );
		// Force excerpt empty and no description template, stub AFTER context so it takes effect at render time.
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( 'name="description"', $out );
	}

	/**
	 * Test home description falls back to the site tagline.
	 */
	public function test_home_description_falls_back_to_tagline(): void {
		[ $ctx, $settings ] = $this->makeContext( 'home', 0, [ 'description' => '' ], [ 'description_template' => '' ] );
		Functions\when( 'get_bloginfo' )->alias(
			static function ( string $show = '' ): string {
				return 'description' === $show ? 'Just another WordPress site' : 'My Site';
			}
		);
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'name="description"', $out );
		$this->assertStringContainsString( 'Just another WordPress site', $out );
	}

	/**
	 * Test render canonical escaped.
	 */
	public function test_render_canonical_escaped(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => 'https://example.com/my-page/' ] );
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		// Track esc_url called.
		$escUrlCalled = false;
		Functions\when( 'esc_url' )->alias(
			static function ( string $v ) use ( &$escUrlCalled ): string {
				$escUrlCalled = true;
				return htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' );
			}
		);

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertTrue( $escUrlCalled );
		$this->assertStringContainsString( 'rel="canonical"', $out );
	}

	/**
	 * Test render og image fallback chain.
	 */
	public function test_render_og_image_fallback_chain(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'og' => [
					'image'    => '',
					'image_id' => 55,
				],
			]
		);
		// Override attachment stubs AFTER makeSingularContext so they are not overwritten.
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/og.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/og.jpg', 1200, 630 ] );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'og:image', $out );
		$this->assertStringContainsString( 'https://example.com/og.jpg', $out );
		$this->assertStringContainsString( 'og:image:width', $out );
	}

	/**
	 * Test title returns payload literal.
	 */
	public function test_title_returns_payload_literal(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'title' => 'My Custom Title' ] );
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		$result = $renderer->title( 'WP Default' );

		$this->assertSame( 'My Custom Title', $result );
	}

	/**
	 * Test title returns wp default when no payload.
	 */
	public function test_title_returns_wp_default_when_no_payload(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [], [ 'title_template' => '' ] );
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		$result = $renderer->title( 'WP Default Title' );

		$this->assertSame( 'WP Default Title', $result );
	}

	/**
	 * Test a stranded template separator is removed from the front of the title.
	 *
	 * %%title%% resolves to nothing on a search archive, so the default
	 * template leaves its own separator at the front of the title. Left in
	 * place it is visible in the document title and in every share, and core
	 * never gets to supply its own archive title.
	 */
	public function test_empty_title_token_leaves_no_leading_separator(): void {
		[ $ctx, $settings ] = $this->makeContext( 'search' );

		// An archive has no post title to offer, so %%title%% resolves empty.
		Functions\when( 'get_the_title' )->justReturn( '' );

		$renderer = new HeadRenderer( $settings, null, $ctx );
		$result   = (string) $renderer->title( 'Search Results' );

		$this->assertSame( 'My Site', $result, 'The stranded separator must be removed, not kept' );
		$this->assertStringStartsNotWith( '–', $result, 'No separator may lead the document title' );
	}

	/**
	 * Test a template that resolves to only a separator falls back to the default title.
	 *
	 * Stripping the separator leaves nothing, so the plugin has to return the
	 * WordPress title rather than an empty string, which themes treat as a
	 * missing title.
	 */
	public function test_separator_only_template_falls_back_to_the_wp_default_title(): void {
		[ $ctx, $settings ] = $this->makeContext( 'search', 1, [], [ 'title_template' => '%%sep%%' ] );

		Functions\when( 'get_the_title' )->justReturn( '' );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		$this->assertSame(
			'Search Results',
			$renderer->title( 'Search Results' ),
			'A separator only title must fall back to the WordPress default'
		);
	}

	/**
	 * Test a multi character separator does not strip letters off a title edge.
	 *
	 * The trim function takes a character set, so a separator of 'ab' used to
	 * eat the trailing and leading 'a' and 'b' of legitimate words. Only a
	 * separator standing alone is a stranded one.
	 */
	public function test_multi_character_separator_keeps_legitimate_edge_letters(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [], [ 'separator' => 'ab' ] );

		Functions\when( 'get_the_title' )->justReturn( 'abacus' );

		$renderer = new HeadRenderer( $settings, null, $ctx );
		$result   = (string) $renderer->title( 'Fallback' );

		$this->assertStringStartsWith( 'abacus', $result, 'The leading letters of a title must survive' );
		$this->assertSame( 'abacus ab My Site', $result );
	}

	/**
	 * Test a separator standing alone is still stripped from both edges.
	 */
	public function test_stranded_multi_character_separator_is_stripped(): void {
		[ $ctx, $settings ] = $this->makeContext( 'search', 1, [], [ 'separator' => 'ab' ] );

		Functions\when( 'get_the_title' )->justReturn( '' );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		$this->assertSame( 'My Site', (string) $renderer->title( 'Search Results' ) );
	}

	/**
	 * Test a non string separator still trims against the rendered default.
	 *
	 * Context::separator() renders a value that is not a string as the en
	 * dash, so the trim has to target that same character rather than
	 * stringifying whatever was stored.
	 */
	public function test_non_string_separator_trims_the_en_dash_that_was_rendered(): void {
		[ $ctx, $settings ] = $this->makeContext( 'search', 1, [], [ 'separator' => 42 ] );

		Functions\when( 'get_the_title' )->justReturn( '' );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		$this->assertSame( 'My Site', (string) $renderer->title( 'Search Results' ) );
	}

	/**
	 * Test title resolves tokens in payload.
	 */
	public function test_title_resolves_tokens_in_payload(): void {
		// Payload title contains tokens, should be resolved via TagsReplacer.
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $val ) {
				if ( 'rankkernel/tokens' === $hook && is_array( $val ) ) {
					// Return map as-is.
					return $val;
				}
				return $val;
			}
		);

		[ $ctx, $settings ] = $this->makeSingularContext( [ 'title' => '%%title%% %%sep%% %%sitename%%' ] );
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		$result = $renderer->title( 'Fallback' );

		// Should resolve to the post title, then the separator, then the sitename.
		$this->assertStringContainsString( 'Post Title', (string) $result );
		$this->assertStringContainsString( 'My Site', (string) $result );
	}

	/**
	 * Test feed early return no tags.
	 */
	public function test_feed_early_return_no_tags(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 0 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'is_feed' )->justReturn( true );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'get_the_title' )->justReturn( '' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'apply_filters' )->justReturn( [] );
		Functions\when( 'do_action' )->justReturn( null );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );
		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertSame( '', $out );
	}

	/**
	 * Test r2 action fired once with context.
	 */
	public function test_r2_action_fired_once_with_context(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		$fired  = 0;
		$argCtx = null;
		Functions\when( 'do_action' )->alias(
			static function ( string $hook, mixed $arg = null ) use ( &$fired, &$argCtx ): void {
				if ( 'rankkernel/head/after_tags' === $hook ) {
					++$fired;
					$argCtx = $arg;
				}
			}
		);

		ob_start();
		$renderer->render();
		ob_end_clean();

		$this->assertSame( 1, $fired );
		$this->assertSame( $ctx, $argCtx );
	}

	/**
	 * Test render escapes description.
	 */
	public function test_render_escapes_description(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'description' => 'A "quoted" & tricky <desc>' ] );
		// Override sanitize already, payload description will be stored as provided via get_post_meta; render should esc_attr it.
		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( '&quot;quoted&quot;', $out );
		$this->assertStringContainsString( '&amp;', $out );
	}

	/**
	 * Test render webmaster tags.
	 */
	public function test_render_webmaster_tags(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[],
			[
				'webmaster_google' => 'google123',
				'webmaster_bing'   => 'bing123',
			]
		);
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'google-site-verification', $out );
		$this->assertStringContainsString( 'google123', $out );
		$this->assertStringContainsString( 'msvalidate.01', $out );
	}

	/**
	 * Test canonical omitted on search.
	 */
	public function test_canonical_omitted_on_search(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 0 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'get_the_title' )->justReturn( '' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'apply_filters' )->justReturn( [] );
		Functions\when( 'get_term_field' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( false );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'get_the_date' )->justReturn( '' );
		Functions\when( 'get_the_author' )->justReturn( '' );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'date_i18n' )->justReturn( '' );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_term_meta' )->justReturn( [] );
		Functions\when( 'do_action' )->justReturn( null );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );
		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( 'rel="canonical"', $out );
		$this->assertStringNotContainsString( 'name="robots"', $out );

		$robots = $renderer->filterRobots( [] );

		$this->assertTrue( $robots['noindex'] );
		$this->assertArrayNotHasKey( 'nofollow', $robots );
	}

	/**
	 * Test og title resolves tokens no leak.
	 */
	public function test_og_title_resolves_tokens_no_leak(): void {
		// Payload title contains tokens, og.title empty → og:title must be resolved.
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'title' => '%%title%% %%sep%% %%sitename%%',
				'og'    => [ 'title' => '' ],
			]
		);
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( '%%', $out, 'tokens must not leak into og:title' );
		$this->assertStringContainsString( 'og:title', $out );
		$this->assertStringContainsString( 'Post Title', $out );
		$this->assertStringContainsString( 'My Site', $out );
	}

	/**
	 * Test twitter title resolves tokens no leak.
	 */
	public function test_twitter_title_resolves_tokens_no_leak(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'title'   => '%%title%% %%sep%% %%sitename%%',
				'twitter' => [ 'title' => '' ],
				'og'      => [ 'title' => '' ],
			]
		);
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( '%%title%%', $out );
		$this->assertStringContainsString( 'twitter:title', $out );
		$this->assertStringContainsString( 'Post Title', $out );
	}

	/**
	 * Test og image custom url no dims with featured.
	 */
	public function test_og_image_custom_url_no_dims_with_featured(): void {
		// Custom URL + featured thumbnail exists → should emit custom URL but NO width/height.
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'og' => [
					'image'    => 'https://example.com/custom.jpg',
					'image_id' => 0,
				],
			]
		);
		// Override stubs after context; featured exists but must be ignored for custom URL.
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/featured.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/featured.jpg', 800, 600 ] );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 999 );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'https://example.com/custom.jpg', $out );
		$this->assertStringNotContainsString( 'og:image:width', $out );
		$this->assertStringNotContainsString( 'og:image:height', $out );
	}

	/**
	 * Test og image image id dims match.
	 */
	public function test_og_image_image_id_dims_match(): void {
		// image_id only → dims must be from that attachment.
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'og' => [
					'image'    => '',
					'image_id' => 77,
				],
			]
		);
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/from-id.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/from-id.jpg', 1200, 630 ] );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'https://example.com/from-id.jpg', $out );
		$this->assertStringContainsString( 'og:image:width', $out );
		$this->assertStringContainsString( '1200', $out );
	}

	/**
	 * Test og image both set prefers custom no dims.
	 */
	public function test_og_image_both_set_prefers_custom_no_dims(): void {
		// Both image URL and image_id set → custom URL wins, dims omitted.
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'og' => [
					'image'    => 'https://example.com/custom2.jpg',
					'image_id' => 88,
				],
			]
		);
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/from-id.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/from-id.jpg', 1200, 630 ] );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'https://example.com/custom2.jpg', $out );
		$this->assertStringNotContainsString( 'og:image:width', $out );
	}

	/**
	 * Test author archive no home canonical.
	 */
	public function test_author_archive_no_home_canonical(): void {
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
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 5 )->byDefault();
		$query->shouldReceive( 'get_queried_object' )->andReturn( (object) [ 'ID' => 5 ] )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( null )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'get_the_title' )->justReturn( '' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_permalink' )->justReturn( '' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/bob/' );
		Functions\when( 'get_term_field' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( false );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'get_the_date' )->justReturn( '' );
		Functions\when( 'get_the_author' )->justReturn( '' );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'date_i18n' )->justReturn( '' );
		Functions\when( 'get_post_meta' )->justReturn( [] );
		Functions\when( 'get_term_meta' )->justReturn( [] );
		Functions\when( 'apply_filters' )->alias( static fn ( string $h, mixed $v ) => $v );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );
		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringNotContainsString( 'href="https://example.com/"', $out, 'homepage canonical must not appear on author archive' );
		$this->assertStringContainsString( 'https://example.com/author/bob/', $out );
		$this->assertStringContainsString( 'rel="canonical"', $out );
		$this->assertStringContainsString( 'og:url', $out );
	}

	/**
	 * Test render baidu webmaster tag.
	 */
	public function test_render_baidu_webmaster_tag(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [], [ 'webmaster_baidu' => 'baidu123' ] );
		$renderer           = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'baidu-site-verification', $out );
		$this->assertStringContainsString( 'baidu123', $out );
	}

	/**
	 * Test preview renders zero tags and title untouched.
	 */
	public function test_preview_renders_zero_tags_and_title_untouched(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 1 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'get_the_title' )->justReturn( '' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_post_meta' )->justReturn( [ 'title' => 'Preview Title Payload' ] );
		Functions\when( 'get_term_meta' )->justReturn( [] );
		Functions\when( 'apply_filters' )->justReturn( [] );
		Functions\when( 'get_term_field' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( false );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
		Functions\when( 'get_the_date' )->justReturn( '' );
		Functions\when( 'get_the_author' )->justReturn( '' );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'date_i18n' )->justReturn( '' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );

		$doActionFired = false;
		Functions\when( 'do_action' )->alias(
			static function ( string $hook ) use ( &$doActionFired ): void {
				if ( 'rankkernel/head/after_tags' === $hook ) {
					$doActionFired = true;
				}
			}
		);

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );
		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertSame( '', $out, 'preview must emit zero tags' );
		$this->assertFalse( $doActionFired, 'preview must not fire R2 action' );
		$this->assertSame( 'WP Default Preview', $renderer->title( 'WP Default Preview' ) );
		$this->assertSame( 'preview', $ctx->queriedType() );
	}

	/**
	 * Test filter robots leaves core untouched on feeds.
	 */
	public function test_filter_robots_leaves_feed_untouched(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_singular' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_search' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_404' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_preview' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_category' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tag' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_tax' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_home' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_front_page' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'is_archive' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get_queried_object_id' )->andReturn( 0 )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'is_feed' )->justReturn( true );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );
		$renderer = new HeadRenderer( $settings, null, $ctx );

		$base = [ 'noindex' => true ];

		$this->assertSame( $base, $renderer->filterRobots( $base ) );
	}

	/**
	 * Test filter robots leaves core untouched on previews.
	 */
	public function test_filter_robots_leaves_preview_untouched(): void {
		$query = Mockery::mock( WP_Query::class );
		$query->shouldReceive( 'is_preview' )->andReturn( true )->byDefault();
		$query->shouldReceive( 'is_feed' )->andReturn( false )->byDefault();
		$query->shouldReceive( 'get' )->andReturn( 0 )->byDefault();

		Functions\when( 'is_preview' )->justReturn( true );

		$settings = new SettingsStore();
		$ctx      = new Context( $query, $settings );
		$renderer = new HeadRenderer( $settings, null, $ctx );

		$base = [
			'index'  => false,
			'follow' => true,
		];

		$this->assertSame( $base, $renderer->filterRobots( $base ) );
	}

	/**
	 * Test the image alt payload default, sanitization and REST round trip.
	 */
	public function test_og_image_alt_payload_round_trips(): void {
		$clean = MetaPayload::sanitize(
			[
				'og' => [
					'image_alt' => '  <strong>Illustration</strong>  ',
				],
			]
		);

		$this->assertSame( 'Illustration', $clean['og']['image_alt'] );
		$this->assertSame( '', MetaPayload::defaults()['og']['image_alt'] );

		$schema = MetaPayload::restSchema()['properties']['og']['properties'];
		$this->assertSame( [ 'type' => 'string' ], $schema['image_alt'] );
	}

	/**
	 * Test OG tags cover their present and resolved fallback fields.
	 */
	public function test_og_tags_cover_present_and_resolved_fallback_fields(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'title'       => 'Resolved Headline',
				'description' => 'Resolved Description',
				'og'          => [
					'title'       => '',
					'description' => '',
					'image'       => '',
					'image_id'    => 55,
				],
			]
		);

		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/og.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/og.jpg', 1200, 630 ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:title" content="Resolved Headline"', $out );
		$this->assertStringContainsString( 'property="og:description" content="Resolved Description"', $out );
		$this->assertStringContainsString( 'property="og:url" content="https://example.com/post/"', $out );
		$this->assertStringContainsString( 'property="og:type" content="article"', $out );
		$this->assertStringContainsString( 'property="og:image" content="https://example.com/og.jpg"', $out );
		$this->assertStringContainsString( 'property="og:image:width" content="1200"', $out );
		$this->assertStringContainsString( 'property="og:image:height" content="630"', $out );
		$this->assertStringContainsString( 'property="og:site_name" content="My Site"', $out );
		$this->assertStringContainsString( 'property="og:locale" content="en_US"', $out );
	}

	/**
	 * Test OG optional fields are omitted when every fallback is empty.
	 */
	public function test_og_optional_fields_are_omitted_when_empty(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'title'       => 'Only Title',
				'description' => '',
				'og'          => [
					'description' => '',
					'image'       => '',
				],
			],
			[ 'description_template' => '' ]
		);

		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_bloginfo' )->justReturn( '' );
		Functions\when( 'get_locale' )->justReturn( '' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:title"', $out );
		$this->assertStringNotContainsString( 'property="og:description"', $out );
		$this->assertStringNotContainsString( 'property="og:image"', $out );
		$this->assertStringNotContainsString( 'property="og:image:alt"', $out );
		$this->assertStringNotContainsString( 'property="og:image:width"', $out );
		$this->assertStringNotContainsString( 'property="og:image:height"', $out );
		$this->assertStringNotContainsString( 'property="og:site_name"', $out );
		$this->assertStringNotContainsString( 'property="og:locale"', $out );
	}

	/**
	 * Test the site default image is the final OG image rung on an archive.
	 */
	public function test_og_image_default_image_is_last_rung_on_archive(): void {
		[ $ctx, $settings ] = $this->makeContext(
			'archive',
			9,
			[],
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 91,
			]
		);

		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/default.jpg' );
		Functions\when( 'get_post_meta' )->justReturn( 'Default image alt' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/default.jpg', 1200, 630 ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image" content="https://example.com/default.jpg"', $out );
		$this->assertStringContainsString( 'property="og:image:alt" content="Default image alt"', $out );
		$this->assertStringContainsString( 'property="og:image:width" content="1200"', $out );
		$this->assertStringContainsString( 'property="og:image:height" content="630"', $out );
	}

	/**
	 * Test the default image does not replace a singular featured image.
	 */
	public function test_og_image_default_image_is_last_after_featured_image(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[],
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 91,
			]
		);

		Functions\when( 'get_post_thumbnail_id' )->justReturn( 77 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/featured.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/featured.jpg', 800, 600 ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image" content="https://example.com/featured.jpg"', $out );
		$this->assertStringNotContainsString( 'https://example.com/default.jpg', $out );
	}

	/**
	 * Test an id only default is ignored, because there is no URL to emit.
	 */
	public function test_og_image_id_only_default_is_ignored(): void {
		[ $ctx, $settings ] = $this->makeContext( 'archive', 9, [], [ 'social_default_image_id' => 91 ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSame( '', $ctx->ogImage() );
		$this->assertStringNotContainsString( 'property="og:image"', $out );
		$this->assertStringNotContainsString( 'property="og:image:alt"', $out );
	}

	/**
	 * Test the per post image alt override wins without an attachment lookup.
	 */
	public function test_og_image_alt_override_skips_attachment_lookup(): void {
		$meta = [
			'og' => [
				'image'     => 'https://example.com/custom.jpg',
				'image_alt' => 'Payload image alt',
			],
		];

		[ $ctx, $settings ] = $this->makeSingularContext( $meta );
		$metaReads          = 0;
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key, bool $single ) use ( $meta, &$metaReads ): mixed {
				unset( $id, $single );
				if ( '_rankkernel_meta_data' === $key ) {
					++$metaReads;
					return $meta;
				}

				return '';
			}
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSame( 1, $metaReads );
		$this->assertStringContainsString( 'property="og:image:alt" content="Payload image alt"', $out );
	}

	/**
	 * Test attachment alt is the fallback for an attachment image.
	 */
	public function test_og_image_alt_falls_back_to_attachment_alt(): void {
		$meta = [
			'og' => [
				'image'    => '',
				'image_id' => 77,
			],
		];

		[ $ctx, $settings ] = $this->makeSingularContext( $meta );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/attachment.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/attachment.jpg', 1200, 630 ] );
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key, bool $single ) use ( $meta ): mixed {
				unset( $single );
				if ( '_rankkernel_meta_data' === $key ) {
					return $meta;
				}

				if ( 77 === $id && '_wp_attachment_image_alt' === $key ) {
					return 'Attachment image alt';
				}

				return '';
			}
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image:alt" content="Attachment image alt"', $out );
	}

	/**
	 * Test attachment alt is the fallback for a featured image.
	 */
	public function test_og_image_alt_falls_back_to_featured_attachment_alt(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\when( 'get_post_thumbnail_id' )->justReturn( 88 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/featured.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/featured.jpg', 800, 600 ] );
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key, bool $single ): string {
				unset( $single );
				return 88 === $id && '_wp_attachment_image_alt' === $key ? 'Featured image alt' : '';
			}
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image:alt" content="Featured image alt"', $out );
	}

	/**
	 * Test image alt is omitted for a custom URL image.
	 */
	public function test_og_image_alt_is_omitted_for_custom_url_image(): void {
		$meta = [
			'og' => [
				'image' => 'https://example.com/custom.jpg',
			],
		];

		[ $ctx, $settings ] = $this->makeSingularContext( $meta );
		$attachmentReads    = 0;
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key, bool $single ) use ( $meta, &$attachmentReads ): mixed {
				unset( $id, $single );
				if ( '_rankkernel_meta_data' === $key ) {
					return $meta;
				}

				++$attachmentReads;

				return '';
			}
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image"', $out );
		$this->assertStringNotContainsString( 'property="og:image:alt"', $out );
		$this->assertSame( 0, $attachmentReads );
	}

	/**
	 * Test image alt is omitted when neither payload nor attachment alt exists.
	 */
	public function test_og_image_alt_is_omitted_when_no_alt_exists(): void {
		$meta = [ 'og' => [ 'image_id' => 77 ] ];

		[ $ctx, $settings ] = $this->makeSingularContext( $meta );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/attachment.jpg' );
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key, bool $single ) use ( $meta ): mixed {
				unset( $id, $single );
				return '_rankkernel_meta_data' === $key ? $meta : '';
			}
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image"', $out );
		$this->assertStringNotContainsString( 'property="og:image:alt"', $out );
	}

	/**
	 * Test article tags emit ISO dates and the author archive URL on singular content.
	 */
	public function test_article_tags_emit_on_singular_with_iso_dates_and_author(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\when( 'get_post_field' )->alias(
			static fn ( string $field, int $id ): mixed => 'post_author' === $field && 1 === $id ? 7 : ''
		);
		Functions\when( 'get_the_date' )->justReturn( '2026-01-02T03:04:05+00:00' );
		Functions\when( 'get_the_modified_date' )->justReturn( '2026-02-03T04:05:06+00:00' );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/jane/' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="article:published_time" content="2026-01-02T03:04:05+00:00"', $out );
		$this->assertStringContainsString( 'property="article:modified_time" content="2026-02-03T04:05:06+00:00"', $out );
		$this->assertStringContainsString( 'property="article:author" content="https://example.com/author/jane/"', $out );
	}

	/**
	 * Test article tags are omitted for a singular query without a post id.
	 */
	public function test_article_tags_are_omitted_for_singular_query_without_post_id(): void {
		[ $ctx, $settings ] = $this->makeContext( 'post', 0 );

		Functions\when( 'get_the_date' )->justReturn( '2026-01-02T03:04:05+00:00' );
		Functions\when( 'get_the_modified_date' )->justReturn( '2026-02-03T04:05:06+00:00' );
		Functions\when( 'get_post_field' )->justReturn( '' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringNotContainsString( 'property="article:', $out );
	}

	/**
	 * Test article tags are omitted on archive, search and 404 contexts.
	 */
	public function test_article_tags_are_omitted_on_non_singular_contexts(): void {
		foreach ( [ 'archive', 'search', '404' ] as $type ) {
			[ $ctx, $settings ] = $this->makeContext( $type, 9 );

			Functions\when( 'get_the_date' )->justReturn( '2026-01-02T03:04:05+00:00' );
			Functions\when( 'get_the_modified_date' )->justReturn( '2026-02-03T04:05:06+00:00' );
			Functions\when( 'get_post_field' )->justReturn( 7 );
			Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/jane/' );

			$out = $this->renderHead( $ctx, $settings );

			$this->assertStringNotContainsString( 'property="article:', $out, $type );
		}
	}

	/**
	 * Test unavailable article dates and author metadata are omitted on singular content.
	 */
	public function test_article_tags_are_omitted_when_singular_values_are_unavailable(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_the_date' )->justReturn( '' );
		Functions\when( 'get_the_modified_date' )->justReturn( '' );
		Functions\when( 'get_author_posts_url' )->justReturn( '' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringNotContainsString( 'property="article:published_time"', $out );
		$this->assertStringNotContainsString( 'property="article:modified_time"', $out );
		$this->assertStringNotContainsString( 'property="article:author"', $out );
	}

	/**
	 * Test article author is omitted when the archive URL is empty.
	 */
	public function test_article_author_is_omitted_when_archive_url_is_empty(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\when( 'get_post_field' )->justReturn( 7 );
		Functions\when( 'get_author_posts_url' )->justReturn( '' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringNotContainsString( 'property="article:author"', $out );
	}

	/**
	 * A static front page is a website, not an article, and emits no article:* tags.
	 *
	 * A static front page is singular (is_singular true) and is_front_page true
	 * while is_home is false. Context::queriedType() resolves it to 'home', so
	 * the og:type default and the article:* gate must follow that type instead
	 * of isSingular(). Canonical and og:url must stay untouched by the fix.
	 */
	public function test_static_front_page_emits_website_type_and_no_article_tags(): void {
		[ $ctx, $settings ] = $this->makeContext( 'front_page', 42 );

		// A real front page has a queried page id, dates and an author URL.
		Functions\when( 'get_post_field' )->alias(
			static fn ( string $field, int $id ): mixed => 'post_author' === $field && 42 === $id ? 7 : ''
		);
		Functions\when( 'get_the_date' )->justReturn( '2026-01-02T03:04:05+00:00' );
		Functions\when( 'get_the_modified_date' )->justReturn( '2026-02-03T04:05:06+00:00' );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/jane/' );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertTrue( $ctx->isSingular(), 'fixture must model a singular front page' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, '<meta property="og:type"', 1 );
		$this->assertStringContainsString( '<meta property="og:type" content="website" />', $out, 'Static front page head: ' . $out );
		$this->assertStringNotContainsString( 'property="article:', $out, 'A website must emit no article:* metadata: ' . $out );

		// Canonical and og:url are unchanged by the og:type correction.
		$this->assertTagCount( $out, 'rel="canonical"', 1 );
		$this->assertStringContainsString( '<link rel="canonical" href="https://example.com/" />', $out );
		$this->assertStringContainsString( '<meta property="og:url" content="https://example.com/" />', $out );
	}

	/**
	 * The latest-posts homepage stays a website with no article:* tags.
	 */
	public function test_latest_posts_homepage_emits_website_type_and_no_article_tags(): void {
		[ $ctx, $settings ] = $this->makeContext( 'home', 0 );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertTagCount( $out, '<meta property="og:type"', 1 );
		$this->assertStringContainsString( '<meta property="og:type" content="website" />', $out );
		$this->assertStringNotContainsString( 'property="article:', $out );
	}

	/**
	 * A separate posts page (is_home true, is_front_page false) stays a website.
	 */
	public function test_separate_posts_page_emits_website_type_and_no_article_tags(): void {
		[ $ctx, $settings ] = $this->makeContext( 'posts_page', 9 );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertFalse( $ctx->isSingular() );
		$this->assertTagCount( $out, '<meta property="og:type"', 1 );
		$this->assertStringContainsString( '<meta property="og:type" content="website" />', $out );
		$this->assertStringNotContainsString( 'property="article:', $out );
	}

	/**
	 * A single post stays an article and keeps its article:* dates and author.
	 */
	public function test_single_post_keeps_article_type_and_article_tags(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\when( 'get_post_field' )->alias(
			static fn ( string $field, int $id ): mixed => 'post_author' === $field && 1 === $id ? 7 : ''
		);
		Functions\when( 'get_the_date' )->justReturn( '2026-01-02T03:04:05+00:00' );
		Functions\when( 'get_the_modified_date' )->justReturn( '2026-02-03T04:05:06+00:00' );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/jane/' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSame( 'post', $ctx->queriedType() );
		$this->assertTagCount( $out, '<meta property="og:type"', 1 );
		$this->assertStringContainsString( '<meta property="og:type" content="article" />', $out );
		$this->assertStringContainsString( '<meta property="article:published_time" content="2026-01-02T03:04:05+00:00" />', $out );
		$this->assertStringContainsString( '<meta property="article:modified_time" content="2026-02-03T04:05:06+00:00" />', $out );
		$this->assertStringContainsString( '<meta property="article:author" content="https://example.com/author/jane/" />', $out );
	}

	/**
	 * A regular singular page (not the front page) keeps the existing article behavior.
	 */
	public function test_regular_singular_page_keeps_article_type_and_article_tags(): void {
		Functions\when( 'get_post_type' )->justReturn( 'page' );

		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\when( 'get_post_field' )->alias(
			static fn ( string $field, int $id ): mixed => 'post_author' === $field && 1 === $id ? 7 : ''
		);
		Functions\when( 'get_the_date' )->justReturn( '2026-01-02T03:04:05+00:00' );
		Functions\when( 'get_the_modified_date' )->justReturn( '2026-02-03T04:05:06+00:00' );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/jane/' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSame( 'post', $ctx->queriedType() );
		$this->assertTagCount( $out, '<meta property="og:type"', 1 );
		$this->assertStringContainsString( '<meta property="og:type" content="article" />', $out );
		$this->assertStringContainsString( '<meta property="article:published_time" content="2026-01-02T03:04:05+00:00" />', $out );
		$this->assertStringContainsString( '<meta property="article:modified_time" content="2026-02-03T04:05:06+00:00" />', $out );
		$this->assertStringContainsString( '<meta property="article:author" content="https://example.com/author/jane/" />', $out );
	}

	/**
	 * Category, date and generic archive contexts stay websites with no article tags.
	 */
	public function test_category_date_and_archive_contexts_keep_website_type(): void {
		foreach ( [ 'term', 'date', 'archive' ] as $type ) {
			[ $ctx, $settings ] = $this->makeContext( $type, 9 );

			$out = $this->renderHead( $ctx, $settings );

			$this->assertTagCount( $out, '<meta property="og:type"', 1 );
			$this->assertStringContainsString( '<meta property="og:type" content="website" />', $out, $type );
			$this->assertStringNotContainsString( 'property="article:', $out, $type );
		}
	}

	/**
	 * An explicit og.type override still wins over the default classification.
	 *
	 * This override is only exposed for the 'post' queried type, because
	 * Context::meta() reads post meta there. The mismatch this can create on a
	 * post (website og:type with article:* tags) is reported separately and is
	 * deliberately left unchanged here.
	 */
	public function test_explicit_og_type_override_keeps_precedence_and_is_emitted_once(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'og' => [ 'type' => 'website' ] ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, '<meta property="og:type"', 1 );
		$this->assertStringContainsString( '<meta property="og:type" content="website" />', $out );
	}

	/**
	 * A static front page has no per page og.type override path.
	 *
	 * Context::meta() only reads post meta for the 'post' queried type, and a
	 * static front page resolves to 'home'. No override capability is invented
	 * for it here, the limitation is documented by this assertion.
	 */
	public function test_static_front_page_has_no_meta_override_path_for_og_type(): void {
		[ $ctx, $settings ] = $this->makeContext( 'front_page', 42 );

		Functions\when( 'get_post_meta' )->justReturn( [ 'og' => [ 'type' => 'article' ] ] );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertSame( '', $ctx->meta()['og']['type'], 'Context::meta() must not read a post meta override on a front page' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta property="og:type" content="website" />', $out );
	}

	/**
	 * Test Twitter tags cover their existing card, title, description and image values.
	 */
	public function test_twitter_tags_cover_existing_values(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'twitter' => [
					'card'        => 'summary',
					'title'       => 'Twitter title',
					'description' => 'Twitter description',
					'image'       => 'https://example.com/twitter.jpg',
				],
			]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'name="twitter:card" content="summary"', $out );
		$this->assertStringContainsString( 'name="twitter:title" content="Twitter title"', $out );
		$this->assertStringContainsString( 'name="twitter:description" content="Twitter description"', $out );
		$this->assertStringContainsString( 'name="twitter:image" content="https://example.com/twitter.jpg"', $out );
	}

	/**
	 * Test Twitter title, description and image use the existing fallback order.
	 */
	public function test_twitter_fields_follow_existing_fallback_order(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'og'      => [
					'title'       => 'OG fallback title',
					'description' => 'OG fallback description',
				],
				'twitter' => [
					'title'       => '',
					'description' => '',
					'image_id'    => 33,
				],
			]
		);

		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/twitter-id.jpg' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'name="twitter:title" content="OG fallback title"', $out );
		$this->assertStringContainsString( 'name="twitter:description" content="OG fallback description"', $out );
		$this->assertStringContainsString( 'name="twitter:image" content="https://example.com/twitter-id.jpg"', $out );
	}

	/**
	 * Test optional Twitter values are omitted when all fallbacks are empty.
	 */
	public function test_twitter_optional_values_are_omitted_when_empty(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'og'      => [
					'title'       => '',
					'description' => '',
					'image'       => '',
				],
				'twitter' => [
					'title'       => '',
					'description' => '',
					'image'       => '',
				],
			],
			[
				'title_template'       => '',
				'description_template' => '',
			]
		);

		Functions\when( 'get_the_title' )->justReturn( '' );
		Functions\when( 'get_the_excerpt' )->justReturn( '' );
		Functions\when( 'get_post_field' )->justReturn( '' );

		$out = $this->renderHead( $ctx, $settings );

		// M-4: the built in large card degrades when no usable image resolves.
		$this->assertStringContainsString( 'name="twitter:card" content="summary"', $out );
		$this->assertStringNotContainsString( 'name="twitter:title"', $out );
		$this->assertStringNotContainsString( 'name="twitter:description"', $out );
		$this->assertStringNotContainsString( 'name="twitter:image"', $out );
	}

	/**
	 * Test Twitter site and creator use sanitized handles with creator precedence.
	 */
	public function test_twitter_site_and_creator_use_sanitized_handles(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [], [ 'twitter_site' => '@site-handle!' ] );

		Functions\when( 'get_post_field' )->justReturn( 7 );
		Functions\when( 'get_user_meta' )->justReturn( '@author_handle!' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'name="twitter:site" content="@sitehandle"', $out );
		$this->assertStringContainsString( 'name="twitter:creator" content="@author_handle"', $out );
	}

	/**
	 * Test Twitter creator falls back to the site handle when the author handle is absent.
	 */
	public function test_twitter_creator_falls_back_to_site_handle(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [], [ 'twitter_site' => '@site' ] );

		Functions\when( 'get_post_field' )->justReturn( 7 );
		Functions\when( 'get_user_meta' )->justReturn( '' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'name="twitter:creator" content="@site"', $out );
	}

	/**
	 * Test Twitter handles never emit hostile characters and are capped at 15 characters.
	 */
	public function test_twitter_handles_are_capped_and_safe_for_hostile_input(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[],
			[ 'twitter_site' => '\"><script>alert(1)</script>@foo bar' ]
		);

		Functions\when( 'get_post_field' )->justReturn( 7 );
		Functions\when( 'get_user_meta' )->justReturn( '\"><script>alert(1)</script>@foo bar' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertMatchesRegularExpression( '/name="twitter:site" content="@[A-Za-z0-9_]{1,15}"/', $out );
		$this->assertMatchesRegularExpression( '/name="twitter:creator" content="@[A-Za-z0-9_]{1,15}"/', $out );

		preg_match( '/name="twitter:site" content="([^"]*)"/', $out, $siteMatch );
		preg_match( '/name="twitter:creator" content="([^"]*)"/', $out, $creatorMatch );
		$this->assertSame( 1, preg_match( '/^@[A-Za-z0-9_]{1,15}$/', $siteMatch[1] ) );
		$this->assertSame( 1, preg_match( '/^@[A-Za-z0-9_]{1,15}$/', $creatorMatch[1] ) );
	}

	/**
	 * Test Twitter site is emitted on archives while creator remains singular only.
	 */
	public function test_twitter_site_is_global_but_creator_is_singular_only(): void {
		[ $ctx, $settings ] = $this->makeContext( 'archive', 9, [], [ 'twitter_site' => '@site' ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'name="twitter:site" content="@site"', $out );
		$this->assertStringNotContainsString( 'name="twitter:creator"', $out );
	}

	/**
	 * Test Twitter handles are omitted when neither input contains a valid handle.
	 */
	public function test_twitter_handles_are_omitted_when_no_valid_handle_exists(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [], [ 'twitter_site' => '---' ] );

		Functions\when( 'get_post_field' )->justReturn( 7 );
		Functions\when( 'get_user_meta' )->justReturn( '---' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringNotContainsString( 'name="twitter:site"', $out );
		$this->assertStringNotContainsString( 'name="twitter:creator"', $out );
	}

	/**
	 * Test a complete social tag set has unique, non empty tag values.
	 */
	public function test_social_tag_set_has_unique_non_empty_content(): void {
		$meta = [
			'title'       => 'Complete title',
			'description' => 'Complete description',
			'og'          => [
				'title'       => 'OG title',
				'description' => 'OG description',
				'image_id'    => 77,
				'image_alt'   => 'Image alt',
				'type'        => 'article',
			],
			'twitter'     => [
				'card'        => 'summary_large_image',
				'title'       => 'Twitter title',
				'description' => 'Twitter description',
				'image_id'    => 77,
			],
		];

		[ $ctx, $settings ] = $this->makeSingularContext(
			$meta,
			[
				'twitter_site'            => '@site',
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 91,
			]
		);

		Functions\when( 'get_post_field' )->alias(
			static fn ( string $field, int $id ): mixed => 'post_author' === $field && 1 === $id ? 7 : ''
		);
		Functions\when( 'get_user_meta' )->justReturn( '@author' );
		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/default.jpg' );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/attachment.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/attachment.jpg', 1200, 630 ] );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/jane/' );
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key, bool $single ) use ( $meta ): mixed {
				unset( $id, $single );
				return '_rankkernel_meta_data' === $key ? $meta : 'Image alt';
			}
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSocialTagsHaveUniqueNonEmptyContent( $out );
	}

	/**
	 * Test a decoded JSON meta row reaches the head output.
	 */
	public function test_render_surfaces_decoded_json_meta_row(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- unit tests run without WordPress loaded, wp_json_encode is unavailable here.
		Functions\when( 'get_post_meta' )->justReturn( (string) json_encode( [ 'title' => 'Decoded JSON Headline' ] ) );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'Decoded JSON Headline', $out );
	}

	/**
	 * Test a decoded serialized meta row reaches the head output.
	 */
	public function test_render_surfaces_decoded_serialized_meta_row(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\when( 'get_post_meta' )->justReturn( serialize( [ 'description' => 'Serialized Description' ] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- test fixture uses the existing stored serialization format.

		$renderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'Serialized Description', $out );
	}

	/**
	 * Test boot removes core rel canonical so only one canonical is emitted.
	 */
	public function test_boot_removes_core_rel_canonical(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\expect( 'remove_action' )->once()->with( 'wp_head', 'rel_canonical' )->andReturn( true );
		Functions\expect( 'add_action' )->andReturn( true );
		Functions\expect( 'add_filter' )->andReturn( true );

		$renderer = new HeadRenderer( $settings, null, $ctx );
		$renderer->boot();

		$this->assertTrue( true );
	}

	/**
	 * Test getResolvedTitle memoizes title resolution across title() and render() passes.
	 *
	 * @return void
	 */
	public function test_get_resolved_title_memoization(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'title'       => '%%title%% %%sep%% %%sitename%%',
				'description' => 'Fixed Description',
			],
			[
				'description_template' => '',
			]
		);

		$filterCalls = 0;
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $val ) use ( &$filterCalls ) {
				if ( 'rankkernel/tokens' === $hook ) {
					++$filterCalls;
				}

				return $val;
			}
		);

		$replacer = new TagsReplacer();
		$renderer = new HeadRenderer( $settings, $replacer, $ctx );

		// 1) Call title() filter pass.
		$docTitle = $renderer->title( 'Default' );
		$this->assertStringContainsString( 'Post Title', (string) $docTitle );
		$this->assertSame( 1, $filterCalls, 'rankkernel/tokens filter should fire once during title()' );

		// Explicitly clear TagsReplacer memo to isolate HeadRenderer's $resolvedTitleMemo layer.
		$replacer->clearMemo();

		// 2) Call render() which resolves og:title and twitter:title via getResolvedTitle().
		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'og:title', $out );
		$this->assertStringContainsString( 'twitter:title', $out );
		$this->assertStringContainsString( 'Post Title', $out );

		// The filter should STILL NOT fire again during render() because HeadRenderer memoizes the title.
		$this->assertSame( 1, $filterCalls, 'rankkernel/tokens filter should not fire during render even if TagsReplacer memo is cleared' );
	}

	/**
	 * Test render then title reuses the HeadRenderer memo in the reverse order.
	 *
	 * @return void
	 */
	public function test_render_then_title_reuses_memo(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'title'       => '%%title%% %%sep%% %%sitename%%',
				'description' => 'Fixed Description',
			],
			[
				'description_template' => '',
			]
		);

		$filterCalls = 0;
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $val ) use ( &$filterCalls ) {
				if ( 'rankkernel/tokens' === $hook ) {
					++$filterCalls;
				}

				return $val;
			}
		);

		$replacer = new TagsReplacer();
		$renderer = new HeadRenderer( $settings, $replacer, $ctx );

		// 1) Call render() first, which populates the memo via og:title and twitter:title.
		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'og:title', $out );
		$this->assertStringContainsString( 'twitter:title', $out );
		$this->assertStringContainsString( 'Post Title', $out );
		$this->assertSame( 1, $filterCalls, 'rankkernel/tokens filter should fire once during render()' );

		// Explicitly clear TagsReplacer memo to isolate HeadRenderer's $resolvedTitleMemo layer.
		$replacer->clearMemo();

		// 2) Call title() and assert it reads the memo populated by render() instead of resolving again.
		$docTitle = $renderer->title( 'Default' );

		$this->assertStringContainsString( 'Post Title', (string) $docTitle );
		$this->assertSame( 1, $filterCalls, 'rankkernel/tokens filter should not fire during title even if TagsReplacer memo is cleared' );
	}

	/**
	 * Test empty payload and empty template fallback isolation between title() and getResolvedTitle().
	 *
	 * @return void
	 */
	public function test_empty_payload_and_template_fallback_isolation(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[],
			[
				'title_template'       => '',
				'description_template' => '',
			]
		);

		$renderer = new HeadRenderer( $settings, null, $ctx );

		// title() returns the WP filter default without poisoning getResolvedTitle().
		$filterDefault = $renderer->title( 'Filter WP Default' );
		$this->assertSame( 'Filter WP Default', $filterDefault );

		// render() uses Context title for og:title and twitter:title tags.
		ob_start();
		$renderer->render();
		$out = ob_get_clean();

		$this->assertStringContainsString( 'og:title', $out );
		$this->assertStringContainsString( 'Post Title', $out );

		// Reverse order: a render() fallback must not poison the filter arg title() returns.
		$reverseRenderer = new HeadRenderer( $settings, null, $ctx );

		ob_start();
		$reverseRenderer->render();
		$reverseOut = ob_get_clean();

		$this->assertStringContainsString( 'Post Title', $reverseOut );
		$this->assertSame( 'Filter WP Default', $reverseRenderer->title( 'Filter WP Default' ) );
	}

	/**
	 * Assert a head tag marker occurs the expected number of times.
	 *
	 * TQA-03. Presence was asserted for canonical and description but
	 * cardinality never was, so a regression that emitted a second copy would
	 * have passed. Counting the literal tag marker rather than an escaped URL
	 * value keeps the assertion stable against the esc_attr and esc_url stubs.
	 *
	 * @param string $output   Rendered output.
	 * @param string $marker   Literal tag marker to count.
	 * @param int    $expected Expected number of occurrences.
	 */
	private function assertTagCount( string $output, string $marker, int $expected ): void {
		$this->assertSame(
			$expected,
			substr_count( $output, $marker ),
			$marker . ' must appear exactly ' . $expected . ' time(s) in the head'
		);
	}

	/**
	 * Test a singular post emits exactly one of each core head tag.
	 *
	 * TQA-03. Duplicate canonical and duplicate description are the most user
	 * visible SEO defects there are, and neither had any cardinality assertion
	 * anywhere in the suite. The social tags are pinned here as well so this
	 * test is the single place that states the expected head cardinality.
	 */
	public function test_singular_post_emits_each_core_head_tag_exactly_once(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'description' => 'A single description for the page.',
				'canonical'   => 'https://example.com/my-page/',
			]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'rel="canonical"', 1 );
		$this->assertTagCount( $out, '<meta name="description"', 1 );
		$this->assertTagCount( $out, '<meta property="og:title"', 1 );
		$this->assertTagCount( $out, '<meta property="og:description"', 1 );
		$this->assertTagCount( $out, '<meta property="og:url"', 1 );
	}

	/**
	 * Test the fallback path emits no duplicates either.
	 *
	 * TQA-03. With neither canonical nor description in the payload, the
	 * renderer falls back to the permalink and to the trimmed excerpt. That
	 * fallback branch is exactly where a second tag could be appended instead
	 * of a first one emitted, so the cardinality check runs on it too.
	 */
	public function test_fallback_canonical_and_description_are_emitted_once(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		$out = $this->renderHead( $ctx, $settings );

		// The fallback must be genuinely in play, otherwise this is vacuous.
		$this->assertStringContainsString( 'https://example.com/post/', $out );
		$this->assertStringContainsString( 'Excerpt text for description fallback that is trimmed', $out );

		$this->assertTagCount( $out, 'rel="canonical"', 1 );
		$this->assertTagCount( $out, '<meta name="description"', 1 );
		$this->assertTagCount( $out, '<meta property="og:title"', 1 );
	}

	/**
	 * Test a search page emits no canonical and no duplicate social tags.
	 *
	 * TQA-03. Search must carry zero canonical tags, and the search context is
	 * asserted at zero for description too, because with no excerpt and no
	 * payload there is nothing to describe.
	 */
	public function test_search_emits_no_canonical_and_no_duplicate_tags(): void {
		[ $ctx, $settings ] = $this->makeContext( 'search', 0 );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'rel="canonical"', 0 );
		$this->assertTagCount( $out, '<meta name="description"', 0 );
	}

	/**
	 * Test an attachment page is noindex, follow (SEM-16).
	 *
	 * The noindex rules were hardcoded to search and 404 only, so every
	 * attachment page published index, follow and competed with the post the
	 * media file belongs to. Attachments are already excluded from the
	 * sitemaps by PostsProvider, so this only closes the head side.
	 */
	public function test_attachment_page_is_noindex_follow(): void {
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );

		[ $ctx, $settings ] = $this->makeSingularContext();

		$renderer = new HeadRenderer( $settings, null, $ctx );

		$directives = $renderer->filterRobots( [] );

		$this->assertTrue( $directives['noindex'], 'an attachment page must be noindex' );
		$this->assertArrayNotHasKey( 'nofollow', $directives, 'an attachment page must still be follow' );
	}

	/**
	 * Test an explicit per post robots setting still wins on a non attachment.
	 *
	 * Guards the new attachment branch against leaking into ordinary posts.
	 */
	public function test_ordinary_post_is_not_noindexed_by_the_attachment_rule(): void {
		Functions\when( 'get_post_type' )->justReturn( 'post' );

		[ $ctx, $settings ] = $this->makeSingularContext();

		$renderer = new HeadRenderer( $settings, null, $ctx );

		$directives = $renderer->filterRobots( [] );

		$this->assertArrayNotHasKey( 'noindex', $directives );
		$this->assertArrayNotHasKey( 'nofollow', $directives );
	}

	/**
	 * Test the attachment rule does not fire without a queried object id.
	 *
	 * The queried id is 0 on archives and on any query with no single object, so
	 * the rule must be inert there rather than asking get_post_type for the
	 * type of post 0.
	 */
	public function test_attachment_rule_is_inert_without_a_queried_id(): void {
		Functions\expect( 'get_post_type' )->never();

		[ $ctx, $settings ] = $this->makeContext( 'archive', 0 );

		$renderer = new HeadRenderer( $settings, null, $ctx );

		$renderer->filterRobots( [] );

		$this->assertTrue( true, 'no assertion failure means get_post_type was never called' );
	}

	/**
	 * Test the attachment page still carries its canonical and description.
	 *
	 * SEM-16 is a robots change only. Noindex must not also strip the other
	 * head tags an attachment page needs to be a coherent page.
	 */
	public function test_attachment_page_keeps_canonical_and_description(): void {
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );

		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'description' => 'Description for the attachment.',
				'canonical'   => 'https://example.com/my-page/',
			]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'rel="canonical"', 1 );
		$this->assertTagCount( $out, '<meta name="description"', 1 );
	}

	/**
	 * M-5 case 12: a URL only default emits exactly one correct og:image tag.
	 */
	public function test_url_only_global_default_emits_exactly_one_og_image_tag(): void {
		[ $ctx, $settings ] = $this->makeContext(
			'archive',
			9,
			[],
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 0,
			]
		);

		$this->assertSame( 0, $ctx->ogImageAttachmentId() );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, '<meta property="og:image"', 1 );
		$this->assertStringContainsString( '<meta property="og:image" content="https://example.com/default.jpg" />', $out );
	}

	/**
	 * M-5 case 13: a URL only default reaches the twitter:image fallback.
	 */
	public function test_url_only_global_default_reaches_twitter_image_fallback(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[],
			[ 'social_default_image' => 'https://example.com/default.jpg' ]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:image"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/default.jpg" />', $out );
	}

	/**
	 * M-5 case 14: a URL only default gets no attachment dimensions or alt.
	 */
	public function test_url_only_global_default_has_no_dimensions_or_alt(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[],
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 0,
			]
		);

		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/default.jpg', 1200, 630 ] );

		$metaReads = 0;
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key, bool $single ) use ( &$metaReads ): mixed {
				unset( $id, $single );
				if ( '_rankkernel_meta_data' === $key ) {
					++$metaReads;

					return [];
				}

				return 'Should not appear';
			}
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSame( 1, $metaReads, 'no attachment alt lookup may occur for a URL only default' );
		$this->assertStringContainsString( '<meta property="og:image" content="https://example.com/default.jpg" />', $out );
		$this->assertStringNotContainsString( 'og:image:width', $out );
		$this->assertStringNotContainsString( 'og:image:height', $out );
		$this->assertStringNotContainsString( 'og:image:alt', $out );
	}

	/**
	 * M-5 case 15: a global URL plus a positive id keeps attachment dimensions and alt.
	 */
	public function test_global_default_url_with_positive_id_keeps_dimensions_and_alt(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[],
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 91,
			]
		);

		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/default.jpg' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/default.jpg', 1200, 630 ] );
		Functions\when( 'get_post_meta' )->alias(
			static function ( int $id, string $key, bool $single ): mixed {
				unset( $id, $single );
				if ( '_rankkernel_meta_data' === $key ) {
					return [];
				}

				return 'Default image alt';
			}
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertSame( 91, $ctx->ogImageAttachmentId() );
		$this->assertStringContainsString( '<meta property="og:image" content="https://example.com/default.jpg" />', $out );
		$this->assertStringContainsString( '<meta property="og:image:width" content="1200" />', $out );
		$this->assertStringContainsString( '<meta property="og:image:height" content="630" />', $out );
		$this->assertStringContainsString( '<meta property="og:image:alt" content="Default image alt" />', $out );
	}

	/**
	 * Make esc_url reject disallowed schemes, the way live WordPress does.
	 *
	 * The shared test stub only HTML escapes, so a hostile candidate would
	 * otherwise look usable. This stub exercises the real usability rule.
	 */
	private function stubStrictEscUrl(): void {
		Functions\when( 'esc_url' )->alias(
			static function ( string $url ): string {
				if ( 1 !== preg_match( '/^https?:\/\//i', $url ) ) {
					return '';
				}

				return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
			}
		);
	}

	/**
	 * M-4 case 1: the built in large card degrades when no image resolves.
	 */
	public function test_card_default_large_without_image_degrades_to_summary(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		$this->assertSame( '', $ctx->ogImage(), 'the no image fixture must not resolve an OG image' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $out );
		$this->assertTagCount( $out, 'name="twitter:image"', 0 );
	}

	/**
	 * M-4 case 2: an explicit large card degrades when no image resolves.
	 */
	public function test_card_explicit_large_without_image_degrades_to_summary(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'twitter' => [ 'card' => 'summary_large_image' ] ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $out );
		$this->assertTagCount( $out, 'name="twitter:image"', 0 );
	}

	/**
	 * M-4 case 3: an explicit summary card stays summary without an image.
	 */
	public function test_card_explicit_summary_without_image_stays_summary(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'twitter' => [ 'card' => 'summary' ] ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $out );
	}

	/**
	 * M-4 case 4: an explicit summary card stays summary with a valid image.
	 */
	public function test_card_explicit_summary_with_valid_image_stays_summary(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'twitter' => [
					'card'  => 'summary',
					'image' => 'https://example.com/twitter-card.jpg',
				],
			]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/twitter-card.jpg" />', $out );
	}

	/**
	 * M-4 case 5: an explicit large card stays large with a per post Twitter image.
	 */
	public function test_card_explicit_large_with_per_post_twitter_image_stays_large(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'twitter' => [
					'card'  => 'summary_large_image',
					'image' => 'https://example.com/twitter-only.jpg',
				],
			]
		);

		$this->assertSame( '', $ctx->ogImage() );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/twitter-only.jpg" />', $out );
	}

	/**
	 * M-4 case 6: an explicit large card stays large with a Twitter attachment.
	 */
	public function test_card_explicit_large_with_twitter_attachment_stays_large(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'twitter' => [
					'card'     => 'summary_large_image',
					'image_id' => 44,
				],
			]
		);

		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/twitter-attach.jpg' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/twitter-attach.jpg" />', $out );
	}

	/**
	 * M-4 case 7: a Twitter specific image keeps the card large with no OG image.
	 *
	 * An OG only implementation sees no image in this fixture and would emit
	 * summary, so the empty ogImage assertion plus the large card assertion
	 * pin the critical regression.
	 */
	public function test_card_stays_large_for_twitter_image_when_og_image_is_absent(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[ 'twitter' => [ 'image' => 'https://example.com/twitter-only.jpg' ] ]
		);

		$this->assertSame( '', $ctx->ogImage(), 'the fixture must have no OG image' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertTagCount( $out, 'name="twitter:image"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/twitter-only.jpg" />', $out );
	}

	/**
	 * M-4 case 8: a per post OG image keeps the card large.
	 */
	public function test_card_stays_large_for_per_post_og_image_fallback(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[ 'og' => [ 'image' => 'https://example.com/post-og.jpg' ] ]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/post-og.jpg" />', $out );
	}

	/**
	 * M-4 case 9: a featured image keeps the card large.
	 */
	public function test_card_stays_large_for_featured_image_fallback(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();

		Functions\when( 'get_post_thumbnail_id' )->justReturn( 77 );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/featured.jpg' );

		$this->assertSame( 'https://example.com/featured.jpg', $ctx->ogImage() );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/featured.jpg" />', $out );
	}

	/**
	 * M-4 case 10: a global image with an attachment id keeps the card large.
	 */
	public function test_card_stays_large_for_global_image_with_attachment_id(): void {
		[ $ctx, $settings ] = $this->makeContext(
			'archive',
			9,
			[],
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 91,
			]
		);

		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/default.jpg' );

		$this->assertSame( 91, $ctx->ogImageAttachmentId() );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/default.jpg" />', $out );
	}

	/**
	 * M-4 case 11: an M-5 URL only global default keeps the card large.
	 */
	public function test_card_stays_large_for_m5_url_only_global_default(): void {
		[ $ctx, $settings ] = $this->makeContext(
			'archive',
			9,
			[],
			[ 'social_default_image' => 'https://example.com/url-only.jpg' ]
		);

		$this->assertSame( 0, $ctx->ogImageAttachmentId() );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/url-only.jpg" />', $out );
	}

	/**
	 * M-4 case 12: an unusable Twitter image falls through to the OG image.
	 */
	public function test_card_continues_candidates_when_twitter_image_is_unusable(): void {
		$this->stubStrictEscUrl();

		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'twitter' => [ 'image' => 'javascript:alert(1)' ],
				'og'      => [ 'image' => 'https://example.com/og-fallback.jpg' ],
			]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertTagCount( $out, 'name="twitter:image"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/og-fallback.jpg" />', $out );
		$this->assertStringNotContainsString( 'javascript:', $out );
	}

	/**
	 * M-4 case 12: an unusable direct image falls through to the Twitter id.
	 */
	public function test_card_continues_to_twitter_attachment_when_direct_image_is_unusable(): void {
		$this->stubStrictEscUrl();

		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'twitter' => [
					'image'    => 'javascript:alert(1)',
					'image_id' => 44,
				],
			]
		);

		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/twitter-id.jpg' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $out );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/twitter-id.jpg" />', $out );
		$this->assertStringNotContainsString( 'javascript:', $out );
	}

	/**
	 * M-4 case 13: no image degrades the card on home, posts page, post and archive.
	 */
	public function test_no_image_degrades_card_on_home_posts_page_post_and_archive(): void {
		foreach ( [ 'home', 'posts_page', 'post', 'archive' ] as $type ) {
			[ $ctx, $settings ] = $this->makeContext( $type, 9 );

			$this->assertSame( '', $ctx->ogImage(), $type );

			$out = $this->renderHead( $ctx, $settings );

			$this->assertTagCount( $out, 'name="twitter:card"', 1 );
			$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $out, $type );
			$this->assertTagCount( $out, 'name="twitter:image"', 0 );
		}
	}

	/**
	 * M-4 case 13: no image degrades the card on a regular page.
	 */
	public function test_no_image_degrades_card_on_a_regular_page(): void {
		Functions\when( 'get_post_type' )->justReturn( 'page' );

		[ $ctx, $settings ] = $this->makeContext( 'post', 9 );

		$this->assertSame( '', $ctx->ogImage() );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $out );
		$this->assertTagCount( $out, 'name="twitter:image"', 0 );
	}

	/**
	 * M-4 case 14: an unsupported card value falls back by image availability.
	 */
	public function test_unsupported_card_value_falls_back_based_on_image_availability(): void {
		[ $noImageCtx, $noImageSettings ] = $this->makeSingularContext( [ 'twitter' => [ 'card' => 'bogus-card' ] ] );

		$noImageOut = $this->renderHead( $noImageCtx, $noImageSettings );

		$this->assertTagCount( $noImageOut, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $noImageOut );

		[ $imageCtx, $imageSettings ] = $this->makeSingularContext(
			[
				'twitter' => [
					'card'  => 'bogus-card',
					'image' => 'https://example.com/card.jpg',
				],
			]
		);

		$imageOut = $this->renderHead( $imageCtx, $imageSettings );

		$this->assertTagCount( $imageOut, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $imageOut );
	}

	/**
	 * M-4 case 15: exactly one twitter:card tag is emitted.
	 */
	public function test_twitter_card_tag_is_emitted_exactly_once(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'twitter' => [
					'card'  => 'summary_large_image',
					'image' => 'https://example.com/one.jpg',
				],
			]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
	}

	/**
	 * M-4 case 16: exactly one twitter:image tag is emitted when an image resolves.
	 */
	public function test_twitter_image_tag_is_emitted_exactly_once_when_resolved(): void {
		[ $ctx, $settings ] = $this->makeSingularContext(
			[
				'twitter' => [ 'image' => 'https://example.com/twitter.jpg' ],
				'og'      => [ 'image' => 'https://example.com/og.jpg' ],
			]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:image"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:image" content="https://example.com/twitter.jpg" />', $out );
	}

	/**
	 * M-4 case 17: no twitter:image tag is emitted when no usable image resolves.
	 */
	public function test_twitter_image_tag_is_omitted_when_no_usable_image_resolves(): void {
		$this->stubStrictEscUrl();

		[ $ctx, $settings ] = $this->makeSingularContext( [ 'twitter' => [ 'image' => 'javascript:alert(1)' ] ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'name="twitter:card"', 1 );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary" />', $out );
		$this->assertTagCount( $out, 'name="twitter:image"', 0 );
	}

	/**
	 * M-4 case 18: a disabled metadata module registers no social head output.
	 */
	public function test_metadata_module_disabled_emits_no_unintended_social_metadata(): void {
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'redirects' ];
				}

				if ( 'rankkernel_settings' === $key ) {
					return SettingsStore::defaults();
				}

				return $fallback;
			}
		);

		$map    = new ModuleEnableMap();
		$module = new MetadataModule( new SettingsStore(), $map );

		$this->assertFalse( $map->isEnabled( 'metadata' ) );
		$this->assertFalse( $module->isEnabled(), 'gating lives in the module, not in the renderer' );

		$booted = false;
		Functions\when( 'add_action' )->alias(
			static function ( string $hook ) use ( &$booted ): void {
				if ( 'wp_head' === $hook ) {
					$booted = true;
				}
			}
		);

		// The module manager only boots the renderer when the module is enabled.
		if ( $module->isEnabled() ) {
			( new HeadRenderer( new SettingsStore() ) )->boot();
		}

		$this->assertFalse( $booted, 'a disabled metadata module must not register head output' );

		ob_start();
		$out = ob_get_clean();

		$this->assertSame( '', $out, 'M-4 added no unconditional social metadata output' );
	}

	/**
	 * Assert canonical and og:url carry the exact same URL in final markup.
	 *
	 * M-6: canonical and og:url must resolve through the same path, so an
	 * internal canonical override has to reach both tags. The literal tag
	 * markers are counted to pin cardinality, and the extracted attribute
	 * values are compared exactly rather than only checking presence.
	 *
	 * @param string $output   Rendered head markup.
	 * @param string $expected Expected URL already escaped for an attribute.
	 */
	private function assertHeadUrlsAgree( string $output, string $expected ): void {
		preg_match_all( '/<link rel="canonical" href="([^"]*)" \/>/', $output, $canonicalMatches );
		$this->assertCount( 1, $canonicalMatches[1], 'exactly one canonical tag expected: ' . $output );
		$this->assertSame( $expected, $canonicalMatches[1][0], 'canonical href mismatch: ' . $output );

		preg_match_all( '/<meta property="og:url" content="([^"]*)" \/>/', $output, $ogMatches );
		$this->assertLessThanOrEqual( 1, count( $ogMatches[1] ), 'at most one og:url expected: ' . $output );
		$this->assertCount( 1, $ogMatches[1], 'og:url expected where applicable: ' . $output );
		$this->assertSame( $expected, $ogMatches[1][0], 'og:url mismatch: ' . $output );
	}

	/**
	 * Assert neither canonical nor og:url is emitted in final markup.
	 *
	 * @param string $output Rendered head markup.
	 */
	private function assertNoCanonicalNoOgUrl( string $output ): void {
		$this->assertTagCount( $output, 'rel="canonical"', 0 );
		$this->assertTagCount( $output, '<meta property="og:url"', 0 );
	}

	/**
	 * M-6 case 1: a default post points canonical and og:url at the permalink.
	 */
	public function test_canonical_and_og_url_match_permalink_on_default_post(): void {
		[ $ctx, $settings ] = $this->makeContext( 'post', 1 );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/post/' );
	}

	/**
	 * M-6 case 2: a default regular page points both URLs at the permalink.
	 */
	public function test_canonical_and_og_url_match_permalink_on_regular_page(): void {
		Functions\when( 'get_post_type' )->justReturn( 'page' );

		[ $ctx, $settings ] = $this->makeContext( 'post', 1 );
		// Context models every singular request as 'post' internally. The page
		// identity comes from get_post_type(), so give the fixture a real page
		// permalink rather than reusing the default post permalink.
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/page/' );

		$this->assertSame( 'post', $ctx->queriedType() );
		$this->assertSame( 'https://example.com/page/', $ctx->permalink() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/page/' );
	}

	/**
	 * M-6 case 3: a valid internal canonical override on a post reaches og:url.
	 *
	 * This is the regression test: the old renderer read Context::permalink()
	 * directly for og:url, so it still held the post permalink while the
	 * canonical carried the override.
	 */
	public function test_valid_canonical_override_is_used_for_og_url_on_post(): void {
		$override           = 'https://example.com/canonical-override/';
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => $override ] );

		$this->assertSame( $override, $ctx->meta()['canonical'], 'fixture must pass through MetaPayload sanitization' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), $override );
	}

	/**
	 * M-6 case 4: a valid internal canonical override on a page reaches og:url.
	 */
	public function test_valid_canonical_override_is_used_for_og_url_on_page(): void {
		Functions\when( 'get_post_type' )->justReturn( 'page' );

		$override           = 'https://example.com/page-canonical-override/';
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => $override ] );

		$this->assertSame( $override, $ctx->meta()['canonical'], 'fixture must pass through MetaPayload sanitization' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), $override );
	}

	/**
	 * M-6 case 5: a valid term canonical override reaches og:url.
	 *
	 * Term meta is sanitized by the same production MetaPayload path, so the
	 * override is asserted to survive sanitization before it is compared.
	 */
	public function test_valid_canonical_override_is_used_for_og_url_on_term(): void {
		$override = 'https://example.com/term-canonical-override/';
		$payload  = [ 'canonical' => $override ];

		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		Functions\when( 'get_term_meta' )->justReturn( $payload );

		$this->assertSame( $override, $ctx->meta()['canonical'], 'fixture must pass through MetaPayload sanitization' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), $override );
	}

	/**
	 * M-6 case 6: a paginated context with an explicit canonical override uses
	 * the override for both URLs and adds no pagination suffix.
	 *
	 * No pagination composition is introduced here. Pagination itself stays
	 * out of scope. With an explicit override in play, the override must win
	 * unchanged on both tags.
	 */
	public function test_paginated_context_with_canonical_override_has_no_pagination_suffix(): void {
		$override = 'https://example.com/paginated-canonical/';

		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => $override ] );
		Functions\when( 'get_query_var' )->alias(
			static function ( string $key, mixed $fallback = 0 ): mixed {
				return 'paged' === $key ? 2 : $fallback;
			}
		);

		$this->assertTrue( $ctx->paginated(), 'fixture must model a paginated request' );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertHeadUrlsAgree( $out, $override );
		$this->assertStringNotContainsString( 'page/2', $out );
	}

	/**
	 * M-6 case 7: an empty canonical falls back to the permalink on both tags.
	 */
	public function test_empty_canonical_falls_back_to_permalink_on_both_urls(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => '' ] );

		$this->assertSame( '', $ctx->meta()['canonical'] );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/post/' );
	}

	/**
	 * M-6 case 8: an invalid canonical is dropped by the existing sanitizer and
	 * both URLs fall back to the permalink.
	 */
	public function test_invalid_canonical_is_dropped_and_both_urls_use_permalink(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => 'mailto:editor@example.com' ] );

		$this->assertSame( '', $ctx->meta()['canonical'], 'invalid canonical must be dropped by MetaPayload' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/post/' );
	}

	/**
	 * M-6 case 9: an off-site canonical is rejected by the same-host rule.
	 */
	public function test_external_canonical_is_dropped_and_both_urls_use_permalink(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => 'https://evil.com/hijack' ] );

		$this->assertSame( '', $ctx->meta()['canonical'], 'off-site canonical must be dropped by MetaPayload' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/post/' );
	}

	/**
	 * M-6 case 10: a protocol-relative canonical is rejected by the sanitizer.
	 */
	public function test_protocol_relative_canonical_is_dropped_and_both_urls_use_permalink(): void {
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => '//evil.com/hijack' ] );

		$this->assertSame( '', $ctx->meta()['canonical'], 'protocol-relative canonical must be dropped by MetaPayload' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/post/' );
	}

	/**
	 * M-6 case 11: a static homepage keeps its existing canonical and og:url.
	 */
	public function test_static_homepage_canonical_and_og_url_are_unchanged(): void {
		[ $ctx, $settings ] = $this->makeContext( 'front_page', 42 );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/' );
	}

	/**
	 * M-6 case 12: a separate posts page keeps its existing canonical and og:url.
	 */
	public function test_separate_posts_page_canonical_and_og_url_are_unchanged(): void {
		[ $ctx, $settings ] = $this->makeContext( 'posts_page', 9 );

		// The helper's get_option stub returns the fallback for page_for_posts,
		// which skips the separate-posts-page branch of Context::computePermalink().
		// Point it at a real page id and give that page a distinct permalink.
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) {
				if ( 'page_for_posts' === $key ) {
					return 9;
				}

				if ( 'rankkernel_settings' === $key ) {
					return SettingsStore::defaults();
				}

				if ( 'rankkernel_modules' === $key ) {
					return [ 'metadata' ];
				}

				return $fallback;
			}
		);
		Functions\when( 'get_permalink' )->alias(
			static function ( mixed $postId = 0 ): string {
				return 9 === (int) $postId ? 'https://example.com/blog/' : '';
			}
		);

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertSame( 'https://example.com/blog/', $ctx->permalink(), 'fixture must enter the separate-posts-page branch' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/blog/' );
	}

	/**
	 * M-6 case 13: author and date archives keep canonical and og:url on their
	 * permalink. No pagination composition is asserted here.
	 */
	public function test_author_and_date_archives_keep_canonical_and_og_url_on_permalink(): void {
		[ $authorCtx, $authorSettings, $authorQuery ] = $this->makeContext( 'archive', 5 );
		$authorQuery->shouldReceive( 'is_author' )->andReturn( true );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/bob/' );

		$this->assertSame( 'archive', $authorCtx->queriedType() );
		$this->assertHeadUrlsAgree( $this->renderHead( $authorCtx, $authorSettings ), 'https://example.com/author/bob/' );

		[ $dateCtx, $dateSettings ] = $this->makeContext( 'date', 0 );
		Functions\when( 'get_query_var' )->alias(
			static function ( string $key, mixed $fallback = 0 ): mixed {
				return match ( $key ) {
					'year'    => 2026,
					'monthnum' => 1,
					'day'     => 15,
					default   => $fallback,
				};
			}
		);
		Functions\when( 'get_day_link' )->justReturn( 'https://example.com/2026/01/15/' );

		$this->assertSame( 'archive', $dateCtx->queriedType() );
		$this->assertHeadUrlsAgree( $this->renderHead( $dateCtx, $dateSettings ), 'https://example.com/2026/01/15/' );
	}

	/**
	 * M-6 case 14: search emits no canonical and no og:url.
	 */
	public function test_search_omits_canonical_and_og_url(): void {
		[ $ctx, $settings ] = $this->makeContext( 'search', 0 );

		$this->assertNoCanonicalNoOgUrl( $this->renderHead( $ctx, $settings ) );
	}

	/**
	 * M-6 case 15: 404 emits no canonical and no og:url.
	 */
	public function test_404_omits_canonical_and_og_url(): void {
		[ $ctx, $settings ] = $this->makeContext( '404', 0 );

		$this->assertNoCanonicalNoOgUrl( $this->renderHead( $ctx, $settings ) );
	}

	/**
	 * M-6 case 16: with an override, exactly one canonical and at most one
	 * og:url are emitted, both carrying the override.
	 */
	public function test_canonical_and_og_url_cardinality_with_override(): void {
		$override           = 'https://example.com/cardinality-override/';
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => $override ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'rel="canonical"', 1 );
		$this->assertTagCount( $out, '<meta property="og:url"', 1 );
		$this->assertHeadUrlsAgree( $out, $override );
	}

	/**
	 * M-6 escaping: canonical and og:url apply the same output escaping.
	 */
	public function test_canonical_and_og_url_are_escaped_identically(): void {
		$override           = 'https://example.com/?a=1&b=2';
		[ $ctx, $settings ] = $this->makeSingularContext( [ 'canonical' => $override ] );

		$this->assertSame( $override, $ctx->meta()['canonical'], 'fixture must pass through MetaPayload sanitization' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/?a=1&amp;b=2' );
	}

	/**
	 * Stub get_query_var with a map of query variables.
	 *
	 * @param array<string, mixed> $vars Query variables keyed by name.
	 */
	private function stubQueryVars( array $vars ): void {
		Functions\when( 'get_query_var' )->alias(
			static function ( string $key, mixed $fallback = 0 ) use ( $vars ): mixed {
				return array_key_exists( $key, $vars ) ? $vars[ $key ] : $fallback;
			}
		);
	}

	/**
	 * Stub the paged query variable only.
	 *
	 * @param int $paged Page number.
	 */
	private function stubPaged( int $paged ): void {
		$this->stubQueryVars( [ 'paged' => $paged ] );
	}

	/**
	 * Install a fake rewrite global without stubbing the composition helpers.
	 *
	 * @param bool   $usePermalinks Whether pretty permalinks are enabled.
	 * @param bool   $trailing      Whether pretty URLs end in a slash.
	 * @param string $base          Configured pagination base slug.
	 */
	private function setRewriteGlobal( bool $usePermalinks, bool $trailing, string $base ): void {
		$GLOBALS['wp_rewrite'] = new class( $usePermalinks, $trailing, $base ) { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture for WordPress rewrite global.
			/**
			 * Configured pagination base slug.
			 *
			 * @var string
			 */
			public string $pagination_base;

			/**
			 * Whether pretty URLs end in a slash.
			 *
			 * @var bool
			 */
			public bool $use_trailing_slashes;

			/**
			 * Create the rewrite stub.
			 *
			 * @param bool   $permalinks Whether pretty permalinks are enabled.
			 * @param bool   $trailing   Whether pretty URLs end in a slash.
			 * @param string $base       Configured pagination base slug.
			 */
			public function __construct(
				private bool $permalinks,
				bool $trailing,
				string $base
			) {
				$this->pagination_base      = $base;
				$this->use_trailing_slashes = $trailing;
			}

			/**
			 * Report whether pretty permalinks are enabled.
			 *
			 * @return bool
			 */
			public function using_permalinks(): bool {
				return $this->permalinks;
			}
		};
	}

	/**
	 * Install the rewrite global plus faithful core URL helpers.
	 *
	 * @param bool   $usePermalinks Whether pretty permalinks are enabled.
	 * @param bool   $trailing      Whether pretty URLs end in a slash.
	 * @param string $base          Configured pagination base slug.
	 */
	private function stubRewrite( bool $usePermalinks = true, bool $trailing = true, string $base = 'page' ): void {
		$this->setRewriteGlobal( $usePermalinks, $trailing, $base );

		Functions\when( 'trailingslashit' )->alias(
			static fn ( string $value ): string => rtrim( $value, '/' ) . '/'
		);
		Functions\when( 'user_trailingslashit' )->alias(
			static function ( string $value ): string {
				return $GLOBALS['wp_rewrite']->use_trailing_slashes
					? rtrim( $value, '/' ) . '/'
					: rtrim( $value, '/' );
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( string|array $key, mixed $value = null, string $url = '' ): string {
				$params = is_array( $key ) ? $key : [ $key => $value ];

				if ( is_array( $key ) ) {
					$url = (string) $value;
				}

				$parts = explode( '?', $url, 2 );
				$path  = $parts[0];
				$args  = [];

				if ( isset( $parts[1] ) ) {
					parse_str( $parts[1], $args );
				}

				foreach ( $params as $paramKey => $paramValue ) {
					$args[ (string) $paramKey ] = $paramValue;
				}

				return $path . '?' . http_build_query( $args );
			}
		);
	}

	/**
	 * M-7 case 1: category page 1 keeps the base canonical.
	 */
	public function test_m7_category_page_one_uses_base_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubPaged( 1 );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/' );
	}

	/**
	 * M-7 case 2: category page 2 composes the paginated canonical from the permalink.
	 */
	public function test_m7_category_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/page/2/' );
	}

	/**
	 * M-7 case 3: category page 3 composes the matching page number.
	 */
	public function test_m7_category_page_three_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 3 );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/page/3/' );
	}

	/**
	 * M-7 case 4: a tag archive page 2 composes from the term link.
	 */
	public function test_m7_tag_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'tag', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/tag/news/' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/tag/news/page/2/' );
	}

	/**
	 * M-7 case 5: a custom taxonomy archive page 2 composes from the term link.
	 */
	public function test_m7_custom_taxonomy_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'tax', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/genre/jazz/' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/genre/jazz/page/2/' );
	}

	/**
	 * M-7 case 6: an author archive page 2 composes from the author URL.
	 */
	public function test_m7_author_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings, $query ] = $this->makeContext( 'author', 5 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		$query->shouldReceive( 'get_queried_object' )->andReturn( (object) [ 'ID' => 5 ] );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/bob/' );

		$this->assertSame( 'archive', $ctx->queriedType() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/author/bob/page/2/' );
	}

	/**
	 * M-7 case 7: a year archive page 2 composes from the year link.
	 */
	public function test_m7_year_archive_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'date', 0 );
		$this->stubRewrite();
		$this->stubQueryVars(
			[
				'paged' => 2,
				'year'  => 2026,
			]
		);
		Functions\when( 'get_year_link' )->justReturn( 'https://example.com/2026/' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/2026/page/2/' );
	}

	/**
	 * M-7 case 8: a month archive page 2 composes from the month link.
	 */
	public function test_m7_month_archive_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'date', 0 );
		$this->stubRewrite();
		$this->stubQueryVars(
			[
				'paged'    => 2,
				'year'     => 2026,
				'monthnum' => 1,
			]
		);
		Functions\when( 'get_month_link' )->justReturn( 'https://example.com/2026/01/' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/2026/01/page/2/' );
	}

	/**
	 * M-7 case 9: a day archive page 2 composes from the day link.
	 */
	public function test_m7_day_archive_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'date', 0 );
		$this->stubRewrite();
		$this->stubQueryVars(
			[
				'paged'    => 2,
				'year'     => 2026,
				'monthnum' => 1,
				'day'      => 15,
			]
		);
		Functions\when( 'get_day_link' )->justReturn( 'https://example.com/2026/01/15/' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/2026/01/15/page/2/' );
	}

	/**
	 * M-7 case 10: a post type archive page 2 composes from the archive link.
	 */
	public function test_m7_post_type_archive_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings, $query ] = $this->makeContext( 'cpt_archive', 0 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		$query->shouldReceive( 'get' )->with( 'post_type' )->andReturn( 'project' );
		Functions\when( 'get_post_type_archive_link' )->justReturn( 'https://example.com/projects/' );
		Functions\when( 'get_post_type_object' )->alias(
			static function (): object {
				return (object) [
					'labels' => (object) [ 'name' => 'Projects' ],
					'label'  => 'Projects',
				];
			}
		);

		$this->assertSame( 'archive', $ctx->queriedType() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/projects/page/2/' );
	}

	/**
	 * M-7 case 11: the latest-posts homepage page 1 keeps the base canonical.
	 */
	public function test_m7_latest_posts_home_page_one_uses_base_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'home', 0 );
		$this->stubPaged( 1 );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertTrue( $ctx->isPostsIndex() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/' );
	}

	/**
	 * M-7 case 12: the latest-posts homepage page 2 composes from the home URL.
	 */
	public function test_m7_latest_posts_home_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'home', 0 );
		$this->stubRewrite();
		$this->stubPaged( 2 );

		$this->assertTrue( $ctx->isPostsIndex() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/page/2/' );
	}

	/**
	 * M-7 case 13: a separate posts page page 1 keeps the base canonical.
	 */
	public function test_m7_separate_posts_page_one_uses_base_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'posts_page', 9 );
		$this->stubPaged( 1 );
		$this->stubSeparatePostsPage();

		$this->assertSame( 'https://example.com/blog/', $ctx->permalink() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/blog/' );
	}

	/**
	 * M-7 case 14: a separate posts page page 2 composes from the posts page permalink.
	 */
	public function test_m7_separate_posts_page_two_uses_paginated_canonical(): void {
		[ $ctx, $settings ] = $this->makeContext( 'posts_page', 9 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		$this->stubSeparatePostsPage();

		$this->assertTrue( $ctx->isPostsIndex() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/blog/page/2/' );
	}

	/**
	 * Point the fixture at a real separate posts page with a distinct permalink.
	 */
	private function stubSeparatePostsPage(): void {
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) {
				if ( 'page_for_posts' === $key ) {
					return 9;
				}
				if ( 'rankkernel_settings' === $key ) {
					return SettingsStore::defaults();
				}
				if ( 'rankkernel_modules' === $key ) {
					return [ 'metadata' ];
				}
				return $fallback;
			}
		);
		Functions\when( 'get_permalink' )->alias(
			static function ( mixed $postId = 0 ): string {
				return 9 === (int) $postId ? 'https://example.com/blog/' : '';
			}
		);
	}

	/**
	 * M-7 safeguard: a static front page is never treated as a posts index, even when paged.
	 */
	public function test_m7_static_front_page_never_gets_archive_pagination(): void {
		[ $ctx, $settings ] = $this->makeContext( 'front_page', 42 );
		$this->stubPaged( 2 );

		$this->assertSame( 'home', $ctx->queriedType() );
		$this->assertFalse( $ctx->isPostsIndex(), 'static front page must not be a posts index' );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/' );
	}

	/**
	 * M-7 URL mode: pretty permalinks without trailing slashes.
	 */
	public function test_m7_pretty_no_trailing_slash(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite( true, false );
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/category/news' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/news/page/2' );
	}

	/**
	 * M-7 URL mode: plain permalinks add one paged query argument to the base.
	 */
	public function test_m7_plain_permalinks_add_single_paged_query_arg(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite( false );
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/?cat=7' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/?cat=7&amp;paged=2' );
	}

	/**
	 * M-7 URL mode: a custom pagination base is used verbatim.
	 */
	public function test_m7_custom_pagination_base(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite( true, true, 'segment' );
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/category/news/' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/news/segment/2/' );
	}

	/**
	 * M-7 URL mode: an index.php style base keeps its path prefix.
	 */
	public function test_m7_index_php_style_base(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/index.php/category/news/' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/index.php/category/news/page/2/' );
	}

	/**
	 * M-7 URL mode: a subdirectory base keeps its directory prefix.
	 */
	public function test_m7_subdirectory_base(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/blog/category/news/' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/blog/category/news/page/2/' );
	}

	/**
	 * M-7 URL mode: an existing query string survives on the paginated URL.
	 */
	public function test_m7_existing_query_string_is_preserved(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/category/news/?filter=popular' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/news/page/2/?filter=popular' );
	}

	/**
	 * M-7 URL mode: an existing paged query arg is replaced, never duplicated.
	 */
	public function test_m7_existing_paged_arg_is_not_duplicated(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite( false );
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/?paged=2' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/?paged=2' );
	}

	/**
	 * M-7 edge: a pretty base carrying a paged arg must not duplicate it.
	 *
	 * The path suffix already represents paged, so the raw query argument is
	 * stripped while every other arg, its order and the fragment survive.
	 * Canonical and og:url must resolve to the exact same URL.
	 */
	public function test_m7_pretty_base_drops_existing_paged_arg(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/category/?filter=popular&paged=2' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/page/2/?filter=popular' );
	}

	/**
	 * M-7 edge: a pretty base with only a paged arg yields a clean paginated URL.
	 *
	 * Removing the sole query argument leaves no trailing query marker behind.
	 */
	public function test_m7_pretty_base_with_only_paged_arg(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/category/?paged=2' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/page/2/' );
	}

	/**
	 * M-7 URL mode: a fragment stays last, pagination is never appended after it.
	 */
	public function test_m7_fragment_is_not_used_as_pagination_suffix(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.com/category/news/#section' );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/news/page/2/#section' );
	}

	/**
	 * M-7 override: a valid canonical override on page 2 wins unchanged on both tags.
	 */
	public function test_m7_valid_override_on_page_two_wins(): void {
		$override           = 'https://example.com/term-canonical-override/';
		[ $ctx, $settings ] = $this->makeContext( 'term', 7, [ 'canonical' => $override ] );
		Functions\when( 'get_term_meta' )->justReturn( [ 'canonical' => $override ] );
		$this->stubPaged( 2 );

		$this->assertSame( $override, $ctx->meta()['canonical'] );
		$out = $this->renderHead( $ctx, $settings );
		$this->assertHeadUrlsAgree( $out, $override );
		$this->assertStringNotContainsString( 'page/2', $out );
	}

	/**
	 * M-7 override: an empty canonical on page 2 uses the composed default on both tags.
	 */
	public function test_m7_empty_override_on_page_two_uses_paginated_default(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7, [ 'canonical' => '' ] );
		$this->stubRewrite();
		$this->stubPaged( 2 );

		$this->assertSame( '', $ctx->meta()['canonical'] );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/page/2/' );
	}

	/**
	 * M-7 guard: search with a paged variable still omits canonical and og:url.
	 */
	public function test_m7_search_with_paged_omits_both_urls(): void {
		[ $ctx, $settings ] = $this->makeContext( 'search', 0 );
		$this->stubPaged( 2 );

		$this->assertNoCanonicalNoOgUrl( $this->renderHead( $ctx, $settings ) );
	}

	/**
	 * M-7 guard: 404 with a paged variable still omits canonical and og:url.
	 */
	public function test_m7_404_with_paged_omits_both_urls(): void {
		[ $ctx, $settings ] = $this->makeContext( '404', 0 );
		$this->stubPaged( 2 );

		$this->assertNoCanonicalNoOgUrl( $this->renderHead( $ctx, $settings ) );
	}

	/**
	 * M-7 guard: a singular post never receives archive pagination.
	 */
	public function test_m7_singular_post_ignores_archive_pagination(): void {
		[ $ctx, $settings ] = $this->makeSingularContext();
		$this->stubPaged( 2 );

		$this->assertSame( 'post', $ctx->queriedType() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/post/' );
	}

	/**
	 * M-7 cardinality: exactly one canonical and one og:url on a paginated archive.
	 */
	public function test_m7_no_duplicate_canonical_or_og_url_on_paginated_archive(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$this->stubPaged( 2 );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertTagCount( $out, 'rel="canonical"', 1 );
		$this->assertTagCount( $out, '<meta property="og:url"', 1 );
		$this->assertHeadUrlsAgree( $out, 'https://example.com/category/page/2/' );
	}

	/**
	 * M-7 fallback: a missing rewrite global yields the base permalink, not a malformed URL.
	 */
	public function test_m7_missing_rewrite_global_falls_back_to_base_permalink(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->stubPaged( 2 );
		$GLOBALS['wp_rewrite'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture for WordPress rewrite global.

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/' );
	}

	/**
	 * M-7 fallback: a missing plain-mode helper yields the base permalink.
	 *
	 * Brain Monkey keeps functions stubbed in earlier tests physically
	 * defined, so this guard case runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_m7_missing_composition_helper_falls_back_to_base_permalink(): void {
		[ $ctx, $settings ] = $this->makeContext( 'term', 7 );
		$this->setRewriteGlobal( false, true, 'page' );
		$this->stubPaged( 2 );

		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/' );
	}

	/**
	 * M-7 accessor: pagination falls back to the injected query's paged var.
	 */
	public function test_m7_paged_falls_back_to_query_get(): void {
		[ $ctx, $settings, $query ] = $this->makeContext( 'term', 7 );
		$this->stubRewrite();
		$query->shouldReceive( 'get' )->with( 'paged' )->andReturn( 2 );

		$this->assertSame( 2, $ctx->paged() );
		$this->assertHeadUrlsAgree( $this->renderHead( $ctx, $settings ), 'https://example.com/category/page/2/' );
	}

	/**
	 * RK-P2-16 exact reproducer: mismatched default id must not emit metadata
	 * from the wrong attachment while og:image keeps the configured URL.
	 */
	public function test_rkp216_mismatched_default_id_emits_no_wrong_metadata(): void {
		[ $ctx, $settings ] = $this->makeContext(
			'archive',
			9,
			[],
			[
				'social_default_image'    => 'https://example.com/configured.jpg',
				'social_default_image_id' => 91,
			]
		);

		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/other.jpg' );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.com/other-large.jpg' );
		Functions\when( 'get_post_meta' )->justReturn( 'Wrong attachment alt' );
		Functions\when( 'wp_get_attachment_image_src' )->justReturn( [ 'https://example.com/other.jpg', 1200, 630 ] );

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image" content="https://example.com/configured.jpg"', $out );
		$this->assertStringNotContainsString( 'property="og:image:width"', $out );
		$this->assertStringNotContainsString( 'property="og:image:height"', $out );
		$this->assertStringNotContainsString( 'property="og:image:alt"', $out );
	}

	/**
	 * RK-P2-16: a full-size URL match must use full-size dimensions, never
	 * the dimensions of a different-size rendition.
	 */
	public function test_rkp216_full_size_match_uses_full_dimensions(): void {
		[ $ctx, $settings ] = $this->makeContext(
			'archive',
			9,
			[],
			[
				'social_default_image'    => 'https://example.com/default.jpg',
				'social_default_image_id' => 42,
			]
		);

		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/default.jpg' );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_src' )->alias(
			static fn ( int $id, string $size ): array => 'full' === $size
				? [ 'https://example.com/default.jpg', 1600, 900 ]
				: [ 'https://example.com/default-large.jpg', 1024, 576 ]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image:width" content="1600"', $out );
		$this->assertStringContainsString( 'property="og:image:height" content="900"', $out );
		$this->assertStringNotContainsString( 'content="1024"', $out );
	}

	/**
	 * RK-P2-16: a large-rendition URL match uses large dimensions.
	 */
	public function test_rkp216_large_match_uses_large_dimensions(): void {
		[ $ctx, $settings ] = $this->makeContext(
			'archive',
			9,
			[],
			[
				'social_default_image'    => 'https://example.com/default-large.jpg',
				'social_default_image_id' => 42,
			]
		);

		Functions\when( 'wp_get_attachment_url' )->justReturn( 'https://example.com/default.jpg' );
		Functions\when( 'wp_get_attachment_image_url' )->alias(
			static fn ( int $id, string $size ): string => 'large' === $size
				? 'https://example.com/default-large.jpg'
				: 'https://example.com/default.jpg'
		);
		Functions\when( 'wp_get_attachment_image_src' )->alias(
			static fn ( int $id, string $size ): array => 'large' === $size
				? [ 'https://example.com/default-large.jpg', 1024, 576 ]
				: [ 'https://example.com/default.jpg', 1600, 900 ]
		);

		$out = $this->renderHead( $ctx, $settings );

		$this->assertStringContainsString( 'property="og:image:width" content="1024"', $out );
		$this->assertStringContainsString( 'property="og:image:height" content="576"', $out );
		$this->assertStringNotContainsString( 'content="1600"', $out );
	}
}
