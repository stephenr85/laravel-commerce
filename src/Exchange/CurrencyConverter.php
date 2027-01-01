<?php

namespace Rushing\Commerce\Exchange;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Data\Money;
use Rushing\Commerce\Exceptions\ExchangeRateUnavailable;
use Rushing\Commerce\Exchange\Data\ConvertedMoney;

/**
 * Converts Money into another currency over an {@see ExchangeRateSource}, at read time (ADR-0005:
 * a normalised amount is computed, never stored).
 *
 * The maths is decimal (brick/math), never float: the amount's minor units become major units by
 * the source currency's {@see Money::decimals()}, are multiplied by the rate, and become the target's
 * minor units, rounded half up once, at the end. When the source has only the inverse pair, the
 * amount is divided by that rate instead, with the same single rounding. With no rate either way it
 * throws {@see ExchangeRateUnavailable}, naming both currencies.
 */
class CurrencyConverter
{
    public function __construct(private readonly ExchangeRateSource $rates) {}

    public function convert(Money $money, string $to, ?CarbonImmutable $at = null): ConvertedMoney
    {
        $from = strtoupper($money->currency);
        $to = strtoupper($to);

        if ($from === $to) {
            return new ConvertedMoney($money, null);
        }

        $target = Money::zero($to);
        $amount = BigDecimal::of($money->minorUnits)
            ->withPointMovedLeft($money->decimals())
            ->withPointMovedRight($target->decimals());

        if ($direct = $this->rates->rate($from, $to, $at)) {
            $minor = $amount->multipliedBy(self::positive($direct->rate, $from, $to))
                ->toScale(0, RoundingMode::HalfUp);

            return new ConvertedMoney(Money::of($minor->toInt(), $to), $direct);
        }

        if ($inverse = $this->rates->rate($to, $from, $at)) {
            $minor = $amount->dividedBy(self::positive($inverse->rate, $to, $from), 0, RoundingMode::HalfUp);

            return new ConvertedMoney(Money::of($minor->toInt(), $to), $inverse);
        }

        throw ExchangeRateUnavailable::between($from, $to, $at);
    }

    private static function positive(string $rate, string $from, string $to): BigDecimal
    {
        $value = BigDecimal::of($rate);

        if (! $value->isPositive()) {
            throw new InvalidArgumentException("The exchange rate from {$from} to {$to} must be positive; got {$rate}.");
        }

        return $value;
    }
}
