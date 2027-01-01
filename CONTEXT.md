# Commerce

The shared commerce engine for the ecosystem: the vocabulary and behavior of **money-in**
(a party collecting payment from another party) plus the **cost-of-goods** metering that
sits beneath it. A single package of `spatie/laravel-data` DTOs (projected DTO → TypeScript
→ JSON Schema via `laravel-data-schemas`) and the behavior over them (pricing, billing
composition, spend gating, checkout via Laravel Cashier, gifting). Consumed **directly** by
`splicewire-app` and by every satellite; the satellite-specific integration lives in a
separate `laravel-splicewire-satellite-commerce` package layered on top.

Provider mechanics live behind a driver seam (Stripe/Cashier is the only driver today).
Host- and vertical-specific vocabulary (a numero Subject, an audiostud license, a compliance
report) never lives here.

**Never merchant-of-record:** every `Merchant` owns its own provider account; the model never
expresses one party collecting on behalf of another.

## Language

### Parties

**Merchant**:
The party that collects payment and owns the payment-provider account. Fractal — the platform,
a satellite app, and a broker are each a Merchant with their own account.
_Avoid_: platform, seller, vendor, payee

**Customer**:
The party that pays.
_Avoid_: client, buyer, account, user, payer

### Catalog

**Offer**:
Something a Merchant makes available for purchase, at a Price, with a Cadence.
_Avoid_: SKU, product, item

