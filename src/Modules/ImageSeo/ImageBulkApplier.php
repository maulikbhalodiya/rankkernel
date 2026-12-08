<?php
/**
 * Image bulk preview and apply.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\ImageSeo;

defined( 'ABSPATH' ) || exit;

/**
 * Two-step bulk alt-text writer with stale-preview protection.
 *
 * Preview stores the reviewed payload in a per-user transient. Apply
 * re-reads every attachment and the acting user's capabilities, so a
 * changed value, a deleted file, a lost permission or a forged payload
 * turns into a reported skip instead of a silent overwrite.
 */
final class ImageBulkApplier {
	/**
	 * Transient key prefix, suffixed with the user id.
	 */
	public const TRANSIENT_PREFIX = 'rankkernel_image_bulk_';

	/**
	 * Preview lifetime in seconds.
	 */
	public const PREVIEW_TTL = 600;

	/**
	 * Maximum attachments per bulk operation.
	 */
	public const MAX_IDS = 50;

	/**
	 * Inventory reader.
	 *
	 * @var ImageInventory
	 */
	private ImageInventory $inventory;

	/**
	 * Settings store, used for the suggestion template.
	 *
	 * @var ImageSeoSettings
	 */
	private ImageSeoSettings $settings;

	/**
	 * Constructor.
	 *
	 * @param ImageInventory|null   $inventory Inventory reader.
	 * @param ImageSeoSettings|null $settings  Settings store.
	 */
	public function __construct( ?ImageInventory $inventory = null, ?ImageSeoSettings $settings = null ) {
		$this->inventory = $inventory ?? new ImageInventory();
		$this->settings  = $settings ?? new ImageSeoSettings();
	}

	/**
	 * Build a preview for the given attachment ids and store it.
	 *
	 * Nothing is written. Items with existing non-empty alt text are
	 * marked unchanged and are never proposed for overwrite.
	 *
	 * @param int[] $ids    Attachment ids to preview.
	 * @param int   $userId Acting user id, scopes the preview store.
	 * @return array{key: string, items: array<int, array{id: int, filename: string, current: string, suggested: string, source: string, editable: bool}>, errors: string[]} Preview payload.
	 */
	public function preview( array $ids, int $userId ): array {
		$items  = [];
		$errors = [];

		$clean = [];

		foreach ( $ids as $id ) {
			$id = (int) $id;

			if ( $id > 0 && ! in_array( $id, $clean, true ) ) {
				$clean[] = $id;
			}
		}

		if ( count( $clean ) > self::MAX_IDS ) {
			return [
				'key'    => '',
				'items'  => [],
				'errors' => [
					sprintf(
						/* translators: %d: maximum attachments per bulk operation. */
						__( 'Select at most %d images per bulk operation.', 'rankkernel' ),
						self::MAX_IDS
					),
				],
			];
		}

		$this->primeCaches( $clean );

		foreach ( $clean as $id ) {
			$row = $this->inventory->rowFor( $id );

			if ( null === $row ) {
				$items[] = $this->skippedItem( $id, '', $this->attachmentExists( $id ) ? 'ineligible' : 'deleted' );
				continue;
			}

			if ( ! $this->canEdit( $userId, $id ) ) {
				$items[] = $this->skippedItem( $id, $row['filename'], 'denied' );
				continue;
			}

			if ( '' !== $row['alt'] ) {
				$items[] = [
					'id'         => $id,
					'filename'   => $row['filename'],
					'current'    => $row['alt'],
					'alt_status' => $row['alt_status'],
					'suggested'  => $row['alt'],
					'source'     => 'existing',
					'editable'   => true,
				];
				continue;
			}

			// An explicitly empty value is the author saying "decorative".
			// It is never given a generated suggestion, so applying the
			// selection leaves it untouched unless the reviewer types a
			// replacement for that row by hand.
			if ( 'empty' === $row['alt_status'] ) {
				$items[] = [
					'id'         => $id,
					'filename'   => $row['filename'],
					'current'    => '',
					'alt_status' => $row['alt_status'],
					'suggested'  => '',
					'source'     => 'empty',
					'editable'   => true,
				];
				continue;
			}

			$suggestion = $this->suggestFor( $id, $row );

			$items[] = [
				'id'         => $id,
				'filename'   => $row['filename'],
				'current'    => '',
				'alt_status' => $row['alt_status'],
				'suggested'  => $suggestion['text'],
				'source'     => $suggestion['source'],
				'editable'   => true,
			];
		}

		$payload = [
			'created' => function_exists( 'time' ) ? time() : 0,
			'items'   => [],
		];

		foreach ( $items as $item ) {
			$payload['items'][ (int) $item['id'] ] = [
				'current'    => (string) $item['current'],
				'suggested'  => (string) $item['suggested'],
				'source'     => (string) $item['source'],
				'alt_status' => (string) ( $item['alt_status'] ?? '' ),
			];
		}

		$key = $this->previewKey( $userId );

		if ( '' !== $key && function_exists( 'set_transient' ) ) {
			$stored = set_transient( $key, $payload, self::PREVIEW_TTL );

			// A preview that could not be stored must not be announced as
			// ready: the later apply would find nothing and report a missing
			// preview, which would look like a user error.
			if ( false === $stored ) {
				return [
					'key'    => '',
					'items'  => $items,
					'errors' => [ __( 'The preview could not be stored. Please try again.', 'rankkernel' ) ],
				];
			}
		}

		return [
			'key'    => $key,
			'items'  => $items,
			'errors' => $errors,
		];
	}

