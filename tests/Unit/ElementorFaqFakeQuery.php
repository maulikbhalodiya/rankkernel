<?php
/**
 * Singular fake query for Elementor FAQ unit tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

/**
 * Fake singular query resolving to post 42.
 */
final class ElementorFaqFakeQuery extends \WP_Query {
	/**
	 * Whether the query is singular.
	 *
	 * @param mixed $post Unused.
	 * @return bool The result.
	 */
	public function is_singular( $post = '' ): bool {
		unset( $post );

		return true;
	}

	/**
	 * Get the queried object id.
	 *
	 * @return int The result.
	 */
	public function get_queried_object_id(): int {
		return 42;
	}
}
