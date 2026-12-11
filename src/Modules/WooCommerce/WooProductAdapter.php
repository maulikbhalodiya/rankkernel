<?php
/**
 * Shared bounded WooCommerce product adapter.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Normalized read-only view over one WooCommerce product.
 *
 * Loads the product through wc_get_product() only, never bulk-loads
 * variations, galleries, or review queries up front, and memoizes one
 * adapter per product id for the rest of the request. Scalar facts read
 * straight off the already-loaded product object; the heavier groups
 * (variants, image ids, categories, attributes, brand, sale schedule)
 * resolve only when their accessor runs, then memoize on the instance.
 *
 * Correctness rules: never fabricate prices, validity windows, stock,
 * reviews, or brand. Zero is a valid price, missing is null rather than
 * zero, sale validity appears only with a real on-sale schedule, and
 * identifiers are validated before use.
 */
final class WooProductAdapter {
	/**
	 * Maximum variants resolved per variable product.
	 */
	public const MAX_VARIANTS = 50;

	/**
	 * Maximum image ids kept per product, main image first.
	 */
	public const MAX_IMAGES = 10;

	/**
	 * Maximum attributes kept per product.
	 */
	public const MAX_ATTRIBUTES = 50;

	/**
	 * Maximum category slugs kept per product.
	 */
	public const MAX_CATEGORIES = 50;

	/**
	 * Allowed stock status values, anything else reads as unknown.
	 *
	 * @var list<string>
	 */
	private const STOCK_STATUSES = [ 'instock', 'outofstock', 'onbackorder' ];

	/**
	 * Allowed dimension units, anything else reads as unknown.
	 *
	 * @var list<string>
	 */
	private const DIMENSION_UNITS = [ 'm', 'cm', 'mm', 'in', 'yd' ];

	/**
	 * Allowed weight units, anything else reads as unknown.
	 *
	 * @var list<string>
	 */
	private const WEIGHT_UNITS = [ 'kg', 'g', 'lbs', 'oz' ];

	/**
	 * Per-request adapter memo, keyed by product id.
	 *
	 * @var array<int, self>
	 */
	private static array $instances = [];

	/**
	 * Validated product id.
	 *
	 * @var int
	 */
	private readonly int $id;

	/**
	 * Underlying Woo product object, untyped so Woo stays optional.
	 *
	 * @var object
	 */
	private readonly object $product;

	/**
	 * Memoized image ids, null until first resolved.
	 *
	 * @var list<int>|null
	 */
	private ?array $imageIds = null;

	/**
	 * Memoized variants, null until first resolved.
	 *
	 * @var list<array{id: int, sku: string|null, price: string|null, stock: string|null, image: int|null}>|null
	 */
	private ?array $variants = null;

	/**
	 * Memoized category slugs, null until first resolved.
	 *
	 * @var list<string>|null
	 */
	private ?array $categories = null;

	/**
	 * Memoized attributes, null until first resolved.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $attributes = null;

	/**
	 * Memoized brand, resolved flag disambiguates null from unread.
	 *
	 * @var string|null
	 */
	private ?string $brand = null;

	/**
	 * Whether the brand lookup already ran.
	 *
	 * @var bool
	 */
	private bool $brandResolved = false;

	/**
	 * Memoized dimensions, null until first resolved.
	 *
	 * @var array{length: string|null, width: string|null, height: string|null, unit: string|null}|null
	 */
	private ?array $dimensions = null;

	/**
	 * Memoized sale validity start, resolved flag disambiguates.
	 *
	 * @var string|null
	 */
	private ?string $saleFrom = null;

	/**
	 * Memoized sale validity end, resolved flag disambiguates.
	 *
	 * @var string|null
	 */
	private ?string $saleTo = null;

	/**
	 * Whether the sale schedule lookup already ran.
	 *
	 * @var bool
	 */
	private bool $saleResolved = false;

	/**
	 * Constructor, use from() so identifiers validate and memoize.
	 *
	 * @param int    $id      Validated product id.
	 * @param object $product Woo product object.
	 */
	private function __construct( int $id, object $product ) {
		$this->id      = $id;
		$this->product = $product;
	}

