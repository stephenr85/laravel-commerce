<?php

namespace Rushing\Commerce\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Rushing\Commerce\Contracts\ExchangeRateSource;
use Rushing\Commerce\Exceptions\ExchangeRateFeedFailed;
use Rushing\Commerce\Exchange\Data\ExchangeRate;
use Rushing\Commerce\Exchange\ExchangeRateRecorder;
use Rushing\Commerce\Exchange\ExchangeRatesManager;
use Throwable;

/**
 * Snapshots exchange rates into the `exchange_rates` table, which the `table` driver reads: each pair
 * is fetched through the configured source (or `--driver`) as of one instant, the start of the run,
 * and written with ExchangeRateRecorder as of that instant, with the source that gave it. A host
 * schedules it; the package schedules nothing.
 *
 * Every pair is tried. A pair the source has no rate for, answers for another pair, or fails or is
 * refused, is reported and writes nothing; the others are still written, and the command then exits
 * with failure. A source that cannot be built fails every pair. Pairs are checked before any is
 * fetched, so a mistyped pair writes nothing at all. Failures are printed redacted of URL query
 * strings and key parameters.
 */
class RecordExchangeRatesCommand extends Command
{
    protected $signature = 'commerce:exchange-rates:record
        {pairs* : Currency pairs to record, as EUR/USD}
        {--driver= : The exchange-rate driver to fetch through (defaults to commerce.exchange.driver)}';

    protected $description = 'Fetch exchange rates and record them into the exchange_rates table, as of one instant.';

    public function handle(ExchangeRateRecorder $recorder): int
    {
        $pairs = [];

        foreach ((array) $this->argument('pairs') as $pair) {
            if (! preg_match('/\A([A-Za-z]{3})\/([A-Za-z]{3})\z/', $pair, $m)) {
                $this->error("'{$pair}' is not a currency pair such as EUR/USD; nothing was recorded.");

                return self::INVALID;
            }

            $pairs[] = [strtoupper($m[1]), strtoupper($m[2])];
        }

        $asOf = CarbonImmutable::now('UTC');

        try {
            $source = $this->option('driver')
                ? $this->laravel->make(ExchangeRatesManager::class)->driver((string) $this->option('driver'))
                : $this->laravel->make(ExchangeRateSource::class);
        } catch (Throwable $e) {
            foreach ($pairs as [$from, $to]) {
                $this->error("{$from}/{$to}: the source could not be built: ".self::safe($e).'; nothing recorded.');
            }

            return $this->failed(count($pairs), count($pairs));
        }

        $failed = 0;

        foreach ($pairs as [$from, $to]) {
            try {
                $rate = $source->rate($from, $to, $asOf);

                if ($rate === null) {
                    $failed++;
                    $this->error("{$from}/{$to}: the source has no rate; nothing recorded.");

                    continue;
                }

                if (strtoupper($rate->from) !== $from || strtoupper($rate->to) !== $to) {
                    $failed++;
                    $this->error("{$from}/{$to}: the source answered for {$rate->from}/{$rate->to}; nothing recorded.");

                    continue;
                }

                $recorder->record(new ExchangeRate($from, $to, $rate->rate, $asOf, $rate->source));
                $this->line("{$from}/{$to}: {$rate->rate} from {$rate->source}, as of {$asOf->toIso8601ZuluString('microsecond')}.");
            } catch (Throwable $e) {
                $failed++;
                $this->error("{$from}/{$to}: ".self::safe($e).'; nothing recorded.');
            }
        }

        return $failed > 0 ? $this->failed($failed, count($pairs)) : self::SUCCESS;
    }

    private function failed(int $failed, int $of): int
    {
        $this->error("{$failed} of {$of} pairs were not recorded.");

        return self::FAILURE;
    }

    private static function safe(Throwable $e): string
    {
        return ExchangeRateFeedFailed::redact($e->getMessage());
    }
}
