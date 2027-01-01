<?php

namespace Rushing\Commerce\Exchange\Drivers;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Exchange\Data\ExchangeRate;

/**
 * The `fixed` exchange-rate driver: rates written in config, `commerce.exchange.fixed`, as
 * `['EUR' => ['USD' => '1.0832']]`. Each is stamped as of the instant asked for (now when none),
 * from the source `config`. A rate must be a decimal string: a float is refused rather than read
 * with its rounding.
 */
class FixedRates implements ExchangeRateSource
{
    /** @param  array<string, array<string, string>>  $rates */
    public function __construct(private readonly array $rates) {}

    public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?ExchangeRate
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        $rate = $this->rates[$from][$to] ?? null;

        if ($rate === null) {
            return null;
        }

        if (! is_string($rate)) {
            throw new InvalidArgumentException(
                "commerce.exchange.fixed.{$from}.{$to} must be a decimal string, such as '1.0832'; got ".get_debug_type($rate).'.'
            );
        }

        return new ExchangeRate($from, $to, $rate, $at ?? CarbonImmutable::now(), 'config');
    }
}
