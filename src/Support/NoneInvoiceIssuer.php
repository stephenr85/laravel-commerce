<?php

namespace Rushing\Commerce\Support;

use Rushing\Commerce\Contracts\InvoiceCloser;
use Rushing\Commerce\Contracts\InvoiceIssuer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceRef;
use Rushing\Commerce\Exceptions\MoneyInUnavailable;

/** The none rail sends no invoice (BUY-4, C-3), so it has none to close. */
class NoneInvoiceIssuer implements InvoiceCloser, InvoiceIssuer
{
    public function issue(Invoice $invoice): InvoiceRef
    {
        throw MoneyInUnavailable::make('send an invoice');
    }

    public function paidOutside(string $providerRef): InvoiceRef
    {
        throw MoneyInUnavailable::make('mark an invoice paid');
    }

    public function void(string $providerRef): InvoiceRef
    {
        throw MoneyInUnavailable::make('void an invoice');
    }
}
