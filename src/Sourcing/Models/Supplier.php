<?php

namespace Rushing\Commerce\Sourcing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A party a Merchant buys from (CONTEXT.md, Sourcing). Never a Customer. What it sells, and at what
 * Cost, is its SupplierListings.
 *
 * @property string $id
 * @property string $merchant_id
 * @property string $name
 * @property string|null $url
 */
class Supplier extends Model
{
    use HasUuids;

    protected $guarded = [];

    public function getTable(): string
    {
        return config('commerce.table_names.suppliers', 'commerce_suppliers');
    }

    /** @return HasMany<SupplierListing, $this> */
    public function listings(): HasMany
    {
        return $this->hasMany(SupplierListing::class, 'supplier_id');
    }
}
