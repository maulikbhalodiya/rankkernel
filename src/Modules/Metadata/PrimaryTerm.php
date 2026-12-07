<?php
/**
 * Primary taxonomy term preferences.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * Explicit representative-term preferences, one term id per taxonomy.
 *
 * Storage is a single `_rankkernel_primary_terms` post meta map of
 * taxonomy slug to term id. The resolver never trusts the stored value:
 * it verifies post context, taxonomy eligibility, term existence,
 * taxonomy membership and actual assignment on every read, and falls
 * back to null when anything is missing or invalid. Callers keep their
 * existing default behavior whenever the resolver returns null.
 */
final class PrimaryTerm {
	/**
	 * Post meta key holding the taxonomy to term id map.
	 */
	public const META_KEY = '_rankkernel_primary_terms';

	/**
	 * Maximum stored taxonomy preferences per post.
	 */
	public const MAX_ENTRIES = 20;

	/**
	 * Per-request resolution cache, keyed by post id and taxonomy.
	 *
	 * @var array<string, array<string, mixed>|false>
	 */
	private static array $cache = [];

	/**
	 * Reset the per-request resolution cache, primarily for unit tests.
	 */
	public static function resetCache(): void {
		self::$cache = [];
	}

	/**
	 * Sanitize a candidate preference map.
	 *
	 * Keeps only well-formed taxonomy slugs mapped to positive term ids.
	 * Non-scalar values are rejected outright so crafted arrays can never
	 * coerce into a term id. Assignment is not checked here: terms may
	 * legitimately change after a save, and the resolver enforces
	 * assignment on every read.
	 *
	 * @param mixed $value Candidate value.
	 * @return array<string, int> Sanitized map.
	 */
	public static function sanitize( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return [];
		}

		$out      = [];
		$examined = 0;

