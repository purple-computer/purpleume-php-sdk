<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\RequestOptions;

final class RegionsApi
{
    /**
     * @param \Closure(Call): mixed $send
     *
     * @internal
     */
    public function __construct(private readonly \Closure $send)
    {
    }

    /**
     * Lists every region. The endpoint is public: the API key is not sent. Each region lists its
     * `edges`, which users normally connect through, and its `cores`.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?RequestOptions $options = null): array
    {
        return Result::data(($this->send)(new Call('GET', '/v1/regions', public: true, options: $options)), 'GET /v1/regions');
    }
}
