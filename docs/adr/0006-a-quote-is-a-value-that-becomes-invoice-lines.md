# A Quote is a value whose customer view becomes InvoiceLines

**Status:** Accepted

The package holds a **Quote** as a value: a Merchant, a currency, its lines in order, and an
`attributes` array that is the host's own (the words are in CONTEXT.md, "Quoting"). It lives in
`src/Quoting/`. A **Quote line** has a key unique in its quote, a description, a quantity (fractional
for hours), a unit amount, an amount, an optional tax code, and an optional source: the
SupplierListing or CatalogItem it was figured from, or none.

- **The amount is the InvoiceLine's.** A line's amount is always `InvoiceLine::extend` of its
  quantity and unit amount: quantity read to four decimal places, rounded half away from zero once,
  on the line. A line carrying any other amount is refused, so a line rounds exactly as the
  InvoiceLine it becomes.
- **One currency.** Every line is in the quote's currency, and no two lines share a key; building a
  quote that breaks either throws.
- **The customer view** is the quote as `InvoiceLine`s, one for each line in line order
  (`Quote::toInvoiceLines()`). An Invoice of them (`Invoice::forLines`, in the quote's currency)
  passes the Invoice's own check (`Invoice::chargeableMeteredAmounts()`, CONTEXT.md "InvoiceLine") and
  totals `Quote::total()`. A line's source never reaches it.
- **Nothing is stored.** No table, migration or config key comes with it.

## Why

A Merchant that quotes custom work has to invoice what it quoted. The package already owns the
arithmetic an Invoice is checked against: an InvoiceLine's amount is its quantity x unit price, and a
rail refuses an Invoice whose lines do not add up. Keeping the quote's arithmetic beside that check,
rather than in each host, means a host cannot quote something it cannot invoice: a Quote that can be
built can be invoiced, to the minor unit. Its lines are figured from the package's own listings and
selection (ADR-0005), which is why the source can name them.

The host's `attributes` carry whatever the host's trade attaches to a quote. The package reads none
of it, so nothing vertical enters the package (CONTEXT.md: host- and vertical-specific vocabulary
never lives here).

## Consequences

- Nothing existing changes: `InvoiceLine`, `Invoice`, `Money` and every table, config key, interface
  and event stay as they are. The Quote uses `InvoiceLine::extend` and `Invoice::forLines` as they
  stand.
- Invoice drafts and issuing stay the host's (CONTEXT.md, the Issued entry). Turning a customer view
  into an Invoice and issuing it is the host's call, through the rail as today.
- This settles the question ADR-0005 left open: the package does hold quotes. Rolling one line into
  another, fee templates, and keeping, sending and accepting a quote are later steps; keeping and
  sending have their own ADR (0007).