		foreach ( $value as $taxonomy => $termId ) {
			// Legitimate maps hold a handful of entries. Bounding the
			// examined slice keeps oversized hostile payloads cheap.
			if ( ++$examined > 64 ) {
				break;
			}

			if ( ! is_string( $taxonomy ) || 1 !== preg_match( '/^[a-z0-9_\-]{1,32}$/', $taxonomy ) ) {
				continue;
			}

			if ( ! is_scalar( $termId ) ) {
				continue;
			}

			$id = (int) $termId;

			if ( $id <= 0 ) {
				continue;
			}

			$out[ $taxonomy ] = $id;

			if ( count( $out ) >= self::MAX_ENTRIES ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * REST schema for the preference map.
	 *
	 * @return array<string, mixed> Schema.
	 */
	public static function restSchema(): array {
		return [
			'type'                 => 'object',
			'additionalProperties' => [ 'type' => 'integer' ],
		];
	}

	/**
	 * Taxonomies eligible for an explicit primary term control.
	 *
	 * The mapped primary taxonomy comes first when it is usable, then the
	 * standard category when the post type supports it. Other taxonomies
	 * stay selectable through stored values and resolution, but get no
	 * dedicated control until a single-term consumer justifies one.
	 *
	 * @param string      $postType      Post type slug.
	 * @param string|null $mappedTaxonomy Mapped primary taxonomy slug, if any.
	 * @return array<int, array{slug: string, label: string}> Eligible taxonomies.
	 */
	public static function eligibleTaxonomies( string $postType, ?string $mappedTaxonomy = null ): array {
		if ( '' === $postType || ! function_exists( 'get_object_taxonomies' ) ) {
			return [];
		}

		$attached = get_object_taxonomies( $postType );

		if ( ! is_array( $attached ) ) {
			return [];
		}

		$slugs = [];

		if ( is_string( $mappedTaxonomy ) && '' !== $mappedTaxonomy && in_array( $mappedTaxonomy, $attached, true ) ) {
			$slugs[] = $mappedTaxonomy;
		}

		if ( in_array( 'category', $attached, true ) && ! in_array( 'category', $slugs, true ) ) {
			$slugs[] = 'category';
		}

		$out = [];

		foreach ( $slugs as $slug ) {
			if ( ! function_exists( 'get_taxonomy' ) ) {
				continue;
			}

			$tax = get_taxonomy( $slug );

			if ( ! is_object( $tax ) ) {
				continue;
			}

			$vars = get_object_vars( $tax );

			if ( empty( $vars['public'] ) ) {
				continue;
			}

			$label = $slug;

			if ( isset( $vars['labels'] ) && is_object( $vars['labels'] ) ) {
				$labelVars = get_object_vars( $vars['labels'] );

				if ( isset( $labelVars['singular_name'] ) && '' !== trim( (string) $labelVars['singular_name'] ) ) {
					$label = (string) $labelVars['singular_name'];
				}
			}

			if ( $slug === $label && isset( $vars['label'] ) && '' !== trim( (string) $vars['label'] ) ) {
				$label = (string) $vars['label'];
			}

			$out[] = [
				'slug'  => $slug,
				'label' => $label,
			];
		}

		return $out;
	}

	/**
	 * Resolve the validated primary term for a post in one taxonomy.
	 *
	 * Performs no database writes and never deletes stale preferences.
	 * Returns null whenever the preference is missing or invalid so the
	 * caller keeps its existing fallback.
	 *
	 * @param int    $postId   Post id.
	 * @param string $taxonomy Taxonomy slug.
	 * @return array{term_id: int, name: string, slug: string, taxonomy: string}|null Validated term, or null.
	 */
	public static function resolve( int $postId, string $taxonomy ): ?array {
		$key = $postId . ':' . $taxonomy;

		if ( array_key_exists( $key, self::$cache ) ) {
			$cached = self::$cache[ $key ];

			return is_array( $cached ) ? $cached : null;
		}

		$resolved = self::resolveUncached( $postId, $taxonomy );

		self::$cache[ $key ] = is_array( $resolved ) ? $resolved : false;

		return $resolved;
	}

	/**
	 * Resolve without consulting the per-request cache.
	 *
	 * @param int    $postId   Post id.
	 * @param string $taxonomy Taxonomy slug.
	 * @return array{term_id: int, name: string, slug: string, taxonomy: string}|null Validated term, or null.
	 */
	private static function resolveUncached( int $postId, string $taxonomy ): ?array {
		if ( $postId <= 0 || '' === $taxonomy ) {
			return null;
		}

		if ( ! function_exists( 'get_post' ) || ! function_exists( 'get_object_taxonomies' ) ) {
			return null;
		}

		$post = function_exists( 'get_post' ) ? get_post( $postId ) : null;

		if ( ! is_object( $post ) ) {
			return null;
		}

		$postVars = get_object_vars( $post );

		if ( ! isset( $postVars['post_type'] ) || '' === (string) $postVars['post_type'] ) {
			return null;
		}

		$postType = (string) $postVars['post_type'];
		$attached = get_object_taxonomies( $postType );

		if ( ! is_array( $attached ) || ! in_array( $taxonomy, $attached, true ) ) {
			return null;
		}

		if ( function_exists( 'get_taxonomy' ) ) {
			$tax = get_taxonomy( $taxonomy );

			if ( ! is_object( $tax ) ) {
				return null;
			}

			$taxVars = get_object_vars( $tax );

			if ( empty( $taxVars['public'] ) ) {
				return null;
			}
		}

		$prefs = function_exists( 'get_post_meta' ) ? get_post_meta( $postId, self::META_KEY, true ) : null;

		if ( ! is_array( $prefs ) || ! isset( $prefs[ $taxonomy ] ) ) {
			return null;
		}

		$termId = $prefs[ $taxonomy ];

		if ( ! is_scalar( $termId ) ) {
			return null;
		}

		$termId = (int) $termId;

		if ( $termId <= 0 ) {
			return null;
		}

		if ( ! function_exists( 'get_term' ) || ! function_exists( 'get_the_terms' ) ) {
			return null;
		}

		$term = get_term( $termId );

		if ( ! is_object( $term ) ) {
			return null;
		}

		$termVars = get_object_vars( $term );

		if ( ! isset( $termVars['term_id'] ) || (int) $termVars['term_id'] !== $termId ) {
			return null;
		}

		if ( ! isset( $termVars['taxonomy'] ) || (string) $termVars['taxonomy'] !== $taxonomy ) {
			return null;
		}

		$assigned = get_the_terms( $postId, $taxonomy );

		if ( ! is_array( $assigned ) ) {
			return null;
		}

		foreach ( $assigned as $candidate ) {
			if ( ! is_object( $candidate ) ) {
				continue;
			}

			$candidateVars = get_object_vars( $candidate );

			if ( isset( $candidateVars['term_id'] ) && (int) $candidateVars['term_id'] === $termId ) {
				return [
					'term_id'  => $termId,
					'name'     => isset( $termVars['name'] ) ? (string) $termVars['name'] : '',
					'slug'     => isset( $termVars['slug'] ) ? (string) $termVars['slug'] : '',
					'taxonomy' => $taxonomy,
				];
			}
		}

		return null;
	}
}
