<?php
/**
 * Image inventory queries.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\ImageSeo;

defined( 'ABSPATH' ) || exit;

/**
 * Bounded attachment inventory for the Image SEO library screen.
 *
 * Counts come from one aggregate query over the image attachments, so the
 * header costs one scan of the attachment table per screen; rows come from
 * one paged get_posts call whose caches are primed, so per-row reads stay
 * off the database. The aggregate is bounded by the library size, not by
 * the page size, and is the only part of this class that scales with the
 * whole library.
 */
final class ImageInventory {
	/**
	 * Rows per inventory page.
	 */
	public const PER_PAGE = 50;

	/**
	 * WordPress database abstraction, injected for tests.
	 *
	 * @var object|null
	 */
	private ?object $db;

	/**
	 * Constructor.
	 *
	 * @param object|null $db Database abstraction, live $wpdb by default.
	 */
	public function __construct( ?object $db = null ) {
		if ( null === $db && isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
			$db = $GLOBALS['wpdb'];
		}

		$this->db = $db;
	}

	/**
	 * Count image attachments by alt-text status in one query.
	 *
	 * Counts ignore trash. Statuses: missing (no meta row), empty
	 * (meta row holding ''), present (anything else).
	 *
	 * @param string $search Optional title substring, applied so the
	 *                       header counts describe the same set as the rows.
	 * @return array{missing: int, empty: int, present: int} The result.
	 */
	public function countByStatus( string $search = '' ): array {
		$counts = [
			'missing' => 0,
			'empty'   => 0,
			'present' => 0,
		];

		if ( null === $this->db || ! method_exists( $this->db, 'get_results' ) || ! isset( $this->db->posts, $this->db->postmeta ) ) {
			return $counts;
		}

		// Direct query: one aggregate over the two tables. The inner query
		// classifies each attachment once, so a duplicated meta row from an
		// import cannot inflate the totals; any non-empty value wins. The
		// status set matches listSlice(), so the header and the rows agree.
		// The optional search term is the only variable, and it is bound
		// through prepare().
		$where = "p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%' AND p.post_status IN ( 'inherit', 'private' )";
		$args  = [];

		// WP_Query's 's' searches title, excerpt and content, so the header
		// must search the same three fields or the counts and rows diverge.
		if ( '' !== $search && method_exists( $this->db, 'prepare' ) && method_exists( $this->db, 'esc_like' ) ) {
			$like   = '%' . $this->db->esc_like( $search ) . '%';
			$where .= ' AND ( p.post_title LIKE %s OR p.post_excerpt LIKE %s OR p.post_content LIKE %s )';
			$args[] = $like;
			$args[] = $like;
			$args[] = $like;
		}

		$sql = 'SELECT per_post.st AS st, COUNT(*) AS c FROM ('
			. "SELECT CASE WHEN MAX(pm.meta_value) IS NULL THEN 'missing' WHEN MAX(TRIM(pm.meta_value)) = '' THEN 'empty' ELSE 'present' END AS st"
			. " FROM {$this->db->posts} AS p LEFT JOIN {$this->db->postmeta} AS pm ON ( pm.post_id = p.ID AND pm.meta_key = '_wp_attachment_image_alt' )"
			. " WHERE {$where} GROUP BY p.ID"
			. ') AS per_post GROUP BY per_post.st';

		if ( [] !== $args ) {
			/**
			 * Injected database object exposes prepare at runtime.
			 *
			 * @var callable $prepare
			 */
			$prepare = [ $this->db, 'prepare' ];

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders are added above and bound here.
			$sql = (string) $prepare( $sql, ...$args );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single aggregate for the inventory header; rows themselves use cached APIs.
		$rows = $this->db->get_results( $sql, ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return $counts;
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['st'], $row['c'] ) || ! is_string( $row['st'] ) ) {
				continue;
			}

			if ( array_key_exists( $row['st'], $counts ) ) {
				$counts[ $row['st'] ] = max( 0, (int) $row['c'] );
			}
		}

