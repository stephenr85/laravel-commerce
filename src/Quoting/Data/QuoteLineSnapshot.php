<?php

namespace Rushing\Commerce\Quoting\Data;

use Carbon\CarbonImmutable;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Sourcing\Data\SupplierSelection;
use Rushing\Commerce\Sourcing\Enums\SelectionReason;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * What figured a sourced Quote line, for the Merchant only (ADR-0007, CONTEXT.md "Snapshot"): the SupplierListing's id,
 * its cost and currency, its URL and `checkedAt` as they stood, the selection step that chose it, and the ExchangeRate
 * its cost was normalised at (null when it was already in the quote's currency). A record of the quote, kept in its
 * revision; nothing here is stored on the listing, and it never reaches the Customer's view.
 *
 * Build one with {@see fromSelection()}. Its values are readonly; {@see copy()} hands out one with Money and rate of its
 * own, which is how a QuoteLine takes it.
 */
class QuoteLineSnapshot extends Data implements SchemaIdentity
{
    public readonly Money $cost;

    public readonly ?ExchangeRate $rate;

    public function __construct(
        public readonly string $listingId,
        Money $cost,
        public readonly CarbonImmutable $checkedAt,
        public readonly SelectionReason $reason,
        public readonly ?string $url = null,
        ?ExchangeRate $rate = null,
    ) {
        $this->cost = new Money($cost->minorUnits, strtoupper($cost->currency));
        $this->rate = $rate === null ? null : new ExchangeRate($rate->from, $rate->to, $rate->rate, $rate->asOf, $rate->source);
    }

    /** The snapshot of a selection (ADR-0005), as the selector gave it. */
    public static function fromSelection(SupplierSelection $selection): self
    {
        return new self(
            listingId: $selection->listing->id,
            cost: $selection->listing->cost,
            checkedAt: $selection->listing->checkedAt,
            reason: $selection->reason,
            url: $selection->listing->url,
            rate: $selection->rate,
        );
    }

    public function copy(): self
    {
        return new self($this->listingId, $this->cost, $this->checkedAt, $this->reason, $this->url, $this->rate);
    }

    public static function schemaName(): string
    {
        return 'commerce/quote-line-snapshot';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
