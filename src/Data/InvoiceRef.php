<?php

namespace Rushing\Commerce\Data;

use Rushing\Commerce\Contracts\InvoiceClosureReconciler;
use Rushing\Commerce\Contracts\InvoiceReconciler;
use Rushing\Commerce\Enums\InvoiceStatus;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A neutral reference to a provider invoice, carried inbound when the provider reports
 * it settled. A host {@see InvoiceReconciler} maps `providerRef`
 * back to whatever it issued the invoice against (its Bill / Order) and marks it paid. The
 * engine never learns the host's statement model. The same ref carries an invoice closed without
 * payment (`status` Void or Uncollectible) to a host {@see InvoiceClosureReconciler}.
 */
class InvoiceRef extends Data implements SchemaIdentity
{
    public function __construct(
        public string $providerRef,
        public bool $paid = true,
        public ?string $billReference = null,
        // Where the invoice stands on the rail. Never null once built: left out, it is read from `paid` (Paid or Open),
        // which is all a ref said before version 2.
        public ?InvoiceStatus $status = null,
        // Paid with no money moving through the rail (a check, cash): there is no Payment on the rail to look for. Set
        // only when the WHOLE invoice was paid so; one paid partly outside the rail has a Payment on it and says false.
        public bool $paidOutside = false,
    ) {
        $this->status ??= $paid ? InvoiceStatus::Paid : InvoiceStatus::Open;
    }

    public static function schemaName(): string
    {
        return 'commerce/invoice-ref';
    }

    /**
     * Version 2 (modelcity-clients 18): gained `status` and `paidOutside`, additive and defaulted, so the v1 -> v2 step
     * is the identity on a stored payload.
     */
    public static function schemaVersion(): int
    {
        return 2;
    }
}
