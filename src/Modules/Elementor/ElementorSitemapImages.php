<?php
/**
 * Elementor sitemap images, merge builder images into the image list.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Merges Elementor builder images into a sitemap image list.
 *
 * Consumes the rankkernel/sitemap/post_images seam: the existing image
 * list arrives first, Elementor images append, the merged list dedupes
 * and caps at 100 entries like the core provider. Library templates are
 * skipped, only validated URLs survive, and nothing is written.
 *
 * The core PostsProvider applies no per-post image filter today, so this
 * filter is the public seam the sitemap image pipeline adopts; the merge
 * itself is the unit under test until the pipeline applies it.
 */
final class ElementorSitemapImages {
	/**
	 * Image merge filter name.
	 */
	public const FILTER = 'rankkernel/sitemap/post_images';

	/**
	 * Maximum images per URL, matching the core provider cap.
	 */
	public const MAX_IMAGES = 100;

	/**
	 * Register the image merge filter.
	 */
	public function register(): void {
		if ( ! ElementorModule::isElementorActive() ) {
			return;
		}

		add_filter( self::FILTER, [ $this, 'merge' ], 10, 2 );
	}

	/**
	 * Merge Elementor images into an existing image list.
	 *
	 * @param mixed $images Existing image URLs.
	 * @param mixed $postId Post id.
	 * @return string[] Merged, deduplicated, capped image URLs.
	 */
	public function merge( mixed $images, mixed $postId ): array {
		$postId = is_numeric( $postId ) ? (int) $postId : 0;

		$existing = is_array( $images ) ? array_values( $images ) : [];

		if ( $postId <= 0 ) {
			return $this->finalize( $existing );
		}

		if ( function_exists( 'get_post_type' ) && 'elementor_library' === (string) get_post_type( $postId ) ) {
			return $this->finalize( $existing );
		}

		if ( ! ElementorSaveBridge::isBuiltWithElementor( $postId ) && ! $this->hasElementorData( $postId ) ) {
			return $this->finalize( $existing );
		}

		foreach ( $this->extractImages( $postId ) as $url ) {
			$existing[] = $url;
		}

		return $this->finalize( $existing );
	}

	/**
	 * Extract validated Elementor image URLs for a post.
	 *
	 * Uses ElementorContent::extract()['images'] rows, preferring the
	 * stored src and resolving the attachment id when the src is empty.
	 * Falls back to parsing the _elementor_data document when that class
	 * is unavailable.
	 *
	 * @param int $postId Post id.
	 * @return string[] Validated image URLs.
	 */
	public function extractImages( int $postId ): array {
		if ( ! class_exists( '\RankKernel\Modules\Elementor\ElementorContent' ) ) {
			return $this->extractFromDocumentData( $postId );
		}

		$out = [];

		foreach ( ElementorContent::extract( $postId )['images'] as $image ) {
			$clean = $this->imageRowUrl( $image );

			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}

		return $out;
	}

	/**
	 * Resolve one ElementorContent image row to a validated URL.
	 *
	 * Rows carry src, alt and attachment_id. The src wins; an empty src
	 * with a known attachment id resolves through
	 * wp_get_attachment_url().
	 *
	 * @param array{src: string, alt: string, attachment_id: int} $image Image row.
	 * @return string Validated URL, empty when unresolvable.
	 */
	private function imageRowUrl( array $image ): string {
		$src = $this->validateUrl( $image['src'] );

		if ( '' !== $src ) {
			return $src;
		}

		$id = $image['attachment_id'];

		if ( $id <= 0 || ! function_exists( 'wp_get_attachment_url' ) ) {
			return '';
		}

		$url = wp_get_attachment_url( $id );

		return is_string( $url ) ? $this->validateUrl( $url ) : '';
	}

	/**
	 * Whether the post holds Elementor document data.
	 *
	 * @param int $postId Post id.
	 * @return bool The result.
	 */
	private function hasElementorData( int $postId ): bool {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return false;
		}

