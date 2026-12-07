<?php

declare(strict_types=1);

namespace Purpleume\Http;

use Purpleume\Exception\ConnectionException;

/**
 * The default Transport, on ext-curl. Redirects are never followed and only http and https
 * are allowed.
 */
final class CurlTransport implements Transport
{
    /**
     * @param array<int, mixed> $curlOptions extra options for curl_setopt_array (a proxy, a CA bundle).
     *                                       The options this class sets itself win.
     */
    public function __construct(private readonly array $curlOptions = [])
    {
    }

    public function send(Request $request): Response
    {
        $handle = curl_init();
        if ($handle === false) {
            throw new ConnectionException('network_error', "{$request->method} failed: curl_init failed");
        }
        $headers = [];
        $body = '';
        $tooLarge = false;
        $limit = $request->maxResponseBytes;
        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        // An empty Expect stops curl from waiting for "100 Continue" on a POST body.
        $headerLines[] = 'Expect:';
        if ($request->body === null && ($request->method === 'POST' || $request->method === 'PATCH')) {
            $headerLines[] = 'Content-Length: 0';
        }

        $options = $this->curlOptions;
        $own = [
            \CURLOPT_URL => $request->url,
            \CURLOPT_CUSTOMREQUEST => $request->method,
            \CURLOPT_HTTPHEADER => $headerLines,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
            \CURLOPT_TIMEOUT_MS => $request->timeoutMs,
            \CURLOPT_NOSIGNAL => true,
            \CURLOPT_RETURNTRANSFER => false,
            \CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$headers, &$tooLarge, $limit): int {
                $trimmed = rtrim($line, "\r\n");
                if (str_starts_with($trimmed, 'HTTP/')) {
                    // A new response (after 100 Continue): forget the headers of the previous one.
                    $headers = [];
                } elseif (($colon = strpos($trimmed, ':')) !== false) {
                    $name = strtolower(trim(substr($trimmed, 0, $colon)));
                    $value = trim(substr($trimmed, $colon + 1));
                    $headers[$name] = $value;
                    if ($name === 'content-length' && ctype_digit($value) && (int) $value > $limit) {
                        $tooLarge = true;

                        return 0; // abort the transfer
                    }
                }

                return \strlen($line);
            },
            \CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$body, &$tooLarge, $limit): int {
                if (\strlen($body) + \strlen($chunk) > $limit) {
                    $tooLarge = true;

                    return 0; // abort the transfer
                }
                $body .= $chunk;

                return \strlen($chunk);
            },
        ];
        if ($request->body !== null) {
            $own[\CURLOPT_POSTFIELDS] = $request->body;
        } elseif ($request->method === 'GET') {
            $own[\CURLOPT_HTTPGET] = true;
        }
        foreach ($own as $option => $value) {
            $options[$option] = $value;
        }
        curl_setopt_array($handle, $options);

        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        curl_close($handle);

        if ($tooLarge && $status > 0) {
            /** @var array<string, string> $headers */
            return new Response($status, $headers, null);
        }
        if ($ok === false || $errno !== 0) {
            $path = (string) parse_url($request->url, \PHP_URL_PATH);
            if ($errno === \CURLE_OPERATION_TIMEDOUT) {
                throw new ConnectionException('timeout', "{$request->method} {$path} timed out after {$request->timeoutMs} ms.");
            }
            // curl's message names the host and the failure, never the request headers.
            throw new ConnectionException('network_error', "{$request->method} {$path} failed: {$error} (curl {$errno})");
        }

        /** @var array<string, string> $headers */
        return new Response($status, $headers, $body);
    }
}
