<?php

namespace Rushing\Commerce\Sourcing\Data;

use Rushing\Commerce\Sourcing\Models\Supplier as SupplierModel;
use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A Supplier as neutral data: a party a Merchant buys from. Never a Customer (CONTEXT.md, Sourcing).
 */
class Supplier extends Data implements SchemaIdentity
{
    public function __construct(
        public string $id,
        public string $merchantId,
        public string $name,
        public ?string $url = null,
    ) {}

    public static function fromModel(SupplierModel $supplier): self
    {
        return new self(
            id: $supplier->id,
            merchantId: $supplier->merchant_id,
            name: $supplier->name,
            url: $supplier->url,
        );
    }

    public static function schemaName(): string
    {
        return 'commerce/supplier';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
