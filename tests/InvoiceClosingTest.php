<?php

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Rushing\Commerce\Contracts\InvoiceCloser;
use Rushing\Commerce\Contracts\InvoiceClosureReconciler;
use Rushing\Commerce\Contracts\InvoiceReconciler;
use Rushing\Commerce\Data\Customer;
use Rushing\Commerce\Data\Invoice;
use Rushing\Commerce\Data\InvoiceLine;
use Rushing\Commerce\Data\InvoiceRef;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Enums\InvoiceStatus;
use Rushing\Commerce\Exceptions\FakeDriverInProduction;
use Rushing\Commerce\Exceptions\InvoiceDoesNotAddUp;
use Rushing\Commerce\Exceptions\InvoiceNotOpen;
use Rushing\Commerce\Exceptions\MoneyInUnavailable;
use Rushing\Commerce\InvoiceIssuers;
use Rushing\Commerce\Stripe\BillableResolver;
use Rushing\Commerce\Stripe\CashierInvoiceIssuer;
use Rushing\Commerce\Stripe\StripeWebhookTranslator;
use Rushing\Commerce\Support\FakeInvoiceIssuer;
use Rushing\Commerce\Support\NoneInvoiceIssuer;

function plainInvoice(?string $billReference = 'invoice_7'): Invoice
{
    return Invoice::forLines(new Customer('cus_1'), [InvoiceLine::for('Consulting', Money::of(15000), 1.5)], billReference: $billReference);
}

/** A host's reconciler: the one method it always had, and the sibling contract's two. */
function recordingReconciler(): InvoiceReconciler&InvoiceClosureReconciler
{
    return new class implements InvoiceClosureReconciler, InvoiceReconciler
    {
        /** @var list<array{string, InvoiceRef}> */
        public array $received = [];

        public function paid(InvoiceRef $ref): void
        {
            $this->received[] = ['paid', $ref];
        }

        public function voided(InvoiceRef $ref): void
        {
            $this->received[] = ['voided', $ref];
        }

        public function uncollectible(InvoiceRef $ref): void
        {
            $this->received[] = ['uncollectible', $ref];
        }
    };
}

it('reads a ref\'s status from `paid` when none is given, as every ref was built before', function () {
    expect((new InvoiceRef('in_1'))->status)->toBe(InvoiceStatus::Paid)
        ->and((new InvoiceRef('in_1', paid: false))->status)->toBe(InvoiceStatus::Open)
        ->and((new InvoiceRef('in_1'))->paidOutside)->toBeFalse()
        ->and(InvoiceRef::from(['providerRef' => 'in_1', 'paid' => false, 'billReference' => 'bill_42'])->status)->toBe(InvoiceStatus::Open);
});

it('issues and pays a fake invoice at once by default, as before', function () {
    $ref = (new FakeInvoiceIssuer)->issue(plainInvoice());

    expect($ref->providerRef)->toStartWith('fake_in_')
        ->and($ref->paid)->toBeTrue()
        ->and($ref->status)->toBe(InvoiceStatus::Paid)
        ->and($ref->billReference)->toBe('invoice_7');
});

it('refuses to close a fake invoice that was paid on issue', function (string $close) {
    $fake = new FakeInvoiceIssuer;
    $ref = $fake->issue(plainInvoice());

    expect(fn () => $fake->{$close}($ref->providerRef))->toThrow(InvoiceNotOpen::class);
})->with(['paidOutside', 'void']);

it('carries a fake invoice from issued to paid outside the rail', function () {
    config()->set('commerce.fake.invoices', 'open');
    $fake = InvoiceIssuers::forRail(app());
    $closer = InvoiceIssuers::closerForRail(app());
    $reconciler = recordingReconciler();

    $issued = $fake->issue(plainInvoice());

    expect($issued->paid)->toBeFalse()
        ->and($issued->status)->toBe(InvoiceStatus::Open)
        ->and($issued->billReference)->toBe('invoice_7');

    $paid = $closer->paidOutside($issued->providerRef);
    $reconciler->paid($paid);

    expect($paid->providerRef)->toBe($issued->providerRef)
        ->and($paid->paid)->toBeTrue()
        ->and($paid->status)->toBe(InvoiceStatus::Paid)
        ->and($paid->paidOutside)->toBeTrue()
        ->and($paid->billReference)->toBe('invoice_7')
        ->and($reconciler->received)->toBe([['paid', $paid]])
        // As Stripe refuses: a paid invoice is neither paid again nor voided.
        ->and(fn () => $closer->paidOutside($issued->providerRef))->toThrow(InvoiceNotOpen::class, 'already paid')
        ->and(fn () => $closer->void($issued->providerRef))->toThrow(InvoiceNotOpen::class, 'already paid');
});

