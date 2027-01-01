<?php

namespace Rushing\Commerce\Sourcing\Enums;

/**
 * Which step of the selection (CONTEXT.md, Sourcing) decided the listing a quote is figured from.
 */
enum SelectionReason: string
{
    /** The listing of the item's preferred Supplier. */
    case PreferredSupplier = 'preferred_supplier';

    /** The listing of the Merchant's default Supplier for the item's category. */
    case CategoryDefault = 'category_default';

    /** Neither applied: the listing with the highest normalised cost. */
    case HighestCost = 'highest_cost';
}
