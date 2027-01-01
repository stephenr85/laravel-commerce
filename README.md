# laravel-commerce

The shared money-in engine for the ecosystem: a neutral `Order → Payment → Receipt → Purchase`
primitive behind a driver seam, plus the cost-of-goods metering that sits beneath it — billing
composition, spend gating, credit/wallet, gifting, a card vault, and a small catalog.

It is a package of `spatie/laravel-data` DTOs and the behavior over them. Provider mechanics
(Stripe via Laravel Cashier) live behind a driver; host- and vertical-specific vocabulary — a
numero Subject, a compliance report, an audiostud license — never lives here. `splicewire-app`
and every satellite consume it directly; tenancy-aware wiring lives in a separate
`laravel-splicewire-satellite-commerce` package layered on top.

**Never merchant-of-record.** Every `Merchant` owns its own provider account. The model has no way
to express one party collecting on behalf of another — a broker collecting for its own sub-tenants
is that broker being a Merchant, resolved per request.

See [CONTEXT.md](CONTEXT.md) for the full domain glossary; it is the source of truth for the
vocabulary used throughout.

## Installation

```
composer require rushing/laravel-commerce
```

The service provider is auto-discovered. Publish the config to choose a driver:

```
php artisan vendor:publish --tag=commerce-config
```

```php
// config/commerce.php
'driver' => env('COMMERCE_DRIVER', 'fake'), // 'fake' | 'stripe' | 'none'
```

`laravel/cashier` and `stripe/stripe-php` are only needed for the `stripe` driver — a host using
the metering plane alone does not require them.

### Migrations

The migrations ship as publish-only stubs, stamped into the host's `database/migrations/shared` on
publish and never loaded from the package. They come under two tags:

```
php artisan vendor:publish --tag=commerce-migrations           # the core: redemptions, credit entries, auto-reload, ACP
php artisan vendor:publish --tag=commerce-sourcing-migrations  # sourcing and quoting: catalog, suppliers, rates, fees, quotes
php artisan migrate --path=database/migrations/shared   # or plain `migrate`, once `shared` is registered
```

Publish the sourcing tag only if the host uses sourcing or quoting (ADR-0005 to 0007); without it the
host gets none of those tables. `vendor:publish --provider="Rushing\Commerce\CommerceServiceProvider"`
and `--all` bring both tags. A republish, plain or `--force`, reuses each published file's name, so
`migrate` never runs a stub twice; only the files a host is missing are added and run.
`migrate` reads a folder without descending into it, and `--path` replaces the default folder rather
than adding to it. So a site with migrations of its own registers `shared` beside them, in a service
provider's `boot()` (`$this->loadMigrationsFrom(database_path('migrations/shared'));`, or beam-tenancy's
`registerSharedMigrationsPath()`), and keeps running plain `migrate`. The `--path` line above suits only
a host whose every migration is in `shared`.

A host that published sourcing stubs before sourcing 13 (when they came under `commerce-migrations`)
gets the ones it lacks from `--tag=commerce-sourcing-migrations` and `migrate`, with its rows kept:
- one that had published all ten sourcing creates before sourcing 12 gets one file, the add stub, which
  gives the catalog tables their starting-price columns;
- one that published only sourcing 02's two catalog creates gets nine: the eight other creates and the
  add stub.

## Money-in

One primitive collects money regardless of provider. Build an `Order`, place it, get a `Purchase`:

```php
use Rushing\Commerce\MoneyIn;
use Rushing\Commerce\Data\Order;

$purchase = app(MoneyIn::class)->place($order);

$purchase->payment->succeeded();     // bool
$purchase->payment->requiresAction(); // customer must authenticate (e.g. 3-D Secure)
```

The `fake` driver records the full `Order → Payment → Receipt → Purchase` graph with no network,
so seeds and tests run offline. Swapping to `stripe` is a driver/credential change, not a code
change: the same feature path drives both.

The engine emits neutral events (`PurchaseCompleted`, `PaymentRefunded`, `GiftRedeemed`, ...). What
a purchase *grants* is the host's concern — the host maps a `Purchase` to its own access model
(`splicewire-app` maps it to an Entitlement/Grant). The engine never owns "entitlement".

## Host seams

The engine defines contracts and, for the optional ones, ships no default binding. A host binds
what it needs:

- `MerchantResolver` — the billing party that collects for an Order (`parent_tenant_id ?? self` in a
  tenancy-aware host). Ships a single-merchant config default.