it('carries a fake invoice from issued to void', function () {
    config()->set('commerce.fake.invoices', 'open');
    $closer = InvoiceIssuers::closerForRail(app());
    $reconciler = recordingReconciler();

    $issued = InvoiceIssuers::forRail(app())->issue(plainInvoice(billReference: null));
    $void = $closer->void($issued->providerRef);
    $reconciler->voided($void);

    expect($void->providerRef)->toBe($issued->providerRef)
        ->and($void->paid)->toBeFalse()
        ->and($void->status)->toBe(InvoiceStatus::Void)
        ->and($void->paidOutside)->toBeFalse()
        ->and($void->billReference)->toBeNull()
        ->and($reconciler->received)->toBe([['voided', $void]])
        ->and(fn () => $closer->void($issued->providerRef))->toThrow(InvoiceNotOpen::class, 'already void')
        ->and(fn () => $closer->paidOutside($issued->providerRef))->toThrow(InvoiceNotOpen::class, 'already void');
});

it('lets exactly one of two closes that arrive together win', function (string $first, string $second, InvoiceStatus $held) {
    // A cache store that lets a competitor in at the worst moment: just after the first close has read the invoice as
    // open, and before it has written anything. Without the lock both would read "open" and both would close.
    $store = new class extends ArrayStore
    {
        public ?Closure $afterRead = null;

        public function get($key)
        {
            $value = parent::get($key);

            if ($this->afterRead !== null && str_starts_with($key, 'commerce:fake:invoice:')) {
                [$competitor, $this->afterRead] = [$this->afterRead, null];
                $competitor();
            }

            return $value;
        }
    };
    Cache::extend('interleaved', fn () => Cache::repository($store));
    config()->set('cache.stores.interleaved', ['driver' => 'interleaved']);
    config()->set('cache.default', 'interleaved');
    config()->set('commerce.fake.invoices', 'open');

    $closer = new FakeInvoiceIssuer;
    $issued = $closer->issue(plainInvoice());

    $competitor = null;
    $store->afterRead = function () use ($closer, $issued, $second, &$competitor) {
        try {
            $competitor = $closer->{$second}($issued->providerRef);
        } catch (InvoiceNotOpen $e) {
            $competitor = $e;
        }
    };

    $winner = $closer->{$first}($issued->providerRef);

    expect($winner->status)->toBe($held)
        ->and($competitor)->toBeInstanceOf(InvoiceNotOpen::class)
        ->and($competitor->getMessage())->toContain('another close of it is under way')
        // What the rail holds is the winner's close, and it is closed for good.
        ->and($store->get('commerce:fake:invoice:'.$issued->providerRef)['status'])->toBe($held->value)
        ->and(fn () => $closer->{$second}($issued->providerRef))->toThrow(InvoiceNotOpen::class, "already {$held->value}");
})->with([
    'paid outside first, void arriving' => ['paidOutside', 'void', InvoiceStatus::Paid],
    'void first, paid outside arriving' => ['void', 'paidOutside', InvoiceStatus::Void],
    'the same close twice' => ['paidOutside', 'paidOutside', InvoiceStatus::Paid],
]);

it('does not report a fake invoice issued or closed that the cache store did not keep', function () {
    $store = new class extends ArrayStore
    {
        public bool $refuses = false;

        public function forever($key, $value)
        {
            return $this->refuses ? false : parent::forever($key, $value);
        }
    };
    Cache::extend('refusing', fn () => Cache::repository($store));
    config()->set('cache.stores.refusing', ['driver' => 'refusing']);
    config()->set('cache.default', 'refusing');
    config()->set('commerce.fake.invoices', 'open');

    $fake = new FakeInvoiceIssuer;
    $issued = $fake->issue(plainInvoice());
    $store->refuses = true;

    expect(fn () => $fake->void($issued->providerRef))->toThrow(RuntimeException::class, 'the cache store refused the write')
        ->and(fn () => $fake->issue(plainInvoice()))->toThrow(RuntimeException::class, 'the cache store refused the write');

    // Still open, and the lock was let go: the close goes through once the store takes writes again.
    $store->refuses = false;

    expect($fake->void($issued->providerRef)->status)->toBe(InvoiceStatus::Void);
});

