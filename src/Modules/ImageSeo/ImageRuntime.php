<?php
/**
 * Frontend image attribute automation.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\ImageSeo;

defined( 'ABSPATH' ) || exit;

/**
 * Narrow runtime fill for missing image alt (and optionally title).
 *
 * Operates only on the_chunk of HTML handed to the content filters.
 * Never writes to the database, never touches stored post content,
 * never fills an attribute that is already present (including an
 * explicitly empty string), and never invents descriptions for
 * decorative or functional images it cannot understand.
 */
final class ImageRuntime {
	/**
	 * Settings store.
	 *
	 * @var ImageSeoSettings
	 */
	private ImageSeoSettings $settings;

	/**
	 * Attachment ids resolved from image URLs this request.
	 *
	 * @var array<string, int>
	 */
	private array $urlToId = [];

	/**
	 * Constructor.
	 *
	 * @param ImageSeoSettings|null $settings Settings store.
	 */
	public function __construct( ?ImageSeoSettings $settings = null ) {
		$this->settings = $settings ?? new ImageSeoSettings();
	}

	/**
	 * Register frontend filters when automation is enabled.
	 *
	 * Called from the module boot; does nothing when both automation
	 * switches are off or their templates are empty.
	 */
	public function register(): void {
		if ( ! function_exists( 'add_filter' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return;
		}

		if ( $this->settings->isAltAutomationOn() || $this->settings->isTitleAutomationOn() ) {
			add_filter( 'the_content', [ $this, 'filterContent' ], 12 );
			add_filter( 'post_thumbnail_html', [ $this, 'filterThumbnail' ], 12, 2 );
		}
	}

	/**
	 * Filter full post content.
	 *
	 * @param string $content Post content HTML.
	 * @return string Possibly modified content.
	 */
	public function filterContent( string $content ): string {
		return $this->filterHtml( $content );
	}

	/**
	 * Filter featured image HTML.
	 *
	 * @param string $html Featured image HTML.
	 * @param int    $postId Post id, when provided by the filter.
	 * @return string Possibly modified HTML.
	 */
	public function filterThumbnail( string $html, int $postId = 0 ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- filter signature compatibility, only the HTML is processed.
		return $this->filterHtml( $html );
	}

	/**
	 * Apply missing-attribute fills to one HTML chunk.
	 *
	 * @param string $content HTML chunk.
	 * @return string Possibly modified HTML, byte-identical when nothing applies.
	 */
	public function filterHtml( string $content ): string {
		if ( '' === $content || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $content;
		}

		if ( $this->isExcludedContext() ) {
			return $content;
		}

		$altOn   = $this->settings->isAltAutomationOn();
		$titleOn = $this->settings->isTitleAutomationOn();

		if ( ! $altOn && ! $titleOn ) {
			return $content;
		}

		$processor = new \WP_HTML_Tag_Processor( $content );
		$changed   = false;

		while ( $processor->next_tag( [ 'tag_name' => 'img' ] ) ) {
			if ( $this->fillTag( $processor, $altOn, $titleOn ) ) {
				$changed = true;
			}
		}

		if ( ! $changed ) {
			return $content;
		}

		return $processor->get_updated_html();
	}

	/**
	 * Fill missing attributes on the matched img tag.
	 *
	 * @param \WP_HTML_Tag_Processor $tags    Matched img tag.
	 * @param bool                   $altOn   Whether alt automation is on.
	 * @param bool                   $titleOn Whether title automation is on.
	 * @return bool True when the tag was modified.
	 */
	private function fillTag( \WP_HTML_Tag_Processor $tags, bool $altOn, bool $titleOn ): bool {
		if ( $this->isExcludedTag( $tags ) ) {
			return false;
		}

		$src = $tags->get_attribute( 'src' );

		if ( ! is_string( $src ) || '' === $src ) {
			return false;
		}

		$classId = 0;
		$class   = $tags->get_attribute( 'class' );

		if ( is_string( $class ) && 1 === preg_match( '/\bwp-image-(\d+)\b/', $class, $classMatch ) ) {
			$classId = (int) $classMatch[1];
		}

		$modified = false;

		if ( $altOn && null === $tags->get_attribute( 'alt' ) ) {
			$text = $this->buildText( 'alt_template', $src, $classId );

			if ( '' !== $text ) {
				$tags->set_attribute( 'alt', $text );
				$modified = true;
			}
		}

		if ( $titleOn && null === $tags->get_attribute( 'title' ) ) {
			$text = $this->buildText( 'title_template', $src, $classId );

			if ( '' !== $text ) {
				$tags->set_attribute( 'title', $text );
				$modified = true;
			}
		}

		return $modified;
	}

	/**
	 * Whether the current request context is excluded from processing.
	 *
	 * Feeds, admin screens, previews and REST requests never receive
	 * automated attributes.
	 *
	 * @return bool True when processing must be skipped.
	 */
	private function isExcludedContext(): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return true;
		}

