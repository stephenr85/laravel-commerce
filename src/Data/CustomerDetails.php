<?php

namespace Rushing\Commerce\Data;

use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A neutral inbound fact: a customer's details as the rail now holds them, after a change there (a host's own push, or an
 * edit made at the provider). `providerRef` is the provider's customer; `metadata` is what the host wrote onto it (its
 * own key for the party, say); `changed` names the provider's fields that changed, as the provider names them, so a host
 * can ignore an echo of its own push.
 */
class CustomerDetails extends Data implements SchemaIdentity
{
    /**
     * @param  array<string, string>  $metadata
     * @param  list<string>  $changed
     */
    public function __construct(
        public string $providerRef,
        public ?string $name = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?BillingAddress $address = null,
        public array $metadata = [],
        public array $changed = [],
        public ?string $rail = null,
    ) {}

    public static function schemaName(): string
    {
        return 'commerce/customer-details';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
