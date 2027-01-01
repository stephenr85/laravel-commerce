<?php

namespace Rushing\Commerce\Exchange\Drivers;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Rushing\Commerce\Exceptions\ExchangeRateFeedFailed;
use Throwable;

/**
 * The PSR-18 client the `swap` driver hands to swap, wrapping the host's. Swap's services read a
 * response's body without its status, and some read an empty body as "no rate for that date" (the
 * European Central Bank does), so a provider outage could pass for no rate. This client throws
 * {@see ExchangeRateFeedFailed} first, for a status outside 2xx, an empty body or a transport error,
 * and names the request without its query string or credentials, where a provider key may sit.
 */
final class SwapHttpClient implements ClientInterface
{
    public function __construct(private readonly ClientInterface $inner) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        try {
            $response = $this->inner->sendRequest($request);
        } catch (Throwable $e) {
            throw ExchangeRateFeedFailed::transport($request, $e);
        }

        $status = $response->getStatusCode();

        if ($status < 200 || $status > 299) {
            throw ExchangeRateFeedFailed::http($request, "answered HTTP {$status}");
        }

        $body = (string) $response->getBody();
        $response->getBody()->isSeekable() && $response->getBody()->rewind();

        if (trim($body) === '') {
            throw ExchangeRateFeedFailed::http($request, 'answered with an empty body');
        }

        return $response;
    }
}
