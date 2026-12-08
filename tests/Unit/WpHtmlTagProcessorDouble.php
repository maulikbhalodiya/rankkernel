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
	 * Supports exactly the surface ImageRuntime uses: visiting every tag
	 * (including closers) or only img openers, reading and writing
	 * attributes, and returning updated HTML. Only tags that were
	 * actually modified are rebuilt, so untouched markup stays byte
	 * identical. It is not a full HTML parser; the real
	 * WP_HTML_Tag_Processor behaviour is verified separately against a
	 * live WordPress copy.
	 */
	class ImageRuntimeTagProcessorDouble {
		/**
		 * Parsed tokens in document order.
		 *
		 * @var array<int, array{html: string, tag: string, closer: bool, attrs: array<string, string|null>, self_close: bool, dirty: bool}>
		 */
		private array $tokens = [];

		/**
		 * Full original HTML.
		 *
		 * @var string
		 */
		private string $html;

		/**
		 * Current token index, -1 before the first next_tag call.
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
			$this->html   = $html;
			$this->tokens = self::parseTokens( $html );
		}

		/**
		 * Advance to the next matching tag.
		 *
		 * @param array<string, string|null>|null $query Optional tag_name and tag_closers query.
		 * @return bool True while another matching tag remains.
		 */
		public function next_tag( $query = null ): bool {
			$tagName = is_array( $query ) && isset( $query['tag_name'] ) ? strtolower( (string) $query['tag_name'] ) : null;
			$closers = is_array( $query ) && isset( $query['tag_closers'] ) && 'visit' === $query['tag_closers'];

			while ( true ) {
				++$this->position;

				if ( $this->position >= count( $this->tokens ) ) {
					return false;
				}

				$token = $this->tokens[ $this->position ];

				if ( null !== $tagName && $token['tag'] !== $tagName ) {
					continue;
				}

				if ( $token['closer'] && null !== $tagName && ! $closers ) {
					continue;
				}

				return true;
			}
		}

		/**
		 * Current tag name, uppercase like the real processor.
		 *
		 * @return string|null Tag name.
		 */
		public function get_tag(): ?string {
			return $this->tokens[ $this->position ]['tag'] ?? null;
		}

		/**
		 * Whether the current token is a closing tag.
		 *
		 * @return bool The result.
		 */
		public function is_tag_closer(): bool {
			return $this->tokens[ $this->position ]['closer'] ?? false;
		}

		/**
		 * Read an attribute, null when absent.
		 *
		 * @param string $name Attribute name.
		 * @return string|null Value, empty string for a valueless attribute.
		 */
		public function get_attribute( string $name ): ?string {
			$key = strtolower( $name );

			return $this->tokens[ $this->position ]['attrs'][ $key ] ?? null;
		}

		/**
		 * Write an attribute value.
		 *
		 * @param string $name  Attribute name.
		 * @param string $value Attribute value.
		 */
		public function set_attribute( string $name, string $value ): void {
			$this->tokens[ $this->position ]['attrs'][ strtolower( $name ) ] = $value;
			$this->tokens[ $this->position ]['dirty']                        = true;
		}

		/**
		 * Rebuild the HTML, replacing only modified tags.
		 *
		 * @return string Updated HTML.
		 */
		public function get_updated_html(): string {
			$offset = 0;
			$out    = '';

			foreach ( $this->tokens as $token ) {
				$pos = strpos( $this->html, $token['html'], $offset );

				if ( false === $pos ) {
					continue;
				}

				$out   .= substr( $this->html, $offset, $pos - $offset ) . ( $token['dirty'] ? self::buildTag( $token ) : $token['html'] );
				$offset = $pos + strlen( $token['html'] );
			}

			return $out . substr( $this->html, $offset );
		}

		/**
		 * Parse every tag token from an HTML chunk.
		 *
		 * @param string $html HTML chunk.
		 * @return array<int, array{html: string, tag: string, closer: bool, attrs: array<string, string|null>, self_close: bool, dirty: bool}> Tokens.
		 */
		private static function parseTokens( string $html ): array {
			preg_match_all( '#<(/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>#', $html, $matches, PREG_SET_ORDER );

			$tokens = [];

			foreach ( $matches as $match ) {
				$attrs    = [];
				$attrText = $match[3];

				preg_match_all( '/([a-zA-Z_:][a-zA-Z0-9:._-]*)(\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?/', $attrText, $attrMatches, PREG_SET_ORDER );

				foreach ( $attrMatches as $attr ) {
					$name = strtolower( $attr[1] );

					if ( ! isset( $attr[3] ) || '' === $attr[3] ) {
						$attrs[ $name ] = '';
						continue;
					}

					$attrs[ $name ] = trim( (string) $attr[3], '"\'' );
				}

				$tokens[] = [
					'html'       => $match[0],
					'tag'        => strtolower( $match[2] ),
					'closer'     => '/' === $match[1],
					'attrs'      => $attrs,
					'self_close' => str_ends_with( rtrim( $match[0] ), '/>' ),
					'dirty'      => false,
				];
			}

			return $tokens;
		}

		/**
		 * Rebuild one tag from its parsed form.
		 *
		 * @param array{html: string, tag: string, closer: bool, attrs: array<string, string|null>, self_close: bool, dirty: bool} $token Parsed token.
		 * @return string Rebuilt tag.
		 */
		private static function buildTag( array $token ): string {
			if ( $token['closer'] ) {
				return '</' . $token['tag'] . '>';
			}

			$out = '<' . $token['tag'];

			foreach ( $token['attrs'] as $name => $value ) {
				$out .= ' ' . $name . '="' . htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ) . '"';
			}

			return $out . ( $token['self_close'] ? ' />' : '>' );
		}
	}

	class_alias( ImageRuntimeTagProcessorDouble::class, 'WP_HTML_Tag_Processor' );
}
