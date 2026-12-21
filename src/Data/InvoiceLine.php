<?php

namespace Rushing\Commerce\Data;

use Schemastud\DataSchemas\Contracts\SchemaIdentity;
use Spatie\LaravelData\Data;

/**
 * One plain line on an Invoice: a description, a quantity, a unit price and an optional provider tax code, for work
 * that is priced rather than metered (hours, a fixed fee). Distinct from the {@see BillingLineItem} (a metered cost in
 * fractional USD) and from the checkout {@see LineItem} (whole quantities on an Order).
 *
 * The quantity may be fractional (1.5 hours) and is read to four decimal places. `amount` is the line's extended total
 * in whole minor units: quantity x unit price, rounded half away from zero, once, here. An Invoice of plain lines totals
 * the sum of their amounts, and a Bill's Invoice with plain lines added totals the Bill's own total plus them
 * ({@see Invoice::withLines()}), so no rounding happens after the line and the rail is given each `amount` as it stands.
 * A rail refuses an Invoice whose line `amount` is not this product, or whose total is not what its lines come to
 * ({@see Invoice::chargeableMeteredAmounts()}). Minor units are the currency's own: cents, or whole yen.
 */
class InvoiceLine extends Data implements SchemaIdentity
{
    /** Quantities are read to this many parts of one (four decimal places), so the arithmetic is on integers. */
    private const QUANTITY_SCALE = 10000;

    public function __construct(
        public string $description,
        public float $quantity,
        public Money $unitPrice,
        public Money $amount,
        // The provider's code for what the line is, for tax (Stripe: a product tax code, `txcd_…`). Null: the
        // provider's default.
        public ?string $taxCode = null,
    ) {}

    public static function for(string $description, Money $unitPrice, float $quantity = 1, ?string $taxCode = null): self
    {
        return new self(
            description: $description,
            quantity: $quantity,
            unitPrice: $unitPrice,
            amount: self::extend($unitPrice, $quantity),
            taxCode: $taxCode,
        );
    }

    /**
     * Quantity x unit price in whole minor units, exact: the quantity becomes an integer count of ten-thousandths, the
     * product is an integer, and the one division rounds half away from zero (1.5 x $0.33 = 49.5 cents -> 50 cents;
     * the same line as a credit is -50).
     */
    public static function extend(Money $unitPrice, float $quantity): Money
    {
        $product = (int) round($quantity * self::QUANTITY_SCALE) * $unitPrice->minorUnits;
        $minorUnits = intdiv(abs($product) * 2 + self::QUANTITY_SCALE, self::QUANTITY_SCALE * 2);

        return new Money($product < 0 ? -$minorUnits : $minorUnits, $unitPrice->currency);
    }

    public static function schemaName(): string
    {
        return 'commerce/invoice-line';
    }

    public static function schemaVersion(): int
    {
        return 1;
    }
}