	/**
	 * Load and memoize the adapter for a product id.
	 *
	 * Returns null for invalid identifiers and when Woo is absent or has
	 * no product for the id. An explicitly injected product object skips
	 * both the Woo lookup and the memo, which keeps tests hermetic.
	 *
	 * @param int         $postId  Product id.
	 * @param object|null $product Injected product object, used by tests.
	 * @return self|null Adapter, or null when inert.
	 */
	public static function from( int $postId, ?object $product = null ): ?self {
		if ( 0 >= $postId ) {
			return null;
		}

		if ( null !== $product ) {
			$id = self::productId( $product, $postId );

			if ( 0 >= $id ) {
				return null;
			}

			return new self( $id, $product );
		}

		if ( isset( self::$instances[ $postId ] ) ) {
			return self::$instances[ $postId ];
		}

		$loaded = self::callFunction( 'wc_get_product', [ $postId ] );

		if ( ! is_object( $loaded ) ) {
			return null;
		}

		$id = self::productId( $loaded, $postId );

		if ( 0 >= $id ) {
			return null;
		}

		$adapter = new self( $id, $loaded );

		self::$instances[ $postId ] = $adapter;

		return $adapter;
	}

	/**
	 * Clear the per-request memo, used by tests.
	 */
	public static function clearCache(): void {
		self::$instances = [];
	}

	/**
	 * The frozen normalized array consumed by the downstream schema lane.
	 *
	 * Key order and membership are contractual: id, type, sku, price,
	 * regular_price, sale_price, price_valid_from, price_valid_to,
	 * currency, stock_status, stock_quantity, backorders_allowed, weight,
	 * dimensions, brand, categories, image_ids, review_count,
	 * rating_value, attributes, variants.
	 *
	 * @return array{id: int, type: string|null, sku: string|null, price: string|null, regular_price: string|null, sale_price: string|null, price_valid_from: string|null, price_valid_to: string|null, currency: string|null, stock_status: string|null, stock_quantity: int|null, backorders_allowed: bool, weight: string|null, dimensions: array{length: string|null, width: string|null, height: string|null, unit: string|null}, brand: string|null, categories: list<string>, image_ids: list<int>, review_count: int, rating_value: float|null, attributes: array<string, string>, variants: list<array{id: int, sku: string|null, price: string|null, stock: string|null, image: int|null}>}
	 */
	public function toArray(): array {
		[ $validFrom, $validTo ] = $this->saleSchedule();

		return [
			'id'                 => $this->getId(),
			'type'               => $this->getType(),
			'sku'                => $this->getSku(),
			'price'              => $this->getPrice(),
			'regular_price'      => $this->getRegularPrice(),
			'sale_price'         => $this->getSalePrice(),
			'price_valid_from'   => $validFrom,
			'price_valid_to'     => $validTo,
			'currency'           => $this->getCurrency(),
			'stock_status'       => $this->getStockStatus(),
			'stock_quantity'     => $this->getStockQuantity(),
			'backorders_allowed' => $this->backordersAllowed(),
			'weight'             => $this->getWeight(),
			'dimensions'         => $this->getDimensions(),
			'brand'              => $this->getBrand(),
			'categories'         => $this->getCategories(),
			'image_ids'          => $this->getImageIds(),
			'review_count'       => $this->getReviewCount(),
			'rating_value'       => $this->getRatingValue(),
			'attributes'         => $this->getAttributes(),
			'variants'           => $this->getVariants(),
		];
	}

	/**
	 * Validated product id.
	 *
	 * @return int Positive product id.
	 */
	public function getId(): int {
		return $this->id;
	}

	/**
	 * Product type as reported by Woo.
	 *
	 * @return string|null Type string, null only when Woo reports none.
	 */
	public function getType(): ?string {
		$raw = $this->callMethod( 'get_type' );

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}

