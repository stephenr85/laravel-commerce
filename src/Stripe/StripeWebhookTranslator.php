<?php

namespace Rushing\Commerce\Stripe;

use Illuminate\Support\Str;
use Rushing\Commerce\Data\BillingAddress;
use Rushing\Commerce\Data\ChargeRefund;
use Rushing\Commerce\Data\CustomerDetails;
use Rushing\Commerce\Data\Dispute;
use Rushing\Commerce\Data\InvoicePayment;
use Rushing\Commerce\Data\InvoicePaymentFailure;
use Rushing\Commerce\Data\InvoiceRef;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Data\Payment;
use Rushing\Commerce\Data\Purchase;
use Rushing\Commerce\Data\Receipt;
use Rushing\Commerce\Data\SubscriptionState;
use Rushing\Commerce\Enums\InvoiceStatus;
use Rushing\Commerce\Enums\PaymentStatus;
use Rushing\Commerce\Enums\PurchaseKind;
use Rushing\Commerce\Exceptions\InvalidWebhookSignature;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

/**
 * Translates raw Stripe webhook payloads into the engine's neutral inbound DTOs — the one
 * place that touches Stripe's event shape. Every method takes a decoded payload **array**,
 * not an event object, so both hosts feed it the same way: splicewire-app from Cashier's
 * `WebhookReceived`, a satellite from its own per-party `StripeWebhookReceived`. Each returns
 * null when the payload isn't the event it handles, so a host can pass every event through.
 */
class StripeWebhookTranslator
{
    /** Stripe subscription statuses that still grant access (past_due is a grace window). */
    private const ACTIVE_STATUSES = ['active', 'trialing', 'past_due'];

    /**
     * `customer.subscription.*` → neutral {@see SubscriptionState}, or null if not a
     * subscription lifecycle event / missing customer or price.
     *
     * @param  array<string, mixed>  $payload
     */
    public function subscription(array $payload): ?SubscriptionState
    {
        $type = $payload['type'] ?? null;

        if (! in_array($type, [
            'customer.subscription.created',
            'customer.subscription.updated',
            'customer.subscription.deleted',
        ], true)) {
            return null;
        }

        $object = $payload['data']['object'] ?? [];
        $customerRef = $object['customer'] ?? null;
        $priceRef = $object['items']['data'][0]['price']['id'] ?? null;

        if ($customerRef === null || $priceRef === null) {
            return null;
        }

        $status = (string) ($object['status'] ?? '');
        $active = $type !== 'customer.subscription.deleted'
            && in_array($status, self::ACTIVE_STATUSES, true);

        return new SubscriptionState(
            customerRef: $customerRef,
            priceRef: $priceRef,
            status: $status,
            active: $active,
            currentPeriodEnd: isset($object['current_period_end']) ? (int) $object['current_period_end'] : null,
        );
    }

    /**
     * `invoice.paid` → neutral {@see InvoiceRef}, or null otherwise. `billReference` is the invoice's `bill_id` metadata,
     * as on a closed invoice ({@see invoiceClosed()}): a host can recover an issue whose own write failed after Stripe
     * sent the invoice.
     *
     * `$payments`, when given, is the invoice's paid payments as {@see StripeInvoicePayments::paid()} read them (every
     * one), and decides `paidOutside` as {@see paidWhollyOutside()} says: on API 2025-03-31 and later the event itself
     * carries nothing that tells a check marked in Stripe's dashboard from a card (stripe-reconciling 01, found in the
     * sandbox on 2026-12-16).
     *
     * @param  array<string, mixed>  $payload
     * @param  list<InvoicePayment>  $payments
     */
    public function invoicePaid(array $payload, array $payments = []): ?InvoiceRef
    {
        if (($payload['type'] ?? null) !== 'invoice.paid') {
            return null;
        }

        $object = $payload['data']['object'] ?? [];
        $providerRef = $object['id'] ?? null;

        return $providerRef === null ? null : new InvoiceRef(
            providerRef: $providerRef,
            paid: true,
            billReference: $this->billReference($object),
            paidOutside: $payments === [] ? $this->paidOutsideStripe($object) : $this->paidWhollyOutside($object, $payments),
        );
    }

