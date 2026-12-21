<?php

namespace Rushing\Commerce\Stripe;

use Closure;
use Laravel\Cashier\Cashier;
use LogicException;
use Rushing\Commerce\Contracts\InvoiceCloser;
use Rushing\Commerce\Contracts\InvoiceIssuer;
use Rushing\Commerce\Data\BillingLineItem;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\InvoiceRef;
use Rushing\Commerce\Enums\InvoiceStatus;
use Rushing\Commerce\Exceptions\InvoiceNotOpen;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice as StripeInvoice;

/**
 * A payable Stripe invoice, inside the Stripe adapter (purchase-walkthrough BUY-02 part D, rule BUY-1). The customer, its
 * details pushed up, one invoice item per line, and an invoice sent for payment in 30 days (`send_invoice`). Paid later,
 * through the provider's invoice.paid webhook and the host's InvoiceReconciler; nothing is charged here.
 *
 * IDEMPOTENT per Bill (review-r1): the caller issues inside a transaction, so a failure after Stripe answered rolls the
 * Bill back to un-invoiced and a retry issues again. Every create therefore carries an Idempotency-Key derived from the
 * Bill (`broker-bill-{bill}-customer`, `-invoice`, `-item-{n}`, `-send`), so within Stripe's 24-hour key window a retry gets the SAME
 * items and invoice back instead of a second invoice; the invoice also carries `metadata.bill_id`. Cashier's `tab()` and
 * `invoice()` take no request options, so the adapter makes the calls on Cashier's Stripe client itself (the parity
 * recording pins them). Unlike Cashier's tab() then invoice(), the invoice is created first and the lines attached to it,
 * so only this Bill's lines are ever on it.
 *
 * modelcity-clients 18, each additive: the Invoice's own due date in place of the 30 days, its plain lines after the
 * metered ones, its note as Stripe's memo, and the {@see InvoiceCloser} half (paid outside Stripe, void). An Invoice
 * carrying none of them makes exactly the requests it made before (CashierInvoiceIssuerTest pins them).
 */
class CashierInvoiceIssuer implements InvoiceCloser, InvoiceIssuer
{
    private const DAYS_UNTIL_DUE = 30;

    public function __construct(private BillableResolver $billables) {}

    public function issue(Invoice $invoice): InvoiceRef
    {
        $account = $this->billables->forCustomer($invoice->customer);
        $key = 'broker-bill-'.($invoice->billReference ?? $invoice->id);

        // Keyed too: the account's stripe_id is saved inside the caller's own database transaction, so a rollback
        // erases it and the retry creates the customer again. The key returns the SAME customer, so the replayed item
        // keys carry the same params (review-r1, build.qa). An existing customer is only read, as before.
        $account->createOrGetStripeCustomer([], ['idempotency_key' => "{$key}-customer"]);
        // Push the current owner email/name onto the (possibly pre-existing) Stripe customer.
        $account->syncStripeCustomerDetails();

        if (Cashier::$calculatesTaxes) {
            // As Cashier's tab() refuses: automatic tax needs price_data, which a broker line does not carry.
            throw new LogicException('When using automatic tax calculation, you must include "price_data" in the provided options array.');
        }

        $stripe = $account::stripe();

        // The invoice FIRST, taking no pending items (`exclude`), then each line attached to it by id (build.qa, lead).
        // `include` swept EVERY pending item on the customer into this invoice, and the lock is per Bill, not per
        // customer: another Bill of the same broker, or an item orphaned by an earlier failed run, could land on this
        // invoice. send_invoice: a payable invoice the customer is sent, never charged here.
        $stripeInvoice = $stripe->invoices->create([
            'automatic_tax' => array_filter(['enabled' => Cashier::$calculatesTaxes]),
            'customer' => $account->stripe_id,
            'currency' => $account->asStripeCustomer()->currency ?? config('cashier.currency'),
            'pending_invoice_items_behavior' => 'exclude',
            'collection_method' => 'send_invoice',
            // The Invoice's own due date when it carries one (Stripe takes one of the two, never both); else the
            // fixed terms every invoice had before (modelcity-clients 18).
            ...($invoice->dueDate === null ? ['days_until_due' => self::DAYS_UNTIL_DUE] : ['due_date' => $invoice->dueDate->getTimestamp()]),
            // Never let Stripe finalize (and email) this draft before its lines are attached; the send below finalizes
            // it. A run that dies part-way leaves an un-sent draft the retry completes (review-r1).
            'auto_advance' => false,
            'metadata' => ['bill_id' => (string) ($invoice->billReference ?? $invoice->id)],
            // The note to the customer is Stripe's memo, printed on the invoice. Left out when there is none.
            ...($invoice->note === null ? [] : ['description' => $invoice->note]),
        ], ['idempotency_key' => "{$key}-invoice"]);

        foreach (array_values($invoice->lineItems) as $n => $item) {
            /** @var BillingLineItem $item */
            // The label is the caller's (BrokerInvoicer keeps its old `description ?? component_type ?? 'Usage'`).
            $stripe->invoiceItems->create([
                'customer' => $account->stripe_id,
                'currency' => $account->preferredCurrency(),
                'description' => $item->description,
                'amount' => (int) round($item->amountUsd * 100),
                'invoice' => $stripeInvoice->id,
            ], ['idempotency_key' => "{$key}-item-{$n}"]);
        }

        // The plain lines after the metered ones, under keys of their own (`-line-{n}`), so an Invoice with none makes
        // the requests it always made. Each goes up as its `amount`, the whole minor units InvoiceLine already rounded
        // to: Stripe's `quantity` is a whole number, so a quantity x unit price sent as such could not carry 1.5 hours,
        // and letting Stripe multiply could round differently from us. The quantity and unit price ride in the
        // description instead, and Stripe's total is the sum of the same integers ours is.
        foreach (array_values($invoice->lines) as $n => $line) {
            /** @var InvoiceLine $line */
            $stripe->invoiceItems->create([
                'customer' => $account->stripe_id,
                'currency' => strtolower($line->amount->currency),
                'description' => $this->describe($line),
                'amount' => $line->amount->minorUnits,
                'invoice' => $stripeInvoice->id,
                // Recorded on the item for Stripe Tax. It computes nothing here: automatic tax stays off, as above.
                ...($line->taxCode === null ? [] : ['tax_code' => $line->taxCode]),
            ], ['idempotency_key' => "{$key}-line-{$n}"]);
        }

        // Sending a draft finalizes it with the lines attached above.
        $stripeInvoice->sendInvoice(null, ['idempotency_key' => "{$key}-send"]);

        return new InvoiceRef(providerRef: (string) $stripeInvoice->id, paid: false, billReference: $invoice->billReference);
    }

