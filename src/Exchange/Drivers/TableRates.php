<?php

namespace Rushing\Commerce\Exchange\Drivers;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\Models\StoredExchangeRate;

/**
 * The `table` exchange-rate driver: rows of the `exchange_rates` table, which a host fills from any
 * feed through {@see \Rushing\Commerce\Exchange\ExchangeRateRecorder}. It answers with the latest row
 * for the pair whose `as_of` is at or before `$at` (now when null); a row after `$at` is never used.
 * Rows with the same `as_of` from two sources: the one recorded last wins, then the source's name.
 */
class TableRates implements ExchangeRateSource
{
    public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?ExchangeRate
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        $row = StoredExchangeRate::query()
            ->where('base', $from)
            ->where('quote', $to)
            ->where('as_of', '<=', ($at ?? CarbonImmutable::now())->utc())
            ->orderByDesc('as_of')
            ->orderByDesc('created_at')
            ->orderBy('source')
            ->first();

        if ($row === null) {
            return null;
        }

        return new ExchangeRate(
            $from,
            $to,
            self::decimal($row->getRawOriginal('rate')),
            CarbonImmutable::parse($row->getRawOriginal('as_of'), 'UTC'),
            $row->source,
        );
    }

    /**
     * The stored rate as a plain decimal string without trailing zeros. A database returns a decimal
     * column as a string; SQLite, which has no decimal type, may hand back a float, which is read by
     * its shortest string form.
     */
    private static function decimal(mixed $raw): string
    {
        // By hand rather than strippedOfTrailingZeros(), which brick/math gained only in 0.14.4.
        $decimal = (string) BigDecimal::of((string) $raw);

        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }
}
