<?php
/**
 * Image SEO admin page, library plus automation settings.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Admin;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\ImageSeo\ImageBulkApplier;
use RankKernel\Modules\ImageSeo\ImageInventory;
use RankKernel\Modules\ImageSeo\ImageSeoSettings;
use RankKernel\Modules\ImageSeo\ImageTokens;
use RankKernel\Modules\ModuleEnableMap;
use RankKernel\Plugin;

/**
 * Prepares the Image SEO view state and handles its saves.
 *
 * Owns capability checks, nonce verification, saving, validation,
 * redirects and view state preparation. The HTML lives in
 * src/Admin/Views/image-seo.php.
 *
 * One screen holds the automation settings and the media library
 * inventory with the preview, confirm, apply bulk flow. Saves run on
 * the load hook so the redirect after save stays header safe.
 */
final class ImageSeoPage {
	/**
	 * Menu slug for the screen.
	 */
	public const SLUG = 'rankkernel-image-seo';

	/**
	 * Hook suffix for the screen, used to gate asset loading.
	 */
	public const HOOK_SUFFIX = 'rankkernel_page_rankkernel-image-seo';

	/**
	 * Nonce action for the settings form.
	 */
	private const NONCE_SETTINGS = 'rankkernel_image_settings';

	/**
	 * Nonce action for the bulk preview form.
	 */
	private const NONCE_BULK = 'rankkernel_image_bulk';

	/**
	 * Nonce action for the bulk apply form.
	 */
	private const NONCE_APPLY = 'rankkernel_image_apply';

	/**
	 * Discard-preview nonce action.
	 */
	private const NONCE_DISCARD = 'rankkernel_image_discard';

	/**
	 * Rows per library page.
	 */
	private const PER_PAGE = ImageInventory::PER_PAGE;

	/**
	 * Skip reason codes the screen can report.
	 *
	 * Fixed allowlist: the notice may only ever name one of these.
	 *
	 * @var string[]
	 */
	private const REASONS = [
		'changed',
		'deleted',
		'ineligible',
		'denied',
		'empty',
		'not_previewed',
		'preview_missing',
		'preview_invalid',
	];

	/**
	 * Constructor.
	 *
	 * @param ImageSeoSettings|null $settings  Settings store, fresh one when null.
	 * @param ImageInventory|null   $inventory Inventory reader, fresh one when null.
	 * @param ImageBulkApplier|null $bulk      Bulk applier, fresh one when null.
	 * @param ModuleEnableMap|null  $enableMap Enable map, fresh one when null.
	 */
	public function __construct(
		private readonly ?ImageSeoSettings $settings = null,
		private readonly ?ImageInventory $inventory = null,
		private readonly ?ImageBulkApplier $bulk = null,
		private readonly ?ModuleEnableMap $enableMap = null
	) {
	}

