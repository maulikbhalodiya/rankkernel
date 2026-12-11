<?php
/**
 * Elementor structured content adapter.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Pure-ish reader over the Elementor document model.
 *
 * Reads only the requested post's `_elementor_data` meta through
 * `get_post_meta()` (attachment alt text through the same function) and
 * never writes, never queries other documents, and never executes
 * shortcodes, scripts, or dynamic tag callbacks.
 *
 * Reconciled bound contract for every walk: maximum depth 100, maximum
 * 2,000 visited nodes, maximum 200,000 accumulated text characters, and a
 * combined maximum of 5,000 links plus images. Element ids guard against
 * revisiting a node. When a bound is reached the output is silently
 * capped, so analysis over huge documents stays partial but never fatal;
 * realistic editor pages sit far below every cap.
 *
 * Static data mode: `_elementor_data` arrives as plain arrays without
 * live Elementor element objects, so values tagged in
 * `settings.__dynamic__` are treated as UNRESOLVED (empty string, never
 * guessed). The only sanctioned resolver is
 * `$element->get_settings_for_display( $key )` when an Elementor element
 * object is available; invoking it may run tag render callbacks exactly
 * as the frontend would, bounded by the node cap. This class never calls
 * `do_shortcode()`, so shortcode widgets contribute their raw string
 * length to an internal tally only and are excluded from text, headings,
 * links, images, and FAQ data. No schema is emitted here, only data.
 */
final class ElementorContent {
	/**
	 * Maximum nesting depth walked below the top-level elements.
	 */
	public const MAX_DEPTH = 100;

	/**
	 * Maximum element nodes visited per extraction.
	 */
	public const MAX_NODES = 2000;

	/**
	 * Maximum accumulated text characters kept in the result.
	 */
	public const MAX_TEXT_CHARS = 200000;

	/**
	 * Combined maximum of recorded links plus images.
	 */
	public const MAX_LINKS_IMAGES = 5000;

	/**
	 * FAQ opt-in setting key, shared with the widget control.
	 *
	 * The same key is registered as a Switcher on the accordion, toggle,
	 * tabs and nested-accordion sections, so extraction only reports
	 * questions the author explicitly marked for schema.
	 */
	public const FAQ_SETTING_KEY = 'rankkernel_add_faq_schema';

	/**
	 * Whether the post is built with Elementor.
	 *
	 * Prefers the documents manager verdict when Elementor is active and
	 * the manager can answer; otherwise falls back to the
	 * `_elementor_edit_mode === 'builder'` meta check. Never fatal when
	 * Elementor is absent.
	 *
	 * @param int $postId Post id.
	 * @return bool True only when the document reports built with Elementor.
	 */
	public static function isBuiltWith( int $postId ): bool {
		if ( $postId <= 0 ) {
			return false;
		}

		$viaDocuments = self::builtWithElementorViaDocuments( $postId );

		if ( null !== $viaDocuments ) {
			return $viaDocuments;
		}

		if ( ! function_exists( 'get_post_meta' ) ) {
			return false;
		}

		return 'builder' === get_post_meta( $postId, '_elementor_edit_mode', true );
	}

	/**
	 * Extract structured content facts from `_elementor_data`.
	 *
	 * Accepts the meta as an array or a JSON string; missing, malformed,
	 * or non-array payloads return the empty result, never a fatal.
	 * Only the mapped content keys contribute text: headings, editor and
	 * HTML markup, buttons, image captions, icon lists, icon/image boxes,
	 * accordion/toggle/tab titles and bodies, testimonials, dividers, and
	 * menu anchors. CSS, ids, config, and URLs are never counted as text.
	 *
	 * @param int $postId Post id.
	 * @return array{html: string, text: string, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, truncated: bool, truncated_fields: array<int, string>} Structured facts.
	 */
	public static function extract( int $postId ): array {
		if ( $postId <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return self::emptyResult();
		}

		$elements = self::normalizeElements( get_post_meta( $postId, '_elementor_data', true ) );

		if ( [] === $elements ) {
			return self::emptyResult();
		}

		$state = [
			'nodes'          => 0,
			'seen'           => [],
			'textChars'      => 0,
			'linkImageCount' => 0,
			'html'           => [],
			'text'           => [],
			'headings'       => [],
			'links'          => [],
			'images'         => [],
			'faq'            => [],
			'shortcodeChars' => 0,
			'truncated'      => [],
		];

		self::walkElements( $elements, 0, $state );

		return [
			'html'             => implode( "\n", $state['html'] ),
			'text'             => implode( "\n", $state['text'] ),
			'headings'         => $state['headings'],
			'links'            => $state['links'],
			'images'           => $state['images'],
			'faq'              => $state['faq'],
			'truncated'        => [] !== $state['truncated'],
			'truncated_fields' => array_values( array_unique( $state['truncated'] ) ),
		];
	}

