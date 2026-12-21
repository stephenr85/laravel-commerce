<?php

namespace Rushing\Commerce\Stripe;

use Laravel\Cashier\Cashier;
use Rushing\Commerce\Data\InvoicePayment;
use Stripe\StripeClient;

/**
 * Reads how a Stripe invoice was paid (stripe-reconciling 01, for modelcity-clients 12). From API 2025-03-31 an
 * invoice's `invoice.paid` event names no payment intent and no charge, and on 2026-12-16 nothing in it tells a check
 * marked paid in Stripe's dashboard from a card: both live in the invoice's payments, which this reads.
 *
 * Two requests per payment taken on Stripe, at most: the invoice's paid payments, then each payment intent (or charge)
 * expanded to its balance transaction, for Stripe's fee. Stripe expands no deeper than four levels, so the invoice
 * payments cannot be expanded to the fee in one request. A payment recorded outside Stripe costs no second request.
 *
 * Made on Cashier's Stripe client unless given one, as {@see CashierInvoiceIssuer} makes its calls: a provider reference
 * names no billable to ask.
 */
class StripeInvoicePayments
{
    public function __construct(
        private ?StripeClient $stripe = null,
        private StripeWebhookTranslator $translator = new StripeWebhookTranslator,
    ) {}

    /**
     * The invoice's paid payments, oldest first: what each paid, whether it was outside Stripe, and for one on Stripe
     * its payment intent, its charge and Stripe's fee. Empty when Stripe holds no paid payment for the invoice.
     *
     * @return list<InvoicePayment>
     */
    public function paid(string $invoiceRef): array
    {
        $listed = $this->client()->request('get', '/v1/invoice_payments', [
            'invoice' => $invoiceRef,
            'status' => 'paid',
            'limit' => 100,
        ], [])->toArray();

        $payments = [];

        foreach (array_reverse(is_array($listed['data'] ?? null) ? $listed['data'] : []) as $object) {
            if (! is_array($object)) {
                continue;
            }

            $payment = $this->translator->invoicePayment($this->expanded($object));

            if ($payment !== null) {
                $payments[] = $payment;
            }
        }

        return $payments;
    }

    /**
     * An invoice payment taken on Stripe, its intent or charge replaced by the object expanded to the balance transaction.
     *
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private function expanded(array $object): array
    {
        $type = $object['payment']['type'] ?? null;
        $ref = $object['payment'][$type] ?? null;

        if (! is_string($ref) || $ref === '') {
            return $object;
        }

        $object['payment'][$type] = match ($type) {
            'payment_intent' => $this->client()->request('get', '/v1/payment_intents/'.rawurlencode($ref), [
                'expand' => ['latest_charge.balance_transaction'],
            ], [])->toArray(),
            'charge' => $this->client()->request('get', '/v1/charges/'.rawurlencode($ref), [
                'expand' => ['balance_transaction'],
            ], [])->toArray(),
            default => $ref,
        };

        return $object;
    }

    private function client(): StripeClient
    {
        return $this->stripe ??= Cashier::stripe();
    }
}
