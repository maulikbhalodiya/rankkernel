<?php
/**
 * ImageSeoPage tests, save routing, result reporting and guarded writes.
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
use RankKernel\Admin\ImageSeoPage;
use RankKernel\Modules\ImageSeo\ImageBulkApplier;
use RankKernel\Modules\ImageSeo\ImageInventory;
use RankKernel\Modules\ImageSeo\ImageSeoSettings;

/**
 * Image SEO Page Test.
 *
 * Runs isolated: the WordPress function stubs here (notably
 * get_current_user_id) would otherwise change function_exists() results
 * for later suites in the same process.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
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
	 * Attachment rows keyed by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $posts = [];

	/**
	 * Attachment meta keyed by post id then meta key.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $meta = [];

	/**
	 * Redirect target captured from wp_safe_redirect.
	 *
	 * @var string
	 */
	private string $redirect = '';

	/**
	 * Whether metadata writes should persist.
	 *
	 * @var bool
	 */
	private bool $persistWrites = true;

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

		$this->stored        = [];
		$this->transients    = [];
		$this->redirect      = '';
		$this->posts         = [];
		$this->meta          = [];
		$this->persistWrites = true;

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
					$out = [];

					foreach ( $v as $key => $item ) {
						$out[ $key ] = is_array( $item ) ? array_map( static fn( mixed $leaf ): mixed => is_string( $leaf ) ? stripslashes( $leaf ) : $leaf, $item ) : ( is_string( $item ) ? stripslashes( $item ) : $item );
					}

					return $out;
				}

				return is_string( $v ) ? stripslashes( $v ) : $v;
			}
		);
		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( '_n' )->alias( static fn ( string $single, string $plural, int $number ): string => 1 === $number ? $single : $plural );
		Functions\when( 'esc_html__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'esc_attr__' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_html' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_attr' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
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
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Example' );

		Functions\when( 'get_post' )->alias(
			function ( int $id ): ?object {
				return isset( $this->posts[ $id ] ) ? (object) $this->posts[ $id ] : null;
			}
		);

		Functions\when( 'get_post_meta' )->alias(
			function ( int $id, string $key, bool $single = false ): mixed {
				$value = $this->meta[ $id ][ $key ] ?? '';

				return $single ? $value : [ $value ];
			}
		);

		Functions\when( 'metadata_exists' )->alias(
			function ( string $type, int $id, string $key ): bool {
				return array_key_exists( $key, $this->meta[ $id ] ?? [] );
			}
		);

		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, mixed $value ): bool {
				if ( $this->persistWrites ) {
					$this->meta[ $id ][ $key ] = $value;
				}

				return true;
			}
		);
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
	 * Build the page over the stubbed library.
	 *
	 * @return ImageSeoPage The result.
	 */
	private function page(): ImageSeoPage {
		$settings  = new ImageSeoSettings();
		$inventory = new ImageInventory();

		return new ImageSeoPage( $settings, $inventory, new ImageBulkApplier( $inventory, $settings ) );
	}

	/**
	 * Add an image attachment to the stubbed library.
	 *
	 * @param int         $id    Attachment id.
	 * @param string|null $alt   Stored alt, null for no meta row.
	 * @param string      $mime  Mime type.
	 */
	private function addAttachment( int $id, ?string $alt, string $mime = 'image/png' ): void {
		$this->posts[ $id ] = [
			'ID'             => $id,
			'post_title'     => 'sunset',
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => $mime,
			'post_parent'    => 0,
			'guid'           => 'https://example.com/uploads/sunset-' . $id . '.png',
		];

		$this->meta[ $id ]['_wp_attached_file'] = '2026/12/sunset-' . $id . '.png';

		if ( null !== $alt ) {
			$this->meta[ $id ]['_wp_attachment_image_alt'] = $alt;
		}
	}

	/**
	 * Seed a stored preview for the current user.
	 *
	 * @param array<int, array{current: string, suggested: string}> $items Preview items keyed by id.
	 */
	private function seedPreview( array $items ): void {
		$payload = [
			'created' => time(),
			'items'   => [],
		];

		foreach ( $items as $id => $entry ) {
			$payload['items'][ $id ] = [
				'current'   => $entry['current'],
				'suggested' => $entry['suggested'],
				'source'    => 'filename',
			];
		}

		$this->transients[ ImageBulkApplier::TRANSIENT_PREFIX . '1' ] = $payload;
	}

	/**
	 * Submit the apply form with the given posted items.
	 *
	 * @param array<int, string> $items Attachment id to alt value.
	 */
	private function submitApply( array $items ): void {
		$this->redirect = '';

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_image_apply' => '1',
			'_rk_image_apply_nonce'  => 'nonce',
			'rk_image_items'         => [],
		];

		foreach ( $items as $id => $alt ) {
			$_POST['rk_image_items'][ $id ] = [ 'alt' => $alt ];
		}

		$this->page()->maybeHandleSave();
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
	 * Test a concurrent edit is reported as changed, never as expired.
	 *
	 * This is the regression for the confirmed defect: every skip reason
	 * collapsed into an "expired preview" message, which told the user to
	 * re-preview when the real cause was a newer value written by someone
	 * else.
	 */
	public function test_concurrent_edit_is_reported_as_changed(): void {
		$this->addAttachment( 5, 'Someone else wrote this' );
		$this->seedPreview(
			[
				5 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);

		$this->submitApply( [ 5 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_notice=none_applied', $this->redirect );
		$this->assertStringContainsString( 'rk_reasons=changed%3A1', $this->redirect );
		$this->assertStringNotContainsString( 'apply_expired', $this->redirect );
		$this->assertSame( 'Someone else wrote this', $this->meta[5]['_wp_attachment_image_alt'] );
	}

	/**
	 * Test a deleted attachment is reported as deleted, never as expired.
	 */
	public function test_deleted_attachment_is_reported_as_deleted(): void {
		$this->seedPreview(
			[
				9 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);

		$this->submitApply( [ 9 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_notice=none_applied', $this->redirect );
		$this->assertStringContainsString( 'rk_reasons=deleted%3A1', $this->redirect );
	}

	/**
	 * Test an attachment that is no longer an image is reported as ineligible.
	 */
	public function test_non_image_attachment_is_reported_as_ineligible(): void {
		$this->addAttachment( 10, null, 'application/pdf' );
		$this->seedPreview(
			[
				10 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);

		$this->submitApply( [ 10 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_notice=none_applied', $this->redirect );
		$this->assertStringContainsString( 'rk_reasons=ineligible%3A1', $this->redirect );
	}

	/**
	 * Test a revoked capability is reported as denied, never as expired.
	 */
	public function test_revoked_capability_is_reported_as_denied(): void {
		$this->addAttachment( 11, null );
		$this->seedPreview(
			[
				11 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);

		Functions\when( 'current_user_can' )->alias(
			static function ( string $capability, mixed $id = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress capability signature.
				return 'manage_options' === $capability;
			}
		);

		$this->submitApply( [ 11 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_notice=none_applied', $this->redirect );
		$this->assertStringContainsString( 'rk_reasons=denied%3A1', $this->redirect );
		$this->assertArrayNotHasKey( '_wp_attachment_image_alt', $this->meta[11] );
	}

	/**
	 * Test a missing preview is reported as a missing preview, not as a generic failure.
	 */
	public function test_missing_preview_is_reported_precisely(): void {
		$this->submitApply( [ 12 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_notice=none_applied', $this->redirect );
		$this->assertStringContainsString( 'rk_reasons=preview_missing%3A1', $this->redirect );
	}

	/**
	 * Test an unreadable preview is reported as invalid.
	 */
	public function test_invalid_preview_is_reported_precisely(): void {
		$this->transients[ ImageBulkApplier::TRANSIENT_PREFIX . '1' ] = 'not a preview';

		$this->submitApply( [ 13 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_notice=none_applied', $this->redirect );
		$this->assertStringContainsString( 'rk_reasons=preview_invalid%3A1', $this->redirect );
	}

	/**
	 * Test a forged id outside the preview is reported, never applied.
	 */
	public function test_forged_id_is_reported_as_not_previewed(): void {
		$this->addAttachment( 14, null );
		$this->addAttachment( 15, null );
		$this->seedPreview(
			[
				14 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);

		$this->submitApply(
			[
				14 => 'edited by reviewer',
				15 => 'forged',
			]
		);

		$this->assertStringContainsString( 'rk_notice=partial', $this->redirect );
		$this->assertStringContainsString( 'rk_applied=1', $this->redirect );
		$this->assertStringContainsString( 'rk_reasons=not_previewed%3A1', $this->redirect );
		$this->assertSame( 'edited by reviewer', $this->meta[14]['_wp_attachment_image_alt'] );
		$this->assertArrayNotHasKey( '_wp_attachment_image_alt', $this->meta[15] );
	}

	/**
	 * Test a fully applied operation reports success with the edited value persisted.
	 */
	public function test_applied_operation_reports_success(): void {
		$this->addAttachment( 16, null );
		$this->seedPreview(
			[
				16 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);

		$this->submitApply( [ 16 => 'reviewer edited text' ] );

		$this->assertStringContainsString( 'rk_notice=applied', $this->redirect );
		$this->assertStringContainsString( 'rk_applied=1', $this->redirect );
		$this->assertSame( 'reviewer edited text', $this->meta[16]['_wp_attachment_image_alt'] );
	}

	/**
	 * Test a rejected write is an error, never a success message.
	 */
	public function test_write_failure_reports_an_error(): void {
		$this->addAttachment( 17, null );
		$this->seedPreview(
			[
				17 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);
		$this->persistWrites = false;

		$this->submitApply( [ 17 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_error=apply_failed', $this->redirect );
		$this->assertStringNotContainsString( 'rk_notice=applied', $this->redirect );
	}

	/**
	 * Test an already matching value is reported as unchanged, not as applied.
	 */
	public function test_already_matching_value_is_unchanged(): void {
		$this->addAttachment( 18, 'sunset' );
		$this->seedPreview(
			[
				18 => [
					'current'   => 'sunset',
					'suggested' => 'sunset',
				],
			]
		);

		$this->submitApply( [ 18 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_notice=none_applied', $this->redirect );
		$this->assertStringContainsString( 'rk_unchanged=1', $this->redirect );
		$this->assertStringNotContainsString( 'rk_notice=applied', $this->redirect );
	}

	/**
	 * Test a second submission after a completed apply writes nothing.
	 */
	public function test_repeated_submission_after_apply_writes_nothing(): void {
		$this->addAttachment( 19, null );
		$this->seedPreview(
			[
				19 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);

		$this->submitApply( [ 19 => 'sunset' ] );

		$this->assertSame( 'sunset', $this->meta[19]['_wp_attachment_image_alt'] );

		$this->meta[19]['_wp_attachment_image_alt'] = 'later author edit';

		$this->submitApply( [ 19 => 'sunset' ] );

		$this->assertStringContainsString( 'rk_notice=none_applied', $this->redirect );
		$this->assertSame( 'later author edit', $this->meta[19]['_wp_attachment_image_alt'] );
	}

	/**
	 * Test a crafted "off" checkbox value cannot enable automation.
	 */
	public function test_settings_save_normalizes_checkbox_values(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_image_settings_save' => '1',
			'rk_image_runtime_alt'           => 'off',
			'rk_image_alt_template'          => '%%image_filename%%',
			'rk_image_runtime_title'         => '0',
			'rk_image_title_template'        => '%%image_title%%',
		];

		$this->page()->maybeHandleSave();

		$stored = $this->stored[ ImageSeoSettings::OPTION ];

		$this->assertFalse( $stored['runtime_alt'] );
		$this->assertFalse( $stored['runtime_title'] );
	}

	/**
	 * Test the discard link deletes the stored preview.
	 */
	public function test_discard_deletes_the_stored_preview(): void {
		$this->addAttachment( 40, null );
		$this->seedPreview(
			[
				40 => [
					'current'   => '',
					'suggested' => 'sunset',
				],
			]
		);

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = [ 'rk_discard' => '1' ];

		$this->page()->maybeHandleSave();

		$this->assertArrayNotHasKey( ImageBulkApplier::TRANSIENT_PREFIX . '1', $this->transients );
		$this->assertStringContainsString( 'page=rankkernel-image-seo', $this->redirect );
		$this->assertStringNotContainsString( 'rk_step=preview', $this->redirect );
	}

	/**
	 * Test the successful preview path stores a reviewable preview.
	 */
	public function test_preview_success_stores_and_redirects_to_review(): void {
		$this->addAttachment( 41, null );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_image_preview' => '1',
			'image_ids'                => [ '41' ],
		];

		$this->page()->maybeHandleSave();

		$this->assertStringContainsString( 'rk_notice=preview', $this->redirect );
		$this->assertStringContainsString( 'rk_step=preview', $this->redirect );
		$this->assertArrayHasKey( ImageBulkApplier::TRANSIENT_PREFIX . '1', $this->transients );
	}

	/**
	 * Test an absurd page number cannot overflow the offset.
	 */
	public function test_render_clamps_an_absurd_page_number(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = [ 'rk_paged' => '999999999999999999999999' ];

		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'rk-image-seo', $html );
		$this->assertStringContainsString( 'Image library', $html );
	}

	/**
	 * Test the review card renders the seeded preview with its suggestion.
	 */
	public function test_render_shows_the_review_card_for_a_stored_preview(): void {
		$this->addAttachment( 50, null );
		$this->seedPreview(
			[
				50 => [
					'current'   => '',
					'suggested' => 'sunset harbor',
				],
			]
		);

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = [ 'rk_step' => 'preview' ];

		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Review suggestions', $html );
		$this->assertStringContainsString( 'value="sunset harbor"', $html );
		$this->assertStringContainsString( 'rk-image-alt-50', $html );
	}

	/**
	 * Test a partial result renders its warning and the real reason sentence.
	 */
	public function test_render_shows_the_partial_notice_with_reason(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = [
			'rk_notice'    => 'partial',
			'rk_applied'   => '1',
			'rk_unchanged' => '0',
			'rk_skipped'   => '1',
			'rk_failed'    => '0',
			'rk_reasons'   => 'changed:1',
		];

		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Bulk update partly applied', $html );
		$this->assertStringContainsString( '1 image changed in the media library after the preview.', $html );
		$this->assertStringNotContainsString( 'expired', $html );
	}
}