    /**
     * Paid outside Stripe (a check, cash): Stripe marks the invoice paid and moves no money. It then sends its usual
     * `invoice.paid`, which {@see StripeWebhookTranslator::invoicePaid()} reports with `paidOutside` set.
     */
    public function paidOutside(string $providerRef): InvoiceRef
    {
        return $this->close($providerRef, 'mark paid outside', fn (): StripeInvoice => Cashier::stripe()->invoices->pay($providerRef, ['paid_out_of_band' => true]));
    }

    /** Void the invoice in Stripe, which then sends `invoice.voided` ({@see StripeWebhookTranslator::invoiceVoided()}). */
    public function void(string $providerRef): InvoiceRef
    {
        return $this->close($providerRef, 'void', fn (): StripeInvoice => Cashier::stripe()->invoices->voidInvoice($providerRef));
    }

    /**
     * No Idempotency-Key on these two: Stripe keeps a refusal under its key for 24 hours, so a keyed attempt on an
     * invoice it would not yet close would keep failing after the invoice could be closed. A repeat is safe without
     * one, since Stripe refuses to pay a paid invoice or void a void one. Made on Cashier's own Stripe client: a
     * provider reference names no billable to ask.
     *
     * @param  Closure(): StripeInvoice  $request
     */
    private function close(string $providerRef, string $what, Closure $request): InvoiceRef
    {
        try {
            $stripeInvoice = $request();
        } catch (InvalidRequestException $e) {
            throw InvoiceNotOpen::for($providerRef, $what, $e->getMessage(), $e);
        }

        $status = InvoiceStatus::tryFrom((string) $stripeInvoice->status) ?? InvoiceStatus::Open;
        $billReference = $stripeInvoice->metadata['bill_id'] ?? null;

        return new InvoiceRef(
            providerRef: (string) $stripeInvoice->id,
            paid: $status === InvoiceStatus::Paid,
            billReference: $billReference === null ? null : (string) $billReference,
            status: $status,
            paidOutside: ($stripeInvoice->paid_out_of_band ?? false) === true,
        );
    }

    /** The line as Stripe prints it: its description, and the quantity and unit price when it is not a single unit. */
    private function describe(InvoiceLine $line): string
    {
        if ($line->quantity === 1.0) {
            return $line->description;
        }

        $quantity = rtrim(rtrim(number_format($line->quantity, 4, '.', ''), '0'), '.');
        $unitPrice = number_format($line->unitPrice->minorUnits / 100, 2, '.', '').' '.$line->unitPrice->currency;

        return "{$line->description} ({$quantity} × {$unitPrice})";
    }
}