	/**
	 * Handle a save on the load hook, before any output is sent.
	 *
	 * Runs on load rankkernel page rankkernel image seo, so
	 * wp safe redirect can still send headers.
	 */
	public function maybeHandleSave(): void {
		// Marker read only, verified in handleDiscard.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['rk_discard'] ) ) {
			$this->handleDiscard();

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- delegates to handlers which verify capability plus their own nonce.
		$requestMethod = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		if ( 'POST' !== $requestMethod ) {
			return;
		}

		// Marker reads only, each branch verifies its nonce in requireAccess.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['rankkernel_image_settings_save'] ) ) {
			$this->handleSettingsSave();

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['rankkernel_image_preview'] ) ) {
			$this->handlePreview();

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['rankkernel_image_apply'] ) ) {
			$this->handleApply();
		}
	}

	/**
	 * Enqueue screen assets, and only on this screen.
	 *
	 * @param string $hookSuffix Current admin page hook suffix.
	 */
	public function enqueueAssets( string $hookSuffix ): void {
		if ( self::HOOK_SUFFIX !== $hookSuffix ) {
			return;
		}

		if ( ! function_exists( 'plugins_url' ) ) {
			return;
		}

		$version = Plugin::version();

		if ( function_exists( 'wp_register_style' ) && function_exists( 'wp_enqueue_style' ) ) {
			$css = plugins_url( 'assets/css/image-seo-admin.css', (string) RANKKERNEL_FILE );
			wp_register_style( 'rankkernel-image-seo-admin', $css, [ AdminStyles::TOKEN_HANDLE, AdminStyles::UI_HANDLE ], $version );
			wp_enqueue_style( 'rankkernel-image-seo-admin' );
		}

		if ( ! function_exists( 'wp_register_script' ) ) {
			return;
		}

		$src = plugins_url( 'assets/js/image-seo-admin.js', (string) RANKKERNEL_FILE );
		wp_register_script( 'rankkernel-image-seo', $src, [ 'wp-i18n' ], $version, true );

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'rankkernel-image-seo', 'rankkernel' );
		}

		wp_enqueue_script( 'rankkernel-image-seo' );
	}

	/**
	 * Prepare the view state and load the Image SEO view.
	 */
	public function render(): void {
		$settings  = $this->settings ?? new ImageSeoSettings();
		$inventory = $this->inventory ?? new ImageInventory();

		// Read only display flags.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['rk_notice'] ) && is_string( $_GET['rk_notice'] ) ? sanitize_key( (string) wp_unslash( $_GET['rk_notice'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error = isset( $_GET['rk_error'] ) && is_string( $_GET['rk_error'] ) ? sanitize_key( (string) wp_unslash( $_GET['rk_error'] ) ) : '';

		$noticeSuccess = '';
		$noticeWarning = '';
		$noticeError   = '';
		$reasonLines   = [];

		switch ( $notice ) {
			case 'settings':
				$noticeSuccess = __( 'Image SEO settings saved.', 'rankkernel' );
				break;
			case 'preview':
				$noticeSuccess = __( 'Preview ready. Review each suggestion, edit where needed, then Apply.', 'rankkernel' );
				break;
			case 'applied':
				$noticeSuccess = $this->appliedMessage();
				break;
			case 'partial':
				$noticeWarning = $this->partialMessage();
				break;
			case 'none_applied':
				$unchangedCount = $this->queryCount( 'rk_unchanged' );
				$failedCount    = $this->queryCount( 'rk_failed' );
				$skippedCount   = $this->queryCount( 'rk_skipped' );

				$noticeWarning = ( 0 === $unchangedCount && 0 === $failedCount )
					? __( 'No changes were applied. Nothing was written.', 'rankkernel' )
					: sprintf(
						/* translators: 1: already correct count, 2: failed count, 3: skipped count. */
						__( 'No changes were written: %1$d already correct, %2$d failed, %3$d skipped.', 'rankkernel' ),
						$unchangedCount,
						$failedCount,
						$skippedCount
					);
				break;
		}

		if ( '' !== $notice ) {
			$reasonLines = $this->reasonLines();
		}

		$errorMessages = [
			'save_failed'    => __( 'The settings could not be saved. Check the highlighted fields and try again.', 'rankkernel' ),
			'preview_empty'  => __( 'Choose at least one image to preview.', 'rankkernel' ),
			'preview_failed' => __( 'The preview could not be stored. Please try again.', 'rankkernel' ),
			'preview_large'  => sprintf(
				/* translators: %d: maximum attachments per bulk operation. */
				__( 'Select at most %d images per bulk operation.', 'rankkernel' ),
				ImageBulkApplier::MAX_IDS
			),
			'apply_failed'   => __( 'No image could be updated because the media library rejected the write. Check the file permissions and try again.', 'rankkernel' ),
		];

		if ( '' !== $error && isset( $errorMessages[ $error ] ) ) {
			$noticeError = $errorMessages[ $error ];
		}

		$settingsErrors = 'save_failed' === $error ? $this->readSettingsErrors() : [];

		$all             = $settings->all();
		$runtimeAlt      = true === ImageSeoSettings::normalizeBool( $all['runtime_alt'] ?? null );
		$altTemplate     = (string) ( $all['alt_template'] ?? '' );
		$runtimeTitle    = true === ImageSeoSettings::normalizeBool( $all['runtime_title'] ?? null );
		$titleTemplate   = (string) ( $all['title_template'] ?? '' );
		$supportedTokens = ImageTokens::SUPPORTED;
		$moduleActive    = null === $this->enableMap ? true : $this->enableMap->isEnabled( 'image-seo' );

		$filters  = $this->listFilters();
		$counts   = $inventory->countByStatus( $filters['search'] );
		$rows     = $inventory->listSlice( ( $filters['page'] - 1 ) * self::PER_PAGE, self::PER_PAGE + 1, $filters['status'], $filters['search'] );
		$hasNext  = count( $rows ) > self::PER_PAGE;
		$listRows = array_slice( $rows, 0, self::PER_PAGE );

		$rowItems = [];

		foreach ( $listRows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$id = (int) ( $row['id'] ?? 0 );

			if ( $id <= 0 ) {
				continue;
			}

			$dimensions = '';

			if ( (int) ( $row['width'] ?? 0 ) > 0 && (int) ( $row['height'] ?? 0 ) > 0 ) {
				$dimensions = sprintf(
					/* translators: 1: image width in pixels, 2: image height in pixels. */
					__( '%1$d × %2$d', 'rankkernel' ),
					(int) $row['width'],
					(int) $row['height']
				);
			}

			$rowItems[] = [
				'id'         => $id,
				'title'      => (string) ( $row['title'] ?? '' ),
				'filename'   => (string) ( $row['filename'] ?? '' ),
				'dimensions' => $dimensions,
				'alt_status' => (string) ( $row['alt_status'] ?? 'missing' ),
				'alt'        => (string) ( $row['alt'] ?? '' ),
				'thumb'      => $this->thumbUrl( $id ),
				'editUrl'    => $this->attachmentEditUrl( $id ),
			];
		}

		$filterBase = [
			'rk_status' => $filters['status'],
			's'         => $filters['search'],
		];

		$statusLinks = [];

		foreach ( [ 'all', 'missing', 'empty', 'present' ] as $status ) {
			$count = 'all' === $status ? array_sum( $counts ) : (int) $counts[ $status ];

			$statusLinks[] = [
				'status'  => $status,
				'label'   => $this->statusLabel( $status ),
				'count'   => $count,
				'current' => $status === $filters['status'],
				'url'     => $this->pageUrl(
					[
						'rk_status' => 'all' === $status ? '' : $status,
						's'         => $filters['search'],
					]
				),
			];
		}

		$pagination = [
			'has'         => $filters['page'] > 1 || $hasNext,
			'label'       => sprintf(
				/* translators: %d: current page */
				__( 'Page %d', 'rankkernel' ),
				$filters['page']
			),
			'previousUrl' => $filters['page'] > 1 ? $this->pageUrl( array_merge( $filterBase, [ 'rk_paged' => $filters['page'] - 1 ] ) ) : '',
			'nextUrl'     => $hasNext ? $this->pageUrl( array_merge( $filterBase, [ 'rk_paged' => $filters['page'] + 1 ] ) ) : '',
		];

		// Read only display flag, sanitized below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag, validated below.
		$step         = isset( $_GET['rk_step'] ) && is_string( $_GET['rk_step'] ) ? sanitize_key( wp_unslash( $_GET['rk_step'] ) ) : '';
		$previewItems = 'preview' === $step ? $this->readPreviewItems() : [];
		$showPreview  = 'preview' === $step && [] !== $previewItems;

		$settingsNonce = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_SETTINGS, '_rk_image_settings_nonce', true, false ) : '';
		$bulkNonce     = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_BULK, '_rk_image_bulk_nonce', true, false ) : '';
		$applyNonce    = function_exists( 'wp_nonce_field' ) ? wp_nonce_field( self::NONCE_APPLY, '_rk_image_apply_nonce', true, false ) : '';
		$screenSlug    = self::SLUG;
		$screenUrl     = admin_url( 'admin.php?page=' . self::SLUG );
		$discardUrl    = function_exists( 'wp_nonce_url' )
			? wp_nonce_url( admin_url( 'admin.php?page=' . self::SLUG . '&rk_discard=1' ), self::NONCE_DISCARD )
			: admin_url( 'admin.php?page=' . self::SLUG );
		$searchFormUrl = admin_url( 'admin.php' );

		require __DIR__ . '/Views/image-seo.php';
	}

	/**
	 * Discard the stored preview for the current user.
	 *
	 * Discard is a real action rather than a link back to the screen: the
	 * per-user transient is deleted, so a later visit cannot resurrect a
	 * preview the reviewer chose to abandon.
	 */
	private function handleDiscard(): void {
		$this->requireAccess( self::NONCE_DISCARD, '_wpnonce' );

		$userId = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		if ( $userId > 0 && function_exists( 'delete_transient' ) ) {
			delete_transient( ImageBulkApplier::TRANSIENT_PREFIX . $userId );
		}

		$this->redirect( '' );
	}

	/**
	 * Handle the automation settings save, merging over stored values.
	 */
	private function handleSettingsSave(): void {
		$this->requireAccess( self::NONCE_SETTINGS, '_rk_image_settings_nonce' );

		$settings = $this->settings ?? new ImageSeoSettings();

		// Verified in requireAccess, then normalized through the same
		// allowlist the runtime uses. A crafted value such as "off" or "0"
		// therefore cannot enable automation.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$runtimeAlt = true === ImageSeoSettings::normalizeBool( isset( $_POST['rk_image_runtime_alt'] ) && is_string( $_POST['rk_image_runtime_alt'] ) ? sanitize_text_field( wp_unslash( $_POST['rk_image_runtime_alt'] ) ) : '0' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$runtimeTitle = true === ImageSeoSettings::normalizeBool( isset( $_POST['rk_image_runtime_title'] ) && is_string( $_POST['rk_image_runtime_title'] ) ? sanitize_text_field( wp_unslash( $_POST['rk_image_runtime_title'] ) ) : '0' );

		// Verified in requireAccess, sanitized below.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in requireAccess; sanitized below.
		$altTemplate = isset( $_POST['rk_image_alt_template'] ) && is_string( $_POST['rk_image_alt_template'] ) ? sanitize_text_field( wp_unslash( $_POST['rk_image_alt_template'] ) ) : '';

		// Verified in requireAccess, sanitized below.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in requireAccess; sanitized below.
		$titleTemplate = isset( $_POST['rk_image_title_template'] ) && is_string( $_POST['rk_image_title_template'] ) ? sanitize_text_field( wp_unslash( $_POST['rk_image_title_template'] ) ) : '';

		$input = [
			'runtime_alt'    => $runtimeAlt,
			'alt_template'   => $altTemplate,
			'runtime_title'  => $runtimeTitle,
			'title_template' => $titleTemplate,
		];

		$errors = $settings->validate( $input );

		if ( [] !== $errors ) {
			$this->storeSettingsErrors( $errors );
			$this->redirect( '&rk_error=save_failed' );

			return;
		}

		$ok = $settings->set( $input );

		if ( ! $ok ) {
			$this->storeSettingsErrors( [ __( 'Nothing to save.', 'rankkernel' ) ] );
			$this->redirect( '&rk_error=save_failed' );

			return;
		}

		$this->redirect( '&rk_notice=settings' );
	}

	/**
	 * Handle the bulk preview request, storing nothing permanent.
	 */
	private function handlePreview(): void {
		$this->requireAccess( self::NONCE_BULK, '_rk_image_bulk_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in requireAccess; each scalar is sanitized and positive-filtered in the loop.
		$rawIds = isset( $_POST['image_ids'] ) && is_array( $_POST['image_ids'] ) ? wp_unslash( $_POST['image_ids'] ) : [];
		$ids    = [];

		foreach ( $rawIds as $rawId ) {
			if ( ! is_scalar( $rawId ) ) {
				continue;
			}

			$id = (int) sanitize_text_field( (string) $rawId );

			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		if ( [] === $ids ) {
			$this->redirect( '&rk_error=preview_empty' );

			return;
		}

		if ( count( $ids ) > ImageBulkApplier::MAX_IDS ) {
			$this->redirect( '&rk_error=preview_large' );

			return;
		}

		$bulk   = $this->bulk ?? new ImageBulkApplier();
		$userId = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		$result = $bulk->preview( $ids, (int) $userId );

		if ( '' === $result['key'] ) {
			// A storage failure is not a write failure, so it gets its own
			// message instead of blaming the media library.
			$this->redirect( [] !== $result['errors'] ? '&rk_error=preview_failed' : '&rk_error=apply_failed' );

			return;
		}

		$this->redirect( '&rk_notice=preview&rk_step=preview' );
	}

	/**
	 * Handle the bulk apply request against the stored preview.
	 */
	private function handleApply(): void {
		$this->requireAccess( self::NONCE_APPLY, '_rk_image_apply_nonce' );

		// Nonce verified in requireAccess; keys are integer ids and each alt value is sanitized in the loop.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in requireAccess; sanitized item by item below.
		$raw    = isset( $_POST['rk_image_items'] ) && is_array( $_POST['rk_image_items'] ) ? wp_unslash( $_POST['rk_image_items'] ) : [];
		$posted = [];

		foreach ( $raw as $id => $entry ) {
			$id = (int) $id;

			if ( $id <= 0 || ! is_array( $entry ) ) {
				continue;
			}

			$alt = isset( $entry['alt'] ) && is_string( $entry['alt'] ) ? sanitize_text_field( $entry['alt'] ) : '';

			$posted[] = [
				'id'  => $id,
				'alt' => $alt,
			];
		}

		if ( [] === $posted ) {
			$this->redirect( '&rk_error=preview_empty' );

			return;
		}

		$bulk   = $this->bulk ?? new ImageBulkApplier();
		$userId = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		$result = $bulk->apply( $posted, (int) $userId );

		$applied   = count( $result['applied'] );
		$unchanged = count( $result['unchanged'] );
		$skipped   = count( $result['skipped'] );
		$failed    = count( $result['failed'] );
		$reasons   = $this->reasonCounts( $result['skipped'] );

		// A write that never persisted is an error, never a success: the
		// only case reported as an error is a pure persistence failure.
		if ( 0 === $applied && 0 === $unchanged && $failed > 0 ) {
			$this->redirect( '&rk_error=apply_failed' . $this->reasonsQuery( $reasons ) );

			return;
		}

		if ( 0 === $applied ) {
			// Nothing was written. Report exactly that with the real
			// reasons instead of claiming the preview expired.
			$this->redirect(
				'&rk_notice=none_applied'
				. '&rk_unchanged=' . $unchanged
				. '&rk_skipped=' . $skipped
				. '&rk_failed=' . $failed
				. $this->reasonsQuery( $reasons )
			);

			return;
		}

		if ( $failed > 0 || $skipped > 0 ) {
			$this->redirect(
				'&rk_notice=partial'
				. '&rk_applied=' . $applied
				. '&rk_unchanged=' . $unchanged
				. '&rk_skipped=' . $skipped
				. '&rk_failed=' . $failed
				. $this->reasonsQuery( $reasons )
			);

			return;
		}

		$this->redirect(
			'&rk_notice=applied'
			. '&rk_applied=' . $applied
			. '&rk_unchanged=' . $unchanged
			. '&rk_skipped=' . $skipped
			. '&rk_failed=' . $failed
			. $this->reasonsQuery( $reasons )
		);
	}

	/**
	 * Count skip reasons from an apply result.
	 *
	 * Only the known reason codes are counted, so a manipulated payload
	 * cannot inject arbitrary text into the notice.
	 *
	 * @param array<int, array<string, mixed>> $skipped Skipped items.
	 * @return array<string, int> Reason code to count.
	 */
	private function reasonCounts( array $skipped ): array {
		$known  = self::REASONS;
		$counts = [];

		foreach ( $skipped as $item ) {
			$reason = isset( $item['reason'] ) && is_string( $item['reason'] ) ? $item['reason'] : '';

			if ( ! in_array( $reason, $known, true ) ) {
				continue;
			}

			$counts[ $reason ] = ( $counts[ $reason ] ?? 0 ) + 1;
		}

		return $counts;
	}

	/**
	 * Build the reason query fragment for a redirect.
	 *
	 * @param array<string, int> $reasons Reason code to count.
	 * @return string Query fragment, empty when there are no reasons.
	 */
	private function reasonsQuery( array $reasons ): string {
		$parts = [];

		foreach ( self::REASONS as $reason ) {
			if ( isset( $reasons[ $reason ] ) && $reasons[ $reason ] > 0 ) {
				$parts[] = $reason . ':' . (int) $reasons[ $reason ];
			}
		}

		return [] === $parts ? '' : '&rk_reasons=' . rawurlencode( implode( ',', $parts ) );
	}

	/**
	 * Read skip reasons back from the query string.
	 *
	 * Unknown keys and non-positive counts are dropped, so the notice
	 * can only ever show a known, translatable reason.
	 *
	 * @return array<string, int> Reason code to count.
	 */
	private function readReasons(): array {
		// Read only display flag, validated against the reason allowlist below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag; validated below.
		$raw = isset( $_GET['rk_reasons'] ) && is_string( $_GET['rk_reasons'] ) ? sanitize_text_field( wp_unslash( $_GET['rk_reasons'] ) ) : '';

		if ( '' === $raw ) {
			return [];
		}

		$counts = [];

		foreach ( explode( ',', $raw ) as $part ) {
			$pair = explode( ':', $part, 2 );

			if ( 2 !== count( $pair ) ) {
				continue;
			}

			$reason = sanitize_key( $pair[0] );
			$count  = (int) $pair[1];

			if ( ! in_array( $reason, self::REASONS, true ) || $count <= 0 ) {
				continue;
			}

			$counts[ $reason ] = $count;
		}

		return $counts;
	}

	/**
	 * Full sentence for one skip reason and count.
	 *
	 * Each sentence is a single translatable string with its own plural
	 * forms, so translators can reorder the count and the reason instead
	 * of stitching two fragments together.
	 *
	 * @param string $reason Reason code.
	 * @param int    $count  Number of images.
	 * @return string Sentence.
	 */
	private function reasonSentence( string $reason, int $count ): string {
		switch ( $reason ) {
			case 'changed':
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image changed in the media library after the preview.', '%d images changed in the media library after the preview.', $count, 'rankkernel' ),
					$count
				);
			case 'deleted':
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image no longer exists.', '%d images no longer exist.', $count, 'rankkernel' ),
					$count
				);
			case 'ineligible':
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image is no longer an image attachment.', '%d images are no longer image attachments.', $count, 'rankkernel' ),
					$count
				);
			case 'denied':
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image is not editable by your account.', '%d images are not editable by your account.', $count, 'rankkernel' ),
					$count
				);
			case 'empty':
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image was left without a proposed value.', '%d images were left without a proposed value.', $count, 'rankkernel' ),
					$count
				);
			case 'not_previewed':
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image was not part of the reviewed selection.', '%d images were not part of the reviewed selection.', $count, 'rankkernel' ),
					$count
				);
			case 'preview_missing':
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image had an expired or missing preview.', '%d images had an expired or missing preview.', $count, 'rankkernel' ),
					$count
				);
			case 'preview_invalid':
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image had a preview that could not be read.', '%d images had a preview that could not be read.', $count, 'rankkernel' ),
					$count
				);
			default:
				return sprintf(
					/* translators: %d: number of images. */
					_n( '%d image was skipped.', '%d images were skipped.', $count, 'rankkernel' ),
					$count
				);
		}
	}

	/**
	 * Read the stored preview items for the current user.
	 *
	 * @return array<int, array{id: int, filename: string, current: string, alt_status: string, suggested: string, source: string, editable: bool}> Items.
	 */
	private function readPreviewItems(): array {
		$userId = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		if ( $userId <= 0 || ! function_exists( 'get_transient' ) ) {
			return [];
		}

		$preview = get_transient( ImageBulkApplier::TRANSIENT_PREFIX . $userId );

		if ( ! is_array( $preview ) || ! isset( $preview['items'] ) || ! is_array( $preview['items'] ) ) {
			return [];
		}

		$inventory = $this->inventory ?? new ImageInventory();
		$items     = [];
		$ids       = [];

		foreach ( array_keys( $preview['items'] ) as $candidate ) {
			$candidate = (int) $candidate;

			if ( $candidate > 0 ) {
				$ids[] = $candidate;
			}
		}

		// One bounded query primes the post and meta caches for every
		// previewed id, so rowFor() below does not cost two reads per row.
		if ( [] !== $ids && function_exists( 'get_posts' ) ) {
			get_posts(
				[
					'post_type'              => 'attachment',
					'post_status'            => [ 'inherit', 'private' ],
					'post__in'               => $ids,
					'posts_per_page'         => count( $ids ),
					'orderby'                => 'post__in',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				]
			);
		}

		foreach ( $preview['items'] as $id => $entry ) {
			$id = (int) $id;

			if ( $id <= 0 || ! is_array( $entry ) ) {
				continue;
			}

			$row = $inventory->rowFor( $id );

			$source = isset( $entry['source'] ) && is_string( $entry['source'] ) ? $entry['source'] : '';

			$items[] = [
				'id'         => $id,
				'filename'   => null !== $row ? (string) $row['filename'] : '',
				'current'    => isset( $entry['current'] ) && is_string( $entry['current'] ) ? $entry['current'] : '',
				'alt_status' => null !== $row ? (string) $row['alt_status'] : 'missing',
				'suggested'  => isset( $entry['suggested'] ) && is_string( $entry['suggested'] ) ? $entry['suggested'] : '',
				'source'     => $this->sourceLabel( $source ),
				'editable'   => $this->canEditAttachment( $id ),
			];
		}

		return $items;
	}

	/**
	 * Human label for a suggestion source code.
	 *
	 * @param string $source Source code from the bulk preview.
	 * @return string Label.
	 */
	private function sourceLabel( string $source ): string {
		switch ( $source ) {
			case 'filename':
				return __( 'File name', 'rankkernel' );
			case 'title':
				return __( 'Attachment title', 'rankkernel' );
			case 'template':
				return __( 'Template', 'rankkernel' );
			case 'fallback_title':
				return __( 'Attachment title fallback', 'rankkernel' );
			case 'fallback_filename':
				return __( 'File name fallback', 'rankkernel' );
			case 'existing':
				return __( 'Kept existing text', 'rankkernel' );
			case 'empty':
				return __( 'Kept empty by default', 'rankkernel' );
			case 'denied':
				return __( 'Not editable by your account', 'rankkernel' );
			case 'deleted':
				return __( 'No longer exists', 'rankkernel' );
			case 'ineligible':
				return __( 'Not an image attachment', 'rankkernel' );
			case 'manual':
				return __( 'Needs manual review', 'rankkernel' );
			default:
				return __( 'Suggestion', 'rankkernel' );
		}
	}

	/**
	 * Whether the current user may edit one attachment.
	 *
	 * @param int $attachmentId Attachment id.
	 * @return bool The result.
	 */
	private function canEditAttachment( int $attachmentId ): bool {
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}

		return (bool) current_user_can( 'edit_post', $attachmentId );
	}

	/**
	 * Thumbnail URL for a row, empty when unavailable.
	 *
	 * @param int $attachmentId Attachment id.
	 * @return string URL or empty string.
	 */
	private function thumbUrl( int $attachmentId ): string {
		if ( ! function_exists( 'wp_get_attachment_image_src' ) ) {
			return '';
		}

		$src = wp_get_attachment_image_src( $attachmentId, 'thumbnail', true );

		if ( ! is_array( $src ) || ! is_string( $src[0] ) ) {
			return '';
		}

		return $src[0];
	}

	/**
	 * Media library edit URL for one attachment.
	 *
	 * @param int $attachmentId Attachment id.
	 * @return string URL or empty string.
	 */
	private function attachmentEditUrl( int $attachmentId ): string {
		if ( ! function_exists( 'get_edit_post_link' ) ) {
			return '';
		}

		$url = get_edit_post_link( $attachmentId, 'raw' );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Human label for an inventory status.
	 *
	 * @param string $status Status slug.
	 * @return string Label.
	 */
	private function statusLabel( string $status ): string {
		switch ( $status ) {
			case 'missing':
				return __( 'Missing alt', 'rankkernel' );
			case 'empty':
				return __( 'Empty alt', 'rankkernel' );
			case 'present':
				return __( 'Has alt', 'rankkernel' );
			default:
				return __( 'All', 'rankkernel' );
		}
	}

	/**
	 * Build the partial-apply message from the query flags.
	 *
	 * @return string Message text.
	 */
	private function partialMessage(): string {
		return sprintf(
			/* translators: 1: applied count, 2: unchanged count, 3: skipped count, 4: failed count. */
			__( 'Bulk update partly applied: %1$d updated, %2$d already correct, %3$d skipped, %4$d failed.', 'rankkernel' ),
			$this->queryCount( 'rk_applied' ),
			$this->queryCount( 'rk_unchanged' ),
			$this->queryCount( 'rk_skipped' ),
			$this->queryCount( 'rk_failed' )
		);
	}

	/**
	 * Build the per-reason lines for the current notice.
	 *
	 * @return string[] Reason sentences.
	 */
	private function reasonLines(): array {
		$lines = [];

		foreach ( $this->readReasons() as $reason => $count ) {
			$lines[] = $this->reasonSentence( $reason, $count );
		}

		return $lines;
	}

	/**
	 * Read one non-negative count from the query string.
	 *
	 * @param string $key Query argument name.
	 * @return int Count.
	 */
	private function queryCount( string $key ): int {
		// Read only display flag, cast below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag; cast below.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? max( 0, (int) sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) : 0;
	}

	/**
	 * Build the bulk applied message from the query flags.
	 *
	 * @return string Message text.
	 */
	private function appliedMessage(): string {
		$applied   = $this->queryCount( 'rk_applied' );
		$unchanged = $this->queryCount( 'rk_unchanged' );
		$skipped   = $this->queryCount( 'rk_skipped' );
		$failed    = $this->queryCount( 'rk_failed' );

		return sprintf(
			/* translators: 1: applied count, 2: unchanged count, 3: skipped count, 4: failed count. */
			__( 'Bulk update finished: %1$d updated, %2$d unchanged, %3$d skipped, %4$d failed.', 'rankkernel' ),
			$applied,
			$unchanged,
			$skipped,
			$failed
		);
	}

	/**
	 * Current list filters from the query string, sanitized and validated.
	 *
	 * @return array{search: string, status: string, page: int}
	 */
	private function listFilters(): array {
		// Read only display flags, every value sanitized below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['s'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag; validated below.
		$status = isset( $_GET['rk_status'] ) && is_string( $_GET['rk_status'] ) ? sanitize_key( wp_unslash( $_GET['rk_status'] ) ) : 'all';

		if ( ! in_array( $status, [ 'all', 'missing', 'empty', 'present' ], true ) ) {
			$status = 'all';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag; cast below.
		$page = isset( $_GET['rk_paged'] ) && is_string( $_GET['rk_paged'] ) ? min( 100000, max( 1, (int) sanitize_text_field( wp_unslash( $_GET['rk_paged'] ) ) ) ) : 1;

		return [
			'search' => $search,
			'status' => $status,
			'page'   => $page,
		];
	}

	/**
	 * Verify capability plus nonce, stopping with 403 otherwise.
	 *
	 * @param string $nonceAction  Nonce action expected for this save.
	 * @param string $nonceField   Nonce field name.
	 */
	private function requireAccess( string $nonceAction, string $nonceField ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'Sorry, you are not allowed to manage image SEO.', 'rankkernel' ),
				'',
				[ 'response' => 403 ]
			);
		}

		check_admin_referer( $nonceAction, $nonceField );
	}

	/**
	 * Redirect back to the screen with notice flags, header safe on the load hook.
	 *
	 * @param string $query Query flags starting with an ampersand.
	 */
	private function redirect( string $query ): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . $query ) );

		if ( ! defined( 'RANKKERNEL_TESTING' ) ) {
			exit;
		}
	}

	/**
	 * Read settings validation errors carried across the redirect.
	 *
	 * @return string[] Errors.
	 */
	private function readSettingsErrors(): array {
		if ( ! function_exists( 'get_transient' ) || ! function_exists( 'get_current_user_id' ) ) {
			return [];
		}

		$userId = (int) get_current_user_id();

		if ( $userId <= 0 ) {
			return [];
		}

		$errors = get_transient( 'rankkernel_image_settings_errors_' . $userId );

		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'rankkernel_image_settings_errors_' . $userId );
		}

		return is_array( $errors ) ? array_values( array_filter( $errors, 'is_string' ) ) : [];
	}

	/**
	 * Carry settings validation errors across the redirect.
	 *
	 * @param string[] $errors Errors.
	 */
	private function storeSettingsErrors( array $errors ): void {
		if ( ! function_exists( 'set_transient' ) || ! function_exists( 'get_current_user_id' ) ) {
			return;
		}

		$userId = (int) get_current_user_id();

		if ( $userId <= 0 ) {
			return;
		}

		set_transient( 'rankkernel_image_settings_errors_' . $userId, array_values( $errors ), 60 );
	}

	/**
	 * Build a screen URL with the given parameters.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return string Screen URL.
	 */
	private function pageUrl( array $params ): string {
		$url = admin_url( 'admin.php?page=' . self::SLUG );

		if ( [] === $params ) {
			return $url;
		}

		$clean = [];

		foreach ( $params as $key => $value ) {
			if ( '' !== $value && null !== $value ) {
				$clean[ $key ] = $value;
			}
		}

		$result = add_query_arg( $clean, $url );

		return $result;
	}
}
