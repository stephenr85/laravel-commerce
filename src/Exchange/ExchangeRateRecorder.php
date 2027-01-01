<?php

namespace Rushing\Commerce\Exchange;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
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
        $decimal = BigDecimal::of($rate->rate);

        if (! $decimal->isPositive()) {
            throw new InvalidArgumentException("An exchange rate must be positive; got {$rate->rate} for {$rate->from} to {$rate->to}.");
        }

        // The column is decimal(24,12): refuse what it would round rather than store a different rate.
        // Integral digits from the plain string: getIntegralPart() differs across brick/math 0.14 to 1.0.
        if ($decimal->getScale() > 12 || strlen(explode('.', (string) $decimal)[0]) > 12) {
            throw new InvalidArgumentException("An exchange rate must fit 12 digits before and 12 after the point; got {$rate->rate} for {$rate->from} to {$rate->to}.");
        }

        return StoredExchangeRate::query()->updateOrCreate(
            [
                'base' => strtoupper($rate->from),
                'quote' => strtoupper($rate->to),
                'as_of' => self::instant($rate->asOf),
                'source' => $rate->source,
            ],
            ['rate' => (string) $decimal],
        );
    }

    /**
     * A time as the table stores and compares it: UTC, to the microsecond. The table driver binds `$at`
     * the same way, so a rate from 12:00:00.900 is never taken for 12:00:00.100.
     */
    public static function instant(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.u');
    }
}
