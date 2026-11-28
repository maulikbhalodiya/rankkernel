<?php
/**
 * Request context, built once per request.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Metadata;

defined( 'ABSPATH' ) || exit;

use RankKernel\Settings\SettingsStore;
use WP_Query;

/**
 * Immutable request context for metadata resolution.
 *
 * Built ONCE per request; memoizes the single meta read and hash.
 * Never mutates globals; no wp_reset_query().
 */
final class Context {
	/**
	 * Cached meta payload (null = not yet loaded).
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $metaCache = null;

	/**
	 * Cached hash.
	 *
	 * @var string|null
	 */
	private ?string $hashCache = null;

	/**
	 * Cached queried type string (null = not yet computed).
	 *
	 * @var string|null
	 */
	private ?string $queriedTypeCache = null;

	/**
	 * Cached queried object ID (null = not yet computed).
	 *
	 * @var int|null
	 */
	private ?int $queriedIdCache = null;

	/**
	 * Cached singular flag (null = not yet computed).
	 *
	 * @var bool|null
	 */
	private ?bool $isSingularCache = null;

	/**
	 * Memoized resolved templates by (hash|field).
	 *
	 * @var array<string, string>
	 */
	private array $resolvedMemo = [];

	/**
	 * Memoized title result (null = not yet computed).
	 *
	 * @var string|null
	 */
	private ?string $titleCache = null;

	/**
	 * Whether title() has been computed.
	 *
	 * @var bool
	 */
	private bool $titleComputed = false;

	/**
	 * Memoized excerpt result (null = not yet computed).
	 *
	 * @var string|null
	 */
	private ?string $excerptCache = null;

	/**
	 * Whether excerpt() has been computed.
	 *
	 * @var bool
	 */
	private bool $excerptComputed = false;

	/**
	 * Memoized permalink result (null = not yet computed).
	 *
	 * @var string|null
	 */
	private ?string $permalinkCache = null;

	/**
	 * Whether permalink() has been computed.
	 *
	 * @var bool
	 */
	private bool $permalinkComputed = false;

	/**
	 * Tags replacer for resolved() delegation.
	 *
	 * @var TagsReplacer
	 */
	private TagsReplacer $replacer;

	/**
	 * Constructor.
	 *
	 * @param WP_Query          $query    Current WP_Query.
	 * @param SettingsStore     $settings Settings store.
	 * @param TagsReplacer|null $replacer Optional replacer (for injection / tests).
	 */
	public function __construct(
		private readonly WP_Query $query,
		private readonly SettingsStore $settings,
		?TagsReplacer $replacer = null
	) {
		$this->replacer = $replacer ?? new TagsReplacer();
	}

	/**
	 * Cheap stable key for memoization (md5 of type|id|paged).
	 *
	 * @return string The result.
	 */
	public function hash(): string {
		if ( null !== $this->hashCache ) {
			return $this->hashCache;
		}

		$type  = $this->queriedType();
		$id    = $this->queriedId();
		$paged = (string) $this->paged();

		$this->hashCache = md5( $type . '|' . (string) $id . '|' . $paged );

		return $this->hashCache;
	}

	/**
	 * Get merged meta payload (ONE get_post_meta / get_term_meta per request, memoized).
	 *
	 * @return array<string, mixed>
	 */
	public function meta(): array {
		if ( null !== $this->metaCache ) {
			return $this->metaCache;
		}

		$type = $this->queriedType();
		$id   = $this->queriedId();
		$raw  = null;

		if ( 'post' === $type && $id > 0 ) {
			$raw = get_post_meta( $id, '_rankkernel_meta_data', true );
		} elseif ( 'term' === $type && $id > 0 ) {
			$raw = get_term_meta( $id, '_rankkernel_term_data', true );
		}

		// Merge over defaults via sanitize (fills missing keys, sanitizes).
		// Legacy JSON or serialized rows are string shaped, decode them
		// before sanitize so a stored row is never silently dropped.
		$this->metaCache = MetaPayload::sanitize( MetaPayload::decodeMetaValue( $raw ) );

		return $this->metaCache;
	}

