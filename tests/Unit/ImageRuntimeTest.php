<?php
/**
 * ImageRuntime tests against a minimal Tag Processor double.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\ImageSeo\ImageRuntime;
use RankKernel\Modules\ImageSeo\ImageSeoSettings;

/**
 * Image Runtime Test.
 *
 * Every test runs isolated: the Tag Processor double defines a global
 * class name, and loading it in the shared process would flip the
 * class_exists gates of unrelated suites.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ImageRuntimeTest extends TestCase {
	/**
	 * Stored alt text keyed by attachment id.
	 *
	 * @var array<int, string>
	 */
	private array $alts = [];

	/**
	 * Attachment titles keyed by id.
	 *
	 * @var array<int, string>
	 */
	private array $titles = [];

	/**
	 * Attachment mime types keyed by id.
	 *
	 * @var array<int, string>
	 */
	private array $types = [];

	/**
	 * URL to attachment id map for the resolver stub.
	 *
	 * @var array<string, int>
	 */
	private array $urlIds = [];

	/**
	 * Stored attachment file paths keyed by id.
	 *
	 * @var array<int, string>
	 */
	private array $files = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->alts   = [];
		$this->titles = [];
		$this->types  = [];
		$this->urlIds = [];
		$this->files  = [];

		require_once __DIR__ . '/WpHtmlTagProcessorDouble.php';

		Functions\when( 'get_option' )->alias( static fn ( string $k, mixed $f = false ): mixed => $f );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $v ): string => strip_tags( $v ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test stub mirrors wp_strip_all_tags.
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'wp_is_json_request' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'get_bloginfo' )->justReturn( 'Example' );

		Functions\when( 'attachment_url_to_postid' )->alias(
			function ( string $url ): int {
				return $this->urlIds[ $url ] ?? 0;
			}
		);

		Functions\when( 'get_post_meta' )->alias(
			function ( int $id, string $key, bool $single = false ): mixed {
				if ( '_wp_attached_file' === $key ) {
					$value = $this->files[ $id ] ?? '';
				} else {
					$value = $this->alts[ $id ] ?? '';
				}

				return $single ? $value : [ $value ];
			}
		);

		Functions\when( 'get_post' )->alias(
			function ( int $id ): ?object {
				if ( ! isset( $this->titles[ $id ] ) ) {
					return null;
				}

				return (object) [
					'ID'             => $id,
					'post_title'     => $this->titles[ $id ],
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => $this->types[ $id ] ?? 'image/jpeg',
				];
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build the runtime with the given settings applied.
	 *
	 * @param array<string, mixed> $settings Settings to store.
	 * @return ImageRuntime The result.
	 */
	private function runtime( array $settings ): ImageRuntime {
		$store = new ImageSeoSettings();
		$store->set( $settings );

		return new ImageRuntime( $store );
	}

	/**
	 * Test missing alt is filled from the filename template.
	 */
	public function test_missing_alt_fills_from_filename(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<p><img src="https://example.com/uploads/sunset-beach.jpg" /></p>' );

		$this->assertStringContainsString( 'alt="sunset beach"', $out );
		$this->assertStringContainsString( '<p>', $out );
	}

	/**
	 * Test existing alt is never overwritten, including explicit empty.
	 */
	public function test_existing_and_empty_alt_are_preserved(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$kept  = $runtime->filterHtml( '<img src="https://example.com/uploads/a.jpg" alt="Author words" />' );
		$empty = $runtime->filterHtml( '<img src="https://example.com/uploads/b.jpg" alt="" />' );

		$this->assertStringContainsString( 'alt="Author words"', $kept );
		$this->assertStringNotContainsString( 'alt="a"', $kept );
		$this->assertStringContainsString( 'alt=""', $empty );
		$this->assertStringNotContainsString( 'alt="b"', $empty );
	}

	/**
	 * Test meaningless filenames produce no alt attribute.
	 */
	public function test_meaningless_filename_leaves_tag_alone(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<img src="https://example.com/uploads/IMG_20261207.jpg" />' );

		$this->assertStringNotContainsString( 'alt=', $out );
	}

	/**
	 * Test stored attachment alt wins over generated text.
	 */
	public function test_stored_alt_wins_over_generated(): void {
		$this->alts[11]                                        = 'Curator approved wording';
		$this->titles[11]                                      = 'Some title';
		$this->urlIds['https://example.com/uploads/photo.jpg'] = 11;

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<img src="https://example.com/uploads/photo.jpg" />' );

		$this->assertStringContainsString( 'alt="Curator approved wording"', $out );
	}

	/**
	 * Test decorative and avatar images are excluded.
	 *
	 * @dataProvider provide_excluded_tags
	 * @param string $html Excluded img tag.
	 */
	public function test_decorative_tags_are_excluded( string $html ): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Excluded tag fixtures.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_excluded_tags(): array {
		return [
			'aria-hidden'  => [ '<img src="https://example.com/uploads/icon.jpg" aria-hidden="true" />' ],
			'presentation' => [ '<img src="https://example.com/uploads/icon.jpg" role="presentation" />' ],
			'avatar class' => [ '<img src="https://example.com/uploads/face.jpg" class="avatar photo" />' ],
			'data uri'     => [ '<img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" />' ],
		];
	}

	/**
	 * Test title automation stays off while its switch is off.
	 */
	public function test_title_stays_off_by_default(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<img src="https://example.com/uploads/sunset-beach.jpg" />' );

		$this->assertStringContainsString( 'alt="sunset beach"', $out );
		$this->assertStringNotContainsString( 'title=', $out );
	}

	/**
	 * Test title fills when its own switch and template are set.
	 */
	public function test_title_fills_when_enabled(): void {
		$this->titles[21]                                     = 'Lake House';
		$this->urlIds['https://example.com/uploads/lake.jpg'] = 21;

		$runtime = $this->runtime(
			[
				'runtime_title'  => true,
				'title_template' => '%%image_title%%',
			]
		);

		$out = $runtime->filterHtml( '<img src="https://example.com/uploads/lake.jpg" />' );

		$this->assertStringContainsString( 'title="Lake House"', $out );
		$this->assertStringNotContainsString( 'alt=', $out );
	}

	/**
	 * Test feeds and admin contexts pass through untouched.
	 */
	public function test_excluded_contexts_pass_through(): void {
		Functions\when( 'is_feed' )->justReturn( true );

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$html = '<img src="https://example.com/uploads/sunset-beach.jpg" />';

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Test content without images returns byte identical.
	 */
	public function test_content_without_images_is_identical(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$html = '<p>No images here.</p>';

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Test wp-image class ids resolve without a URL lookup.
	 */
	public function test_class_id_resolves_without_lookup(): void {
		$this->titles[31] = 'Class Title';
		$this->types[31]  = 'image/jpeg';
		$this->files[31]  = '2026/12/renamed.jpg';

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_title%%',
			]
		);

		$out = $runtime->filterHtml( '<img class="wp-image-31" src="https://example.com/uploads/2026/12/renamed.jpg" />' );

		$this->assertStringContainsString( 'alt="Class Title"', $out );
	}

	/**
	 * Test an image inside a functional control is left untouched.
	 *
	 * A generated file name or attachment title does not describe what a
	 * link or button does, so the conservative contract is to skip these
	 * entirely rather than mislabel the control.
	 *
	 * @dataProvider provide_interactive_wrappers
	 * @param string $html Wrapped image markup.
	 */
	public function test_image_inside_interactive_container_is_skipped( string $html ): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Interactive wrapper fixtures.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_interactive_wrappers(): array {
		return [
			'anchor'         => [ '<a href="/gallery"><img src="https://example.com/uploads/sunset-beach.jpg" /></a>' ],
			'span in anchor' => [ '<a href="/gallery"><span><img src="https://example.com/uploads/sunset-beach.jpg" /></span></a>' ],
			'button'         => [ '<button type="button"><img src="https://example.com/uploads/sunset-beach.jpg" /></button>' ],
			'role button'    => [ '<div role="button" tabindex="0"><img src="https://example.com/uploads/sunset-beach.jpg" /></div>' ],
		];
	}

	/**
	 * Test an image inside a hidden or presentational ancestor is skipped.
	 *
	 * @dataProvider provide_hidden_ancestors
	 * @param string $html Wrapped image markup.
	 */
	public function test_image_inside_hidden_ancestor_is_skipped( string $html ): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Hidden ancestor fixtures.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_hidden_ancestors(): array {
		return [
			'aria-hidden true'   => [ '<div aria-hidden="true"><img src="https://example.com/uploads/sunset-beach.jpg" /></div>' ],
			'aria-hidden nested' => [ '<div aria-hidden="true"><span><img src="https://example.com/uploads/sunset-beach.jpg" /></span></div>' ],
			'hidden attribute'   => [ '<div hidden><img src="https://example.com/uploads/sunset-beach.jpg" /></div>' ],
			'role presentation'  => [ '<div role="presentation"><img src="https://example.com/uploads/sunset-beach.jpg" /></div>' ],
			'role none'          => [ '<div role="none"><img src="https://example.com/uploads/sunset-beach.jpg" /></div>' ],
			'template element'   => [ '<template><img src="https://example.com/uploads/sunset-beach.jpg" /></template>' ],
		];
	}

	/**
	 * Test the ancestor stack unwinds correctly after a nested skip.
	 *
	 * The regression this guards: popping an excluded ancestor on the
	 * first matching closing tag would leave the stack wrong and start
	 * filling images that are still inside the hidden subtree, or skip
	 * images that are outside it.
	 */
	public function test_ancestor_stack_unwinds_through_nested_tags(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$html = '<div aria-hidden="true"><span><em><img src="https://example.com/uploads/inside-skip.jpg" /></em></span></div>'
			. '<p><img src="https://example.com/uploads/sunset-beach.jpg" /></p>';

		$out = $runtime->filterHtml( $html );

		$this->assertStringNotContainsString( 'alt="inside skip"', $out );
		$this->assertStringContainsString( 'alt="sunset beach"', $out );
	}

	/**
	 * Test adjacent images are judged independently.
	 */
	public function test_adjacent_images_use_their_own_context(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$html = '<img src="https://example.com/uploads/one.jpg" />'
			. '<a href="/x"><img src="https://example.com/uploads/two.jpg" /></a>'
			. '<div aria-hidden="true"><img src="https://example.com/uploads/three.jpg" /></div>'
			. '<img src="https://example.com/uploads/four.jpg" />';

		$out = $runtime->filterHtml( $html );

		$this->assertStringContainsString( 'alt="one"', $out );
		$this->assertStringNotContainsString( 'alt="two"', $out );
		$this->assertStringNotContainsString( 'alt="three"', $out );
		$this->assertStringContainsString( 'alt="four"', $out );
	}

	/**
	 * Test an unclosed hidden ancestor fails closed for the rest of the chunk.
	 *
	 * Malformed markup cannot be resolved without tree construction,
	 * so the conservative choice is to stop filling rather than to
	 * risk writing into a hidden subtree.
	 */
	public function test_unclosed_hidden_ancestor_fails_closed(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$html = '<div aria-hidden="true"><img src="https://example.com/uploads/sunset-beach.jpg" />';

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Test an image that already carries an accessible name is skipped.
	 */
	public function test_image_with_own_accessible_name_is_skipped(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$html = '<img src="https://example.com/uploads/sunset-beach.jpg" aria-label="Hand written label" />';

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Test neither alt nor title is added inside an interactive container.
	 */
	public function test_interactive_container_receives_no_attributes(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'    => true,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%image_filename%%',
			]
		);

		$html = '<a href="/gallery"><img src="https://example.com/uploads/sunset-beach.jpg" /></a>';

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Test an image that declares a functional role is skipped.
	 *
	 * @dataProvider provide_functional_roles
	 * @param string $role Declared role.
	 */
	public function test_functional_role_image_is_skipped( string $role ): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'    => true,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%image_filename%%',
			]
		);

		$html = '<img role="' . $role . '" src="https://example.com/uploads/sunset-beach.jpg" />';

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Functional role fixtures.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_functional_roles(): array {
		return [
			'button' => [ 'button' ],
			'link'   => [ 'link' ],
		];
	}

	/**
	 * Test a class claiming another attachment cannot borrow its metadata.
	 *
	 * The wp-image-{id} class is authored markup. Trusting it blindly
	 * would let one image render another attachment's alt text, so the
	 * stored file name must match the image source before the id is used.
	 */
	public function test_mismatched_class_id_cannot_borrow_metadata(): void {
		$this->alts[41]   = 'Alt of a different image';
		$this->titles[41] = 'Different title';
		$this->types[41]  = 'image/jpeg';
		$this->files[41]  = '2026/12/completely-other.png';

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<img class="wp-image-41" src="https://example.com/uploads/2026/12/renamed.jpg" />' );

		$this->assertStringNotContainsString( 'Alt of a different image', $out );
		$this->assertStringNotContainsString( 'Different title', $out );
		$this->assertStringContainsString( 'alt="renamed"', $out );
	}

	/**
	 * Test a mismatched class falls back to the resolved source attachment.
	 */
	public function test_mismatched_class_falls_back_to_url_resolution(): void {
		$this->alts[42]  = 'Alt of the wrong image';
		$this->types[42] = 'image/jpeg';
		$this->files[42] = '2026/12/wrong.png';

		$this->alts[43]  = 'Alt of the right image';
		$this->types[43] = 'image/jpeg';
		$this->files[43] = '2026/12/right.jpg';
		$this->urlIds['https://example.com/uploads/2026/12/right.jpg'] = 43;

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<img class="wp-image-42" src="https://example.com/uploads/2026/12/right.jpg" />' );

		$this->assertStringContainsString( 'alt="Alt of the right image"', $out );
		$this->assertStringNotContainsString( 'Alt of the wrong image', $out );
	}

	/**
	 * Test a generated attribute stays stable on repeated processing.
	 */
	public function test_processing_is_idempotent(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'    => true,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%image_filename%%',
			]
		);

		$html = '<img src="https://example.com/uploads/sunset-beach.jpg" />';

		$once = $runtime->filterHtml( $html );

		$this->assertSame( $once, $runtime->filterHtml( $once ) );
		$this->assertSame( 1, substr_count( $once, 'alt=' ) );
		$this->assertSame( 1, substr_count( $once, 'title=' ) );
	}


	/**
	 * Test a source on another host never triggers an attachment lookup.
	 *
	 * The lookup can only ever fail for a foreign host, so skipping it
	 * keeps a page with many external images at zero extra queries.
	 */
	public function test_foreign_host_source_skips_attachment_lookup(): void {
		Functions\when( 'wp_parse_url' )->alias(
			static function ( string $url, int $component = -1 ): mixed {
				$host = (string) preg_replace( '#^[a-z]+://#i', '', $url );
				$host = explode( '/', $host )[0];

				return PHP_URL_HOST === $component ? $host : $url;
			}
		);
		Functions\when( 'home_url' )->justReturn( 'http://127.0.0.1:8902' );
		Functions\when( 'site_url' )->justReturn( 'http://127.0.0.1:8902' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'baseurl' => 'http://127.0.0.1:8902/wp-content/uploads' ] );

		$lookups = 0;

		Functions\when( 'attachment_url_to_postid' )->alias(
			static function ( string $url ) use ( &$lookups ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress signature.
				++$lookups;

				return 0;
			}
		);

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<img src="https://cdn.example.net/photos/mountain-lodge.jpg" />' );

		$this->assertStringContainsString( 'alt="mountain lodge"', $out );
		$this->assertSame( 0, $lookups );
	}

	/**
	 * Test a local source still resolves through one attachment lookup.
	 */
	public function test_local_host_source_uses_attachment_lookup(): void {
		Functions\when( 'wp_parse_url' )->alias(
			static function ( string $url, int $component = -1 ): mixed {
				$host = (string) preg_replace( '#^[a-z]+://#i', '', $url );
				$host = explode( '/', $host )[0];

				return PHP_URL_HOST === $component ? $host : $url;
			}
		);
		Functions\when( 'home_url' )->justReturn( 'http://127.0.0.1:8902' );
		Functions\when( 'site_url' )->justReturn( 'http://127.0.0.1:8902' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'baseurl' => 'http://127.0.0.1:8902/wp-content/uploads' ] );

		$this->alts[44]  = 'Local attachment alt';
		$this->types[44] = 'image/jpeg';
		$this->files[44] = '2026/12/local-photo.jpg';

		$lookups = 0;

		Functions\when( 'attachment_url_to_postid' )->alias(
			static function ( string $url ) use ( &$lookups ): int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress signature.
				++$lookups;

				return 44;
			}
		);

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<img src="http://127.0.0.1:8902/wp-content/uploads/2026/12/local-photo.jpg" />' );

		$this->assertStringContainsString( 'alt="Local attachment alt"', $out );
		$this->assertSame( 1, $lookups );
	}


	/**
	 * Test frontend processing never writes to the database.
	 *
	 * The whole point of the runtime layer is that it changes rendered
	 * output only. Any write here would silently rewrite stored data on
	 * a page view.
	 */
	public function test_frontend_processing_performs_no_writes(): void {
		$writes = 0;

		$this->alts[45]   = '';
		$this->titles[45] = 'Stored title';
		$this->types[45]  = 'image/jpeg';
		$this->files[45]  = '2026/12/stored-photo.jpg';
		$this->urlIds['http://127.0.0.1:8902/wp-content/uploads/2026/12/stored-photo.jpg'] = 45;

		$runtime = $this->runtime(
			[
				'runtime_alt'    => true,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%image_title%%',
			]
		);

		// Installed after the settings write that builds the runtime, so the
		// counter only observes the frontend processing path.
		$counter = static function () use ( &$writes ): int {
			++$writes;

			return 1;
		};

		Functions\when( 'update_post_meta' )->alias( $counter );
		Functions\when( 'update_option' )->alias( $counter );
		Functions\when( 'add_option' )->alias( $counter );
		Functions\when( 'delete_post_meta' )->alias( $counter );
		Functions\when( 'delete_option' )->alias( $counter );

		$out = $runtime->filterHtml(
			'<img src="http://127.0.0.1:8902/wp-content/uploads/2026/12/stored-photo.jpg" />'
			. '<a href="/x"><img src="https://cdn.example.net/photos/linked.jpg" /></a>'
		);

		$this->assertStringContainsString( 'alt="stored photo"', $out );
		$this->assertStringContainsString( 'title="Stored title"', $out );
		$this->assertSame( 0, $writes );
	}

	/**
	 * Test a decorative image never receives a title.
	 *
	 * An empty alt is the author's explicit decorative signal. A
	 * generated title would make assistive technology announce an image
	 * that was deliberately silenced, so title automation must skip it.
	 */
	public function test_decorative_image_never_receives_a_title(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'    => true,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%image_filename%%',
			]
		);

		$html = '<img src="https://example.com/uploads/ornament.jpg" alt="" />';

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Test an image with alt text never receives a generated title.
	 */
	public function test_described_image_never_receives_a_title(): void {
		$runtime = $this->runtime(
			[
				'runtime_alt'    => false,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%image_filename%%',
			]
		);

		$html = '<img src="https://example.com/uploads/lake.jpg" alt="Hand written" />';

		$this->assertSame( $html, $runtime->filterHtml( $html ) );
	}

	/**
	 * Test %%post_title%% resolves from the queried post in content.
	 */
	public function test_post_title_token_resolves_from_queried_post(): void {
		Functions\when( 'get_the_ID' )->justReturn( 7 );
		Functions\when( 'get_the_title' )->justReturn( 'Queried Post' );

		$runtime = $this->runtime(
			[
				'runtime_alt'    => false,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%post_title%%',
			]
		);

		$out = $runtime->filterContent( '<img src="https://example.com/uploads/lake.jpg" />' );

		$this->assertStringContainsString( 'title="Queried Post"', $out );
	}

	/**
	 * Test %%post_title%% resolves from the featured image post id.
	 */
	public function test_post_title_token_resolves_for_thumbnail(): void {
		Functions\when( 'get_the_title' )->alias(
			static fn ( int $id ): string => 8 === $id ? 'Thumb Post' : ''
		);

		$runtime = $this->runtime(
			[
				'runtime_alt'    => false,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%post_title%%',
			]
		);

		$out = $runtime->filterThumbnail( '<img src="https://example.com/uploads/lake.jpg" />', 8 );

		$this->assertStringContainsString( 'title="Thumb Post"', $out );
	}

	/**
	 * Test a class marker on a foreign host cannot claim a local attachment.
	 */
	public function test_foreign_class_marker_cannot_claim_local_attachment(): void {
		Functions\when( 'wp_parse_url' )->alias(
			static function ( string $url, int $component = -1 ): mixed {
				$host = (string) preg_replace( '#^[a-z]+://#i', '', $url );
				$host = explode( '/', $host )[0];

				return PHP_URL_HOST === $component ? $host : $url;
			}
		);
		Functions\when( 'home_url' )->justReturn( 'http://127.0.0.1:8902' );
		Functions\when( 'site_url' )->justReturn( 'http://127.0.0.1:8902' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'baseurl' => 'http://127.0.0.1:8902/wp-content/uploads' ] );

		$this->alts[46]  = 'Local private wording';
		$this->types[46] = 'image/jpeg';
		$this->files[46] = '2026/12/lake.jpg';

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$out = $runtime->filterHtml( '<img class="wp-image-46" src="https://cdn.example.net/photos/lake.jpg" />' );

		$this->assertStringNotContainsString( 'Local private wording', $out );
		$this->assertStringContainsString( 'alt="lake"', $out );
	}

	/**
	 * Test the title template controls title text, not the stored alt.
	 */
	public function test_title_uses_its_template_not_stored_alt(): void {
		$this->alts[60]   = 'Stored alt wording';
		$this->titles[60] = 'Attachment Title';
		$this->types[60]  = 'image/jpeg';
		$this->files[60]  = '2026/12/lake.jpg';
		$this->urlIds['https://example.com/uploads/2026/12/lake.jpg'] = 60;

		$runtime = $this->runtime(
			[
				'runtime_alt'    => false,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => true,
				'title_template' => '%%image_title%%',
			]
		);

		$out = $runtime->filterHtml( '<img src="https://example.com/uploads/2026/12/lake.jpg" />' );

		$this->assertStringContainsString( 'title="Attachment Title"', $out );
		$this->assertStringNotContainsString( 'Stored alt wording', $out );
	}
}
