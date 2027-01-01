<?php

namespace Rushing\Commerce\Exchange\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One recorded exchange rate: how many units of `quote` one unit of `base` buys, as of `as_of`,
 * from `source`. Written by {@see \Rushing\Commerce\Exchange\ExchangeRateRecorder}, read by the
 * `table` driver. The rate is read raw, never through a float cast.
 *
 * @property string $id
 * @property string $base
 * @property string $quote
 * @property string $rate
 * @property string $source
 */
class StoredExchangeRate extends Model
{
    use HasUuids;

    protected $guarded = [];

    public function getTable(): string
    {
        return config('commerce.table_names.exchange_rates', 'commerce_exchange_rates');
    }
}
