<?php

namespace Rushing\Commerce\Contracts;

use Rushing\Commerce\Data\InvoiceRef;

/**
 * A host reconciles an invoice the provider reports closed WITHOUT payment back onto its own statement: voided, or
 * marked uncollectible. A sibling of {@see InvoiceReconciler} (which keeps its one method, `paid`), given the neutral
 * {@see InvoiceRef} a driver translated from the provider's event, its `status` saying which. Idempotent by contract —
 * a redelivered event must be a no-op.
 */
interface InvoiceClosureReconciler
{
    public function voided(InvoiceRef $ref): void;

    public function uncollectible(InvoiceRef $ref): void;
}