	/**
	 * Empty extraction result.
	 *
	 * @return array{html: string, text: string, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, truncated: bool, truncated_fields: array<int, string>} Empty facts.
	 */
	private static function emptyResult(): array {
		return [
			'html'             => '',
			'text'             => '',
			'headings'         => [],
			'links'            => [],
			'images'           => [],
			'faq'              => [],
			'truncated'        => false,
			'truncated_fields' => [],
		];
	}

	/**
	 * Ask the Elementor documents manager, when it is available.
	 *
	 * The manager class is referenced by string only so static analysis
	 * never requires Elementor to be installed.
	 *
	 * @param int $postId Post id.
	 * @return bool|null Manager verdict, or null when Elementor is absent or the manager cannot answer.
	 */
	private static function builtWithElementorViaDocuments( int $postId ): ?bool {
		if ( ! class_exists( 'Elementor\\Plugin' ) ) {
			return null;
		}

		try {
			$reflection = new \ReflectionClass( \Elementor\Plugin::class );

			if ( ! $reflection->hasProperty( 'instance' ) ) {
				return null;
			}

			$property = $reflection->getProperty( 'instance' );

			if ( ! $property->isStatic() ) {
				return null;
			}

			$instance = $property->getValue();

			if ( ! is_object( $instance ) ) {
				return null;
			}

			$documents = $instance->documents ?? null;

			if ( ! is_object( $documents ) || ! method_exists( $documents, 'get' ) ) {
				return null;
			}

			$document = $documents->get( $postId );

			if ( ! is_object( $document ) || ! method_exists( $document, 'is_built_with_elementor' ) ) {
				return null;
			}

			return (bool) $document->is_built_with_elementor();
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Normalise the raw `_elementor_data` payload to a list of elements.
	 *
	 * @param mixed $raw Meta value, array or JSON string.
	 * @return array<int, mixed> Top-level element nodes.
	 */
	private static function normalizeElements( mixed $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = trim( $raw );

			if ( '' === $raw ) {
				return [];
			}

			$decoded = json_decode( $raw, true );

			if ( ! is_array( $decoded ) ) {
				return [];
			}

			$raw = $decoded;
		}

		if ( ! is_array( $raw ) || [] === $raw ) {
			return [];
		}

		if ( array_is_list( $raw ) ) {
			return $raw;
		}

		if ( isset( $raw['elType'] ) || isset( $raw['widgetType'] ) ) {
			return [ $raw ];
		}

		return [];
	}

	/**
	 * Walk a sibling list of elements.
	 *
	 * @param array<int, mixed>                                                                                                                                                                                                                                                                                                                                                                                                                        $elements Sibling nodes.
	 * @param int                                                                                                                                                                                                                                                                                                                                                                                                                                      $depth    Current depth, top level is zero.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state   Walker state, updated in place.
	 */
	private static function walkElements( array $elements, int $depth, array &$state ): void {
		if ( $depth > self::MAX_DEPTH ) {
			self::markTruncated( $state, 'depth' );

			return;
		}

		foreach ( $elements as $child ) {
			if ( self::MAX_NODES <= $state['nodes'] ) {
				self::markTruncated( $state, 'nodes' );

				return;
			}

			self::walkElement( $child, $depth, $state );
		}
	}

	/**
	 * Walk one element node, then its children in document order.
	 *
	 * @param mixed                                                                                                                                                                                                                                                                                                                                                                                                                                    $element Single element node.
	 * @param int                                                                                                                                                                                                                                                                                                                                                                                                                                      $depth   Current depth, top level is zero.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state   Walker state, updated in place.
	 */
	private static function walkElement( mixed $element, int $depth, array &$state ): void {
		if ( ! is_array( $element ) ) {
			return;
		}

		if ( $depth > self::MAX_DEPTH ) {
			self::markTruncated( $state, 'depth' );

			return;
		}

		if ( self::MAX_NODES <= $state['nodes'] ) {
			self::markTruncated( $state, 'nodes' );

			return;
		}

		$id = '';

		if ( isset( $element['id'] ) && ( is_string( $element['id'] ) || is_int( $element['id'] ) ) ) {
			$id = (string) $element['id'];
		}

		if ( '' !== $id ) {
			if ( isset( $state['seen'][ $id ] ) ) {
				return;
			}

			$state['seen'][ $id ] = true;
		}

		++$state['nodes'];

		$settings = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : [];
		$widget   = isset( $element['widgetType'] ) && is_string( $element['widgetType'] ) ? $element['widgetType'] : '';

		if ( '' === $widget ) {
			$url = self::linkUrl( self::resolved( $settings, 'link' ) );

			if ( null !== $url ) {
				self::addLink( $state, $url, '' );
			}
		} else {
			self::processWidget( $widget, $settings, $state );
		}

		if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
			self::walkElements( $element['elements'], $depth + 1, $state );
		}
	}