	/**
	 * Resolve a template via TagsReplacer, memoized by (hash|field).
	 *
	 * @param string $field    Field key for memoization.
	 * @param string $template Template containing %%tokens%%.
	 * @return string Resolved template.
	 */
	public function resolved( string $field, string $template ): string {
		$key = $this->hash() . '|' . $field;

		if ( array_key_exists( $key, $this->resolvedMemo ) ) {
			return $this->resolvedMemo[ $key ];
		}

		$result = $this->replacer->replace( $this, $template, $field );

		$this->resolvedMemo[ $key ] = $result;

		return $result;
	}

	/**
	 * Whether the current query is singular.
	 *
	 * Performance optimization: memoizes singular state within the Context instance
	 * to eliminate repeated calls to WP_Query::is_singular() during tag and schema rendering.
	 *
	 * @return bool The result.
	 */
	public function isSingular(): bool {
		if ( null !== $this->isSingularCache ) {
			return $this->isSingularCache;
		}

		if ( is_callable( [ $this->query, 'is_singular' ] ) ) {
			$this->isSingularCache = (bool) $this->query->is_singular();

			return $this->isSingularCache;
		}

		$this->isSingularCache = false;

		return false;
	}

	/**
	 * Queried object ID.
	 *
	 * Performance optimization: memoizes queried object ID within the Context instance
	 * to eliminate repeated WP_Query or global get_queried_object_id() calls across tags.
	 *
	 * @return int The result.
	 */
	public function queriedId(): int {
		if ( null !== $this->queriedIdCache ) {
			return $this->queriedIdCache;
		}

		if ( is_callable( [ $this->query, 'get_queried_object_id' ] ) ) {
			$id = $this->query->get_queried_object_id();

			if ( is_int( $id ) ) {
				$this->queriedIdCache = $id;

				return $id;
			}

			if ( is_numeric( $id ) ) {
				$this->queriedIdCache = (int) $id;

				return $this->queriedIdCache;
			}
		}

		// Fallback to global.
		if ( function_exists( 'get_queried_object_id' ) ) {
			$this->queriedIdCache = (int) get_queried_object_id();

			return $this->queriedIdCache;
		}

		$this->queriedIdCache = 0;

		return 0;
	}

	/**
	 * Queried type: 'post'|'term'|'home'|'search'|'404'|'feed'|'archive'|'preview'|...
	 *
	 * Performance optimization: memoizes queried type within the Context instance
	 * to avoid evaluating 12+ WP_Query conditional checks on every metadata lookup.
	 *
	 * @return string The result.
	 */
	public function queriedType(): string {
		if ( null !== $this->queriedTypeCache ) {
			return $this->queriedTypeCache;
		}

		// Previews are not indexable URLs, treat as dedicated type.
		if ( function_exists( 'is_preview' ) && is_preview() ) {
			$this->queriedTypeCache = 'preview';

			return 'preview';
		}

		// Query preview check, tolerant of Mockery mocks without expectation.
		try {
			if ( is_callable( [ $this->query, 'is_preview' ] ) && $this->query->is_preview() ) {
				$this->queriedTypeCache = 'preview';

				return 'preview';
			}
		} catch ( \Throwable $e ) {
			// Mock without expectation, treat as not preview.
			unset( $e );
		}

		// Check feed first, is_feed may be true alongside other conditionals.
		if ( is_callable( [ $this->query, 'is_feed' ] ) && $this->query->is_feed() ) {
			$this->queriedTypeCache = 'feed';

			return 'feed';
		}

		if ( function_exists( 'is_feed' ) && is_feed() ) {
			$this->queriedTypeCache = 'feed';

			return 'feed';
		}

		if ( is_callable( [ $this->query, 'is_search' ] ) && $this->query->is_search() ) {
			$this->queriedTypeCache = 'search';

			return 'search';
		}

		if ( is_callable( [ $this->query, 'is_404' ] ) && $this->query->is_404() ) {
			$this->queriedTypeCache = '404';

			return '404';
		}

		if ( is_callable( [ $this->query, 'is_home' ] ) && $this->query->is_home() ) {
			$this->queriedTypeCache = 'home';

			return 'home';
		}

		if ( is_callable( [ $this->query, 'is_front_page' ] ) && $this->query->is_front_page() ) {
			$this->queriedTypeCache = 'home';

			return 'home';
		}

		if ( $this->isSingular() ) {
			$this->queriedTypeCache = 'post';

			return 'post';
		}

		if ( is_callable( [ $this->query, 'is_category' ] ) && $this->query->is_category() ) {
			$this->queriedTypeCache = 'term';

			return 'term';
		}
		if ( is_callable( [ $this->query, 'is_tag' ] ) && $this->query->is_tag() ) {
			$this->queriedTypeCache = 'term';

			return 'term';
		}

		if ( is_callable( [ $this->query, 'is_tax' ] ) && $this->query->is_tax() ) {
			$this->queriedTypeCache = 'term';

			return 'term';
		}

		if ( is_callable( [ $this->query, 'is_archive' ] ) && $this->query->is_archive() ) {
			$this->queriedTypeCache = 'archive';

			return 'archive';
		}

		$this->queriedTypeCache = 'home';

		return 'home';
	}