    /**
     * Whether a paid invoice was paid wholly outside Stripe (the merchant marked it paid: a check, cash), so that no
     * money moved through Stripe for it. Read from whichever representation the event's API version carries:
     *
     * - before 2025-03-31 (Basil): the invoice's `paid_out_of_band` flag;
     * - from Basil on, where that flag is gone from the invoice: `amount_paid_off_stripe`, the part of the invoice paid
     *   outside Stripe. It counts when it covers the invoice (`amount_due`, else `total`; when the payload carries
     *   neither, a positive amount counts);
     * - on 2026-12-16 neither field is in the event (read in the sandbox): an outside payment is a `payment_record` among
     *   the invoice's `payments`, read as {@see paidWhollyOutside()} reads them. Only a whole list counts: one with
     *   `has_more` decides nothing, and the invoice reads as the fields above say.
     *
     * An invoice paid PARTLY outside Stripe (a check for half, a card for the rest) reports `paidOutside: false`: a
     * Payment on the rail exists for it, and the host finds the rest in the invoice itself. So does a zero invoice.
     * `payments` is not in a webhook payload unless the host expanded it; when it is there, a paid payment of type
     * `charge` or `payment_intent` says money moved through Stripe, whatever the amounts say. A payload with none of
     * these fields reports `false`, as every `invoice.paid` did before.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function paidOutsideStripe(array $invoice): bool
    {
        if (($invoice['paid_out_of_band'] ?? null) === true) {
            return true;
        }

        $listed = $invoice['payments'] ?? null;
        $paid = array_values(array_filter(
            is_array($listed['data'] ?? null) ? $listed['data'] : [],
            fn (mixed $payment): bool => is_array($payment) && ($payment['status'] ?? null) === 'paid',
        ));

        if (! isset($invoice['amount_paid_off_stripe']) && $paid !== [] && ($listed['has_more'] ?? false) !== true) {
            $payments = array_map($this->invoicePayment(...), $paid);

            return ! in_array(null, $payments, true) && $this->paidWhollyOutside($invoice, $payments);
        }

        $outside = $invoice['amount_paid_off_stripe'] ?? null;

        if (! is_numeric($outside) || (int) $outside <= 0) {
            return false;
        }

        $payments = $invoice['payments']['data'] ?? [];

        foreach (is_array($payments) ? $payments : [] as $payment) {
            if (is_array($payment)
                && ($payment['status'] ?? null) === 'paid'
                && in_array($payment['payment']['type'] ?? null, ['charge', 'payment_intent'], true)
                && (int) ($payment['amount_paid'] ?? 0) > 0) {
                return false;
            }
        }

        $due = $invoice['amount_due'] ?? $invoice['total'] ?? null;

        return ! is_numeric($due) || (int) $outside >= (int) $due;
    }

    /**
     * Whether an invoice's paid payments (all of them) say it was paid wholly outside Stripe: every one names this
     * invoice in its currency, every one is recorded outside Stripe for a positive amount, and together they cover what
     * the invoice says was paid (`amount_paid`, else `amount_due`, else `total`; with none of these, any positive amount).
     * One payment on Stripe, one for another invoice or in another currency, a zero record or too little says no.
     *
     * @param  array<string, mixed>  $invoice
     * @param  list<InvoicePayment>  $payments
     */
    private function paidWhollyOutside(array $invoice, array $payments): bool
    {
        $invoiceRef = $invoice['id'] ?? null;
        $currency = strtoupper((string) ($invoice['currency'] ?? ''));
        $outside = 0;

        foreach ($payments as $payment) {
            if (! $payment->paidOutside
                || $payment->invoiceRef !== $invoiceRef
                || $payment->amount->currency !== $currency
                || $payment->amount->minorUnits <= 0) {
                return false;
            }

            $outside += $payment->amount->minorUnits;
        }

        $cover = $invoice['amount_paid'] ?? $invoice['amount_due'] ?? $invoice['total'] ?? null;

        return $payments !== [] && (! is_numeric($cover) || $outside >= (int) $cover);
    }

    /**
     * `invoice.voided` → an {@see InvoiceRef} with status Void, for a host's InvoiceClosureReconciler; null otherwise.
     *
     * @param  array<string, mixed>  $payload
     */
    public function invoiceVoided(array $payload): ?InvoiceRef
    {
        return $this->invoiceClosed($payload, 'invoice.voided', InvoiceStatus::Void);
    }

    /**
     * `invoice.marked_uncollectible` → an {@see InvoiceRef} with status Uncollectible, for a host's
     * InvoiceClosureReconciler; null otherwise.
     *
     * @param  array<string, mixed>  $payload
     */
    public function invoiceUncollectible(array $payload): ?InvoiceRef
    {
        return $this->invoiceClosed($payload, 'invoice.marked_uncollectible', InvoiceStatus::Uncollectible);
    }

