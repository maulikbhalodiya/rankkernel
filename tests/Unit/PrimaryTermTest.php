<?php
/**
 * Primary term preference tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\Metadata\PrimaryTerm;

/**
 * Primary term storage and resolution contract tests.
 */
final class PrimaryTermTest extends TestCase {
	/**
	 * Post objects by id.
	 *
	 * @var array<int, object>
	 */
	private array $posts = [];

	/**
	 * Taxonomy slugs attached per post type.
	 *
	 * @var array<string, string[]>
	 */
	private array $objectTaxes = [];

	/**
	 * Public flag per taxonomy.
	 *
	 * @var array<string, bool>
	 */
	private array $taxPublic = [];

	/**
	 * Labels per taxonomy.
	 *
	 * @var array<string, string>
	 */
	private array $taxLabels = [];

	/**
	 * Stored preference maps by post id.
	 *
	 * @var array<int, mixed>
	 */
	private array $prefs = [];

	/**
	 * Terms by id.
	 *
	 * @var array<int, object>
	 */
	private array $termsById = [];

	/**
	 * Assigned terms by post id and taxonomy.
	 *
	 * @var array<string, object[]>
	 */
	private array $assigned = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();
		PrimaryTerm::resetCache();

		Functions\when( 'get_post' )->alias(
			function ( int $id ): mixed {
				return $this->posts[ $id ] ?? null;
			}
		);
		Functions\when( 'get_object_taxonomies' )->alias(
			function ( string $postType ): array {
				return $this->objectTaxes[ $postType ] ?? [];
			}
		);
		Functions\when( 'get_taxonomy' )->alias(
			function ( string $taxonomy ): mixed {
				if ( ! array_key_exists( $taxonomy, $this->taxPublic ) ) {
					return false;
				}

				$tax         = new \stdClass();
				$tax->public = $this->taxPublic[ $taxonomy ];

				if ( isset( $this->taxLabels[ $taxonomy ] ) ) {
					$labels                = new \stdClass();
					$labels->singular_name = $this->taxLabels[ $taxonomy ];
					$tax->labels           = $labels;
				}

				return $tax;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			function ( int $postId, string $key, bool $single ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress get_post_meta signature.
				if ( PrimaryTerm::META_KEY === $key ) {
					return $this->prefs[ $postId ] ?? [];
				}

				return [];
			}
		);
		Functions\when( 'get_term' )->alias(
			function ( int $id ): mixed {
				return $this->termsById[ $id ] ?? null;
			}
		);
		Functions\when( 'get_the_terms' )->alias(
			function ( int $postId, string $taxonomy ): mixed {
				return $this->assigned[ $postId . ':' . $taxonomy ] ?? [];
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		PrimaryTerm::resetCache();
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Make a term object.
	 *
	 * @param int    $id       Term id.
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $name     Term name.
	 * @return object The result.
	 */
	private function term( int $id, string $taxonomy, string $name ): object {
		$term           = new \stdClass();
		$term->term_id  = $id;
		$term->taxonomy = $taxonomy;
		$term->name     = $name;
		$term->slug     = 'term-' . $id;

		return $term;
	}

	/**
	 * Seed a post with categories attached.
	 */
	private function seedPost(): void {
		$post            = new \stdClass();
		$post->ID        = 11;
		$post->post_type = 'post';

		$this->posts[11]               = $post;
		$this->objectTaxes['post']     = [ 'category', 'post_tag' ];
		$this->taxPublic['category']   = true;
		$this->taxPublic['post_tag']   = true;
		$this->taxLabels['category']   = 'Category';
		$this->termsById[5]            = $this->term( 5, 'category', 'Alpha' );
		$this->termsById[9]            = $this->term( 9, 'category', 'Beta' );
		$this->assigned['11:category'] = [ $this->termsById[5], $this->termsById[9] ];
	}

	/**
	 * Sanitization keeps well-formed entries and drops the rest.
	 */
	public function test_sanitize_keeps_valid_entries_only(): void {
		$result = PrimaryTerm::sanitize(
			[
				'category' => 5,
				'genre'    => '12',
				'Bad Key!' => 7,
				''         => 3,
				'tags'     => 0,
				'other'    => -2,
				'junk'     => 'abc',
			]
		);

		$this->assertSame(
			[
				'category' => 5,
				'genre'    => 12,
			],
			$result
		);
	}

	/**
	 * Resolution rejects corrupted non-scalar stored values.
	 */
	public function test_resolve_rejects_corrupted_stored_values(): void {
		$this->seedPost();
		$this->prefs[11] = [ 'category' => [ 'x' ] ];

		$this->assertNull( PrimaryTerm::resolve( 11, 'category' ) );
	}

	/**
	 * Sanitization rejects non-scalar values instead of coercing them.
	 */
	public function test_sanitize_rejects_non_scalar_values(): void {
		$result = PrimaryTerm::sanitize(
			[
				'category' => [ 7 ],
				'genre'    => [ 'a' => 1 ],
				'tags'     => new \stdClass(),
				'valid'    => 4,
			]
		);

		$this->assertSame( [ 'valid' => 4 ], $result );
	}

	/**
	 * Sanitization bounds the examined entries on hostile maps.
	 */
	public function test_sanitize_bounds_examined_entries(): void {
		$big = [];

		for ( $i = 1; $i <= 500; $i++ ) {
			$big[ 'tax_' . $i ] = 'not-an-id';
		}

		$start   = microtime( true );
		$result  = PrimaryTerm::sanitize( $big );
		$elapsed = microtime( true ) - $start;

		$this->assertSame( [], $result );
		$this->assertLessThan( 1.0, $elapsed );
	}

	/**
	 * Sanitization rejects non-arrays and caps entries.
	 */
	public function test_sanitize_rejects_non_arrays_and_caps_entries(): void {
		$this->assertSame( [], PrimaryTerm::sanitize( 'nope' ) );
		$this->assertSame( [], PrimaryTerm::sanitize( null ) );

		$big = [];

		for ( $i = 1; $i <= PrimaryTerm::MAX_ENTRIES + 5; $i++ ) {
			$big[ 'tax_' . $i ] = $i;
		}

		$this->assertCount( PrimaryTerm::MAX_ENTRIES, PrimaryTerm::sanitize( $big ) );
	}

	/**
	 * Eligible taxonomies list the mapped taxonomy first, then category.
	 */
	public function test_eligible_taxonomies_prefers_mapped_then_category(): void {
		$this->objectTaxes['book']   = [ 'genre', 'category' ];
		$this->taxPublic['genre']    = true;
		$this->taxPublic['category'] = true;
		$this->taxLabels['genre']    = 'Genre';

		$result = PrimaryTerm::eligibleTaxonomies( 'book', 'genre' );

		$this->assertSame( 'genre', $result[0]['slug'] );
		$this->assertSame( 'Genre', $result[0]['label'] );
		$this->assertSame( 'category', $result[1]['slug'] );
	}

	/**
	 * Eligible taxonomies exclude private and unattached taxonomies.
	 */
	public function test_eligible_taxonomies_excludes_private_and_unattached(): void {
		$this->objectTaxes['post']   = [ 'category' ];
		$this->taxPublic['category'] = true;
		$this->taxPublic['secret']   = false;

		$result = PrimaryTerm::eligibleTaxonomies( 'post', 'secret' );

		$this->assertCount( 1, $result );
		$this->assertSame( 'category', $result[0]['slug'] );
		$this->assertSame( [], PrimaryTerm::eligibleTaxonomies( '' ) );
	}

	/**
	 * Resolution returns the validated assigned term.
	 */
	public function test_resolve_returns_valid_assigned_term(): void {
		$this->seedPost();
		$this->prefs[11] = [ 'category' => 9 ];

		$resolved = PrimaryTerm::resolve( 11, 'category' );

		$this->assertIsArray( $resolved );
		$this->assertSame( 9, $resolved['term_id'] );
		$this->assertSame( 'Beta', $resolved['name'] );
		$this->assertSame( 'category', $resolved['taxonomy'] );
	}

	/**
	 * Resolution falls back when nothing is stored.
	 */
	public function test_resolve_returns_null_without_preference(): void {
		$this->seedPost();

		$this->assertNull( PrimaryTerm::resolve( 11, 'category' ) );
		$this->assertNull( PrimaryTerm::resolve( 0, 'category' ) );
		$this->assertNull( PrimaryTerm::resolve( 11, '' ) );
		$this->assertNull( PrimaryTerm::resolve( 999, 'category' ) );
	}

	/**
	 * Resolution rejects unassigned, cross-taxonomy and missing terms.
	 */
	public function test_resolve_rejects_invalid_preferences(): void {
		$this->seedPost();
		$this->termsById[40]           = $this->term( 40, 'post_tag', 'Tagged' );
		$this->assigned['11:post_tag'] = [ $this->termsById[40] ];

		// Stored term exists but is not assigned to the post.
		$this->termsById[77] = $this->term( 77, 'category', 'Ghost' );
		$this->prefs[11]     = [ 'category' => 77 ];
		$this->assertNull( PrimaryTerm::resolve( 11, 'category' ) );
		PrimaryTerm::resetCache();

		// Stored id belongs to another taxonomy.
		$this->prefs[11] = [ 'category' => 40 ];
		$this->assertNull( PrimaryTerm::resolve( 11, 'category' ) );
		PrimaryTerm::resetCache();

		// Stored id names no existing term.
		$this->prefs[11] = [ 'category' => 4242 ];
		$this->assertNull( PrimaryTerm::resolve( 11, 'category' ) );
		PrimaryTerm::resetCache();

		// Malformed stored value.
		$this->prefs[11] = 'not-an-array';
		$this->assertNull( PrimaryTerm::resolve( 11, 'category' ) );
	}

	/**
	 * Resolution rejects private and unattached taxonomies.
	 */
	public function test_resolve_rejects_ineligible_taxonomies(): void {
		$this->seedPost();
		$this->taxPublic['category'] = false;
		$this->prefs[11]             = [ 'category' => 9 ];

		$this->assertNull( PrimaryTerm::resolve( 11, 'category' ) );
		PrimaryTerm::resetCache();

		$this->taxPublic['category'] = true;
		$this->prefs[11]             = [ 'genre' => 9 ];
		$this->assertNull( PrimaryTerm::resolve( 11, 'genre' ) );
	}

	/**
	 * Resolution caches within a request.
	 */
	public function test_resolve_caches_within_request(): void {
		$this->seedPost();
		$this->prefs[11] = [ 'category' => 9 ];

		$first = PrimaryTerm::resolve( 11, 'category' );

		// Mutating storage after the first read must not change the answer.
		$this->prefs[11] = [ 'category' => 5 ];
		$second          = PrimaryTerm::resolve( 11, 'category' );

		$this->assertSame( $first, $second );

		PrimaryTerm::resetCache();

		$this->assertSame( 5, PrimaryTerm::resolve( 11, 'category' )['term_id'] );
	}
}
