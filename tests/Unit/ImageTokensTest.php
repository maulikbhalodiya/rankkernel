<?php
/**
 * ImageTokens tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RankKernel\Modules\ImageSeo\ImageTokens;

/**
 * Image Tokens Test.
 */
final class ImageTokensTest extends TestCase {
	/**
	 * Test unknown tokens are listed in order without duplicates.
	 */
	public function test_unknown_tokens_lists_in_order(): void {
		$this->assertSame(
			[ 'nope', 'alsono' ],
			ImageTokens::unknownTokens( '%%image_filename%% %%nope%% and %%alsono%% plus %%nope%%' )
		);
		$this->assertSame( [], ImageTokens::unknownTokens( 'plain text' ) );
		$this->assertSame( [], ImageTokens::unknownTokens( '%%image_title%%' ) );
	}

	/**
	 * Test map resolves each supported token from context.
	 */
	public function test_map_resolves_supported_tokens(): void {
		$map = ImageTokens::map(
			[
				'filename'    => 'sunset-beach.jpg',
				'title'       => 'Sunset <b>Beach</b>',
				'caption'     => 'Evening light',
				'description' => 'A photo.',
				'post_title'  => 'Summer Post',
				'sitename'    => 'Example',
				'ignored_key' => 'x',
			]
		);

		$this->assertSame( 'sunset beach', $map['image_filename'] );
		$this->assertSame( 'Sunset Beach', $map['image_title'] );
		$this->assertSame( 'Evening light', $map['image_caption'] );
		$this->assertSame( 'A photo.', $map['image_description'] );
		$this->assertSame( 'Summer Post', $map['post_title'] );
		$this->assertSame( 'Example', $map['sitename'] );
		$this->assertArrayNotHasKey( 'ignored_key', $map );
	}

	/**
	 * Test map tolerates non-array and non-string context values.
	 */
	public function test_map_tolerates_malformed_context(): void {
		$map = ImageTokens::map(
			[
				'filename' => [ 'array' ],
				'title'    => 42,
			]
		);

		$this->assertSame( '', $map['image_filename'] );
		$this->assertSame( '', $map['image_title'] );
	}

	/**
	 * Test render replaces tokens and empties unknown ones.
	 */
	public function test_render_replaces_and_empties_unknown(): void {
		$result = ImageTokens::render( '%%image_filename%% by %%author%%', [ 'filename' => 'lake-house.png' ] );

		$this->assertSame( 'lake house by', $result );
	}

	/**
	 * Test render without delimiters returns trimmed text.
	 */
	public function test_render_without_tokens_returns_trimmed_text(): void {
		$this->assertSame( 'plain', ImageTokens::render( '  plain  ', [] ) );
	}

	/**
	 * Test render collapses repeated whitespace.
	 */
	public function test_render_collapses_whitespace(): void {
		$result = ImageTokens::render(
			'%%image_filename%%  %%image_title%%',
			[
				'filename' => 'a.jpg',
				'title'    => 'B',
			]
		);

		$this->assertSame( 'a B', $result );
	}

	/**
	 * Test filename cleaning handles the documented cases.
	 *
	 * @dataProvider provideFilenames
	 * @param string $filename Raw basename.
	 * @param string $expected Cleaned words, empty when meaningless.
	 */
	public function test_clean_filename_cases( string $filename, string $expected ): void {
		$this->assertSame( $expected, ImageTokens::cleanFilename( $filename ) );
	}

