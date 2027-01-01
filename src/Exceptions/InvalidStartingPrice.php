<?php

namespace Rushing\Commerce\Exceptions;

use InvalidArgumentException;

/**
 * A Starting price that would be saved in a shape the Sourcing model does not allow (sourcing 12):
 * an amount without a currency or a currency without an amount, an amount that is not whole,
 * non-negative minor units, or a currency that is not three letters. Checked when the CatalogItem
 * or CatalogItemVariant is saved, however its columns were written.
 */
class InvalidStartingPrice extends InvalidArgumentException
{
    public static function half(string $model, string $present, string $missing): self
    {
        return new self("A {$model}'s starting price is an amount and a currency together or neither; {$present} is set without {$missing}.");
    }

    public static function amount(string $model, mixed $value): self
    {
        return new self(sprintf(
            "A %s's starting price is whole, non-negative minor units; got %s.",
            $model,
            is_scalar($value) ? get_debug_type($value).' '.var_export($value, true) : get_debug_type($value),
        ));
    }

    public static function currency(string $model, mixed $value): self
    {
        return new self(sprintf(
            "A %s's starting price currency is three letters; got %s.",
            $model,
            is_scalar($value) ? var_export($value, true) : get_debug_type($value),
        ));
    }
}
