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
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->alts   = [];
		$this->titles = [];
		$this->types  = [];
		$this->urlIds = [];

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
				$value = $this->alts[ $id ] ?? '';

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

		$runtime = $this->runtime(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_title%%',
			]
		);

		$out = $runtime->filterHtml( '<img class="wp-image-31" src="https://example.com/uploads/renamed.jpg" />' );

		$this->assertStringContainsString( 'alt="Class Title"', $out );
	}
}
