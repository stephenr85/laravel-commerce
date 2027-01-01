<?php

namespace Rushing\Commerce\Exceptions;

use InvalidArgumentException;

/**
 * A SupplierDefault that would be saved in a shape the Sourcing model does not allow (ADR-0005): no
 * Merchant or category, a Supplier that does not exist, or a Supplier of another Merchant. Checked
 * when the default is saved, however its columns were written.
 */
class InvalidSupplierDefault extends InvalidArgumentException
{
    public static function needs(string $column): self
    {
        return new self("A category's default supplier needs a non-empty {$column}.");
    }

    public static function missingSupplier(?string $id): self
    {
        return new self(sprintf('A category\'s default supplier names supplier %s, which does not exist.', $id ?? '(none)'));
    }

    public static function merchantsDiffer(string $supplierMerchant, string $merchant): self
    {
        return new self("A supplier of merchant {$supplierMerchant} cannot be a category default for merchant {$merchant}.");
    }
}
