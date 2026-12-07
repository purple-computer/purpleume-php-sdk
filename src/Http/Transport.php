<?php

declare(strict_types=1);

namespace Purpleume\Http;

use Purpleume\Exception\ConnectionException;

/**
 * Sends one HTTP request and returns the whole response. The default is CurlTransport; tests
 * and applications with special needs (a proxy, instrumentation) can pass their own to
 * PurpleumeClient.
 *
 * An implementation must not follow redirects, must stop reading a body larger than
 * `$request->maxResponseBytes` (and return it with `body` null), and must throw a
 * ConnectionException with code `timeout` or `network_error` when no response arrives.
 */
interface Transport
{
    /**
     * @throws ConnectionException
     */
    public function send(Request $request): Response;
}