it('refuses on the fake rail, as on Stripe, an Invoice with plain lines that does not add up', function (string $mode) {
    config()->set('commerce.fake.invoices', $mode);
    $invoice = plainInvoice();
    $invoice->total = Money::of(1);

    expect(fn () => (new FakeInvoiceIssuer)->issue($invoice))->toThrow(InvoiceDoesNotAddUp::class, 'its total is 1 and its lines come to 22500');
})->with(['paid', 'open']);

it('refuses to close an invoice the fake rail never issued', function () {
    config()->set('commerce.fake.invoices', 'open');

    (new FakeInvoiceIssuer)->void('in_from_somewhere_else');
})->throws(InvoiceNotOpen::class, 'holds no open invoice');

it('chooses the closer by rail exactly as it chooses the issuer', function () {
    expect(InvoiceIssuers::closerForRail(app()))->toBeInstanceOf(FakeInvoiceIssuer::class)->toBeInstanceOf(InvoiceCloser::class);

    config()->set('commerce.driver', 'stripe');
    app()->instance(BillableResolver::class, Mockery::mock(BillableResolver::class));
    expect(InvoiceIssuers::closerForRail(app()))->toBeInstanceOf(CashierInvoiceIssuer::class);

    config()->set('commerce.driver', 'none');
    expect(InvoiceIssuers::closerForRail(app()))->toBeInstanceOf(NoneInvoiceIssuer::class);

    config()->set('commerce.driver', 'stripe');
    config()->set('commerce.custody', 'none');
    expect(InvoiceIssuers::closerForRail(app()))->toBeInstanceOf(NoneInvoiceIssuer::class);

    config()->set('commerce.custody', null);
    config()->set('commerce.driver', 'adyen');
    expect(fn () => InvoiceIssuers::closerForRail(app()))->toThrow(InvalidArgumentException::class);
});

it('refuses the fake closer in production, as the fake issuer is', function () {
    app()->detectEnvironment(fn () => 'production');

    InvoiceIssuers::closerForRail(app());
})->throws(FakeDriverInProduction::class);

it('closes no invoice on the none rail', function (string $close) {
    expect(fn () => (new NoneInvoiceIssuer)->{$close}('in_1'))->toThrow(MoneyInUnavailable::class);
})->with(['paidOutside', 'void']);

it('translates invoice.voided into a void InvoiceRef', function () {
    $ref = (new StripeWebhookTranslator)->invoiceVoided(['type' => 'invoice.voided', 'data' => ['object' => [
        'id' => 'in_1', 'status' => 'void', 'metadata' => ['bill_id' => 'invoice_7'],
    ]]]);

    expect($ref)->toBeInstanceOf(InvoiceRef::class)
        ->and($ref->providerRef)->toBe('in_1')
        ->and($ref->status)->toBe(InvoiceStatus::Void)
        ->and($ref->paid)->toBeFalse()
        ->and($ref->paidOutside)->toBeFalse()
        ->and($ref->billReference)->toBe('invoice_7');
});

it('translates invoice.marked_uncollectible into an uncollectible InvoiceRef', function () {
    $ref = (new StripeWebhookTranslator)->invoiceUncollectible(['type' => 'invoice.marked_uncollectible', 'data' => ['object' => [
        'id' => 'in_1', 'status' => 'uncollectible', 'metadata' => [],
    ]]]);

    expect($ref->providerRef)->toBe('in_1')
        ->and($ref->status)->toBe(InvoiceStatus::Uncollectible)
        ->and($ref->paid)->toBeFalse()
        ->and($ref->billReference)->toBeNull();
});

it('returns null from each invoice translation for any other event', function () {
    $translator = new StripeWebhookTranslator;
    $object = ['data' => ['object' => ['id' => 'in_1']]];

    expect($translator->invoiceVoided(['type' => 'invoice.marked_uncollectible'] + $object))->toBeNull()
        ->and($translator->invoiceVoided(['type' => 'invoice.paid'] + $object))->toBeNull()
        ->and($translator->invoiceUncollectible(['type' => 'invoice.voided'] + $object))->toBeNull()
        ->and($translator->invoicePaid(['type' => 'invoice.voided'] + $object))->toBeNull()
        ->and($translator->invoiceVoided(['type' => 'invoice.voided', 'data' => ['object' => []]]))->toBeNull();
});

it('says when a paid invoice was paid outside Stripe, and otherwise reports invoice.paid as before', function () {
    $translator = new StripeWebhookTranslator;
    $before = $translator->invoicePaid(['type' => 'invoice.paid', 'data' => ['object' => ['id' => 'in_1']]]);
    $outside = $translator->invoicePaid(['type' => 'invoice.paid', 'data' => ['object' => ['id' => 'in_1', 'paid_out_of_band' => true]]]);

    expect($before->providerRef)->toBe('in_1')
        ->and($before->paid)->toBeTrue()
        ->and($before->billReference)->toBeNull()
        ->and($before->status)->toBe(InvoiceStatus::Paid)
        ->and($before->paidOutside)->toBeFalse()
        ->and($outside->paidOutside)->toBeTrue()
        ->and($outside->status)->toBe(InvoiceStatus::Paid);
});

