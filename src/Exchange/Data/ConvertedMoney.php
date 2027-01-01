<?php

namespace Rushing\Commerce\Exchange\Data;

use Rushing\Commerce\Data\Money;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * The result of a conversion: the converted Money, and the ExchangeRate it was figured at, so a host
 * can record the rate on what it built from the amount. `rate` is null when the Money was already in
 * the target currency. When only the inverse pair was known, `rate` is that inverse rate as the
 * source gave it (its `from` is the target currency), and the amount was divided by it.
 */
class ConvertedMoney extends Data implements SchemaIdentity
{
    public function __construct(
        public Money $money,
        public ?ExchangeRate $rate = null,
    ) {}

    public static function schemaName(): string
    {
        return 'commerce/converted-money';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
