<?php
/**
 * Elementor save bridge tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\Analysis\AnalysisScore;
use RankKernel\Modules\Elementor\ElementorSaveBridge;

require_once __DIR__ . '/ElementorDocumentDouble.php';

/**
 * Elementor save bridge tests.
 */
final class ElementorSaveBridgeTest extends TestCase {
	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$GLOBALS['rk_save_meta']        = [ '_elementor_edit_mode' => 'builder' ];
		$GLOBALS['rk_save_post_type']   = 'post';
		$GLOBALS['rk_save_can_edit']    = true;
		$GLOBALS['rk_save_autosave']    = false;
		$GLOBALS['rk_save_updated']     = [];
		$GLOBALS['rk_save_post_object'] = true;

		Functions\when( 'get_post_meta' )->alias(
			static function ( int $postId, string $key, bool $single ): mixed {
				unset( $postId, $single );

				return $GLOBALS['rk_save_meta'][ $key ] ?? '';
			}
		);
		Functions\when( 'get_post_type' )->alias(
			static function ( int $postId ): string {
				unset( $postId );

				return (string) ( $GLOBALS['rk_save_post_type'] ?? 'post' );
			}
		);
		Functions\when( 'get_post_types' )->alias( static fn (): array => [ 'post', 'page' ] );
		Functions\when( 'current_user_can' )->alias( static fn (): bool => (bool) ( $GLOBALS['rk_save_can_edit'] ?? true ) );
		Functions\when( 'wp_is_post_autosave' )->alias( static fn (): bool => (bool) ( $GLOBALS['rk_save_autosave'] ?? false ) );
		Functions\when( 'wp_is_post_revision' )->alias( static fn (): bool => false );
		Functions\when( 'get_post' )->alias(
			static function ( int $postId ): mixed {
				if ( empty( $GLOBALS['rk_save_post_object'] ) ) {
					return null;
				}

				$post               = new \WP_Post();
				$post->ID           = $postId;
				$post->post_title   = 'Hello';
				$post->post_content = 'Some content about testing.';
				$post->post_name    = 'hello';
				$post->post_type    = 'post';

				return $post;
			}
		);
		Functions\when( 'get_post_thumbnail_id' )->alias(
			static function ( int $postId = 0 ): int {
				unset( $postId );

				return 0;
			}
		);
		Functions\when( 'home_url' )->alias( static fn ( string $path = '' ): string => 'https://example.com' . $path );
		Functions\when( '__' )->alias( static fn ( string $text ): string => $text );
		Functions\when( 'number_format_i18n' )->alias( static fn ( float $number, int $decimals = 0 ): string => (string) number_format( $number, $decimals ) );
		Functions\when( 'wp_parse_url' )->alias(
			static function ( string $url, int $component = -1 ): mixed {
				if ( PHP_URL_HOST !== $component ) {
					return false;
				}

				return preg_match( '~^[a-z][a-z0-9+.-]*://([^/?#]+)~i', $url, $matches )
					? strtolower( (string) preg_replace( '/[0-9]+$/', '', $matches[1] ) )
					: '';
			}
		);
		Functions\when( 'get_post_field' )->alias( static fn (): string => 'fallback content' );
		Functions\when( 'update_post_meta' )->alias(
			static function ( int $postId, string $key, mixed $value ): bool {
				unset( $postId, $value );

				$GLOBALS['rk_save_updated'][] = $key;

				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'add_action' )->justReturn( true );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		unset( $GLOBALS['rk_save_meta'], $GLOBALS['rk_save_post_type'], $GLOBALS['rk_save_can_edit'], $GLOBALS['rk_save_autosave'], $GLOBALS['rk_save_updated'], $GLOBALS['rk_save_post_object'] );
		parent::tearDown();
	}

