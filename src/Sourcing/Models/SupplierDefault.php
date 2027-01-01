<?php

namespace Rushing\Commerce\Sourcing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rushing\Commerce\Exceptions\InvalidSupplierDefault;

/**
 * A Merchant's default Supplier for one category (`category_ref`, opaque: the host's taxonomy), the
 * selection's second step (CONTEXT.md, Sourcing). One per Merchant and category.
 *
 * Saving checks that the Supplier exists and is the same Merchant's, however the columns were
 * written, as a SupplierListing's save does. A query-builder `update()` skips model events and so
 * skips the check, as for every Eloquent model.
 *
 * @property string $id
 * @property string $merchant_id
 * @property string $category_ref
 * @property string $supplier_id
 */
class SupplierDefault extends Model
{
    use HasUuids;

    protected $guarded = [];

    public function getTable(): string
    {
        return config('commerce.table_names.supplier_defaults', 'commerce_supplier_defaults');
    }

    protected static function booted(): void
    {
        static::saving(function (SupplierDefault $default): void {
            $default->assertSupplier();
        });
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    private function assertSupplier(): void
    {
        foreach (['merchant_id', 'category_ref'] as $column) {
            $value = $this->attributes[$column] ?? null;

            if (! is_string($value) || trim($value) === '') {
                throw InvalidSupplierDefault::needs($column);
            }
        }

        if ($this->exists && ! $this->isDirty(['merchant_id', 'supplier_id'])) {
            return;
        }

        $supplierId = $this->attributes['supplier_id'] ?? null;
        $supplier = $supplierId === null ? null : Supplier::query()->find($supplierId);

        if ($supplier === null) {
            throw InvalidSupplierDefault::missingSupplier($supplierId);
        }

        if ($supplier->merchant_id !== $this->attributes['merchant_id']) {
            throw InvalidSupplierDefault::merchantsDiffer($supplier->merchant_id, $this->attributes['merchant_id']);
        }
    }
}
