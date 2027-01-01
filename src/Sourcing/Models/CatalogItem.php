<?php

namespace Rushing\Commerce\Sourcing\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Sourcing\Models\Concerns\HasStartingPrice;

/**
 * A thing a Merchant keeps a record of, by its own SKU, with a brand and the manufacturer's part
 * number (CONTEXT.md, Sourcing). Not an Offer: it says what the thing is, not that it is for sale.
 * `category_ref` is opaque: the host maps it to its own taxonomy (ADR-0005). Its Starting price is an
 * indicative "from" figure, never an Offer (HasStartingPrice).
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
 * @property int|null $starting_price_minor_units
 * @property string|null $starting_price_currency
 */
class CatalogItem extends Model
{
    use HasStartingPrice;
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'attributes' => 'array',
    ];

    public function getTable(): string
    {
        return config('commerce.table_names.catalog_items', 'commerce_catalog_items');
    }

    /** The item's Starting price, or null when it has none: a fresh Money on every call. */
    public function startingPrice(): ?Money
    {
        return $this->ownStartingPrice();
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

    /**
     * The items linked to this one as alternatives, whichever side of the stored pair it is on.
     *
     * @return Collection<int, CatalogItem>
     */
    public function alternatives(): Collection
    {
        $pairs = (new CatalogItemAlternative)->getTable();
        $id = $this->getKey();

        return static::query()
            ->whereIn('id', fn ($q) => $q->select('alternative_id')->from($pairs)->where('catalog_item_id', $id))
            ->orWhereIn('id', fn ($q) => $q->select('catalog_item_id')->from($pairs)->where('alternative_id', $id))
            ->orderBy('id')
            ->get();
    }

    /**
     * Link the two items as alternatives: one row, lower id first. Linking a pair already linked, in
     * either order, is a no-op. A self link, or an item of another Merchant, throws
     * InvalidCatalogItemAlternative (the pair model's save boundary checks the same).
     */
    public function linkAlternative(CatalogItem $other): void
    {
        [$first, $second] = CatalogItemAlternative::ordered($this->getKey(), $other->getKey());
        $existing = CatalogItemAlternative::query()->where('catalog_item_id', $first)->where('alternative_id', $second);

        if ($existing->exists()) {
            return;
        }

        try {
            // Its own transaction (a savepoint inside a host's), so a lost race leaves an outer one usable.
            $this->getConnection()->transaction(
                fn () => CatalogItemAlternative::create(['catalog_item_id' => $first, 'alternative_id' => $second]),
            );
        } catch (UniqueConstraintViolationException) {
            // A concurrent link of the same pair won: the link exists, which is what was asked.
        }
    }

    /** Remove the link between the two items, whichever way round it was made. Unlinking a pair not linked is a no-op. */
    public function unlinkAlternative(CatalogItem $other): void
    {
        [$first, $second] = CatalogItemAlternative::ordered($this->getKey(), $other->getKey());

        CatalogItemAlternative::query()->where('catalog_item_id', $first)->where('alternative_id', $second)->delete();
    }
}
