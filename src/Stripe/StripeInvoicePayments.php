<?php

namespace Rushing\Commerce\Stripe;

use Laravel\Cashier\Cashier;
use Rushing\Commerce\Data\InvoicePayment;
use Stripe\StripeClient;
use UnexpectedValueException;

/**
 * Reads how a Stripe invoice was paid (stripe-reconciling 01, for modelcity-clients 12). From API 2025-03-31 an
 * invoice's `invoice.paid` event names no payment intent and no charge, and on 2026-12-16 nothing in it tells a check
 * marked paid in Stripe's dashboard from a card: both live in the invoice's payments, which this reads.
 *
 * Two requests per payment taken on Stripe, at most: the invoice's paid payments, then each payment intent (or charge)
 * expanded to its balance transaction, for Stripe's fee. Stripe expands no deeper than four levels, so the invoice
 * payments cannot be expanded to the fee in one request. A payment recorded outside Stripe costs no second request.
 *
 * Every request names the Stripe API version this is written for, {@see self::STRIPE_API_VERSION}, not the client's
 * default: the invoice payments and the `payment_record` type are read as that version answers.
 *
 * Made on Cashier's Stripe client unless given one, as {@see CashierInvoiceIssuer} makes its calls: a provider reference
 * names no billable to ask.
 */
class StripeInvoicePayments
{
    /** The Stripe API version the reader is written for and its fixtures were recorded at. */
    public const STRIPE_API_VERSION = '2026-12-16.endive';

    public function __construct(
        private ?StripeClient $stripe = null,
        private StripeWebhookTranslator $translator = new StripeWebhookTranslator,
    ) {}

    /**
     * The invoice's paid payments, oldest first: what each paid, whether it was outside Stripe, and for one on Stripe
     * its payment intent, its charge and Stripe's fee. Empty when Stripe holds no paid payment for the invoice. Every
     * page of the list is read: a partial list could call an invoice paid partly by card wholly outside.
     *
     * A payment's `fee` and `chargeRef` are null when Stripe has not made them yet (a balance transaction can appear
     * after the payment): read again later to fill them.
     *
     * @return list<InvoicePayment>
     */
    public function paid(string $invoiceRef): array
    {
        $payments = [];

        // Stripe lists newest first, across pages.
        foreach (array_reverse($this->listed($invoiceRef)) as $object) {
            $payment = $this->translator->invoicePayment($this->expanded($object));

            if ($payment !== null) {
                $payments[] = $payment;
            }
        }

        return $payments;
    }

    /**
     * Every paid invoice payment Stripe holds for the invoice, every page, as Stripe orders them (newest first).
     *
     * @return list<array<string, mixed>>
     */
    private function listed(string $invoiceRef): array
    {
        $objects = [];
        $after = null;

        do {
            $page = $this->client()->request('get', '/v1/invoice_payments', array_filter([
                'invoice' => $invoiceRef,
                'status' => 'paid',
                'limit' => 100,
                'starting_after' => $after,
            ], fn (mixed $value): bool => $value !== null), $this->options())->toArray();

            $data = array_values(array_filter(is_array($page['data'] ?? null) ? $page['data'] : [], 'is_array'));
            array_push($objects, ...$data);

            $more = ($page['has_more'] ?? false) === true;
            $after = $data === [] ? null : ($data[array_key_last($data)]['id'] ?? null);

            if ($more && ! is_string($after)) {
                throw new UnexpectedValueException("Stripe says invoice {$invoiceRef} has more payments, but its page names none to read on from.");
            }
        } while ($more);

        return $objects;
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
            ], $this->options())->toArray(),
            'charge' => $this->client()->request('get', '/v1/charges/'.rawurlencode($ref), [
                'expand' => ['balance_transaction'],
            ], $this->options())->toArray(),
            default => $ref,
        };

        return $object;
    }

    /** @return array{stripe_version: string} */
    private function options(): array
    {
        return ['stripe_version' => self::STRIPE_API_VERSION];
    }

    private function client(): StripeClient
    {
        return $this->stripe ??= Cashier::stripe();
    }
}
