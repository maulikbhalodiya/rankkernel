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

		foreach ( $clean as $id ) {
			if ( ! $this->canEdit( $userId, $id ) ) {
				$items[] = $this->skippedItem( $id, '', 'denied' );
				continue;
			}

			$row = $this->inventory->rowFor( $id );

			if ( null === $row ) {
				$items[] = $this->skippedItem( $id, '', 'deleted' );
				continue;
			}

			if ( '' !== $row['alt'] ) {
				$items[] = [
					'id'        => $id,
					'filename'  => $row['filename'],
					'current'   => $row['alt'],
					'suggested' => $row['alt'],
					'source'    => 'existing',
					'editable'  => true,
				];
				continue;
			}

			$suggestion = $this->suggestFor( $id, $row );

			$items[] = [
				'id'        => $id,
				'filename'  => $row['filename'],
				'current'   => '',
				'suggested' => $suggestion['text'],
				'source'    => $suggestion['source'],
				'editable'  => true,
			];
		}

		$payload = [
			'created' => function_exists( 'time' ) ? time() : 0,
			'items'   => [],
		];

		foreach ( $items as $item ) {
			$payload['items'][ (int) $item['id'] ] = [
				'current'   => (string) $item['current'],
				'suggested' => (string) $item['suggested'],
				'source'    => (string) $item['source'],
			];
		}

		$key = '';

		if ( $userId > 0 && function_exists( 'set_transient' ) ) {
			$key = self::TRANSIENT_PREFIX . $userId;
			set_transient( $key, $payload, self::PREVIEW_TTL );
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
	 * @param array<int, array<string, mixed>> $posted Posted items with edited alt text.
	 * @param int                              $userId Acting user id, scopes the preview store.
	 * @return array{applied: int[], unchanged: int[], skipped: array<int, array{id: int, reason: string}>, failed: int[]} Result.
	 */
	public function apply( array $posted, int $userId ): array {
		$result = [
			'applied'   => [],
			'unchanged' => [],
			'skipped'   => [],
			'failed'    => [],
		];

		$preview = $this->readPreview( $userId );

		if ( null === $preview ) {
			foreach ( $posted as $item ) {
				$id = isset( $item['id'] ) ? (int) $item['id'] : 0;

				if ( $id > 0 ) {
					$result['skipped'][] = [
						'id'     => $id,
						'reason' => 'expired',
					];
				}
			}

			return $result;
		}

		foreach ( $posted as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) ) {
				continue;
			}

			$id = (int) $item['id'];

			if ( $id <= 0 || ! isset( $preview[ $id ] ) ) {
				continue;
			}

			$proposed = isset( $item['alt'] ) && is_string( $item['alt'] ) ? trim( $item['alt'] ) : '';

			if ( ! $this->canEdit( $userId, $id ) ) {
				$result['skipped'][] = [
					'id'     => $id,
					'reason' => 'denied',
				];
				continue;
			}

			$row = $this->inventory->rowFor( $id );

			if ( null === $row ) {
				$result['skipped'][] = [
					'id'     => $id,
					'reason' => 'deleted',
				];
				continue;
			}

			$current = $row['alt'];

			if ( $current !== $preview[ $id ]['current'] ) {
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

			if ( $proposed === $current && '' !== $current ) {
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
			'filename' => $this->basenameNoExt( $row['filename'] ),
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
				'source' => 'fallback',
			];
		}

		$file = ImageTokens::cleanFilename( (string) $context['filename'] );

		if ( '' !== $file ) {
			return [
				'text'   => $file,
				'source' => 'fallback',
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
	 * Strip the extension from a file path or URL basename.
	 *
	 * @param string $filename File name or path.
	 * @return string Basename without extension.
	 */
	private function basenameNoExt( string $filename ): string {
		$slash = max( (int) strrpos( $filename, '/' ), (int) strrpos( $filename, '\\' ) );
		$base  = $slash > 0 ? substr( $filename, $slash + 1 ) : $filename;
		$dot   = strrpos( $base, '.' );

		if ( false !== $dot && $dot > 0 ) {
			$base = substr( $base, 0, $dot );
		}

		return $base;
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
			'id'        => $id,
			'filename'  => $filename,
			'current'   => '',
			'suggested' => '',
			'source'    => $reason,
			'editable'  => false,
		];
	}

	/**
	 * Read and validate the stored preview for a user.
	 *
	 * @param int $userId User id.
	 * @return array<int, array{current: string, suggested: string}>|null Preview items keyed by id, or null.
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
				'current'   => isset( $entry['current'] ) && is_string( $entry['current'] ) ? $entry['current'] : '',
				'suggested' => isset( $entry['suggested'] ) && is_string( $entry['suggested'] ) ? $entry['suggested'] : '',
				'source'    => isset( $entry['source'] ) && is_string( $entry['source'] ) ? $entry['source'] : '',
			];
		}

		return $items;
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
