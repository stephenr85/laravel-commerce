<?php

namespace Rushing\Commerce\Sourcing\Data;

use Carbon\CarbonImmutable;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Sourcing\Models\SupplierListing as SupplierListingModel;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A SupplierListing as neutral data: one Supplier's offer of one CatalogItem (or variant), its Cost
 * as Money in the Supplier's own currency, and when that Cost was checked. A normalised cost is not
 * carried: it is computed at read time (CONTEXT.md, Sourcing).
 */
class SupplierListing extends Data implements SchemaIdentity
{
    public function __construct(
        public string $id,
        public string $catalogItemId,
        public string $supplierId,
        public Money $cost,
        public CarbonImmutable $checkedAt,
        public ?string $catalogItemVariantId = null,
        public ?string $supplierPartNumber = null,
        public ?string $url = null,
    ) {}

    public static function fromModel(SupplierListingModel $listing): self
    {
        return new self(
            id: $listing->id,
            catalogItemId: $listing->catalog_item_id,
            supplierId: $listing->supplier_id,
            cost: $listing->cost,
            checkedAt: $listing->checked_at,
            catalogItemVariantId: $listing->catalog_item_variant_id,
            supplierPartNumber: $listing->supplier_part_number,
            url: $listing->url,
        );
    }

    public static function schemaName(): string
    {
        return 'commerce/supplier-listing';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
