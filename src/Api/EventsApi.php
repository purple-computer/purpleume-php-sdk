<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Page;
use Purpleume\RequestOptions;

final class EventsApi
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
     * One page of recent events (kept 30 days), oldest first. Use it to recover events a webhook
     * endpoint missed.
     *
     * @param string|null                    $type  one of EVENT_TYPES
     * @param \DateTimeInterface|string|null $since only events created at or after this time (a date or RFC 3339 text)
     */
    public function list(?string $type = null, \DateTimeInterface|string|null $since = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): Page
    {
        return Page::fromResponse(($this->send)(new Call('GET', '/v1/events', ['type' => $type, 'since' => Paths::since($since), 'cursor' => $cursor, 'limit' => $limit], options: $options)), 'GET /v1/events');
    }

    /**
     * Every event that matches, fetching pages as needed.
     *
     * @return \Generator<int, array<string, mixed>, mixed, void>
     */
    public function listAll(?string $type = null, \DateTimeInterface|string|null $since = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): \Generator
    {
        return Paginator::all($cursor, fn (?string $c): Page => $this->list($type, $since, $c, $limit, $options));
    }
}
