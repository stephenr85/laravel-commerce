<?php

namespace Rushing\Commerce\Sourcing\Data;

use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Sourcing\Models\CatalogItemVariant as CatalogItemVariantModel;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A CatalogItemVariant as neutral data: a Customer's choice within one CatalogItem, its `options`
 * the choice itself (`{"size":"33in"}`). Never a Supplier (CONTEXT.md, Sourcing). `startingPrice`
 * (version 2) is the Starting price it shows: its own, else its item's, the whole price either way.
 * An array from version 1, without it, still reads, as no starting price.
 */
class CatalogItemVariant extends Data implements SchemaIdentity
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public string $id,
        public string $catalogItemId,
        public string $sku,
        public array $options,
        public ?string $name = null,
        public ?Money $startingPrice = null,
    ) {}

    public static function fromModel(CatalogItemVariantModel $variant): self
    {
        return new self(
            id: $variant->id,
            catalogItemId: $variant->catalog_item_id,
            sku: $variant->sku,
            options: $variant->options,
            name: $variant->name,
            startingPrice: $variant->startingPrice(),
        );
    }

    public static function schemaName(): string
    {
        return 'commerce/catalog-item-variant';
    }

    public static function schemaVersion(): int
    {
        return 2;
    }
}
