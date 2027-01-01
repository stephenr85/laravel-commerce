<?php

namespace Rushing\Commerce\Sourcing\Data;

use Rushing\Commerce\Sourcing\Models\CatalogItemVariant as CatalogItemVariantModel;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A CatalogItemVariant as neutral data: a Customer's choice within one CatalogItem, its `options`
 * the choice itself (`{"size":"33in"}`). Never a Supplier (CONTEXT.md, Sourcing).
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
    ) {}

    public static function fromModel(CatalogItemVariantModel $variant): self
    {
        return new self(
            id: $variant->id,
            catalogItemId: $variant->catalog_item_id,
            sku: $variant->sku,
            options: $variant->options,
            name: $variant->name,
        );
    }

    public static function schemaName(): string
    {
        return 'commerce/catalog-item-variant';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