	/**
	 * Extract the mapped content keys of one widget type.
	 *
	 * Unknown widget types contribute nothing, so third-party widgets can
	 * never leak ids or config into text.
	 *
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $widget   Widget type, e.g. heading.
	 * @param array<string,mixed>                                                                                                                                                                                                                                                                                                                                                                                                                      $settings Widget settings.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state    Walker state, updated in place.
	 */
	private static function processWidget( string $widget, array $settings, array &$state ): void {
		switch ( $widget ) {
			case 'heading':
				$title = self::cleanInline( self::resolvedString( $settings, 'title' ) );

				if ( '' !== $title ) {
					self::addHeading( $state, self::headingLevel( self::resolvedString( $settings, 'header_size' ) ), $title );
				}

				$url = self::linkUrl( self::resolved( $settings, 'link' ) );

				if ( null !== $url ) {
					self::addLink( $state, $url, $title );
				}
				break;
			case 'text-editor':
				self::addText( $state, self::cleanText( self::resolvedString( $settings, 'editor' ) ) );
				break;
			case 'button':
				$label = self::cleanInline( self::resolvedString( $settings, 'text' ) );
				self::addText( $state, $label );

				$url = self::linkUrl( self::resolved( $settings, 'link' ) );

				if ( null !== $url ) {
					self::addLink( $state, $url, $label );
				}
				break;
			case 'image':
				self::processImageWidget( $settings, $state );
				break;
			case 'icon-list':
				self::processIconList( $settings, $state );
				break;
			case 'icon-box':
			case 'image-box':
				self::processBox( $settings, $state );
				break;
			case 'image-gallery':
				self::processGallery( $settings, $state );
				break;
			case 'image-carousel':
				self::processCarousel( $settings, $state );
				break;
			case 'accordion':
			case 'toggle':
			case 'tabs':
				self::processFaqWidget( $settings, $state );
				break;
			case 'testimonial':
				self::processTestimonial( $settings, $state );
				break;
			case 'html':
				self::addText( $state, self::cleanText( self::resolvedString( $settings, 'html' ) ) );
				break;
			case 'shortcode':
				$code = self::resolvedString( $settings, 'shortcode' );

				if ( '' !== $code ) {
					$state['shortcodeChars'] += self::charLength( $code );
				}
				break;
			case 'video':
				break;
			case 'divider':
				self::addText( $state, self::cleanInline( self::resolvedString( $settings, 'text' ) ) );
				break;
			case 'menu-anchor':
				self::addText( $state, self::cleanInline( self::resolvedString( $settings, 'anchor' ) ) );
				break;
			default:
				break;
		}
	}

