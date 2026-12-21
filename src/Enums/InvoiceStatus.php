<?php

namespace Rushing\Commerce\Enums;

enum InvoiceStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Void = 'void';
    // The provider (or the merchant in its dashboard) gave up collecting it; it can still be paid or voided.
    case Uncollectible = 'uncollectible';
}