	/**
	 * Current pagination page number, zero when the request is not paginated.
	 *
	 * Both the global get_query_var() value and the injected query's paged
	 * value are considered. Each is cast and bounded to zero or greater and
	 * the larger one wins, so a low global value cannot mask a higher query
	 * value. This preserves the old paginated() fallback where either source
	 * above 1 marked the request as paginated. Singular page and comment
	 * pagination are deliberately not handled here.
	 *
	 * @return int The result.
	 */
	public function paged(): int {
		$paged = 0;

		if ( function_exists( 'get_query_var' ) ) {
			$paged = max( 0, (int) get_query_var( 'paged', 0 ) );
		}

		if ( is_callable( [ $this->query, 'get' ] ) ) {
			$paged = max( $paged, 0, (int) $this->query->get( 'paged' ) );
		}

		return $paged;
	}

	/**
	 * Whether the current page is paginated (paged > 1).
	 *
	 * @return bool The result.
	 */
	public function paginated(): bool {
		return $this->paged() > 1;
	}

	/**
	 * Whether this request is the real posts index, not a static front page.
	 *
	 * A latest-posts home and a separately configured posts page both report
	 * is_home() true on the main query. A static front page reports
	 * is_front_page() true with is_home() false, so it is excluded here even
	 * though queriedType() also models it as 'home'.
	 *
	 * @return bool The result.
	 */
	public function isPostsIndex(): bool {
		if ( is_callable( [ $this->query, 'is_home' ] ) ) {
			try {
				return (bool) $this->query->is_home();
			} catch ( \Throwable $e ) {
				// Mock without expectation, fall through to the global.
				unset( $e );
			}
		}

		if ( function_exists( 'is_home' ) ) {
			return (bool) is_home();
		}

		return false;
	}

	/**
	 * Trimmed excerpt (max ~160 chars, word-boundary, wp_strip_all_tags).
	 *
	 * Memoized within the Context instance.
	 *
	 * @return string The result.
	 */
	public function excerpt(): string {
		if ( $this->excerptComputed ) {
			return $this->excerptCache ?? '';
		}

		$result = $this->computeExcerpt();

		$this->excerptCache    = $result;
		$this->excerptComputed = true;

		return $result;
	}

	/**
	 * Compute trimmed excerpt.
	 *
	 * @return string The result.
	 */
	private function computeExcerpt(): string {
		if ( 'post' !== $this->queriedType() ) {
			return '';
		}

		$id      = $this->queriedId();
		$excerpt = '';

		if ( $id > 0 ) {
			if ( function_exists( 'get_the_excerpt' ) ) {
				$raw = get_the_excerpt( $id );

				if ( is_string( $raw ) ) {
					$excerpt = $raw;
				}
			}

			if ( '' === $excerpt && function_exists( 'get_post_field' ) ) {
				$field = get_post_field( 'post_excerpt', $id );

				if ( is_string( $field ) && '' !== $field ) {
					$excerpt = $field;
				}
			}

			if ( '' === $excerpt && function_exists( 'get_post_field' ) ) {
				$content = get_post_field( 'post_content', $id );

				if ( is_string( $content ) && '' !== $content ) {
					$excerpt = $content;
				}
			}
		}

		if ( '' === $excerpt ) {
			return '';
		}

		if ( function_exists( 'wp_strip_all_tags' ) ) {
			$excerpt = wp_strip_all_tags( $excerpt );
		} else {
			$excerpt = strip_tags( $excerpt ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- strip_tags fallback preserves inner text where wp_kses_post and wp_strip_all_tags are unavailable, matching the MetaPayload fallback.
		}

		$excerpt = trim( preg_replace( '/\s+/', ' ', $excerpt ) ?? $excerpt );

		if ( '' === $excerpt ) {
			return '';
		}

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $excerpt ) <= 160 ) {
				return $excerpt;
			}