	/**
	 * Extract an image widget: image entry, caption text, link.
	 *
	 * @param array<string,mixed>                                                                                                                                                                                                                                                                                                                                                                                                                      $settings Widget settings.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state    Walker state, updated in place.
	 */
	private static function processImageWidget( array $settings, array &$state ): void {
		$image = self::resolved( $settings, 'image' );
		$id    = self::imageAttachmentId( $image );
		$src   = self::imageSrc( $image );

		if ( '' !== $src || 0 < $id ) {
			self::addImage( $state, $src, self::attachmentAlt( $id, self::imageStoredAlt( $image ) ), $id );
		}

		$captionRaw = self::resolvedString( $settings, 'caption' );
		self::addText( $state, self::cleanText( $captionRaw ) );

		$url = self::linkUrl( self::resolved( $settings, 'link' ) );

		if ( null !== $url ) {
			self::addLink( $state, $url, self::cleanInline( $captionRaw ) );
		}
	}

	/**
	 * Extract an icon-list widget repeater.
	 *
	 * @param array<string,mixed>                                                                                                                                                                                                                                                                                                                                                                                                                      $settings Widget settings.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state    Walker state, updated in place.
	 */
	private static function processIconList( array $settings, array &$state ): void {
		$items = self::resolved( $settings, 'icon_list' );

		if ( null === $items ) {
			$items = self::resolved( $settings, 'iconList' );
		}

		if ( ! is_array( $items ) ) {
			return;
		}

		foreach ( $items as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = self::cleanInline( self::rowString( $row, 'text' ) );
			self::addText( $state, $label );

			$url = self::linkUrl( self::rowValue( $row, 'link' ) );

			if ( null !== $url ) {
				self::addLink( $state, $url, $label );
			}
		}
	}

	/**
	 * Extract icon-box and image-box widgets.
	 *
	 * @param array<string,mixed>                                                                                                                                                                                                                                                                                                                                                                                                                      $settings Widget settings.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state    Walker state, updated in place.
	 */
	private static function processBox( array $settings, array &$state ): void {
		$title = self::cleanInline( self::resolvedString( $settings, 'title_text' ) );
		self::addText( $state, $title );
		self::addText( $state, self::cleanText( self::resolvedString( $settings, 'description_text' ) ) );

		$url = self::linkUrl( self::resolved( $settings, 'link' ) );

		if ( null !== $url ) {
			self::addLink( $state, $url, $title );
		}
	}

	/**
	 * Extract an image-gallery widget.
	 *
	 * @param array<string,mixed>                                                                                                                                                                                                                                                                                                                                                                                                                      $settings Widget settings.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state    Walker state, updated in place.
	 */
	private static function processGallery( array $settings, array &$state ): void {
		$gallery = self::resolved( $settings, 'wp_gallery' );

		if ( ! is_array( $gallery ) ) {
			return;
		}

		foreach ( $gallery as $item ) {
			if ( is_int( $item ) || ( is_string( $item ) && is_numeric( $item ) ) ) {
				$id = max( 0, (int) $item );

				if ( 0 < $id ) {
					self::addImage( $state, '', self::attachmentAlt( $id, '' ), $id );
				}

				continue;
			}

			if ( ! is_array( $item ) ) {
				continue;
			}

			$id  = self::imageAttachmentId( $item );
			$src = self::imageSrc( $item );

			if ( '' === $src && 0 >= $id ) {
				continue;
			}

			self::addImage( $state, $src, self::attachmentAlt( $id, self::imageStoredAlt( $item ) ), $id );
		}
	}

	/**
	 * Extract an image-carousel widget.
	 *
	 * @param array<string,mixed>                                                                                                                                                                                                                                                                                                                                                                                                                      $settings Widget settings.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state    Walker state, updated in place.
	 */
	private static function processCarousel( array $settings, array &$state ): void {
		$slides = self::resolved( $settings, 'carousel' );

		if ( ! is_array( $slides ) ) {
			return;
		}

		foreach ( $slides as $slide ) {
			if ( ! is_array( $slide ) ) {
				continue;
			}

			$source = $slide;

			if ( '' === self::imageSrc( $source ) && 0 === self::imageAttachmentId( $source ) && isset( $slide['image'] ) && is_array( $slide['image'] ) ) {
				$source = $slide['image'];
			}

			$id  = self::imageAttachmentId( $source );
			$src = self::imageSrc( $source );

			if ( '' !== $src || 0 < $id ) {
				self::addImage( $state, $src, self::attachmentAlt( $id, self::imageStoredAlt( $source ) ), $id );
			}

			$url = self::linkUrl( $slide['link'] ?? null );

			if ( null !== $url ) {
				self::addLink( $state, $url, '' );
			}
		}
	}