		return $counts;
	}

	/**
	 * List one bounded slice of image attachments, oldest first.
	 *
	 * @param int    $offset Zero-based offset.
	 * @param int    $limit  Page size, clamped to 1..100.
	 * @param string $status One of all, missing, empty, present.
	 * @param string $search Optional title/caption substring.
	 * @return array<int, array<string, mixed>> Rows with id, title, filename, width, height, alt_status and alt keys.
	 */
	public function listSlice( int $offset = 0, int $limit = self::PER_PAGE, string $status = 'all', string $search = '' ): array {
		$limit  = max( 1, min( 100, $limit ) );
		$offset = max( 0, $offset );

		if ( ! function_exists( 'get_posts' ) ) {
			return [];
		}

		$args = [
			'post_type'              => 'attachment',
			'post_mime_type'         => 'image',
			'post_status'            => [ 'inherit', 'private' ],
			'posts_per_page'         => $limit,
			'offset'                 => $offset,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			// Returning posts rather than bare ids makes WP_Query prime the
			// post and meta caches, so the per-row reads below cost no
			// further queries. Terms are irrelevant for attachments.
			'update_post_term_cache' => false,
		];

		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		if ( in_array( $status, [ 'missing', 'empty', 'present' ], true ) ) {
			$args['meta_query'] = [ $this->statusClause( $status ) ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- paged admin inventory query, bounded by page size.
		}

		$posts = get_posts( $args );

		if ( ! is_array( $posts ) ) {
			return [];
		}

		$ids = [];

		foreach ( $posts as $post ) {
			$ids[] = (int) $post->ID;
		}

		$rows = [];

		foreach ( $ids as $id ) {
			$row = $this->rowFor( (int) $id );

			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Build one inventory row with live alt status.
	 *
	 * @param int $attachmentId Attachment id.
	 * @return array{id: int, title: string, filename: string, width: int, height: int, alt_status: string, alt: string}|null Row or null when not an image.
	 */
	public function rowFor( int $attachmentId ): ?array {
		if ( $attachmentId <= 0 || ! function_exists( 'get_post' ) ) {
			return null;
		}

		$post = get_post( $attachmentId );

		if ( ! is_object( $post ) ) {
			return null;
		}

		$mime   = (string) $post->post_mime_type;
		$type   = (string) $post->post_type;
		$status = (string) $post->post_status;

		// A row must be a live attachment image. A post moved to trash, or a
		// forged id pointing at some other post type, is not writable here
		// even when it carries an image mime.
		if ( 'attachment' !== $type || ! in_array( $status, [ 'inherit', 'private' ], true ) ) {
			return null;
		}

		if ( '' === $mime || 0 !== strpos( $mime, 'image/' ) ) {
			return null;
		}

		$title = (string) $post->post_title;
		$file  = '';

		if ( function_exists( 'get_post_meta' ) ) {
			$file = (string) get_post_meta( $attachmentId, '_wp_attached_file', true );
		}

		if ( '' === $file ) {
			$file = (string) $post->guid;
		}

		$slash = strrpos( $file, '/' );

		$filename = false === $slash ? $file : substr( $file, $slash + 1 );

		$width  = 0;
		$height = 0;

		if ( function_exists( 'get_post_meta' ) ) {
			$meta = get_post_meta( $attachmentId, '_wp_attachment_metadata', true );

			if ( is_array( $meta ) ) {
				$width  = isset( $meta['width'] ) ? max( 0, (int) $meta['width'] ) : 0;
				$height = isset( $meta['height'] ) ? max( 0, (int) $meta['height'] ) : 0;
			}
		}

		$alt        = '';
		$alt_status = 'missing';

		if ( function_exists( 'metadata_exists' ) && function_exists( 'get_post_meta' ) && metadata_exists( 'post', $attachmentId, '_wp_attachment_image_alt' ) ) {
			// Read every row so a duplicated import row cannot make the list
			// disagree with the aggregate, where any non-empty value wins.
			$values = get_post_meta( $attachmentId, '_wp_attachment_image_alt', false );
			$values = is_array( $values ) ? $values : [ $values ];

			foreach ( $values as $value ) {
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$alt = $value;
					break;
				}
			}

			$alt_status = '' === $alt ? 'empty' : 'present';
		}

		return [
			'id'         => $attachmentId,
			'title'      => $title,
			'filename'   => $filename,
			'width'      => $width,
			'height'     => $height,
			'alt_status' => $alt_status,
			'alt'        => $alt,
		];
	}

	/**
	 * Meta query clause selecting one alt-text status.
	 *
	 * @param string $status One of missing, empty, present.
	 * @return array<string, mixed> The clause.
	 */
	private function statusClause( string $status ): array {
		if ( 'missing' === $status ) {
			return [
				'key'     => '_wp_attachment_image_alt',
				'compare' => 'NOT EXISTS',
			];
		}

		if ( 'empty' === $status ) {
			return [
				'key'     => '_wp_attachment_image_alt',
				'value'   => '',
				'compare' => '=',
			];
		}

		return [
			'key'     => '_wp_attachment_image_alt',
			'value'   => '',
			'compare' => '!=',
		];
	}
}