		$raw = get_post_meta( $postId, '_elementor_data', true );

		return is_string( $raw ) ? '' !== trim( $raw ) : ! empty( $raw );
	}

	/**
	 * Parse image URLs from the _elementor_data document.
	 *
	 * Attachment ids resolve through wp_get_attachment_url, raw URL
	 * strings validate directly. Reads only, never writes.
	 *
	 * @param int $postId Post id.
	 * @return string[] Validated image URLs.
	 */
	private function extractFromDocumentData( int $postId ): array {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return [];
		}

		$raw = get_post_meta( $postId, '_elementor_data', true );

		if ( is_array( $raw ) ) {
			$data = $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$decoded = json_decode( $raw, true );

			if ( ! is_array( $decoded ) ) {
				return [];
			}

			$data = $decoded;
		} else {
			return [];
		}

		$out = [];

		$this->walkImageNodes( $data, $out );

		return $out;
	}

	/**
	 * Walk document nodes collecting image URLs.
	 *
	 * @param mixed    $node Current node.
	 * @param string[] $out  Collected URLs.
	 */
	private function walkImageNodes( mixed $node, array &$out ): void {
		if ( ! is_array( $node ) ) {
			return;
		}

		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) && isset( $value['url'] ) && is_string( $value['url'] ) ) {
				$kind = is_string( $key ) ? strtolower( $key ) : '';

				if ( str_contains( $kind, 'image' ) || str_contains( $kind, 'background' ) || str_contains( $kind, 'gallery' ) ) {
					$clean = $this->validateUrl( $value['url'] );

					if ( '' !== $clean ) {
						$out[] = $clean;
					}
				}
			}

			if ( is_string( $key ) && 'id' === strtolower( $key ) && is_numeric( $value ) && (int) $value > 0 ) {
				$url = function_exists( 'wp_get_attachment_url' ) ? wp_get_attachment_url( (int) $value ) : false;

				if ( is_string( $url ) ) {
					$clean = $this->validateUrl( $url );

					if ( '' !== $clean ) {
						$out[] = $clean;
					}
				}
			}

			if ( is_array( $value ) ) {
				$this->walkImageNodes( $value, $out );
			}
		}
	}

	/**
	 * Validate one image URL candidate.
	 *
	 * Skips data URIs and external hosts stay out, mirroring the core
	 * provider: root-relative sources resolve against home, everything
	 * else must parse with a host.
	 *
	 * @param mixed $url Candidate URL.
	 * @return string Validated URL, empty when invalid.
	 */
	private function validateUrl( mixed $url ): string {
		if ( ! is_string( $url ) ) {
			return '';
		}

		$src = trim( $url );

		if ( '' === $src || str_starts_with( $src, 'data:' ) ) {
			return '';
		}

		if ( function_exists( 'esc_url_raw' ) ) {
			$src = esc_url_raw( $src );

			if ( '' === $src ) {
				return '';
			}
		}

		if ( str_starts_with( $src, '/' ) && ! str_starts_with( $src, '//' ) ) {
			$home = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';

			if ( '' === $home ) {
				return '';
			}

			return rtrim( $home, '/' ) . $src;
		}

		return $src;
	}

	/**
	 * Deduplicate preserving order and cap at MAX_IMAGES.
	 *
	 * @param mixed[] $images Candidate list.
	 * @return string[] Final list.
	 */
	private function finalize( array $images ): array {
		$seen = [];
		$out  = [];

		foreach ( $images as $candidate ) {
			if ( ! is_string( $candidate ) || '' === trim( $candidate ) ) {
				continue;
			}

			$clean = $this->validateUrl( $candidate );

			if ( '' === $clean || isset( $seen[ $clean ] ) ) {
				continue;
			}

			$seen[ $clean ] = true;
			$out[]          = $clean;

			if ( count( $out ) >= self::MAX_IMAGES ) {
				break;
			}
		}

		return $out;
	}
}
