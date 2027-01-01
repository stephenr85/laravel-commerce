<?php

namespace Rushing\Commerce\Exchange\Drivers;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\ExchangeRateRecorder;
use Rushing\Commerce\Exchange\Models\StoredExchangeRate;

/**
 * The `table` exchange-rate driver: rows of the `exchange_rates` table, which a host fills from any
 * feed through {@see \Rushing\Commerce\Exchange\ExchangeRateRecorder}. It answers with the latest row
 * for the pair whose `as_of` is at or before `$at` (now when null); a row after `$at` is never used.
 * Rows with the same `as_of` from two sources: the latest insertion wins (by `created_at`, to the second;
 * recording an existing row again keeps its `created_at`), then the source's name.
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
            ->where('as_of', '<=', ExchangeRateRecorder::instant($at ?? CarbonImmutable::now()))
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
     * The stored rate as a plain decimal string without trailing zeros. A decimal column comes back as
     * a string; on SQLite the column is the rate's own text (see the migration), so no float is read.
     */
    private static function decimal(mixed $raw): string
    {
        // By hand rather than strippedOfTrailingZeros(), which brick/math gained only in 0.14.4.
        $decimal = (string) BigDecimal::of((string) $raw);

        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }
}
