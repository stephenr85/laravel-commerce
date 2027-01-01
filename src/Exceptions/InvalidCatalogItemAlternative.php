<?php

namespace Rushing\Commerce\Exceptions;

use InvalidArgumentException;

/**
 * A link between two CatalogItems as alternatives (ADR-0005) that the Sourcing model does not allow:
 * an item linked to itself, items of different Merchants, a pair not stored lower id first, an item
 * that does not exist, or a change to a stored pair. Checked when the pair is saved, so a direct
 * create of the pair model is caught as well as `CatalogItem::linkAlternative()`.
 */
class InvalidCatalogItemAlternative extends InvalidArgumentException
{
    public static function self(string $id): self
    {
        return new self("Catalog item {$id} cannot be its own alternative.");
    }

    public static function merchantsDiffer(string $merchant, string $otherMerchant): self
    {
        return new self("A catalog item of merchant {$merchant} cannot be linked as an alternative to one of merchant {$otherMerchant}.");
    }

    public static function order(string $first, string $second): self
    {
        return new self("An alternatives pair is stored lower id first, so {$first} cannot come before {$second}.");
    }

    public static function missing(?string $id): self
    {
        return new self(sprintf('An alternatives pair names catalog item %s, which does not exist.', $id ?? '(none)'));
    }

    public static function frozen(): self
    {
        return new self('An alternatives pair is never changed: unlink it and link the new pair.');
    }
}