	/**
	 * Extract accordion, toggle, and tabs widgets, including FAQ pairs.
	 *
	 * Every row contributes its title and body to text; rows with both a
	 * non-empty question and a non-empty answer additionally contribute
	 * an FAQ pair, but only when the widget opts in through the
	 * rankkernel_add_faq_schema switch. No schema is emitted here.
	 * Nested accordions are intentionally out of scope: their answers
	 * live in child containers that need frontend rendering to resolve.
	 *
	 * @param array<string,mixed>                                                                                                                                                                                                                                                                                                                                                                                                                      $settings Widget settings.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state    Walker state, updated in place.
	 */
	private static function processFaqWidget( array $settings, array &$state ): void {
		$tabs = self::resolved( $settings, 'tabs' );

		if ( ! is_array( $tabs ) ) {
			return;
		}

		$faqOptIn = self::isTruthySetting( self::resolved( $settings, self::FAQ_SETTING_KEY ) );

		foreach ( $tabs as $tab ) {
			if ( ! is_array( $tab ) ) {
				continue;
			}

			$question = self::cleanInline( self::rowString( $tab, 'tab_title' ) );
			$answer   = self::cleanText( self::rowString( $tab, 'tab_content' ) );
			self::addText( $state, $question );
			self::addText( $state, $answer );

			if ( $faqOptIn && '' !== $question && '' !== $answer ) {
				$state['faq'][] = [
					'question' => $question,
					'answer'   => $answer,
				];
			}
		}
	}

