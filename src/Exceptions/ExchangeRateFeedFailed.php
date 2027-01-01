<?php

namespace Rushing\Commerce\Exceptions;

use Exchanger\Exception\ChainException;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/**
 * An exchange-rate feed that could not answer (ADR-0005), as distinct from one that has no rate for
 * the pair, which is null. The `swap` driver throws it when florianv/swap is not installed or is
 * misconfigured, when a provider's HTTP answer is not a success with a body, when every provider it
 * asked failed for a reason other than not supporting the pair or date, and when a provider gives a
 * rate that is not a finite positive number.
 *
 * Its message is safe to print: a provider's failure is carried as text with URL query strings,
 * credentials and key parameters removed, and never as the previous exception, so a provider key in
 * a request URL (Open Exchange Rates' app_id, for one) reaches neither the console nor a log.
 */
class ExchangeRateFeedFailed extends RuntimeException
{
    public static function swapNotInstalled(): self
    {
        return new self(
            'The `swap` exchange-rate driver needs the florianv/swap package, which is not installed. '
            .'Run `composer require florianv/swap` (with a PSR-18 HTTP client, such as php-http/guzzle7-adapter), '
            .'or select another driver in commerce.exchange.driver.'
        );
    }

    public static function providers(): self
    {
        return new self('The `swap` exchange-rate driver names no provider: set commerce.exchange.swap.providers, such as [\'european_central_bank\' => []].');
    }

    public static function cacheTtl(): self
    {
        return new self('The `swap` exchange-rate driver caches only for a finite time: commerce.exchange.swap.options.cache_ttl (or query.cache_ttl) must be a positive number of seconds, or left out for the default.');
    }

    public static function fetch(string $from, string $to, Throwable $failure): self
    {
        $reasons = $failure instanceof ChainException ? $failure->getExceptions() : [$failure];
        $described = array_map(static fn (Throwable $e): string => self::describe($e), $reasons);

        return new self("The swap feed failed to fetch {$from}/{$to}: ".implode('; ', $described));
    }

    public static function http(RequestInterface $request, string $what): self
    {
        return new self(self::target($request).' '.$what);
    }

    public static function transport(RequestInterface $request, Throwable $e): self
    {
        return new self(self::target($request).' could not be reached: '.self::describe($e));
    }

    public static function value(string $from, string $to, float $value, string $provider): self
    {
        return new self("Swap provider {$provider} gave {$from} to {$to} as {$value}, which is not a finite positive rate.");
    }

    /** Text with every URL's credentials, query string and fragment removed, and key parameters masked. */
    public static function redact(string $text): string
    {
        $text = (string) preg_replace_callback(
            '~\b([a-z][a-z0-9+.\-]*://)(?:[^\s/@]+@)?([^\s?#"\'<>]*)(?:[?#][^\s"\'<>]*)?~i',
            static fn (array $m): string => $m[1].$m[2],
            $text,
        );

        return (string) preg_replace(
            '~\b(app_id|access_key|api_key|apikey|api-key|key|token|secret|password)=[^&\s"\'<>]+~i',
            '$1=[redacted]',
            $text,
        );
    }

    private static function describe(Throwable $e): string
    {
        return $e instanceof self ? $e->getMessage() : self::redact(class_basename($e).': '.$e->getMessage());
    }

    private static function target(RequestInterface $request): string
    {
        $uri = $request->getUri();

        return $request->getMethod().' '.$uri->getScheme().'://'.$uri->getHost().$uri->getPath();
    }
}
