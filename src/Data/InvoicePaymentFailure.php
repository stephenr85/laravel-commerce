<?php

namespace Rushing\Commerce\Data;

use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A neutral inbound fact that an attempt to collect a provider invoice failed. The invoice stays open and owed:
 * `nextAttemptAt` (a Unix time) is when the rail tries again by itself. Null means this event names no retry
 * time, not that the rail will not retry: a later event (an invoice update) can carry one.
 */
class InvoicePaymentFailure extends Data implements SchemaIdentity
{
    public function __construct(
        public string $invoiceRef,
        public Money $amountDue,
        public int $attemptCount,
        // The `bill_id` CashierInvoiceIssuer wrote into the invoice's metadata; null on an invoice this engine did not issue.
        public ?string $billReference = null,
        public ?int $nextAttemptAt = null,
        public ?string $customerRef = null,
        public ?string $rail = null,
    ) {}

    public static function schemaName(): string
    {
        return 'commerce/invoice-payment-failure';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