	/**
	 * Apply a previously previewed bulk update.
	 *
	 * Every item is revalidated against stored state and capabilities
	 * immediately before its write. Posted values win over preview
	 * suggestions, but only within the previewed id set; anything else
	 * is ignored.
	 *
	 * The result separates every outcome so the screen can report the
	 * real reason rather than collapsing distinct causes into one
	 * message: applied, unchanged, failed, and skipped with a reason
	 * of changed, deleted, ineligible, denied, empty, preview_missing
	 * or preview_invalid. The preview state is reported separately
	 * because it explains why nothing could be attempted at all.
	 *
	 * @param array<int, array<string, mixed>> $posted Posted items with edited alt text.
	 * @param int                              $userId Acting user id, scopes the preview store.
	 * @return array{applied: int[], unchanged: int[], skipped: array<int, array{id: int, reason: string}>, failed: int[], preview: string} Result.
	 */
	public function apply( array $posted, int $userId ): array {
		$result = [
			'applied'   => [],
			'unchanged' => [],
			'skipped'   => [],
			'failed'    => [],
			'preview'   => 'missing',
		];

		$preview = $this->readPreview( $userId );

		if ( null === $preview ) {
			$state = $this->previewState( $userId );

			$result['preview'] = $state;

			foreach ( $posted as $item ) {
				$id = is_array( $item ) && isset( $item['id'] ) ? (int) $item['id'] : 0;

				if ( $id > 0 ) {
					$result['skipped'][] = [
						'id'     => $id,
						'reason' => 'invalid' === $state ? 'preview_invalid' : 'preview_missing',
					];
				}
			}

			return $result;
		}

		$result['preview'] = 'ok';

		$ids = [];

		foreach ( $posted as $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) ) {
				$ids[] = (int) $item['id'];
			}
		}

		$this->primeCaches( $ids );

		foreach ( $posted as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) ) {
				continue;
			}

			$id = (int) $item['id'];

			if ( $id <= 0 ) {
				continue;
			}

			if ( ! isset( $preview[ $id ] ) ) {
				// A forged or extended id is never written. It is reported
				// so a manipulated request cannot look like a clean no-op.
				$result['skipped'][] = [
					'id'     => $id,
					'reason' => 'not_previewed',
				];
				continue;
			}

			$rawProposed = isset( $item['alt'] ) && is_string( $item['alt'] ) ? $item['alt'] : '';

			// apply() is public: it sanitizes again rather than trusting the
			// controller to have done it.
			$proposed = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $rawProposed ) : $rawProposed;
			$proposed = trim( $proposed );

			$row = $this->inventory->rowFor( $id );

			if ( null === $row ) {
				$result['skipped'][] = [
					'id'     => $id,
					'reason' => $this->attachmentExists( $id ) ? 'ineligible' : 'deleted',
				];
				continue;
			}

			if ( ! $this->canEdit( $userId, $id ) ) {
				$result['skipped'][] = [
					'id'     => $id,
					'reason' => 'denied',
				];
				continue;
			}

			$current         = $row['alt'];
			$previewedStatus = $preview[ $id ]['alt_status'];

			// The value alone is not enough: a missing row and an explicit
			// empty row both read as ''. Comparing the recorded status too
			// stops a typed value from overwriting a decorative marker that
			// appeared after the preview.
			if ( $current !== $preview[ $id ]['current'] || ( '' !== $previewedStatus && $row['alt_status'] !== $previewedStatus ) ) {
				$result['skipped'][] = [
					'id'     => $id,
					'reason' => 'changed',
				];
				continue;
			}

			if ( '' === $proposed ) {
				$result['skipped'][] = [
					'id'     => $id,
					'reason' => 'empty',
				];
				continue;
			}

			// A whitespace-only difference is not a reviewable change, so it
			// is reported unchanged instead of rewritten.
			if ( '' !== $proposed && trim( $current ) === $proposed ) {
				$result['unchanged'][] = $id;
				continue;
			}

			if ( ! function_exists( 'update_post_meta' ) ) {
				$result['failed'][] = $id;
				continue;
			}

			update_post_meta( $id, '_wp_attachment_image_alt', $proposed );

			$readback = function_exists( 'get_post_meta' ) ? (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) : '';

			if ( $readback === $proposed ) {
				$result['applied'][] = $id;
			} else {
				$result['failed'][] = $id;
			}
		}

		if ( '' !== $this->previewKey( $userId ) && function_exists( 'delete_transient' ) ) {
			delete_transient( $this->previewKey( $userId ) );
		}

		return $result;
	}

	/**
	 * Suggest alt text for one inventory row.
	 *
	 * @param int                                    $id  Attachment id.
	 * @param array{filename: string, title: string} $row Inventory row fields.
	 * @return array{text: string, source: string} Suggestion and its source label.
	 */
	private function suggestFor( int $id, array $row ): array {
		$template = (string) $this->settings->get( 'alt_template', '%%image_filename%%' );

		if ( '' === trim( $template ) ) {
			$template = '%%image_filename%%';
		}

		$context = [
			'filename' => $row['filename'],
			'title'    => $row['title'],
		];

		$parentTitle = $this->parentTitle( $id );

		if ( '' !== $parentTitle ) {
			$context['post_title'] = $parentTitle;
		}

		if ( function_exists( 'get_bloginfo' ) ) {
			$context['sitename'] = (string) get_bloginfo( 'name' );
		}

		$text = ImageTokens::render( $template, $context );

		if ( '' !== $text ) {
			return [
				'text'   => $text,
				'source' => $this->suggestionSource( $template ),
			];
		}

		// Fall back through individual template-free sources before
		// giving up and asking for manual review. Each candidate is
		// checked for meaning: a camera serial or hash used as the
		// attachment title must not become alt text either.
		$title = ImageTokens::cleanText( (string) $context['title'] );

		if ( '' !== $title && ! ImageTokens::looksMeaningless( $title ) ) {
			return [
				'text'   => $title,
				'source' => 'fallback_title',
			];
		}

		$file = ImageTokens::cleanFilename( (string) $context['filename'] );

		if ( '' !== $file ) {
			return [
				'text'   => $file,
				'source' => 'fallback_filename',
			];
		}

		return [
			'text'   => '',
			'source' => 'manual',
		];
	}

	/**
	 * Describe which template produced a suggestion.
	 *
	 * @param string $template Active template.
	 * @return string Source label.
	 */
	private function suggestionSource( string $template ): string {
		if ( str_contains( $template, '%%image_filename%%' ) ) {
			return 'filename';
		}

		if ( str_contains( $template, '%%image_title%%' ) ) {
			return 'title';
		}

		return 'template';
	}


	/**
	 * Get the parent post title for context, empty when unavailable.
	 *
	 * @param int $attachmentId Attachment id.
	 * @return string Parent title or empty string.
	 */
	private function parentTitle( int $attachmentId ): string {
		if ( ! function_exists( 'get_post' ) ) {
			return '';
		}

		$post = get_post( $attachmentId );

		if ( ! is_object( $post ) ) {
			return '';
		}

		$parentId = (int) $post->post_parent;

		if ( $parentId <= 0 ) {
			return '';
		}

		$parent = get_post( $parentId );

		if ( ! is_object( $parent ) ) {
			return '';
		}

		// Only published parents may contribute wording: an attachment under
		// a draft must not turn that title into public alt text.
		if ( 'publish' !== (string) $parent->post_status ) {
			return '';
		}

		return ImageTokens::cleanText( (string) $parent->post_title );
	}

	/**
	 * Whether a user may edit one attachment.
	 *
	 * @param int $userId       User id, 0 denies.
	 * @param int $attachmentId Attachment id.
	 * @return bool The result.
	 */
	private function canEdit( int $userId, int $attachmentId ): bool {
		if ( $userId <= 0 || $attachmentId <= 0 || ! function_exists( 'current_user_can' ) ) {
			return false;
		}

		return (bool) current_user_can( 'edit_post', $attachmentId );
	}

	/**
	 * Build a skipped preview row.
	 *
	 * @param int    $id       Attachment id.
	 * @param string $filename File name when known.
	 * @param string $reason   Skip reason code.
	 * @return array{id: int, filename: string, current: string, suggested: string, source: string, editable: bool} The row.
	 */
	private function skippedItem( int $id, string $filename, string $reason ): array {
		return [
			'id'         => $id,
			'filename'   => $filename,
			'current'    => '',
			'alt_status' => 'missing',
			'suggested'  => '',
			'source'     => $reason,
			'editable'   => false,
		];
	}

	/**
	 * Prime the post and meta caches for a bounded id list.
	 *
	 * One query replaces the two reads per row that rowFor() and
	 * parentTitle() would otherwise issue.
	 *
	 * @param int[] $ids Attachment ids.
	 */
	private function primeCaches( array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) );

		if ( [] === $ids || ! function_exists( 'get_posts' ) ) {
			return;
		}

		get_posts(
			[
				'post_type'              => 'attachment',
				'post__in'               => $ids,
				'posts_per_page'         => count( $ids ),
				'orderby'                => 'post__in',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			]
		);
	}

	/**
	 * Whether a post id still exists for any post type.
	 *
	 * Distinguishes a deleted attachment from one that exists but is
	 * no longer an eligible image, so the report names the real cause.
	 *
	 * @param int $attachmentId Candidate id.
	 * @return bool The result.
	 */
	private function attachmentExists( int $attachmentId ): bool {
		if ( $attachmentId <= 0 || ! function_exists( 'get_post' ) ) {
			return false;
		}

		return is_object( get_post( $attachmentId ) );
	}

	/**
	 * Describe the stored preview without reading its items.
	 *
	 * A per-user transient key means another user's preview is simply
	 * absent here; ownership is enforced by construction rather than
	 * by a field that could be forged.
	 *
	 * @param int $userId User id.
	 * @return string One of ok, missing or invalid.
	 */
	private function previewState( int $userId ): string {
		$key = $this->previewKey( $userId );

		if ( '' === $key || ! function_exists( 'get_transient' ) ) {
			return 'missing';
		}

		$preview = get_transient( $key );

		if ( false === $preview || null === $preview ) {
			return 'missing';
		}

		if ( ! is_array( $preview ) || ! isset( $preview['items'] ) || ! is_array( $preview['items'] ) ) {
			return 'invalid';
		}

		return [] === $preview['items'] ? 'invalid' : 'ok';
	}

	/**
	 * Read and validate the stored preview for a user.
	 *
	 * @param int $userId User id.
	 * @return array<int, array{current: string, suggested: string, source: string, alt_status: string}>|null Preview items keyed by id, or null.
	 */
	private function readPreview( int $userId ): ?array {
		if ( '' === $this->previewKey( $userId ) || ! function_exists( 'get_transient' ) ) {
			return null;
		}

		$preview = get_transient( $this->previewKey( $userId ) );

		if ( ! is_array( $preview ) || ! isset( $preview['items'] ) || ! is_array( $preview['items'] ) ) {
			return null;
		}

		$items = [];

		foreach ( $preview['items'] as $id => $entry ) {
			$id = (int) $id;

			if ( $id <= 0 || ! is_array( $entry ) ) {
				continue;
			}

			$items[ $id ] = [
				'current'    => isset( $entry['current'] ) && is_string( $entry['current'] ) ? $entry['current'] : '',
				'suggested'  => isset( $entry['suggested'] ) && is_string( $entry['suggested'] ) ? $entry['suggested'] : '',
				'source'     => isset( $entry['source'] ) && is_string( $entry['source'] ) ? $entry['source'] : '',
				'alt_status' => isset( $entry['alt_status'] ) && is_string( $entry['alt_status'] ) ? $entry['alt_status'] : '',
			];
		}

		// An empty preview cannot authorize any write, so it is treated
		// as unreadable rather than as an empty allowed set.
		return [] === $items ? null : $items;
	}

	/**
	 * Transient key for a user, empty for anonymous.
	 *
	 * @param int $userId User id.
	 * @return string The key or empty string.
	 */
	private function previewKey( int $userId ): string {
		if ( $userId <= 0 ) {
			return '';
		}

		return self::TRANSIENT_PREFIX . $userId;
	}
}
