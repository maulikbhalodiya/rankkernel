<?php
/**
 * 404 log repository, dedupe writes and bounded reads over wp_rankkernel_404_log.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * All database access for the 404 log, prepared statements only.
 *
 * Repeat hits for one URI update a single row through the UNIQUE uri_hash
 * index, so a flood of one URL costs one row. Deletes are always bounded:
 * every prune and clear path carries an explicit LIMIT, and TRUNCATE is
 * never used anywhere in this class.
 */
final class MonitorRepository {
	/**
	 * Sentinel returned by a delete method when the query itself failed.
	 *
	 * A failed query and a genuine zero affected row count are not the same
	 * thing, so the failure is reported as a distinct negative value instead
	 * of being flattened to zero by an is_int check.
	 */
	public const QUERY_FAILED = -1;

	/**
	 * Rows read per export batch.
	 */
	public const EXPORT_BATCH = 500;

	/**
	 * Maximum rows exported in one download.
	 *
	 * The log table itself is pruned to the configured maximum rows, so this
	 * cap only bounds the response; reaching it reports an error instead of
	 * silently truncating the file.
	 */
	public const EXPORT_MAX_ROWS = 10000;

	/**
	 * Sortable columns for paginated lists.
	 *
	 * @var string[]
	 */
	private const ORDERABLE = [
		'id',
		'uri',
		'hits',
		'created',
		'last_accessed',
	];

	/**
	 * Database handle, global $wpdb unless a double is injected.
	 *
	 * @var \wpdb|null
	 */
	private $db = null;

	/**
	 * Shared static request-level memoized 404 log rows by URI hash.
	 *
	 * Performance optimization: memoizes findByHash results across repository instances
	 * within a single HTTP request execution thread to eliminate duplicate SQL queries during
	 * 404 logging. Intended for per-request lifecycle; callers or long-lived processes (and unit tests)
	 * reset memory state via resetCache().
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private static array $hashMemo = [];

	/**
	 * Constructor.
	 *
	 * @param \wpdb|null $db Database handle, global $wpdb when null.
	 */
	public function __construct( $db = null ) {
		$this->db = $db;
	}

	/**
	 * Canonical method to reset static request-level memoization (primarily for unit tests and long-lived processes).
	 */
	public static function resetCache(): void {
		self::$hashMemo = [];
	}

	/**
	 * Reset static request-level memoization (alias for resetCache maintained for interface parity).
	 */
	public static function resetMemo(): void {
		self::resetCache();
	}

	/**
	 * Record one 404 hit, insert when new, increment when seen before.
	 *
	 * The UNIQUE uri_hash constraint is the dedupe guard: a concurrent
	 * insert that loses the race falls back to the increment path, so one
	 * URI can never produce two rows. Advanced fields ride along on the
	 * insert and refresh to the latest values on repeat hits; empty values
	 * leave the stored fields untouched.
	 *
	 * @param string $uriHash   SHA256 hex of the normalized URI.
	 * @param string $uri       Normalized URI.
	 * @param string $referer   Referer, truncated to 255 by the caller.
	 * @param string $userAgent User agent, truncated to 255 by the caller.
	 * @return string One of insert, update, or empty string on failure.
	 */
	public function record( string $uriHash, string $uri, string $referer = '', string $userAgent = '' ): string {
		$db = $this->connection();

		if ( null === $db || '' === $uriHash || '' === $uri ) {
			return '';
		}

		$now   = $this->now();
		$table = LogTable::name();

		$existing = $this->findByHash( $uriHash );

		if ( null !== $existing ) {
			$sql    = "UPDATE `{$table}` SET hits = hits + 1, last_accessed = %s";
			$params = [ $now ];

			if ( '' !== $referer ) {
				$sql     .= ', referer = %s';
				$params[] = $referer;
			}

			if ( '' !== $userAgent ) {
				$sql     .= ', user_agent = %s';
				$params[] = $userAgent;
			}

			$sql     .= ' WHERE uri_hash = %s';
			$params[] = $uriHash;

			// Custom log tables have no core API, counter increment is atomic in SQL so a concurrent hit cannot be lost.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$ok = $db->query( $db->prepare( $sql, ...$params ) );

			unset( self::$hashMemo[ $uriHash ] );

			return is_int( $ok ) ? 'update' : '';
		}

		// Custom log tables have no core API, typed insert with format list.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $db->insert(
			$table,
			[
				'uri_hash'      => $uriHash,
				'uri'           => $uri,
				'hits'          => 1,
				'referer'       => $referer,
				'user_agent'    => $userAgent,
				'created'       => $now,
				'last_accessed' => $now,
			],
			[ '%s', '%s', '%d', '%s', '%s', '%s', '%s' ]
		);

