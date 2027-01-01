<?php

namespace Rushing\Commerce\Exchange\Drivers;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Exchanger\Contract\ExchangeRate as SwapRate;
use Exchanger\Exception\ChainException;
use Exchanger\Exception\UnsupportedCurrencyPairException;
use Exchanger\Exception\UnsupportedDateException;
use Exchanger\Exception\UnsupportedExchangeQueryException;
use Illuminate\Contracts\Container\Container;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Exceptions\ExchangeRateFeedFailed;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Throwable;

/**
 * The `swap` exchange-rate driver: rates fetched through florianv/swap, which reaches 30+ providers
 * (the European Central Bank, Open Exchange Rates and more), with its own chain fallback and an
 * optional cache. florianv/swap is suggested, not required: building this driver without it throws
 * {@see ExchangeRateFeedFailed::swapNotInstalled()}.
 *
 * Configured under `commerce.exchange.swap`: `providers` is swap's service names to their options, in
 * fallback order, as `Swap\Builder::add()` takes them; `options` is swap's query options (such as
 * `cache_ttl`); `cache` names a Laravel cache store to hand swap as its PSR-16 cache, or null for none.
 *
 * A rate is asked for as the latest when `$at` is null or falls on today (UTC) or later, and as the
 * historical rate for `$at`'s date otherwise. It comes back with the provider's date and the source
 * `swap:<provider>`, naming the provider in the chain that answered.
 *
 * Swap gives every rate as a float. The driver converts it exactly to the shortest decimal string
 * that reads back as the same float (what the provider printed, up to 17 significant digits), never
 * through PHP's `precision` setting, and refuses a float that is not finite and positive.
 *
 * Null when no provider supports the pair or date. A provider that fails for any other reason (the
 * network, a bad key) throws {@see ExchangeRateFeedFailed}, so an outage is never read as "no rate".
 */
class SwapExchangeRates implements ExchangeRateSource
{
    /** @param  object  $swap  a `Swap\Swap` */
    public function __construct(private readonly object $swap) {}

    /**
     * Build from `commerce.exchange.swap`. `$builderClass` is swap's builder, named as a string so this
     * package never needs swap to load.
     *
     * @param  array{providers?: array<string, array<mixed>>, options?: array<string, mixed>, cache?: string|null}  $config
     */
    public static function fromConfig(array $config, ?Container $container = null, string $builderClass = 'Swap\\Builder'): self
    {
        if (! class_exists($builderClass)) {
            throw ExchangeRateFeedFailed::swapNotInstalled();
        }

        $providers = $config['providers'] ?? [];

        if ($providers === []) {
            throw ExchangeRateFeedFailed::providers();
        }

        $builder = new $builderClass((array) ($config['options'] ?? []));

        foreach ($providers as $name => $options) {
            $builder->add((string) $name, (array) $options);
        }

        if (($config['cache'] ?? null) !== null && $container !== null) {
            $builder->useSimpleCache($container->make('cache')->store($config['cache']));
        }

        return new self($builder->build());
    }

    public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?ExchangeRate
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        $latest = $at === null || $at->utc()->startOfDay()->greaterThanOrEqualTo(CarbonImmutable::now('UTC')->startOfDay());

        try {
            /** @var SwapRate $rate */
            $rate = $latest
                ? $this->swap->latest("{$from}/{$to}")
                : $this->swap->historical("{$from}/{$to}", $at->utc()->toDateTimeImmutable());
        } catch (Throwable $e) {
            if (self::unsupported($e)) {
                return null;
            }

            throw ExchangeRateFeedFailed::fetch($from, $to, $e);
        }

        return new ExchangeRate(
            $from,
            $to,
            self::decimal($rate->getValue(), $from, $to, $rate->getProviderName()),
            CarbonImmutable::instance($rate->getDate())->utc(),
            'swap:'.$rate->getProviderName(),
        );
    }

    /**
     * The shortest decimal string that reads back as exactly `$value`: the fewest significant digits
     * (1 to 17) whose round trip gives the same float. Independent of the `precision` ini setting.
     */
    public static function decimal(float $value, string $from = '?', string $to = '?', string $provider = '?'): string
    {
        if (! is_finite($value) || $value <= 0.0) {
            throw ExchangeRateFeedFailed::value($from, $to, $value, $provider);
        }

        for ($digits = 0; $digits <= 16; $digits++) {
            $candidate = sprintf("%.{$digits}e", $value);

            if ((float) $candidate === $value) {
                break;
            }
        }

        // Trailing zeros trimmed from the plain string: the method for it is named differently across
        // the brick/math versions this package allows.
        $plain = (string) BigDecimal::of($candidate);

        return str_contains($plain, '.') ? rtrim(rtrim($plain, '0'), '.') : $plain;
    }

    /** No provider supported the pair or date: the chain's failures, if any, are all of that kind. */
    private static function unsupported(Throwable $e): bool
    {
        $unsupported = fn (Throwable $t): bool => $t instanceof UnsupportedCurrencyPairException
            || $t instanceof UnsupportedDateException
            || $t instanceof UnsupportedExchangeQueryException;

        if ($e instanceof ChainException) {
            foreach ($e->getExceptions() as $inner) {
                if (! $unsupported($inner)) {
                    return false;
                }
            }

            return true;
        }

        return $unsupported($e);
    }
}
