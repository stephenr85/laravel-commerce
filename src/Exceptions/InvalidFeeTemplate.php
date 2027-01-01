<?php

namespace Rushing\Commerce\Exceptions;

use InvalidArgumentException;

/**
 * A FeeTemplate that would be saved in a shape Quoting does not allow (ADR-0006): an amount that is not whole minor
 * units and a three-letter upper-case code, or a blank Merchant, name or description. Checked when the template is
 * saved, so a direct write to a column is caught as well as the `amount` attribute.
 */
class InvalidFeeTemplate extends InvalidArgumentException
{
    public static function amount(string $why): self
    {
        return new self("A fee template's amount {$why}.");
    }

    public static function blank(string $column): self
    {
        return new self("A fee template's {$column} is not blank.");
    }
}
