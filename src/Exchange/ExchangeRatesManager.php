<?php

namespace Rushing\Commerce\Exchange;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Manager;
use InvalidArgumentException;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\Drivers\FixedRates;
use Rushing\Commerce\Exchange\Drivers\SwapExchangeRates;
use Rushing\Commerce\Exchange\Drivers\TableRates;
use Rushing\Popcorn\Registries\Authorizer;
use Rushing\Popcorn\Registries\BasicRegistry;
use Rushing\Popcorn\Registries\Gated;
use Rushing\Popcorn\Registries\IsRegistry;
use Rushing\Popcorn\Registries\Key;
use Rushing\Popcorn\Registries\OnKeyDuplicate;
use Rushing\Popcorn\Registries\PopulationRequirement;
use Rushing\Popcorn\Registries\Registry;
use Rushing\Popcorn\Registries\RegistryKey;

/**
 * Resolves the exchange-rate driver from `commerce.exchange.driver` (default `fixed`) and is itself the
 * package's default {@see ExchangeRateSource}: `rate()` asks the selected driver. Built as
 * {@see \Rushing\Commerce\MoneyInManager} is (archetype e: `extends Manager`, a held
 * {@see BasicRegistry} for the keyspace, `register()` recording the key before `extend()`), so the
 * shipped drivers are enumerable and a host's `extend()` is visible.
 *
 * An entry is the factory, not the driver: listing the keys builds nothing. The config only selects
 * among registered drivers; it never registers one.
 *
 * @method ExchangeRateSource driver(?string $driver = null)
 */
#[IsRegistry(
    root: 'commerce.exchange.drivers',
    entryType: Closure::class,
    onKeyDuplicate: OnKeyDuplicate::Supersede,
    populationRequirement: PopulationRequirement::Optional,
    description: 'exchange-rate drivers (fixed · table · swap): where a currency conversion reads its rates, as the factories that build them. `commerce.exchange.driver` only SELECTS among registered drivers; a host adds its own feed with `extend()`, or binds its own ExchangeRateSource.',
    order: 60,
)]
class ExchangeRatesManager extends Manager implements ExchangeRateSource, Gated, Registry
{
    private BasicRegistry $sources;

    public function __construct(Container $container)
    {
        parent::__construct($container);

        $this->sources = BasicRegistry::for($this);

        $this->register('fixed', fn (): FixedRates => $this->createFixedDriver(), by: 'rushing/laravel-commerce');
        $this->register('table', fn (): TableRates => $this->createTableDriver(), by: 'rushing/laravel-commerce');
        $this->register('swap', fn (): SwapExchangeRates => $this->createSwapDriver(), by: 'rushing/laravel-commerce');
    }

    public function rate(string $from, string $to, ?CarbonImmutable $at = null): ?ExchangeRate
    {
        return $this->driver()->rate($from, $to, $at);
    }

    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('commerce.exchange.driver', 'fixed');
    }

    public function createFixedDriver(): FixedRates
    {
        return new FixedRates((array) $this->config->get('commerce.exchange.fixed', []));
    }

    public function createTableDriver(): TableRates
    {
        return new TableRates;
    }

    /** Throws ExchangeRateFeedFailed, naming florianv/swap, when that suggested package is not installed. */
    public function createSwapDriver(): SwapExchangeRates
    {
        return SwapExchangeRates::fromConfig((array) $this->config->get('commerce.exchange.swap', []), $this->container);
    }

    /**
     * Register a driver factory under `$key`, then hand the same closure to `Manager::extend()`.
     */
    public function register(RegistryKey|string $key, mixed $entry = null, ?string $by = null, ?string $ability = null): static
    {
        if (! $entry instanceof Closure) {
            throw new InvalidArgumentException(sprintf(
                'A `%s` entry must be a Closure building an exchange-rate source; got %s for `%s`.',
                self::class,
                get_debug_type($entry),
                (string) $key,
            ));
        }

        $this->sources->register($key, $entry, $by, $ability);

        $name = $this->driverName($key);

        parent::extend($name, $entry);

        // Supersede means supersede: a driver already built under this key is dropped, so the next
        // driver() call builds the replacement instead of returning the old instance.
        unset($this->drivers[$name]);

        return $this;
    }

    public function extend($driver, Closure $callback): static
    {
        return $this->register($driver, $callback);
    }

    public function has(RegistryKey|string $key): bool
    {
        return $this->sources->has($key);
    }

    public function resolve(RegistryKey|string $key): mixed
    {
        return $this->sources->resolve($key);
    }

    public function tryResolve(RegistryKey|string $key): mixed
    {
        return $this->sources->tryResolve($key);
    }

    public function matches(RegistryKey|string $key): array
    {
        return $this->sources->matches($key);
    }

    public function keys(): array
    {
        return $this->sources->keys();
    }

    public function unfiltered(): Registry
    {
        return $this->sources->unfiltered();
    }

    public function authorizeWith(?Authorizer $authorizer): static
    {
        $this->sources->authorizeWith($authorizer);

        return $this;
    }

    /** A registry key as the bare driver name `Manager` indexes by: one segment under the root. */
    private function driverName(RegistryKey|string $key): string
    {
        $segments = ($key instanceof RegistryKey ? $key : Key::parse($key))->segments();
        $root = $this->sources->declaration()->rootKey()->segments();

        if (array_slice($segments, 0, count($root)) === $root) {
            $segments = array_slice($segments, count($root));
        }

        if (count($segments) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'An exchange-rate driver key is one segment under `%s`. Got `%s`.',
                implode('.', $root),
                (string) $key,
            ));
        }

        return $segments[0];
    }
}
