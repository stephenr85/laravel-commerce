<?php

namespace Rushing\Commerce\Data;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Rushing\Commerce\Enums\InvoiceStatus;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A statement of what is owed, before payment — the collectible projection of a
 * finalized Bill. It preserves the Bill's fractional-USD lines for provenance but
 * carries a single chargeable Money total: the sub-cent metering lines round once,
 * here, into a Money amount (ADR-0002). The platform's Bill keeps the authoritative
 * pricing/rollup math; the Invoice never recomputes it.
 *
 * An Invoice with no Bill behind it ({@see forLines()}) carries plain {@see InvoiceLine}s
 * instead, and any Invoice may carry a due date and a note to the customer.
 */
class Invoice extends Data implements SchemaIdentity
{
    /**
     * @param  array<int, BillingLineItem>  $lineItems
     * @param  array<int, InvoiceLine>  $lines
     */
    public function __construct(
        public string $id,
        public Customer $customer,
        #[DataCollectionOf(BillingLineItem::class)]
        public array $lineItems,
        public Money $total,
        public InvoiceStatus $status = InvoiceStatus::Open,
        public ?string $billReference = null,
        // The instant the invoice falls due, given to the rail as it stands (a host that means "by the end of the
        // 15th" passes that instant). Null: the rail's own terms (Stripe: 30 days from issue).
        public ?CarbonImmutable $dueDate = null,
        // Plain priced lines (hours, a fixed fee), beside or instead of the metered `lineItems`.
        #[DataCollectionOf(InvoiceLine::class)]
        public array $lines = [],
        // A note to the customer, shown on the invoice (Stripe: its memo).
        public ?string $note = null,
    ) {}

    public static function fromComposedBill(
        ComposedBill $bill,
        Customer $customer,
        string $currency = 'USD',
        ?string $billReference = null,
    ): self {
        return new self(
            id: (string) Str::uuid(),
            customer: $customer,
            lineItems: $bill->lineItems,
            total: Money::fromUsd($bill->totalUsd, $currency),
            status: InvoiceStatus::Open,
            billReference: $billReference,
        );
    }

    /**
     * An Invoice of plain lines, with no Bill behind it. Its total is the sum of the lines' amounts, each already whole
     * minor units ({@see InvoiceLine::extend()}), so nothing rounds here. Every line is in `$currency`.
     *
     * @param  array<int, InvoiceLine>  $lines
     */
    public static function forLines(
        Customer $customer,
        array $lines,
        ?CarbonImmutable $dueDate = null,
        ?string $note = null,
        ?string $billReference = null,
        string $currency = 'USD',
    ): self {
        return new self(
            id: (string) Str::uuid(),
            customer: $customer,
            lineItems: [],
            total: array_reduce($lines, fn (Money $sum, InvoiceLine $line): Money => $sum->plus($line->amount), Money::zero($currency)),
            status: InvoiceStatus::Open,
            billReference: $billReference,
            dueDate: $dueDate,
            lines: array_values($lines),
            note: $note,
        );
    }

    public function withStatus(InvoiceStatus $status): self
    {
        return new self(
            id: $this->id,
            customer: $this->customer,
            lineItems: $this->lineItems,
            total: $this->total,
            status: $status,
            billReference: $this->billReference,
            dueDate: $this->dueDate,
            lines: $this->lines,
            note: $this->note,
        );
    }

    public static function schemaName(): string
    {
        return 'commerce/invoice';
    }

    /**
     * Version 2 (purchase-walkthrough BUY-02): gained its nested Customer, additive and nullable, so the v1 -> v2 step is the
     * identity on a stored payload. v1 stays frozen as written.
     *
     * Version 3 (modelcity-clients 18): gained `dueDate`, `lines` and `note`, additive and defaulted, so the v2 -> v3
     * step is the identity too.
     */
    public static function schemaVersion(): int
    {
        return 3;
    }
}