	/**
	 * Whether the save handler stored a score record.
	 *
	 * @return bool The result.
	 */
	private static function storedScore(): bool {
		foreach ( $GLOBALS['rk_save_updated'] as $key ) {
			if ( AnalysisScore::META_KEY === $key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Test a valid document save reaches the save handler.
	 */
	public function test_valid_save_reaches_handler(): void {
		$GLOBALS['rk_save_meta']['_rankkernel_meta_data'] = [
			'focus_keywords' => [ 'testing' ],
			'description'    => 'A description.',
		];

		$bridge = new ElementorSaveBridge();

		$bridge->handle( new ElementorDocumentDouble( 42 ), [] );

		$this->assertTrue( self::storedScore() );
	}

	/**
	 * Test a library template save is skipped.
	 */
	public function test_library_template_is_skipped(): void {
		$GLOBALS['rk_save_post_type'] = 'elementor_library';

		$bridge = new ElementorSaveBridge();

		$bridge->handle( new ElementorDocumentDouble( 7 ), [] );

		$this->assertFalse( self::storedScore() );
	}

	/**
	 * Test a non Elementor post save is skipped.
	 */
	public function test_non_builder_post_is_skipped(): void {
		$GLOBALS['rk_save_meta']['_elementor_edit_mode'] = '';

		$bridge = new ElementorSaveBridge();

		$bridge->handle( new ElementorDocumentDouble( 42 ), [] );

		$this->assertFalse( self::storedScore() );
	}

	/**
	 * Test a save without capability is skipped.
	 */
	public function test_save_without_capability_is_skipped(): void {
		$GLOBALS['rk_save_can_edit'] = false;

		$bridge = new ElementorSaveBridge();

		$bridge->handle( new ElementorDocumentDouble( 42 ), [] );

		$this->assertFalse( self::storedScore() );
	}

	/**
	 * Test an autosave is skipped.
	 */
	public function test_autosave_is_skipped(): void {
		$GLOBALS['rk_save_autosave'] = true;

		$bridge = new ElementorSaveBridge();

		$bridge->handle( new ElementorDocumentDouble( 42 ), [] );

		$this->assertFalse( self::storedScore() );
	}

	/**
	 * Test an unresolvable document is skipped.
	 */
	public function test_unresolvable_document_is_skipped(): void {
		$bridge = new ElementorSaveBridge();

		$bridge->handle( null, [] );

		$this->assertFalse( self::storedScore() );
	}

	/**
	 * Test HTML resolution prefers the Elementor extraction.
	 */
	public function test_resolve_html_prefers_elementor_extraction(): void {
		$GLOBALS['rk_save_meta']['_elementor_data'] = [
			[
				'id'         => 'abc123',
				'elType'     => 'widget',
				'widgetType' => 'text-editor',
				'settings'   => [ 'editor' => '<p>Elementor content.</p>' ],
				'elements'   => [],
			],
		];

		$bridge = new ElementorSaveBridge();

		$this->assertSame( '<p>Elementor content.</p>', $bridge->resolveHtml( 42 ) );
	}

	/**
	 * Test HTML resolution yields empty string without elementor data.
	 *
	 * ElementorContent exists, so its empty extraction wins over the
	 * post_content fallback, which applies only when that class is
	 * unavailable.
	 */
	public function test_resolve_html_empty_without_elementor_data(): void {
		$GLOBALS['rk_save_meta']['_elementor_data'] = '';

		$bridge = new ElementorSaveBridge();

		$this->assertSame( '', $bridge->resolveHtml( 42 ) );
	}
	/**
	 * The extracted document HTML reaches the score handler.
	 *
	 * The regression this guards: resolveHtml() ran but its result was
	 * discarded, so Elementor documents scored their empty post_content.
	 * The fixture post_content never mentions "harbor"; the Elementor
	 * document does, so a stored score above the row-only score proves
	 * the extraction reached storage.
	 */
	public function test_extracted_html_reaches_score_storage(): void {
		$GLOBALS['rk_save_meta']['_rankkernel_meta_data'] = [
			'focus_keywords' => [ 'harbor' ],
			'description'    => 'A description.',
		];
		$GLOBALS['rk_save_meta']['_elementor_data']       = '[{"id":"sec1","elType":"section","settings":[],"elements":[{"id":"col1","elType":"column","settings":[],"elements":[{"id":"w1","elType":"widget","widgetType":"heading","settings":{"title":"Harbor lights at dusk","header_size":"h1"}},{"id":"w2","elType":"widget","widgetType":"text-editor","settings":{"editor":"<p>The harbor shelters fishing boats. Harbor pilots guide every harbor arrival.</p>"}}]}]}]';

		$captured = [];

		Functions\when( 'update_post_meta' )->alias(
			static function ( int $postId, string $key, mixed $value ) use ( &$captured ): bool {
				unset( $postId );

				$captured[ $key ]             = $value;
				$GLOBALS['rk_save_updated'][] = $key;

				return true;
			}
		);

		$bridge = new ElementorSaveBridge();

		$bridge->handle( new ElementorDocumentDouble( 42 ), [] );

		$this->assertArrayHasKey( AnalysisScore::SCORE_VALUE_KEY, $captured );

		$rowOnly   = ( new AnalysisScore() )->compute( 42 );
		$extracted = $bridge->resolveHtml( 42 );
		$expected  = ( new AnalysisScore() )->compute( 42, $extracted );

		$this->assertNotSame( '', $extracted );
		$this->assertIsArray( $rowOnly );
		$this->assertIsArray( $expected );
		$this->assertGreaterThan( $rowOnly['score'], $expected['score'] );
		$this->assertSame( $expected['score'], (int) $captured[ AnalysisScore::SCORE_VALUE_KEY ] );
	}
}
