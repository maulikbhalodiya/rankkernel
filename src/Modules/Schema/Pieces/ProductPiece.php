<?php
/**
 * Product piece.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Schema\Pieces;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\Metadata\Context;
use RankKernel\Modules\Schema\PieceInterface;
use RankKernel\Modules\Schema\SchemaTypes;
use RankKernel\Modules\WooCommerce\WooGate;
use RankKernel\Modules\WooCommerce\WooProductAdapter;
use RankKernel\Modules\WooCommerce\WooSchemaSettings;
use RankKernel\Settings\SettingsStore;

/**
 * Product as a Product node.
 *
 * Needed when the payload type is Product and a name resolves, or when
 * the automatic type falls back on a live WooCommerce product page.
 * Reads headline, description, price, priceCurrency, availability, sku,
 * ratingValue, and reviewCount from the payload fields, with WooCommerce
 * values filling the gaps through the readWooFields seam and the shared
 * product adapter. Payload field overrides always win over Woo values.
 * Offers appear only with a numeric price, currency is omitted unless
 * it is a 3 letter code, availability defaults to InStock on the legacy
 * path only, and the aggregate rating appears only when both the value
 * and the count are valid.
 *
 * Woo enrichment, all factual and bounded: brand through the payload,
 * custom brand, brand taxonomy, then adapter chain; manufacturer and
 * seller from explicit names only, never inferred, and dropped when
 * they duplicate the brand; GTIN read from the payload or the
 * configured meta key with format and check digit validation, never
 * from an MPN; weight and dimensions with real units only; gallery
 * images bounded with missing attachments skipped; approved reviews
 * capped at 5 with no duplicates; variable products as a single
 * ProductGroup with an AggregateOffer and per variant nodes; ISBN to
 * Book only behind the explicit setting.
 */
class ProductPiece implements PieceInterface {
	/**
	 * Maximum reviews attached to one product node.
	 */
	public const MAX_REVIEWS = 5;

	/**
	 * Maximum variant nodes rendered on one product group.
	 */
	public const MAX_VARIANT_NODES = 25;

	/**
	 * Maximum archive items rendered in one listing node.
	 */
	public const MAX_ARCHIVE_ITEMS = 10;

	/**
	 * Explicit attribute key to schema property map for variesBy.
	 *
	 * Exact keys only, never substring matched, and only honored when
	 * the same key sits in the configured attribute allowlist.
	 *
	 * @var array<string, string>
	 */
	private const VARIES_MAP = [
		'pa_color'    => 'color',
		'color'       => 'color',
		'pa_size'     => 'size',
		'size'        => 'size',
		'pa_material' => 'material',
		'material'    => 'material',
		'pa_pattern'  => 'pattern',
		'pattern'     => 'pattern',
		'pa_flavor'   => 'flavor',
		'flavor'      => 'flavor',
		'pa_style'    => 'style',
		'style'       => 'style',
	];

	/**
	 * Weight unit to UN/CEFACT unit code map.
	 *
	 * @var array<string, string>
	 */
	private const WEIGHT_UNITS = [
		'kg'  => 'KGM',
		'g'   => 'GRM',
		'lbs' => 'LBR',
		'oz'  => 'ONZ',
	];

	/**
	 * Dimension unit to UN/CEFACT unit code map.
	 *
	 * @var array<string, string>
	 */
	private const DIMENSION_UNITS = [
		'm'  => 'MTR',
		'cm' => 'CMT',
		'mm' => 'MMT',
		'in' => 'INH',
		'yd' => 'YRD',
	];
	/**
	 * Settings store.
	 *
	 * @var SettingsStore
	 */
	private readonly SettingsStore $settings;

	/**
	 * WooCommerce schema settings.
	 *
	 * @var WooSchemaSettings
	 */
	private readonly WooSchemaSettings $wooSettings;

	/**
	 * Adapter memo, keyed by product id.
	 *
	 * @var array<int, WooProductAdapter|null>
	 */
	private array $adapterMemo = [];

	/**
	 * Single-slot memo for Woo fields, keyed by queried id.
	 *
	 * @var int|null
	 */
	private ?int $wooMemoId = null;

	/**
	 * Memoized Woo fields for the slot above.
	 *
	 * @var array<string, string>
	 */
	private array $wooMemo = [];

	/**
	 * Constructor.
	 *
	 * @param SettingsStore|null     $settings    Optional settings store.
	 * @param WooSchemaSettings|null $wooSettings Optional Woo schema settings.
	 */
	public function __construct( ?SettingsStore $settings = null, ?WooSchemaSettings $wooSettings = null ) {
		$this->settings    = $settings ?? new SettingsStore();
		$this->wooSettings = $wooSettings ?? new WooSchemaSettings();
	}

	/**
	 * Get piece id.
	 *
	 * @return string The result.
	 */
	public function getId(): string {
		return 'product';
	}

	/**
	 * Whether the piece is needed.
	 *
	 * An explicit article family selection wins over the product
	 * mapping, so our graph yields and single ownership holds. The
	 * valid entity still builds for the native suppression verdict,
	 * keeping native Product output off the explicit article page.
	 *
	 * @param Context $ctx Request context.
	 * @return bool The result.
	 */
	public function isNeeded( Context $ctx ): bool {
		$effective = SchemaHelpers::effectiveType( $ctx, $this->settings );

		if ( ! SchemaTypes::mapsToProduct( $effective ) ) {
			return false;
		}

		if ( SchemaTypes::isArticleFamily( $effective ) && $this->hasExplicitSelection( $ctx ) ) {
			return false;
		}

		return $this->isComplete( $ctx );
	}

	/**
	 * Whether the automatic Article node must yield to our product family.
	 *
	 * True only when our valid product entity renders for the page and
	 * the effective article type is automatic, with no explicit payload
	 * type and no explicit per post type default. Explicit selections
	 * always win and are never suppressed. Call only when the schema
	 * printing module is on, mirroring the WooCommerceModule native
	 * suppression filter, so a disabled schema module keeps native
	 * output in place. An invalid or absent ours reads false, so
	 * native output survives exactly like the native verdict.
	 *
	 * @param Context $ctx Request context.
	 * @return bool True only when the automatic Article must be suppressed.
	 */
	public function shouldSuppressAutomaticArticle( Context $ctx ): bool {
		if ( ! $this->shouldSuppressNative( $ctx ) ) {
			return false;
		}

		if ( ! SchemaTypes::isArticleFamily( SchemaHelpers::effectiveType( $ctx, $this->settings ) ) ) {
			return false;
		}

		return ! $this->hasExplicitSelection( $ctx );
	}

	/**
	 * Whether a manual schema type selection exists for the page.
	 *
	 * Reads the payload type first, then the per post type default,
	 * through the central hierarchy, so the verdict agrees with the
	 * effective type the pieces render.
	 *
	 * @param Context $ctx Request context.
	 * @return bool True when the author explicitly selected a type.
	 */
	private function hasExplicitSelection( Context $ctx ): bool {
		$payload = SchemaHelpers::payloadType( $ctx );

		$postType = '';
		$postId   = $ctx->queriedId();

		if ( 0 < $postId && function_exists( 'get_post_type' ) && is_callable( 'get_post_type' ) ) {
			$slug = call_user_func( 'get_post_type', $postId );

			if ( is_string( $slug ) ) {
				$postType = trim( $slug );
			}
		}

		$default = '';

		if ( '' !== $postType ) {
			$default = trim( (string) $this->settings->get( 'schema_default_' . $postType, '' ) );
		}

		return SchemaTypes::hasExplicitSelection( $payload, $default );
	}

