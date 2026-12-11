<?php
/**
 * WooRobotsRules tests: transactional noindex and empty archive suppression.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooRobotsRules;

/**
 * WooRobotsRules Test.
 */
final class WooRobotsRulesTest extends TestCase {
	/**
	 * Conditional tag results.
	 *
	 * @var array<string, bool>
	 */
	private array $conds = [];

	/**
	 * Term objects by id.
	 *
	 * @var array<int, object|false>
	 */
	private array $terms = [];

	/**
	 * Stored WooCommerce settings option.
	 *
	 * @var array<string, mixed>
	 */
	private array $wooOption = [];

	/**
	 * Minimal context double.
	 *
	 * @var object|null
	 */
	private ?object $ctx = null;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->conds     = [];
		$this->terms     = [];
		$this->wooOption = [];
		$this->ctx       = null;

		WooGate::resetCache();
		WooRobotsRules::setSettings( null );

		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				if ( 'rankkernel_woocommerce' === $key ) {
					return $this->wooOption;
				}

				return $fallback;
			}
		);
		Functions\when( 'is_cart' )->alias( fn (): bool => ! empty( $this->conds['cart'] ) );
		Functions\when( 'is_checkout' )->alias( fn (): bool => ! empty( $this->conds['checkout'] ) );
		Functions\when( 'is_account_page' )->alias( fn (): bool => ! empty( $this->conds['account'] ) );
		Functions\when( 'get_term' )->alias(
			function ( int $termId ): mixed {
				return $this->terms[ $termId ] ?? false;
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		WooRobotsRules::setSettings( null );
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a context double.
	 *
	 * @param string $type Queried type.
	 * @param int    $id   Queried id.
	 * @return object Context double.
	 */
	private function context( string $type, int $id ): object {
		return new class( $type, $id ) {
			/**
			 * Constructor.
			 *
			 * @param string $type Queried type.
			 * @param int    $id   Queried id.
			 */
			public function __construct( private readonly string $type, private readonly int $id ) {
			}

			/**
			 * Queried type.
			 *
			 * @return string The result.
			 */
			public function queriedType(): string {
				return $this->type;
			}

			/**
			 * Queried id.
			 *
			 * @return int The result.
			 */
			public function queriedId(): int {
				return $this->id;
			}
		};
	}

	/**
	 * Transactional pages noindex by default.
	 */
	public function test_cart_noindexes_by_default(): void {
		$this->conds['cart'] = true;

		$this->assertSame( [ 'noindex' => true ], WooRobotsRules::directives( $this->context( 'post', 5 ) ) );
		$this->assertTrue( WooRobotsRules::isTransactional() );
	}

	/**
	 * Checkout and account pages noindex too.
	 */
	public function test_checkout_and_account_noindex(): void {
		$this->conds['checkout'] = true;

		$this->assertSame( [ 'noindex' => true ], WooRobotsRules::directives( $this->context( 'post', 6 ) ) );

		$this->conds = [ 'account' => true ];

		$this->assertSame( [ 'noindex' => true ], WooRobotsRules::directives( $this->context( 'post', 7 ) ) );
	}

	/**
	 * The transactional rule opts out cleanly.
	 */
	public function test_transactional_opt_out(): void {
		$this->conds['cart'] = true;
		$this->wooOption     = [ 'transactional_noindex' => false ];

		$this->assertSame( [], WooRobotsRules::directives( $this->context( 'post', 5 ) ) );
	}

	/**
	 * Empty product category archives noindex by default.
	 */
	public function test_empty_product_cat_noindexes(): void {
		$term           = new \stdClass();
		$term->term_id  = 11;
		$term->taxonomy = 'product_cat';
		$term->count    = 0;

		$this->terms[11] = $term;

		$this->assertSame( [ 'noindex' => true ], WooRobotsRules::directives( $this->context( 'term', 11 ) ) );
	}

	/**
	 * Non-empty archives and other taxonomies stay indexable.
	 */
	public function test_non_empty_archive_stays_indexable(): void {
		$full           = new \stdClass();
		$full->term_id  = 12;
		$full->taxonomy = 'product_cat';
		$full->count    = 4;

		$this->terms[12] = $full;

		$this->assertSame( [], WooRobotsRules::directives( $this->context( 'term', 12 ) ) );

		$other           = new \stdClass();
		$other->term_id  = 13;
		$other->taxonomy = 'category';
		$other->count    = 0;

		$this->terms[13] = $other;

		$this->assertSame( [], WooRobotsRules::directives( $this->context( 'term', 13 ) ) );
	}

	/**
	 * The empty-archive rule opts out cleanly.
	 */
	public function test_empty_archive_opt_out(): void {
		$term           = new \stdClass();
		$term->term_id  = 14;
		$term->taxonomy = 'product_tag';
		$term->count    = 0;

		$this->terms[14] = $term;
		$this->wooOption = [ 'archive_empty_noindex' => false ];

		$this->assertSame( [], WooRobotsRules::directives( $this->context( 'term', 14 ) ) );
	}

	/**
	 * A closed gate adds nothing, and the map stays merge-only.
	 */
	public function test_closed_gate_adds_nothing(): void {
		$this->conds['cart'] = true;

		WooGate::resetCache();

		Functions\when( 'get_option' )->alias(
			static fn ( string $key, mixed $fallback = false ): mixed => $fallback
		);

		WooGate::resetCache();

		$this->assertSame( [], WooRobotsRules::directives( $this->context( 'post', 5 ) ) );
	}
}
