<?php

namespace Rushing\Commerce\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Rushing\Commerce\Contracts\InvoiceCloser;
use Rushing\Commerce\Contracts\InvoiceIssuer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceRef;
use Rushing\Commerce\Enums\InvoiceStatus;
use Rushing\Commerce\Exceptions\InvoiceNotOpen;

/**
 * The fake rail's invoice: issued and paid at once, with nothing sent (purchase-walkthrough BUY-3: "bill marked paid"
 * under the fake rail). The caller reconciles it through the same InvoiceReconciler a provider webhook reaches.
 *
 * With `commerce.fake.invoices` set to `open` (modelcity-clients 18) the invoice is issued OPEN instead, as a provider's
 * payable invoice is, and stays open until the host closes it: paid outside the rail, or void. The rail keeps each open
 * invoice's status in the default cache store, so a later request can close it, and it refuses what Stripe refuses: an
 * invoice already paid or void, or one it never issued open (every invoice of the default `paid` mode). Nothing is kept
 * in the default mode.
 */
class FakeInvoiceIssuer implements InvoiceCloser, InvoiceIssuer
{
    /** Cache key prefix for an invoice issued open: `['status' => InvoiceStatus value, 'billReference' => ?string]`. */
    private const ISSUED = 'commerce:fake:invoice:';

    public function issue(Invoice $invoice): InvoiceRef
    {
        $providerRef = 'fake_in_'.Str::lower(Str::random(16));

        if (config('commerce.fake.invoices') !== 'open') {
            return new InvoiceRef(providerRef: $providerRef, paid: true, billReference: $invoice->billReference);
        }

        $this->keep($providerRef, InvoiceStatus::Open, $invoice->billReference);

        return new InvoiceRef(providerRef: $providerRef, paid: false, billReference: $invoice->billReference);
    }

    public function paidOutside(string $providerRef): InvoiceRef
    {
        return $this->close($providerRef, InvoiceStatus::Paid, 'mark paid outside');
    }

    public function void(string $providerRef): InvoiceRef
    {
        return $this->close($providerRef, InvoiceStatus::Void, 'void');
    }

    private function close(string $providerRef, InvoiceStatus $to, string $what): InvoiceRef
    {
        $issued = Cache::store()->get(self::ISSUED.$providerRef);

        if (! is_array($issued)) {
            throw InvoiceNotOpen::for($providerRef, $what, 'the fake rail holds no open invoice by that reference.');
        }

        if ($issued['status'] !== InvoiceStatus::Open->value) {
            throw InvoiceNotOpen::for($providerRef, $what, "it is already {$issued['status']}.");
        }

        $this->keep($providerRef, $to, $issued['billReference']);

        return new InvoiceRef(
            providerRef: $providerRef,
            paid: $to === InvoiceStatus::Paid,
            billReference: $issued['billReference'],
            status: $to,
            paidOutside: $to === InvoiceStatus::Paid,
        );
    }

    private function keep(string $providerRef, InvoiceStatus $status, ?string $billReference): void
    {
        // Through store(), as FakeDriver keeps its pending legs: the root cache store, whatever a tenancy bootstrapper
        // does to the facade.
        Cache::store()->forever(self::ISSUED.$providerRef, ['status' => $status->value, 'billReference' => $billReference]);
    }
}
