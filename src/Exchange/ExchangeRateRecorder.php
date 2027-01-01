<?php

namespace Rushing\Commerce\Exchange;

use Brick\Math\BigDecimal;
use InvalidArgumentException;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\Models\StoredExchangeRate;

/**
 * Writes exchange rates into the `exchange_rates` table, which the `table` driver reads, so a host
 * can fill it from any feed. Recording the same pair, time and source again replaces the rate: the
 * row is keyed by (`base`, `quote`, `as_of`, `source`).
 */
class ExchangeRateRecorder
{
    public function record(ExchangeRate $rate): StoredExchangeRate
    {
        if (! BigDecimal::of($rate->rate)->isPositive()) {
            throw new InvalidArgumentException("An exchange rate must be positive; got {$rate->rate} for {$rate->from} to {$rate->to}.");
        }

        return StoredExchangeRate::query()->updateOrCreate(
            [
                'base' => strtoupper($rate->from),
                'quote' => strtoupper($rate->to),
                'as_of' => $rate->asOf->utc()->format('Y-m-d H:i:s'),
                'source' => $rate->source,
            ],
            ['rate' => $rate->rate],
        );
    }
}
