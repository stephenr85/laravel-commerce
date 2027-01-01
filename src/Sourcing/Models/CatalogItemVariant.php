<?php

namespace Rushing\Commerce\Sourcing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Sourcing\Models\Concerns\HasStartingPrice;

/**
 * A Customer's choice within one CatalogItem, such as a size or a colour, kept as `options`
 * (`{"size":"33in"}`). Never a Supplier: who sells it is a SupplierListing (CONTEXT.md, Sourcing).
 * Its SKU is unique within its item. It may carry a Starting price of its own (HasStartingPrice).
 *
 * @property string $id
 * @property string $catalog_item_id
 * @property string $sku
 * @property string|null $name
 * @property array<string, mixed> $options
 * @property int|null $starting_price_minor_units
 * @property string|null $starting_price_currency
 */
class CatalogItemVariant extends Model
{
    use HasStartingPrice;
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'options' => 'array',
    ];

    public function getTable(): string
    {
        return config('commerce.table_names.catalog_item_variants', 'commerce_catalog_item_variants');
    }

    /**
     * The variant's own Starting price, else its item's, or null when neither has one. The fallback
     * is the whole price: never the variant's amount with the item's currency. A fresh Money on
     * every call. The item is the one `catalog_item_id` names now: an item loaded before the variant
     * was moved to another is dropped and read again, never shown beside the new id.
     */
    public function startingPrice(): ?Money
    {
        return $this->ownStartingPrice() ?? $this->currentItem()?->startingPrice();
    }

    private function currentItem(): ?CatalogItem
    {
        if ($this->relationLoaded('item') && $this->getRelation('item')?->getKey() !== $this->catalog_item_id) {
            $this->unsetRelation('item');
        }

        return $this->item;
    }

    /** @return BelongsTo<CatalogItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'catalog_item_id');
    }
}
