<?php

namespace Rushing\Commerce\Sourcing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Customer's choice within one CatalogItem, such as a size or a colour, kept as `options`
 * (`{"size":"33in"}`). Never a Supplier: who sells it is a SupplierListing (CONTEXT.md, Sourcing).
 * Its SKU is unique within its item.
 *
 * @property string $id
 * @property string $catalog_item_id
 * @property string $sku
 * @property string|null $name
 * @property array<string, mixed> $options
 */
class CatalogItemVariant extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'options' => 'array',
    ];

    public function getTable(): string
    {
        return config('commerce.table_names.catalog_item_variants', 'commerce_catalog_item_variants');
    }

    /** @return BelongsTo<CatalogItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'catalog_item_id');
    }
}