			$trimmed   = mb_substr( $excerpt, 0, 160 );
			$lastSpace = mb_strrpos( $trimmed, ' ' );

			if ( false !== $lastSpace && $lastSpace > 100 ) {
				$trimmed = mb_substr( $trimmed, 0, (int) $lastSpace );
			}

			return trim( $trimmed );
		}

		if ( strlen( $excerpt ) <= 160 ) {
			return $excerpt;
		}

		$trimmed   = substr( $excerpt, 0, 160 );
		$lastSpace = strrpos( $trimmed, ' ' );

		if ( false !== $lastSpace && $lastSpace > 100 ) {
			$trimmed = substr( $trimmed, 0, $lastSpace );
		}

		return trim( $trimmed );
	}

	/**
	 * Queried object for the current request, term or author on archives.
	 *
	 * Uses the query object first and the global accessor as a fallback,
	 * both guarded exactly like the rest of this class so mocks without
	 * the method never fatal.
	 *
	 * @return object|null The result.
	 */
	public function queriedObject(): ?object {
		if ( is_callable( [ $this->query, 'get_queried_object' ] ) ) {
			try {
				$obj = $this->query->get_queried_object();

				if ( is_object( $obj ) ) {
					return $obj;
				}
			} catch ( \Throwable $e ) {
				// Mock without expectation, fall through to the global.
				unset( $e );
			}
		}

		if ( function_exists( 'get_queried_object' ) ) {
			try {
				$obj = get_queried_object();

				if ( is_object( $obj ) ) {
					return $obj;
				}
			} catch ( \Throwable $e ) {
				// Global accessor unavailable in this test context.
				unset( $e );
			}
		}

		return null;
	}

	/**
	 * Whether the current query is an author archive.
	 *
	 * Author archives are typed 'archive' by queriedType(), so they are
	 * detected explicitly here through is_author() on the query or global.
	 * Non archive requests return early so they never touch the author
	 * conditional.
	 *
	 * @return bool The result.
	 */
	public function isAuthorArchive(): bool {
		if ( 'archive' !== $this->queriedType() ) {
			return false;
		}

		if ( is_callable( [ $this->query, 'is_author' ] ) ) {
			try {
				if ( $this->query->is_author() ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				// Mock without expectation, fall through to the global.
				unset( $e );
			}
		}

		if ( function_exists( 'is_author' ) ) {
			return (bool) is_author();
		}

		return false;
	}

	/**
	 * Name of the queried term on a term archive.
	 *
	 * Reads the queried object's name first, then falls back to the term id.
	 *
	 * @return string The result.
	 */
	public function termName(): string {
		$obj = $this->queriedObject();

		if ( is_object( $obj ) && isset( $obj->name ) && is_string( $obj->name ) && '' !== $obj->name ) {
			return $obj->name;
		}

		if ( function_exists( 'single_term_title' ) ) {
			try {
				$title = single_term_title( '', false );

				if ( is_string( $title ) && '' !== $title ) {
					return $title;
				}
			} catch ( \Throwable $e ) {
				// Term title helper unavailable in this test context.
				unset( $e );
			}
		}

		$id = $this->queriedId();

		if ( $id > 0 && function_exists( 'get_term_field' ) ) {
			try {
				$name = get_term_field( 'name', $id );

				if ( is_string( $name ) && '' !== $name ) {
					return $name;
				}
			} catch ( \Throwable $e ) {
				// Term field helper unavailable in this test context.
				unset( $e );
			}
		}

		return '';
	}

	/**
	 * Display name of the queried author on an author archive.
	 *
	 * Reads the author id from the queried object, falls back to the
	 * queried id, then resolves the display name, then get_the_author.
	 *
	 * @return string The result.
	 */
	public function authorDisplayName(): string {
		$authorId = 0;
		$obj      = $this->queriedObject();

		if ( is_object( $obj ) ) {
			if ( isset( $obj->ID ) && is_numeric( $obj->ID ) ) {
				$authorId = (int) $obj->ID;
			} elseif (
				isset( $obj->data )
				&& is_object( $obj->data )
				&& isset( $obj->data->ID )
				&& is_numeric( $obj->data->ID )
			) {
				$authorId = (int) $obj->data->ID;
			}
		}

		if ( $authorId <= 0 ) {
			$authorId = $this->queriedId();
		}

		if ( $authorId > 0 && function_exists( 'get_the_author_meta' ) ) {
			$name = get_the_author_meta( 'display_name', $authorId );

			if ( is_string( $name ) && '' !== $name ) {
				return $name;
			}
		}

		if ( function_exists( 'get_the_author' ) ) {
			$author = get_the_author();

			if ( is_string( $author ) ) {
				return $author;
			}
		}

		return '';
	}

	/**
	 * Title for the queried object.
	 *
	 * Memoized within the Context instance.
	 *
	 * @return string The result.
	 */
	public function title(): string {
		if ( $this->titleComputed ) {
			return $this->titleCache ?? '';
		}

		$result = $this->computeTitle();

		$this->titleCache    = $result;
		$this->titleComputed = true;

		return $result;
	}

	/**
	 * Compute title for the queried object.
	 *
	 * @return string The result.
	 */
	private function computeTitle(): string {
		// The front page and posts index carry no page title of their own:
		// the CMS page title ("Home") was never written as a headline, so it
		// resolves to nothing and the template falls back to the site name
		// instead of printing "Home".
		if ( 'home' === $this->queriedType() ) {
			return '';
		}

		if ( 'archive' === $this->queriedType() ) {
			$archiveTitle = $this->archiveTitle();

			if ( '' !== $archiveTitle ) {
				return $archiveTitle;
			}
		}

		if ( 'term' === $this->queriedType() ) {
			$term = $this->termName();

			if ( '' !== $term ) {
				return $term;
			}
		}

		if ( $this->isAuthorArchive() ) {
			$author = $this->authorDisplayName();

			if ( '' !== $author ) {
				return $author;
			}
		}

		$id = $this->queriedId();

		if ( $id > 0 && function_exists( 'get_the_title' ) ) {
			$t = get_the_title( $id );

			if ( is_string( $t ) && '' !== $t ) {
				return $t;
			}
		}

		if ( function_exists( 'single_post_title' ) ) {
			$t = single_post_title( '', false );

			if ( is_string( $t ) && '' !== $t ) {
				return $t;
			}
		}

		return '';
	}

	/**
	 * Title for a post type or date archive.
	 *
	 * Mirrors TrailBuilder::cptArchiveItem()'s label chain (labels name, then
	 * label, then the post type slug) without coupling metadata output to the
	 * breadcrumbs module. Date archives fall back to the core archive title.
	 *
	 * @return string Archive title, empty when none resolves.
	 */
	private function archiveTitle(): string {
		if ( is_callable( [ $this->query, 'is_post_type_archive' ] ) && $this->query->is_post_type_archive() ) {
			$postType = null;

			if ( is_callable( [ $this->query, 'get' ] ) ) {
				$postType = $this->query->get( 'post_type' );
			}

			if ( is_string( $postType ) && '' !== $postType && function_exists( 'get_post_type_object' ) ) {
				$object = get_post_type_object( $postType );

				if ( is_object( $object ) && is_object( $object->labels ) ) {
					$vars  = (array) $object->labels;
					$name  = isset( $vars['name'] ) ? trim( (string) $vars['name'] ) : '';
					$label = trim( (string) $object->label );

					if ( '' !== $name ) {
						return $name;
					}

					if ( '' !== $label ) {
						return $label;
					}

					return $postType;
				}
			}
		}

		if ( function_exists( 'get_the_archive_title' ) ) {
			$title = get_the_archive_title();

			if ( is_string( $title ) && '' !== trim( $title ) ) {
				return trim( $title );
			}
		}

		return '';
	}

	/**
	 * Site name.
	 *
	 * @return string The result.
	 */
	public function siteName(): string {
		if ( function_exists( 'get_bloginfo' ) ) {
			return (string) get_bloginfo( 'name' );
		}

		return '';
	}

	/**
	 * Separator from settings.
	 *
	 * @return string The result.
	 */
	public function separator(): string {
		$sep = $this->settings->get( 'separator', '–' );

		return is_string( $sep ) ? $sep : '–';
	}

	/**
	 * Permalink / term link / home URL for the current context.
	 *
	 * Memoized within the Context instance.
	 *
	 * @return string The result.
	 */
	public function permalink(): string {
		if ( $this->permalinkComputed ) {
			return $this->permalinkCache ?? '';
		}

		$result = $this->computePermalink();

		$this->permalinkCache    = $result;
		$this->permalinkComputed = true;

		return $result;
	}

	/**
	 * Compute permalink.
	 *
	 * @return string The result.
	 */
	private function computePermalink(): string {
		$type = $this->queriedType();
		$id   = $this->queriedId();

		if ( 'post' === $type && $id > 0 && function_exists( 'get_permalink' ) ) {
			$url = get_permalink( $id );

			return is_string( $url ) ? $url : '';
		}

		if ( 'term' === $type && $id > 0 && function_exists( 'get_term_link' ) ) {
			$url = get_term_link( $id );

			if ( is_string( $url ) ) {
				return $url;
			}

			return '';
		}

		if ( 'archive' === $type ) {
			// Author archive.
			if (
				is_callable( [ $this->query, 'is_author' ] )
				&& $this->query->is_author()
				&& function_exists( 'get_author_posts_url' )
			) {
				$authorId = $id;

				if ( $authorId <= 0 && is_callable( [ $this->query, 'get_queried_object' ] ) ) {
					$obj = $this->query->get_queried_object();

					if ( is_object( $obj ) && isset( $obj->ID ) && is_numeric( $obj->ID ) ) {
						$authorId = (int) $obj->ID;
					} elseif ( is_object( $obj ) && isset( $obj->data ) && is_object( $obj->data ) && isset( $obj->data->ID ) ) {
						$authorId = (int) $obj->data->ID;
					}
				}

				if ( $authorId > 0 ) {
					$url = get_author_posts_url( $authorId );

					if ( is_string( $url ) && '' !== $url ) {
						return $url;
					}
				}

				return '';
			}

			// Date archives.
			if ( is_callable( [ $this->query, 'is_date' ] ) && $this->query->is_date() ) {
				$year  = 0;
				$month = 0;
				$day   = 0;

				if ( function_exists( 'get_query_var' ) ) {
					$year  = (int) get_query_var( 'year' );
					$month = (int) get_query_var( 'monthnum' );
					$day   = (int) get_query_var( 'day' );
				}

				if ( is_callable( [ $this->query, 'get' ] ) ) {
					if ( 0 === $year ) {
						$year = (int) $this->query->get( 'year' );
					}

					if ( 0 === $month ) {
						$month = (int) $this->query->get( 'monthnum' );
					}

					if ( 0 === $day ) {
						$day = (int) $this->query->get( 'day' );
					}
				}

				if ( $year && $month && $day && function_exists( 'get_day_link' ) ) {
					return (string) get_day_link( $year, $month, $day );
				}

				if ( $year && $month && function_exists( 'get_month_link' ) ) {
					return (string) get_month_link( $year, $month );
				}

				if ( $year && function_exists( 'get_year_link' ) ) {
					return (string) get_year_link( $year );
				}

				return '';
			}

			// Post-type archive.
			if (
				is_callable( [ $this->query, 'is_post_type_archive' ] )
				&& $this->query->is_post_type_archive()
				&& function_exists( 'get_post_type_archive_link' )
			) {
				$postType = null;

				if ( is_callable( [ $this->query, 'get' ] ) ) {
					$postType = $this->query->get( 'post_type' );
				}

				if ( is_string( $postType ) && '' !== $postType ) {
					$url = get_post_type_archive_link( $postType );

					if ( is_string( $url ) && '' !== $url ) {
						return $url;
					}
				}
			}

			return '';
		}

		if ( 'home' === $type ) {
			// Blog posts page: when static front page + separate posts page and
			// is_home() is the posts page, canonicalize to the posts page URL.
			if ( function_exists( 'get_option' ) && function_exists( 'get_permalink' ) ) {
				$pageForPosts = (int) get_option( 'page_for_posts', 0 );

				if ( $pageForPosts > 0 ) {
					$isPostsPage = false;

					if ( is_callable( [ $this->query, 'is_home' ] ) && $this->query->is_home() ) {
						$isPostsPage = true;
					} elseif ( function_exists( 'is_home' ) && is_home() ) {
						$isPostsPage = true;
					}

					if ( $isPostsPage ) {
						$url = get_permalink( $pageForPosts );

						if ( is_string( $url ) && '' !== $url ) {
							return $url;
						}
					}
				}
			}

			if ( function_exists( 'home_url' ) ) {
				return (string) home_url( '/' );
			}
		}

		return '';
	}

	/**
	 * Cached og-image data (url, validated attachment id and matched size).
	 *
	 * @var array{url:string,id:int,size:string}|null
	 */
	private ?array $ogImageData = null;

	/**
	 * Resolve og-image url and its attachment id in ONE place.
	 *
	 * Chain: payload og.image (custom URL, id 0) → og.image_id → featured → site default.
	 * Custom URL never pairs with an attachment's dimensions.
	 *
	 * The site default resolves from a non empty URL alone, even when its
	 * attachment id is 0 or absent. In that case the id stays 0 and no
	 * attachment lookup occurs, so no dimensions or alt are attached. A
	 * positive id is kept only when one of its WordPress URL variants matches
	 * the configured URL, so dimensions and alt cannot come from a different
	 * image. An empty URL keeps the empty fallback.
	 *
	 * @return array{url:string,id:int,size:string} The result.
	 */
	private function resolveOgImageData(): array {
		if ( null !== $this->ogImageData ) {
			return $this->ogImageData;
		}

		$meta = $this->meta();
		$og   = $meta['og'] ?? [];

		// 1) Custom URL, id 0, never use attachment dimensions.
		if ( is_array( $og ) && isset( $og['image'] ) && is_string( $og['image'] ) && '' !== trim( $og['image'] ) ) {
			$this->ogImageData = [
				'url'  => trim( $og['image'] ),
				'id'   => 0,
				'size' => '',
			];

			return $this->ogImageData;
		}

		// 2) Attachment id.
		if (
			is_array( $og )
			&& isset( $og['image_id'] )
			&& (int) $og['image_id'] > 0
			&& function_exists( 'wp_get_attachment_image_url' )
		) {
			$url = wp_get_attachment_image_url( (int) $og['image_id'], 'large' );

			if ( is_string( $url ) && '' !== $url ) {
				$this->ogImageData = [
					'url'  => $url,
					'id'   => (int) $og['image_id'],
					'size' => 'large',
				];

				return $this->ogImageData;
			}
		}

		// 3) Featured image fallback for singular.
		if ( $this->isSingular() && $this->queriedId() > 0 ) {
			if ( function_exists( 'get_post_thumbnail_id' ) && function_exists( 'wp_get_attachment_image_url' ) ) {
				$thumbId = get_post_thumbnail_id( $this->queriedId() );

				if ( (int) $thumbId > 0 ) {
					$url = wp_get_attachment_image_url( (int) $thumbId, 'large' );

					if ( is_string( $url ) && '' !== $url ) {
						$this->ogImageData = [
							'url'  => $url,
							'id'   => (int) $thumbId,
							'size' => 'large',
						];

						return $this->ogImageData;
					}
				}
			}
		}

		// 4) Site default image, a URL alone is enough, the id is optional.
		$defaultImage = $this->settings->get( 'social_default_image', '' );
		$defaultId    = $this->settings->get( 'social_default_image_id', 0 );
		$defaultImage = is_string( $defaultImage ) ? trim( $defaultImage ) : '';
		$defaultId    = is_numeric( $defaultId ) ? (int) $defaultId : 0;

		if ( '' !== $defaultImage ) {
			$id   = $defaultId > 0 ? $defaultId : 0;
			$size = '';

			if ( $id > 0 ) {
				// The configured URL is authoritative. Keep the attachment
				// only when one of its WordPress-provided variants matches
				// that exact URL, so dimensions and alt cannot come from a
				// different image. Validation is bounded to this one id and
				// runs once per context through the memoized resolver.
				[ $id, $size ] = $this->matchAttachment( $id, $defaultImage );
			}

			$this->ogImageData = [
				'url'  => $defaultImage,
				'id'   => $id,
				'size' => $size,
			];

			return $this->ogImageData;
		}

		$this->ogImageData = [
			'url'  => '',
			'id'   => 0,
			'size' => '',
		];

		return $this->ogImageData;
	}

	/**
	 * Validate a configured attachment id against the authoritative image URL.
	 *
	 * Compares the configured URL, using exact string equality, with the
	 * original attachment URL and the full and large image variants that
	 * WordPress resolves for the id. No reverse lookup, media scan, filename
	 * heuristic or network request is performed. When the original URL API is
	 * unavailable the legacy id is preserved, which keeps unit contexts that
	 * do not model WordPress attachment functions on their previous path.
	 *
	 * @param int    $id  Stored attachment id.
	 * @param string $url Authoritative configured image URL.
	 * @return array{0: int, 1: string} Validated id and matching size, or 0 and empty string.
	 */
	private function matchAttachment( int $id, string $url ): array {
		if ( ! function_exists( 'wp_get_attachment_url' ) ) {
			return [ $id, '' ];
		}

		$original = wp_get_attachment_url( $id );

		if ( is_string( $original ) && trim( $original ) === $url ) {
			return [ $id, 'full' ];
		}

		if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return [ 0, '' ];
		}

		foreach ( [ 'full', 'large' ] as $size ) {
			$variant = wp_get_attachment_image_url( $id, $size );

			if ( is_string( $variant ) && trim( $variant ) === $url ) {
				return [ $id, $size ];
			}
		}

		return [ 0, '' ];
	}

	/**
	 * OG image, chain: payload og.image -> og.image_id via wp_get_attachment_image_url -> featured image -> site default -> ''.
	 *
	 * The site default needs only a non empty URL, with or without an id.
	 *
	 * @return string The result.
	 */
	public function ogImage(): string {
		return $this->resolveOgImageData()['url'];
	}

	/**
	 * Attachment id that produced the current ogImage, or 0 if custom URL / none.
	 *
	 * @return int The result.
	 */
	public function ogImageAttachmentId(): int {
		return $this->resolveOgImageData()['id'];
	}

	/**
	 * Image size variant that matched the authoritative URL, or empty.
	 *
	 * HeadRenderer uses this so dimensions describe the emitted image, not a
	 * different rendition of the same attachment.
	 *
	 * @return string The matched size or empty string.
	 */
	public function ogImageSize(): string {
		return $this->resolveOgImageData()['size'];
	}

	/**
	 * Alt text for the resolved OG image.
	 *
	 * A payload override wins. Attachment alt is read only when the resolved
	 * image came from an attachment, never for a custom URL.
	 *
	 * @return string The result.
	 */
	public function ogImageAlt(): string {
		$meta = $this->meta();
		$og   = $meta['og'] ?? [];
		$alt  = is_array( $og ) && isset( $og['image_alt'] ) ? trim( (string) $og['image_alt'] ) : '';

		if ( '' !== $alt ) {
			return $alt;
		}

		$attachmentId = $this->ogImageAttachmentId();

		if ( $attachmentId <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}

		$attachmentAlt = get_post_meta( $attachmentId, '_wp_attachment_image_alt', true );

		return is_string( $attachmentAlt ) ? trim( $attachmentAlt ) : '';
	}
}
