<?php

namespace Rushing\Commerce\Sourcing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A thing a Merchant keeps a record of, by its own SKU, with a brand and the manufacturer's part
 * number (CONTEXT.md, Sourcing). Not an Offer: it says what the thing is, not that it is for sale.
 * `category_ref` is opaque: the host maps it to its own taxonomy (ADR-0005).
 *
 * @property string $id
 * @property string $merchant_id
 * @property string $sku
 * @property string $name
 * @property string|null $brand
 * @property string|null $manufacturer_part_number
 * @property string|null $category_ref
 * @property string|null $preferred_supplier_id
 * @property array<string, mixed>|null $attributes
 */
class CatalogItem extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'attributes' => 'array',
    ];

    public function getTable(): string
    {
        return config('commerce.table_names.catalog_items', 'commerce_catalog_items');
    }

    /** @return HasMany<CatalogItemVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(CatalogItemVariant::class, 'catalog_item_id');
    }

    /** @return HasMany<SupplierListing, $this> */
    public function listings(): HasMany
    {
        return $this->hasMany(SupplierListing::class, 'catalog_item_id');
    }
}