it('reads paid outside Stripe from an invoice.paid of either API version', function (array $invoice, bool $paidOutside) {
    $ref = (new StripeWebhookTranslator)->invoicePaid(['type' => 'invoice.paid', 'data' => ['object' => ['id' => 'in_1', 'object' => 'invoice', 'status' => 'paid'] + $invoice]]);

    expect($ref->paidOutside)->toBe($paidOutside)
        ->and($ref->paid)->toBeTrue()
        ->and($ref->status)->toBe(InvoiceStatus::Paid);
})->with([
    // Before 2025-03-31 (Basil): the invoice carries the flag.
    'legacy: marked paid out of band' => [['amount_due' => 7900, 'amount_paid' => 7900, 'paid' => true, 'paid_out_of_band' => true], true],
    'legacy: paid through Stripe' => [['amount_due' => 7900, 'amount_paid' => 7900, 'paid' => true, 'paid_out_of_band' => false, 'charge' => 'ch_1'], false],
    // Basil and later: no flag; the amount paid outside Stripe, and `payments` only when the host expanded it.
    'current: all of it paid outside Stripe' => [['amount_due' => 7900, 'amount_paid' => 7900, 'amount_paid_off_stripe' => 7900, 'amount_remaining' => 0], true],
    'current: paid through Stripe' => [['amount_due' => 7900, 'amount_paid' => 7900, 'amount_paid_off_stripe' => 0, 'amount_remaining' => 0], false],
    'current: paid through Stripe, the amount null' => [['amount_due' => 7900, 'amount_paid' => 7900, 'amount_paid_off_stripe' => null], false],
    'current: partly outside Stripe reports false' => [['amount_due' => 7900, 'amount_paid' => 7900, 'amount_paid_off_stripe' => 4000, 'amount_remaining' => 0], false],
    'current: outside, with only the total to compare' => [['total' => 7900, 'amount_paid_off_stripe' => 7900], true],
    'current: outside, with nothing to compare' => [['amount_paid_off_stripe' => 7900], true],
    'current: a zero invoice' => [['amount_due' => 0, 'amount_paid' => 0, 'amount_paid_off_stripe' => 0], false],
    'current: payments expanded, none through Stripe' => [['amount_due' => 7900, 'amount_paid_off_stripe' => 7900, 'payments' => ['object' => 'list', 'data' => [
        ['id' => 'inpay_1', 'object' => 'invoice_payment', 'status' => 'canceled', 'amount_paid' => null, 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_1']],
    ]]], true],
    'current: payments expanded, one through Stripe' => [['amount_due' => 7900, 'amount_paid_off_stripe' => 7900, 'payments' => ['object' => 'list', 'data' => [
        ['id' => 'inpay_1', 'object' => 'invoice_payment', 'status' => 'paid', 'amount_paid' => 3900, 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_1']],
    ]]], false],
    'current: payments present and not a list' => [['amount_due' => 7900, 'amount_paid_off_stripe' => 7900, 'payments' => null], true],
    'current: payments an unexpanded list of ids' => [['amount_due' => 7900, 'amount_paid_off_stripe' => 7900, 'payments' => ['object' => 'list', 'data' => ['inpay_1']]], true],
]);

it('hands each translated event to the host\'s reconciler', function () {
    $translator = new StripeWebhookTranslator;
    $reconciler = recordingReconciler();

    foreach (['invoice.paid', 'invoice.voided', 'invoice.marked_uncollectible'] as $type) {
        $payload = ['type' => $type, 'data' => ['object' => ['id' => 'in_1']]];

        if ($ref = $translator->invoicePaid($payload)) {
            $reconciler->paid($ref);
        }
        if ($ref = $translator->invoiceVoided($payload)) {
            $reconciler->voided($ref);
        }
        if ($ref = $translator->invoiceUncollectible($payload)) {
            $reconciler->uncollectible($ref);
        }
    }

    expect(array_map(fn (array $r): array => [$r[0], $r[1]->status], $reconciler->received))->toBe([
        ['paid', InvoiceStatus::Paid],
        ['voided', InvoiceStatus::Void],
        ['uncollectible', InvoiceStatus::Uncollectible],
    ]);
});
