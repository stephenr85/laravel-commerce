<?php

namespace Rushing\Commerce\Sourcing\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use Rushing\Commerce\Data\Money;

/**
 * One Supplier's offer of one CatalogItem, or of one of its variants: their part number, a URL, the
 * Cost and when it was checked (CONTEXT.md, Sourcing). The Cost is what the Merchant pays, as Money:
 * `cost_minor_units` and `cost_currency`, read and written through the `cost` attribute. It is kept
 * in its own currency; a normalised cost is computed at read time and never stored here.
 *
 * @property string $id
 * @property string $catalog_item_id
 * @property string|null $catalog_item_variant_id
 * @property string $supplier_id
 * @property string|null $supplier_part_number
 * @property string|null $url
 * @property int $cost_minor_units
 * @property string $cost_currency
 * @property Money $cost
 * @property \Carbon\CarbonImmutable $checked_at
 */
class SupplierListing extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'cost_minor_units' => 'integer',
        'checked_at' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return config('commerce.table_names.supplier_listings', 'commerce_supplier_listings');
    }

    /**
     * The Cost as Money. Only Money is taken, so no float or decimal ever reaches the columns; the
     * currency is stored upper case, as `Money::of` holds it.
     *
     * @return Attribute<Money, Money>
     */
    protected function cost(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes): Money => Money::of(
                (int) $attributes['cost_minor_units'],
                (string) $attributes['cost_currency'],
            ),
            set: function (mixed $value): array {
                if (! $value instanceof Money) {
                    throw new InvalidArgumentException(sprintf(
                        'A listing\'s cost is Money (minor units and a currency); got %s.',
                        get_debug_type($value),
                    ));
                }

                return [
                    'cost_minor_units' => $value->minorUnits,
                    'cost_currency' => strtoupper($value->currency),
                ];
            },
        );
    }

    /** @return BelongsTo<CatalogItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'catalog_item_id');
    }

    /** @return BelongsTo<CatalogItemVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(CatalogItemVariant::class, 'catalog_item_variant_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }
}
