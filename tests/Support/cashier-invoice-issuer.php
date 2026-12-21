<?php

/**
 * Runs the Stripe invoice adapter in a PHP process of its own and prints the Stripe requests it made, as JSON.
 *
 * Its own process because the adapter reads `Laravel\Cashier\Cashier`, which this package does not install and whose
 * absence the suite asserts (PackageBootTest: the metering plane boots without Cashier). The stand-ins below exist only
 * here: a `Cashier` holding the tax switch and the Stripe client, and a billable that makes the customer requests
 * Cashier's Billable makes. The Stripe SDK is the real one, over a transport that records each request and answers
 * with a canned body, so nothing reaches the network.
 *
 * Usage: php cashier-invoice-issuer.php <base64 of the JSON [operation, argument]>, where the operation is `issue`
 * (argument: an Invoice's toArray()), `paidOutside` or `void` (argument: the provider reference; `in_refused` is one Stripe refuses).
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
                str_starts_with($path, '/v1/customers') => ['id' => 'cus_recorded_1', 'object' => 'customer', 'currency' => 'usd'],
                str_starts_with($path, '/v1/invoiceitems') => ['id' => 'ii_recorded', 'object' => 'invoiceitem'],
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
        public function forCustomer(Customer $customer): Model
        {
            return new RecordedBillable(['name' => $customer->name, 'email' => $customer->email]);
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
    use Rushing\Commerce\Exceptions\InvoiceNotOpen;
    use Rushing\Commerce\Stripe\CashierInvoiceIssuer;
    use Rushing\Commerce\Tests\Support\Recorded\RecordedBillables;
    use Rushing\Commerce\Tests\Support\Recorded\RecordingTransport;
    use Stripe\ApiRequestor;

    [$operation, $argument] = json_decode(base64_decode($argv[1]), true);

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

    $transport = new RecordingTransport;
    ApiRequestor::setHttpClient($transport);

    try {
        $ref = (new CashierInvoiceIssuer(new RecordedBillables))->{$operation}($argument);
    } catch (InvoiceNotOpen $e) {
        echo json_encode(['requests' => $transport->requests, 'error' => ['class' => $e::class, 'message' => $e->getMessage(), 'previous' => $e->getPrevious() === null ? null : $e->getPrevious()::class]]);

        return;
    }

    echo json_encode(['requests' => $transport->requests, 'ref' => get_object_vars($ref)]);
}