		if ( false === $ok ) {
			unset( self::$hashMemo[ $uriHash ] );

			// The row was created by a competing insert between our lookup and
			// this write. Mirror the existing-record path exactly: an atomic
			// SQL increment, never an absolute hits assignment derived from a
			// stale read, so a concurrent hit landing here is not lost.
			$sql    = "UPDATE `{$table}` SET hits = hits + 1, last_accessed = %s";
			$params = [ $now ];

			if ( '' !== $referer ) {
				$sql     .= ', referer = %s';
				$params[] = $referer;
			}

			if ( '' !== $userAgent ) {
				$sql     .= ', user_agent = %s';
				$params[] = $userAgent;
			}

			$sql     .= ' WHERE uri_hash = %s';
			$params[] = $uriHash;

			// Custom log tables have no core API, counter increment is atomic in SQL so a concurrent hit cannot be lost.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$fixed = $db->query( $db->prepare( $sql, ...$params ) );

			unset( self::$hashMemo[ $uriHash ] );

			// A failed query is false; zero affected rows means no row existed
			// to increment, so neither case recorded a hit.
			return ( is_int( $fixed ) && $fixed > 0 ) ? 'update' : '';
		}

		unset( self::$hashMemo[ $uriHash ] );

		return 'insert';
	}

	/**
	 * Find one row by URI hash, the dedupe lookup.
	 *
	 * Performance optimization: memoizes results in $hashMemo per request execution thread
	 * so duplicate lookups across Logger::maybeLog and record() execute zero redundant SQL queries.
	 *
	 * @param string $uriHash SHA256 hex of the normalized URI.
	 * @return array<string, mixed>|null Row or null.
	 */
	public function findByHash( string $uriHash ): ?array {
		if ( '' === $uriHash ) {
			return null;
		}

		if ( array_key_exists( $uriHash, self::$hashMemo ) ) {
			return self::$hashMemo[ $uriHash ];
		}

		$db = $this->connection();

		if ( null === $db ) {
			return null;
		}

		$table = LogTable::name();
		$sql   = "SELECT * FROM `{$table}` WHERE uri_hash = %s LIMIT 1";

		// Custom log tables have no core API, single indexed row fetch with a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$row = $db->get_row( $db->prepare( $sql, $uriHash ), ARRAY_A );

		$result = is_array( $row ) ? $row : null;

		self::$hashMemo[ $uriHash ] = $result;

		return $result;
	}

	/**
	 * Get one row by id, for the admin list view.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null Row or null.
	 */
	public function findById( int $id ): ?array {
		$db = $this->connection();

		if ( null === $db || $id <= 0 ) {
			return null;
		}

		$table = LogTable::name();
		$sql   = "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1";

		// Custom log tables have no core API, primary key fetch with a placeholder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$row = $db->get_row( $db->prepare( $sql, $id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Count rows under the given filters.
	 *
	 * @param array<string, mixed> $filters Search needle.
	 * @return int Matching row count.
	 */
	public function count( array $filters = [] ): int {
		$db = $this->connection();

		if ( null === $db ) {
			return 0;
		}

		return $this->countFiltered( $this->filteredWhere( $filters ) ) ?? 0;
	}

	/**
	 * Current usage against the configured maximum.
	 *
	 * @param int $maxRows Configured row limit.
	 * @return array{count: int, max: int, percent: float} Usage snapshot.
	 */
	public function usage( int $maxRows ): array {
		$count = $this->count();
		$max   = max( 1, $maxRows );

		return [
			'count'   => $count,
			'max'     => $maxRows,
			'percent' => round( ( $count / $max ) * 100, 1 ),
		];
	}

	/**
	 * Paginated log list with search and sorting, for the admin list view.
	 *
	 * @param array<string, mixed> $args Search, orderby, order, page, per_page, min_hits.
	 * @return array{rows: array<int, array<string, mixed>>, total: int, pages: int, page: int, per_page: int}
	 */
	public function paginate( array $args = [] ): array {
		$db = $this->connection();

		$empty = [
			'rows'     => [],
			'total'    => 0,
			'pages'    => 0,
			'page'     => 1,
			'per_page' => 20,
		];

		if ( null === $db ) {
			return $empty;
		}

		$orderby = (string) ( $args['orderby'] ?? 'last_accessed' );

		if ( ! in_array( $orderby, self::ORDERABLE, true ) ) {
			$orderby = 'last_accessed';
		}

		$order = strtoupper( (string) ( $args['order'] ?? 'DESC' ) );

		if ( 'ASC' !== $order && 'DESC' !== $order ) {
			$order = 'DESC';
		}

		$page    = max( 1, (int) ( $args['page'] ?? 1 ) );
		$perPage = (int) ( $args['per_page'] ?? 20 );
		$perPage = max( 1, min( 100, $perPage ) );
		$offset  = ( $page - 1 ) * $perPage;

		$filtered = $this->filteredWhere( $args );
		$table    = LogTable::name();
		$total    = $this->countFiltered( $filtered ) ?? 0;

		$selectArgs = array_merge( [ "SELECT * FROM `{$table}` {$filtered[0]} ORDER BY `{$orderby}` {$order} LIMIT %d OFFSET %d" ], $filtered[1], [ $perPage, $offset ] );

		// Custom log tables have no core API, order column is whitelisted, values pass through prepare unpacking.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $db->get_results( $db->prepare( ...$selectArgs ), ARRAY_A );

		$clean = [];

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					$clean[] = $row;
				}
			}
		}

		return [
			'rows'     => $clean,
			'total'    => $total,
			'pages'    => 0 === $total ? 0 : (int) ceil( $total / $perPage ),
			'page'     => $page,
			'per_page' => $perPage,
		];
	}

	/**
	 * Count rows for an export under the same filters as the list.
	 *
	 * Returns QUERY_FAILED when the count query itself fails, so callers can
	 * distinguish a database error from a legitimate empty result.
	 *
	 * @param array<string, mixed> $filters Search and min_hits.
	 * @return int Matching row count, or QUERY_FAILED on database failure.
	 */
	public function export_count( array $filters = [] ): int {
		$db = $this->connection();

		if ( null === $db ) {
			return self::QUERY_FAILED;
		}

		$count = $this->countFiltered( $this->filteredWhere( $filters ) );

		if ( null === $count ) {
			return self::QUERY_FAILED;
		}

		return $count;
	}

	/**
	 * Read one bounded export batch without mutating stored rows.
	 *
	 * Returns null when the batch query itself fails, so callers can
	 * distinguish a database error from a legitimate empty batch. An empty
	 * array is a valid result, for example when concurrent deletions drained
	 * the remaining rows.
	 *
	 * @param array<string, mixed> $filters Search, min_hits, orderby, order.
	 * @param int                  $limit   Batch size, capped at EXPORT_BATCH.
	 * @param int                  $offset  Zero-based offset.
	 * @return array<int, array<string, mixed>>|null Rows, or null on database failure.
	 */
	public function export_batch( array $filters = [], int $limit = self::EXPORT_BATCH, int $offset = 0 ): ?array {
		$db = $this->connection();

		if ( null === $db ) {
			return null;
		}

		$orderby = (string) ( $filters['orderby'] ?? 'last_accessed' );

		if ( ! in_array( $orderby, self::ORDERABLE, true ) ) {
			$orderby = 'last_accessed';
		}

		$order = strtoupper( (string) ( $filters['order'] ?? 'DESC' ) );

		if ( 'ASC' !== $order && 'DESC' !== $order ) {
			$order = 'DESC';
		}

		$limit  = max( 1, min( self::EXPORT_BATCH, $limit ) );
		$offset = max( 0, $offset );
		$table  = LogTable::name();
		$where  = $this->filteredWhere( $filters );
		$tie    = 'id' === $orderby ? '' : ', `id` ASC';
		$args   = array_merge( [ "SELECT * FROM `{$table}` {$where[0]} ORDER BY `{$orderby}` {$order}{$tie} LIMIT %d OFFSET %d" ], $where[1], [ $limit, $offset ] );

		// Custom log tables have no core API; order column is whitelisted and values pass through prepare unpacking.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $db->get_results( $db->prepare( ...$args ), ARRAY_A );

		if ( '' !== $this->dbError( $db ) ) {
			return null;
		}

		if ( ! is_array( $rows ) ) {
			return null;
		}

		return array_values( array_filter( $rows, 'is_array' ) );
	}

	/**
	 * Delete one row by id.
	 *
	 * @param int $id Row id.
	 * @return bool True on success.
	 */
	public function deleteById( int $id ): bool {
		$db = $this->connection();

		if ( null === $db || $id <= 0 ) {
			return false;
		}

		$table = LogTable::name();

		// Custom log tables have no core API, delete against the primary key.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $db->delete( $table, [ 'id' => $id ], [ '%d' ] );

		if ( false !== $ok && $ok > 0 ) {
			self::resetCache();

			return true;
		}

		return false;
	}

	/**
	 * Delete a list of ids, for admin bulk actions.
	 *
	 * @param int[] $ids Row ids.
	 * @return int Deleted row count, or QUERY_FAILED when the query failed.
	 */
	public function deleteMany( array $ids ): int {
		$db = $this->connection();

		if ( null === $db ) {
			return 0;
		}

		$clean = [];

		foreach ( $ids as $id ) {
			$id = (int) $id;

			if ( $id > 0 ) {
				$clean[] = $id;
			}
		}

		$clean = array_values( array_unique( $clean ) );

		if ( [] === $clean ) {
			return 0;
		}

		$table = LogTable::name();
		$list  = implode( ',', $clean );

		// Custom log tables have no core API, id list is cast to integers before interpolation.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$affected = $db->query( "DELETE FROM `{$table}` WHERE id IN ({$list})" );

		if ( is_int( $affected ) ) {
			if ( $affected > 0 ) {
				self::resetCache();
			}

			return $affected;
		}

		return self::QUERY_FAILED;
	}

	/**
	 * Delete one bounded batch of the oldest rows, for manual clear loops.
	 *
	 * The admin clear path calls this in a loop until the table is empty or
	 * a pass cap is hit. Never TRUNCATE, always one LIMIT batch per call.
	 *
	 * @param int $limit Rows per batch, capped at 500.
	 * @return int Deleted row count, or QUERY_FAILED when the query failed.
	 */
	public function clearAllBounded( int $limit = 500 ): int {
		$db = $this->connection();

		if ( null === $db ) {
			return 0;
		}

		$batch = max( 1, min( 500, $limit ) );
		$table = LogTable::name();

		// Custom log tables have no core API, bounded oldest first batch with an integer limit.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$affected = $db->query( $db->prepare( "DELETE FROM `{$table}` ORDER BY id ASC LIMIT %d", $batch ) );

		if ( is_int( $affected ) ) {
			if ( $affected > 0 ) {
				self::resetCache();
			}

			return $affected;
		}

		return self::QUERY_FAILED;
	}

	/**
	 * Delete rows last seen before the cutoff, oldest first, bounded.
	 *
	 * @param string $cutoff MySQL datetime, rows older than this are removed.
	 * @param int    $limit  Rows per pass, capped at 500.
	 * @return int Deleted row count, or QUERY_FAILED when the query failed.
	 */
	public function deleteOlderThan( string $cutoff, int $limit = 500 ): int {
		$db = $this->connection();

		if ( null === $db || '' === $cutoff ) {
			return 0;
		}

		$batch = max( 1, min( 500, $limit ) );
		$table = LogTable::name();

		// Custom log tables have no core API, bounded age prune with placeholders.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$affected = $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE last_accessed < %s ORDER BY last_accessed ASC, id ASC LIMIT %d", $cutoff, $batch ) );

		if ( is_int( $affected ) ) {
			if ( $affected > 0 ) {
				self::resetCache();
			}

			return $affected;
		}

		return self::QUERY_FAILED;
	}

	/**
	 * Delete the oldest rows down toward the maximum, bounded.
	 *
	 * Deletes at most the smaller of the requested limit and the overflow
	 * past a floor below the maximum, oldest first by last_accessed then id.
	 * The floor lets the count pruner clear its whole amortization margin in
	 * one pass; the default zero stops the delete exactly at the maximum.
	 * Returns zero when the table is within limit.
	 *
	 * @param int  $maxRows    Configured row limit.
	 * @param int  $limit      Rows per pass, capped at 500.
	 * @param int  $floor      Extra rows below the maximum the pass may clear, default 0.
	 * @param ?int $knownTotal Pre-counted total that skips a second COUNT(*) scan, null to recount.
	 * @return int Deleted row count, or QUERY_FAILED when the query failed.
	 */
	public function deleteOldestOver( int $maxRows, int $limit, int $floor = 0, ?int $knownTotal = null ): int {
		$db = $this->connection();

		if ( null === $db || $maxRows < 1 ) {
			return 0;
		}

		// A caller that just counted (the pruner) passes its total so one
		// full COUNT(*) scan serves both the excess math and the batch math.
		$total = $knownTotal ?? $this->count();

		if ( $total <= $maxRows ) {
			return 0;
		}

		$floor = max( 0, min( $floor, $maxRows - 1 ) );
		$batch = max( 1, min( 500, $limit ) );
		$batch = min( $batch, $total - ( $maxRows - $floor ) );
		$table = LogTable::name();

		// Custom log tables have no core API, bounded count prune with an integer limit.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$affected = $db->query( $db->prepare( "DELETE FROM `{$table}` ORDER BY last_accessed ASC, id ASC LIMIT %d", $batch ) );

		if ( is_int( $affected ) ) {
			if ( $affected > 0 ) {
				self::resetCache();
			}

			return $affected;
		}

		return self::QUERY_FAILED;
	}

	/**
	 * Active connection or null when the database is unavailable.
	 *
	 * @return \wpdb|null The result.
	 */
	private function connection() {
		if ( null !== $this->db ) {
			return $this->db;
		}

		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}

		return $wpdb;
	}

	/**
	 * Current MySQL time.
	 *
	 * @return string The result.
	 */
	private function now(): string {
		if ( function_exists( 'current_time' ) ) {
			return (string) current_time( 'mysql' );
		}

		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Build the shared WHERE clause plus params for filtered queries.
	 *
	 * @param array<string, mixed> $filters Search, min_hits.
	 * @return array{0: string, 1: list<int|string>} Clause and params.
	 */
	private function filteredWhere( array $filters ): array {
		$where  = 'WHERE 1 = %d';
		$params = [ 1 ];

		$search = trim( (string) ( $filters['search'] ?? '' ) );

		if ( '' !== $search ) {
			$where   .= ' AND uri LIKE %s';
			$params[] = '%' . $this->likeEscape( $search ) . '%';
		}

		$minHits = (int) ( $filters['min_hits'] ?? 0 );

		if ( $minHits > 0 ) {
			$where   .= ' AND hits >= %d';
			$params[] = (string) $minHits;
		}

		return [ $where, $params ];
	}

	/**
	 * Count rows for a prebuilt WHERE clause plus params.
	 *
	 * Returns null when the count query itself fails, so export callers can
	 * distinguish a database error from a legitimate zero count.
	 *
	 * @param array{0: string, 1: list<int|string>} $filtered Clause and params.
	 * @return int|null Row count, or null on database failure.
	 */
	private function countFiltered( array $filtered ): ?int {
		$db = $this->connection();

		if ( null === $db ) {
			return null;
		}

		$table = LogTable::name();
		$args  = array_merge( [ "SELECT COUNT(*) FROM `{$table}` {$filtered[0]}" ], $filtered[1] );

		// Custom log tables have no core API, count query with placeholders through prepare unpacking.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$count = $db->get_var( $db->prepare( ...$args ) );

		if ( '' !== $this->dbError( $db ) ) {
			return null;
		}

		return (int) $count;
	}

	/**
	 * Last database error for a connection, or empty string.
	 *
	 * @param object $db Database handle.
	 * @return string Error text.
	 */
	private function dbError( object $db ): string {
		return isset( $db->last_error ) ? (string) $db->last_error : '';
	}

	/**
	 * Escape a search needle for a LIKE comparison.
	 *
	 * @param string $search Raw needle.
	 * @return string Escaped needle.
	 */
	private function likeEscape( string $search ): string {
		$db = $this->connection();

		if ( null !== $db && method_exists( $db, 'esc_like' ) ) {
			return (string) $db->esc_like( $search );
		}

		return addcslashes( $search, '_%\\' );
	}
}
