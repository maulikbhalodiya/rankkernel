<?php
/**
 * Image SEO admin page view.
 *
 * Presentation only. ImageSeoPage prepares every variable used below,
 * and owns capability checks, nonce verification, request handling,
 * validation and redirects. The markup adopts the shared rk-ui component
 * layer, so every structural class here comes from
 * assets/css/rankkernel-ui.css or from the page scoped
 * assets/css/image-seo-admin.css sheet, and nothing on this page
 * redefines a shared component.
 *
 * The library form posts a bounded selection for preview, then the
 * preview form posts edited alt text for apply. Both flows degrade to
 * plain full page loads when JavaScript never runs.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 *
 * @var string                                                                                  $noticeSuccess   Success notice text, empty when none.
 * @var string                                                                                  $noticeWarning   Warning notice text, empty when none.
 * @var string                                                                                  $noticeError     Error notice text, empty when none.
 * @var array<int, array{count: int, label: string}>                                            $reasonLines     Per-reason skip counts for the current notice.
 * @var string[]                                                                                $settingsErrors  Settings validation errors.
 * @var bool                                                                                    $runtimeAlt      Whether alt automation is on.
 * @var string                                                                                  $altTemplate     Alt template.
 * @var bool                                                                                    $runtimeTitle    Whether title automation is on.
 * @var string                                                                                  $titleTemplate   Title template.
 * @var string[]                                                                                $supportedTokens Supported token names.
 * @var bool                                                                                    $moduleActive    Whether the image-seo module is enabled.
 * @var array{search: string, status: string, page: int}                                        $filters         Current list filters.
 * @var array{missing: int, empty: int, present: int}                                           $counts          Counts by status.
 * @var array<int, array{id: int, title: string, filename: string, dimensions: string, alt_status: string, alt: string, thumb: string, editUrl: string}> $rowItems Library rows.
 * @var array<int, array{status: string, label: string, count: int, current: bool, url: string}> $statusLinks    Status filter links.
 * @var array{has: bool, label: string, previousUrl: string, nextUrl: string}                    $pagination      Pagination state.
 * @var bool                                                                                    $showPreview     Whether the preview table renders.
 * @var array<int, array{id: int, filename: string, current: string, alt_status: string, suggested: string, source: string, editable: bool}> $previewItems Preview rows.
 * @var string                                                                                  $settingsNonce   Settings nonce fields HTML.
 * @var string                                                                                  $bulkNonce       Bulk nonce fields HTML.
 * @var string                                                                                  $applyNonce      Apply nonce fields HTML.
 * @var string                                                                                  $searchFormUrl   Search form action URL.
 * @var string                                                                                  $discardUrl      Nonce-protected discard URL.
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$rkImageTotal     = array_sum( $counts );
$rkImageAltOn     = $runtimeAlt && '' !== trim( $altTemplate );
$rkImageTitleOn   = $runtimeTitle && '' !== trim( $titleTemplate );
$rkImageActive    = $rkImageAltOn || $rkImageTitleOn;
$rkImagePreviewN  = count( $previewItems );
$rkImageMediaUrl  = admin_url( 'upload.php' );
$rkImageHasFilter = '' !== $filters['search'] || 'all' !== $filters['status'];
?>
<div class="wrap rk-image-seo rk-ui">

	<?php
	/*
	 * WordPress injects third party plugin notices directly into .wrap before
	 * our rendered content, so we output a screen-reader heading here for the
	 * h1 it expects, then carry the visual title in the page header card.
	 */
	?>
	<h1 class="screen-reader-text"><?php echo esc_html__( 'Image SEO', 'rankkernel' ); ?></h1>

	<header class="rk-ui-page-header rk-ui-card rk-image-header">
		<div class="rk-ui-page-header-text">
			<div class="rk-ui-page-header-title-row">
				<h2 class="rk-ui-page-title"><?php echo esc_html__( 'Image SEO', 'rankkernel' ); ?></h2>
				<?php if ( $rkImageActive ) : ?>
					<span class="rk-ui-pill rk-ui-pill-success"><?php echo esc_html__( 'Automation on', 'rankkernel' ); ?></span>
				<?php else : ?>
					<span class="rk-ui-pill rk-ui-pill-neutral"><?php echo esc_html__( 'Automation off', 'rankkernel' ); ?></span>
				<?php endif; ?>
			</div>
			<p class="rk-ui-sub"><?php echo esc_html__( 'Readable alt text for every library image, plus optional frontend automation that never touches stored content.', 'rankkernel' ); ?></p>
		</div>
		<div class="rk-ui-page-header-actions">
			<a class="rk-ui-btn rk-ui-btn-secondary" href="<?php echo esc_url( $rkImageMediaUrl ); ?>">
				<span class="rk-icon" aria-hidden="true">upload</span>
				<?php echo esc_html__( 'Media Library', 'rankkernel' ); ?>
			</a>
		</div>
	</header>

	<?php if ( '' !== $noticeSuccess ) : ?>
		<div class="rk-ui-notice rk-ui-notice-success rk-image-notice" role="status">
			<span class="rk-icon rk-ui-notice-icon" aria-hidden="true">check_circle</span>
			<p class="rk-ui-notice-text"><?php echo esc_html( $noticeSuccess ); ?></p>
			<button type="button" class="rk-ui-notice-dismiss rk-image-notice-dismiss" aria-label="<?php echo esc_attr__( 'Dismiss notice', 'rankkernel' ); ?>"><span class="rk-icon" aria-hidden="true">close</span></button>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $noticeWarning ) : ?>
		<div class="rk-ui-notice rk-ui-notice-warning rk-image-notice" role="status">
			<span class="rk-icon rk-ui-notice-icon" aria-hidden="true">warning</span>
			<div class="rk-ui-notice-text">
				<p class="rk-image-notice-line"><?php echo esc_html( $noticeWarning ); ?></p>
				<?php if ( [] !== $reasonLines ) : ?>
					<ul class="rk-image-reason-list">
						<?php foreach ( $reasonLines as $reasonLine ) : ?>
							<li>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: number of images, 2: reason phrase. */
										_n( '%1$d image %2$s.', '%1$d images %2$s.', $reasonLine['count'], 'rankkernel' ),
										$reasonLine['count'],
										$reasonLine['label']
									)
								);
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
			<button type="button" class="rk-ui-notice-dismiss rk-image-notice-dismiss" aria-label="<?php echo esc_attr__( 'Dismiss notice', 'rankkernel' ); ?>"><span class="rk-icon" aria-hidden="true">close</span></button>
		</div>
	<?php endif; ?>

	<?php if ( '' !== $noticeError ) : ?>
		<div class="rk-ui-notice rk-ui-notice-error rk-image-notice" role="alert">
			<span class="rk-icon rk-ui-notice-icon" aria-hidden="true">error</span>
			<p class="rk-ui-notice-text"><?php echo esc_html( $noticeError ); ?></p>
			<button type="button" class="rk-ui-notice-dismiss rk-image-notice-dismiss" aria-label="<?php echo esc_attr__( 'Dismiss notice', 'rankkernel' ); ?>"><span class="rk-icon" aria-hidden="true">close</span></button>
		</div>
	<?php endif; ?>

	<?php if ( ! $moduleActive ) : ?>
		<div class="rk-ui-notice rk-ui-notice-info rk-image-notice">
			<span class="rk-icon rk-ui-notice-icon" aria-hidden="true">info</span>
			<p class="rk-ui-notice-text"><?php echo esc_html__( 'The Image SEO module is switched off. The library and its suggestions still work, but automation stays inactive until the module is enabled on the dashboard.', 'rankkernel' ); ?></p>
		</div>
	<?php endif; ?>

	<section class="rk-ui-card" aria-labelledby="rk-image-settings-title">
		<div class="rk-ui-card-header">
			<div class="rk-ui-card-header-left">
				<h2 class="rk-ui-card-title" id="rk-image-settings-title"><?php echo esc_html__( 'Automation', 'rankkernel' ); ?></h2>
				<span class="rk-ui-pill <?php echo $rkImageActive ? 'rk-ui-pill-success' : 'rk-ui-pill-neutral'; ?>">
					<?php echo $rkImageActive ? esc_html__( 'Generating', 'rankkernel' ) : esc_html__( 'Idle', 'rankkernel' ); ?>
				</span>
			</div>
		</div>

		<form method="post" action="" class="rk-ui-card-body rk-image-form">
			<?php
			// Settings nonce fields prepared by the controller.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce HTML from wp_nonce_field, never user input.
			echo $settingsNonce;
			?>

			<p class="rk-ui-sub"><?php echo esc_html__( 'Both switches default off. Enabling the module alone never changes frontend output, and each switch needs a non-empty template before it activates. Only missing attributes are filled, never an explicit empty one.', 'rankkernel' ); ?></p>

			<?php if ( [] !== $settingsErrors ) : ?>
				<div class="rk-ui-notice rk-ui-notice-error" role="alert">
					<span class="rk-icon rk-ui-notice-icon" aria-hidden="true">error</span>
					<ul class="rk-ui-notice-text rk-image-error-list">
						<?php foreach ( $settingsErrors as $settingsError ) : ?>
							<li><?php echo esc_html( $settingsError ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<div class="rk-image-setting-row">
				<div class="rk-image-setting-text">
					<label class="rk-image-setting-label" for="rk-image-runtime-alt"><?php echo esc_html__( 'Missing alt text', 'rankkernel' ); ?></label>
					<span class="rk-image-setting-desc" id="rk-image-runtime-alt-desc"><?php echo esc_html__( 'Fill the alt attribute on the frontend', 'rankkernel' ); ?></span>
					<p class="rk-ui-hint" id="rk-image-runtime-alt-hint"><?php echo esc_html__( 'Images with no alt attribute are filled. Explicit empty alt stays empty, decorative and hidden contexts are skipped, and nothing is written to the database.', 'rankkernel' ); ?></p>
					<div class="rk-image-template-field">
						<label class="rk-image-template-label" for="rk-image-alt-template"><?php echo esc_html__( 'Alt template', 'rankkernel' ); ?></label>
						<input type="text" id="rk-image-alt-template" name="rk_image_alt_template" class="rk-image-template-input" value="<?php echo esc_attr( $altTemplate ); ?>" maxlength="200" placeholder="%%image_filename%%" aria-describedby="rk-image-runtime-alt-desc rk-image-runtime-alt-hint rk-image-tokens-hint" />
					</div>
				</div>
				<span class="rk-ui-switch rk-image-setting-switch">
					<input type="checkbox" id="rk-image-runtime-alt" name="rk_image_runtime_alt" value="1" <?php checked( $runtimeAlt ); ?> aria-describedby="rk-image-runtime-alt-desc rk-image-runtime-alt-hint" />
					<span class="rk-ui-switch-track" aria-hidden="true"><span class="rk-ui-switch-knob"></span></span>
				</span>
			</div>

			<div class="rk-image-setting-row">
				<div class="rk-image-setting-text">
					<label class="rk-image-setting-label" for="rk-image-runtime-title"><?php echo esc_html__( 'Missing title text', 'rankkernel' ); ?></label>
					<span class="rk-image-setting-desc" id="rk-image-runtime-title-desc"><?php echo esc_html__( 'Fill the title attribute on the frontend', 'rankkernel' ); ?></span>
					<p class="rk-ui-hint" id="rk-image-runtime-title-hint"><?php echo esc_html__( 'Optional and off by default. Same missing-only rule as alt text, and suppressed inside links and buttons where a tooltip would only add noise.', 'rankkernel' ); ?></p>
					<div class="rk-image-template-field">
						<label class="rk-image-template-label" for="rk-image-title-template"><?php echo esc_html__( 'Title template', 'rankkernel' ); ?></label>
						<input type="text" id="rk-image-title-template" name="rk_image_title_template" class="rk-image-template-input" value="<?php echo esc_attr( $titleTemplate ); ?>" maxlength="200" placeholder="%%image_title%%" aria-describedby="rk-image-runtime-title-desc rk-image-runtime-title-hint rk-image-tokens-hint" />
					</div>
				</div>
				<span class="rk-ui-switch rk-image-setting-switch">
					<input type="checkbox" id="rk-image-runtime-title" name="rk_image_runtime_title" value="1" <?php checked( $runtimeTitle ); ?> aria-describedby="rk-image-runtime-title-desc rk-image-runtime-title-hint" />
					<span class="rk-ui-switch-track" aria-hidden="true"><span class="rk-ui-switch-knob"></span></span>
				</span>
			</div>

			<div class="rk-image-tokens" id="rk-image-tokens-hint">
				<span class="rk-image-tokens-label"><?php echo esc_html__( 'Supported tokens', 'rankkernel' ); ?></span>
				<span class="rk-image-tokens-list">
					<?php foreach ( $supportedTokens as $token ) : ?>
						<code class="rk-image-token">%%<?php echo esc_html( $token ); ?>%%</code>
					<?php endforeach; ?>
				</span>
			</div>

			<div class="rk-image-form-actions">
				<input type="submit" name="rankkernel_image_settings_save" class="rk-ui-btn rk-ui-btn-primary" value="<?php echo esc_attr__( 'Save automation settings', 'rankkernel' ); ?>" />
			</div>
		</form>
	</section>

	<?php if ( $showPreview ) : ?>
		<section class="rk-ui-card rk-image-preview" aria-labelledby="rk-image-preview-title">
			<div class="rk-ui-card-header">
				<div class="rk-ui-card-header-left">
					<h2 class="rk-ui-card-title" id="rk-image-preview-title"><?php echo esc_html__( 'Review suggestions', 'rankkernel' ); ?></h2>
					<span class="rk-ui-pill rk-ui-pill-info">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of reviewed images. */
								_n( '%d image', '%d images', $rkImagePreviewN, 'rankkernel' ),
								$rkImagePreviewN
							)
						);
						?>
					</span>
				</div>
				<p class="rk-ui-hint"><?php echo esc_html__( 'Nothing is written until you apply.', 'rankkernel' ); ?></p>
			</div>

			<form method="post" action="" class="rk-ui-card-body rk-image-preview-form">
				<?php
				// Apply nonce fields prepared by the controller.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce HTML from wp_nonce_field, never user input.
				echo $applyNonce;
				?>

				<ol class="rk-image-preview-list">
					<?php foreach ( $previewItems as $previewItem ) : ?>
						<li class="rk-image-preview-row">
							<div class="rk-image-preview-meta">
								<strong class="rk-image-preview-name"><?php echo esc_html( $previewItem['filename'] ); ?></strong>
								<span class="rk-ui-hint">
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: attachment id, 2: suggestion source. */
											__( 'Attachment #%1$d, %2$s', 'rankkernel' ),
											$previewItem['id'],
											$previewItem['source']
										)
									);
									?>
								</span>
							</div>

							<div class="rk-image-preview-current">
								<span class="rk-image-cell-label"><?php echo esc_html__( 'Current', 'rankkernel' ); ?></span>
								<?php if ( '' !== $previewItem['current'] ) : ?>
									<span class="rk-image-current-value"><?php echo esc_html( $previewItem['current'] ); ?></span>
								<?php elseif ( 'empty' === $previewItem['alt_status'] ) : ?>
									<span class="rk-ui-pill rk-ui-pill-warning"><?php echo esc_html__( 'Deliberately empty', 'rankkernel' ); ?></span>
								<?php else : ?>
									<span class="rk-ui-pill rk-ui-pill-neutral"><?php echo esc_html__( 'No alt text', 'rankkernel' ); ?></span>
								<?php endif; ?>
							</div>

							<div class="rk-image-preview-edit">
								<?php if ( $previewItem['editable'] ) : ?>
									<label class="rk-image-cell-label" for="rk-image-alt-<?php echo esc_attr( (string) $previewItem['id'] ); ?>"><?php echo esc_html__( 'Suggested alt', 'rankkernel' ); ?></label>
									<input
										type="text"
										id="rk-image-alt-<?php echo esc_attr( (string) $previewItem['id'] ); ?>"
										name="rk_image_items[<?php echo esc_attr( (string) $previewItem['id'] ); ?>][alt]"
										value="<?php echo esc_attr( $previewItem['suggested'] ); ?>"
										maxlength="200"
										class="rk-image-preview-input"
									/>
								<?php else : ?>
									<span class="rk-ui-pill rk-ui-pill-danger"><?php echo esc_html__( 'Not editable', 'rankkernel' ); ?></span>
									<span class="rk-ui-hint"><?php echo esc_html__( 'Your account cannot edit this image, so it will be skipped.', 'rankkernel' ); ?></span>
								<?php endif; ?>
							</div>
						</li>
					<?php endforeach; ?>
				</ol>

				<div class="rk-image-form-actions">
					<input type="submit" name="rankkernel_image_apply" class="rk-ui-btn rk-ui-btn-primary" value="<?php echo esc_attr__( 'Apply suggestions', 'rankkernel' ); ?>" />
					<a class="rk-ui-btn rk-ui-btn-secondary" href="<?php echo esc_url( $discardUrl ); ?>"><?php echo esc_html__( 'Discard preview', 'rankkernel' ); ?></a>
				</div>
			</form>
		</section>
	<?php endif; ?>

	<section class="rk-ui-card" aria-labelledby="rk-image-library-title">
		<div class="rk-ui-card-header rk-image-library-header">
			<div class="rk-ui-card-header-left">
				<h2 class="rk-ui-card-title" id="rk-image-library-title"><?php echo esc_html__( 'Image library', 'rankkernel' ); ?></h2>
				<span class="rk-ui-pill rk-ui-pill-neutral">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of image attachments. */
							_n( '%d image', '%d images', $rkImageTotal, 'rankkernel' ),
							$rkImageTotal
						)
					);
					?>
				</span>
			</div>

			<form method="get" action="<?php echo esc_url( $searchFormUrl ); ?>" class="rk-image-search" role="search" aria-label="<?php echo esc_attr__( 'Search the image library', 'rankkernel' ); ?>">
				<input type="hidden" name="page" value="rankkernel-image-seo" />
				<?php if ( 'all' !== $filters['status'] ) : ?>
					<input type="hidden" name="rk_status" value="<?php echo esc_attr( $filters['status'] ); ?>" />
				<?php endif; ?>
				<div class="rk-ui-search-wrap">
					<label for="rk-image-search-input" class="screen-reader-text"><?php echo esc_html__( 'Search images by title', 'rankkernel' ); ?></label>
					<span class="rk-icon rk-ui-search-icon" aria-hidden="true">search</span>
					<input type="search" id="rk-image-search-input" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php echo esc_attr__( 'Search images', 'rankkernel' ); ?>" class="rk-ui-search-input" />
				</div>
				<input type="submit" class="rk-ui-btn rk-ui-btn-secondary" value="<?php echo esc_attr__( 'Search', 'rankkernel' ); ?>" />
			</form>
		</div>

		<div class="rk-ui-card-body rk-image-library-body">
			<nav class="rk-image-filters" aria-label="<?php echo esc_attr__( 'Filter images by alt text status', 'rankkernel' ); ?>">
				<?php foreach ( $statusLinks as $statusLink ) : ?>
					<a
						class="rk-image-filter<?php echo $statusLink['current'] ? ' rk-image-filter-current' : ''; ?>"
						href="<?php echo esc_url( $statusLink['url'] ); ?>"
						<?php echo $statusLink['current'] ? ' aria-current="page"' : ''; ?>
					>
						<?php echo esc_html( $statusLink['label'] ); ?>
						<span class="rk-image-filter-count"><?php echo esc_html( (string) $statusLink['count'] ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="" class="rk-image-library-form">
				<?php
				// Bulk nonce fields prepared by the controller.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce HTML from wp_nonce_field, never user input.
				echo $bulkNonce;
				?>

				<?php if ( [] === $rowItems ) : ?>
					<div class="rk-image-empty">
						<span class="rk-icon rk-image-empty-icon" aria-hidden="true">search_off</span>
						<p class="rk-image-empty-title">
							<?php echo $rkImageHasFilter ? esc_html__( 'No images match this filter.', 'rankkernel' ) : esc_html__( 'No images in the library yet.', 'rankkernel' ); ?>
						</p>
						<?php if ( $rkImageHasFilter ) : ?>
							<a class="rk-ui-btn rk-ui-btn-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=rankkernel-image-seo' ) ); ?>"><?php echo esc_html__( 'Clear filters', 'rankkernel' ); ?></a>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<div class="rk-ui-table-wrap">
						<table class="rk-ui-table rk-image-table">
							<thead>
								<tr>
									<td class="rk-image-check">
										<label for="rk-image-select-all" class="screen-reader-text"><?php echo esc_html__( 'Select every image on this page', 'rankkernel' ); ?></label>
										<input type="checkbox" id="rk-image-select-all" />
									</td>
									<th scope="col"><?php echo esc_html__( 'Image', 'rankkernel' ); ?></th>
									<th scope="col"><?php echo esc_html__( 'Alt text', 'rankkernel' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $rowItems as $rowItem ) : ?>
									<tr>
										<th scope="row" class="rk-image-check">
											<label class="screen-reader-text" for="rk-image-<?php echo esc_attr( (string) $rowItem['id'] ); ?>">
												<?php
												/* translators: %s: image file name. */
												echo esc_html( sprintf( __( 'Select %s', 'rankkernel' ), $rowItem['filename'] ) );
												?>
											</label>
											<input type="checkbox" id="rk-image-<?php echo esc_attr( (string) $rowItem['id'] ); ?>" name="image_ids[]" value="<?php echo esc_attr( (string) $rowItem['id'] ); ?>" class="rk-image-row-check" />
										</th>
										<td class="rk-image-cell-main">
											<div class="rk-image-identity">
												<?php if ( '' !== $rowItem['thumb'] ) : ?>
													<img class="rk-image-thumb" src="<?php echo esc_url( $rowItem['thumb'] ); ?>" alt="" width="44" height="44" loading="lazy" />
												<?php endif; ?>
												<div class="rk-image-identity-text">
													<span class="rk-image-name"><?php echo esc_html( '' !== $rowItem['title'] ? $rowItem['title'] : $rowItem['filename'] ); ?></span>
													<span class="rk-image-file"><?php echo esc_html( $rowItem['filename'] ); ?></span>
													<?php if ( '' !== $rowItem['dimensions'] ) : ?>
														<span class="rk-ui-hint"><?php echo esc_html( $rowItem['dimensions'] ); ?></span>
													<?php endif; ?>
													<?php if ( '' !== $rowItem['editUrl'] ) : ?>
														<a class="rk-image-edit-link" href="<?php echo esc_url( $rowItem['editUrl'] ); ?>"><?php echo esc_html__( 'Edit in Media Library', 'rankkernel' ); ?><span class="screen-reader-text"><?php echo esc_html__( ' (opens the attachment editor)', 'rankkernel' ); ?></span></a>
													<?php endif; ?>
												</div>
											</div>
										</td>
										<td class="rk-image-cell-alt">
											<?php if ( '' !== $rowItem['alt'] ) : ?>
												<span class="rk-ui-pill rk-ui-pill-success"><?php echo esc_html__( 'Present', 'rankkernel' ); ?></span>
												<span class="rk-image-alt-value"><?php echo esc_html( $rowItem['alt'] ); ?></span>
											<?php elseif ( 'empty' === $rowItem['alt_status'] ) : ?>
												<span class="rk-ui-pill rk-ui-pill-warning"><?php echo esc_html__( 'Deliberately empty', 'rankkernel' ); ?></span>
												<span class="rk-ui-hint"><?php echo esc_html__( 'Treated as decorative. Bulk preview shows it for review before any change.', 'rankkernel' ); ?></span>
											<?php else : ?>
												<span class="rk-ui-pill rk-ui-pill-neutral"><?php echo esc_html__( 'Missing', 'rankkernel' ); ?></span>
												<span class="rk-ui-hint"><?php echo esc_html__( 'No alt attribute stored for this image.', 'rankkernel' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>

					<div class="rk-image-library-actions">
						<p class="rk-ui-hint rk-image-selection-count" role="status" id="rk-image-selection-count"><?php echo esc_html__( 'No images selected.', 'rankkernel' ); ?></p>
						<input type="submit" name="rankkernel_image_preview" class="rk-ui-btn rk-ui-btn-primary" value="<?php echo esc_attr__( 'Preview suggestions', 'rankkernel' ); ?>" />
					</div>
				<?php endif; ?>
			</form>

			<?php if ( $pagination['has'] ) : ?>
				<nav class="rk-image-pagination" aria-label="<?php echo esc_attr__( 'Image library pages', 'rankkernel' ); ?>">
					<?php if ( '' !== $pagination['previousUrl'] ) : ?>
						<a class="rk-ui-btn rk-ui-btn-secondary" href="<?php echo esc_url( $pagination['previousUrl'] ); ?>"><?php echo esc_html__( 'Previous', 'rankkernel' ); ?></a>
					<?php endif; ?>
					<span class="rk-image-page-label"><?php echo esc_html( $pagination['label'] ); ?></span>
					<?php if ( '' !== $pagination['nextUrl'] ) : ?>
						<a class="rk-ui-btn rk-ui-btn-secondary" href="<?php echo esc_url( $pagination['nextUrl'] ); ?>"><?php echo esc_html__( 'Next', 'rankkernel' ); ?><span class="rk-icon" aria-hidden="true">arrow_right</span></a>
					<?php endif; ?>
				</nav>
			<?php endif; ?>
		</div>
	</section>
</div>
