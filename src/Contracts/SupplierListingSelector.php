<?php

namespace Rushing\Commerce\Contracts;

use Rushing\Commerce\Sourcing\Data\SupplierSelection;
use Rushing\Commerce\Sourcing\Models\CatalogItem;
use Rushing\Commerce\Sourcing\Models\CatalogItemVariant;

/**
 * Picks the SupplierListing a quote is figured from (ADR-0005; CONTEXT.md, Sourcing, "Selection").
 * With a variant, that variant's listings are the candidates; with none, the item's own (the
 * listings that name no variant). Null only when there is no candidate listing. `$currency` is the
 * currency the normalised cost is figured in, `commerce.currency` when null. A host replaces the
 * package's default by binding its own implementation of this contract.
 */
interface SupplierListingSelector
{
    public function select(CatalogItem $item, ?CatalogItemVariant $variant = null, ?string $currency = null): ?SupplierSelection;
}
