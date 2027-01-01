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
use Psr\Http\Client\ClientInterface;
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
 * fallback order, as `Swap\Builder::add()` takes them; `options` is swap's defaults for every query
 * (`cache_ttl`, `cache_key_prefix`); `query` is options sent with each query (`cache` false to skip
 * the cache, `cache_ttl`); `cache` names a Laravel cache store to hand swap as its PSR-16 cache, or
 * null for none; `http_client` names a container binding of a PSR-18 client, or null to discover one.
 * A cache always expires: with no `cache_ttl` it is {@see self::DEFAULT_CACHE_TTL} seconds, and a
 * `cache_ttl` that is not a positive number is refused, so a latest rate is never held for good.
 *
 * Swap is handed the client wrapped in {@see SwapHttpClient}, so a provider answering an HTTP error
 * or an empty body fails rather than being parsed as an answer without the rate.
 *
 * A rate is asked for as the latest when `$at` is null or falls on today (UTC) or later, and as the
 * historical rate for `$at`'s date otherwise. It comes back with the provider's date and the source
 * `swap:<provider>`, naming the provider in the chain that answered.
 *
 * Swap gives every rate as a float. The driver converts it exactly to the shortest decimal string
 * that reads back as the same float (what the provider printed, up to 17 significant digits), never
 * through PHP's `precision` setting, and refuses a float that is not finite and positive.
 *
 * Null when no provider supports the pair or date in a well-formed answer. A provider that fails for
 * any other reason (the network, an HTTP error, a bad key, a body it cannot parse) throws
 * {@see ExchangeRateFeedFailed}, so an outage is never read as "no rate".
 */
class SwapExchangeRates implements ExchangeRateSource
{
    public const DEFAULT_CACHE_TTL = 3600;

    /**
     * @param  object  $swap  a `Swap\Swap`
     * @param  array<string, mixed>  $query  options sent with every query
     */
    public function __construct(private readonly object $swap, private readonly array $query = []) {}

    /**
     * Build from `commerce.exchange.swap`. `$builderClass` is swap's builder, named as a string so this
     * package never needs swap to load.
     *
     * @param  array{providers?: array<string, array<mixed>>, options?: array<string, mixed>, query?: array<string, mixed>, cache?: string|null, http_client?: string|null}  $config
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

        $options = (array) ($config['options'] ?? []);
        $query = (array) ($config['query'] ?? []);
        $cache = $config['cache'] ?? null;

        if ($cache !== null) {
            foreach ([$options, $query] as $set) {
                if (array_key_exists('cache_ttl', $set) && ! (is_int($set['cache_ttl']) && $set['cache_ttl'] > 0)) {
                    throw ExchangeRateFeedFailed::cacheTtl();
                }
            }

            $options['cache_ttl'] ??= self::DEFAULT_CACHE_TTL;
        }

        $builder = new $builderClass($options);

        foreach ($providers as $name => $serviceOptions) {
            $builder->add((string) $name, (array) $serviceOptions);
        }

        $builder->useHttpClient(new SwapHttpClient(self::httpClient($config['http_client'] ?? null, $container)));

        if ($cache !== null && $container !== null) {
            $builder->useSimpleCache($container->make('cache')->store($cache));
        }

        return new self($builder->build(), $query);
    }

    private static function httpClient(?string $binding, ?Container $container): ClientInterface
    {
        if ($binding !== null && $container !== null) {
            return $container->make($binding);
        }

        // php-http/discovery comes with florianv/swap; named as a string so this package never needs it.
        return ('Http\Discovery\Psr18ClientDiscovery')::find();
    }

    public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?ExchangeRate
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        $latest = $at === null || $at->utc()->startOfDay()->greaterThanOrEqualTo(CarbonImmutable::now('UTC')->startOfDay());

        try {
            /** @var SwapRate $rate */
            $rate = $latest
                ? $this->swap->latest("{$from}/{$to}", $this->query)
                : $this->swap->historical("{$from}/{$to}", $at->utc()->toDateTimeImmutable(), $this->query);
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
     * The shortest decimal string that reads back as exactly `$value`, as PHP's own shortest round-trip
     * formatting gives it (`serialize_precision` -1, set for the call and restored), written out in
     * plain notation. Independent of the `precision` and `serialize_precision` ini settings.
     */
    public static function decimal(float $value, string $from = '?', string $to = '?', string $provider = '?'): string
    {
        if (! is_finite($value) || $value <= 0.0) {
            throw ExchangeRateFeedFailed::value($from, $to, $value, $provider);
        }

        $before = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');

        try {
            $candidate = (string) json_encode($value);
        } finally {
            ini_set('serialize_precision', (string) $before);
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
