<?php

namespace Rushing\Commerce\Sourcing\Data;

use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Sourcing\Models\CatalogItem as CatalogItemModel;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A CatalogItem as neutral data: a thing a Merchant keeps a record of, by its own SKU, with a brand
 * and the manufacturer's part number (CONTEXT.md, Sourcing). `categoryRef` is opaque to the package.
 * `startingPrice` (version 2) is its indicative "from" figure, never an Offer; an array from version 1,
 * without it, still reads, as no starting price.
 */
class CatalogItem extends Data implements SchemaIdentity
{
    /**
     * @param  array<string, mixed>|null  $attributes
     */
    public function __construct(
        public string $id,
        public string $merchantId,
        public string $sku,
        public string $name,
        public ?string $brand = null,
        public ?string $manufacturerPartNumber = null,
        public ?string $categoryRef = null,
        public ?string $preferredSupplierId = null,
        public ?array $attributes = null,
        public ?Money $startingPrice = null,
    ) {}

    public static function fromModel(CatalogItemModel $item): self
    {
        return new self(
            id: $item->id,
            merchantId: $item->merchant_id,
            sku: $item->sku,
            name: $item->name,
            brand: $item->brand,
            manufacturerPartNumber: $item->manufacturer_part_number,
            categoryRef: $item->category_ref,
            preferredSupplierId: $item->preferred_supplier_id,
            attributes: $item->getAttribute('attributes'),
            startingPrice: $item->startingPrice(),
        );
    }

    public static function schemaName(): string
    {
        return 'commerce/catalog-item';
    }

    public static function schemaVersion(): int
    {
        return 2;
    }
}