**Plan**:
A named Offer composed of ordered priced components, forming a tier in a ladder; a subscription
binds a Customer to one and may override its components.
_Avoid_: package, tier (tier = a Plan's rung, not a synonym)

**Price**:
The Money charged for an Offer or one of a Plan's components, resolved by a pricing strategy. A Price
is the Customer's side; what the Merchant pays a Supplier is a Cost.
_Avoid_: rate, cost

**Discount**:
A reduction applied to an Order or line — including a promo/gift code.
_Avoid_: coupon (coupon = a Discount's redeemable code), markdown

**TaxLine**:
A jurisdiction's tax applied to an Order as its own line.
_Avoid_: VAT, levy

### Transaction

**Order**:
The envelope of a single money-in transaction a Customer places with a Merchant — its line
items, total, and cadence.
_Avoid_: transaction, cart, checkout

**LineItem**:
One priced line within a checkout Order, carrying its Money subtotal (integer minor
units). Cent-exact — it is what a Customer is charged. The sub-cent cost-metering line
is a separate concept (see BillingLineItem); the two meet only at settlement, where the
metered total rounds once into a chargeable Money amount (ADR-0002).
_Avoid_: item, row, BillingLineItem

**Money**:
An immutable amount as minor units plus a currency. It carries both sides: a Price is the
Customer's, a Cost the Merchant's.
_Avoid_: price, amount, cost

**Cadence**:
Whether an Order recurs: `one_time` or `recurring`.
_Avoid_: frequency, interval, term

**BillingAddress**:
A postal address carried on an Order for address verification and tax, passed into the
provider's billing-details. Transaction-scoped — a single purchase can use a different address
than any stored default. There is no shipping address: the engine models money-in, not fulfillment.
_Avoid_: shipping address, address book

### Cost-of-goods metering

The plane that sits beneath money-in: composing what a billing party owes from metered
usage. Works in fractional USD because a unit of usage (a token, a generation) costs a
fraction of a cent — so its amounts are not `Money` (see ADR-0002).

**BillingLineItem**:
One composed line on a cost-metering Bill, in fractional USD (`amountUsd`). Distinct from
the cent-exact checkout LineItem: generation costs run sub-cent, so the metering line
keeps six-decimal USD, not integer minor units. Rounds into a Money amount only at
settlement (ADR-0002).
_Avoid_: LineItem (the checkout line), price

**BillingComponent**:
One priced element of a Plan — computes a single BillingLineItem for a period from its
config. The host binds whatever subject it needs (seats, tokens); the engine never names
it.
_Avoid_: fee, charge, meter

### Money-in lifecycle

**Invoice**:
A statement of what is owed, before payment. The platform's `Bill` projects into an Invoice —
preserving the Bill's fractional lines but carrying one chargeable Money total (rounded once, ADR-0002).
An Invoice with no Bill behind it carries InvoiceLines instead. Any Invoice may carry a due date
and a note to the Customer.
_Avoid_: bill (Bill = the platform's internal cost-metering statement), statement

**InvoiceLine**:
One plain line on an Invoice: a description, a quantity, a unit price and an optional provider tax
code, for work that is priced rather than metered. The quantity may be fractional (hours), read to
four decimal places; the line's amount is quantity x unit price in whole minor units, rounded half
away from zero once, on the line. An Invoice of InvoiceLines totals the sum of their amounts; a
Bill's Invoice with InvoiceLines added totals the Bill's own total plus them. An Invoice with
InvoiceLines must add up in one currency (each amount its quantity x unit price, the total what the
lines come to), or a rail refuses it.
_Avoid_: LineItem (the checkout line, whole quantities), BillingLineItem (the metered line)

**Issued**:
An Invoice the rail holds and the Customer has been sent: open, and payable later. Its InvoiceRef
carries the rail's reference and the status the rail holds (Open, Paid, Void, Uncollectible).
_Avoid_: sent, finalized (the provider's step), draft (a draft is the host's alone)

**Paid outside**:
An issued Invoice marked paid with no money moving through the rail (a check, cash). There is no
Payment on the rail for it. It means the whole Invoice: one paid partly through the rail is not
paid outside.
_Avoid_: paid out of band (the provider's field), manual payment, offline payment

**Void**:
An issued Invoice withdrawn: nothing is owed on it any more. Not a Refund, which reverses a Payment.
_Avoid_: cancelled, deleted

**Uncollectible**:
An issued Invoice the Merchant has given up collecting. Reported by the provider, never set by the
engine; it can still be paid or voided.
_Avoid_: bad debt, written off, failed (a failed Payment is a different thing)

**Closing** (an Invoice):
Ending an issued Invoice without the rail collecting it: paid outside, or void. The InvoiceCloser
contract does it; a host's InvoiceClosureReconciler hears the provider report void or uncollectible.
_Avoid_: settling (a Settlement is a Bill collected), cancelling

**Settlement**:
The record that an Invoice projected from a Bill was collected: it ties the originating Bill to the
Invoice and the resulting Purchase (whose Payment carries provider state). Closing the loop from
"computed as owed" to "charged" — the Bill stays authoritative; a Settlement never recomputes it.
_Avoid_: payment (Payment = the money movement), reconciliation

**Payment**:
The fact that money moved for an Order — amount, time, status. Provider capture mechanics stay
behind the driver seam.
_Avoid_: charge, transaction

**Receipt**:
The Customer-facing proof of a completed Payment.
_Avoid_: confirmation

**Refund**:
A reversal of a Payment.
_Avoid_: chargeback (a chargeback is provider-initiated; distinct)

### Outcome

**Purchase**:
The durable record of what money bought — a perpetual unlock, a subscription term, or a Credit
top-up — with its status and provider reference. The outcome of a paid Order.
_Avoid_: Entitlement (reserved — see below), Order, transaction

### Stored value

**Credit**:
A unit of prepaid, consumable value held in a Wallet — bought with Money at a pricing tier and
debited by usage. The unit is host-defined (tokens, generations, or USD).
_Avoid_: token, point, coin (host names for a Credit)

**Wallet**:
A party's running balance of Credits: purchased credits minus consumed debits, over one append-only
ledger. Its balance feeds the spend gate (a `Credit` implementation of the budget source).
_Avoid_: balance, account, purse

### Card vault

The saved-card seam. Optional and host-implemented (the `CustomerVault` contract) — the engine binds
no default, like the recurring seam. Every entry is scoped to one Merchant's provider account: a saved
card belongs to the account that will charge it and never crosses accounts. The card number is
tokenized by the provider client-side and never touches our servers.

**CustomerVault**:
The contract for card-on-file: create-or-get a provider customer, begin a card setup, and list /
default / forget saved cards — all scoped by (Customer, Merchant). A host typically backs it with
Laravel Cashier's Billable.
_Avoid_: wallet (Wallet = a Credit balance, a different concept), card store

**VaultedCustomer**:
The link between a host-owned Customer id and the provider's opaque customer reference on one
Merchant account.
_Avoid_: stripe customer, account

**VaultedPaymentMethod**:
A saved card as neutral display data (brand, last4, expiry, default flag) plus its opaque provider
reference — the reference a later Order carries to charge it. Never holds a PAN.
_Avoid_: card, token, source

**SetupTicket**:
The handle to attach a card without charging: the client secret the browser confirms plus the
provider's setup reference.
_Avoid_: setup intent, client secret (that is one field of the ticket)

**RequiresAction** (a `Payment` status):
The charge could not complete unattended — the Customer must authenticate (e.g. a 3-D-Secure
challenge). The host re-prompts on-session using the Payment's providerRef; the engine exposes the
state, not the provider's next-action payload.
_Avoid_: SCA, 3DS, requires_confirmation

### Gifting

**Gift**:
A Purchase whose **payer differs from its beneficiary** — the buyer pays; someone else receives.
Wraps *any* Purchase, including a Credit pack (gifted credits need no special form).
_Avoid_: present, share

**Redemption**:
The lifecycle by which a Gift's Beneficiary claims it: issued → delivered → redeemed, via a
redemption code decoupled from the payer's account.
_Avoid_: claim (claim = one step; redemption is the whole lifecycle), activation

**Beneficiary**:
The party a Purchase is *for*, when not the Customer who paid.
_Avoid_: recipient, giftee

### Sourcing

What a Merchant buys, kept beside what it sells: the items it keeps a record of, the Suppliers it
buys them from and what each charges. Opt-in: a host that publishes none of its migrations sees no
change (ADR-0005). Categories are an opaque `category_ref` the host maps to its own taxonomy.

**CatalogItem**:
A thing a Merchant keeps a record of, by its own SKU, with a brand and the manufacturer's part
number. Not an Offer: a CatalogItem says what the thing is, not that it is for sale at a Price.
_Avoid_: product, part, SKU (the SKU is a field of it), Offer

**CatalogItemVariant**:
A Customer's choice within one CatalogItem, such as a size or a colour. Never a Supplier: who sells
the item is a SupplierListing.
_Avoid_: option, reseller

**Starting price**:
An indicative "from" figure on a CatalogItem or a CatalogItemVariant, as Money: what the Merchant
says the thing starts at, for a Customer to see before anything is quoted. Never settled and never
sold at: not a Price and not an Offer. A variant without its own shows its item's, the whole figure,
never the variant's amount in the item's currency.
_Avoid_: price, base price, list price

**Supplier**:
A business the Merchant buys from.
_Avoid_: reseller, vendor, distributor

**SupplierListing**:
One Supplier's offer of one CatalogItem, or of one of its variants: the Supplier's part number, the
URL, the Cost and the date it was checked. A way to buy, not a place stock sits.
_Avoid_: reseller offer, Offer

**Cost**:
What the Merchant pays a Supplier, as Money. Not a Price, which is what a Customer pays; not the
metering plane's fractional USD either (see Cost-of-goods metering).
_Avoid_: price, rate

**Alternative**:
Two CatalogItems the Merchant treats as interchangeable, such as two brands of one part.
_Avoid_: substitute, variant

**ExchangeRate**:
How many units of one currency buy one unit of another, as of a time, from a named source. Kept as
a decimal string, never a float.
_Avoid_: fx, conversion

**Normalised cost**:
A SupplierListing's Cost converted to the Merchant's currency at read time, over an ExchangeRate.
Computed, never stored.
_Avoid_: converted price

### Quoting

What a Merchant proposes to charge before anything is invoiced. A Quote is a value (ADR-0006); a host
may keep one, with revisions, sending and acceptance (ADR-0007). Invoice drafts stay the host's (the
Issued entry).

**Quote**:
A Merchant's proposed charges in one currency: its Quote lines in order, and attributes that are the
host's own and that the package never reads. Building one with a line in another currency, or two
lines with one key, is refused, so every Quote can be invoiced.
_Avoid_: estimate, proposal, bid; job, work order (the host's words for what is quoted)

**Quote line**:
One line of a Quote: a key unique in its quote, a description, a quantity (fractional for hours), a
unit amount, and the amount, which is always quantity x unit amount as an InvoiceLine figures it. It
may carry a tax code, a source (the SupplierListing or CatalogItem it was figured from, or none:
time, a one-off), the key of the line it rolls into, a Snapshot (on a SupplierListing source only),
and whether the Customer is shown the snapshot's supplier link.
_Avoid_: line item (the checkout line), InvoiceLine (what it becomes)

**Roll-up**:
A Quote line shown to the Customer inside another line of its quote instead of on its own: a fee
folded into a general service or handling line. One level only: a line that rolls in takes no
roll-ups. The line and the one it rolls into share currency and tax code. The Merchant still sees
every line as entered (the shop lines).
_Avoid_: bundle, package (a Catalog grouping); discount (a roll-up never changes the total)

**Customer view**:
A Quote as the Customer sees it, in order, with no source and no Snapshot (at most the supplier
link, on a line that asks to show it): a rolled-in line is left out, a line that
takes roll-ups shows at quantity 1 for its own amount plus everything rolled into it, and every
other line is as entered. An Invoice of its InvoiceLines passes the Invoice's check and totals the
Quote's total, which the shop lines total too.
_Avoid_: quote (the whole Quote, sources and all), invoice (issued from it by the host)

**Fee template**:
A Merchant's named, fixed fee (description, amount, tax code) kept to be added to quotes as a Quote
line, shown on its own or rolled by default into the line its roll-into name describes. Fixed
amounts only.
_Avoid_: surcharge rule, percentage fee (not held); charge (a rail word)

**Snapshot**:
What figured a sourced Quote line, kept for the Merchant only: the SupplierListing's cost and
currency, URL and checked-at as they stood, the Selection's reason, and the exchange rate used. It
is kept in the Revision and never reaches the Customer view; only its link may, when the line asks.
_Avoid_: listing (the live record, which may change after)

**Revision**:
One numbered version of a kept Quote's lines. A draft Revision may be edited; editing a Sent Quote
writes the next Revision as a draft, which supersedes the sent one.
_Avoid_: version (a schema word), copy, amendment

**Sent**:
A kept Quote whose current Revision is frozen and put before the Customer (the host delivers it).
Only a sent, current, unexpired Revision can be Accepted.
_Avoid_: issued (an Invoice word, the Issued entry), published, delivered (the host's)

**Accepted**:
A kept Quote whose Customer took one named Revision. Final: it cannot be revised, declined or
accepted again, and its customer view becomes InvoiceLines once.
_Avoid_: approved, signed; won (a sales-stage word); invoiced (the host's next step)

## Related concepts this context does NOT own

Kept out on purpose to stop "entitlement" smearing across three axes:

- **Entitlement** — *feature-inclusion*: what a party's plan includes. A downstream host/platform
  concept (`splicewire-app`'s `app/Entitlements`), produced *from* a Purchase. Never a synonym
  for Purchase.
- **Grant** — *access*: who may see or use a thing. A separate downstream axis.
