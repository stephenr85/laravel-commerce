<?php

namespace Rushing\Commerce\Exceptions;

use InvalidArgumentException;

/**
 * An Invoice with plain lines whose parts disagree: a line amount that is not its quantity x unit price, a second
 * currency, or a total that is not what its lines come to. A rail refuses it before it writes anything for the
 * invoice, since what the provider would total is then not what the Invoice says is owed.
 */
class InvoiceDoesNotAddUp extends InvalidArgumentException
{
    public static function because(string $invoiceId, string $why): self
    {
        return new self("Invoice [{$invoiceId}] does not add up: {$why}");
    }
}
