<?php
/**
 * ImageBulkApplier tests, preview plus guarded apply.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\ImageSeo\ImageBulkApplier;
use RankKernel\Modules\ImageSeo\ImageInventory;
use RankKernel\Modules\ImageSeo\ImageSeoSettings;

/**
 * Image Bulk Applier Test.
 */
final class ImageBulkApplierTest extends TestCase {
	/**
	 * In memory posts table, keyed by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $posts = [];

	/**
	 * In memory postmeta table, keyed by post id then meta key.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $meta = [];

	/**
	 * In memory transient store.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = [];

	/**
	 * Current user id for capability checks.
	 *
	 * @var int
	 */
	private int $userId = 1;

	/**
	 * Editable attachment ids for the capability stub.
	 *
	 * @var int[]
	 */
	private array $editable = [];

	/**
	 * When true, update_post_meta reports success but persists nothing.
	 *
	 * @var bool
	 */
	private bool $rejectWrites = false;

	/**
	 * When true, set_transient reports failure.
	 *
	 * @var bool
	 */
	private bool $failTransient = false;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->posts      = [];
		$this->meta       = [];
		$this->transients = [];
		$this->userId     = 1;
		$this->editable   = [];

		Functions\when( 'get_post' )->alias(
			function ( int $id ): ?object {
				if ( ! isset( $this->posts[ $id ] ) ) {
					return null;
				}

				return (object) $this->posts[ $id ];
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

		Functions\when( 'get_posts' )->justReturn( [] );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( $v ) );

		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, mixed $value ): bool {
				if ( ! $this->rejectWrites ) {
					$this->meta[ $id ][ $key ] = $value;
				}

				return true;
			}
		);

		Functions\when( 'current_user_can' )->alias(
			function ( string $cap, mixed $id = null ): bool {
				return 'edit_post' === $cap && in_array( (int) $id, $this->editable, true );
			}
		);

		Functions\when( 'set_transient' )->alias(
			function ( string $key, mixed $value, int $ttl = 0 ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress set_transient signature.
				if ( $this->failTransient ) {
					return false;
				}

				$this->transients[ $key ] = $value;

				return true;
			}
		);

		Functions\when( 'get_transient' )->alias(
			function ( string $key ): mixed {
				return $this->transients[ $key ] ?? false;
			}
		);

		Functions\when( 'delete_transient' )->alias(
			function ( string $key ): bool {
				unset( $this->transients[ $key ] );

				return true;
			}
		);

		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'get_bloginfo' )->justReturn( 'Example' );
		Functions\when( 'get_option' )->alias( static fn ( string $key, mixed $fallback = false ): mixed => $fallback );
		Functions\when( 'update_option' )->justReturn( true );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Add an attachment to the fake library.
	 *
	 * @param int         $id    Attachment id.
	 * @param string|null $alt   Alt text, null for no meta row.
	 * @param string      $file  File base name.
	 * @param string      $title Title.
	 */
	private function addAttachment( int $id, ?string $alt, string $file = 'sunset-beach.jpg', string $title = '' ): void {
		$this->posts[ $id ] = [
			'ID'             => $id,
			'post_title'     => $title,
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image/jpeg',
			'post_parent'    => 0,
			'guid'           => 'https://example.com/uploads/' . $file,
		];

		$this->meta[ $id ]['_wp_attached_file'] = '2026/12/' . $file;

		if ( null !== $alt ) {
			$this->meta[ $id ]['_wp_attachment_image_alt'] = $alt;
		}

		$this->editable[] = $id;
	}

	/**
	 * Build the applier with default settings.
	 *
	 * @return ImageBulkApplier The result.
	 */
	private function applier(): ImageBulkApplier {
		return new ImageBulkApplier( new ImageInventory(), new ImageSeoSettings() );
	}

	/**
	 * Test preview suggests filename words and stores nothing permanent.
	 */
	public function test_preview_suggests_and_stores_preview_only(): void {
		$this->addAttachment( 5, null );

		$result = $this->applier()->preview( [ 5 ], $this->userId );

		$this->assertSame( ImageBulkApplier::TRANSIENT_PREFIX . '1', $result['key'] );
		$this->assertCount( 1, $result['items'] );
		$this->assertSame( 'sunset beach', $result['items'][0]['suggested'] );
		$this->assertSame( '', $this->meta[5]['_wp_attachment_image_alt'] ?? '' );
		$this->assertArrayHasKey( ImageBulkApplier::TRANSIENT_PREFIX . '1', $this->transients );
	}

	/**
	 * Test preview marks existing alt as unchanged, never for overwrite.
	 */
	public function test_preview_marks_existing_alt_unchanged(): void {
		$this->addAttachment( 6, 'Author description' );

		$result = $this->applier()->preview( [ 6 ], $this->userId );

		$this->assertSame( 'Author description', $result['items'][0]['suggested'] );
		$this->assertSame( 'existing', $result['items'][0]['source'] );
	}

	/**
	 * Test preview rejects oversized selections without storing anything.
	 */
	public function test_preview_rejects_oversized_selection(): void {
		$ids = range( 1, ImageBulkApplier::MAX_IDS + 1 );

		$result = $this->applier()->preview( $ids, $this->userId );

		$this->assertSame( '', $result['key'] );
		$this->assertSame( [], $this->transients );
		$this->assertNotSame( [], $result['errors'] );
	}

	/**
	 * Test preview marks attachments the user cannot edit as denied.
	 */
	public function test_preview_marks_denied_attachments(): void {
		$this->addAttachment( 7, null );
		$this->editable = [];

		$result = $this->applier()->preview( [ 7 ], $this->userId );

		$this->assertFalse( $result['items'][0]['editable'] );
		$this->assertSame( 'denied', $result['items'][0]['source'] );
	}

	/**
	 * Test apply writes previewed values and reports per item results.
	 */
	public function test_apply_writes_and_reports(): void {
		$this->addAttachment( 8, null );

		$applier = $this->applier();
		$preview = $applier->preview( [ 8 ], $this->userId );

		$this->assertNotSame( '', $preview['key'] );

		$result = $applier->apply(
			[
				[
					'id'  => 8,
					'alt' => 'Sunset over the lake',
				],
			],
			$this->userId
		);

		$this->assertSame( [ 8 ], $result['applied'] );
		$this->assertSame( 'Sunset over the lake', $this->meta[8]['_wp_attachment_image_alt'] );
		$this->assertArrayNotHasKey( ImageBulkApplier::TRANSIENT_PREFIX . '1', $this->transients );
	}

	/**
	 * Test apply skips items changed since the preview.
	 */
	public function test_apply_skips_changed_values(): void {
		$this->addAttachment( 9, null );

		$applier = $this->applier();
		$applier->preview( [ 9 ], $this->userId );

		$this->meta[9]['_wp_attachment_image_alt'] = 'Someone else wrote this';

		$result = $applier->apply(
			[
				[
					'id'  => 9,
					'alt' => 'Stale suggestion',
				],
			],
			$this->userId
		);

		$this->assertSame( [], $result['applied'] );
		$this->assertSame( 9, $result['skipped'][0]['id'] );
		$this->assertSame( 'changed', $result['skipped'][0]['reason'] );
		$this->assertSame( 'Someone else wrote this', $this->meta[9]['_wp_attachment_image_alt'] );
	}

	/**
	 * Test apply ignores ids that were never previewed.
	 */
	public function test_apply_ignores_unpreviewed_ids(): void {
		$this->addAttachment( 10, null );
		$this->addAttachment( 11, null );

		$applier = $this->applier();
		$applier->preview( [ 10 ], $this->userId );

		$result = $applier->apply(
			[
				[
					'id'  => 10,
					'alt' => 'Kept',
				],
				[
					'id'  => 11,
					'alt' => 'Forged',
				],
			],
			$this->userId
		);

		$this->assertSame( [ 10 ], $result['applied'] );
		$this->assertArrayNotHasKey( '_wp_attachment_image_alt', $this->meta[11] );
		$this->assertSame( 'not_previewed', $result['skipped'][0]['reason'] );
	}

	/**
	 * Test a preview stored for another user cannot be applied.
	 *
	 * The preview key is suffixed with the user id, so ownership is
	 * enforced by construction rather than by a forgeable field.
	 */
	public function test_apply_cannot_use_another_users_preview(): void {
		$this->addAttachment( 22, null );

		$preview = $this->applier()->preview( [ 22 ], 7 );

		$this->assertNotSame( '', $preview['key'] );

		$result = $this->applier()->apply(
			[
				[
					'id'  => 22,
					'alt' => 'Stolen preview',
				],
			],
			1
		);

		$this->assertSame( [], $result['applied'] );
		$this->assertSame( 'missing', $result['preview'] );
		$this->assertArrayNotHasKey( '_wp_attachment_image_alt', $this->meta[22] );
	}

	/**
	 * Test a rejected write is reported as failed, never as applied.
	 */
	public function test_rejected_write_is_reported_as_failed(): void {
		$this->addAttachment( 23, null );

		$applier = $this->applier();
		$applier->preview( [ 23 ], $this->userId );

		$this->rejectWrites = true;

		$result = $applier->apply(
			[
				[
					'id'  => 23,
					'alt' => 'Will not persist',
				],
			],
			$this->userId
		);

		$this->assertSame( [], $result['applied'] );
		$this->assertSame( [ 23 ], $result['failed'] );
		$this->assertArrayNotHasKey( '_wp_attachment_image_alt', $this->meta[23] );
	}

	/**
	 * Test an attachment that is no longer an image is reported as ineligible.
	 */
	public function test_removed_image_eligibility_is_reported(): void {
		$this->addAttachment( 24, null );

		$applier = $this->applier();
		$applier->preview( [ 24 ], $this->userId );

		$this->posts[24]['post_mime_type'] = 'application/pdf';

		$result = $applier->apply(
			[
				[
					'id'  => 24,
					'alt' => 'No longer an image',
				],
			],
			$this->userId
		);

		$this->assertSame( [], $result['applied'] );
		$this->assertSame( 'ineligible', $result['skipped'][0]['reason'] );
	}

	/**
	 * Test apply without a preview reports the preview state precisely.
	 */
	public function test_apply_without_preview_reports_missing_preview(): void {
		$result = $this->applier()->apply(
			[
				[
					'id'  => 12,
					'alt' => 'Anything',
				],
			],
			$this->userId
		);

		$this->assertSame( [], $result['applied'] );
		$this->assertSame( 'missing', $result['preview'] );
		$this->assertSame( 'preview_missing', $result['skipped'][0]['reason'] );
	}

	/**
	 * Test apply skips items the user lost permission for.
	 */
	public function test_apply_skips_revoked_capability(): void {
		$this->addAttachment( 13, null );

		$applier = $this->applier();
		$applier->preview( [ 13 ], $this->userId );

		$this->editable = [];

		$result = $applier->apply(
			[
				[
					'id'  => 13,
					'alt' => 'No permission',
				],
			],
			$this->userId
		);

		$this->assertSame( [], $result['applied'] );
		$this->assertSame( 'denied', $result['skipped'][0]['reason'] );
	}

	/**
	 * Test a camera serial filename and title propose nothing.
	 *
	 * The regression this guards is real: the suggestion fell back to
	 * the raw serial title when the filename check rejected it, so the
	 * meaningless name leaked into the preview as alt text.
	 */
	public function test_meaningless_filename_and_title_propose_manual_review(): void {
		$this->addAttachment( 20, null, 'IMG_20261207.jpg', 'IMG_20261207' );

		$result = $this->applier()->preview( [ 20 ], $this->userId );

		$this->assertSame( '', $result['items'][0]['suggested'] );
		$this->assertSame( 'manual', $result['items'][0]['source'] );
	}

	/**
	 * Test a readable title rescues a meaningless filename.
	 */
	public function test_readable_title_rescues_meaningless_filename(): void {
		$this->addAttachment( 21, null, 'DSC_0042.jpg', 'Harbor at dawn' );

		$result = $this->applier()->preview( [ 21 ], $this->userId );

		$this->assertSame( 'Harbor at dawn', $result['items'][0]['suggested'] );
		$this->assertSame( 'fallback_title', $result['items'][0]['source'] );
	}

	/**
	 * Test an explicit empty alt is never given a generated suggestion.
	 *
	 * The regression: preview() treated "" as missing, so applying a
	 * selection replaced the author's deliberate decorative marker.
	 */
	public function test_explicit_empty_alt_is_not_suggested(): void {
		$this->addAttachment( 30, '' );

		$applier = $this->applier();
		$preview = $applier->preview( [ 30 ], $this->userId );

		$this->assertSame( '', $preview['items'][0]['suggested'] );
		$this->assertSame( 'empty', $preview['items'][0]['source'] );

		$result = $applier->apply(
			[
				[
					'id'  => 30,
					'alt' => '',
				],
			],
			$this->userId
		);

		$this->assertSame( [], $result['applied'] );
		$this->assertSame( 'empty', $result['skipped'][0]['reason'] );
		$this->assertSame( '', $this->meta[30]['_wp_attachment_image_alt'] );
	}

	/**
	 * Test a reviewer can still replace an explicit empty value by hand.
	 */
	public function test_explicit_empty_alt_can_be_replaced_by_hand(): void {
		$this->addAttachment( 31, '' );

		$applier = $this->applier();
		$applier->preview( [ 31 ], $this->userId );

		$result = $applier->apply(
			[
				[
					'id'  => 31,
					'alt' => 'Typed by the reviewer',
				],
			],
			$this->userId
		);

		$this->assertSame( [ 31 ], $result['applied'] );
		$this->assertSame( 'Typed by the reviewer', $this->meta[31]['_wp_attachment_image_alt'] );
	}

	/**
	 * Test a preview that cannot be stored is reported, not announced as ready.
	 */
	public function test_failed_preview_storage_is_reported(): void {
		$this->addAttachment( 32, null );
		$this->failTransient = true;

		$preview = $this->applier()->preview( [ 32 ], $this->userId );

		$this->assertSame( '', $preview['key'] );
		$this->assertNotSame( [], $preview['errors'] );
	}

	/**
	 * Test a deleted id is reported as deleted, never as denied.
	 */
	public function test_deleted_id_is_reported_as_deleted(): void {
		$preview = $this->applier()->preview( [ 99 ], $this->userId );

		$this->assertSame( 'deleted', $preview['items'][0]['source'] );
		$this->assertFalse( $preview['items'][0]['editable'] );
	}

	/**
	 * Test a missing row that becomes explicitly empty is reported changed.
	 *
	 * The value alone is unchanged (both read as ''), so the recorded
	 * status is what protects the newly deliberate decorative marker.
	 */
	public function test_status_change_to_explicit_empty_is_reported_changed(): void {
		$this->addAttachment( 33, null );

		$applier = $this->applier();
		$applier->preview( [ 33 ], $this->userId );

		$this->meta[33]['_wp_attachment_image_alt'] = '';

		$result = $applier->apply(
			[
				[
					'id'  => 33,
					'alt' => 'Typed value',
				],
			],
			$this->userId
		);

		$this->assertSame( [], $result['applied'] );
		$this->assertSame( 'changed', $result['skipped'][0]['reason'] );
		$this->assertSame( '', $this->meta[33]['_wp_attachment_image_alt'] );
	}
}