	/**
	 * Whether the type can produce a complete node.
	 *
	 * A node missing the properties Google requires for its rich result is
	 * published to every consumer and fails validation in Search Console, so
	 * an incomplete node is never emitted. The metabox warns about the same
	 * field set through SchemaTypes::requiredFields, so an author is told
	 * rather than silently losing the entity.
	 *
	 * A WooCommerce backed product carries its price and rating in Woo data
	 * rather than in the payload, so those are folded in first. Otherwise a
	 * real store product would read as incomplete and would lose its Product
	 * entity entirely. The shared adapter fills the same gaps when the
	 * legacy seam has nothing to say.
	 *
	 * @param Context $ctx Request context.
	 * @return bool True when the node can be emitted.
	 */
	private function isComplete( Context $ctx ): bool {
		$fields = SchemaHelpers::resolvedFields( $ctx );

		if ( $this->isWooCommerceAvailable() ) {
			$woo = $this->memoizedWooFields( $ctx->queriedId() );

			foreach ( [ 'price', 'ratingValue', 'datePublished' ] as $key ) {
				$value = isset( $woo[ $key ] ) ? trim( (string) $woo[ $key ] ) : '';

				if ( '' !== $value && '' === trim( (string) ( $fields[ $key ] ?? '' ) ) ) {
					$fields[ $key ] = $value;
				}
			}
		}

		$adapter = $this->memoizedAdapter( $ctx->queriedId() );

		if ( null !== $adapter ) {
			if ( '' === trim( (string) ( $fields['price'] ?? '' ) ) ) {
				$price = $adapter->getPrice();

				if ( null !== $price ) {
					$fields['price'] = $price;
				}
			}

			if ( '' === trim( (string) ( $fields['ratingValue'] ?? '' ) ) ) {
				$rating = $adapter->getRatingValue();

				if ( null !== $rating ) {
					$fields['ratingValue'] = (string) $rating;
				}
			}

			if ( '' === trim( (string) ( $fields['reviewCount'] ?? '' ) ) ) {
				$count = $adapter->getReviewCount();

				if ( 0 < $count ) {
					$fields['reviewCount'] = (string) $count;
				}
			}
		}

		return SchemaTypes::isComplete( 'Product', $fields );
	}

	/**
	 * Build the Product node.
	 *
	 * Emits a single Product family node per page, never duplicates: a
	 * variable product renders one ProductGroup, every other product
	 * renders one Product, and an ISBN backed product renders one Book
	 * only behind the explicit setting. Payload fields win over every
	 * Woo source at each property. No result memo lives here: the
	 * adapter and Woo seams memoize their own loads, while the payload
	 * may legitimately differ between Context instances.
	 *
	 * @param Context $ctx Request context.
	 * @return array<string, mixed>
	 */
	public function build( Context $ctx ): array {
		return $this->buildUncached( $ctx );
	}

	/**
	 * Build the Product node without the memo.
	 *
	 * @param Context $ctx Request context.
	 * @return array<string, mixed>
	 */
	private function buildUncached( Context $ctx ): array {
		if ( ! SchemaTypes::mapsToProduct( SchemaHelpers::effectiveType( $ctx, $this->settings ) ) ) {
			return [];
		}

		$fields = SchemaHelpers::fields( $ctx );
		$name   = SchemaHelpers::headline( $ctx, $fields );

		if ( '' === $name ) {
			return [];
		}

		if ( ! $this->isComplete( $ctx ) ) {
			return [];
		}

		$permalink = $ctx->permalink();

		if ( '' === $permalink ) {
			return [];
		}

		$postId  = $ctx->queriedId();
		$adapter = $this->memoizedAdapter( $postId );

		$isbn = $this->resolveIsbn( $fields, $postId );

		if ( '' !== $isbn && true === $this->wooSettings->get( 'isbn_to_book', false ) ) {
			return $this->bookNode( $ctx, $fields, $name, $permalink, $isbn );
		}

		if ( null !== $adapter && 'variable' === $adapter->getType() ) {
			return $this->productGroupNode( $ctx, $fields, $adapter, $name, $permalink, $postId );
		}

		return $this->productNode( $ctx, $fields, $adapter, $name, $permalink, $postId );
	}

	/**
	 * Whether our valid entity renders, the native suppression signal.
	 *
	 * Sibling lanes hook WooCommerce native Product JSON-LD output with
	 * this verdict: suppress the native block only when our replacement
	 * is valid and rendered. Email and unrelated schema are never ours
	 * to touch, and an invalid ours keeps the native output in place.
	 *
	 * @param Context $ctx Request context.
	 * @return bool True only when build() emits a valid entity.
	 */
	public function shouldSuppressNative( Context $ctx ): bool {
		return [] !== $this->build( $ctx );
	}

	/**
	 * Archive listing node, only when the listing supports it.
	 *
	 * Returns a plain ItemList with no carousel markup, and only when a
	 * live WooCommerce product listing conditional reports true and the
	 * caller supplies at least one typed item. Anything else returns an
	 * empty array, so archives stay suppressed by default.
	 *
	 * @param Context           $ctx   Request context.
	 * @param array<int, mixed> $items Candidate item nodes.
	 * @return array<string, mixed>
	 */
	public function archiveList( Context $ctx, array $items ): array {
		if ( ! $this->listingSupported() ) {
			return [];
		}

		$valid = [];

		foreach ( $items as $item ) {
			if ( count( $valid ) >= self::MAX_ARCHIVE_ITEMS ) {
				break;
			}

			if ( ! is_array( $item ) ) {
				continue;
			}

			$type = $item['@type'] ?? '';

			if ( ! is_string( $type ) || '' === trim( $type ) ) {
				continue;
			}

			$valid[] = $item;
		}

		if ( [] === $valid ) {
			return [];
		}

		$permalink = $ctx->permalink();

		if ( '' === $permalink ) {
			return [];
		}

		$elements = [];

		foreach ( array_values( $valid ) as $index => $item ) {
			$elements[] = [
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'item'     => $item,
			];
		}

		return [
			'@type'           => 'ItemList',
			'@id'             => $permalink . '#itemlist',
			'itemListElement' => $elements,
		];
	}

