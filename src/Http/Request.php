<?php

declare(strict_types=1);

namespace Purpleume\Http;

/**
 * One HTTP request of the REST client.
 */
final class Request
{
    /**
     * @param 'GET'|'POST'|'PATCH'|'DELETE' $method
     * @param array<string, string>         $headers          lower-case names
     * @param string|null                   $body             JSON, or null for no body
     * @param int                           $timeoutMs        time limit of this attempt
     * @param int                           $maxResponseBytes larger bodies are not read
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly ?string $body,
        public readonly int $timeoutMs,
        public readonly int $maxResponseBytes,
    ) {
    }

    /**
     * Hides the Authorization header from var_dump() and print_r().
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $headers = $this->headers;
        if (isset($headers['authorization'])) {
            $headers['authorization'] = '[redacted]';
        }

        return [
            'method' => $this->method,
            'url' => $this->url,
            'headers' => $headers,
            'body' => $this->body,
            'timeoutMs' => $this->timeoutMs,
            'maxResponseBytes' => $this->maxResponseBytes,
        ];
    }
}
