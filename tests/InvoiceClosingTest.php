<?php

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
