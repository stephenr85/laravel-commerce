<?php

namespace Rushing\Commerce\Quoting\Enums;

/**
 * What a Quote line was figured from (CONTEXT.md, Quoting): a SupplierListing, a CatalogItem, or nothing the package
 * keeps (time, a one-off).
 */
enum QuoteLineSourceKind: string
{
    case SupplierListing = 'supplier_listing';
    case CatalogItem = 'catalog_item';
    case None = 'none';
}
