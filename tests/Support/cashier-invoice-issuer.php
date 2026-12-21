<?php

/**
 * Runs the Stripe invoice adapter in a PHP process of its own and prints the Stripe requests it made, as JSON.
 *
 * What this proves is SDK-level adapter parity under a Cashier stand-in: given these billable calls, the adapter hands
 * the real Stripe SDK these requests, in this order, with these parameters and keys. It does not prove what the
 * installed Laravel Cashier does inside its own Billable methods (it is not installed here), nor what Stripe answers:
 * the canned bodies below are written by hand from the SDK's field documentation, not recorded from Stripe.
 *
 * Its own process because the adapter reads `Laravel\Cashier\Cashier`, which this package does not install and whose
 * absence the suite asserts (PackageBootTest: the metering plane boots without Cashier). The stand-ins below exist only
 * here: a `Cashier` holding the tax switch and the Stripe client, and a billable that makes the customer requests
 * Cashier's Billable makes. The Stripe SDK is the real one, over a transport that records each request and answers
 * with a canned body, so nothing reaches the network.
 *
 * Usage: php cashier-invoice-issuer.php <base64 of the JSON [operation, argument, options]>, where the operation is
 * `issue` (argument: an Invoice's toArray()), `paidOutside` or `void` (argument: the provider reference; `in_refused`
 * is one Stripe refuses, and `in_basil_1` one answered as API version 2025-03-31 (Basil) and later answer: no
 * `paid_out_of_band` on the invoice, `amount_paid_off_stripe` in its place). Options, all optional: `customer`, the
 * Stripe id of a customer the billable already has (none: a new one is created), and `customerCurrency`, the currency
 * Stripe holds for the customer (`usd` when not given; null for a customer never invoiced).
 */

namespace {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
}

namespace Laravel\Cashier {
    use Stripe\StripeClient;

    class Cashier
    {
        public static bool $calculatesTaxes = false;

        public static function stripe(array $options = []): StripeClient
        {
            return new StripeClient('sk_test_recorded');
        }
    }
}

namespace Rushing\Commerce\Tests\Support\Recorded {
    use Illuminate\Database\Eloquent\Model;
    use Laravel\Cashier\Cashier;
    use Rushing\Commerce\Data\Customer;
    use Rushing\Commerce\Stripe\BillableResolver;
    use Stripe\HttpClient\ClientInterface;
    use Stripe\StripeClient;

    class RecordingTransport implements ClientInterface
    {
        /** @var list<array{method: string, path: string, params: array<string, mixed>, idempotencyKey: string|null}> */
        public array $requests = [];

        public function __construct(private ?string $customerCurrency = 'usd') {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1')
        {
            $path = (string) parse_url($absUrl, PHP_URL_PATH);
            $key = null;
            foreach ($headers as $header) {
                if (stripos($header, 'Idempotency-Key: ') === 0) {
                    $key = substr($header, strlen('Idempotency-Key: '));
                }
            }
            $this->requests[] = ['method' => $method, 'path' => $path, 'params' => $params, 'idempotencyKey' => $key];

            if (str_contains($path, 'in_refused')) {
                // As Stripe refuses to void an invoice that is not open.
                return [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => "You can only pass in open invoices. This invoice isn't open."]]), 400, []];
            }

            $body = match (true) {
                str_starts_with($path, '/v1/customers/') => ['id' => basename($path), 'object' => 'customer', 'currency' => $this->customerCurrency],
                str_starts_with($path, '/v1/customers') => ['id' => 'cus_recorded_1', 'object' => 'customer', 'currency' => $this->customerCurrency],
                str_starts_with($path, '/v1/invoiceitems') => ['id' => 'ii_recorded', 'object' => 'invoiceitem'],
                // Basil and later: the flag is gone from the invoice; what was paid outside Stripe is an amount.
                str_ends_with($path, 'in_basil_1/pay') => ['id' => 'in_basil_1', 'object' => 'invoice', 'status' => 'paid', 'amount_due' => 7900, 'amount_paid' => 7900, 'amount_paid_off_stripe' => 7900, 'amount_remaining' => 0, 'metadata' => ['bill_id' => 'bill_42']],
                // Before Basil (this package's SDK pins 2025-02-24.acacia): the flag.
                str_ends_with($path, '/pay') => ['id' => 'in_recorded_1', 'object' => 'invoice', 'status' => 'paid', 'paid_out_of_band' => true, 'metadata' => ['bill_id' => 'bill_42']],
                str_ends_with($path, '/void') => ['id' => 'in_recorded_1', 'object' => 'invoice', 'status' => 'void', 'metadata' => ['bill_id' => 'bill_42']],
                str_ends_with($path, '/send') => ['id' => 'in_recorded_1', 'object' => 'invoice', 'status' => 'open'],
                default => ['id' => 'in_recorded_1', 'object' => 'invoice', 'status' => 'draft'],
            };

