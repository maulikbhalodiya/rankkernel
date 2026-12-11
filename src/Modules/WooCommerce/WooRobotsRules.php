<?php
/**
 * WooCommerce robots additions: transactional noindex and archive suppression.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Extra robots directives for WooCommerce contexts (WO-007, WO-022).
 *
 * Transactional pages (cart, checkout, account, order-received endpoints)
 * carry no ranking value and leak private intent into the index, so they
 * noindex by default with an opt-out (WO-007). Native behavior was verified
 * first: this rule only ADDS noindex, it never removes one, so whatever
 * WooCommerce core or another plugin already emits survives through the
 * most-restrictive merge in HeadRenderer. Out-of-stock products stay
 * indexable by default (WO-033): stock status never appears here.
 *
 * Archive suppression (WO-022): empty product category and product tag
 * archives noindex by default, so thin listing pages do not compete with
 * real category pages. The listing itself stays the theme's job; this only
 * governs the directive, and sitemap exclusion stays a separate decision
 * in WooSitemapRules.
 */
final class WooRobotsRules {
	/**
	 * Product taxonomies covered by archive suppression.
	 *
	 * @var string[]
	 */
	public const PRODUCT_TAXONOMIES = [ 'product_cat', 'product_tag' ];

	/**
	 * Settings store, injected in tests.
	 *
	 * @var WooSettings|null
	 */
	private static ?WooSettings $settings = null;

	/**
	 * No instances.
	 */
	private function __construct() {
	}

	/**
	 * Inject a settings store, used by tests.
	 *
	 * @param WooSettings|null $settings Settings store or null to reset.
	 */
	public static function setSettings( ?WooSettings $settings ): void {
		self::$settings = $settings;
	}

	/**
	 * Extra directives for the current request, merge-only.
	 *
	 * Every key returned is restrictive (noindex). Callers merge these into
	 * the existing directive map without ever clearing a flag, and an empty
	 * map means this request needs nothing beyond the core payload rules.
	 *
	 * @param mixed $ctx Request context, used for type and queried id.
	 * @return array<string, bool> Directive flags to add.
	 */
	public static function directives( mixed $ctx ): array {
		if ( ! WooGate::active() ) {
			return [];
		}

		$out = [];

		if ( self::isTransactional() ) {
			if ( true === self::store()->get( 'transactional_noindex', true ) ) {
				$out['noindex'] = true;
			}
		} elseif ( self::isEmptyProductArchive( $ctx ) ) {
			if ( true === self::store()->get( 'archive_empty_noindex', true ) ) {
				$out['noindex'] = true;
			}
		}

		return $out;
	}

	/**
	 * Whether the current request is a transactional WooCommerce page.
	 *
	 * Cart, checkout, account and order-received endpoints count. Every
	 * conditional is function-guarded so the check is false, never fatal,
	 * when WooCommerce is absent.
	 *
	 * @return bool The result.
	 */
	public static function isTransactional(): bool {
		return self::conditionalTrue( 'is_cart' )
			|| self::conditionalTrue( 'is_checkout' )
			|| self::conditionalTrue( 'is_account_page' );
	}

	/**
	 * One guarded WooCommerce conditional tag.
	 *
	 * @param string $tag Conditional tag name.
	 * @return bool True only when the tag exists and reports true.
	 */
	private static function conditionalTrue( string $tag ): bool {
		if ( ! function_exists( $tag ) || ! is_callable( $tag ) ) {
			return false;
		}

		return (bool) call_user_func( $tag );
	}

	/**
	 * Whether the current request is an empty product taxonomy archive.
	 *
	 * Reads the already-loaded queried object count, never a new query. An
	 * unreadable object or count reads as non-empty so the rule fails open
	 * toward indexable.
	 *
	 * @param mixed $ctx Request context.
	 * @return bool The result.
	 */
	private static function isEmptyProductArchive( mixed $ctx ): bool {
		if ( ! is_object( $ctx ) || ! method_exists( $ctx, 'queriedType' ) || ! method_exists( $ctx, 'queriedId' ) ) {
			return false;
		}

		if ( 'term' !== $ctx->queriedType() ) {
			return false;
		}

		$termId = $ctx->queriedId();

		if ( $termId <= 0 || ! function_exists( 'get_term' ) ) {
			return false;
		}

		$term = get_term( $termId );

		if ( ! is_object( $term ) ) {
			return false;
		}

		$vars     = get_object_vars( $term );
		$taxonomy = isset( $vars['taxonomy'] ) ? (string) $vars['taxonomy'] : '';

		if ( ! in_array( $taxonomy, self::PRODUCT_TAXONOMIES, true ) ) {
			return false;
		}

		return isset( $vars['count'] ) && 0 === (int) $vars['count'];
	}

	/**
	 * Settings store, lazily built.
	 *
	 * @return WooSettings The result.
	 */
	private static function store(): WooSettings {
		if ( null === self::$settings ) {
			self::$settings = new WooSettings();
		}

		return self::$settings;
	}
}
