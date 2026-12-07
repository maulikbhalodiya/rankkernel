<?php
/**
 * ImageSeoPage tests, save routing and guarded writes.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Admin\ImageSeoPage;
use RankKernel\Modules\ImageSeo\ImageBulkApplier;
use RankKernel\Modules\ImageSeo\ImageInventory;
use RankKernel\Modules\ImageSeo\ImageSeoSettings;

/**
 * Image SEO Page Test.
 */
final class ImageSeoPageTest extends TestCase {
	/**
	 * Option store backing the get_option and update_option stubs.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = [];

	/**
	 * Transient store backing the transient stubs.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = [];

	/**
	 * Redirect target captured from wp_safe_redirect.
	 *
	 * @var string
	 */
	private string $redirect = '';

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}

		if ( ! defined( 'RANKKERNEL_TESTING' ) ) {
			define( 'RANKKERNEL_TESTING', true );
		}

		if ( ! defined( 'RANKKERNEL_FILE' ) ) {
			define( 'RANKKERNEL_FILE', '/tmp/rankkernel.php' );
		}

		$this->stored     = [];
		$this->transients = [];
		$this->redirect   = '';

		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				return $this->stored[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $key, mixed $value, mixed $rest = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress update_option signature.
				$this->stored[ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( string $key ): mixed {
				return $this->transients[ $key ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $key, mixed $value, int $ttl = 0 ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress set_transient signature.
				$this->transients[ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( string $key ): bool {
				unset( $this->transients[ $key ] );

				return true;
			}
		);

		Functions\when( 'sanitize_key' )->alias( static fn ( mixed $v ): string => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $v ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test double mirrors WordPress text field sanitization without loading WordPress.
		Functions\when( 'wp_unslash' )->alias(
			static function ( mixed $v ): mixed {
				if ( is_array( $v ) ) {
					return array_map(
						static fn( mixed $item ): mixed => is_string( $item ) ? stripslashes( $item ) : $item,
						$v
					);
				}

				return is_string( $v ) ? stripslashes( $v ) : $v;
			}
		);
		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'esc_html__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'esc_attr__' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_html' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'esc_attr' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'esc_url' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'checked' )->alias( static fn ( mixed $c ): string => $c ? ' checked' : '' );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'admin_url' )->alias( static fn ( string $v ): string => 'https://example.com/wp-admin/' . $v );
		Functions\when( 'add_query_arg' )->alias(
			static function ( array $args, string $url ): string {
				return $url . '&' . http_build_query( $args );
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			function ( string $url ): bool {
				$this->redirect = $url;

				return true;
			}
		);
		Functions\when( 'wp_die' )->alias(
			static function (): void {
				throw new \RuntimeException( 'wp_die' );
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $v ): string => strip_tags( $v ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test stub mirrors wp_strip_all_tags.
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		$_POST                     = [];
		$_GET                      = [];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build the page with an empty library inventory.
	 *
	 * WordPress is not loaded in unit tests, so the real inventory
	 * returns zero rows and the fake wpdb is never consulted.
	 *
	 * @return ImageSeoPage The result.
	 */
	private function page(): ImageSeoPage {
		$inventory = new ImageInventory();

		return new ImageSeoPage( new ImageSeoSettings(), $inventory, new ImageBulkApplier( $inventory, new ImageSeoSettings() ) );
	}

	/**
	 * Test settings save stores valid input and redirects to settings notice.
	 */
	public function test_settings_save_stores_valid_input(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_image_settings_save' => '1',
			'rk_image_runtime_alt'           => '1',
			'rk_image_alt_template'          => '%%image_filename%%',
			'rk_image_title_template'        => '%%image_title%%',
		];

		$this->page()->maybeHandleSave();

		$stored = $this->stored[ ImageSeoSettings::OPTION ];

		$this->assertTrue( $stored['runtime_alt'] );
		$this->assertSame( '%%image_filename%%', $stored['alt_template'] );
		$this->assertStringContainsString( 'rk_notice=settings', $this->redirect );
	}

	/**
	 * Test settings save with an unknown token redirects with an error and stores nothing.
	 */
	public function test_settings_save_rejects_unknown_token(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_image_settings_save' => '1',
			'rk_image_alt_template'          => '%%nope%%',
		];

		$this->page()->maybeHandleSave();

		$this->assertArrayNotHasKey( ImageSeoSettings::OPTION, $this->stored );
		$this->assertStringContainsString( 'rk_error=save_failed', $this->redirect );
	}

	/**
	 * Test settings save requires authorization.
	 */
	public function test_settings_save_requires_authorization(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [ 'rankkernel_image_settings_save' => '1' ];

		$this->expectException( \RuntimeException::class );

		$this->page()->maybeHandleSave();
	}

	/**
	 * Test preview with no selection redirects with the empty error.
	 */
	public function test_preview_without_selection_redirects_empty(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [ 'rankkernel_image_preview' => '1' ];

		$this->page()->maybeHandleSave();

		$this->assertStringContainsString( 'rk_error=preview_empty', $this->redirect );
	}

	/**
	 * Test apply without a stored preview redirects with the expired error.
	 */
	public function test_apply_without_preview_redirects_expired(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_image_apply' => '1',
			'rk_image_items'         => [
				5 => [ 'alt' => 'Something' ],
			],
		];

		$this->page()->maybeHandleSave();

		$this->assertStringContainsString( 'rk_error=apply_expired', $this->redirect );
	}
}
