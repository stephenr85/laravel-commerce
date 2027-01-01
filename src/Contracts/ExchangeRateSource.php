<?php

namespace Rushing\Commerce\Contracts;

use Carbon\CarbonImmutable;
use Rushing\Commerce\Exchange\Data\ExchangeRate;

/**
 * Where exchange rates come from (ADR-0005): how many units of `$to` one unit of `$from` buys, as of
 * `$at` (now when null). Null when the source has no rate for that pair; the caller decides what a
 * missing rate means. It names no provider: a host binds its own feed, or fills the `table` driver.
 */
interface ExchangeRateSource
{
    public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?ExchangeRate;
}