- `StripeClientFactory` (`Rushing\Commerce\Stripe\`, not the neutral `Contracts/`) — a Stripe client on
  the resolved Merchant's own key.
- `SubscriptionBinder` — recurring Orders; the host calls Cashier directly (Cashier is never wrapped).
- `CustomerVault` — saved cards (see below); no default binding.
- `UsageMeter` — the read side of the spend gate; each host keeps its own usage ledger.
- `ComponentRegistry` / `BillingComponent` — the host registers its own priced components.

## Registries

This package declares four registries. [The commerce cluster](docs/registries/commerce.mdx) page
says which one you reach for.

- [`commerce.money-in.drivers`](docs/registries/commerce.money-in.drivers.mdx): the payment rails an
  Order can be collected through. The package registers `fake`, `stripe` and `none`; `none` is the
  rail of a host that collects no money, and it refuses every call.
- [`commerce.billing.components`](docs/registries/commerce.billing.components.mdx): the priced
  elements of a Plan that the bill composer runs.
- [`commerce.billing.pricing-strategies`](docs/registries/commerce.billing.pricing-strategies.mdx):
  the rules that turn a meter's usage into a charge. The package registers `linear`.
- [`commerce.acp.feeds`](docs/registries/commerce.acp.feeds.mdx): one projector per catalog Data
  class, for an Agentic Commerce Protocol product feed.

## Cost-of-goods metering

The plane beneath money-in: composing what a billing party owes from metered usage, in fractional
USD (a token or a generation costs a fraction of a cent, so these amounts are not `Money`).

`BillComposer` runs a Plan's `BillingComponent`s for a `BillingPeriod` and totals their
`BillingLineItem`s into a `ComposedBill`. A finalized bill projects into an `Invoice` (one
chargeable `Money` total) and is collected via `Settlements`, which ties the bill to its `Purchase`.
The sub-cent metering line and the cent-exact checkout `LineItem` meet exactly once, at settlement,
where the total rounds into `Money` (ADR-0002).

## Payable invoices

`InvoiceIssuers::forRail()` gives the `InvoiceIssuer` for the rail the host collects on: `issue()` sends
the Customer an `Invoice` to pay later and returns an `InvoiceRef`. On `stripe` that is a Stripe invoice
sent for payment (`CashierInvoiceIssuer`, over the host's `BillableResolver`); on `fake` it is paid at
once, with nothing sent; `none` refuses.

An `Invoice` need not come from a Bill. Beside its metered `BillingLineItem`s it can carry:

- **Plain lines.** `InvoiceLine::for($description, $unitPrice, $quantity = 1, $taxCode = null)` is a
  description, a quantity, a unit price and an optional provider tax code. `Invoice::forLines($customer,
  $lines, $dueDate, $note, $billReference, $currency)` builds an Invoice of them, its total the sum of
  their amounts. `$invoice->withLines($lines)` adds plain lines to an Invoice that has metered ones (a
  Bill's): its total is then the Bill's own total, rounded once as ever, plus the plain lines' amounts.
- **A due date** (`dueDate`, an instant). Stripe is given it as the invoice's `due_date`; with none, the
  invoice is due in 30 days, as before.
- **A note** to the Customer (`note`), which is the memo on the Stripe invoice.

**Rounding.** A quantity may be fractional (1.5 hours) and is read to four decimal places. A line's
`amount` is quantity x unit price in whole minor units, rounded half away from zero, once, on the line
(1.5 x $0.33 is 50 cents); the arithmetic is on integers, so it is exact. The Invoice total is the sum
of the line amounts. Stripe's invoice items take only a whole `quantity`, so each plain line is sent as
its `amount`, with the quantity and unit price in the description (`Consulting (1.5 × 150.00 USD)`; the
unit price is written with the currency's own decimal places, so `1500 JPY`). A line's tax code is
recorded on the Stripe item; the adapter does not switch automatic tax on, so no tax is added to the
total.

**An Invoice with plain lines must add up, in one currency.** Before a rail writes anything for it, it
checks that every plain line's `amount` is its quantity x unit price, that every line is in the
currency of the Invoice's total, and that the total is what the lines come to; the Stripe adapter also
reads (never writes) a Stripe customer that already exists and requires its currency to be the
Invoice's. Anything else throws `InvoiceDoesNotAddUp`, on `stripe` and on `fake` alike. The invoice and
every item are then sent in that one currency, and the item amounts sum to exactly the Invoice's
recorded total. For a Bill's Invoice with plain lines added, that takes one adjustment: the Bill's
total was rounded once, while each metered line rounds on its own when sent (three lines of $0.333 are
33 cents each and $1.00 together), so the difference, a minor unit or so, goes on the largest metered
line. A difference larger than rounding explains is refused. Metered lines are fractional dollars, so
a mixed Invoice must be in a two-decimal currency. None of this touches an Invoice with no plain
lines: it is not checked, and it is sent exactly as before (its metered lines each rounded on their
own, in the customer's currency).

**Closing an invoice without collecting it.** `InvoiceIssuers::closerForRail()` gives the same rail's
`InvoiceCloser`: `paidOutside($providerRef)` records a check or cash (Stripe marks the invoice paid and
moves no money), and `void($providerRef)` voids it. Each returns an `InvoiceRef` with the `status` the
rail now holds, and throws `InvoiceNotOpen` when the rail refuses (already paid or void, or unknown).
The ref `paidOutside()` returns says `paidOutside` because the call asked for it and the rail did not
refuse, not from anything in Stripe's answer.
The fake rail pays an invoice on issue, so it has nothing to close; set `commerce.fake.invoices` to
`open` (`COMMERCE_FAKE_INVOICES=open`) and it issues the invoice open, then carries it to paid outside
or void, refusing what Stripe refuses. A close there is one transition per invoice, made under a cache
lock: of two closes arriving together exactly one is made, and the other gets `InvoiceNotOpen`.

**What the provider reports.** `StripeWebhookTranslator` turns `invoice.paid` into an `InvoiceRef` for
the host's `InvoiceReconciler::paid()`, with `paidOutside` set when the whole invoice was paid outside
Stripe. That is read from whichever form the event's API version carries: the invoice's
`paid_out_of_band` flag before 2025-03-31 (Basil), and from Basil on, where that flag is gone,
`amount_paid_off_stripe` covering the invoice's `amount_due`. An invoice paid partly outside Stripe
reports `paidOutside: false`, since a Payment on the rail exists for it; `payments`, when the host
expanded it, is read to the same end, and its absence is tolerated. It also turns
`invoice.voided` and `invoice.marked_uncollectible` (`invoiceVoided()`, `invoiceUncollectible()`)
into refs with status `Void` and `Uncollectible` for the host's `InvoiceClosureReconciler`: `voided()`
and `uncollectible()`. That is a separate contract, so a host that implements only `InvoiceReconciler`
is unchanged.

**How the Stripe adapter is tested.** Laravel Cashier is not installed in this package, so
`CashierInvoiceIssuerTest` runs the adapter in a PHP process of its own with a stand-in for Cashier and
its billable, the real Stripe SDK, and a transport that records each request. That is SDK-level adapter
parity under a Cashier stand-in: it pins the requests the adapter hands the SDK (for a new customer and
an existing one, as they were before these additions), not what the installed Cashier does inside its
own methods, and not Stripe's answers, which are canned by hand in both the pre-Basil and the Basil
shape.

## Stored value

`Credit` is prepaid, consumable value held in a `Wallet` (an append-only credit/debit ledger); the
unit is host-defined (tokens, generations, USD). A `Credit` implements the same `BudgetSource` a
postpaid spending cap does, so the `BudgetGate` gates prepaid and postpaid usage with one code path —
allow, warn, or deny against `cap` vs `spend`.

## Gifting

A `Gift` is a `Purchase` whose payer differs from its beneficiary. The buyer pays; the engine issues
a `Redemption` (issued → delivered → redeemed) via a code decoupled from the payer's account, and the
beneficiary claims it — attaching on signup, for example. Wraps any Purchase, including a credit pack.

## Card vault

`CustomerVault` is the optional saved-card seam — create-or-get a provider customer, begin a card
setup (`SetupTicket`), and list / default / forget cards, all scoped by `(Customer, Merchant)`. A
saved card belongs to the one account that will charge it and never crosses accounts. The card number
is tokenized by the provider client-side and never reaches your servers. A host typically backs the
contract with Cashier's `Billable`.

A charge that needs authentication returns a `Payment` in the `RequiresAction` status; the host
re-prompts on-session using the Payment's `providerRef`. The engine exposes the state, not the
provider's next-action payload.

## Testing without live keys

The Stripe driver is exercised by injecting a canned `Stripe\HttpClient\ClientInterface`, so the real
SDK object graph and the DTO mapping run with no network and no keys. See `tests/` for the pattern
(`CannedStripeHttpClient`) and cross-driver parity coverage.

```
composer test
```

## License

MIT.
