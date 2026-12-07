<?php
/**
 * Minimal Tag Processor double for Image SEO runtime unit tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
	/**
	 * Minimal Tag Processor double for runtime unit tests.
	 *
	 * Supports exactly the surface ImageRuntime uses: iterating img
	 * tags, reading and writing alt, title, src, class, role and
	 * aria-hidden attributes, and returning updated HTML. It is not
	 * a parser; the real WP_HTML_Tag_Processor behaviour is verified
	 * separately against a live WordPress copy.
	 */
	class ImageRuntimeTagProcessorDouble {
		/**
		 * Parsed tags.
		 *
		 * @var array<int, array{html: string, attrs: array<string, string|null>, self_close: bool}>
		 */
		private array $tags = [];

		/**
		 * Full original HTML.
		 *
		 * @var string
		 */
		private string $html;

		/**
		 * Current tag index, -1 before the first next_tag call.
		 *
		 * @var int
		 */
		private int $position = -1;

		/**
		 * Constructor.
		 *
		 * @param string $html HTML chunk to process.
		 */
		public function __construct( string $html ) {
			$this->html = $html;
			$this->tags = self::parseImgTags( $html );
		}

		/**
		 * Advance to the next img tag.
		 *
		 * @param array<string, string|null>|null $query Optional tag_name query.
		 * @return bool True while another img tag remains.
		 */
		public function next_tag( $query = null ): bool {
			if ( is_array( $query ) && isset( $query['tag_name'] ) && 'img' !== strtolower( (string) $query['tag_name'] ) ) {
				return false;
			}

			++$this->position;

			return $this->position < count( $this->tags );
		}

		/**
		 * Read an attribute, null when absent.
		 *
		 * @param string $name Attribute name.
		 * @return string|null Value or null.
		 */
		public function get_attribute( string $name ): ?string {
			$key = strtolower( $name );

			return $this->tags[ $this->position ]['attrs'][ $key ] ?? null;
		}

		/**
		 * Write an attribute value.
		 *
		 * @param string $name  Attribute name.
		 * @param string $value Attribute value.
		 */
		public function set_attribute( string $name, string $value ): void {
			$this->tags[ $this->position ]['attrs'][ strtolower( $name ) ] = $value;
		}

		/**
		 * Rebuild the HTML with updated tags.
		 *
		 * @return string Updated HTML.
		 */
		public function get_updated_html(): string {
			$offset = 0;
			$out    = '';

			foreach ( $this->tags as $tag ) {
				$pos = strpos( $this->html, $tag['html'], $offset );

				if ( false === $pos ) {
					continue;
				}

				$out   .= substr( $this->html, $offset, $pos - $offset ) . self::buildTag( $tag );
				$offset = $pos + strlen( $tag['html'] );
			}

			return $out . substr( $this->html, $offset );
		}

		/**
		 * Parse img tags from an HTML chunk.
		 *
		 * @param string $html HTML chunk.
		 * @return array<int, array{html: string, attrs: array<string, string|null>, self_close: bool}> Tags.
		 */
		private static function parseImgTags( string $html ): array {
			preg_match_all( '/<img\b[^>]*>/i', $html, $matches );

			$tags = [];

			foreach ( $matches[0] as $tagHtml ) {
				$attrs = [];

				preg_match_all( '/([a-zA-Z_:][a-zA-Z0-9:._-]*)(\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?/', $tagHtml, $attrMatches, PREG_SET_ORDER );

				foreach ( $attrMatches as $attr ) {
					$name = strtolower( $attr[1] );

					if ( 'img' === $name ) {
						continue;
					}

					if ( ! isset( $attr[3] ) || '' === $attr[3] ) {
						$attrs[ $name ] = '';
						continue;
					}

					$attrs[ $name ] = trim( (string) $attr[3], '"\'' );
				}

				$tags[] = [
					'html'       => $tagHtml,
					'attrs'      => $attrs,
					'self_close' => str_ends_with( rtrim( $tagHtml ), '/>' ),
				];
			}

			return $tags;
		}

		/**
		 * Rebuild one img tag from its parsed form.
		 *
		 * @param array{html: string, attrs: array<string, string|null>, self_close: bool} $tag Parsed tag.
		 * @return string Rebuilt tag.
		 */
		private static function buildTag( array $tag ): string {
			$out = '<img';

			foreach ( $tag['attrs'] as $name => $value ) {
				$out .= ' ' . $name . '="' . htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ) . '"';
			}

			return $out . ( $tag['self_close'] ? ' />' : '>' );
		}
	}

	class_alias( ImageRuntimeTagProcessorDouble::class, 'WP_HTML_Tag_Processor' );
}
