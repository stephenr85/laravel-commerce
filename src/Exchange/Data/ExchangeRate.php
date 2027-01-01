<?php

namespace Rushing\Commerce\Exchange\Data;

use Carbon\CarbonImmutable;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * How many units of `to` one unit of `from` buys, as of `asOf`, from a named `source` (CONTEXT.md,
 * Sourcing). The rate is a decimal string, never a float, so no precision is lost on the way in.
 */
class ExchangeRate extends Data implements SchemaIdentity
{
    public function __construct(
        public string $from,
        public string $to,
        public string $rate,
        public CarbonImmutable $asOf,
        public string $source,
    ) {}

    public static function schemaName(): string
    {
        return 'commerce/exchange-rate';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
