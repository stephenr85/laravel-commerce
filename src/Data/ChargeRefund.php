<?php

namespace Rushing\Commerce\Data;

use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * A neutral inbound fact that a charge on the rail was refunded, in whole or in part, wherever the refund was made (here
 * through a driver's refund, or by hand at the provider). Distinct from {@see Refund}, which is the engine's own reversal
 * of a Payment it knows by id: this names the charge as the provider does, and a host matches it to what it took.
 *
 * `refunded` is the charge's whole refunded amount so far, not this one refund's: a repeat or a late event can then
 * never be added twice. `fullyRefunded` says nothing is left on the charge.
 */
class ChargeRefund extends Data implements SchemaIdentity
{
    public function __construct(
        public string $chargeRef,
        public Money $amount,
        public Money $refunded,
        public bool $fullyRefunded,
        public ?string $paymentIntentRef = null,
        public ?string $rail = null,
    ) {}

    public static function schemaName(): string
    {
        return 'commerce/charge-refund';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
