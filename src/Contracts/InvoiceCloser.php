<?php

namespace Rushing\Commerce\Contracts;

use Rushing\Commerce\Data\InvoiceRef;
use Rushing\Commerce\Exceptions\InvoiceNotOpen;

/**
 * Close an invoice the rail issued without the rail collecting it: record that it was paid outside the rail (a check,
 * cash), or void it. A sibling of {@see InvoiceIssuer}, by the provider reference the issue returned; the returned ref
 * carries the status the rail now holds. Both throw {@see InvoiceNotOpen} when the rail refuses (the invoice is already
 * paid or void, or the rail does not know it). The provider's own report of a void or uncollectible invoice arrives
 * later through {@see InvoiceClosureReconciler}.
 */
interface InvoiceCloser
{
    /** Mark the invoice paid with no money moving through the rail. The returned ref says `paidOutside`. */
    public function paidOutside(string $providerRef): InvoiceRef;

    /** Void the invoice: nothing is owed on it any more. */
    public function void(string $providerRef): InvoiceRef;
}
