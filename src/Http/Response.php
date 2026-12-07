<?php

declare(strict_types=1);

namespace Purpleume\Http;

/**
 * One HTTP response, read whole.
 */
final class Response
{
    /**
     * @param array<string, string> $headers lower-case names; a repeated header keeps its last value
     * @param string|null           $body    null when the body was larger than the limit of the request
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        public readonly ?string $body = '',
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