		if ( function_exists( 'is_feed' ) && is_feed() ) {
			return true;
		}

		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return true;
		}

		if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
			return true;
		}

		if ( function_exists( 'is_singular' ) ) {
			return ! is_singular();
		}

		return false;
	}

	/**
	 * Whether an img tag is explicitly decorative or functional.
	 *
	 * Anything ambiguous is treated as ineligible: the processor never
	 * guesses intent it cannot see.
	 *
	 * @param \WP_HTML_Tag_Processor $tags Matched img tag.
	 * @return bool True when the tag must be left alone.
	 */
	private function isExcludedTag( \WP_HTML_Tag_Processor $tags ): bool {
		$ariaHidden = $tags->get_attribute( 'aria-hidden' );

		if ( is_string( $ariaHidden ) && 'true' === strtolower( trim( $ariaHidden ) ) ) {
			return true;
		}

		$role = $tags->get_attribute( 'role' );

		if ( is_string( $role ) ) {
			$role = strtolower( trim( $role ) );

			if ( 'presentation' === $role || 'none' === $role ) {
				return true;
			}
		}

		$class = $tags->get_attribute( 'class' );

		if ( is_string( $class ) && 1 === preg_match( '/(^|\s)avatar(\s|$)/i', $class ) ) {
			return true;
		}

		$src = $tags->get_attribute( 'src' );

		if ( is_string( $src ) && ( str_starts_with( $src, 'data:' ) || '' === trim( $src ) ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Build replacement text for one attribute template.
	 *
	 * Stored attachment alt text wins when present: it is the author's
	 * own description and beats any generated wording. Otherwise the
	 * configured template renders against filename, attachment title,
	 * parent post and site context.
	 *
	 * @param string $templateKey Settings key holding the template.
	 * @param string $src         Image src URL.
	 * @param int    $classId     Attachment id from the wp-image-{id} class, 0 when absent.
	 * @return string Replacement text or empty string when nothing suitable exists.
	 */
	private function buildText( string $templateKey, string $src, int $classId = 0 ): string {
		$attachmentId = $classId > 0 && $this->isAttachment( $classId ) ? $classId : $this->resolveAttachmentId( $src );

		if ( $attachmentId > 0 ) {
			$stored = $this->storedAlt( $attachmentId );

			if ( '' !== $stored ) {
				return $stored;
			}
		}

		$template = (string) $this->settings->get( $templateKey, '' );

		if ( '' === trim( $template ) ) {
			return '';
		}

		return ImageTokens::render(
			$template,
			[
				'filename' => $this->basenameNoExt( $src ),
				'title'    => $attachmentId > 0 ? $this->attachmentTitle( $attachmentId ) : '',
				'sitename' => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '',
			]
		);
	}

	/**
	 * Whether an id belongs to an attachment post.
	 *
	 * @param int $attachmentId Candidate id.
	 * @return bool The result.
	 */
	private function isAttachment( int $attachmentId ): bool {
		if ( $attachmentId <= 0 || ! function_exists( 'get_post' ) ) {
			return false;
		}

		$post = get_post( $attachmentId );

		return is_object( $post ) && 'attachment' === (string) $post->post_type;
	}

	/**
	 * Resolve an attachment id for an image URL.
	 *
	 * Prefers the wp-image-{id} class, which requires no query. Falls
	 * back to one bounded lookup per unknown URL, memoized per request
	 * including misses. External URLs never resolve.
	 *
	 * @param string $src Image src URL.
	 * @return int Attachment id or 0.
	 */
	private function resolveAttachmentId( string $src ): int {
		if ( isset( $this->urlToId[ $src ] ) ) {
			return $this->urlToId[ $src ];
		}

		$id = 0;

		if ( function_exists( 'attachment_url_to_postid' ) ) {
			$found = attachment_url_to_postid( $src );

			if ( is_int( $found ) && $found > 0 ) {
				$id = $found;
			}
		}

		$this->urlToId[ $src ] = $id;

		return $id;
	}

	/**
	 * Read stored attachment alt text.
	 *
	 * @param int $attachmentId Attachment id.
	 * @return string Stored alt text or empty string.
	 */
	private function storedAlt( int $attachmentId ): string {
		if ( $attachmentId <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}

		$alt = get_post_meta( $attachmentId, '_wp_attachment_image_alt', true );

		return is_string( $alt ) ? trim( $alt ) : '';
	}

	/**
	 * Read the attachment title.
	 *
	 * @param int $attachmentId Attachment id.
	 * @return string Title or empty string.
	 */
	private function attachmentTitle( int $attachmentId ): string {
		if ( $attachmentId <= 0 || ! function_exists( 'get_post' ) ) {
			return '';
		}

		$post = get_post( $attachmentId );

		if ( ! is_object( $post ) ) {
			return '';
		}

		return ImageTokens::cleanText( (string) $post->post_title );
	}

	/**
	 * Strip the extension from a URL basename.
	 *
	 * @param string $src Image URL.
	 * @return string Basename without extension.
	 */
	private function basenameNoExt( string $src ): string {
		$path  = (string) strtok( $src, '?#' );
		$slash = strrpos( $path, '/' );
		$base  = false === $slash ? $path : substr( $path, $slash + 1 );
		$dot   = strrpos( $base, '.' );

		if ( false !== $dot && $dot > 0 ) {
			$base = substr( $base, 0, $dot );
		}

		return $base;
	}
}
