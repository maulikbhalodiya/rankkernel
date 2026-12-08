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
	 * Void elements never emit a closing tag.
	 *
	 * Tracking them would unbalance the ancestor stack, so they are
	 * never pushed. The set is fixed by the HTML living standard.
	 *
	 * @var string[]
	 */
	private const VOID_ELEMENTS = [
		'area',
		'base',
		'br',
		'col',
		'embed',
		'hr',
		'img',
		'input',
		'link',
		'meta',
		'param',
		'source',
		'track',
		'wbr',
	];

	/**
	 * Ancestor containers whose images are skipped entirely.
	 *
	 * An image inside one of these is invisible to assistive
	 * technology or explicitly presentational, so writing an attribute
	 * there adds markup without adding meaning.
	 *
	 * @var string[]
	 */
	private const HIDDEN_CONTAINERS = [ 'template', 'dialog' ];

	/**
	 * Interactive containers that already own an accessible name.
	 *
	 * Images inside these still receive alt text, because a control
	 * that contains only an image needs that alt text as its name.
	 * Title text is suppressed there: a tooltip on a control is noise.
	 *
	 * @var string[]
	 */
	private const INTERACTIVE_CONTAINERS = [ 'a', 'button', 'label', 'summary' ];

	/**
	 * Maximum tracked ancestor depth before processing is abandoned.
	 *
	 * Deeply nested or badly malformed markup must never cost more
	 * than a bounded scan. On overflow the chunk is returned
	 * byte-identical rather than guessing.
	 */
	private const MAX_DEPTH = 200;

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
	 * Class-id trust decisions this request, keyed by id and source.
	 *
	 * @var array<string, bool>
	 */
	private array $classTrusted = [];

	/**
	 * Hosts that can hold a local attachment, resolved once per request.
	 *
	 * @var string[]|null
	 */
	private ?array $localHosts = null;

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
		$postTitle = '';

		// The title lookup is only useful when the chunk has an image, so
		// text-only pages and archive loops skip it entirely.
		if ( false !== stripos( $content, '<img' ) && function_exists( 'get_the_title' ) && function_exists( 'get_the_ID' ) ) {
			$postTitle = (string) get_the_title( (int) get_the_ID() );
		}

		return $this->filterHtml( $content, $postTitle );
	}

	/**
	 * Filter featured image HTML.
	 *
	 * @param string $html Featured image HTML.
	 * @param int    $postId Post id, when provided by the filter.
	 * @return string Possibly modified HTML.
	 */
	public function filterThumbnail( string $html, int $postId = 0 ): string {
		$postTitle = '';

		if ( $postId > 0 && function_exists( 'get_the_title' ) ) {
			$postTitle = (string) get_the_title( $postId );
		}

		return $this->filterHtml( $html, $postTitle );
	}

	/**
	 * Apply missing-attribute fills to one HTML chunk.
	 *
	 * One linear pass visits every tag so ancestor context is known
	 * before an img is judged. Context tracking is bounded: an
	 * over-deep or badly unbalanced chunk is returned unchanged.
	 *
	 * @param string $content   HTML chunk.
	 * @param string $postTitle Optional queried post title for %%post_title%%.
	 * @return string Possibly modified HTML, byte-identical when nothing applies.
	 */
	public function filterHtml( string $content, string $postTitle = '' ): string {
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

		// Nothing to do for content without an image. Skipping the tokenizer
		// here keeps text-only singular pages at zero processing cost.
		if ( false === stripos( $content, '<img' ) ) {
			return $content;
		}

		$processor = new \WP_HTML_Tag_Processor( $content );
		$changed   = false;
		$stack     = [];

		while ( $processor->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
			$tag = strtolower( (string) $processor->get_tag() );

			if ( '' === $tag ) {
				continue;
			}

			if ( $processor->is_tag_closer() ) {
				$this->closeAncestor( $stack, $tag );
				continue;
			}

			if ( 'img' === $tag ) {
				// Images inside a hidden or presentational subtree, and images
				// inside a functional control, are left exactly as authored.
				// A generated file name or attachment title does not describe
				// what a link or button does, so inventing one there would
				// mislabel the control.
				if ( ! $this->isInsideHiddenContext( $stack ) && ! $this->isInsideInteractiveContext( $stack ) && $this->fillTag( $processor, $altOn, $titleOn, $postTitle ) ) {
					$changed = true;
				}

				continue;
			}

			if ( in_array( $tag, self::VOID_ELEMENTS, true ) ) {
				continue;
			}

			if ( count( $stack ) >= self::MAX_DEPTH ) {
				// Too deep to track reliably. Leave the chunk alone.
				return $content;
			}

			$stack[] = [
				'tag'         => $tag,
				'hidden'      => $this->isHiddenContainer( $processor, $tag ),
				'interactive' => in_array( $tag, self::INTERACTIVE_CONTAINERS, true ),
			];
		}

		if ( ! $changed ) {
			return $content;
		}

		return $processor->get_updated_html();
	}

	/**
	 * Remove the nearest open ancestor matching a closing tag.
	 *
	 * Nearest-match removal keeps the stack sane when markup nests the
	 * same tag inside itself, and tolerates stray closing tags.
	 *
	 * @param array<int, array{tag: string, hidden: bool, interactive: bool}> $stack Ancestor stack, by reference.
	 * @param string                                                          $tag   Closing tag name.
	 */
	private function closeAncestor( array &$stack, string $tag ): void {
		for ( $index = count( $stack ) - 1; $index >= 0; $index-- ) {
			if ( $stack[ $index ]['tag'] === $tag ) {
				array_splice( $stack, $index, 1 );

				return;
			}
		}
	}

	/**
	 * Whether any open ancestor hides its subtree from assistive tech.
	 *
	 * @param array<int, array{tag: string, hidden: bool, interactive: bool}> $stack Ancestor stack.
	 * @return bool The result.
	 */
	private function isInsideHiddenContext( array $stack ): bool {
		foreach ( $stack as $ancestor ) {
			if ( $ancestor['hidden'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any open ancestor is an interactive control.
	 *
	 * @param array<int, array{tag: string, hidden: bool, interactive: bool}> $stack Ancestor stack.
	 * @return bool The result.
	 */
	private function isInsideInteractiveContext( array $stack ): bool {
		foreach ( $stack as $ancestor ) {
			if ( $ancestor['interactive'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an opening tag starts an excluded subtree.
	 *
	 * Excluded means hidden from assistive technology, presentational,
	 * or a functional control: generated wording inside any of these
	 * would describe the wrong thing or describe nothing useful.
	 *
	 * Only attributes visible on the tag itself are considered. CSS
	 * rules from a theme cannot be read here, so a visually hidden
	 * element styled by stylesheet is still processed; that is a
	 * documented limitation, not a guess.
	 *
	 * @param \WP_HTML_Tag_Processor $tags Opened tag.
	 * @param string                 $tag  Lowercase tag name.
	 * @return bool True when descendants must be skipped.
	 */
	private function isHiddenContainer( \WP_HTML_Tag_Processor $tags, string $tag ): bool {
		if ( in_array( $tag, self::HIDDEN_CONTAINERS, true ) ) {
			return true;
		}

		if ( null !== $tags->get_attribute( 'hidden' ) ) {
			return true;
		}

		$ariaHidden = $tags->get_attribute( 'aria-hidden' );

		if ( is_string( $ariaHidden ) && 'true' === strtolower( trim( $ariaHidden ) ) ) {
			return true;
		}

		$role = $tags->get_attribute( 'role' );

		if ( is_string( $role ) ) {
			$role = strtolower( trim( $role ) );

			// A presentational container is decorative; a control container
			// is functional. Descendants of either get no generated wording.
			if ( in_array( $role, [ 'presentation', 'none', 'button', 'link' ], true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Fill missing attributes on the matched img tag.
	 *
	 * @param \WP_HTML_Tag_Processor $tags      Matched img tag.
	 * @param bool                   $altOn     Whether alt automation is on.
	 * @param bool                   $titleOn   Whether title automation is on.
	 * @param string                 $postTitle Queried post title for %%post_title%%.
	 * @return bool True when the tag was modified.
	 */
	private function fillTag( \WP_HTML_Tag_Processor $tags, bool $altOn, bool $titleOn, string $postTitle = '' ): bool {
		// Any alt value, including an empty one, means the image is either
		// described or deliberately decorative. Nothing is filled and no
		// title is invented, so the rest of the work is skipped entirely.
		if ( null !== $tags->get_attribute( 'alt' ) ) {
			return false;
		}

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

		if ( $altOn ) {
			$text = $this->buildText( 'alt_template', $src, $classId, $postTitle );

			if ( '' !== $text ) {
				$tags->set_attribute( 'alt', $text );
				$modified = true;
			}
		}

		// A title is never invented for an image that already carries alt text.
		// Empty alt is the author's decorative signal, and a title would make
		// screen readers announce an image that was deliberately silenced.
		if ( $titleOn && null === $tags->get_attribute( 'title' ) ) {
			$text = $this->buildText( 'title_template', $src, $classId, $postTitle );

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

			// A presentational image is decorative; an image that declares a
			// control role is functional. Neither gets generated wording.
			if ( in_array( $role, [ 'presentation', 'none', 'button', 'link' ], true ) ) {
				return true;
			}
		}

		// An image that already carries its own accessible name needs no
		// generated alt: that name wins over alt in the accessibility tree,
		// so an added attribute would be dead markup.
		if ( null !== $tags->get_attribute( 'aria-label' ) || null !== $tags->get_attribute( 'aria-labelledby' ) ) {
			return true;
		}

		$class = $tags->get_attribute( 'class' );

		if ( is_string( $class ) && 1 === preg_match( '/(^|\s)avatar(\s|$)/i', $class ) ) {
			return true;
		}

		$src = $tags->get_attribute( 'src' );

		if ( is_string( $src ) && ( str_starts_with( $src, 'data:' ) || '' === trim( $src ) ) ) {
			return true;
		}

		// A lazy-loading placeholder keeps the real source in a data
		// attribute. Naming the placeholder file would describe the loader,
		// not the image, so these are left to the lazy-loader.
		foreach ( [ 'data-src', 'data-lazy-src', 'data-original' ] as $lazyAttribute ) {
			if ( null !== $tags->get_attribute( $lazyAttribute ) ) {
				return true;
			}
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
	 * @param string $postTitle   Queried post title for %%post_title%%.
	 * @return string Replacement text or empty string when nothing suitable exists.
	 */
	private function buildText( string $templateKey, string $src, int $classId = 0, string $postTitle = '' ): string {
		$attachmentId = $classId > 0 ? $this->resolveClassId( $classId, $src ) : $this->resolveAttachmentId( $src );

		// Stored alt text is the author's own description, so it wins for the
		// alt attribute. It must not be reused for title: that attribute is
		// controlled by its own template.
		if ( 'alt_template' === $templateKey && $attachmentId > 0 ) {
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
				'filename'   => $src,
				'title'      => $attachmentId > 0 ? $this->attachmentTitle( $attachmentId ) : '',
				'post_title' => $postTitle,
				'sitename'   => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '',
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

		if ( ! is_object( $post ) ) {
			return false;
		}

		return 'attachment' === (string) $post->post_type && in_array( (string) $post->post_status, [ 'inherit', 'private' ], true );
	}

	/**
	 * Resolve an attachment id from a wp-image class marker.
	 *
	 * The class is authored markup, so it is trusted only when the
	 * attachment's stored file name matches the image source. A class
	 * pointing at some other attachment therefore cannot borrow that
	 * attachment's metadata; the source URL is resolved instead.
	 *
	 * @param int    $classId Attachment id claimed by the class.
	 * @param string $src     Image src URL.
	 * @return int Attachment id or 0.
	 */
	private function resolveClassId( int $classId, string $src ): int {
		$key = $classId . '|' . $src;

		if ( ! isset( $this->classTrusted[ $key ] ) ) {
			$this->classTrusted[ $key ] = $this->classIdMatchesSource( $classId, $src );
		}

		if ( $this->classTrusted[ $key ] ) {
			return $classId;
		}

		return $this->resolveAttachmentId( $src );
	}

	/**
	 * Hosts that can hold a local attachment.
	 *
	 * @return string[] Lowercase hosts, empty when nothing could be resolved.
	 */
	private function localHosts(): array {
		if ( null !== $this->localHosts ) {
			return $this->localHosts;
		}

		$allowed = [];

		foreach ( [ 'home_url', 'site_url' ] as $function ) {
			if ( ! function_exists( $function ) || ! function_exists( 'wp_parse_url' ) ) {
				continue;
			}

			$candidate = wp_parse_url( (string) $function(), PHP_URL_HOST );

			if ( is_string( $candidate ) && '' !== $candidate ) {
				$allowed[] = strtolower( $candidate );
			}
		}

		if ( function_exists( 'wp_get_upload_dir' ) && function_exists( 'wp_parse_url' ) ) {
			$uploads = wp_get_upload_dir();

			if ( is_array( $uploads ) && isset( $uploads['baseurl'] ) && is_string( $uploads['baseurl'] ) ) {
				$candidate = wp_parse_url( $uploads['baseurl'], PHP_URL_HOST );

				if ( is_string( $candidate ) && '' !== $candidate ) {
					$allowed[] = strtolower( $candidate );
				}
			}
		}

		$this->localHosts = array_values( array_unique( $allowed ) );

		return $this->localHosts;
	}

	/**
	 * Whether a claimed attachment id really owns this image source.
	 *
	 * Compares the stored file name with the source basename, ignoring
	 * the WordPress generated `-WIDTHxHEIGHT` variant suffix.
	 *
	 * @param int    $attachmentId Claimed attachment id.
	 * @param string $src          Image src URL.
	 * @return bool The result.
	 */
	private function classIdMatchesSource( int $attachmentId, string $src ): bool {
		if ( ! $this->isLocalSource( $src ) ) {
			return false;
		}

		if ( ! $this->isAttachment( $attachmentId ) || ! function_exists( 'get_post_meta' ) ) {
			return false;
		}

		$file = get_post_meta( $attachmentId, '_wp_attached_file', true );

		if ( ! is_string( $file ) || '' === $file ) {
			return false;
		}

		$storedPath = strtolower( (string) strtok( $file, '?#' ) );
		$storedDir  = dirname( $storedPath );
		$srcPath    = strtolower( (string) strtok( $src, '?#' ) );

		// A same-named file in a different uploads folder is a different
		// image, so the stored directory must appear in the source path.
		if ( '.' !== $storedDir && '' !== $storedDir && ! str_contains( $srcPath, '/' . $storedDir . '/' ) ) {
			return false;
		}

		$storedStem = pathinfo( strtolower( basename( $file ) ), PATHINFO_FILENAME );

		if ( '' === $storedStem ) {
			return false;
		}

		$srcPath = (string) strtok( $src, '?#' );
		$srcStem = pathinfo( strtolower( basename( $srcPath ) ), PATHINFO_FILENAME );

		if ( '' === $srcStem ) {
			return false;
		}

		if ( $srcStem === $storedStem ) {
			return true;
		}

		return 1 === preg_match( '/-\d+x\d+$/', $srcStem ) && (string) preg_replace( '/-\d+x\d+$/', '', $srcStem ) === $storedStem;
	}

	/**
	 * Resolve an attachment id for an image URL.
	 *
	 * The wp-image-{id} class is tried first: it needs no URL lookup,
	 * only one cached attachment read to confirm the file matches the
	 * source. Anything else falls back to one bounded lookup per unknown
	 * URL, memoized per request including misses. A source on another
	 * host can never resolve to a local attachment, so it skips the
	 * lookup entirely. No network request is ever made.
	 *
	 * @param string $src Image src URL.
	 * @return int Attachment id or 0.
	 */
	private function resolveAttachmentId( string $src ): int {
		if ( isset( $this->urlToId[ $src ] ) ) {
			return $this->urlToId[ $src ];
		}

		$id = 0;

		if ( $this->isLocalSource( $src ) && function_exists( 'attachment_url_to_postid' ) ) {
			$found = attachment_url_to_postid( $src );

			if ( is_int( $found ) && $found > 0 ) {
				$id = $found;
			}
		}

		$this->urlToId[ $src ] = $id;

		return $id;
	}

	/**
	 * Whether an image source can belong to this site.
	 *
	 * A source on another host is never a local attachment, so the
	 * lookup would always fail. Relative sources stay eligible.
	 *
	 * @param string $src Image src URL.
	 * @return bool The result.
	 */
	private function isLocalSource( string $src ): bool {
		if ( ! function_exists( 'wp_parse_url' ) ) {
			return true;
		}

		$host = wp_parse_url( $src, PHP_URL_HOST );

		if ( ! is_string( $host ) || '' === $host ) {
			return true;
		}

		$allowed = $this->localHosts();

		return [] === $allowed || in_array( strtolower( $host ), $allowed, true );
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
}