	/**
	 * Whether a live WooCommerce product listing conditional holds.
	 *
	 * Each tag is guarded, so the check stays inert when Woo is absent.
	 * Tags travel as single literals exactly like the detector seam, so
	 * the optional dependency stays invisible to static analysis.
	 *
	 * @return bool True only on a supported product listing.
	 */
	private function listingSupported(): bool {
		/**
		 * Conditional tag name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$shop = 'is_shop';

		if ( function_exists( $shop ) && is_callable( $shop ) && (bool) call_user_func( $shop ) ) {
			return true;
		}

		/**
		 * Conditional tag name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$taxonomy = 'is_product_taxonomy';

		if ( function_exists( $taxonomy ) && is_callable( $taxonomy ) && (bool) call_user_func( $taxonomy ) ) {
			return true;
		}

		$archive = 'is_post_type_archive';

		if ( function_exists( $archive ) && is_callable( $archive ) ) {
			try {
				if ( (bool) call_user_func( $archive, 'product' ) ) {
					return true;
				}
			} catch ( \Throwable $ignored ) {
				unset( $ignored );
			}
		}

		return false;
	}

	/**
	 * Whether the WooCommerce path applies on this request.
	 *
	 * Isolated so tests can force the path through a subclass without
	 * loading WooCommerce. Production returns true only when the
	 * WooCommerce class is already loaded.
	 *
	 * @return bool The result.
	 */
	protected function isWooCommerceAvailable(): bool {
		return class_exists( 'WooCommerce', false );
	}

	/**
	 * Build the single product node for non variable products.
	 *
	 * @param Context                $ctx       Request context.
	 * @param array<string, string>  $fields    Manual overrides.
	 * @param WooProductAdapter|null $adapter   Woo product adapter.
	 * @param string                 $name      Product name.
	 * @param string                 $permalink Product URL.
	 * @param int                    $postId    Current post id.
	 * @return array<string, mixed>
	 */
	private function productNode( Context $ctx, array $fields, ?WooProductAdapter $adapter, string $name, string $permalink, int $postId ): array {
		$woo = $this->isWooCommerceAvailable() ? $this->memoizedWooFields( $postId ) : [];

		$node = [
			'@type' => 'Product',
			'@id'   => $permalink . '#product',
			'name'  => $name,
		];

		$node['mainEntityOfPage'] = $permalink;

		$description = SchemaHelpers::description( $ctx, $fields );

		if ( '' !== $description ) {
			$node['description'] = $description;
		}

		$images = $this->productImages( $ctx, $adapter );

		if ( 1 === count( $images ) ) {
			$node['image'] = $images[0];
		} elseif ( [] !== $images ) {
			$node['image'] = array_values( $images );
		}

		$sku = $this->productSku( $fields, $woo, $adapter );

		if ( '' !== $sku ) {
			$node['sku'] = $sku;
		}

		$brand = $this->brandName( $fields, $postId, $adapter );

		if ( null !== $brand ) {
			$node['brand'] = [
				'@type' => 'Brand',
				'name'  => $brand,
			];
		}

		$category = $this->categoryName( $fields, $adapter );

		if ( '' !== $category ) {
			$node['category'] = $category;
		}

		$gtin = $this->gtinValue( $fields, $postId );

		if ( '' !== $gtin ) {
			$node[ self::gtinProperty( $gtin ) ] = $gtin;
		}

		$mpn = trim( $fields['mpn'] ?? '' );

		if ( '' !== $mpn ) {
			$node['mpn'] = $mpn;
		}

		$weight = $this->weightNode( $adapter );

		if ( [] !== $weight ) {
			$node['weight'] = $weight;
		}

		foreach ( $this->dimensionNodes( $adapter ) as $key => $measure ) {
			$node[ $key ] = $measure;
		}

		$manufacturer = $this->manufacturerName( $fields, $brand );

		if ( null !== $manufacturer ) {
			$node['manufacturer'] = [
				'@type' => 'Organization',
				'name'  => $manufacturer,
			];
		}

		$seller = $this->sellerNode( $fields, $brand, $manufacturer );

		if ( [] !== $seller ) {
			$node['seller'] = $seller;
		}

		$offers = $this->offers( $fields, $woo, $adapter );

		if ( [] !== $offers ) {
			$node['offers'] = $offers;
		}

		$rating = SchemaHelpers::aggregateRating( $this->ratingFields( $fields, $woo, $adapter ) );

		if ( [] !== $rating ) {
			$node['aggregateRating'] = $rating;
		}

		$reviews = $this->productReviews( $permalink, $postId, $adapter );

		if ( [] !== $reviews ) {
			$node['review'] = $reviews;
		}

		return $node;
	}

	/**
	 * Resolve the SKU, payload wins over Woo sources.
	 *
	 * @param array<string, string>  $fields  Manual overrides.
	 * @param array<string, string>  $woo     WooCommerce values.
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return string The result.
	 */
	private function productSku( array $fields, array $woo, ?WooProductAdapter $adapter ): string {
		$sku = trim( $fields['sku'] ?? $woo['sku'] ?? '' );

		if ( '' !== $sku ) {
			return $sku;
		}

		if ( null !== $adapter ) {
			return (string) ( $adapter->getSku() ?? '' );
		}

		return '';
	}

	/**
	 * Resolve the brand name through the WOO chain.
	 *
	 * Payload first, then the custom brand setting, then the brand
	 * taxonomy term, then the adapter brand. Nothing is inferred.
	 * The settings, taxonomy, and adapter steps are adapter-derived
	 * enrichment behind the module gate: a closed gate keeps a payload
	 * brand but never adds a Woo brand.
	 *
	 * @param array<string, string>  $fields  Manual overrides.
	 * @param int                    $postId  Current post id.
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return string|null Brand name or null.
	 */
	private function brandName( array $fields, int $postId, ?WooProductAdapter $adapter ): ?string {
		$payload = trim( $fields['brand'] ?? '' );

		if ( '' !== $payload ) {
			return $payload;
		}

		if ( ! $this->wooEnrichmentAllowed() ) {
			return null;
		}

		$custom = trim( (string) $this->wooSettings->get( 'custom_brand', '' ) );

		if ( '' !== $custom ) {
			return $custom;
		}

		$term = $this->brandTerm( $postId );

		if ( null !== $term ) {
			return $term;
		}

		if ( null !== $adapter ) {
			return $adapter->getBrand();
		}

		return null;
	}

	/**
	 * Read the first brand taxonomy term name, bounded to one term.
	 *
	 * @param int $postId Current post id.
	 * @return string|null Term name or null.
	 */
	private function brandTerm( int $postId ): ?string {
		if ( 0 >= $postId ) {
			return null;
		}

		$taxonomy = trim( (string) $this->wooSettings->get( 'brand_taxonomy', '' ) );

		if ( '' === $taxonomy ) {
			return null;
		}

		/**
		 * Lookup function name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$lookup = 'wp_get_post_terms';

		if ( ! function_exists( $lookup ) || ! is_callable( $lookup ) ) {
			return null;
		}

		$terms = call_user_func( $lookup, $postId, $taxonomy, [ 'fields' => 'names' ] );

		if ( ! is_array( $terms ) ) {
			return null;
		}

		foreach ( $terms as $term ) {
			$name = self::termName( $term );

			if ( null !== $name ) {
				return $name;
			}
		}

		return null;
	}

	/**
	 * Read a term name from a string or object term row.
	 *
	 * The mixed boundary keeps the guards honest for every shape the
	 * taxonomy lookup may return.
	 *
	 * @param mixed $term Raw term row.
	 * @return string|null Term name or null.
	 */
	private static function termName( mixed $term ): ?string {
		if ( is_string( $term ) ) {
			$name = trim( $term );

			return '' !== $name ? $name : null;
		}

		if ( is_object( $term ) ) {
			$asArray = (array) $term;
			$name    = $asArray['name'] ?? null;

			if ( is_string( $name ) && '' !== trim( $name ) ) {
				return trim( $name );
			}
		}

		return null;
	}

	/**
	 * Resolve the category name, payload wins over the adapter slug.
	 *
	 * @param array<string, string>  $fields  Manual overrides.
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return string The result.
	 */
	private function categoryName( array $fields, ?WooProductAdapter $adapter ): string {
		$payload = trim( $fields['category'] ?? '' );

		if ( '' !== $payload ) {
			return $payload;
		}

		if ( null === $adapter ) {
			return '';
		}

		$slugs = $adapter->getCategories();

		if ( [] === $slugs ) {
			return '';
		}

		$slug = $slugs[0];

		if ( ! function_exists( 'get_term_by' ) || ! is_callable( 'get_term_by' ) ) {
			return $slug;
		}

		/**
		 * Lookup function name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$lookup = 'get_term_by';

		$name = self::termName( call_user_func( $lookup, 'slug', $slug, 'product_cat' ) );

		if ( null !== $name ) {
			return $name;
		}

		return $slug;
	}

	/**
	 * Resolve the manufacturer name from explicit names only.
	 *
	 * The payload manufacturer wins over the factual setting. A name
	 * that duplicates the brand is dropped, so the two identities are
	 * never conflated. Brands are never mined for a manufacturer.
	 * The settings fallback is adapter-derived enrichment behind the
	 * module gate: a closed gate keeps a payload name but never adds
	 * a Woo setting name.
	 *
	 * @param array<string, string> $fields Manual overrides.
	 * @param string|null           $brand  Resolved brand name.
	 * @return string|null Manufacturer name or null.
	 */
	private function manufacturerName( array $fields, ?string $brand ): ?string {
		$factual = trim( $fields['manufacturer'] ?? '' );

		if ( '' === $factual && $this->wooEnrichmentAllowed() ) {
			$factual = trim( (string) $this->wooSettings->get( 'manufacturer', '' ) );
		}

		if ( '' === $factual ) {
			return null;
		}

		if ( null !== $brand && strtolower( $factual ) === strtolower( $brand ) ) {
			return null;
		}

		return $factual;
	}

	/**
	 * Build the seller node from explicit names only.
	 *
	 * The payload seller wins over the factual retailer setting. When
	 * no explicit name exists the seller is omitted entirely rather
	 * than invented from the site name. A name that duplicates the
	 * brand or the manufacturer falls back to the bare organization
	 * ref, keeping the identities distinct. The settings fallback is
	 * adapter-derived enrichment behind the module gate: a closed gate
	 * keeps a payload name but never adds a Woo setting name.
	 *
	 * @param array<string, string> $fields       Manual overrides.
	 * @param string|null           $brand        Resolved brand name.
	 * @param string|null           $manufacturer Resolved manufacturer name.
	 * @return array<string, mixed>
	 */
	private function sellerNode( array $fields, ?string $brand, ?string $manufacturer ): array {
		$name = trim( $fields['seller'] ?? '' );

		if ( '' === $name && $this->wooEnrichmentAllowed() ) {
			$name = trim( (string) $this->wooSettings->get( 'retailer', '' ) );
		}

		if ( '' === $name ) {
			return [];
		}

		foreach ( [ $brand, $manufacturer ] as $other ) {
			if ( null !== $other && '' !== $other && strtolower( $name ) === strtolower( $other ) ) {
				return [ '@id' => SchemaHelpers::orgId() ];
			}
		}

		return [
			'@type' => 'Organization',
			'name'  => $name,
		];
	}

	/**
	 * Whether adapter-derived Woo enrichment may run on this request.
	 *
	 * Mirrors the OG product block gate: payload-only behavior stays inert
	 * free, every WooCommerce derived value needs the module gate open.
	 * Keeps a module-off page on its legacy payload node instead of a full
	 * Woo derived entity.
	 *
	 * @return bool True only when the WooCommerce module gate is open.
	 */
	private function wooEnrichmentAllowed(): bool {
		return WooGate::active();
	}

	/**
	 * Read product facts from the WooCommerce product, guarded.
	 *
	 * Returns a string map with any of price, currency, availability,
	 * sku, ratingValue, and reviewCount. Every lookup is guarded by
	 * function and method checks, an absent or unreadable product
	 * yields an empty array. Test doubles override this method to
	 * feed canned values through the seam.
	 *
	 * Adapter-derived enrichment stays behind the module gate: a closed
	 * gate reads as no Woo facts, leaving payload-only behavior intact.
	 *
	 * @param int $postId Current post id.
	 * @return array<string, string>
	 */
	protected function readWooFields( int $postId ): array {
		if ( $postId <= 0 || ! $this->wooEnrichmentAllowed() ) {
			return [];
		}

		return $this->wooFields( $postId, 'wc_get_product', 'get_woocommerce_currency' );
	}

	/**
	 * Single-slot memo wrapper around readWooFields.
	 *
	 * @param int $postId Current post id.
	 * @return array<string, string>
	 */
	protected function memoizedWooFields( int $postId ): array {
		if ( $this->wooMemoId === $postId ) {
			return $this->wooMemo;
		}

		$result = $this->readWooFields( $postId );

		$this->wooMemoId = $postId;
		$this->wooMemo   = $result;

		return $result;
	}

	/**
	 * Pull guarded values through the Woo function names.
	 *
	 * The names travel as plain strings so the optional dependency
	 * stays invisible to static analysis when Woo is absent. Every
	 * lookup keeps its function and method guard pair.
	 *
	 * @param int    $postId     Current post id.
	 * @param string $factory    Product factory function name.
	 * @param string $currencyFn Currency function name.
	 * @return array<string, string>
	 */
	private function wooFields( int $postId, string $factory, string $currencyFn ): array {
		if ( ! function_exists( $factory ) || ! is_callable( $factory ) ) {
			return [];
		}

		$product = call_user_func( $factory, $postId );

		if ( ! is_object( $product ) ) {
			return [];
		}

		$out = [];

		$price = $this->productMethod( $product, 'get_price' );

		if ( is_numeric( $price ) && '' !== trim( (string) $price ) ) {
			$out['price'] = trim( (string) $price );
		}

		if ( function_exists( $currencyFn ) && is_callable( $currencyFn ) ) {
			$currency = call_user_func( $currencyFn );

			if ( ( is_string( $currency ) || is_numeric( $currency ) ) && '' !== trim( (string) $currency ) ) {
				$out['currency'] = trim( (string) $currency );
			}
		}

		$stock = $this->productMethod( $product, 'is_in_stock' );

		if ( is_bool( $stock ) ) {
			$out['availability'] = $stock ? 'in_stock' : 'out_of_stock';
		}

		$sku = $this->productMethod( $product, 'get_sku' );

		if ( is_string( $sku ) && '' !== trim( $sku ) ) {
			$out['sku'] = trim( $sku );
		}

		$average = $this->productMethod( $product, 'get_average_rating' );

		if ( is_numeric( $average ) && '' !== trim( (string) $average ) ) {
			$out['ratingValue'] = trim( (string) $average );
		}

		$count = $this->productMethod( $product, 'get_rating_count' );

		if ( is_numeric( $count ) ) {
			$out['reviewCount'] = trim( (string) $count );
		}

		return $out;
	}

	/**
	 * Call a product method through the guard pair, null when unavailable.
	 *
	 * String callables keep the optional Woo dependency invisible to
	 * static analysis, so this file stays clean with Woo absent.
	 *
	 * @param object $product Product object.
	 * @param string $method  Method name.
	 * @return mixed The result.
	 */
	private function productMethod( object $product, string $method ): mixed {
		if ( ! method_exists( $product, $method ) ) {
			return null;
		}

		$callable = [ $product, $method ];

		if ( ! is_callable( $callable ) ) {
			return null;
		}

		return call_user_func( $callable );
	}

	/**
	 * Offers block, payload fields win over Woo values.
	 *
	 * A missing price omits the offer entirely, a zero price stays a
	 * valid offer. The sale schedule end feeds priceValidUntil only when
	 * the adapter reports a real schedule, it is never invented.
	 * Availability keeps the legacy InStock default on the legacy path,
	 * while adapter stock maps strictly and omits unknown states.
	 *
	 * @param array<string, string>  $fields  Manual overrides.
	 * @param array<string, string>  $woo     WooCommerce values.
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return array<string, mixed>
	 */
	private function offers( array $fields, array $woo, ?WooProductAdapter $adapter = null ): array {
		$rawPrice = $fields['price'] ?? $woo['price'] ?? '';

		if ( '' === trim( (string) $rawPrice ) && null !== $adapter ) {
			$rawPrice = $adapter->getPrice() ?? '';
		}

		$price = SchemaHelpers::priceString( $rawPrice );

		if ( '' === $price ) {
			return [];
		}

		$availability = $this->offerAvailability( $fields, $woo, $adapter );

		$offers = [
			'@type' => 'Offer',
			'price' => $price,
		];

		if ( null !== $availability ) {
			$offers['availability'] = $availability;
		}

		$rawCurrency = $fields['priceCurrency'] ?? $woo['currency'] ?? '';

		if ( '' === trim( (string) $rawCurrency ) && null !== $adapter ) {
			$rawCurrency = $adapter->getCurrency() ?? '';
		}

		$currency = SchemaHelpers::currency( (string) $rawCurrency );

		if ( '' !== $currency ) {
			$offers['priceCurrency'] = $currency;
		}

		if ( null !== $adapter ) {
			$validUntil = $adapter->toArray()['price_valid_to'] ?? null;

			if ( is_string( $validUntil ) && '' !== $validUntil ) {
				$offers['priceValidUntil'] = $validUntil;
			}
		}

		return $offers;
	}

	/**
	 * Resolve offer availability without fabricating stock states.
	 *
	 * Explicit payload or legacy values keep the historic mapping with
	 * its InStock default. Adapter stock maps strictly: backorders read
	 * as BackOrder and unknown states omit the property entirely.
	 *
	 * @param array<string, string>  $fields  Manual overrides.
	 * @param array<string, string>  $woo     WooCommerce values.
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return string|null Availability URL or null to omit.
	 */
	private function offerAvailability( array $fields, array $woo, ?WooProductAdapter $adapter ): ?string {
		$raw = trim( (string) ( $fields['availability'] ?? $woo['availability'] ?? '' ) );

		if ( '' !== $raw ) {
			return SchemaHelpers::availabilityUrl( $raw );
		}

		if ( null !== $adapter ) {
			return self::availabilityUrlFor( (string) ( $adapter->getStockStatus() ?? '' ) );
		}

		return SchemaHelpers::availabilityUrl( '' );
	}

	/**
	 * Map an adapter stock status to its schema URL, null when unknown.
	 *
	 * Out of stock stays an explicit OutOfStock fact so the page keeps
	 * its indexable state with honest availability. Unknown or empty
	 * states return null and the caller omits the property.
	 *
	 * @param string $status Adapter stock status.
	 * @return string|null Availability URL or null.
	 */
	public static function availabilityUrlFor( string $status ): ?string {
		$key = strtolower( trim( $status ) );

		if ( '' === $key ) {
			return null;
		}

		$map = [
			'instock'      => 'https://schema.org/InStock',
			'in_stock'     => 'https://schema.org/InStock',
			'outofstock'   => 'https://schema.org/OutOfStock',
			'out_of_stock' => 'https://schema.org/OutOfStock',
			'onbackorder'  => 'https://schema.org/BackOrder',
			'backorder'    => 'https://schema.org/BackOrder',
			'preorder'     => 'https://schema.org/PreOrder',
		];

		return $map[ $key ] ?? null;
	}

	/**
	 * Rating fields, payload values win over Woo values.
	 *
	 * @param array<string, string>  $fields  Manual overrides.
	 * @param array<string, string>  $woo     WooCommerce values.
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return array<string, string>
	 */
	private function ratingFields( array $fields, array $woo, ?WooProductAdapter $adapter = null ): array {
		$rating = $fields['ratingValue'] ?? $woo['ratingValue'] ?? '';
		$count  = $fields['reviewCount'] ?? $woo['reviewCount'] ?? '';

		if ( null !== $adapter ) {
			if ( '' === trim( (string) $rating ) ) {
				$value = $adapter->getRatingValue();

				if ( null !== $value ) {
					$rating = (string) $value;
				}
			}

			if ( '' === trim( (string) $count ) ) {
				$total = $adapter->getReviewCount();

				if ( 0 < $total ) {
					$count = (string) $total;
				}
			}
		}

		return [
			'ratingValue' => (string) $rating,
			'reviewCount' => (string) $count,
		];
	}

	/**
	 * Memoized shared adapter for a product id.
	 *
	 * The adapter itself memoizes one instance per request and resolves
	 * heavier groups lazily, so this stays a single product load that
	 * never bulk loads variations, galleries, or reviews up front.
	 * A closed module gate reads as no adapter, leaving payload-only
	 * behavior intact.
	 *
	 * @param int $postId Current post id.
	 * @return WooProductAdapter|null Adapter or null when inert.
	 */
	private function memoizedAdapter( int $postId ): ?WooProductAdapter {
		if ( ! $this->wooEnrichmentAllowed() ) {
			return null;
		}

		if ( array_key_exists( $postId, $this->adapterMemo ) ) {
			return $this->adapterMemo[ $postId ];
		}

		$adapter = WooProductAdapter::from( $postId );

		$this->adapterMemo[ $postId ] = $adapter;

		return $adapter;
	}

	/**
	 * Resolve product image URLs, OG image first, bounded and deduped.
	 *
	 * Missing attachments are skipped, never emitted as false or empty
	 * values. Without an adapter the OG image alone decides, preserving
	 * the historic single string shape.
	 *
	 * @param Context                $ctx     Request context.
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return string[] Image URLs.
	 */
	private function productImages( Context $ctx, ?WooProductAdapter $adapter ): array {
		$images = [];

		$og = $ctx->ogImage();

		if ( '' !== $og ) {
			$images[] = $og;
		}

		if ( null === $adapter ) {
			return array_values( $images );
		}

		$skip = $ctx->ogImageAttachmentId();

		foreach ( $adapter->getImageIds() as $attachmentId ) {
			if ( count( $images ) >= WooProductAdapter::MAX_IMAGES ) {
				break;
			}

			if ( 0 < $skip && $attachmentId === $skip ) {
				continue;
			}

			$url = $this->attachmentUrl( $attachmentId );

			if ( '' === $url || in_array( $url, $images, true ) ) {
				continue;
			}

			$images[] = $url;
		}

		return array_values( $images );
	}

	/**
	 * Resolve one attachment URL, empty when missing or unavailable.
	 *
	 * @param int $attachmentId Attachment id.
	 * @return string URL or empty.
	 */
	private function attachmentUrl( int $attachmentId ): string {
		if ( 0 >= $attachmentId ) {
			return '';
		}

		if ( ! function_exists( 'wp_get_attachment_image_url' ) || ! is_callable( 'wp_get_attachment_image_url' ) ) {
			return '';
		}

		$url = call_user_func( 'wp_get_attachment_image_url', $attachmentId, 'large' );

		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return '';
		}

		return trim( $url );
	}

	/**
	 * Build the weight node with real units only.
	 *
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return array<string, mixed>
	 */
	private function weightNode( ?WooProductAdapter $adapter ): array {
		if ( null === $adapter ) {
			return [];
		}

		$value = $adapter->getWeight();

		if ( null === $value || ! is_numeric( $value ) ) {
			return [];
		}

		$unit = $adapter->getWeightUnit();

		if ( null === $unit || ! isset( self::WEIGHT_UNITS[ $unit ] ) ) {
			return [];
		}

		return [
			'@type'    => 'QuantitativeValue',
			'value'    => $value,
			'unitCode' => self::WEIGHT_UNITS[ $unit ],
		];
	}

	/**
	 * Build dimension nodes with real units only.
	 *
	 * @param WooProductAdapter|null $adapter Woo product adapter.
	 * @return array<string, array<string, mixed>>
	 */
	private function dimensionNodes( ?WooProductAdapter $adapter ): array {
		if ( null === $adapter ) {
			return [];
		}

		$dims = $adapter->getDimensions();
		$unit = $dims['unit'] ?? null;

		if ( ! is_string( $unit ) || ! isset( self::DIMENSION_UNITS[ $unit ] ) ) {
			return [];
		}

		$code = self::DIMENSION_UNITS[ $unit ];
		$out  = [];

		foreach ( [
			'length' => 'depth',
			'width'  => 'width',
			'height' => 'height',
		] as $source => $property ) {
			$value = $dims[ $source ] ?? null;

			if ( ! is_string( $value ) || ! is_numeric( $value ) ) {
				continue;
			}

			$out[ $property ] = [
				'@type'    => 'QuantitativeValue',
				'value'    => $value,
				'unitCode' => $code,
			];
		}

		return $out;
	}

	/**
	 * Strip separators from a GTIN candidate.
	 *
	 * @param mixed $raw Raw value.
	 * @return string Digits only, possibly empty.
	 */
	public static function cleanGtin( mixed $raw ): string {
		if ( is_int( $raw ) || is_float( $raw ) ) {
			$raw = (string) $raw;
		}

		if ( ! is_string( $raw ) ) {
			return '';
		}

		$clean = preg_replace( '/[\s-]+/', '', trim( $raw ) );

		return is_string( $clean ) ? $clean : '';
	}

	/**
	 * Whether a GTIN has a valid length and check digit.
	 *
	 * Lengths 8, 12, 13, and 14 validate with the GS1 mod 10 check.
	 * Anything else, including MPN shaped values, reads as invalid.
	 *
	 * @param string $raw Raw value.
	 * @return bool True when the GTIN validates.
	 */
	public static function isValidGtin( string $raw ): bool {
		$code = self::cleanGtin( $raw );

		if ( 1 !== preg_match( '/\A\d+\z/', $code ) ) {
			return false;
		}

		$length = strlen( $code );

		if ( ! in_array( $length, [ 8, 12, 13, 14 ], true ) ) {
			return false;
		}

		$sum = 0;

		for ( $i = 0; $i < $length - 1; $i++ ) {
			$weight = 1 === ( ( $length - 1 - $i ) % 2 ) ? 3 : 1;
			$sum   += (int) $code[ $i ] * $weight;
		}

		$check = ( 10 - ( $sum % 10 ) ) % 10;

		return (int) $code[ $length - 1 ] === $check;
	}

	/**
	 * Schema property for a validated GTIN by length.
	 *
	 * @param string $gtin Validated GTIN.
	 * @return string Property name, gtin13 as the safe fallback.
	 */
	public static function gtinProperty( string $gtin ): string {
		$map = [
			8  => 'gtin8',
			12 => 'gtin12',
			13 => 'gtin13',
			14 => 'gtin14',
		];

		return $map[ strlen( self::cleanGtin( $gtin ) ) ] ?? 'gtin13';
	}

	/**
	 * Whether an ISBN-10 or ISBN-13 validates with its check digit.
	 *
	 * @param string $raw Raw value.
	 * @return bool True when the ISBN validates.
	 */
	public static function isValidIsbn( string $raw ): bool {
		$code = SchemaHelpers::cleanIsbn( $raw );

		if ( 13 === strlen( $code ) && 1 === preg_match( '/\A97[89]\d{10}\z/', $code ) ) {
			return self::isValidGtin( $code );
		}

		if ( 10 === strlen( $code ) && 1 === preg_match( '/\A\d{9}[\dXx]\z/', $code ) ) {
			$sum = 0;

			for ( $i = 0; $i < 9; $i++ ) {
				$sum += (int) $code[ $i ] * ( 10 - $i );
			}

			$last = 'X' === strtoupper( $code[9] ) ? 10 : (int) $code[9];

			return 0 === ( ( $sum + $last ) % 11 );
		}

		return false;
	}

	/**
	 * Resolve the GTIN, payload wins over the configured meta key.
	 *
	 * The MPN is never a source here: only an explicit gtin payload
	 * field or the allowlisted meta key feeds this reader, and the
	 * value must validate before it is used. The meta key step is
	 * adapter-derived enrichment behind the module gate: a closed gate
	 * keeps a payload GTIN but never reads a Woo meta key.
	 *
	 * @param array<string, string> $fields Manual overrides.
	 * @param int                   $postId Current post id.
	 * @return string Validated GTIN or empty.
	 */
	private function gtinValue( array $fields, int $postId ): string {
		$payload = self::cleanGtin( $fields['gtin'] ?? '' );

		if ( '' !== $payload ) {
			return self::isValidGtin( $payload ) ? $payload : '';
		}

		if ( ! $this->wooEnrichmentAllowed() ) {
			return '';
		}

		$key = trim( (string) $this->wooSettings->get( 'gtin_meta_key', '' ) );

		if ( '' === $key || ! in_array( $key, WooSchemaSettings::GTIN_KEYS, true ) ) {
			return '';
		}

		if ( 0 >= $postId || ! function_exists( 'get_post_meta' ) || ! is_callable( 'get_post_meta' ) ) {
			return '';
		}

		$meta = call_user_func( 'get_post_meta', $postId, $key, true );

		if ( ! is_string( $meta ) ) {
			return '';
		}

		$clean = self::cleanGtin( $meta );

		return self::isValidGtin( $clean ) ? $clean : '';
	}

	/**
	 * Resolve a validated ISBN for the Book branch.
	 *
	 * An explicit isbn payload field wins. A GTIN-13 in the ISBN
	 * prefix range doubles as an ISBN-13, which is the same code
	 * family rather than an inference.
	 *
	 * @param array<string, string> $fields Manual overrides.
	 * @param int                   $postId Current post id.
	 * @return string Validated ISBN or empty.
	 */
	private function resolveIsbn( array $fields, int $postId ): string {
		$payload = SchemaHelpers::cleanIsbn( $fields['isbn'] ?? '' );

		if ( '' !== $payload && self::isValidIsbn( $payload ) ) {
			return $payload;
		}

		$gtin = $this->gtinValue( $fields, $postId );

		if ( 13 === strlen( $gtin ) && ( str_starts_with( $gtin, '978' ) || str_starts_with( $gtin, '979' ) ) ) {
			return $gtin;
		}

		return '';
	}

	/**
	 * Build the Book node for the ISBN branch.
	 *
	 * Emitted instead of the Product node only when the explicit
	 * isbn_to_book setting holds and a validated ISBN resolves, so no
	 * duplicate Product and Book pair is ever published.
	 *
	 * @param Context               $ctx       Request context.
	 * @param array<string, string> $fields    Manual overrides.
	 * @param string                $name      Product name.
	 * @param string                $permalink Product URL.
	 * @param string                $isbn      Validated ISBN.
	 * @return array<string, mixed>
	 */
	private function bookNode( Context $ctx, array $fields, string $name, string $permalink, string $isbn ): array {
		$node = [
			'@type' => 'Book',
			'@id'   => $permalink . '#book',
			'name'  => $name,
			'isbn'  => $isbn,
		];

		$node['mainEntityOfPage'] = $permalink;

		$description = SchemaHelpers::description( $ctx, $fields );

		if ( '' !== $description ) {
			$node['description'] = $description;
		}

		$images = $this->productImages( $ctx, $this->memoizedAdapter( $ctx->queriedId() ) );

		if ( 1 === count( $images ) ) {
			$node['image'] = $images[0];
		} elseif ( [] !== $images ) {
			$node['image'] = array_values( $images );
		}

		$node['publisher'] = [
			'@id' => SchemaHelpers::publisherId( $this->settings ),
		];

		$published = SchemaHelpers::postPublished( $ctx );

		if ( '' !== $published ) {
			$node['datePublished'] = $published;
		}

		return $node;
	}

	/**
	 * Build the ProductGroup node for variable products.
	 *
	 * Exactly one family node is emitted: the group carries the
	 * AggregateOffer summary and the bounded per variant nodes, never
	 * a sibling Product node for the same page.
	 *
	 * @param Context               $ctx       Request context.
	 * @param array<string, string> $fields    Manual overrides.
	 * @param WooProductAdapter     $adapter   Woo product adapter.
	 * @param string                $name      Product name.
	 * @param string                $permalink Product URL.
	 * @param int                   $postId    Current post id.
	 * @return array<string, mixed>
	 */
	private function productGroupNode( Context $ctx, array $fields, WooProductAdapter $adapter, string $name, string $permalink, int $postId ): array {
		$woo = $this->isWooCommerceAvailable() ? $this->memoizedWooFields( $postId ) : [];

		$node = [
			'@type' => 'ProductGroup',
			'@id'   => $permalink . '#productgroup',
			'name'  => $name,
		];

		$node['mainEntityOfPage'] = $permalink;

		$groupId = trim( $fields['product_group_id'] ?? '' );

		if ( '' === $groupId ) {
			$groupId = $adapter->getSku() ?? '';
		}

		$node['productGroupID'] = '' !== $groupId ? $groupId : 'product-' . $postId;

		$description = SchemaHelpers::description( $ctx, $fields );

		if ( '' !== $description ) {
			$node['description'] = $description;
		}

		$images = $this->productImages( $ctx, $adapter );

		if ( 1 === count( $images ) ) {
			$node['image'] = $images[0];
		} elseif ( [] !== $images ) {
			$node['image'] = array_values( $images );
		}

		$brand = $this->brandName( $fields, $postId, $adapter );

		if ( null !== $brand ) {
			$node['brand'] = [
				'@type' => 'Brand',
				'name'  => $brand,
			];
		}

		$category = $this->categoryName( $fields, $adapter );

		if ( '' !== $category ) {
			$node['category'] = $category;
		}

		$variesBy = self::variesByFor( array_keys( $adapter->getAttributes() ), $this->allowlist() );

		if ( [] !== $variesBy ) {
			$node['variesBy'] = $variesBy;
		}

		$variants = $this->variantNodes( $permalink, $adapter );

		if ( [] !== $variants ) {
			$node['hasVariant'] = $variants;
		}

		$aggregate = $this->aggregateOffer( $adapter );

		if ( [] !== $aggregate ) {
			$node['offers'] = $aggregate;
		}

		$rating = SchemaHelpers::aggregateRating( $this->ratingFields( $fields, $woo, $adapter ) );

		if ( [] !== $rating ) {
			$node['aggregateRating'] = $rating;
		}

		$reviews = $this->productReviews( $permalink, $postId, $adapter );

		if ( [] !== $reviews ) {
			$node['review'] = $reviews;
		}

		return $node;
	}

	/**
	 * Configured attribute allowlist for variesBy.
	 *
	 * @return string[] Exact attribute keys.
	 */
	private function allowlist(): array {
		$allowlist = $this->wooSettings->get( 'attribute_allowlist', [] );

		if ( ! is_array( $allowlist ) ) {
			return [];
		}

		$out = [];

		foreach ( $allowlist as $entry ) {
			if ( is_string( $entry ) && '' !== trim( $entry ) ) {
				$out[] = trim( $entry );
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Map attribute keys to variesBy properties through the allowlist.
	 *
	 * Exact keys only, never substring matched, and only honored when
	 * the same key sits in the configured attribute allowlist. The
	 * comparison folds ASCII case on both sides: WooCommerce reports a
	 * custom attribute under its label case (for example Size) while
	 * the canonical opt-in key is the lowercase slug (size), and the
	 * same dimension must read identically on both. Folding is still
	 * exact, size never matches my_size, and the result stays capped
	 * at 10.
	 *
	 * @param string[] $attributeKeys Attribute keys present on the product.
	 * @param string[] $allowlist     Configured exact keys.
	 * @return string[] Schema properties, deduped.
	 */
	public static function variesByFor( array $attributeKeys, array $allowlist ): array {
		$allowed = [];

		foreach ( $allowlist as $entry ) {
			if ( ! is_string( $entry ) ) {
				continue;
			}

			$norm = strtolower( trim( $entry ) );

			if ( '' !== $norm ) {
				$allowed[ $norm ] = true;
			}
		}

		$out = [];

		foreach ( $attributeKeys as $key ) {
			if ( count( $out ) >= 10 ) {
				break;
			}

			if ( ! is_string( $key ) ) {
				continue;
			}

			$norm = strtolower( trim( $key ) );

			if ( '' === $norm || ! isset( $allowed[ $norm ] ) ) {
				continue;
			}

			$property = self::VARIES_MAP[ $norm ] ?? null;

			if ( null === $property || in_array( $property, $out, true ) ) {
				continue;
			}

			$out[] = $property;
		}

		return array_values( $out );
	}

	/**
	 * Published variant rows, adapter bounded.
	 *
	 * Only published variants count anywhere, so the per variant nodes
	 * and the AggregateOffer summary always agree on the same set. The
	 * adapter already bounds the list, node rendering caps it further
	 * for output size. Unverifiable environments keep the variant: only
	 * an explicit non publish status drops it.
	 *
	 * @param WooProductAdapter $adapter Woo product adapter.
	 * @return array<int, array{id: int, sku: string|null, price: string|null, stock: string|null, image: int|null}>
	 */
	private function publishedVariants( WooProductAdapter $adapter ): array {
		$out = [];

		foreach ( $adapter->getVariants() as $variant ) {
			$id = (int) $variant['id'];

			if ( 0 >= $id || ! $this->variantPublished( $id ) ) {
				continue;
			}

			$out[] = $variant;
		}

		return array_values( $out );
	}

	/**
	 * Build bounded per variant Product nodes.
	 *
	 * Only published variants render, and a variant offer appears only
	 * with a real variant price. No private data leaves the adapter
	 * row: id, sku, price, stock state, and image only.
	 *
	 * @param string            $permalink Product URL.
	 * @param WooProductAdapter $adapter   Woo product adapter.
	 * @return array<int, array<string, mixed>>
	 */
	private function variantNodes( string $permalink, WooProductAdapter $adapter ): array {
		$nodes = [];

		foreach ( $this->publishedVariants( $adapter ) as $variant ) {
			if ( count( $nodes ) >= self::MAX_VARIANT_NODES ) {
				break;
			}

			$id = (int) $variant['id'];

			$node = [
				'@type' => 'Product',
				'@id'   => $permalink . '#variant-' . $id,
			];

			$sku = is_string( $variant['sku'] ?? null ) ? trim( (string) $variant['sku'] ) : '';

			if ( '' !== $sku ) {
				$node['sku'] = $sku;
			}

			$imageId = (int) ( $variant['image'] ?? 0 );
			$url     = $this->attachmentUrl( $imageId );

			if ( '' !== $url ) {
				$node['image'] = $url;
			}

			$price = SchemaHelpers::priceString( $variant['price'] ?? '' );

			if ( '' !== $price ) {
				$offer = [
					'@type' => 'Offer',
					'price' => $price,
				];

				$currency = SchemaHelpers::currency( (string) ( $adapter->getCurrency() ?? '' ) );

				if ( '' !== $currency ) {
					$offer['priceCurrency'] = $currency;
				}

				$availability = self::availabilityUrlFor( (string) ( $variant['stock'] ?? '' ) );

				if ( null !== $availability ) {
					$offer['availability'] = $availability;
				}

				$node['offers'] = $offer;
			}

			$nodes[] = $node;
		}

		return array_values( $nodes );
	}

	/**
	 * Whether a variant post is published.
	 *
	 * Unverifiable environments keep the variant: only an explicit
	 * non publish status drops it.
	 *
	 * @param int $variantId Variant post id.
	 * @return bool True when the variant may render.
	 */
	private function variantPublished( int $variantId ): bool {
		if ( ! function_exists( 'get_post_status' ) || ! is_callable( 'get_post_status' ) ) {
			return true;
		}

		return 'publish' === call_user_func( 'get_post_status', $variantId );
	}

	/**
	 * Build the AggregateOffer summary for variable products.
	 *
	 * Low and high prices come from real priced variants only. With no
	 * priced variant the summary is omitted rather than invented.
	 *
	 * @param WooProductAdapter $adapter Woo product adapter.
	 * @return array<string, mixed>
	 */
	private function aggregateOffer( WooProductAdapter $adapter ): array {
		$prices = [];

		foreach ( $this->publishedVariants( $adapter ) as $variant ) {
			$price = SchemaHelpers::priceString( $variant['price'] ?? '' );

			if ( '' !== $price ) {
				$prices[] = $price;
			}
		}

		if ( [] === $prices ) {
			return [];
		}

		$low      = $prices[0];
		$lowValue = (float) $low;
		$high     = $low;

		foreach ( $prices as $price ) {
			$value = (float) $price;

			if ( $value < $lowValue ) {
				$low      = $price;
				$lowValue = $value;
			}

			if ( $value > (float) $high ) {
				$high = $price;
			}
		}

		$offer = [
			'@type'      => 'AggregateOffer',
			'lowPrice'   => $low,
			'offerCount' => count( $prices ),
		];

		if ( 1 < count( array_unique( $prices ) ) ) {
			$offer['highPrice'] = $high;
		}

		$currency = SchemaHelpers::currency( (string) ( $adapter->getCurrency() ?? '' ) );

		if ( '' !== $currency ) {
			$offer['priceCurrency'] = $currency;
		}

		return $offer;
	}

	/**
	 * Match chosen attributes to one variant, exact match only.
	 *
	 * DECISION: no request driven offer switching is wired. A variant
	 * preselected through the query string renders the same truthful
	 * group, so this helper stays as the future exact match hook with
	 * no production caller. Every chosen pair must equal the variant
	 * value after trimming, and zero or several matches return null.
	 * Matching stays exact, never substring or case folded, because
	 * global values are stored as slugs and WooCommerce already strips
	 * the attribute prefix in get_attributes, so the public shapes this
	 * hook will read already carry clean keys.
	 *
	 * @param array<int, mixed>    $variants Variant rows.
	 * @param array<string, mixed> $chosen  Chosen attributes.
	 * @return int|null Matched variant id or null.
	 */
	public static function matchVariantId( array $variants, array $chosen ): ?int {
		if ( [] === $chosen ) {
			return null;
		}

		$wanted = [];

		foreach ( $chosen as $key => $value ) {
			if ( ! is_string( $key ) || '' === trim( $key ) ) {
				return null;
			}

			$wanted[ trim( $key ) ] = trim( (string) $value );
		}

		$match = null;

		foreach ( $variants as $variant ) {
			if ( ! is_array( $variant ) ) {
				continue;
			}

			$rawAttributes = $variant['attributes'] ?? null;

			if ( ! is_array( $rawAttributes ) ) {
				continue;
			}

			$attributes = [];

			foreach ( $rawAttributes as $key => $value ) {
				if ( is_string( $key ) ) {
					$attributes[ trim( $key ) ] = trim( (string) $value );
				}
			}

			$hits = true;

			foreach ( $wanted as $key => $value ) {
				if ( ( $attributes[ $key ] ?? null ) !== $value ) {
					$hits = false;

					break;
				}
			}

			if ( ! $hits ) {
				continue;
			}

			if ( null !== $match ) {
				return null;
			}

			$match = (int) ( $variant['id'] ?? 0 );
		}

		return ( null !== $match && 0 < $match ) ? $match : null;
	}

	/**
	 * Build bounded approved Review nodes with no duplicates.
	 *
	 * Reads approved Woo review comments only, caps at MAX_REVIEWS, and
	 * dedupes by comment id. Author names and public bodies only, never
	 * emails or private fields. A review without a valid 1 to 5 rating
	 * still renders, but never feeds the aggregate.
	 *
	 * @param string                 $permalink Product URL.
	 * @param int                    $postId    Current post id.
	 * @param WooProductAdapter|null $adapter   Woo product adapter.
	 * @return array<int, array<string, mixed>>
	 */
	private function productReviews( string $permalink, int $postId, ?WooProductAdapter $adapter ): array {
		if ( null === $adapter || 0 >= $postId ) {
			return [];
		}

		/**
		 * Comments function name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$commentsFn = 'get_comments';

		if ( ! function_exists( $commentsFn ) || ! is_callable( $commentsFn ) ) {
			return [];
		}

		$comments = call_user_func(
			$commentsFn,
			[
				'post_id' => $postId,
				'status'  => 'approve',
				'type'    => 'review',
				'number'  => self::MAX_REVIEWS,
			]
		);

		if ( ! is_array( $comments ) ) {
			return [];
		}

		$reviews = [];
		$seen    = [];

		foreach ( $comments as $comment ) {
			if ( count( $reviews ) >= self::MAX_REVIEWS ) {
				break;
			}

			$data = is_object( $comment ) ? (array) $comment : $comment;

			if ( ! is_array( $data ) ) {
				continue;
			}

			$id = (int) ( $data['comment_ID'] ?? 0 );

			if ( 0 >= $id || isset( $seen[ $id ] ) ) {
				continue;
			}

			$seen[ $id ] = true;

			$node = [
				'@type' => 'Review',
				'@id'   => $permalink . '#review-' . $id,
			];

			$author = is_string( $data['comment_author'] ?? null ) ? trim( (string) $data['comment_author'] ) : '';

			if ( '' !== $author ) {
				$node['author'] = [
					'@type' => 'Person',
					'name'  => $author,
				];
			}

			$date = is_string( $data['comment_date'] ?? null ) ? SchemaHelpers::normalizeDate( (string) $data['comment_date'] ) : '';

			if ( '' !== $date ) {
				$node['datePublished'] = $date;
			}

			$rating = $this->commentRating( $id );

			if ( null !== $rating ) {
				$node['reviewRating'] = [
					'@type'       => 'Rating',
					'ratingValue' => $rating,
					'bestRating'  => '5',
				];
			}

			$body = $this->reviewBody( $data['comment_content'] ?? '' );

			if ( '' !== $body ) {
				$node['reviewBody'] = $body;
			}

			$reviews[] = $node;
		}

		return array_values( $reviews );
	}

	/**
	 * Read one approved comment rating, validated 1 to 5.
	 *
	 * @param int $commentId Comment id.
	 * @return string|null Rating or null.
	 */
	private function commentRating( int $commentId ): ?string {
		/**
		 * Meta function name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$metaFn = 'get_comment_meta';

		if ( ! function_exists( $metaFn ) || ! is_callable( $metaFn ) ) {
			return null;
		}

		$raw = call_user_func( $metaFn, $commentId, 'rating', true );

		if ( is_int( $raw ) || is_float( $raw ) ) {
			$value = (float) $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) && is_numeric( trim( $raw ) ) ) {
			$value = (float) trim( $raw );
		} else {
			return null;
		}

		if ( 1.0 > $value || 5.0 < $value ) {
			return null;
		}

		$whole = (int) $value;

		return (float) $whole === $value ? (string) $whole : (string) $value;
	}

	/**
	 * Clean a review body to bounded plain text.
	 *
	 * @param mixed $raw Raw content.
	 * @return string Cleaned body, possibly empty.
	 */
	private function reviewBody( mixed $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $raw ) : strip_tags( $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback for contexts without WP loaded, where wp_strip_all_tags is unavailable.

		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		if ( function_exists( 'mb_substr' ) ) {
			return trim( mb_substr( $text, 0, 500 ) );
		}

		return trim( substr( $text, 0, 500 ) );
	}
}
