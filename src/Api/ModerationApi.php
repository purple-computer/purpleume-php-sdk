<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Exception\ValidationException;
use Purpleume\Page;
use Purpleume\RequestOptions;
use Purpleume\Token;

final class ModerationApi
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
     * @return array<string, mixed>
     */
    public function getSettings(?RequestOptions $options = null): array
    {
        return Result::object(($this->send)(new Call('GET', '/v1/moderation/settings', options: $options)), 'GET /v1/moderation/settings');
    }

    /**
     * Changes the fields that are set and returns the result.
     *
     * @param array<string, mixed> $patch `enabled`, `actions`, `thresholds`, `sources`, `failMode` ...
     *
     * @return array<string, mixed>
     */
    public function updateSettings(array $patch, ?RequestOptions $options = null): array
    {
        return Result::object(($this->send)(new Call('PATCH', '/v1/moderation/settings', body: Paths::objects($patch, ['actions', 'thresholds']), options: $options)), 'PATCH /v1/moderation/settings');
    }

    /**
     * One page of moderation incidents, newest first. Metadata only: purpleUMe does not store
     * video frames.
     */
    public function listIncidents(?string $region = null, ?string $room = null, \DateTimeInterface|string|null $since = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): Page
    {
        if ($room !== null && !Token::isValidRoom($room)) {
            throw new ValidationException('room', 'must be 1-128 characters of A-Z a-z 0-9 _ . : -');
        }

        return Page::fromResponse(($this->send)(new Call(
            'GET',
            '/v1/moderation/incidents',
            ['region' => $region, 'room' => $room, 'since' => Paths::since($since), 'cursor' => $cursor, 'limit' => $limit],
            options: $options,
        )), 'GET /v1/moderation/incidents');
    }

    /**
     * Every incident that matches, fetching pages as needed.
     *
     * @return \Generator<int, array<string, mixed>, mixed, void>
     */
    public function listAllIncidents(?string $region = null, ?string $room = null, \DateTimeInterface|string|null $since = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): \Generator
    {
        if ($room !== null && !Token::isValidRoom($room)) {
            throw new ValidationException('room', 'must be 1-128 characters of A-Z a-z 0-9 _ . : -');
        }

        return Paginator::all($cursor, fn (?string $c): Page => $this->listIncidents($region, $room, $since, $c, $limit, $options));
    }
}