    /**
     * An invoice closed without payment. `billReference` is the `bill_id` CashierInvoiceIssuer wrote into the invoice's
     * metadata (the Invoice's billReference, or its id when it had none); null on an invoice this engine did not issue.
     *
     * @param  array<string, mixed>  $payload
     */
    private function invoiceClosed(array $payload, string $type, InvoiceStatus $status): ?InvoiceRef
    {
        if (($payload['type'] ?? null) !== $type) {
            return null;
        }

        $object = $payload['data']['object'] ?? [];

        return ! is_string($object['id'] ?? null) ? null : new InvoiceRef(
            providerRef: $object['id'],
            paid: false,
            billReference: $this->billReference($object),
            status: $status,
        );
    }

    /**
     * The `bill_id` CashierInvoiceIssuer wrote into an invoice's metadata (the Invoice's billReference, or its id when it
     * had none); null on an invoice this engine did not issue.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function billReference(array $invoice): ?string
    {
        $billReference = $invoice['metadata']['bill_id'] ?? null;

        return is_string($billReference) && $billReference !== '' ? $billReference : null;
    }

    /**
     * `invoice.payment_failed` → an {@see InvoicePaymentFailure}: an attempt to collect the invoice failed, and it is
     * still owed. Null for any other event or an invoice without an id.
     *
     * @param  array<string, mixed>  $payload
     */
    public function invoicePaymentFailed(array $payload): ?InvoicePaymentFailure
    {
        if (($payload['type'] ?? null) !== 'invoice.payment_failed') {
            return null;
        }

        $object = $payload['data']['object'] ?? [];

        if (! is_string($object['id'] ?? null)) {
            return null;
        }

        $customer = $object['customer'] ?? null;

        return new InvoicePaymentFailure(
            invoiceRef: $object['id'],
            amountDue: Money::of((int) ($object['amount_remaining'] ?? $object['amount_due'] ?? 0), (string) ($object['currency'] ?? 'usd')),
            attemptCount: (int) ($object['attempt_count'] ?? 0),
            billReference: $this->billReference($object),
            nextAttemptAt: is_numeric($object['next_payment_attempt'] ?? null) ? (int) $object['next_payment_attempt'] : null,
            customerRef: is_string($customer) ? $customer : (is_string($customer['id'] ?? null) ? $customer['id'] : null),
            rail: 'stripe',
        );
    }

    /**
     * `invoice_payment.paid` → the {@see InvoicePayment} it reports; null otherwise. Its payment is named, not expanded,
     * so it carries no charge or fee: {@see StripeInvoicePayments::paid()} reads those.
     *
     * @param  array<string, mixed>  $payload
     */
    public function invoicePaymentPaid(array $payload): ?InvoicePayment
    {
        if (($payload['type'] ?? null) !== 'invoice_payment.paid') {
            return null;
        }

        $object = $payload['data']['object'] ?? null;

        return is_array($object) ? $this->invoicePayment($object) : null;
    }

    /**
     * One paid `invoice_payment` object → an {@see InvoicePayment}; null when it is not paid or names no invoice. Its
     * `payment` is of one of three types:
     *
     * - `payment_intent`: paid on Stripe. When the intent is expanded to `latest_charge.balance_transaction`, the charge
     *   and Stripe's fee are read from it; named only, the intent alone is;
     * - `charge`: paid on Stripe by a charge with no intent (an older integration), its fee read when expanded;
     * - `payment_record`: recorded as paid outside Stripe (marked paid out of band, a check). No charge, no fee.
     *
     * @param  array<string, mixed>  $object
     */
    public function invoicePayment(array $object): ?InvoicePayment
    {
        $invoice = $object['invoice'] ?? null;
        $invoice = is_array($invoice) ? ($invoice['id'] ?? null) : $invoice;

        if (($object['status'] ?? null) !== 'paid' || ! is_string($object['id'] ?? null) || ! is_string($invoice)) {
            return null;
        }

        $payment = is_array($object['payment'] ?? null) ? $object['payment'] : [];
        $type = $payment['type'] ?? null;
        $amount = Money::of((int) ($object['amount_paid'] ?? 0), (string) ($object['currency'] ?? 'usd'));

        if ($type === 'payment_record') {
            return new InvoicePayment(
                invoiceRef: $invoice,
                providerRef: $object['id'],
                amount: $amount,
                paidOutside: true,
                paymentRecordRef: self::ref($payment['payment_record'] ?? null),
                rail: 'stripe',
            );
        }

        $intent = $type === 'payment_intent' ? ($payment['payment_intent'] ?? null) : null;
        $charge = $type === 'charge' ? ($payment['charge'] ?? null) : (is_array($intent) ? ($intent['latest_charge'] ?? null) : null);
        $transaction = is_array($charge) ? ($charge['balance_transaction'] ?? null) : null;

        return new InvoicePayment(
            invoiceRef: $invoice,
            providerRef: $object['id'],
            amount: $amount,
            paymentIntentRef: self::ref($intent) ?? (is_array($charge) ? self::ref($charge['payment_intent'] ?? null) : null),
            chargeRef: self::ref($charge),
            fee: is_array($transaction) && is_numeric($transaction['fee'] ?? null)
                ? Money::of((int) $transaction['fee'], (string) ($transaction['currency'] ?? $object['currency'] ?? 'usd'))
                : null,
            rail: 'stripe',
        );
    }

