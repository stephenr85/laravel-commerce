<?php

namespace Rushing\Commerce\Exceptions;

/**
 * A line and what rolls into it sum to more minor units than an InvoiceLine can extend (its quantity is scaled by
 * 10,000 in a 64-bit integer), so the customer view could not be invoiced.
 */
class RollUpOutOfRange extends InvalidRollUp
{
    public static function for(string $target, int $limit): self
    {
        return new self("Quote line [{$target}] and the lines rolled into it sum beyond {$limit} minor units in either direction, more than an InvoiceLine can extend.");
    }
}
