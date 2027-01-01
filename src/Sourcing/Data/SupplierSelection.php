<?php

namespace Rushing\Commerce\Sourcing\Data;

use Carbon\CarbonImmutable;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Sourcing\Enums\SelectionReason;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * The listing a quote is figured from, and why (CONTEXT.md, Sourcing, "Selection"): the listing, the
 * step that decided it, its normalised cost in the currency asked for, the ExchangeRate that cost was
 * figured at (null when the listing was already in that currency), and when the listing was checked.
 * A record of the choice, so a host can keep it on its quote; nothing here is stored on the listing.
 */
class SupplierSelection extends Data implements SchemaIdentity
{
    public function __construct(
        public SupplierListing $listing,
        public SelectionReason $reason,
        public Money $normalizedCost,
        public CarbonImmutable $checkedAt,
        public ?ExchangeRate $rate = null,
    ) {}

    public static function schemaName(): string
    {
        return 'commerce/supplier-selection';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
