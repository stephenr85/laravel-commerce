<?php

namespace Rushing\Commerce\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The rail refused to close an invoice (mark it paid outside, or void it): it is already paid or void, or the rail
 * does not know the reference. The same exception on every rail, the provider's own refusal kept as `previous`.
 */
class InvoiceNotOpen extends RuntimeException
{
    public static function for(string $providerRef, string $what, string $why, ?Throwable $previous = null): self
    {
        return new self("Cannot {$what} invoice [{$providerRef}]: {$why}", 0, $previous);
    }
}
