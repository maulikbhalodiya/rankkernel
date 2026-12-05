<?php
/**
 * 404 repository tests over the in memory wpdb double.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\Monitor\MonitorRepository;

/**
 * Monitor Repository Test.
 */
final class MonitorRepositoryTest extends TestCase {
	/**
	 * Fake database.
	 *
	 * @var MonitorFakeDb
	 */
	private MonitorFakeDb $db;

	/**
	 * Repository under test.
	 *
	 * @var MonitorRepository
	 */
	private MonitorRepository $repo;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}

		MonitorRepository::resetCache();

		$this->db   = new MonitorFakeDb();
		$this->repo = new MonitorRepository( $this->db );

		// Test installs the in memory wpdb double here and restores it in tearDown.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wpdb'] = $this->db;

		Functions\when( 'current_time' )->alias( static fn (): string => '2026-06-01 12:00:00' );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		MonitorRepository::resetCache();
		unset( $GLOBALS['wpdb'] );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Test record inserts then increments without duplicate row.
	 */
	public function test_record_inserts_then_increments_without_duplicate_row(): void {
		$hash = hash( 'sha256', '/missing-page' );

		$this->assertSame( 'insert', $this->repo->record( $hash, '/missing-page' ) );
		$this->assertCount( 1, $this->db->rows );

		$this->assertSame( 'update', $this->repo->record( $hash, '/missing-page' ) );
		$this->assertCount( 1, $this->db->rows );

		$row = $this->repo->findByHash( $hash );

		$this->assertIsArray( $row );
		$this->assertSame( 2, (int) $row['hits'] );
		$this->assertSame( '/missing-page', $row['uri'] );
		$this->assertSame( '2026-06-01 12:00:00', $row['last_accessed'] );
	}

	/**
	 * Test record rejects empty identity.
	 */
	public function test_record_rejects_empty_identity(): void {
		$this->assertSame( '', $this->repo->record( '', '' ) );
		$this->assertCount( 0, $this->db->rows );
	}

	/**
	 * Test record race on unique hash falls back to update.
	 */
	public function test_record_race_on_unique_hash_falls_back_to_update(): void {
		$hash = hash( 'sha256', '/race' );

		$this->assertSame( 'insert', $this->repo->record( $hash, '/race' ) );

		$rows  = $this->db->rows;
		$first = reset( $rows );

		$this->assertIsArray( $first );

		$id = (int) $first['id'];

		unset( $this->db->rows[ $id ] );
		$this->db->seed(
			[
				'uri_hash' => $hash,
				'uri'      => '/race',
				'hits'     => 5,
			]
		);

		$this->assertSame( 'update', $this->repo->record( $hash, '/race' ) );

		$row = $this->repo->findByHash( $hash );

		$this->assertIsArray( $row );
		$this->assertSame( 6, (int) $row['hits'] );
	}

	/**
	 * A concurrent increment landing between the read and the write is kept.
	 */
	public function test_record_keeps_a_concurrent_increment_landing_between_read_and_write(): void {
		$hash = hash( 'sha256', '/contended' );
		$id   = $this->db->seed(
			[
				'uri_hash'      => $hash,
				'uri'           => '/contended',
				'hits'          => 5,
				'last_accessed' => '2026-05-01 00:00:00',
			]
		);

		// Interleave a parallel request: it commits its increment after this
		// request read the row but before this request writes. A read-modify-
		// write of an absolute value would overwrite that hit.
		$this->db->beforeWrite = function () use ( $id ): void {
			$this->db->beforeWrite = null;

			$hits = (int) $this->db->rows[ $id ]['hits'] + 1;

			$this->db->rows[ $id ]['hits'] = $hits;
		};

		$this->assertSame( 'update', $this->repo->record( $hash, '/contended' ) );

		$row = $this->repo->findByHash( $hash );

		$this->assertIsArray( $row );
		$this->assertSame( 7, (int) $row['hits'], 'Both concurrent increments must survive' );
	}

	/**
	 * Collision recovery must use an atomic increment and keep concurrent hits.
	 *
	 * Deterministic interleaving: the row already exists with hits=5, the
	 * request-level memo says the hash is unseen (so record attempts an
	 * insert that fails on the UNIQUE key), and a competing writer commits
	 * one increment in the beforeWrite hook, exactly where a read-modify-
	 * write recovery would overwrite it. Correct result is 7 (5 + ours +
	 * concurrent); an absolute assignment yields 6.
	 */
	public function test_collision_recovery_atomic_increment_keeps_concurrent_hit(): void {
		$hash = hash( 'sha256', '/collide-atomic' );

		// Prime the request memo with a miss so record() takes the insert path.
		$this->assertNull( $this->repo->findByHash( $hash ) );

		$id = $this->db->seed(
			[
				'uri_hash'      => $hash,
				'uri'           => '/collide-atomic',
				'hits'          => 5,
				'last_accessed' => '2026-05-01 00:00:00',
			]
		);

		$this->db->beforeWrite = function () use ( $id ): void {
			$this->db->beforeWrite = null;

			$this->db->rows[ $id ]['hits'] = (int) $this->db->rows[ $id ]['hits'] + 1;
		};

		$this->assertSame( 'update', $this->repo->record( $hash, '/collide-atomic' ) );

		$row = $this->repo->findByHash( $hash );

		$this->assertIsArray( $row );
		$this->assertSame( 7, (int) $row['hits'], 'Atomic increment must preserve the concurrent hit' );
		$this->assertSame( '2026-06-01 12:00:00', $row['last_accessed'] );
	}

	/**
	 * Two competing first hits for one unseen URI must not lose increments.
	 *
	 * Both requests observe no row and attempt an insert; one wins, the
	 * other collides and takes the atomic recovery path. A concurrent hit
	 * committed during the recovery must survive.
	 */
	public function test_competing_first_hits_do_not_lose_increments(): void {
		$hash = hash( 'sha256', '/two-competing-first-hits' );

		$this->assertNull( $this->repo->findByHash( $hash ) );

		$id = $this->db->seed(
			[
				'uri_hash'      => $hash,
				'uri'           => '/two-competing-first-hits',
				'hits'          => 1,
				'last_accessed' => '2026-05-01 00:00:00',
			]
		);

		$this->db->beforeWrite = function () use ( $id ): void {
			$this->db->beforeWrite = null;

			$this->db->rows[ $id ]['hits'] = (int) $this->db->rows[ $id ]['hits'] + 1;
		};

		$this->assertSame( 'update', $this->repo->record( $hash, '/two-competing-first-hits' ) );

		$row = $this->repo->findByHash( $hash );

		$this->assertIsArray( $row );
		$this->assertSame( 3, (int) $row['hits'], 'Winner insert + loser recovery + concurrent hit' );
	}

	/**
	 * A failed insert with no matching row returns failure and stores nothing.
	 */
	public function test_failed_insert_without_matching_row_returns_failure(): void {
		$hash = hash( 'sha256', '/orphan-insert-failure' );

		$this->assertNull( $this->repo->findByHash( $hash ) );

		$this->db->forceInsertFailure = true;

		$this->assertSame( '', $this->repo->record( $hash, '/orphan-insert-failure' ) );
		$this->assertCount( 0, $this->db->rows );
	}

	/**
	 * Collision recovery preserves stored referer and user agent on empty input.
	 */
	public function test_collision_recovery_preserves_metadata_on_empty_input(): void {
		$hash = hash( 'sha256', '/collide-metadata' );

		$this->assertNull( $this->repo->findByHash( $hash ) );

		$this->db->seed(
			[
				'uri_hash'      => $hash,
				'uri'           => '/collide-metadata',
				'hits'          => 2,
				'referer'       => 'https://ref.example/keep',
				'user_agent'    => 'UA-keep',
				'last_accessed' => '2026-05-01 00:00:00',
			]
		);

		$this->assertSame( 'update', $this->repo->record( $hash, '/collide-metadata' ) );

		$row = $this->repo->findByHash( $hash );

		$this->assertIsArray( $row );
		$this->assertSame( 3, (int) $row['hits'] );
		$this->assertSame( 'https://ref.example/keep', $row['referer'] );
		$this->assertSame( 'UA-keep', $row['user_agent'] );
		$this->assertSame( '2026-06-01 12:00:00', $row['last_accessed'] );
	}

	/**
	 * Collision recovery refreshes referer and user agent when supplied.
	 */
	public function test_collision_recovery_updates_metadata_when_supplied(): void {
		$hash = hash( 'sha256', '/collide-metadata-refresh' );

		$this->assertNull( $this->repo->findByHash( $hash ) );

		$this->db->seed(
			[
				'uri_hash'      => $hash,
				'uri'           => '/collide-metadata-refresh',
				'hits'          => 1,
				'referer'       => 'https://ref.example/old',
				'user_agent'    => 'UA-old',
				'last_accessed' => '2026-05-01 00:00:00',
			]
		);

		$this->assertSame( 'update', $this->repo->record( $hash, '/collide-metadata-refresh', 'https://ref.example/new', 'UA-new' ) );

		$row = $this->repo->findByHash( $hash );

		$this->assertIsArray( $row );
		$this->assertSame( 'https://ref.example/new', $row['referer'] );
		$this->assertSame( 'UA-new', $row['user_agent'] );
	}

	/**
	 * A failed collision-recovery UPDATE returns failure and leaves the row unchanged.
	 *
	 * Deterministic interleaving that genuinely exercises the collision branch:
	 * the first lookup misses and is memoized, a competing request inserts the
	 * row, the insert collides on the UNIQUE key, and the recovery UPDATE fails.
	 */
	public function test_collision_recovery_failed_update_returns_failure_and_preserves_row(): void {
		$hash = hash( 'sha256', '/collide-failed-update' );

		// First lookup finds no row; this miss is memoized.
		$this->assertNull( $this->repo->findByHash( $hash ) );

		// A competing request inserts the matching URI with an existing hit count.
		$id = $this->db->seed(
			[
				'uri_hash'      => $hash,
				'uri'           => '/collide-failed-update',
				'hits'          => 5,
				'last_accessed' => '2026-05-01 00:00:00',
			]
		);

		// Make the collision-recovery atomic UPDATE fail.
		$this->db->failQueries = true;

		$this->assertSame( '', $this->repo->record( $hash, '/collide-failed-update' ) );

		// The stored row and hit count are unchanged by the failed update.
		$this->assertSame( 5, (int) $this->db->rows[ $id ]['hits'] );
		$this->assertSame( '2026-05-01 00:00:00', $this->db->rows[ $id ]['last_accessed'] );

		// Memoization was invalidated: a fresh lookup sees the real row, not the cached miss.
		$row = $this->repo->findByHash( $hash );

		$this->assertIsArray( $row );
		$this->assertSame( 5, (int) $row['hits'] );
	}

	/**
	 * Test count and usage.
	 */
	public function test_count_and_usage(): void {
		$this->assertSame( 0, $this->repo->count() );

		$this->repo->record( hash( 'sha256', '/a' ), '/a' );
		$this->repo->record( hash( 'sha256', '/b' ), '/b' );

		$this->assertSame( 2, $this->repo->count() );

		$usage = $this->repo->usage( 1000 );

		$this->assertSame( 2, $usage['count'] );
		$this->assertSame( 1000, $usage['max'] );
		$this->assertSame( 0.2, $usage['percent'] );
	}

	/**
	 * Test paginate search sort and filters.
	 */
	public function test_paginate_search_sort_and_filters(): void {
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/blog/old-post' ),
				'uri'           => '/blog/old-post',
				'hits'          => 3,
				'last_accessed' => '2026-05-01 00:00:00',
			]
		);
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/shop/gone' ),
				'uri'           => '/shop/gone',
				'hits'          => 9,
				'last_accessed' => '2026-06-01 00:00:00',
			]
		);
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/blog/other' ),
				'uri'           => '/blog/other',
				'hits'          => 1,
				'last_accessed' => '2026-04-01 00:00:00',
			]
		);

		$search = $this->repo->paginate(
			[
				'search'   => 'blog',
				'orderby'  => 'hits',
				'order'    => 'DESC',
				'page'     => 1,
				'per_page' => 10,
			]
		);

		$this->assertSame( 2, $search['total'] );
		$this->assertCount( 2, $search['rows'] );
		$this->assertSame( '/blog/old-post', $search['rows'][0]['uri'] );

		$filtered = $this->repo->paginate( [ 'min_hits' => 5 ] );

		$this->assertSame( 1, $filtered['total'] );
		$this->assertSame( '/shop/gone', $filtered['rows'][0]['uri'] );

		$paged = $this->repo->paginate(
			[
				'orderby'  => 'uri',
				'order'    => 'ASC',
				'page'     => 2,
				'per_page' => 2,
			]
		);

		$this->assertSame( 3, $paged['total'] );
		$this->assertSame( 2, $paged['pages'] );
		$this->assertCount( 1, $paged['rows'] );
	}

	/**
	 * Test find by id and delete by id.
	 */
	public function test_find_by_id_and_delete_by_id(): void {
		$id = $this->db->seed(
			[
				'uri_hash' => hash( 'sha256', '/target' ),
				'uri'      => '/target',
			]
		);

		$row = $this->repo->findById( $id );

		$this->assertIsArray( $row );
		$this->assertSame( '/target', $row['uri'] );
		$this->assertNull( $this->repo->findById( 9999 ) );
		$this->assertFalse( $this->repo->deleteById( 0 ) );

		$this->assertTrue( $this->repo->deleteById( $id ) );
		$this->assertNull( $this->repo->findById( $id ) );
	}

	/**
	 * Test delete many removes only listed ids.
	 */
	public function test_delete_many_removes_only_listed_ids(): void {
		$keep  = $this->db->seed(
			[
				'uri_hash' => hash( 'sha256', '/keep' ),
				'uri'      => '/keep',
			]
		);
		$dropA = $this->db->seed(
			[
				'uri_hash' => hash( 'sha256', '/drop-a' ),
				'uri'      => '/drop-a',
			]
		);
		$dropB = $this->db->seed(
			[
				'uri_hash' => hash( 'sha256', '/drop-b' ),
				'uri'      => '/drop-b',
			]
		);

		$this->assertSame( 0, $this->repo->deleteMany( [] ) );
		$this->assertSame( 2, $this->repo->deleteMany( [ $dropA, $dropB, $dropB, -5 ] ) );
		$this->assertSame( 1, $this->repo->count() );
		$this->assertIsArray( $this->repo->findById( $keep ) );
	}

	/**
	 * Test clear all bounded loops without truncate.
	 */
	public function test_clear_all_bounded_loops_without_truncate(): void {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->db->seed(
				[
					'uri_hash' => hash( 'sha256', '/bulk-' . $i ),
					'uri'      => '/bulk-' . $i,
				]
			);
		}

		$total  = 0;
		$passes = 0;

		while ( $this->repo->count() > 0 && $passes < 10 ) {
			$deleted = $this->repo->clearAllBounded( 2 );

			$this->assertLessThanOrEqual( 2, $deleted, 'One pass must never exceed the batch' );

			$total += $deleted;
			++$passes;
		}

		$this->assertSame( 5, $total );
		$this->assertSame( 0, $this->repo->count() );
	}

	/**
	 * Test delete older than removes only stale rows.
	 */
	public function test_delete_older_than_removes_only_stale_rows(): void {
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/stale' ),
				'uri'           => '/stale',
				'last_accessed' => '2026-01-01 00:00:00',
			]
		);
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/fresh' ),
				'uri'           => '/fresh',
				'last_accessed' => '2026-06-01 00:00:00',
			]
		);

		$this->assertSame( 1, $this->repo->deleteOlderThan( '2026-05-02 00:00:00', 500 ) );
		$this->assertSame( 1, $this->repo->count() );
		$this->assertSame( '/fresh', $this->repo->paginate()['rows'][0]['uri'] );
	}

	/**
	 * Test delete oldest over removes oldest first bounded.
	 */
	public function test_delete_oldest_over_removes_oldest_first_bounded(): void {
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/oldest' ),
				'uri'           => '/oldest',
				'last_accessed' => '2026-01-01 00:00:00',
			]
		);
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/middle' ),
				'uri'           => '/middle',
				'last_accessed' => '2026-03-01 00:00:00',
			]
		);
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/new-a' ),
				'uri'           => '/new-a',
				'last_accessed' => '2026-05-01 00:00:00',
			]
		);
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/new-b' ),
				'uri'           => '/new-b',
				'last_accessed' => '2026-06-01 00:00:00',
			]
		);

		$this->assertSame( 0, $this->repo->deleteOldestOver( 10, 500 ), 'Within limit removes nothing' );
		$this->assertSame( 1, $this->repo->deleteOldestOver( 3, 500 ) );
		$this->assertSame( 3, $this->repo->count() );
		$this->assertNull( $this->repo->findByHash( hash( 'sha256', '/oldest' ) ) );
		$this->assertIsArray( $this->repo->findByHash( hash( 'sha256', '/new-b' ) ) );
	}

	/**
	 * A failed query must be distinguishable from a genuine zero count.
	 */
	public function test_a_failed_delete_query_is_distinguishable_from_a_zero_count(): void {
		$id = $this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/fail' ),
				'uri'           => '/fail',
				'last_accessed' => '2026-01-01 00:00:00',
			]
		);
		$this->db->seed(
			[
				'uri_hash'      => hash( 'sha256', '/fail-two' ),
				'uri'           => '/fail-two',
				'last_accessed' => '2026-01-02 00:00:00',
			]
		);

		$this->db->failQueries = true;

		$this->assertSame( MonitorRepository::QUERY_FAILED, $this->repo->deleteMany( [ $id ] ) );
		$this->assertSame( MonitorRepository::QUERY_FAILED, $this->repo->clearAllBounded( 2 ) );
		$this->assertSame( MonitorRepository::QUERY_FAILED, $this->repo->deleteOlderThan( '2026-06-01 00:00:00', 500 ) );
		$this->assertSame( MonitorRepository::QUERY_FAILED, $this->repo->deleteOldestOver( 1, 500 ) );
	}

	/**
	 * A genuine zero delete stays zero, never the failure sentinel.
	 */
	public function test_a_genuine_zero_delete_is_not_a_failure(): void {
		$this->assertSame( 0, $this->repo->deleteMany( [] ) );
		$this->assertSame( 0, $this->repo->clearAllBounded( 2 ) );
		$this->assertSame( 0, $this->repo->deleteOlderThan( '2026-06-01 00:00:00', 500 ) );
	}

	/**
	 * Test findByHash memoizes results in memory across lookups and resetCache clears it.
	 */
	public function test_find_by_hash_memoizes_results_and_reset_cache_clears_it(): void {
		$hash = hash( 'sha256', '/memo-test' );
		$this->db->seed(
			[
				'uri_hash' => $hash,
				'uri'      => '/memo-test',
				'hits'     => 1,
			]
		);

		$first  = $this->repo->findByHash( $hash );
		$second = $this->repo->findByHash( $hash );

		$this->assertIsArray( $first );
		$this->assertSame( $first, $second );

		// Modify DB directly without going through repo mutation methods to verify memoization hit.
		foreach ( $this->db->rows as $id => $row ) {
			if ( ( $row['uri_hash'] ?? '' ) === $hash ) {
				$this->db->rows[ $id ]['hits'] = 999;
			}
		}

		$memoized = $this->repo->findByHash( $hash );
		$this->assertSame( 1, (int) $memoized['hits'], 'Repeated lookup should return memoized row rather than querying DB' );

		MonitorRepository::resetCache();

		$fresh = $this->repo->findByHash( $hash );
		$this->assertSame( 999, (int) $fresh['hits'], 'After resetCache, lookup should query DB again' );
	}

	/**
	 * Export batches cover the documented boundary matrix without duplication.
	 *
	 * @return void
	 */
	public function test_export_batches_cover_boundaries_without_duplicates(): void {
		foreach ( [ 0, 1, 499, 500, 501, 1001 ] as $count ) {
			$this->db->rows = [];
			$expected       = [];

			for ( $i = 1; $i <= $count; $i++ ) {
				$expected[] = $this->db->seed(
					[
						'uri'           => '/batch-' . $i,
						'hits'          => $i,
						'created'       => '2026-01-01 00:00:00',
						'last_accessed' => '2026-01-01 00:00:00',
					]
				);
			}

			$this->assertSame( $count, $this->repo->export_count(), 'export_count mismatch at ' . $count );

			$ids    = [];
			$offset = 0;

			while ( $offset < $count ) {
				$rows = $this->repo->export_batch( [], MonitorRepository::EXPORT_BATCH, $offset );
				$this->assertNotEmpty( $rows, 'batch must not be empty at ' . $count );

				foreach ( $rows as $row ) {
					$ids[] = (int) $row['id'];
				}

				$offset += count( $rows );
			}

			$this->assertCount( $count, $ids, 'row count mismatch at ' . $count );
			$this->assertCount( $count, array_unique( $ids ), 'duplicate ids at ' . $count );
			sort( $ids );
			sort( $expected );
			$this->assertSame( $expected, $ids, 'id set mismatch at ' . $count );
		}
	}

	/**
	 * A failed export count is distinguishable from a legitimate empty result.
	 */
	public function test_export_count_returns_query_failed_on_database_error(): void {
		$this->db->seed(
			[
				'uri'      => '/count-fail',
				'uri_hash' => hash( 'sha256', '/count-fail' ),
			]
		);
		$this->db->failSelects = true;

		$this->assertSame( MonitorRepository::QUERY_FAILED, $this->repo->export_count() );
	}

	/**
	 * A failed export batch returns null instead of an empty success batch.
	 */
	public function test_export_batch_returns_null_on_database_error(): void {
		$this->db->seed(
			[
				'uri'      => '/batch-fail',
				'uri_hash' => hash( 'sha256', '/batch-fail' ),
			]
		);
		$this->db->failSelects = true;

		$this->assertNull( $this->repo->export_batch( [], MonitorRepository::EXPORT_BATCH, 0 ) );
	}

	/**
	 * A failure on a later batch is detectable instead of silently truncating.
	 */
	public function test_export_second_batch_failure_is_detectable(): void {
		for ( $i = 1; $i <= 501; $i++ ) {
			$this->db->seed(
				[
					'uri'           => '/second-fail-' . $i,
					'uri_hash'      => hash( 'sha256', '/second-fail-' . $i ),
					'created'       => '2026-01-01 00:00:00',
					'last_accessed' => '2026-01-01 00:00:00',
				]
			);
		}

		$this->assertSame( 501, $this->repo->export_count() );

		// Calls before the reset are irrelevant; fail from the second
		// post-reset select onward so the first batch succeeds and the
		// second batch fails.
		$this->db->selectCalls        = 0;
		$this->db->failSelectFromCall = 2;
		$this->db->last_error         = '';

		$first = $this->repo->export_batch( [], MonitorRepository::EXPORT_BATCH, 0 );
		$this->assertIsArray( $first );
		$this->assertCount( 500, $first );

		$second = $this->repo->export_batch( [], MonitorRepository::EXPORT_BATCH, 500 );
		$this->assertNull( $second, 'second batch failure must be detectable, not an empty success batch' );
	}
}
