# Stripe, API 2026-12-16.endive

Canned Stripe bodies for stripe-reconciling 01, read on 2026-12-21 from the Model City sandbox, where modelcity-clients
12 rehearsed its invoices. Names, emails, addresses, hosted URLs, the client secret, card fingerprints, the statement
descriptor, the authorization code and the network transaction id are replaced with made-up values, the same in every
file; every Stripe object id and every amount is as Stripe answered.

Recorded as Stripe sent or answered them:

- `invoice.paid.card.json`: an invoice paid with the test card.
- `invoice.paid.out-of-band.json`: an invoice marked paid out of band (a check). The event is the card one's twin: no
  `paid_out_of_band`, no `amount_paid_off_stripe`, no `payments`.
- `invoice_payment.paid.json`: the card invoice's payment.
- `customer.updated.json`.
- `invoice_payments.card.json`, `invoice_payments.out-of-band.json`: `GET /v1/invoice_payments?invoice=…`. The check
  is a `payment_record`; the out-of-band invoice also lists the canceled payment intent it was first sent with.
- `payment_intent.expanded.json`: the card payment's intent, `expand[]=latest_charge.balance_transaction`.

Derived, since neither happened in the sandbox:

- `charge.refunded.json`: the recorded charge (`GET /v1/charges/…`) with `amount_refunded` and `refunded` set, in an
  event envelope of the recorded events' version.
- `invoice.payment_failed.json`: the recorded card invoice before payment, after a failed automatic attempt: collected
  automatically, so no due date, and auto-advance on, with a next attempt.