    /**
     * `charge.refunded` → a {@see ChargeRefund}: the charge, what it was for, and what of it is refunded so far. Null for
     * any other event or a charge without an id or amount.
     *
     * @param  array<string, mixed>  $payload
     */
    public function chargeRefunded(array $payload): ?ChargeRefund
    {
        if (($payload['type'] ?? null) !== 'charge.refunded') {
            return null;
        }

        $object = $payload['data']['object'] ?? [];

        if (! is_string($object['id'] ?? null) || ! is_numeric($object['amount'] ?? null)) {
            return null;
        }

        $currency = (string) ($object['currency'] ?? 'usd');

        return new ChargeRefund(
            chargeRef: $object['id'],
            amount: Money::of((int) $object['amount'], $currency),
            refunded: Money::of((int) ($object['amount_refunded'] ?? 0), $currency),
            fullyRefunded: ($object['refunded'] ?? false) === true,
            paymentIntentRef: self::ref($object['payment_intent'] ?? null),
            rail: 'stripe',
        );
    }

    /**
     * `customer.updated` → the customer's {@see CustomerDetails} as Stripe now holds them, with the fields that changed
     * (the event's `previous_attributes`). Null for any other event or a customer without an id.
     *
     * @param  array<string, mixed>  $payload
     */
    public function customerUpdated(array $payload): ?CustomerDetails
    {
        if (($payload['type'] ?? null) !== 'customer.updated') {
            return null;
        }

        $object = $payload['data']['object'] ?? [];

        if (! is_string($object['id'] ?? null)) {
            return null;
        }

        $address = is_array($object['address'] ?? null) ? $object['address'] : null;
        $string = fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        return new CustomerDetails(
            providerRef: $object['id'],
            name: $string($object['name'] ?? null),
            email: $string($object['email'] ?? null),
            phone: $string($object['phone'] ?? null),
            address: $address === null ? null : new BillingAddress(
                line1: $string($address['line1'] ?? null),
                line2: $string($address['line2'] ?? null),
                city: $string($address['city'] ?? null),
                state: $string($address['state'] ?? null),
                postalCode: $string($address['postal_code'] ?? null),
                country: $string($address['country'] ?? null),
            ),
            metadata: array_map(strval(...), array_filter(
                is_array($object['metadata'] ?? null) ? $object['metadata'] : [],
                fn (mixed $value): bool => is_scalar($value),
            )),
            changed: array_values(array_map(strval(...), array_keys(
                is_array($payload['data']['previous_attributes'] ?? null) ? $payload['data']['previous_attributes'] : [],
            ))),
            rail: 'stripe',
        );
    }