	/**
	 * Filename fixtures, meaningful and meaningless.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provideFilenames(): array {
		return [
			'words with dashes'      => [ 'wordpress-dashboard.webp', 'wordpress dashboard' ],
			'words with underscores' => [ 'my_file_name.png', 'my file name' ],
			'keeps product numbers'  => [ 'product-ABC-123.png', 'product ABC 123' ],
			'keeps version numbers'  => [ 'api-v2-endpoint.png', 'api v2 endpoint' ],
			'strips size suffix'     => [ 'photo-300x200.jpg', 'photo' ],
			'keeps retina-ish tail'  => [ 'photo-2x.jpg', 'photo 2x' ],
			'percent decoding'       => [ 'caf%C3%A9-view.jpg', 'café view' ],
			'camera serial'          => [ 'IMG_20261207.jpg', '' ],
			'dsc serial'             => [ 'DSC_0042.jpg', '' ],
			'hash-like name'         => [ 'a3f9c1e27b.png', '' ],
			'pure number'            => [ '12345.jpg', '' ],
			'empty after strip'      => [ '.jpg', '' ],
			'no extension'           => [ 'sunrise', 'sunrise' ],
			'unicode kept'           => [ 'Zürich-See.jpg', 'Zürich See' ],
		];
	}

	/**
	 * Test map suppresses serial like attachment titles.
	 */
	public function test_map_suppresses_meaningless_title(): void {
		$map = ImageTokens::map(
			[
				'filename' => 'IMG_20261207.jpg',
				'title'    => 'IMG_20261207',
			]
		);

		$this->assertSame( '', $map['image_filename'] );
		$this->assertSame( '', $map['image_title'] );
		$this->assertSame( '', ImageTokens::render( '%%image_title%%', [ 'title' => 'IMG_20261207' ] ) );
		$this->assertSame( 'Harbor at dawn', ImageTokens::render( '%%image_title%%', [ 'title' => 'Harbor at dawn' ] ) );
	}

	/**
	 * Test render strips a separator left dangling by an emptied token.
	 */
	public function test_render_strips_dangling_separator(): void {
		$result = ImageTokens::render(
			'%%image_filename%% - %%sitename%%',
			[
				'filename' => 'IMG_20261207.jpg',
				'sitename' => 'Example',
			]
		);

		$this->assertSame( 'Example', $result );
	}

	/**
	 * Test that repeated placeholders all resolve.
	 */
	public function test_render_replaces_repeated_tokens(): void {
		$result = ImageTokens::render( '%%image_title%% - %%image_title%%', [ 'title' => 'T' ] );

		$this->assertSame( 'T - T', $result );
	}

	/**
	 * Test long output is capped.
	 */
	public function test_render_caps_output_length(): void {
		$result = ImageTokens::render( '%%image_title%%', [ 'title' => str_repeat( 'x', 500 ) ] );

		$this->assertSame( 200, strlen( $result ) );
	}

	/**
	 * Test the shared stem helper handles the real source shapes.
	 *
	 * @dataProvider provide_file_stem_cases
	 * @param string $path     Path or URL.
	 * @param string $expected Expected stem.
	 */
	public function test_file_stem_cases( string $path, string $expected ): void {
		$this->assertSame( $expected, ImageTokens::fileStem( $path ) );
	}

	/**
	 * Stem fixtures covering URLs, media paths and edge shapes.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provide_file_stem_cases(): array {
		return [
			'plain name'        => [ 'photo.jpg', 'photo' ],
			'media path'        => [ '2026/12/photo.jpg', 'photo' ],
			'url'               => [ 'https://example.com/uploads/2026/12/photo.jpg', 'photo' ],
			'url with query'    => [ 'https://example.com/uploads/photo.jpg?v=2', 'photo' ],
			'url with fragment' => [ 'https://example.com/uploads/photo.jpg#top', 'photo' ],
			'windows path'      => [ 'C:\\images\\photo.jpg', 'photo' ],
			'no extension'      => [ 'sunrise', 'sunrise' ],
			'extension only'    => [ '.jpg', '' ],
			'double extension'  => [ 'archive.tar.gz', 'archive.tar' ],
			'sized variant'     => [ 'photo-300x200.jpg', 'photo-300x200' ],
			'percent encoded'   => [ 'caf%C3%A9.jpg', 'caf%C3%A9' ],
		];
	}
}
