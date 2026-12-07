<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Page;
use Purpleume\RequestOptions;

final class RoomsApi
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
     * One page of active rooms.
     *
     * @param string|null $region region of the rooms; the project's default region when omitted
     * @param int|null    $limit  page size, 1 to 200; default 50
     */
    public function list(?string $region = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): Page
    {
        return Page::fromResponse(($this->send)(new Call('GET', '/v1/rooms', ['region' => $region, 'cursor' => $cursor, 'limit' => $limit], options: $options)), 'GET /v1/rooms');
    }

    /**
     * Every active room, fetching pages as needed: `foreach ($client->rooms->listAll() as $room)`.
     *
     * @return \Generator<int, array<string, mixed>, mixed, void>
     */
    public function listAll(?string $region = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): \Generator
    {
        return Paginator::all($cursor, fn (?string $c): Page => $this->list($region, $c, $limit, $options));
    }

    /**
     * An active room. Throws an ApiException with code `not_found` when the room is not active.
     *
     * @return array<string, mixed>
     */
    public function get(string $room, ?string $region = null, ?RequestOptions $options = null): array
    {
        $path = Paths::room($room);

        return Result::object(($this->send)(new Call('GET', $path, ['region' => $region], options: $options)), "GET {$path}");
    }

    /**
     * Disconnects every participant. The room can be re-created by joining again.
     */
    public function close(string $room, ?string $region = null, ?RequestOptions $options = null): void
    {
        ($this->send)(new Call('DELETE', Paths::room($room), ['region' => $region], goneIsDone: true, options: $options));
    }

    /**
     * Sends a small message to the participants who have messages open. They receive it without
     * a sender. It is not stored: nobody gets it later.
     *
     * Throws an ApiException with code `not_found` when the room is not open or none of the
     * identities in `to` is in it. After `unavailable` or a network error the message may have
     * been delivered, so it is not sent again automatically.
     *
     * @param array<string, mixed> $request `payload` and the optional `topic` and `to` (a list of identities)
     */
    public function sendMessage(string $room, array $request, ?string $region = null, ?RequestOptions $options = null): void
    {
        ($this->send)(new Call('POST', Paths::room($room) . '/messages', ['region' => $region], body: $request, options: $options));
    }
}
