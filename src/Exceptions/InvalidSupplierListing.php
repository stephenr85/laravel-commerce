<?php

namespace Rushing\Commerce\Exceptions;

use InvalidArgumentException;

/**
 * A SupplierListing that would be saved in a shape the Sourcing model does not allow (ADR-0005): a
 * Cost that is not whole minor units and a three-letter upper-case code, a variant that is not one
 * of the listing's own item, or a Supplier and item of different Merchants. Checked when the
 * listing is saved, so a direct write to a column is caught as well as the `cost` attribute.
 */
class InvalidSupplierListing extends InvalidArgumentException
{
    public static function cost(string $why): self
    {
        return new self("A supplier listing's cost {$why}.");
    }

    public static function variantNotOfItem(string $variantId, string $itemId): self
    {
        return new self("Variant {$variantId} is not a variant of catalog item {$itemId}, so a listing of that item cannot name it.");
    }

    public static function missing(string $what, ?string $id): self
    {
        return new self(sprintf('A supplier listing names %s %s, which does not exist.', $what, $id ?? '(none)'));
    }

    public static function merchantsDiffer(string $supplierMerchant, string $itemMerchant): self
    {
        return new self("A supplier of merchant {$supplierMerchant} cannot list a catalog item of merchant {$itemMerchant}.");
    }
}