    /** A Stripe reference, named or expanded: the id either way, null when neither. */
    private static function ref(mixed $value): ?string
    {
        $id = is_array($value) ? ($value['id'] ?? null) : $value;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * A settled `checkout.session.completed` credit top-up → a completed {@see Purchase}
     * (kind {@see PurchaseKind::CreditTopup}) the host can dispatch as a `PurchaseCompleted`
     * so the engine's wallet funding runs. Null unless it is a paid credit-topup session.
     * The billing party rides in `party_ref` metadata; the paid amount is the session total,
     * and the session id is the Payment's `providerRef` (the wallet's idempotency key).
     *
     * @param  array<string, mixed>  $payload
     */
    public function creditTopup(array $payload): ?Purchase
    {
        if (($payload['type'] ?? null) !== 'checkout.session.completed') {
            return null;
        }

        $session = $payload['data']['object'] ?? [];
        $metadata = $session['metadata'] ?? [];

        if (($metadata['kind'] ?? null) !== 'credit_topup'
            || ($session['payment_status'] ?? null) !== 'paid') {
            return null;
        }

        $party = $metadata['party_ref'] ?? null;
        $sessionId = $session['id'] ?? null;

        if ($party === null || $sessionId === null || ! isset($session['amount_total'])) {
            return null;
        }

        $amount = Money::of((int) $session['amount_total'], strtoupper((string) ($session['currency'] ?? 'usd')));
        $orderId = (string) Str::uuid();

        $payment = new Payment(
            id: (string) Str::uuid(),
            orderId: $orderId,
            amount: $amount,
            status: PaymentStatus::Succeeded,
            driver: 'stripe',
            providerRef: $sessionId,
        );

        return new Purchase(
            id: (string) Str::uuid(),
            orderId: $orderId,
            kind: PurchaseKind::CreditTopup,
            payment: $payment,
            receipt: new Receipt(
                id: (string) Str::uuid(),
                paymentId: $payment->id,
                orderId: $orderId,
                amount: $amount,
            ),
            beneficiaryId: $party,
        );
    }

    /**
     * A plan's card setup that SUCCEEDED (`setup_intent.succeeded`, from the mode=setup Checkout the subscription's hosted
     * leg opens, BUY-04) → a completed {@see Purchase} of kind {@see PurchaseKind::Subscription} that charged nothing. The
     * SetupIntent carries the session's metadata: `party_ref` is the beneficiary and `order_reference` the subscription;
     * the grant carries the subscription, the saved card and the SetupIntent's `usage`, so the host can make the card the
     * default and settle the subscription's funding by the rail's policy. The SetupIntent id is the Payment's `providerRef`. Null for anything else.
     *
     * @param  array<string, mixed>  $payload
     */
    public function subscriptionSetup(array $payload): ?Purchase
    {
        if (($payload['type'] ?? null) !== 'setup_intent.succeeded') {
            return null;
        }

        $intent = $payload['data']['object'] ?? [];
        $metadata = $intent['metadata'] ?? [];
        $party = $metadata['party_ref'] ?? null;
        $subscription = $metadata['order_reference'] ?? null;
        $card = $intent['payment_method'] ?? null;

        if (($metadata['kind'] ?? null) !== PurchaseKind::Subscription->value
            || ($intent['status'] ?? null) !== 'succeeded'
            || ! is_string($intent['id'] ?? null)
            || ! is_string($party) || $party === ''
            || ! is_string($subscription) || $subscription === ''
            || ! is_string($card) || $card === '') {
            return null;
        }

        $amount = Money::zero(strtoupper((string) config('commerce.currency', 'USD')));
        $orderId = (string) Str::uuid();
        $payment = new Payment(
            id: (string) Str::uuid(),
            orderId: $orderId,
            amount: $amount,
            status: PaymentStatus::Succeeded,
            driver: 'stripe',
            providerRef: $intent['id'],
        );

        return new Purchase(
            id: (string) Str::uuid(),
            orderId: $orderId,
            kind: PurchaseKind::Subscription,
            payment: $payment,
            receipt: new Receipt(
                id: (string) Str::uuid(),
                paymentId: $payment->id,
                orderId: $orderId,
                amount: $amount,
            ),
            beneficiaryId: $party,
            // `usage` (off_session | on_session) says whether the card may be charged with the customer away: the stripe
            // rail's funding policy reads it (owner-review-20261102 FUNDING).
            grant: ['subscription_id' => $subscription, 'payment_method' => $card, 'usage' => is_string($intent['usage'] ?? null) ? $intent['usage'] : null],
        );
    }

