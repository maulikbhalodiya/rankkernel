<?php
/**
 * ImageInventory tests over an in memory wpdb double.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\ImageSeo\ImageInventory;

/**
 * Image Inventory Test.
 */
final class ImageInventoryTest extends TestCase {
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
	 * In memory wpdb double for the aggregate counts.
	 *
	 * @var ImageInventoryFakeDb
	 */
	private ImageInventoryFakeDb $db;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}

		$this->db = new ImageInventoryFakeDb();

		// Test installs the in memory wpdb double here and restores it in tearDown.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wpdb'] = $this->db;

		$this->posts = [];
		$this->meta  = [];

		Functions\when( 'get_posts' )->alias(
			function ( array $args ): array {
				$ids = array_keys( $this->posts );
				sort( $ids );

				$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );
				$limit  = max( 1, min( 100, (int) ( $args['posts_per_page'] ?? 50 ) ) );

				if ( isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
					$clause   = $args['meta_query'][0] ?? [];
					$compare  = is_array( $clause ) ? (string) ( $clause['compare'] ?? '' ) : '';
					$filtered = [];

					foreach ( $ids as $id ) {
						$has   = array_key_exists( '_wp_attachment_image_alt', $this->meta[ $id ] ?? [] );
						$value = $has ? (string) $this->meta[ $id ]['_wp_attachment_image_alt'] : '';

						if ( 'NOT EXISTS' === $compare && ! $has ) {
							$filtered[] = $id;
						} elseif ( '=' === $compare && $has && '' === $value ) {
							$filtered[] = $id;
						} elseif ( '!=' === $compare && $has && '' !== $value ) {
							$filtered[] = $id;
						}
					}

					$ids = $filtered;
				}

				$page = array_slice( $ids, $offset, $limit );
				$out  = [];

				foreach ( $page as $id ) {
					$post     = new \WP_Post();
					$post->ID = (int) $id;
					$out[]    = $post;
				}

				return $out;
			}
		);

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
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		$_POST = [];
		$_GET  = [];
		unset( $GLOBALS['wpdb'] );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Add an attachment to the fake library.
	 *
	 * @param int         $id    Attachment id.
	 * @param string|null $alt   Alt text, null for no meta row.
	 * @param string      $mime  Mime type.
	 * @param string      $title Title.
	 */
	private function addAttachment( int $id, ?string $alt, string $mime = 'image/jpeg', string $title = '' ): void {
		$this->posts[ $id ] = [
			'ID'             => $id,
			'post_title'     => $title,
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => $mime,
			'post_parent'    => 0,
			'guid'           => 'https://example.com/uploads/photo-' . $id . '.jpg',
		];

		$this->meta[ $id ]['_wp_attached_file'] = '2026/12/photo-' . $id . '.jpg';

		if ( null !== $alt ) {
			$this->meta[ $id ]['_wp_attachment_image_alt'] = $alt;
		}

		$this->db->attachments[ $id ] = [
			'mime'   => $mime,
			'status' => null === $alt ? 'missing' : ( '' === $alt ? 'empty' : 'present' ),
		];
	}

	/**
	 * Test counts split attachments by alt status in one query.
	 */
	public function test_count_by_status_splits_missing_empty_present(): void {
		$this->addAttachment( 1, null );
		$this->addAttachment( 2, '' );
		$this->addAttachment( 3, 'A lake' );

		$inventory = new ImageInventory();

		$this->assertSame(
			[
				'missing' => 1,
				'empty'   => 1,
				'present' => 1,
			],
			$inventory->countByStatus()
		);
	}

	/**
	 * Test counts ignore non image attachments.
	 */
	public function test_count_ignores_non_images(): void {
		$this->addAttachment( 1, null );
		$this->addAttachment( 2, null, 'application/pdf' );

		$inventory = new ImageInventory();

		$this->assertSame( 1, $inventory->countByStatus()['missing'] );
	}

	/**
	 * Test list slice filters by status and clamps the page size.
	 */
	public function test_list_slice_filters_and_clamps(): void {
		$this->addAttachment( 1, null );
		$this->addAttachment( 2, '' );
		$this->addAttachment( 3, 'Done' );

		$inventory = new ImageInventory();

		$missing = $inventory->listSlice( 0, 500, 'missing' );

		$this->assertCount( 1, $missing );
		$this->assertSame( 1, $missing[0]['id'] );
		$this->assertSame( 'missing', $missing[0]['alt_status'] );

		$empty = $inventory->listSlice( 0, 50, 'empty' );

		$this->assertCount( 1, $empty );
		$this->assertSame( '', $empty[0]['alt'] );

		$all = $inventory->listSlice( 0, 50, 'all' );

		$this->assertCount( 3, $all );
	}

	/**
	 * Test row for returns null for missing or non image posts.
	 */
	public function test_row_for_rejects_missing_and_non_images(): void {
		$this->addAttachment( 2, null, 'application/pdf' );

		$inventory = new ImageInventory();

		$this->assertNull( $inventory->rowFor( 0 ) );
		$this->assertNull( $inventory->rowFor( 999 ) );
		$this->assertNull( $inventory->rowFor( 2 ) );
	}

	/**
	 * Test row for reports stored alt text and file details.
	 */
	public function test_row_for_reports_alt_and_file(): void {
		$this->addAttachment( 7, 'Evening light', 'image/jpeg', 'Sunset' );

		$inventory = new ImageInventory();
		$row       = $inventory->rowFor( 7 );

		$this->assertIsArray( $row );
		$this->assertSame( 7, $row['id'] );
		$this->assertSame( 'present', $row['alt_status'] );
		$this->assertSame( 'Evening light', $row['alt'] );
		$this->assertSame( 'photo-7.jpg', $row['filename'] );
	}

	/**
	 * Test a trashed attachment is not treated as writable.
	 */
	public function test_row_for_rejects_trashed_attachment(): void {
		$this->addAttachment( 20, null );
		$this->posts[20]['post_status'] = 'trash';

		$this->assertNull( ( new ImageInventory() )->rowFor( 20 ) );
	}

	/**
	 * Test a non-attachment post with an image mime is rejected.
	 */
	public function test_row_for_rejects_non_attachment_post(): void {
		$this->addAttachment( 21, null );
		$this->posts[21]['post_type'] = 'post';

		$this->assertNull( ( new ImageInventory() )->rowFor( 21 ) );
	}

	/**
	 * Test duplicate alt rows resolve the way the aggregate counts them.
	 *
	 * One empty row and one filled row must read as present, so the list
	 * cannot disagree with the header.
	 */
	public function test_row_for_duplicate_alt_rows_any_non_empty_wins(): void {
		$this->addAttachment( 22, null );

		Functions\when( 'metadata_exists' )->alias(
			static function ( string $type, int $id, string $key ): bool {
				return 22 === $id && '_wp_attachment_image_alt' === $key;
			}
		);

		Functions\when( 'get_post_meta' )->alias(
			function ( int $id, string $key, bool $single = false ): mixed {
				if ( 22 === $id && '_wp_attachment_image_alt' === $key ) {
					return $single ? 'Filled value' : [ '', 'Filled value' ];
				}

				$value = $this->meta[ $id ][ $key ] ?? '';

				return $single ? $value : [ $value ];
			}
		);

		$row = ( new ImageInventory() )->rowFor( 22 );

		$this->assertIsArray( $row );
		$this->assertSame( 'present', $row['alt_status'] );
		$this->assertSame( 'Filled value', $row['alt'] );
	}
}
