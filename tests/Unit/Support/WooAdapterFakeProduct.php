<?php
/**
 * Fake Woo product for adapter tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit\Support;

/**
 * Fake Woo product with configurable values and call counters.
 *
 * Deliberately omits get_brand(), real Woo products carry no brand
 * accessor, so the adapter must read brand as null here.
 */
class WooAdapterFakeProduct {
	/**
	 * Product id.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Product type.
	 *
	 * @var string
	 */
	public string $type = 'simple';

	/**
	 * Product SKU.
	 *
	 * @var string
	 */
	public string $sku = '';

	/**
	 * Current price.
	 *
	 * @var mixed
	 */
	public mixed $price = '';

	/**
	 * Regular price.
	 *
	 * @var mixed
	 */
	public mixed $regularPrice = '';

	/**
	 * Sale price.
	 *
	 * @var mixed
	 */
	public mixed $salePrice = '';

	/**
	 * Whether the product reports itself on sale.
	 *
	 * @var bool
	 */
	public bool $onSale = false;

	/**
	 * Sale start date.
	 *
	 * @var mixed
	 */
	public mixed $saleFrom = null;

	/**
	 * Sale end date.
	 *
	 * @var mixed
	 */
	public mixed $saleTo = null;

	/**
	 * Stock status.
	 *
	 * @var string
	 */
	public string $stockStatus = '';

	/**
	 * Stock quantity.
	 *
	 * @var mixed
	 */
	public mixed $stockQuantity = null;

	/**
	 * Whether stock is managed.
	 *
	 * @var bool
	 */
	public bool $manageStock = false;

	/**
	 * Backorders setting.
	 *
	 * @var string
	 */
	public string $backorders = 'no';

	/**
	 * Weight.
	 *
	 * @var string
	 */
	public string $weight = '';

	/**
	 * Length.
	 *
	 * @var string
	 */
	public string $length = '';

	/**
	 * Width.
	 *
	 * @var string
	 */
	public string $width = '';

	/**
	 * Height.
	 *
	 * @var string
	 */
	public string $height = '';

	/**
	 * Main image id.
	 *
	 * @var int
	 */
	public int $imageId = 0;

	/**
	 * Gallery image ids.
	 *
	 * @var list<int>
	 */
	public array $gallery = [];

	/**
	 * Review count.
	 *
	 * @var int
	 */
	public int $reviewCount = 0;

	/**
	 * Average rating.
	 *
	 * @var mixed
	 */
	public mixed $averageRating = '';

	/**
	 * Attributes map.
	 *
	 * @var array<string, mixed>
	 */
	public array $attributes = [];

	/**
	 * Child product ids.
	 *
	 * @var list<int>
	 */
	public array $children = [];

	/**
	 * Child lookup count, proving lazy resolution.
	 *
	 * @var int
	 */
	public int $childrenCalls = 0;

	/**
	 * Gallery lookup count, proving lazy resolution.
	 *
	 * @var int
	 */
	public int $galleryCalls = 0;

	/**
	 * Constructor.
	 *
	 * @param int $id Product id.
	 */
	public function __construct( int $id = 0 ) {
		$this->id = $id;
	}

	/**
	 * Product id.
	 *
	 * @return int Id.
	 */
	public function get_id(): int {
		return $this->id;
	}

	/**
	 * Product type.
	 *
	 * @return string Type.
	 */
	public function get_type(): string {
		return $this->type;
	}

	/**
	 * Product SKU.
	 *
	 * @return string SKU.
	 */
	public function get_sku(): string {
		return $this->sku;
	}

	/**
	 * Current price.
	 *
	 * @return mixed Price.
	 */
	public function get_price(): mixed {
		return $this->price;
	}

	/**
	 * Regular price.
	 *
	 * @return mixed Price.
	 */
	public function get_regular_price(): mixed {
		return $this->regularPrice;
	}

	/**
	 * Sale price.
	 *
	 * @return mixed Price.
	 */
	public function get_sale_price(): mixed {
		return $this->salePrice;
	}

	/**
	 * Whether the product reports itself on sale.
	 *
	 * @return bool True when on sale.
	 */
	public function is_on_sale(): bool {
		return $this->onSale;
	}

	/**
	 * Sale start date.
	 *
	 * @return mixed Date.
	 */
	public function get_date_on_sale_from(): mixed {
		return $this->saleFrom;
	}

	/**
	 * Sale end date.
	 *
	 * @return mixed Date.
	 */
	public function get_date_on_sale_to(): mixed {
		return $this->saleTo;
	}

	/**
	 * Stock status.
	 *
	 * @return string Status.
	 */
	public function get_stock_status(): string {
		return $this->stockStatus;
	}

	/**
	 * Stock quantity.
	 *
	 * @return mixed Quantity.
	 */
	public function get_stock_quantity(): mixed {
		return $this->stockQuantity;
	}

	/**
	 * Whether stock is managed.
	 *
	 * @return bool True when managed.
	 */
	public function get_manage_stock(): bool {
		return $this->manageStock;
	}

	/**
	 * Backorders setting.
	 *
	 * @return string Setting.
	 */
	public function get_backorders(): string {
		return $this->backorders;
	}

	/**
	 * Weight.
	 *
	 * @return string Weight.
	 */
	public function get_weight(): string {
		return $this->weight;
	}

	/**
	 * Length.
	 *
	 * @return string Length.
	 */
	public function get_length(): string {
		return $this->length;
	}

	/**
	 * Width.
	 *
	 * @return string Width.
	 */
	public function get_width(): string {
		return $this->width;
	}

	/**
	 * Height.
	 *
	 * @return string Height.
	 */
	public function get_height(): string {
		return $this->height;
	}

	/**
	 * Main image id.
	 *
	 * @return int Image id.
	 */
	public function get_image_id(): int {
		return $this->imageId;
	}

	/**
	 * Gallery ids, counted to prove lazy resolution.
	 *
	 * @return list<int> Gallery ids.
	 */
	public function get_gallery_image_ids(): array {
		++$this->galleryCalls;

		return $this->gallery;
	}

	/**
	 * Review count.
	 *
	 * @return int Count.
	 */
	public function get_review_count(): int {
		return $this->reviewCount;
	}

	/**
	 * Average rating.
	 *
	 * @return mixed Rating.
	 */
	public function get_average_rating(): mixed {
		return $this->averageRating;
	}

	/**
	 * Attributes map.
	 *
	 * @return array<string, mixed> Attributes.
	 */
	public function get_attributes(): array {
		return $this->attributes;
	}

	/**
	 * Child ids, counted to prove lazy resolution.
	 *
	 * @return list<int> Child ids.
	 */
	public function get_children(): array {
		++$this->childrenCalls;

		return $this->children;
	}
}
