<?php

namespace Rushing\Commerce\Data;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Rushing\Commerce\Enums\InvoiceStatus;
use Rushing\Commerce\Exceptions\InvoiceDoesNotAddUp;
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
 * instead, and any Invoice may carry a due date and a note to the customer. A Bill's Invoice
 * takes plain lines through {@see withLines()}, which adds their amounts to the Bill's total.
 * Whenever an Invoice carries plain lines, its lines, currency and total must agree
 * ({@see chargeableMeteredAmounts()}); a rail refuses one that does not.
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

    /**
     * This Invoice with plain lines added after any it has, and their amounts added to its total. For a Bill's Invoice
     * the total stays the Bill's own, rounded once (ADR-0002), plus the whole minor units of each plain line: nothing
     * is recomputed from the metered lines. Throws when a line is in another currency than the total.
     *
     * @param  array<int, InvoiceLine>  $lines
     */
    public function withLines(array $lines): self
    {
        return new self(
            id: $this->id,
            customer: $this->customer,
            lineItems: $this->lineItems,
            total: array_reduce($lines, fn (Money $sum, InvoiceLine $line): Money => $sum->plus($line->amount), $this->total),
            status: $this->status,
            billReference: $this->billReference,
            dueDate: $this->dueDate,
            lines: [...array_values($this->lines), ...array_values($lines)],
            note: $this->note,
        );
    }

    /**
     * For an Invoice with plain lines: the whole minor units to charge for each metered `lineItem`, in order, such that
     * they and the plain lines' amounts sum to exactly `total`. Checks, and throws {@see InvoiceDoesNotAddUp} unless:
     *
     * - every plain line's unit price and amount are in the total's currency;
     * - every plain line's amount is its quantity x unit price ({@see InvoiceLine::extend()});
     * - with no metered lines, the total is the sum of the plain amounts;
     * - with metered lines, the currency has two decimal places (their amounts are fractional dollars) and what is left
     *   of the total after the plain amounts is the metered lines' sum, to within the rounding below.
     *
     * The metered part of the total was rounded once, on the Bill's total (ADR-0002), while each metered line rounds on
     * its own when it is sent, so the two can differ by a minor unit or so (three lines of $0.333 are 33 cents each,
     * and $1.00 together). The difference, never more than half a minor unit a line plus the total's own half, goes on
     * the largest metered line (the first of equals), so the rail is sent exactly the recorded total. A larger
     * difference is not rounding and is refused.
     *
     * An Invoice with no plain lines is not this method's business: a rail sends its metered lines as it always has.
     *
     * @return list<int>
     */
    public function chargeableMeteredAmounts(): array
    {
        $currency = strtoupper($this->total->currency);
        $plain = 0;

        foreach (array_values($this->lines) as $n => $line) {
            if (strtoupper($line->unitPrice->currency) !== $currency || strtoupper($line->amount->currency) !== $currency) {
                throw InvoiceDoesNotAddUp::because($this->id, "line {$n} [{$line->description}] is priced in {$line->unitPrice->currency} and amounts to {$line->amount->currency}, on an invoice in {$currency}.");
            }

            $extended = InvoiceLine::extend($line->unitPrice, $line->quantity)->minorUnits;

            if ($line->amount->minorUnits !== $extended) {
                throw InvoiceDoesNotAddUp::because($this->id, "line {$n} [{$line->description}] says {$line->amount->minorUnits}, and its quantity x unit price is {$extended}.");
            }

            $plain += $extended;
        }

        $metered = array_map(fn (BillingLineItem $item): int => (int) round($item->amountUsd * 100), array_values($this->lineItems));
        $residual = $this->total->minorUnits - $plain - array_sum($metered);

        if ($metered === []) {
            if ($residual !== 0) {
                throw InvoiceDoesNotAddUp::because($this->id, "its total is {$this->total->minorUnits} and its lines come to {$plain}.");
            }

            return [];
        }

        if ($this->total->decimals() !== 2) {
            throw InvoiceDoesNotAddUp::because($this->id, "metered lines are fractional dollars and cannot be charged in {$currency}.");
        }

        if (abs($residual) > intdiv(count($metered) + 1, 2)) {
            $sum = $plain + array_sum($metered);

            throw InvoiceDoesNotAddUp::because($this->id, "its total is {$this->total->minorUnits} and its lines come to {$sum}.");
        }

        if ($residual !== 0) {
            $metered[array_search(max($metered), $metered, true)] += $residual;
        }

        return $metered;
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
