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
	 * Rows per library page.
	 */
	private const PER_PAGE = 50;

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

		$css = plugins_url( 'assets/css/image-seo-admin.css', (string) RANKKERNEL_FILE );
		wp_register_style( 'rankkernel-image-seo-admin', $css, [ AdminStyles::TOKEN_HANDLE, AdminStyles::UI_HANDLE ], $version );
		wp_enqueue_style( 'rankkernel-image-seo-admin' );

		if ( ! function_exists( 'wp_register_script' ) ) {
			return;
		}

		$src = plugins_url( 'assets/js/image-seo-admin.js', (string) RANKKERNEL_FILE );
		wp_register_script( 'rankkernel-image-seo', $src, [ 'wp-i18n', 'wp-a11y' ], $version, true );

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
		$noticeError   = '';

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
		}

		$errorMessages = [
			'save_failed'   => __( 'The settings could not be saved. Check the highlighted fields and try again.', 'rankkernel' ),
			'preview_empty' => __( 'Choose at least one image to preview.', 'rankkernel' ),
			'preview_large' => __( 'Select at most 50 images per bulk operation.', 'rankkernel' ),
			'apply_expired' => __( 'The preview expired. Preview the selection again, then Apply.', 'rankkernel' ),
			'apply_failed'  => __( 'The bulk update could not be completed. Please try again.', 'rankkernel' ),
		];

		if ( '' !== $error && isset( $errorMessages[ $error ] ) ) {
			$noticeError = $errorMessages[ $error ];
		}

		$settingsErrors = $this->readSettingsErrors();

		$all             = $settings->all();
		$runtimeAlt      = ! empty( $all['runtime_alt'] );
		$altTemplate     = (string) ( $all['alt_template'] ?? '' );
		$runtimeTitle    = ! empty( $all['runtime_title'] );
		$titleTemplate   = (string) ( $all['title_template'] ?? '' );
		$supportedTokens = ImageTokens::SUPPORTED;
		$moduleActive    = null === $this->enableMap ? true : $this->enableMap->isEnabled( 'image-seo' );

		$filters  = $this->listFilters();
		$counts   = $inventory->countByStatus();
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
				$dimensions = (int) $row['width'] . ' x ' . (int) $row['height'];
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
		$searchFormUrl = admin_url( 'admin.php' );

		require __DIR__ . '/Views/image-seo.php';
	}

	/**
	 * Handle the automation settings save, merging over stored values.
	 */
	private function handleSettingsSave(): void {
		$this->requireAccess( self::NONCE_SETTINGS, '_rk_image_settings_nonce' );

		$settings = $this->settings ?? new ImageSeoSettings();

		// Verified in requireAccess, checkbox presence is the value.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$runtimeAlt = isset( $_POST['rk_image_runtime_alt'] );
		// Verified in requireAccess, checkbox presence is the value.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$runtimeTitle = isset( $_POST['rk_image_runtime_title'] );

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
			$this->redirect( '&rk_error=apply_failed' );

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

		if ( 0 === $applied && 0 === $unchanged && $skipped > 0 && 0 === $failed ) {
			$this->redirect( '&rk_error=apply_expired' );

			return;
		}

		if ( 0 === $applied && 0 === $unchanged && 0 === $failed ) {
			$this->redirect( '&rk_error=apply_expired' );

			return;
		}

		if ( 0 === $applied && 0 === $unchanged && $failed > 0 ) {
			$this->redirect( '&rk_error=apply_failed' );

			return;
		}

		$this->redirect(
			'&rk_notice=applied'
			. '&rk_applied=' . $applied
			. '&rk_unchanged=' . $unchanged
			. '&rk_skipped=' . $skipped
			. '&rk_failed=' . $failed
		);
	}

	/**
	 * Read the stored preview items for the current user.
	 *
	 * @return array<int, array{id: int, filename: string, current: string, suggested: string, source: string, editable: bool}> Items.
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

		foreach ( $preview['items'] as $id => $entry ) {
			$id = (int) $id;

			if ( $id <= 0 || ! is_array( $entry ) ) {
				continue;
			}

			$row = $inventory->rowFor( $id );

			$source = isset( $entry['source'] ) && is_string( $entry['source'] ) ? $entry['source'] : '';

			$items[] = [
				'id'        => $id,
				'filename'  => null !== $row ? (string) $row['filename'] : '',
				'current'   => isset( $entry['current'] ) && is_string( $entry['current'] ) ? $entry['current'] : '',
				'suggested' => isset( $entry['suggested'] ) && is_string( $entry['suggested'] ) ? $entry['suggested'] : '',
				'source'    => $this->sourceLabel( $source ),
				'editable'  => $this->canEditAttachment( $id ),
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
			case 'fallback':
				return __( 'Title fallback', 'rankkernel' );
			case 'existing':
				return __( 'Kept existing text', 'rankkernel' );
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
	 * Build the bulk applied message from the query flags.
	 *
	 * @return string Message text.
	 */
	private function appliedMessage(): string {
		// Read only display flags, cast below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flags; cast below.
		$applied = isset( $_GET['rk_applied'] ) && is_string( $_GET['rk_applied'] ) ? max( 0, (int) sanitize_text_field( wp_unslash( $_GET['rk_applied'] ) ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flags; cast below.
		$unchanged = isset( $_GET['rk_unchanged'] ) && is_string( $_GET['rk_unchanged'] ) ? max( 0, (int) sanitize_text_field( wp_unslash( $_GET['rk_unchanged'] ) ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flags; cast below.
		$skipped = isset( $_GET['rk_skipped'] ) && is_string( $_GET['rk_skipped'] ) ? max( 0, (int) sanitize_text_field( wp_unslash( $_GET['rk_skipped'] ) ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flags; cast below.
		$failed = isset( $_GET['rk_failed'] ) && is_string( $_GET['rk_failed'] ) ? max( 0, (int) sanitize_text_field( wp_unslash( $_GET['rk_failed'] ) ) ) : 0;

		return sprintf(
			/* translators: 1: applied count, 2: unchanged count, 3: skipped count, 4: failed count. */
			__( 'Bulk update finished: %1$d applied, %2$d unchanged, %3$d skipped, %4$d failed.', 'rankkernel' ),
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
		$page = isset( $_GET['rk_paged'] ) && is_string( $_GET['rk_paged'] ) ? max( 1, (int) sanitize_text_field( wp_unslash( $_GET['rk_paged'] ) ) ) : 1;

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
