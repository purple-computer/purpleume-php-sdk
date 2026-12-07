<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Page;
use Purpleume\RequestOptions;

final class ParticipantsApi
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
     * One page of the participants of a room, earliest join first.
     *
     * @param int|null $limit page size, 1 to 500; default 100
     */
    public function list(string $room, ?string $region = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): Page
    {
        $path = Paths::room($room) . '/participants';

        return Page::fromResponse(($this->send)(new Call('GET', $path, ['region' => $region, 'cursor' => $cursor, 'limit' => $limit], options: $options)), "GET {$path}");
    }

    /**
     * Every participant of a room, fetching pages as needed.
     *
     * @return \Generator<int, array<string, mixed>, mixed, void>
     */
    public function listAll(string $room, ?string $region = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): \Generator
    {
        // Validated now, not on the first iteration.
        Paths::room($room);

        return Paginator::all($cursor, fn (?string $c): Page => $this->list($room, $region, $c, $limit, $options));
    }

    /**
     * Disconnects (kicks) a participant. With `ban: true` the identity cannot rejoin until its
     * current tokens expire.
     */
    public function remove(string $room, string $identity, ?string $region = null, bool $ban = false, ?RequestOptions $options = null): void
    {
        ($this->send)(new Call(
            'DELETE',
            Paths::participant($room, $identity),
            ['region' => $region, 'ban' => $ban ? true : null],
            // A 404 after an uncertain try means it did the kick, but not that a ban was
            // written: with ban the 404 is reported as it is.
            goneIsDone: !$ban,
            options: $options,
        ));
    }

    /**
     * Stops (`muted: true`) or resumes forwarding a participant's tracks.
     *
     * @param array<string, mixed> $request `muted` and the optional `sources`
     */
    public function mute(string $room, string $identity, array $request, ?string $region = null, ?RequestOptions $options = null): void
    {
        // Safe to repeat: it sets a state.
        ($this->send)(new Call('POST', Paths::participant($room, $identity) . '/mute', ['region' => $region], body: $request, safePost: true, options: $options));
    }
}
