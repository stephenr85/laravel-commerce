<?php

namespace Rushing\Commerce\Quoting\Data;

use Rushing\Commerce\Exceptions\InvalidQuote;
use Rushing\Commerce\Quoting\Enums\QuoteLineSourceKind;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * What a Quote line was figured from: a SupplierListing or a CatalogItem by its id, or none. The id is the record's
 * key, kept as a string; nothing here reads the record, and a Quote is not stored (ADR-0006).
 */
class QuoteLineSource extends Data implements SchemaIdentity
{
    public function __construct(
        public QuoteLineSourceKind $kind = QuoteLineSourceKind::None,
        public ?string $id = null,
    ) {
        $hasId = $id !== null && $id !== '';

        if ($kind === QuoteLineSourceKind::None ? $hasId : ! $hasId) {
            throw InvalidQuote::source($kind->value, $hasId);
        }
    }

    public static function supplierListing(string $id): self
    {
        return new self(QuoteLineSourceKind::SupplierListing, $id);
    }

    public static function catalogItem(string $id): self
    {
        return new self(QuoteLineSourceKind::CatalogItem, $id);
    }

    public static function none(): self
    {
        return new self(QuoteLineSourceKind::None);
    }

    public static function schemaName(): string
    {
        return 'commerce/quote-line-source';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
