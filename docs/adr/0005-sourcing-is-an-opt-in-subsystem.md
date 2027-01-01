# Sourcing is an opt-in subsystem: what a Merchant buys, beside what it sells

**Status:** Accepted

The package keeps what a Merchant **buys** beside what it sells: CatalogItems (and their variants),
Suppliers, SupplierListings and their Costs, Alternatives, and ExchangeRates (the words are in
CONTEXT.md, "Sourcing"). It lives in `src/Sourcing/` and `src/Exchange/` and is **opt-in**: its
migrations are publish-only `.php.stub` files like every other table's, so a host that does not
publish them sees no change.

- **Selection.** For a CatalogItem, and a variant when one is chosen, one SupplierListing is picked:
  the listing of the item's preferred Supplier, if that Supplier lists it; else the listing of the
  default Supplier for the item's category, if that Supplier lists it; else the listing with the
  **highest normalised cost**, a tie going to the latest `checked_at`, then the lowest id. With a
  variant chosen, that variant's listings are the candidates; with none, the item's own. A step whose
  Supplier has no listing falls through to the next, and the result says which step decided it.
- **Currency.** A Cost is normalised at **read time** over an exchange-rate seam, into
  `commerce.currency` unless the caller names another, and is **never stored**. A listing already in
  the target currency needs no rate. A missing rate makes the selection throw, naming the pair.
  Rounding is half up to the target currency's decimals, and the rate used travels with the result.
  Rates are decimal strings, never floats.
- **Categories** are an opaque `category_ref` string the host maps to its own taxonomy.

## Why

Businesses that quote custom work one job at a time need to know what a part costs them, from whom,
and which Supplier a quote is figured from. The package had no catalog item, supplier, cost or
exchange rate: its "catalog" is the subscription plan catalog, `Offer` is not persisted and carries
a settled Price, `Money` refuses to combine two currencies, and the only cost concept
(`PricingStrategy`'s float USD) belongs to metering. Extending the package, rather than each host
writing its own, keeps the generic part generic: nothing vertical goes in (CONTEXT.md: host- and
vertical-specific vocabulary never lives here), and every shop that quotes gets the same selection.

Highest normalised cost is the fallback because a quote figured too low loses the Merchant money; a
missing rate throws for the same reason, since a quote on the wrong basis is worse than none. A cost
normalised when read can never go stale against a rate that moved; a stored one would.

## Consequences

- Opt-in through publish-only stubs: consumers that pin this package see no new table, config key
  they must set, or changed behaviour until they publish the sourcing migrations. Since sourcing 13
  those stubs (with quoting's, ADR-0006 and 0007) publish under a tag of their own,
  `commerce-sourcing-migrations`, so publishing the core `commerce-migrations` brings none of them;
  `--provider` and `--all` bring both.
- Nothing existing changes: no Data class, interface, enum, event, table, column, `commerce.*` key or
  route macro is altered. `Offer`, `Price`, `Money`, `LineItem`, `Order` and `InvoiceLine` are not
  touched; Cost is Money, on the Merchant's side.
- **Out of this subsystem:** markup (cost to price), staleness (no listing is skipped for its age;
  `checked_at` travels with the result), and any dependency on a Beam package (the
  `StubMigrationsAudit` keeps the package free of one).
- **Not ruled on here:** quotes are outside sourcing's scope. Whether the package gets a Quote is the
  owner's, and a later ADR decides it. Invoice drafts stay the host's (CONTEXT.md, the Issued entry);
  nothing here changes that.

## Note: a Starting price is not an Offer (sourcing 12)

A CatalogItem or CatalogItemVariant may carry a Starting price (CONTEXT.md): an indicative "from"
figure, as Money, in two nullable columns. It is not an Offer and does not make one. `Offer`,
`Price` and `OfferResolver` do not change. A host's `OfferResolver::resolve()` returns null for an
item that has only a Starting price. The figure is shown as "from" and leads to a quote request; it
never determines a checkout amount. Something sold at a fixed price without a quote is an Offer,
resolved by the host.

A host that published the catalog tables before the columns existed gets them from a stub of their
own, `add_commerce_catalog_starting_price_columns`, on its next `vendor:publish
--tag=commerce-sourcing-migrations` and a `migrate` that covers `database/migrations/shared` (registered
with the migrator, or named by `--path`, as for every commerce stub). Editing the create stubs alone
would not reach it: an already-published stub keeps its filename on a republish and is never run again.

*Superseded in part by sourcing 13:* this paragraph named `--tag=commerce-migrations` when it was
written. The sourcing stubs, the add stub among them, moved to `commerce-sourcing-migrations`, and the
core tag no longer brings the add stub. A republish of the new tag, plain or `--force`, adds and runs
only the files a host lacks, with every row kept (tests/SourcingMigrationsTagTest.php): a host that had
all ten sourcing creates gets one file, the add stub (host (c)); one that published only sourcing 02's
two catalog creates gets nine, the eight other creates and then the add stub (host (d)).