	/**
	 * Whether a widget setting counts as switched on.
	 *
	 * Accepts the Switcher return value and its common equivalents,
	 * without array coercion.
	 *
	 * @param mixed $value Raw setting.
	 * @return bool The result.
	 */
	private static function isTruthySetting( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			return 1 === $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), [ '1', 'true', 'yes', 'on' ], true );
		}

		return false;
	}

	/**
	 * Extract a testimonial widget.
	 *
	 * @param array<string,mixed>                                                                                                                                                                                                                                                                                                                                                                                                                      $settings Widget settings.
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state    Walker state, updated in place.
	 */
	private static function processTestimonial( array $settings, array &$state ): void {
		$content = self::cleanText( self::testimonialField( $settings, 'content' ) );
		$name    = self::cleanInline( self::testimonialField( $settings, 'name' ) );
		$job     = self::cleanInline( self::testimonialField( $settings, 'job' ) );
		self::addText( $state, $content );
		self::addText( $state, $name );
		self::addText( $state, $job );

		$url = self::linkUrl( self::resolved( $settings, 'link' ) );

		if ( null !== $url ) {
			self::addLink( $state, $url, $name );
		}
	}

	/**
	 * Read a testimonial field, accepting the unprefixed and prefixed keys.
	 *
	 * @param array<string,mixed> $settings Widget settings.
	 * @param string              $key      Field key without prefix.
	 * @return string Raw field value.
	 */
	private static function testimonialField( array $settings, string $key ): string {
		$value = self::resolvedString( $settings, $key );

		if ( '' !== $value ) {
			return $value;
		}

		return self::resolvedString( $settings, 'testimonial_' . $key );
	}

	/**
	 * Resolve one setting in static data mode.
	 *
	 * Desktop is canonical: `_tablet` is read only when the base key is
	 * missing, `_mobile` only when both are missing. Values tagged in
	 * `__dynamic__` resolve ONLY through
	 * `$element->get_settings_for_display( $key )` when an Elementor
	 * element object is supplied; with plain `_elementor_data` arrays no
	 * object exists, so tagged values are UNRESOLVED and return null
	 * rather than a guessed static fallback.
	 *
	 * @param array<string,mixed> $settings Widget settings.
	 * @param string              $key      Setting key without suffix.
	 * @param object|null         $element  Optional live Elementor element object.
	 * @return mixed Resolved value, or null when missing or unresolved.
	 */
	private static function resolved( array $settings, string $key, ?object $element = null ): mixed {
		if ( self::isDynamicTagged( $settings, $key ) ) {
			if ( null !== $element && method_exists( $element, 'get_settings_for_display' ) ) {
				try {
					return $element->get_settings_for_display( $key );
				} catch ( \Throwable ) {
					return null;
				}
			}

			return null;
		}

		foreach ( [ $key, $key . '_tablet', $key . '_mobile' ] as $candidate ) {
			if ( ! array_key_exists( $candidate, $settings ) ) {
				continue;
			}

			$value = $settings[ $candidate ];

			if ( is_string( $value ) && '' !== $value ) {
				return $value;
			}

			if ( is_array( $value ) && [] !== $value ) {
				return $value;
			}

			if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * Whether a setting carries a dynamic tag for the base or responsive keys.
	 *
	 * @param array<string,mixed> $settings Widget settings.
	 * @param string              $key      Setting key without suffix.
	 * @return bool True when the value must be resolved dynamically.
	 */
	private static function isDynamicTagged( array $settings, string $key ): bool {
		if ( ! isset( $settings['__dynamic__'] ) || ! is_array( $settings['__dynamic__'] ) ) {
			return false;
		}

		$map = $settings['__dynamic__'];

		foreach ( [ $key, $key . '_tablet', $key . '_mobile' ] as $candidate ) {
			if ( ! array_key_exists( $candidate, $map ) ) {
				continue;
			}

			$tag = $map[ $candidate ];

			if ( ( is_string( $tag ) && '' !== trim( $tag ) ) || ( is_array( $tag ) && [] !== $tag ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve one setting to its raw string value.
	 *
	 * @param array<string,mixed> $settings Widget settings.
	 * @param string              $key      Setting key without suffix.
	 * @return string Raw string, or empty when missing or non-scalar.
	 */
	private static function resolvedString( array $settings, string $key ): string {
		$value = self::resolved( $settings, $key );

		if ( is_string( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		return '';
	}

	/**
	 * Read one repeater row value, honouring row-level dynamic tags.
	 *
	 * @param array<string,mixed> $row Repeater row.
	 * @param string              $key Field key.
	 * @return mixed Raw value, or null when missing or unresolved.
	 */
	private static function rowValue( array $row, string $key ): mixed {
		if ( isset( $row['__dynamic__'] ) && is_array( $row['__dynamic__'] ) && array_key_exists( $key, $row['__dynamic__'] ) ) {
			$tag = $row['__dynamic__'][ $key ];

			if ( ( is_string( $tag ) && '' !== trim( $tag ) ) || ( is_array( $tag ) && [] !== $tag ) ) {
				return null;
			}
		}

		return $row[ $key ] ?? null;
	}

	/**
	 * Read one repeater row value as a raw string.
	 *
	 * @param array<string,mixed> $row Repeater row.
	 * @param string              $key Field key.
	 * @return string Raw string, or empty when missing or non-scalar.
	 */
	private static function rowString( array $row, string $key ): string {
		$value = self::rowValue( $row, $key );

		if ( is_string( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		return '';
	}

	/**
	 * Normalise a link setting to its raw URL.
	 *
	 * The URL returns raw on purpose; validation is the consumer's job.
	 *
	 * @param mixed $link Link setting, URL string or array with a url key.
	 * @return string|null Trimmed URL, or null when empty or malformed.
	 */
	private static function linkUrl( mixed $link ): ?string {
		if ( is_string( $link ) ) {
			$url = trim( $link );

			return '' === $url ? null : $url;
		}

		if ( is_array( $link ) && isset( $link['url'] ) && is_string( $link['url'] ) ) {
			$url = trim( $link['url'] );

			return '' === $url ? null : $url;
		}

		return null;
	}

	/**
	 * Map a header_size value to a heading level, defaulting to h2.
	 *
	 * @param string $size Raw header_size value.
	 * @return int Heading level, 1 to 6.
	 */
	private static function headingLevel( string $size ): int {
		$size = strtolower( trim( $size ) );

		if ( 2 === strlen( $size ) && 'h' === $size[0] && '1' <= $size[1] && '6' >= $size[1] ) {
			return (int) $size[1];
		}

		return 2;
	}

	/**
	 * Attachment id from an image setting.
	 *
	 * @param mixed $image Image setting, id, URL string, or array.
	 * @return int Attachment id, or zero when unknown.
	 */
	private static function imageAttachmentId( mixed $image ): int {
		if ( is_array( $image ) && isset( $image['id'] ) && is_numeric( $image['id'] ) ) {
			return max( 0, (int) $image['id'] );
		}

		if ( is_int( $image ) || ( is_string( $image ) && is_numeric( $image ) ) ) {
			return max( 0, (int) $image );
		}

		return 0;
	}

	/**
	 * Source URL from an image setting.
	 *
	 * @param mixed $image Image setting, URL string or array.
	 * @return string URL, or empty when unknown.
	 */
	private static function imageSrc( mixed $image ): string {
		if ( is_string( $image ) ) {
			return trim( $image );
		}

		if ( is_array( $image ) && isset( $image['url'] ) && is_string( $image['url'] ) ) {
			return trim( $image['url'] );
		}

		return '';
	}

	/**
	 * Stored alt from an image setting array.
	 *
	 * @param mixed $image Image setting.
	 * @return string Raw stored alt, or empty when absent.
	 */
	private static function imageStoredAlt( mixed $image ): string {
		if ( is_array( $image ) && isset( $image['alt'] ) && is_string( $image['alt'] ) ) {
			return $image['alt'];
		}

		return '';
	}

	/**
	 * Resolve alt text, preferring the stored value then attachment meta.
	 *
	 * `_elementor_data` rarely stores alt text, so when an attachment id
	 * is known the `_wp_attachment_image_alt` meta is read instead.
	 *
	 * @param int    $attachmentId Attachment id, zero when unknown.
	 * @param string $storedAlt    Alt stored in the element data.
	 * @return string Alt text, possibly empty.
	 */
	private static function attachmentAlt( int $attachmentId, string $storedAlt ): string {
		$stored = self::cleanInline( $storedAlt );

		if ( '' !== $stored ) {
			return $stored;
		}

		if ( 0 >= $attachmentId || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}

		$meta = get_post_meta( $attachmentId, '_wp_attachment_image_alt', true );

		if ( ! is_string( $meta ) ) {
			return '';
		}

		return self::cleanInline( $meta );
	}

	/**
	 * Clean markup to plain text, mirroring TextStats conventions.
	 *
	 * Strips script and style content, turns breaks and block closes into
	 * newlines, removes remaining tags, decodes entities once, and
	 * collapses whitespace.
	 *
	 * @param string $raw Raw HTML or plain text.
	 * @return string Plain text.
	 */
	private static function cleanText( string $raw ): string {
		$text = (string) preg_replace( '/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $raw );
		$text = (string) preg_replace( '/<br\s*\/?>/i', "\n", $text );
		$text = (string) preg_replace( '/<\/(p|div|h[1-6]|li|blockquote|tr|section|article|header|footer)>/i', "\n", $text );
		$text = (string) preg_replace( '/<[^>]*>/', ' ', $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/[ \t\x0B\f\r]+/', ' ', $text );
		$text = (string) preg_replace( '/\n\s*\n+/', "\n", $text );

		return trim( $text );
	}

	/**
	 * Clean markup to single-line plain text for headings, links, and FAQ.
	 *
	 * @param string $raw Raw HTML or plain text.
	 * @return string Single-line plain text.
	 */
	private static function cleanInline( string $raw ): string {
		$clean = (string) preg_replace( '/\s+/u', ' ', self::cleanText( $raw ) );

		return trim( $clean );
	}

	/**
	 * Append cleaned text to the result, honouring the character cap.
	 *
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state Walker state, updated in place.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $clean Cleaned text.
	 * @return string Piece actually stored, possibly truncated, or empty.
	 */
	private static function appendText( array &$state, string $clean ): string {
		if ( '' === $clean ) {
			return '';
		}

		$remaining = self::MAX_TEXT_CHARS - $state['textChars'];

		if ( 0 >= $remaining ) {
			self::markTruncated( $state, 'text' );

			return '';
		}

		$piece = self::truncateChars( $clean, $remaining );

		if ( '' === $piece ) {
			return '';
		}

		if ( self::charLength( $piece ) < self::charLength( $clean ) ) {
			self::markTruncated( $state, 'text' );
		}

		$state['text'][]     = $piece;
		$state['textChars'] += self::charLength( $piece );

		return $piece;
	}

	/**
	 * Append a text block to text and HTML.
	 *
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state Walker state, updated in place.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $clean Cleaned text.
	 */
	private static function addText( array &$state, string $clean ): void {
		$piece = self::appendText( $state, $clean );

		if ( '' === $piece ) {
			return;
		}

		$state['html'][] = '<p>' . self::esc( $piece ) . '</p>';
	}

	/**
	 * Record a heading plus its text and HTML.
	 *
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state Walker state, updated in place.
	 * @param int                                                                                                                                                                                                                                                                                                                                                                                                                                      $level Heading level.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $clean Cleaned single-line heading text.
	 */
	private static function addHeading( array &$state, int $level, string $clean ): void {
		if ( '' === $clean ) {
			return;
		}

		$level               = max( 1, min( 6, $level ) );
		$state['headings'][] = [
			'level' => $level,
			'text'  => $clean,
		];

		$piece = self::appendText( $state, $clean );

		if ( '' === $piece ) {
			return;
		}

		$state['html'][] = '<h' . $level . '>' . self::esc( $piece ) . '</h' . $level . '>';
	}

	/**
	 * Record a link. Empty URLs are skipped; validation is the consumer's job.
	 *
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state Walker state, updated in place.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $url   Raw URL.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $text  Cleaned anchor text, possibly empty.
	 */
	private static function addLink( array &$state, string $url, string $text ): void {
		$url = trim( $url );

		if ( '' === $url ) {
			return;
		}

		if ( self::MAX_LINKS_IMAGES <= $state['linkImageCount'] ) {
			self::markTruncated( $state, 'links-images' );

			return;
		}

		$state['links'][] = [
			'url'  => $url,
			'text' => $text,
		];
		++$state['linkImageCount'];

		$state['html'][] = '<a href="' . self::esc( $url ) . '">' . self::esc( $text ) . '</a>';
	}

	/**
	 * Record an image.
	 *
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state        Walker state, updated in place.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $src          Image URL, possibly empty for id-only items.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $alt          Alt text, possibly empty.
	 * @param int                                                                                                                                                                                                                                                                                                                                                                                                                                      $attachmentId Attachment id, zero when unknown.
	 */
	private static function addImage( array &$state, string $src, string $alt, int $attachmentId ): void {
		if ( self::MAX_LINKS_IMAGES <= $state['linkImageCount'] ) {
			self::markTruncated( $state, 'links-images' );

			return;
		}

		$state['images'][] = [
			'src'           => $src,
			'alt'           => $alt,
			'attachment_id' => $attachmentId,
		];
		++$state['linkImageCount'];

		if ( '' !== $src || '' !== $alt ) {
			$state['html'][] = '<img src="' . self::esc( $src ) . '" alt="' . self::esc( $alt ) . '" />';
		}
	}

	/**
	 * Escape text for the normalised HTML fragment.
	 *
	 * @param string $text Plain text.
	 * @return string Escaped text.
	 */
	private static function esc( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Character length, multibyte aware when available.
	 *
	 * @param string $text Text.
	 * @return int Length in characters.
	 */
	private static function charLength( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $text, 'UTF-8' );
		}

		return strlen( $text );
	}

	/**
	 * Record which cap truncated the extraction.
	 *
	 * @param array{nodes: int, seen: array<string, true>, textChars: int, linkImageCount: int, html: array<int, string>, text: array<int, string>, headings: array<int, array{level: int, text: string}>, links: array<int, array{url: string, text: string}>, images: array<int, array{src: string, alt: string, attachment_id: int}>, faq: array<int, array{question: string, answer: string}>, shortcodeChars: int, truncated: array<int, string>} $state  Walker state, updated in place.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $reason Which cap was hit: depth, nodes, text or links-images.
	 */
	private static function markTruncated( array &$state, string $reason ): void {
		if ( ! in_array( $reason, $state['truncated'], true ) ) {
			$state['truncated'][] = $reason;
		}
	}

	/**
	 * Truncate text to a character budget.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum characters.
	 * @return string Truncated text.
	 */
	private static function truncateChars( string $text, int $max ): string {
		if ( 0 >= $max ) {
			return '';
		}

		if ( self::charLength( $text ) <= $max ) {
			return $text;
		}

		if ( function_exists( 'mb_substr' ) ) {
			return (string) mb_substr( $text, 0, $max, 'UTF-8' );
		}

		return substr( $text, 0, $max );
	}
}
