<?php
/**
 * Elementor document double for save bridge unit tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

/**
 * Minimal Elementor document double exposing the main post id.
 */
final class ElementorDocumentDouble {
	/**
	 * Constructor.
	 *
	 * @param int $postId Post id.
	 */
	public function __construct( private readonly int $postId ) {
	}

	/**
	 * Get the main post id.
	 *
	 * @return int The result.
	 */
	public function get_main_id(): int {
		return $this->postId;
	}
}