            return [json_encode($body), 200, []];
        }
    }

    /** The part of Cashier's Billable the adapter calls, each making the Stripe request Cashier makes. */
    class RecordedBillable extends Model
    {
        protected $guarded = [];

        public static function stripe(array $options = []): StripeClient
        {
            return Cashier::stripe($options);
        }

        public function createOrGetStripeCustomer(array $options = [], array $requestOptions = [])
        {
            // As Cashier: a billable that has a Stripe customer reads it, and only one that has none creates one.
            if ($this->stripe_id !== null) {
                return $this->asStripeCustomer();
            }

            $customer = static::stripe()->customers->create($options, $requestOptions);
            $this->setAttribute('stripe_id', $customer->id);

            return $customer;
        }

        public function syncStripeCustomerDetails()
        {
            return static::stripe()->customers->update($this->stripe_id, ['name' => $this->name, 'email' => $this->email]);
        }

        public function asStripeCustomer()
        {
            return static::stripe()->customers->retrieve($this->stripe_id);
        }

        public function preferredCurrency(): string
        {
            return 'usd';
        }
    }

    class RecordedBillables implements BillableResolver
    {
        public function __construct(private ?string $stripeId = null) {}

        public function forCustomer(Customer $customer): Model
        {
            return new RecordedBillable(['name' => $customer->name, 'email' => $customer->email, 'stripe_id' => $this->stripeId]);
        }
    }
}

namespace {
    use Carbon\CarbonImmutable;
    use Rushing\Commerce\Data\BillingLineItem;
    use Rushing\Commerce\Data\Customer;
    use Rushing\Commerce\Data\Invoice;
    use Rushing\Commerce\Data\InvoiceLine;
    use Rushing\Commerce\Data\Money;
    use Rushing\Commerce\Exceptions\InvoiceDoesNotAddUp;
    use Rushing\Commerce\Exceptions\InvoiceNotOpen;
    use Rushing\Commerce\Stripe\CashierInvoiceIssuer;
    use Rushing\Commerce\Tests\Support\Recorded\RecordedBillables;
    use Rushing\Commerce\Tests\Support\Recorded\RecordingTransport;
    use Stripe\ApiRequestor;

    [$operation, $argument, $options] = json_decode(base64_decode($argv[1]), true) + [2 => []];

    if ($operation === 'issue') {
        $money = fn (array $m): Money => new Money($m['minorUnits'], $m['currency']);
        $argument = new Invoice(
            id: $argument['id'],
            customer: new Customer(...$argument['customer']),
            lineItems: array_map(fn (array $l): BillingLineItem => new BillingLineItem(...$l), $argument['lineItems']),
            total: $money($argument['total']),
            billReference: $argument['billReference'],
            dueDate: $argument['dueDate'] === null ? null : new CarbonImmutable($argument['dueDate']),
            lines: array_map(fn (array $l): InvoiceLine => new InvoiceLine($l['description'], $l['quantity'], $money($l['unitPrice']), $money($l['amount']), $l['taxCode']), $argument['lines']),
            note: $argument['note'],
        );
    }

    $transport = new RecordingTransport(array_key_exists('customerCurrency', $options) ? $options['customerCurrency'] : 'usd');
    ApiRequestor::setHttpClient($transport);

    try {
        $ref = (new CashierInvoiceIssuer(new RecordedBillables($options['customer'] ?? null)))->{$operation}($argument);
    } catch (InvoiceNotOpen|InvoiceDoesNotAddUp $e) {
        echo json_encode(['requests' => $transport->requests, 'error' => ['class' => $e::class, 'message' => $e->getMessage(), 'previous' => $e->getPrevious() === null ? null : $e->getPrevious()::class]]);

        return;
    }

    echo json_encode(['requests' => $transport->requests, 'ref' => get_object_vars($ref)]);
}
