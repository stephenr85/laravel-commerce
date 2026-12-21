<?php

namespace Rushing\Commerce\Data;

use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * One payment made against a provider invoice (stripe-reconciling 01, for modelcity-clients 12): what paid it, and what
 * the rail kept for taking it. Read from the provider's own record of the invoice's payments, since an invoice's paid
 * event no longer names its payment.
 *
 * `paidOutside`: the payment was recorded as made outside the rail (a check, cash), so no money moved through it, and it
 * has no charge and no fee. Otherwise `paymentIntentRef` and `chargeRef` name the payment on the rail (a refund or a
 * dispute names the charge), and `fee` is what the rail took, when it was read. Every reference is opaque to the engine.
 */
class InvoicePayment extends Data implements SchemaIdentity
{
    public function __construct(
        // The provider invoice paid.
        public string $invoiceRef,
        // The provider's record of this one payment against that invoice.
        public string $providerRef,
        public Money $amount,
        public bool $paidOutside = false,
        public ?string $paymentIntentRef = null,
        public ?string $chargeRef = null,
        // The provider's record of a payment made outside the rail; set only when `paidOutside`.
        public ?string $paymentRecordRef = null,
        // What the rail took for the payment, in the currency it settled in. Null when not read or outside the rail.
        public ?Money $fee = null,
        public ?string $rail = null,
    ) {}

    /** The payment itself, as a host keeps it: the payment intent, else the charge, else the record of an outside one. */
    public function paymentRef(): string
    {
        return $this->paymentIntentRef ?? $this->chargeRef ?? $this->paymentRecordRef ?? $this->providerRef;
    }

    public static function schemaName(): string
    {
        return 'commerce/invoice-payment';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