		return trim( $raw );
	}

	/**
	 * Trimmed SKU, null when Woo reports none.
	 *
	 * @return string|null SKU or null.
	 */
	public function getSku(): ?string {
		$raw = $this->callMethod( 'get_sku' );

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}

		return trim( $raw );
	}

	/**
	 * Current price, zero preserved, missing reads as null.
	 *
	 * @return string|null Numeric price string or null.
	 */
	public function getPrice(): ?string {
		return self::priceOrNull( $this->callMethod( 'get_price' ) );
	}

	/**
	 * Regular price, zero preserved, missing reads as null.
	 *
	 * @return string|null Numeric price string or null.
	 */
	public function getRegularPrice(): ?string {
		return self::priceOrNull( $this->callMethod( 'get_regular_price' ) );
	}

	/**
	 * Sale price, zero preserved, missing reads as null.
	 *
	 * @return string|null Numeric price string or null.
	 */
	public function getSalePrice(): ?string {
		return self::priceOrNull( $this->callMethod( 'get_sale_price' ) );
	}

	/**
	 * Store currency, null unless a real 3-letter code resolves.
	 *
	 * @return string|null Currency code or null.
	 */
	public function getCurrency(): ?string {
		$raw = self::callFunction( 'get_woocommerce_currency', [] );

		if ( ( ! is_string( $raw ) && ! is_numeric( $raw ) ) || '' === trim( (string) $raw ) ) {
			return null;
		}

		$code = strtoupper( trim( (string) $raw ) );

		if ( 1 !== preg_match( '/\A[A-Z]{3}\z/', $code ) ) {
			return null;
		}

		return $code;
	}

	/**
	 * Stock status, null unless one of the known Woo values.
	 *
	 * @return string|null Stock status or null.
	 */
	public function getStockStatus(): ?string {
		$raw = $this->callMethod( 'get_stock_status' );

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$status = strtolower( trim( $raw ) );

		if ( ! in_array( $status, self::STOCK_STATUSES, true ) ) {
			return null;
		}

		return $status;
	}

	/**
	 * Stock quantity, null when stock is not managed.
	 *
	 * @return int|null Quantity or null.
	 */
	public function getStockQuantity(): ?int {
		$managing = $this->callMethod( 'get_manage_stock' );

		if ( false === $managing ) {
			return null;
		}

		$raw = $this->callMethod( 'get_stock_quantity' );

		if ( null === $raw || is_bool( $raw ) ) {
			return null;
		}

		if ( is_int( $raw ) ) {
			return $raw;
		}

		if ( is_float( $raw ) || ( is_string( $raw ) && '' !== trim( $raw ) && is_numeric( trim( $raw ) ) ) ) {
			return (int) $raw;
		}

		return null;
	}

	/**
	 * Whether backorders are allowed, defaults to false when unknown.
	 *
	 * @return bool True when Woo reports backorders allowed.
	 */
	public function backordersAllowed(): bool {
		$raw = $this->callMethod( 'backorders_allowed' );

		if ( is_bool( $raw ) ) {
			return $raw;
		}

		$setting = $this->callMethod( 'get_backorders' );

		if ( ! is_string( $setting ) ) {
			return false;
		}

		return 'no' !== strtolower( trim( $setting ) );
	}

	/**
	 * Weight digits as reported, null when Woo reports none.
	 *
	 * @return string|null Weight or null.
	 */
	public function getWeight(): ?string {
		$raw = $this->callMethod( 'get_weight' );

		if ( is_int( $raw ) || is_float( $raw ) ) {
			$text = (string) $raw;
		} elseif ( is_string( $raw ) ) {
			$text = trim( $raw );
		} else {
			return null;
		}

		if ( '' === $text || ! is_numeric( $text ) ) {
			return null;
		}

		return $text;
	}

	/**
	 * Dimensions with unit, every slot null unless Woo reports it.
	 *
	 * @return array{length: string|null, width: string|null, height: string|null, unit: string|null} Dimensions.
	 */
	public function getDimensions(): array {
		if ( null !== $this->dimensions ) {
			return $this->dimensions;
		}

		$unit  = self::callFunction( 'get_option', [ 'woocommerce_dimension_unit' ] );
		$label = is_string( $unit ) ? strtolower( trim( $unit ) ) : '';

		if ( ! in_array( $label, self::DIMENSION_UNITS, true ) ) {
			$label = null;
		}

		$this->dimensions = [
			'length' => self::measureOrNull( $this->callMethod( 'get_length' ) ),
			'width'  => self::measureOrNull( $this->callMethod( 'get_width' ) ),
			'height' => self::measureOrNull( $this->callMethod( 'get_height' ) ),
			'unit'   => $label,
		];

		return $this->dimensions;
	}

	/**
	 * Weight unit as configured, null unless a known unit resolves.
	 *
	 * @return string|null Unit or null.
	 */
	public function getWeightUnit(): ?string {
		$unit  = self::callFunction( 'get_option', [ 'woocommerce_weight_unit' ] );
		$label = is_string( $unit ) ? strtolower( trim( $unit ) ) : '';

		if ( ! in_array( $label, self::WEIGHT_UNITS, true ) ) {
			return null;
		}

		return $label;
	}

	/**
	 * Brand string, null unless a real brand resolves.
	 *
	 * Reads only an explicit brand accessor when the underlying product
	 * offers one. Attribute names are never scanned for brand hints, so a
	 * brand-like attribute can never invent a brand here.
	 *
	 * @return string|null Brand or null.
	 */
	public function getBrand(): ?string {
		if ( $this->brandResolved ) {
			return $this->brand;
		}

		$this->brandResolved = true;

		$raw = $this->callMethod( 'get_brand' );

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			$this->brand = null;

			return null;
		}

		$this->brand = trim( $raw );

		return $this->brand;
	}

	/**
	 * Category slugs, bounded, empty when the taxonomy lookup is unavailable.
	 *
	 * @return list<string> Slugs.
	 */
	public function getCategories(): array {
		if ( null !== $this->categories ) {
			return $this->categories;
		}

		$this->categories = [];

		$terms = self::callFunction( 'wp_get_post_terms', [ $this->id, 'product_cat', [ 'fields' => 'slugs' ] ] );

		if ( ! is_array( $terms ) ) {
			return $this->categories;
		}

		foreach ( $terms as $term ) {
			if ( self::MAX_CATEGORIES <= count( $this->categories ) ) {
				break;
			}

			if ( is_string( $term ) ) {
				$slug = trim( $term );
			} elseif ( is_object( $term ) ) {
				$asArray = (array) $term;
				$slug    = isset( $asArray['slug'] ) && is_string( $asArray['slug'] ) ? trim( $asArray['slug'] ) : '';
			} else {
				continue;
			}

			if ( '' === $slug ) {
				continue;
			}

			$this->categories[] = $slug;
		}

		return $this->categories;
	}

	/**
	 * Bounded gallery list, main image first, missing ids skipped.
	 *
	 * @return list<int> Attachment ids.
	 */
	public function getImageIds(): array {
		if ( null !== $this->imageIds ) {
			return $this->imageIds;
		}

		$this->imageIds = [];

		$main = self::attachmentIdOrNull( $this->callMethod( 'get_image_id' ) );

		if ( null !== $main ) {
			$this->imageIds[] = $main;
		}

		$gallery = $this->callMethod( 'get_gallery_image_ids' );

		if ( is_array( $gallery ) ) {
			foreach ( $gallery as $candidate ) {
				if ( self::MAX_IMAGES <= count( $this->imageIds ) ) {
					break;
				}

				$attachment = self::attachmentIdOrNull( $candidate );

				if ( null === $attachment || in_array( $attachment, $this->imageIds, true ) ) {
					continue;
				}

				$this->imageIds[] = $attachment;
			}
		}

		return $this->imageIds;
	}

	/**
	 * Approved review count, zero when Woo reports none.
	 *
	 * Reads only the scalar counters off the loaded product, never a
	 * review query, so no comment bulk-load happens here.
	 *
	 * @return int Count zero or more.
	 */
	public function getReviewCount(): int {
		foreach ( [ 'get_review_count', 'get_rating_count' ] as $method ) {
			$raw = $this->callMethod( $method );

			if ( is_int( $raw ) && 0 <= $raw ) {
				return $raw;
			}

			if ( ( is_float( $raw ) || ( is_string( $raw ) && '' !== trim( $raw ) ) ) && is_numeric( $raw ) && 0 <= (int) $raw ) {
				return (int) $raw;
			}
		}

		return 0;
	}

	/**
	 * Average rating, null unless a valid 0 to 5 value with reviews exists.
	 *
	 * @return float|null Rating or null.
	 */
	public function getRatingValue(): ?float {
		$raw = $this->callMethod( 'get_average_rating' );

		if ( is_int( $raw ) || is_float( $raw ) ) {
			$value = (float) $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) && is_numeric( trim( $raw ) ) ) {
			$value = (float) trim( $raw );
		} else {
			return null;
		}

		if ( 0.0 > $value || 5.0 < $value ) {
			return null;
		}

		if ( 0 >= $this->getReviewCount() ) {
			return null;
		}

		return $value;
	}

	/**
	 * Explicit attribute map, keyed by attribute name as reported.
	 *
	 * Only explicitly keyed attributes pass through, values stringified
	 * without interpretation, so no substring inference happens here.
	 *
	 * @return array<string, string> Explicit key to value map.
	 */
	public function getAttributes(): array {
		if ( null !== $this->attributes ) {
			return $this->attributes;
		}

		$this->attributes = [];

		$raw = $this->callMethod( 'get_attributes' );

		if ( ! is_array( $raw ) ) {
			return $this->attributes;
		}

		foreach ( $raw as $key => $attribute ) {
			if ( self::MAX_ATTRIBUTES <= count( $this->attributes ) ) {
				break;
			}

			$name = is_string( $key ) ? trim( $key ) : '';

			if ( is_object( $attribute ) ) {
				$candidate = self::callOn( $attribute, 'get_name', [] );

				if ( is_string( $candidate ) && '' !== trim( $candidate ) ) {
					$name = trim( $candidate );
				}
			}

			if ( '' === $name ) {
				continue;
			}

			$value = self::attributeValue( $attribute );

			if ( null === $value ) {
				continue;
			}

			$this->attributes[ $name ] = $value;
		}

		return $this->attributes;
	}

	/**
	 * Bounded per-variant list, empty unless the product is variable.
	 *
	 * Each child loads through wc_get_product only when this accessor
	 * runs, and the list caps at MAX_VARIANTS.
	 *
	 * @return list<array{id: int, sku: string|null, price: string|null, stock: string|null, image: int|null}> Variants.
	 */
	public function getVariants(): array {
		if ( null !== $this->variants ) {
			return $this->variants;
		}

		$this->variants = [];

		if ( 'variable' !== $this->getType() ) {
			return $this->variants;
		}

		$children = $this->callMethod( 'get_children' );

		if ( ! is_array( $children ) ) {
			return $this->variants;
		}

		foreach ( $children as $childId ) {
			if ( self::MAX_VARIANTS <= count( $this->variants ) ) {
				break;
			}

			if ( ! is_numeric( $childId ) ) {
				continue;
			}

			$childPostId = (int) $childId;

			if ( 0 >= $childPostId ) {
				continue;
			}

			$child = self::callFunction( 'wc_get_product', [ $childPostId ] );

			if ( ! is_object( $child ) ) {
				continue;
			}

			$this->variants[] = [
				'id'    => $childPostId,
				'sku'   => self::childTextOrNull( $child, 'get_sku' ),
				'price' => self::priceOrNull( self::callOn( $child, 'get_price', [] ) ),
				'stock' => self::stockOrNull( self::callOn( $child, 'get_stock_status', [] ) ),
				'image' => self::attachmentIdOrNull( self::callOn( $child, 'get_image_id', [] ) ),
			];
		}

		return $this->variants;
	}

	/**
	 * Sale validity window, real schedule only, never invented.
	 *
	 * Both slots stay null unless a sale price exists and the product
	 * reports itself on sale. An expired or future schedule therefore
	 * yields no validity window at all.
	 *
	 * @return array{0: string|null, 1: string|null} Start and end dates.
	 */
	private function saleSchedule(): array {
		if ( $this->saleResolved ) {
			return [ $this->saleFrom, $this->saleTo ];
		}

		$this->saleResolved = true;
		$this->saleFrom     = null;
		$this->saleTo       = null;

		$sale = self::priceOrNull( $this->callMethod( 'get_sale_price' ) );

		if ( null === $sale ) {
			return [ null, null ];
		}

		$flag = $this->callMethod( 'is_on_sale' );

		if ( is_bool( $flag ) ) {
			$active = $flag;
		} else {
			$active = ( self::priceOrNull( $this->callMethod( 'get_price' ) ) === $sale );
		}

		if ( ! $active ) {
			return [ null, null ];
		}

		$this->saleFrom = self::dateOrNull( $this->callMethod( 'get_date_on_sale_from' ) );
		$this->saleTo   = self::dateOrNull( $this->callMethod( 'get_date_on_sale_to' ) );

		return [ $this->saleFrom, $this->saleTo ];
	}

	/**
	 * Validated product id for a product object.
	 *
	 * @param object $product Product object.
	 * @param int    $fallback Post id fallback.
	 * @return int Positive id or zero when invalid.
	 */
	private static function productId( object $product, int $fallback ): int {
		$raw = self::callOn( $product, 'get_id', [] );

		if ( is_int( $raw ) && 0 < $raw ) {
			return $raw;
		}

		if ( is_numeric( $raw ) && 0 < (int) $raw ) {
			return (int) $raw;
		}

		if ( 0 < $fallback ) {
			return $fallback;
		}

		return 0;
	}

	/**
	 * Call a product method behind the guard pair, null when unavailable.
	 *
	 * @param string $method Method name.
	 * @return mixed Result or null.
	 */
	private function callMethod( string $method ): mixed {
		return self::callOn( $this->product, $method, [] );
	}

	/**
	 * Call a method on any product object behind the guard pair.
	 *
	 * @param object            $product Product object.
	 * @param string            $method  Method name.
	 * @param array<int, mixed> $args Call arguments.
	 * @return mixed Result or null.
	 */
	private static function callOn( object $product, string $method, array $args ): mixed {
		if ( ! method_exists( $product, $method ) ) {
			return null;
		}

		$callable = [ $product, $method ];

		if ( ! is_callable( $callable ) ) {
			return null;
		}

		return call_user_func_array( $callable, $args );
	}

	/**
	 * Call a WordPress or Woo function behind the guard pair.
	 *
	 * The names travel as plain strings so the optional Woo dependency
	 * stays invisible to static analysis when Woo is absent.
	 *
	 * @param string            $callee Function name.
	 * @param array<int, mixed> $args   Call arguments.
	 * @return mixed Result or null.
	 */
	private static function callFunction( string $callee, array $args ): mixed {
		if ( ! function_exists( $callee ) || ! is_callable( $callee ) ) {
			return null;
		}

		return call_user_func_array( $callee, $args );
	}

	/**
	 * Normalize a price, zero preserved, missing or invalid reads as null.
	 *
	 * @param mixed $raw Raw value.
	 * @return string|null Numeric string or null.
	 */
	private static function priceOrNull( mixed $raw ): ?string {
		if ( null === $raw || is_bool( $raw ) || is_array( $raw ) || is_object( $raw ) ) {
			return null;
		}

		if ( is_int( $raw ) || is_float( $raw ) ) {
			$text = (string) $raw;
		} elseif ( is_string( $raw ) ) {
			$text = trim( $raw );
		} else {
			return null;
		}

		if ( '' === $text || ! is_numeric( $text ) || 0 > (float) $text ) {
			return null;
		}

		return $text;
	}

	/**
	 * Normalize a dimension or weight measure, null when missing.
	 *
	 * @param mixed $raw Raw value.
	 * @return string|null Measure or null.
	 */
	private static function measureOrNull( mixed $raw ): ?string {
		if ( is_int( $raw ) || is_float( $raw ) ) {
			$text = (string) $raw;
		} elseif ( is_string( $raw ) ) {
			$text = trim( $raw );
		} else {
			return null;
		}

		if ( '' === $text || ! is_numeric( $text ) ) {
			return null;
		}

		return $text;
	}

	/**
	 * Normalize a stock status, null unless a known Woo value.
	 *
	 * @param mixed $raw Raw value.
	 * @return string|null Status or null.
	 */
	private static function stockOrNull( mixed $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}

		$status = strtolower( trim( $raw ) );

		if ( ! in_array( $status, self::STOCK_STATUSES, true ) ) {
			return null;
		}

		return $status;
	}

	/**
	 * Normalize an attachment id, null unless a positive integer.
	 *
	 * @param mixed $raw Raw value.
	 * @return int|null Attachment id or null.
	 */
	private static function attachmentIdOrNull( mixed $raw ): ?int {
		if ( is_int( $raw ) && 0 < $raw ) {
			return $raw;
		}

		if ( ( is_float( $raw ) || is_string( $raw ) ) && is_numeric( $raw ) && 0 < (int) $raw ) {
			return (int) $raw;
		}

		return null;
	}

	/**
	 * Trimmed child text, null when the child reports none.
	 *
	 * @param object $child  Child product object.
	 * @param string $method Method name.
	 * @return string|null Text or null.
	 */
	private static function childTextOrNull( object $child, string $method ): ?string {
		$raw = self::callOn( $child, $method, [] );

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}

		return trim( $raw );
	}

	/**
	 * Normalize a sale date, null unless a real date resolves.
	 *
	 * Accepts DateTimeInterface objects, Woo date objects exposing date()
	 * or format(), timestamps, and parseable date strings.
	 *
	 * @param mixed $raw Raw value.
	 * @return string|null Y-m-d date or null.
	 */
	private static function dateOrNull( mixed $raw ): ?string {
		if ( $raw instanceof \DateTimeInterface ) {
			return $raw->format( 'Y-m-d' );
		}

		if ( is_object( $raw ) ) {
			foreach ( [ 'date', 'format' ] as $method ) {
				if ( ! method_exists( $raw, $method ) ) {
					continue;
				}

				$callable = [ $raw, $method ];

				if ( ! is_callable( $callable ) ) {
					continue;
				}

				$formatted = call_user_func( $callable, 'Y-m-d' );

				if ( is_string( $formatted ) && '' !== trim( $formatted ) ) {
					return trim( $formatted );
				}

				return null;
			}

			if ( method_exists( $raw, 'getTimestamp' ) ) {
				$callable = [ $raw, 'getTimestamp' ];

				if ( is_callable( $callable ) ) {
					$stamp = call_user_func( $callable );

					if ( is_int( $stamp ) && 0 < $stamp ) {
						return gmdate( 'Y-m-d', $stamp );
					}
				}
			}

			return null;
		}

		if ( is_int( $raw ) && 0 < $raw ) {
			return gmdate( 'Y-m-d', $raw );
		}

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}

		$stamp = strtotime( trim( $raw ) );

		if ( false === $stamp || 0 >= $stamp ) {
			return null;
		}

		return gmdate( 'Y-m-d', $stamp );
	}

	/**
	 * Stringify one attribute entry without interpretation.
	 *
	 * @param mixed $attribute Raw attribute entry.
	 * @return string|null Value or null when unreadable.
	 */
	private static function attributeValue( mixed $attribute ): ?string {
		if ( is_string( $attribute ) ) {
			$text = trim( $attribute );

			return '' === $text ? null : $text;
		}

		if ( is_int( $attribute ) || is_float( $attribute ) ) {
			return (string) $attribute;
		}

		if ( is_array( $attribute ) ) {
			$parts = [];

			foreach ( $attribute as $option ) {
				if ( is_string( $option ) && '' !== trim( $option ) ) {
					$parts[] = trim( $option );
				} elseif ( is_int( $option ) || is_float( $option ) ) {
					$parts[] = (string) $option;
				} elseif ( is_object( $option ) ) {
					$name = self::callOn( $option, 'get_name', [] );

					if ( is_string( $name ) && '' !== trim( $name ) ) {
						$parts[] = trim( $name );
					}
				}
			}

			if ( [] === $parts ) {
				return null;
			}

			return implode( ', ', $parts );
		}

		if ( is_object( $attribute ) ) {
			foreach ( [ 'get_options', 'get_terms' ] as $method ) {
				if ( ! method_exists( $attribute, $method ) ) {
					continue;
				}

				$callable = [ $attribute, $method ];

				if ( ! is_callable( $callable ) ) {
					continue;
				}

				return self::attributeValue( call_user_func( $callable ) );
			}
		}

		return null;
	}
}
