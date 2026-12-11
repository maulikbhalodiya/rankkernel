<?php
/**
 * Fake Woo product attribute for adapter tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit\Support;

/**
 * Fake Woo product attribute exposing the options shape.
 */
final class WooAdapterFakeAttribute {
	/**
	 * Attribute name.
	 *
	 * @var string
	 */
	private readonly string $name;

	/**
	 * Attribute options.
	 *
	 * @var list<string>
	 */
	private readonly array $options;

	/**
	 * Constructor.
	 *
	 * @param string   $name    Attribute name.
	 * @param string[] $options Attribute options.
	 */
	public function __construct( string $name, array $options ) {
		$this->name    = $name;
		$this->options = $options;
	}

	/**
	 * Attribute name.
	 *
	 * @return string Name.
	 */
	public function get_name(): string {
		return $this->name;
	}

	/**
	 * Attribute options.
	 *
	 * @return list<string> Options.
	 */
	public function get_options(): array {
		return $this->options;
	}
}
