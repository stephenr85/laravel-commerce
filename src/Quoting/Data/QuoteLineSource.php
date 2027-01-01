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
    public readonly QuoteLineSourceKind $kind;

    public readonly ?string $id;

    /** An empty id is no id, so a source of kind none is always `{kind: none, id: null}`. */
    public function __construct(
        QuoteLineSourceKind $kind = QuoteLineSourceKind::None,
        ?string $id = null,
    ) {
        $id = $id === '' ? null : $id;

        if ($kind === QuoteLineSourceKind::None ? $id !== null : $id === null) {
            throw InvalidQuote::source($kind->value, $id !== null);
        }

        $this->kind = $kind;
        $this->id = $id;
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