    /**
     * The outcome of a PaymentIntent this engine created (owner-review-20261102 STRIPE-BILLING):
     * `payment_intent.succeeded` → a Purchase whose Payment succeeded, `payment_intent.payment_failed` → one that failed
     * (RequiresAction when Stripe's `last_payment_error.code` is `authentication_required`, a step-up no one was present
     * to answer). The intent's metadata, written by StripeDriver::intentParams(), names the purchase `kind`, the Order's
     * `order_reference` (a host's own key for the charge, e.g. a plan Bill's attempt) and the party (`customer_id`); the
     * grant carries the reference and the event id. The decline code rides as the Payment's errorCode. Null for any other
     * event, or an intent without that metadata: not ours to settle.
     *
     * @param  array<string, mixed>  $payload
     */
    public function paymentIntent(array $payload): ?Purchase
    {
        $type = $payload['type'] ?? null;
        if (! in_array($type, ['payment_intent.succeeded', 'payment_intent.payment_failed'], true)) {
            return null;
        }

        $intent = $payload['data']['object'] ?? [];
        $metadata = $intent['metadata'] ?? [];
        $kind = PurchaseKind::tryFrom((string) ($metadata['kind'] ?? ''));
        $reference = $metadata['order_reference'] ?? null;
        if ($kind === null || ! is_string($reference) || $reference === '' || ! is_string($intent['id'] ?? null)) {
            return null;
        }

        $error = (array) ($intent['last_payment_error'] ?? []);
        $status = match (true) {
            $type === 'payment_intent.succeeded' => PaymentStatus::Succeeded,
            ($error['code'] ?? null) === 'authentication_required' => PaymentStatus::RequiresAction,
            default => PaymentStatus::Failed,
        };
        $amount = Money::of((int) ($intent['amount'] ?? 0), strtoupper((string) ($intent['currency'] ?? 'usd')));
        $orderId = is_string($metadata['order_id'] ?? null) ? $metadata['order_id'] : (string) Str::uuid();
        $payment = new Payment(
            id: (string) Str::uuid(),
            orderId: $orderId,
            amount: $amount,
            status: $status,
            driver: 'stripe',
            providerRef: $intent['id'],
            errorCode: $status === PaymentStatus::Succeeded ? null : (string) ($error['decline_code'] ?? $error['code'] ?? 'card_error'),
        );

        return new Purchase(
            id: (string) Str::uuid(),
            orderId: $orderId,
            kind: $kind,
            payment: $payment,
            receipt: new Receipt(id: (string) Str::uuid(), paymentId: $payment->id, orderId: $orderId, amount: $amount),
            beneficiaryId: is_string($metadata['customer_id'] ?? null) ? $metadata['customer_id'] : null,
            grant: ['order_reference' => $reference, 'event_id' => is_string($payload['id'] ?? null) ? $payload['id'] : null],
        );
    }

    /**
     * `charge.dispute.created` → a neutral {@see Dispute}, or null otherwise. Pure translation —
     * no Stripe API call happens here (unlike a driver's own reversal action, which does). Null
     * when the payload isn't a dispute-creation event or is missing the charge reference/amount a
     * caller needs to act on it.
     *
     * @param  array<string, mixed>  $payload
     */
    /**
     * Verify a Stripe webhook's signature and read the event (purchase-walkthrough BUY-02 part B4b): the one place an
     * ingress touches the SDK's Webhook::constructEvent, so a host's verify profile names no `Stripe\` class. Throws the
     * neutral {@see InvalidWebhookSignature} on a bad or stale signature.
     *
     * @return array{id: string, type: string, payload: array<string, mixed>}
     */
    public function verify(string $payload, string $signature, string $secret): array
    {
        // An empty secret signs with an empty key, which anyone can forge: never "verify" against it (build.qa).
        if ($secret === '') {
            throw new InvalidWebhookSignature('No webhook signing secret is configured.');
        }

        try {
            $event = Webhook::constructEvent($payload, $signature, $secret);
        } catch (SignatureVerificationException $e) {
            throw new InvalidWebhookSignature('Invalid signature.', 0, $e);
        }

        return ['id' => (string) $event->id, 'type' => (string) $event->type, 'payload' => $event->toArray()];
    }

    public function dispute(array $payload): ?Dispute
    {
        if (($payload['type'] ?? null) !== 'charge.dispute.created') {
            return null;
        }

        $object = $payload['data']['object'] ?? [];
        $chargeRef = $object['charge'] ?? null;

        if ($chargeRef === null || ! isset($object['amount'])) {
            return null;
        }

        return new Dispute(
            chargeRef: (string) $chargeRef,
            amount: Money::of((int) $object['amount'], strtoupper((string) ($object['currency'] ?? 'usd'))),
            paymentIntentRef: $object['payment_intent'] ?? null,
            reason: $object['reason'] ?? null,
            rail: 'stripe',
        );
    }
}
