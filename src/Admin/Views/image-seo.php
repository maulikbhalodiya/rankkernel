<?php
/**
 * Image SEO admin page view.
 *
 * Presentation only. ImageSeoPage prepares every variable used below,
 * and owns capability checks, nonce verification, request handling,
 * validation and redirects. The markup adopts the shared rk-ui component
 * layer, so every class here comes from assets/css/rankkernel-ui.css or
 * from the page scoped assets/css/image-seo-admin.css sheet, and nothing
 * on this page redefines a shared component.
 *
 * The library form posts a bounded selection for preview, then the
 * preview form posts edited alt text for apply. Both tables degrade to
 * plain full page loads when JavaScript never runs.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 *
 * @var string                                                                                  $noticeSuccess   Success notice text, empty when none.
 * @var string                                                                                  $noticeError     Error notice text, empty when none.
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
 * @var array<int, array{id: int, filename: string, current: string, suggested: string, source: string, editable: bool}> $previewItems Preview rows.
 * @var string                                                                                  $settingsNonce   Settings nonce fields HTML.
 * @var string                                                                                  $bulkNonce       Bulk nonce fields HTML.
 * @var string                                                                                  $applyNonce      Apply nonce fields HTML.
 * @var string                                                                                  $searchFormUrl   Search form action URL.
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap rk-image-seo rk-ui">

	<h1 class="screen-reader-text"><?php echo esc_html__( 'Image SEO', 'rankkernel' ); ?></h1>

	<div class="rk-ui-page-head">
		<div>
			<p class="rk-ui-eyebrow"><?php echo esc_html__( 'RankKernel', 'rankkernel' ); ?></p>
			<h2 class="rk-ui-title"><?php echo esc_html__( 'Image SEO', 'rankkernel' ); ?></h2>
			<p class="rk-ui-lede"><?php echo esc_html__( 'Readable alt text for every library image, plus optional frontend automation that never touches stored content.', 'rankkernel' ); ?></p>
		</div>
	</div>

	<?php if ( '' !== $noticeSuccess ) : ?>
		<div class="notice notice-success is-dismissible rk-ui-notice"><p><?php echo esc_html( $noticeSuccess ); ?></p></div>
	<?php endif; ?>

	<?php if ( '' !== $noticeError ) : ?>
		<div class="notice notice-error is-dismissible rk-ui-notice"><p><?php echo esc_html( $noticeError ); ?></p></div>
	<?php endif; ?>

	<?php if ( ! $moduleActive ) : ?>
		<div class="notice notice-warning rk-ui-notice"><p><?php echo esc_html__( 'The Image SEO module is switched off, so automation is inactive. Enable it on the dashboard to let these settings take effect.', 'rankkernel' ); ?></p></div>
	<?php endif; ?>

	<section class="rk-ui-card" aria-labelledby="rk-image-settings-title">
		<h2 id="rk-image-settings-title" class="rk-ui-card-title"><?php echo esc_html__( 'Automation', 'rankkernel' ); ?></h2>
		<p class="rk-ui-card-hint"><?php echo esc_html__( 'Both switches default off. Enabling the module alone never changes frontend output; each switch needs a non-empty template before it activates.', 'rankkernel' ); ?></p>

		<?php if ( [] !== $settingsErrors ) : ?>
			<div class="notice notice-error inline rk-ui-notice">
				<ul>
					<?php foreach ( $settingsErrors as $settingsError ) : ?>
						<li><?php echo esc_html( $settingsError ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>

		<form method="post" action="">
			<?php
			// Settings nonce fields prepared by the controller.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce HTML from wp_nonce_field, never user input.
			echo $settingsNonce;
			?>
			<table class="form-table rk-image-settings-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Missing alt text', 'rankkernel' ); ?></th>
						<td>
							<input type="checkbox" id="rk-image-runtime-alt" name="rk_image_runtime_alt" value="1" <?php checked( $runtimeAlt ); ?> />
							<label for="rk-image-runtime-alt"><?php echo esc_html__( 'Fill missing alt text on the frontend', 'rankkernel' ); ?></label>
							<p class="description"><?php echo esc_html__( 'Only images with no alt attribute are filled. Explicit empty alt stays empty, and nothing is ever written to the database.', 'rankkernel' ); ?></p>
							<label class="rk-image-template-label" for="rk-image-alt-template"><?php echo esc_html__( 'Alt template', 'rankkernel' ); ?></label>
							<input type="text" id="rk-image-alt-template" name="rk_image_alt_template" class="regular-text rk-image-template-input" value="<?php echo esc_attr( $altTemplate ); ?>" maxlength="200" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Missing title text', 'rankkernel' ); ?></th>
						<td>
							<input type="checkbox" id="rk-image-runtime-title" name="rk_image_runtime_title" value="1" <?php checked( $runtimeTitle ); ?> />
							<label for="rk-image-runtime-title"><?php echo esc_html__( 'Fill missing title text on the frontend', 'rankkernel' ); ?></label>
							<p class="description"><?php echo esc_html__( 'Optional and off by default. Same missing-only rule as alt text.', 'rankkernel' ); ?></p>
							<label class="rk-image-template-label" for="rk-image-title-template"><?php echo esc_html__( 'Title template', 'rankkernel' ); ?></label>
							<input type="text" id="rk-image-title-template" name="rk_image_title_template" class="regular-text rk-image-template-input" value="<?php echo esc_attr( $titleTemplate ); ?>" maxlength="200" />
						</td>
					</tr>
				</tbody>
			</table>

			<p class="rk-image-tokens-hint">
				<?php echo esc_html__( 'Supported tokens:', 'rankkernel' ); ?>
				<?php foreach ( $supportedTokens as $token ) : ?>
					<code>%%<?php echo esc_html( $token ); ?>%%</code>
				<?php endforeach; ?>
			</p>

			<p class="submit">
				<input type="submit" name="rankkernel_image_settings_save" class="button button-primary" value="<?php echo esc_attr__( 'Save automation settings', 'rankkernel' ); ?>" />
			</p>
		</form>
	</section>

	<?php if ( $showPreview ) : ?>
		<section class="rk-ui-card rk-image-preview" aria-labelledby="rk-image-preview-title">
			<h2 id="rk-image-preview-title" class="rk-ui-card-title"><?php echo esc_html__( 'Review suggestions', 'rankkernel' ); ?></h2>
			<p class="rk-ui-card-hint"><?php echo esc_html__( 'Nothing is written yet. Edit any suggestion, then Apply writes only these rows after rechecking each one.', 'rankkernel' ); ?></p>

			<form method="post" action="">
				<?php
				// Apply nonce fields prepared by the controller.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce HTML from wp_nonce_field, never user input.
				echo $applyNonce;
				?>
				<table class="widefat striped rk-image-table">
					<thead>
						<tr>
							<th scope="col"><?php echo esc_html__( 'Image', 'rankkernel' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Current alt', 'rankkernel' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Suggested alt', 'rankkernel' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $previewItems as $previewItem ) : ?>
							<tr>
								<td>
									<strong><?php echo esc_html( $previewItem['filename'] ); ?></strong>
									<br />
									<span class="description"><?php echo esc_html( '#' . $previewItem['id'] ); ?></span>
								</td>
								<td><?php echo '' !== $previewItem['current'] ? esc_html( $previewItem['current'] ) : '<span class="description">' . esc_html__( 'No alt text', 'rankkernel' ) . '</span>'; ?></td>
								<td>
									<?php if ( $previewItem['editable'] ) : ?>
										<?php /* translators: %s: image file name. */ ?>
										<label class="screen-reader-text" for="rk-image-alt-<?php echo esc_attr( (string) $previewItem['id'] ); ?>"><?php echo esc_html( sprintf( __( 'Alt text for %s', 'rankkernel' ), $previewItem['filename'] ) ); ?></label>
										<input type="text" id="rk-image-alt-<?php echo esc_attr( (string) $previewItem['id'] ); ?>" name="rk_image_items[<?php echo esc_attr( (string) $previewItem['id'] ); ?>][alt]" value="<?php echo esc_attr( $previewItem['suggested'] ); ?>" class="large-text" maxlength="200" />
										<?php /* translators: %s: suggestion source label. */ ?>
										<span class="description"><?php echo esc_html( sprintf( __( 'Source: %s', 'rankkernel' ), $previewItem['source'] ) ); ?></span>
									<?php else : ?>
										<span class="description"><?php echo esc_html__( 'You cannot edit this image.', 'rankkernel' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<p class="submit">
					<input type="submit" name="rankkernel_image_apply" class="button button-primary" value="<?php echo esc_attr__( 'Apply suggestions', 'rankkernel' ); ?>" />
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=rankkernel-image-seo' ) ); ?>"><?php echo esc_html__( 'Discard preview', 'rankkernel' ); ?></a>
				</p>
			</form>
		</section>
	<?php endif; ?>

	<section class="rk-ui-card" aria-labelledby="rk-image-library-title">
		<h2 id="rk-image-library-title" class="rk-ui-card-title"><?php echo esc_html__( 'Image library', 'rankkernel' ); ?></h2>

		<ul class="subsubsub rk-image-filters">
			<?php foreach ( $statusLinks as $index => $statusLink ) : ?>
				<li>
					<a href="<?php echo esc_url( $statusLink['url'] ); ?>" class="<?php echo $statusLink['current'] ? 'current' : ''; ?>">
						<?php echo esc_html( $statusLink['label'] ); ?>
						<span class="count">(<?php echo esc_html( (string) $statusLink['count'] ); ?>)</span>
					</a>
					<?php echo $index < count( $statusLinks ) - 1 ? '|' : ''; ?>
				</li>
			<?php endforeach; ?>
		</ul>

		<form method="get" action="<?php echo esc_url( $searchFormUrl ); ?>" class="rk-image-search">
			<input type="hidden" name="page" value="rankkernel-image-seo" />
			<?php if ( 'all' !== $filters['status'] ) : ?>
				<input type="hidden" name="rk_status" value="<?php echo esc_attr( $filters['status'] ); ?>" />
			<?php endif; ?>
			<label class="screen-reader-text" for="rk-image-search-input"><?php echo esc_html__( 'Search images', 'rankkernel' ); ?></label>
			<input type="search" id="rk-image-search-input" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" />
			<input type="submit" class="button" value="<?php echo esc_attr__( 'Search images', 'rankkernel' ); ?>" />
		</form>

		<form method="post" action="">
			<?php
			// Bulk nonce fields prepared by the controller.
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- nonce HTML from wp_nonce_field, never user input.
			echo $bulkNonce;
			?>
			<table class="widefat striped rk-image-table">
				<thead>
					<tr>
						<td class="check-column">
							<label class="screen-reader-text" for="rk-image-select-all"><?php echo esc_html__( 'Select all images on this page', 'rankkernel' ); ?></label>
							<input type="checkbox" id="rk-image-select-all" />
						</td>
						<th scope="col"><?php echo esc_html__( 'Image', 'rankkernel' ); ?></th>
						<th scope="col"><?php echo esc_html__( 'Alt text', 'rankkernel' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( [] === $rowItems ) : ?>
						<tr>
							<td colspan="3"><?php echo esc_html__( 'No images match this filter.', 'rankkernel' ); ?></td>
						</tr>
					<?php endif; ?>
					<?php foreach ( $rowItems as $rowItem ) : ?>
						<tr>
							<th scope="row" class="check-column">
								<?php /* translators: %s: image file name. */ ?>
								<label class="screen-reader-text" for="rk-image-<?php echo esc_attr( (string) $rowItem['id'] ); ?>"><?php echo esc_html( sprintf( __( 'Select %s', 'rankkernel' ), $rowItem['filename'] ) ); ?></label>
								<input type="checkbox" id="rk-image-<?php echo esc_attr( (string) $rowItem['id'] ); ?>" name="image_ids[]" value="<?php echo esc_attr( (string) $rowItem['id'] ); ?>" class="rk-image-row-check" />
							</th>
							<td>
								<?php if ( '' !== $rowItem['thumb'] ) : ?>
									<img src="<?php echo esc_url( $rowItem['thumb'] ); ?>" alt="" width="48" height="48" loading="lazy" />
								<?php endif; ?>
								<strong><?php echo esc_html( '' !== $rowItem['title'] ? $rowItem['title'] : $rowItem['filename'] ); ?></strong>
								<br />
								<span class="description"><?php echo esc_html( $rowItem['filename'] ); ?></span>
								<?php if ( '' !== $rowItem['dimensions'] ) : ?>
									<br />
									<span class="description"><?php echo esc_html( $rowItem['dimensions'] ); ?></span>
								<?php endif; ?>
								<?php if ( '' !== $rowItem['editUrl'] ) : ?>
									<br />
									<a href="<?php echo esc_url( $rowItem['editUrl'] ); ?>"><?php echo esc_html__( 'Edit in Media Library', 'rankkernel' ); ?></a>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( '' !== $rowItem['alt'] ) : ?>
									<span><?php echo esc_html( $rowItem['alt'] ); ?></span>
									<br />
									<span class="description"><?php echo 'empty' === $rowItem['alt_status'] ? esc_html__( 'Deliberately empty', 'rankkernel' ) : esc_html__( 'Present', 'rankkernel' ); ?></span>
								<?php else : ?>
									<span class="description"><?php echo esc_html__( 'Missing', 'rankkernel' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<p class="submit">
				<input type="submit" name="rankkernel_image_preview" class="button button-primary" value="<?php echo esc_attr__( 'Preview suggestions', 'rankkernel' ); ?>" />
			</p>
		</form>

		<?php if ( $pagination['has'] ) : ?>
			<div class="tablenav">
				<div class="tablenav-pages">
					<span class="displaying-num"><?php echo esc_html( $pagination['label'] ); ?></span>
					<?php if ( '' !== $pagination['previousUrl'] ) : ?>
						<a class="button" href="<?php echo esc_url( $pagination['previousUrl'] ); ?>"><?php echo esc_html__( 'Previous', 'rankkernel' ); ?></a>
					<?php endif; ?>
					<?php if ( '' !== $pagination['nextUrl'] ) : ?>
						<a class="button" href="<?php echo esc_url( $pagination['nextUrl'] ); ?>"><?php echo esc_html__( 'Next', 'rankkernel' ); ?></a>
					<?php endif; ?>
				</div>
			</div>
		<?php endif; ?>
	</section>
</div>
