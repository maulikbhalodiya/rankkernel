<?php
/**
 * Image token resolver.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\ImageSeo;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves %%image_*%% template tokens against explicit image context.
 *
 * Deliberately separate from TagsReplacer: image tokens resolve against
 * a specific attachment (plus optional explicit context values), never
 * against ambient request globals, so the same image renders the same
 * suggestion in every context it appears in.
 */
final class ImageTokens {
	/**
	 * Supported token names, in display order.
	 *
	 * @var string[]
	 */
	public const SUPPORTED = [
		'image_filename',
		'image_title',
		'post_title',
		'sitename',
	];

	/**
	 * Placeholder pattern.
	 *
	 * Deliberately wider than the supported list: every %%...%% run is
	 * matched, including uppercase, padded, hyphenated and multi-word
	 * forms, so a token can never survive rendering as literal text.
	 * Names are compared after trim and lowercase.
	 */
	private const TOKEN_PATTERN = '/%%([^%]*)%%/';

	/**
	 * Maximum resolved output length in characters.
	 */
	public const MAX_OUTPUT_LENGTH = 200;

	/**
	 * List unknown tokens found in a template.
	 *
	 * @param string $template Template to inspect.
	 * @return string[] Unknown token names found, in order, without duplicates.
	 */
	public static function unknownTokens( string $template ): array {
		if ( ! str_contains( $template, '%%' ) ) {
			return [];
		}

		preg_match_all( self::TOKEN_PATTERN, $template, $matches );

		$unknown = [];

		foreach ( $matches[1] as $token ) {
			$normalized = strtolower( trim( $token ) );

			if ( '' === $normalized ) {
				continue;
			}

			if ( ! in_array( $normalized, self::SUPPORTED, true ) && ! in_array( $normalized, $unknown, true ) ) {
				$unknown[] = $normalized;
			}
		}

		// A lone or unbalanced delimiter is malformed, not a token. It is
		// reported so save rejects it, and render() strips it rather than
		// letting it reach an attribute.
		$stripped = preg_replace( self::TOKEN_PATTERN, '', $template );

		if ( is_string( $stripped ) && str_contains( $stripped, '%%' ) ) {
			$unknown[] = '%%';
		}

		return $unknown;
	}

	/**
	 * Build the token value map for one image.
	 *
	 * Accepted context keys: filename (basename without extension),
	 * title, post_title, sitename. Missing or non-string values resolve
	 * to empty strings; unknown extra keys are ignored.
	 *
	 * @param array<string, mixed> $context Image and page context values.
	 * @return array<string, string> Token name => resolved value.
	 */
	public static function map( array $context ): array {
		$map = [];

		foreach ( self::SUPPORTED as $token ) {
			$map[ $token ] = '';
		}

		if ( isset( $context['filename'] ) && is_string( $context['filename'] ) ) {
			$map['image_filename'] = self::cleanFilename( $context['filename'] );
		}

		if ( isset( $context['title'] ) && is_string( $context['title'] ) ) {
			$map['image_title'] = self::meaningfulText( $context['title'] );
		}

		if ( isset( $context['post_title'] ) && is_string( $context['post_title'] ) ) {
			$map['post_title'] = self::cleanText( $context['post_title'] );
		}

		if ( isset( $context['sitename'] ) && is_string( $context['sitename'] ) ) {
			$map['sitename'] = self::cleanText( $context['sitename'] );
		}

		return $map;
	}

