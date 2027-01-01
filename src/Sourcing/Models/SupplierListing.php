<?php

namespace Rushing\Commerce\Sourcing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\InvalidSupplierListing;
use Rushing\Commerce\Exchange\CurrencyConverter;
use Rushing\Commerce\Exchange\Data\ConvertedMoney;

/**
 * One Supplier's offer of one CatalogItem, or of one of its variants: their part number, a URL, the
 * Cost and when it was checked (CONTEXT.md, Sourcing). The Cost is what the Merchant pays, as Money:
 * `cost_minor_units` and `cost_currency`, read and written through the `cost` attribute. It is kept
 * in its own currency; a normalised cost is computed at read time and never stored here.
 *
 * Saving checks the listing whichever way its columns were written (the `cost` attribute, mass
 * assignment, a direct column write or `forceFill`): the minor units are a whole number, the code is
 * three upper-case letters, a named variant is one of the listing's own item, and the Supplier and
 * item belong to one Merchant. When either cost column changes, both are written, so two writers
 * cannot leave one's amount beside the other's currency. A query-builder `update()` skips model
 * events and so skips these checks, as it does for every Eloquent model.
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

    protected static function booted(): void
    {
        static::saving(function (SupplierListing $listing): void {
            $listing->assertCost();
            $listing->assertItemSupplierAndVariant();
        });
    }

    /**
     * When either cost column changed, write both: the amount and its currency are one Money, so an
     * update never sends one without the other.
     *
     * @return array<string, mixed>
     */
    protected function getDirtyForUpdate()
    {
        $dirty = parent::getDirtyForUpdate();

        if (array_key_exists('cost_minor_units', $dirty) || array_key_exists('cost_currency', $dirty)) {
            $dirty['cost_minor_units'] = $this->attributes['cost_minor_units'];
            $dirty['cost_currency'] = $this->attributes['cost_currency'];
        }

        return $dirty;
    }

    private function assertCost(): void
    {
        $minor = $this->attributes['cost_minor_units'] ?? null;

        if (is_string($minor) && preg_match('/^-?[0-9]+$/', $minor) === 1 && (string) (int) $minor === $minor) {
            $minor = (int) $minor;
        }

        if (! is_int($minor)) {
            throw InvalidSupplierListing::cost(sprintf(
                'is whole minor units (an integer); got %s',
                is_scalar($minor) ? get_debug_type($minor).' '.var_export($minor, true) : get_debug_type($minor),
            ));
        }

        $currency = $this->attributes['cost_currency'] ?? null;

        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw InvalidSupplierListing::cost(sprintf(
                'currency is three upper-case letters; got %s',
                is_scalar($currency) ? var_export($currency, true) : get_debug_type($currency),
            ));
        }

        $this->attributes['cost_minor_units'] = $minor;
    }

    private function assertItemSupplierAndVariant(): void
    {
        $changed = ! $this->exists
            || $this->isDirty('catalog_item_id')
            || $this->isDirty('supplier_id')
            || $this->isDirty('catalog_item_variant_id');

        if (! $changed) {
            return;
        }

        $itemId = $this->attributes['catalog_item_id'] ?? null;
        $item = $itemId === null ? null : CatalogItem::query()->find($itemId);

        if ($item === null) {
            throw InvalidSupplierListing::missing('catalog item', $itemId);
        }

        $supplierId = $this->attributes['supplier_id'] ?? null;
        $supplier = $supplierId === null ? null : Supplier::query()->find($supplierId);

        if ($supplier === null) {
            throw InvalidSupplierListing::missing('supplier', $supplierId);
        }

        if ($supplier->merchant_id !== $item->merchant_id) {
            throw InvalidSupplierListing::merchantsDiffer($supplier->merchant_id, $item->merchant_id);
        }

        $variantId = $this->attributes['catalog_item_variant_id'] ?? null;

        if ($variantId === null) {
            return;
        }

        $variantOfItem = CatalogItemVariant::query()
            ->whereKey($variantId)
            ->where('catalog_item_id', $item->getKey())
            ->exists();

        if (! $variantOfItem) {
            throw InvalidSupplierListing::variantNotOfItem($variantId, $item->getKey());
        }
    }

    /**
     * The Cost as Money. Only Money is taken, so no float or decimal ever reaches the columns; the
     * currency is stored upper case, as `Money::of` holds it. Not object-cached: every read builds
     * the Money from the columns, so a `new Money(1250, 'eur')` reads back as EUR at once.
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
        )->withoutObjectCaching();
    }

    /**
     * The Cost converted to `$currency` (`commerce.currency` when null) at read time, through the
     * bound exchange-rate source; never stored (ADR-0005). A Cost already in that currency needs no
     * rate and comes back with a null `rate`. With no rate either way it throws
     * {@see \Rushing\Commerce\Exceptions\ExchangeRateUnavailable}. `$at` is the instant of the rate,
     * now when null.
     */
    public function normalizedCost(?string $currency = null, ?CarbonImmutable $at = null): ConvertedMoney
    {
        return app(CurrencyConverter::class)->convert(
            $this->cost,
            $currency ?? (string) config('commerce.currency', 'USD'),
            $at,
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
