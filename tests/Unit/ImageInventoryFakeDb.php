<?php
/**
 * In memory wpdb double for Image SEO inventory tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

/**
 * Minimal behavioral fake for the attachment aggregate query.
 *
 * Answers the single GROUP BY count query from attachment rows staged
 * in memory, ignoring trash and non image mime types like the real
 * query does.
 */
final class ImageInventoryFakeDb {
	/**
	 * Table name for posts.
	 *
	 * @var string
	 */
	public string $posts = 'wp_posts';

	/**
	 * Table name for postmeta.
	 *
	 * @var string
	 */
	public string $postmeta = 'wp_postmeta';

	/**
	 * Attachment rows keyed by id.
	 *
	 * @var array<int, array{mime: string, status: string}>
	 */
	public array $attachments = [];

	/**
	 * Answer the aggregate count query.
	 *
	 * @param string $query  SQL query, ignored beyond matching the aggregate shape.
	 * @param mixed  $output Output type, ARRAY_A rows are returned.
	 * @return array<int, array<string, string>> Rows with st and c keys.
	 */
	public function get_results( $query = null, $output = null ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- test double mirrors the $wpdb method signature.
		$counts = [
			'missing' => 0,
			'empty'   => 0,
			'present' => 0,
		];

		foreach ( $this->attachments as $attachment ) {
			if ( 0 !== strpos( (string) ( $attachment['mime'] ?? '' ), 'image/' ) ) {
				continue;
			}

			$status = (string) ( $attachment['status'] ?? 'missing' );

			if ( array_key_exists( $status, $counts ) ) {
				++$counts[ $status ];
			}
		}

		$rows = [];

		foreach ( $counts as $status => $count ) {
			$rows[] = [
				'st' => $status,
				'c'  => (string) $count,
			];
		}

		return $rows;
	}
}