	/**
	 * Render a template against an image context map.
	 *
	 * Unknown tokens resolve to empty strings. The result is trimmed
	 * plain text, capped at MAX_OUTPUT_LENGTH characters.
	 *
	 * @param string               $template Template containing %%tokens%%.
	 * @param array<string, mixed> $context  Image and page context values.
	 * @return string Resolved text, possibly empty.
	 */
	public static function render( string $template, array $context ): string {
		if ( ! str_contains( $template, '%%' ) ) {
			return self::truncate( trim( $template ) );
		}

		$map = self::map( $context );

		$resolved = preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $matches ) use ( $map ): string {
				$token = strtolower( trim( $matches[1] ) );

				return $map[ $token ] ?? '';
			},
			$template
		);

		if ( ! is_string( $resolved ) ) {
			return '';
		}

		$resolved = (string) preg_replace( '/\s+/u', ' ', $resolved );

		// A literal separator next to an emptied token would dangle at
		// the edge (template "%%image_filename%% - %%sitename%%" with a
		// meaningless file name renders "- Example"). Strip separator
		// runs from both ends so the remaining text stands alone.
		$resolved = (string) preg_replace( '/^[\s\-–—|:,;]+/u', '', $resolved );
		$resolved = (string) preg_replace( '/[\s\-–—|:,;]+$/u', '', $resolved );

		return self::truncate( trim( $resolved ) );
	}

	/**
	 * Clean free text for use inside an attribute value.
	 *
	 * Strips tags, decodes entities once, collapses whitespace.
	 *
	 * @param string $text Raw text.
	 * @return string Cleaned text.
	 */
	public static function cleanText( string $text ): string {
		$clean = strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Plain text for alt attribute resolution, markup must not leak into the attribute.
		$clean = html_entity_decode( $clean, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean = (string) preg_replace( '/\s+/u', ' ', $clean );

		return trim( $clean );
	}

	/**
	 * Clean author-written image text, empty when meaningless.
	 *
	 * Attachment titles default to the file base name on upload, so a
	 * camera serial or hash stored as the title must not pass through
	 * as alt text. Page context values (post title, site name) never
	 * go through here; they are explicit template choices.
	 *
	 * @param string $text Raw text.
	 * @return string Cleaned text or empty string when meaningless.
	 */
	public static function meaningfulText( string $text ): string {
		$clean = self::cleanText( $text );

		if ( '' === $clean || self::looksMeaningless( $clean ) ) {
			return '';
		}

		return $clean;
	}

	/**
	 * Reduce a file path or URL to its bare stem.
	 *
	 * One helper for both the runtime (URL sources) and the bulk
	 * suggester (media paths), so the two can never drift. Query and
	 * fragment parts are dropped, directory parts are dropped, and an
	 * explicit extension is removed. A name that is only an extension,
	 * such as ".jpg", has no stem and returns empty.
	 *
	 * @param string $path File path or URL.
	 * @return string Stem, possibly empty.
	 */
	public static function fileStem( string $path ): string {
		$path  = (string) strtok( $path, '?#' );
		$slash = max( (int) strrpos( $path, '/' ), (int) strrpos( $path, '\\' ) );
		$base  = $slash > 0 ? substr( $path, $slash + 1 ) : $path;
		$dot   = strrpos( $base, '.' );

		if ( 0 === $dot ) {
			return '';
		}

		if ( false !== $dot ) {
			$base = substr( $base, 0, $dot );
		}

		return $base;
	}

	/**
	 * Clean an attachment filename into human-readable words.
	 *
	 * Percent-decoding, extension stripped, underscores and dashes become
	 * spaces. Returns an empty string when nothing meaningful remains.
	 *
	 * @param string $filename Basename with or without extension.
	 * @return string Cleaned words or empty string.
	 */
	public static function cleanFilename( string $filename ): string {
		$base = self::fileStem( rawurldecode( $filename ) );

		$base = str_replace( [ '_', '-' ], ' ', $base );
		$base = (string) preg_replace( '/\s+/u', ' ', $base );
		$base = trim( $base );

		if ( '' === $base ) {
			return '';
		}

		// Strip one explicit trailing dimension such as 300x200. Other
		// numeric tails are preserved as they may be meaningful.
		$words = explode( ' ', $base );

		if ( count( $words ) > 1 && 1 === preg_match( '/^\d+x\d+$/i', (string) end( $words ) ) ) {
			array_pop( $words );
			$base = implode( ' ', $words );
		}

		if ( '' === $base ) {
			return '';
		}

		if ( self::looksMeaningless( $base ) ) {
			return '';
		}

		return $base;
	}

	/**
	 * Whether a cleaned basename carries no usable meaning.
	 *
	 * Conservative by design: camera serials (IMG_20261207, DSC_0042),
	 * bare hashes, pure numbers and bare size suffixes are flagged, but
	 * real words containing numbers (product-ABC-123, api-v2) pass through.
	 * Only an explicit trailing WxH dimension is stripped; other numeric
	 * suffixes are preserved.
	 *
	 * @param string $base Cleaned basename without extension.
	 * @return bool True when the name should not be used as alt text.
	 */
	public static function looksMeaningless( string $base ): bool {
		$compact = (string) preg_replace( '/[\s\-_]/u', '', $base );

		if ( '' === $compact ) {
			return true;
		}

		// Explicit trailing dimension such as 300x200 or 300X200.
		$withoutSize = (string) preg_replace( '/\d+x\d+$/i', '', $compact );

		if ( '' === $withoutSize ) {
			return true;
		}

		// Camera serials: a short alpha prefix followed only by digits
		// (IMG20261207, DSC0042). The prefix is deliberately short so
		// real words ending in numbers (product-ABC-123) pass through.
		if ( 1 === preg_match( '/^[a-zA-Z]{2,5}\d{4,}$/', $withoutSize ) ) {
			return true;
		}

		// Bare hashes or pure numbers.
		if ( 1 === preg_match( '/^(?:[0-9a-f]{8,}|[0-9]+)$/i', $withoutSize ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Truncate resolved text to the output cap.
	 *
	 * @param string $text Resolved text.
	 * @return string Possibly truncated text.
	 */
	private static function truncate( string $text ): string {
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $text ) <= self::MAX_OUTPUT_LENGTH ) {
				return $text;
			}

			return (string) mb_substr( $text, 0, self::MAX_OUTPUT_LENGTH );
		}

		if ( strlen( $text ) <= self::MAX_OUTPUT_LENGTH ) {
			return $text;
		}

		return (string) substr( $text, 0, self::MAX_OUTPUT_LENGTH );
	}
}
