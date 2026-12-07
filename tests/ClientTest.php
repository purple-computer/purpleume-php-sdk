<?php

declare(strict_types=1);

namespace Purpleume\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Purpleume\Exception\ApiException;
use Purpleume\Exception\ConnectionException;
use Purpleume\Exception\ValidationException;
use Purpleume\Grants;
use Purpleume\Http\Response;
use Purpleume\Page;
use Purpleume\PurpleumeClient;
use Purpleume\RequestOptions;
use Purpleume\Tests\Support\FakeTransport;
use Purpleume\Tests\Support\Fixtures;
use Purpleume\Tests\Support\RecordingClient;
use Purpleume\Version;

use function Purpleume\isKnownApiErrorCode;

final class ClientTest extends TestCase
{
    private const ROOM = ['name' => 'standup', 'sid' => 'rm_1', 'region' => 'sjc', 'createdAt' => '2026-11-15T00:00:00Z', 'participantCount' => 2, 'moderation' => true];
    private const ENDPOINT = ['id' => 'wh_1', 'url' => 'https://example.com/h', 'events' => [], 'enabled' => true, 'createdAt' => '2026-11-15T00:00:00Z'];
    private const DELIVERY = ['id' => 'whd_1', 'eventId' => 'evt_1', 'eventType' => 'webhook.test', 'status' => 'pending', 'attempts' => 0, 'createdAt' => '2026-11-15T00:00:00Z'];
    private const EMPTY_PAGE = ['data' => [], 'nextCursor' => null];

    private static function client(FakeTransport $transport, int $maxRetries = 2, string $userAgent = ''): RecordingClient
    {
        return new RecordingClient(Fixtures::API_SECRET, baseUrl: 'https://api.example.com', maxRetries: $maxRetries, transport: $transport, userAgent: $userAgent);
    }

    private static function since(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-15T12:00:00Z');
    }

    /**
     * @return array<string, array{Response, \Closure(PurpleumeClient): mixed, string, mixed, mixed}>
     */
    public static function operations(): array
    {
        $none = new \stdClass(); // "not checked"
        $page = static fn (Page $p): array => ['data' => $p->data, 'nextCursor' => $p->nextCursor];

        return [
            'createToken' => [
                FakeTransport::json(201, ['token' => 'a.b.c', 'expiresAt' => '2026-11-15T01:00:00Z', 'region' => 'sjc', 'rtcUrl' => 'wss://sjc.rtc.purpleume.com/rtc']),
                static fn (PurpleumeClient $c): mixed => $c->tokens->create(['room' => 'standup', 'identity' => 'user-42', 'region' => 'sjc', 'name' => 'Aiko', 'metadata' => 'm', 'ttl' => 600, 'grants' => ['publish' => false, 'sources' => []], 'moderation' => true]),
                'POST /v1/tokens',
                '{"room":"standup","identity":"user-42","region":"sjc","name":"Aiko","metadata":"m","ttl":600,"grants":{"publish":false,"sources":[]},"moderation":true}',
                ['token' => 'a.b.c', 'expiresAt' => '2026-11-15T01:00:00Z', 'region' => 'sjc', 'rtcUrl' => 'wss://sjc.rtc.purpleume.com/rtc'],
            ],
            'createToken with maxResolution, moderationMode and a Grants object' => [
                FakeTransport::json(201, []),
                static fn (PurpleumeClient $c): mixed => $c->tokens->create(['room' => 'exam', 'identity' => 'u', 'maxResolution' => '1080p', 'moderationMode' => 'fixed', 'grants' => new Grants(subscribe: false)]),
                'POST /v1/tokens',
                '{"room":"exam","identity":"u","maxResolution":"1080p","moderationMode":"fixed","grants":{"subscribe":false}}',
                $none,
            ],
            'createToken leaves out null members and writes empty grants as an object' => [
                FakeTransport::json(201, []),
                static fn (PurpleumeClient $c): mixed => $c->tokens->create(['room' => 'r', 'identity' => 'u', 'region' => null, 'ttl' => null, 'grants' => []]),
                'POST /v1/tokens',
                '{"room":"r","identity":"u","grants":{}}',
                $none,
            ],
            'listRooms' => [
                FakeTransport::json(200, ['data' => [self::ROOM], 'nextCursor' => 'n1']),
                static fn (PurpleumeClient $c): mixed => $page($c->rooms->list(region: 'ams1', cursor: 'c 1', limit: 10)),
                'GET /v1/rooms?region=ams1&cursor=c+1&limit=10',
                null,
                ['data' => [self::ROOM], 'nextCursor' => 'n1'],
            ],
            'listRooms without parameters' => [
                FakeTransport::json(200, self::EMPTY_PAGE),
                static fn (PurpleumeClient $c): mixed => $page($c->rooms->list()),
                'GET /v1/rooms',
                null,
                self::EMPTY_PAGE,
            ],
            'getRoom' => [
                FakeTransport::json(200, self::ROOM),
                static fn (PurpleumeClient $c): mixed => $c->rooms->get('town.hall:2026-11_a'),
                'GET /v1/rooms/town.hall%3A2026-11_a',
                null,
                self::ROOM,
            ],
            'closeRoom' => [
                new Response(204),
                static function (PurpleumeClient $c): mixed { $c->rooms->close('standup', region: 'sjc'); return null; },
                'DELETE /v1/rooms/standup?region=sjc',
                null,
                null,
            ],
            'listParticipants' => [
                FakeTransport::json(200, ['data' => [['sid' => 'pa_1', 'identity' => 'user-42', 'joinedAt' => '2026-11-15T00:00:00Z', 'connection' => 'relay', 'tracks' => []]], 'nextCursor' => 'pc2']),
                static fn (PurpleumeClient $c): mixed => $page($c->participants->list('standup', region: 'sjc', cursor: 'pc1', limit: 500)),
                'GET /v1/rooms/standup/participants?region=sjc&cursor=pc1&limit=500',
                null,
                ['data' => [['sid' => 'pa_1', 'identity' => 'user-42', 'joinedAt' => '2026-11-15T00:00:00Z', 'connection' => 'relay', 'tracks' => []]], 'nextCursor' => 'pc2'],
            ],
            'listParticipants without parameters' => [
                FakeTransport::json(200, self::EMPTY_PAGE),
                static fn (PurpleumeClient $c): mixed => $page($c->participants->list('standup')),
                'GET /v1/rooms/standup/participants',
                null,
                self::EMPTY_PAGE,
            ],
            'removeParticipant' => [
                new Response(204),
                static function (PurpleumeClient $c): mixed { $c->participants->remove('standup', 'viewer:7@example.com'); return null; },
                'DELETE /v1/rooms/standup/participants/viewer%3A7%40example.com',
                null,
                null,
            ],
            'removeParticipant with ban' => [
                new Response(204),
                static function (PurpleumeClient $c): mixed { $c->participants->remove('standup', 'user-42', region: 'sjc', ban: true); return null; },
                'DELETE /v1/rooms/standup/participants/user-42?region=sjc&ban=true',
                null,
                null,
            ],
            'removeParticipant with ban: false sends no ban parameter' => [
                new Response(204),
                static function (PurpleumeClient $c): mixed { $c->participants->remove('standup', 'user-42', ban: false); return null; },
                'DELETE /v1/rooms/standup/participants/user-42',
                null,
                null,
            ],
            'sendMessage' => [
                new Response(204),
                static function (PurpleumeClient $c): mixed { $c->rooms->sendMessage('standup', ['payload' => '日本 "x"/', 'topic' => 'agent.state', 'to' => ['user-42']], region: 'sjc'); return null; },
                'POST /v1/rooms/standup/messages?region=sjc',
                '{"payload":"日本 \"x\"/","topic":"agent.state","to":["user-42"]}',
                null,
            ],
            'muteParticipant' => [
                new Response(204),
                static function (PurpleumeClient $c): mixed { $c->participants->mute('standup', 'user-42', ['muted' => true, 'sources' => ['microphone']], region: 'sjc'); return null; },
                'POST /v1/rooms/standup/participants/user-42/mute?region=sjc',
                '{"muted":true,"sources":["microphone"]}',
                null,
            ],
            'getUsage' => [
                FakeTransport::json(200, ['from' => '2026-11-01', 'to' => '2026-11-15', 'granularity' => 'month', 'data' => [], 'totals' => ['participantMinutes' => 0]]),
                static fn (PurpleumeClient $c): mixed => $c->usage->get(from: '2026-11-01', to: '2026-11-15', granularity: 'month', region: 'sjc'),
                'GET /v1/usage?from=2026-11-01&to=2026-11-15&granularity=month&region=sjc',
                null,
                ['from' => '2026-11-01', 'to' => '2026-11-15', 'granularity' => 'month', 'data' => [], 'totals' => ['participantMinutes' => 0]],
            ],
            'listWebhooks' => [
                FakeTransport::json(200, ['data' => [self::ENDPOINT]]),
                static fn (PurpleumeClient $c): mixed => $c->webhooks->list(),
                'GET /v1/webhooks',
                null,
                [self::ENDPOINT],
            ],
            'createWebhook' => [
                FakeTransport::json(201, self::ENDPOINT + ['secret' => 'whsec_x']),
                static fn (PurpleumeClient $c): mixed => $c->webhooks->create(['url' => 'https://example.com/h', 'events' => ['room.started', 'moderation.flagged'], 'description' => 'prod', 'enabled' => false]),
                'POST /v1/webhooks',
                '{"url":"https://example.com/h","events":["room.started","moderation.flagged"],"description":"prod","enabled":false}',
                self::ENDPOINT + ['secret' => 'whsec_x'],
            ],
            'getWebhook' => [
                FakeTransport::json(200, self::ENDPOINT),
                static fn (PurpleumeClient $c): mixed => $c->webhooks->get('wh_1'),
                'GET /v1/webhooks/wh_1',
                null,
                self::ENDPOINT,
            ],
            'updateWebhook' => [
                FakeTransport::json(200, self::ENDPOINT),
                static fn (PurpleumeClient $c): mixed => $c->webhooks->update('wh_1', ['events' => [], 'enabled' => true]),
                'PATCH /v1/webhooks/wh_1',
                '{"events":[],"enabled":true}',
                self::ENDPOINT,
            ],
            'deleteWebhook' => [
                new Response(204),
                static function (PurpleumeClient $c): mixed { $c->webhooks->delete('wh_1'); return null; },
                'DELETE /v1/webhooks/wh_1',
                null,
                null,
            ],
            'rotateWebhookSecret' => [
                FakeTransport::json(200, self::ENDPOINT + ['secret' => 'whsec_new']),
                static fn (PurpleumeClient $c): mixed => $c->webhooks->rotateSecret('wh_1'),
                'POST /v1/webhooks/wh_1/rotate-secret',
                null,
                self::ENDPOINT + ['secret' => 'whsec_new'],
            ],
            'testWebhook' => [
                FakeTransport::json(202, self::DELIVERY),
                static fn (PurpleumeClient $c): mixed => $c->webhooks->test('wh_1'),
                'POST /v1/webhooks/wh_1/test',
                null,
                self::DELIVERY,
            ],
            'listWebhookDeliveries' => [
                FakeTransport::json(200, ['data' => [self::DELIVERY], 'nextCursor' => null]),
                static fn (PurpleumeClient $c): mixed => $page($c->webhooks->listDeliveries('wh_1', status: 'failed', limit: 5)),
                'GET /v1/webhooks/wh_1/deliveries?status=failed&limit=5',
                null,
                ['data' => [self::DELIVERY], 'nextCursor' => null],
            ],
            'resendWebhookDelivery' => [
                FakeTransport::json(202, self::DELIVERY),
                static fn (PurpleumeClient $c): mixed => $c->webhooks->resendDelivery('wh_1', 'whd_1'),
                'POST /v1/webhooks/wh_1/deliveries/whd_1/resend',
                null,
                self::DELIVERY,
            ],
            'listEvents' => [
                FakeTransport::json(200, self::EMPTY_PAGE),
                static fn (PurpleumeClient $c): mixed => $page($c->events->list(type: 'participant.joined', since: self::since(), cursor: 'abc', limit: 200)),
                'GET /v1/events?type=participant.joined&since=2026-11-15T12%3A00%3A00.000Z&cursor=abc&limit=200',
                null,
                self::EMPTY_PAGE,
            ],
            'listEvents with since as text, and a date in another zone' => [
                FakeTransport::json(200, self::EMPTY_PAGE),
                static fn (PurpleumeClient $c): mixed => $page($c->events->list(since: '2026-11-15T12:00:00+09:00')),
                'GET /v1/events?since=2026-11-15T12%3A00%3A00%2B09%3A00',
                null,
                self::EMPTY_PAGE,
            ],
            'getModerationSettings' => [
                FakeTransport::json(200, ['enabled' => true, 'actions' => ['sexual' => 'block'], 'thresholds' => [], 'sources' => ['camera'], 'failMode' => 'open']),
                static fn (PurpleumeClient $c): mixed => $c->moderation->getSettings(),
                'GET /v1/moderation/settings',
                null,
                ['enabled' => true, 'actions' => ['sexual' => 'block'], 'thresholds' => [], 'sources' => ['camera'], 'failMode' => 'open'],
            ],
            'updateModerationSettings' => [
                FakeTransport::json(200, []),
                static fn (PurpleumeClient $c): mixed => $c->moderation->updateSettings(['enabled' => true, 'actions' => ['violence' => 'disconnect'], 'thresholds' => ['violence' => 0.75], 'sources' => ['camera'], 'failMode' => 'closed']),
                'PATCH /v1/moderation/settings',
                '{"enabled":true,"actions":{"violence":"disconnect"},"thresholds":{"violence":0.75},"sources":["camera"],"failMode":"closed"}',
                [],
            ],
            'listModerationIncidents' => [
                FakeTransport::json(200, self::EMPTY_PAGE),
                static fn (PurpleumeClient $c): mixed => $page($c->moderation->listIncidents(region: 'ams', room: 'standup', since: new \DateTimeImmutable('2026-11-15T21:00:00+09:00'), limit: 1)),
                'GET /v1/moderation/incidents?region=ams&room=standup&since=2026-11-15T12%3A00%3A00.000Z&limit=1',
                null,
                self::EMPTY_PAGE,
            ],
        ];
    }

    /**
     * @param \Closure(PurpleumeClient): mixed $run
     */
    #[DataProvider('operations')]
    public function testOperation(Response $reply, \Closure $run, string $want, ?string $body, mixed $result): void
    {
        $transport = new FakeTransport($reply);
        $got = $run(self::client($transport));
        self::assertCount(1, $transport->requests);
        $r = $transport->requests[0];
        self::assertSame($want, $transport->line(0));
        self::assertSame('Bearer ' . Fixtures::API_SECRET, $r->headers['authorization'] ?? null);
        self::assertSame('application/json', $r->headers['accept']);
        self::assertSame('purpleume-php/' . Version::VERSION, $r->headers['user-agent']);
        self::assertSame($body, $r->body);
        self::assertSame($body === null ? null : 'application/json', $r->headers['content-type'] ?? null);
        if (!$result instanceof \stdClass) {
            self::assertSame($result, $got);
        }
    }

    public function testCoversEveryOperationIdOfTheApiDocument(): void
    {
        $spec = Fixtures::repoFile('api/openapi.yaml');
        if ($spec === null) {
            self::markTestSkipped('api/openapi.yaml is not here');
        }
        preg_match_all('/^\s+operationId: (\w+)\r?$/m', (string) file_get_contents($spec), $m);
        $ids = array_values(array_diff($m[1], ['receiveEvent', 'listRegions']));
        self::assertGreaterThanOrEqual(21, \count($ids));
        $tested = [];
        foreach (array_keys(self::operations()) as $name) {
            $tested[explode(' ', $name)[0]] = true;
        }
        self::assertSame([], array_values(array_filter($ids, static fn (string $id): bool => !isset($tested[$id]))));
    }

    public function testVersionAndComposerJson(): void
    {
        self::assertMatchesRegularExpression('/^[0-9]+\.[0-9]+\.[0-9]+(-[a-z]+\.[0-9]+)?$/D', Version::VERSION);
        $composer = Fixtures::readJson(\dirname(__DIR__) . '/composer.json');
        // Zero runtime dependencies beyond PHP and its extensions is part of the contract.
        self::assertIsArray($composer['require']);
        self::assertSame(['php', 'ext-curl', 'ext-json', 'ext-sodium'], array_keys($composer['require']));
        self::assertSame('purpleume/purpleume', $composer['name']);
        self::assertSame('Apache-2.0', $composer['license']);
    }

    public function testDoesNotSendTheSecretToThePublicRegionsEndpoint(): void
    {
        $regions = [['id' => 'sjc', 'name' => 'Fremont', 'status' => 'available', 'rtcUrl' => 'wss://sjc.rtc.purpleume.com/rtc', 'pingUrl' => 'https://sjc.rtc.purpleume.com/ping', 'moderation' => ['mode' => 'local']]];
        $transport = new FakeTransport(FakeTransport::json(200, ['data' => $regions]));
        self::assertSame($regions, self::client($transport)->regions->list());
        self::assertSame('GET /v1/regions', $transport->line(0));
        self::assertArrayNotHasKey('authorization', $transport->requests[0]->headers);
    }

    public function testValidatesPathParametersBeforeSendingAnything(): void
    {
        $transport = new FakeTransport(new Response(204));
        $client = self::client($transport);
        $calls = [
            static function () use ($client): void { $client->rooms->close('a/b'); },
            static function () use ($client): void { $client->rooms->close('..%2f'); },
            static function () use ($client): void { $client->rooms->get(''); },
            static function () use ($client): void { $client->participants->remove('standup', 'user 42'); },
            static function () use ($client): void { $client->participants->mute('standup', 'u?ban=true', ['muted' => true]); },
            static function () use ($client): void { $client->participants->listAll('a b'); },
            static function () use ($client): void { $client->webhooks->delete(''); },
            static function () use ($client): void { $client->webhooks->get(str_repeat('w', 129)); },
            static function () use ($client): void { $client->webhooks->resendDelivery('wh_1', ''); },
            static function () use ($client): void { $client->usage->get(from: '2026-11-01', to: ''); },
            static function () use ($client): void { $client->moderation->listIncidents(room: 'a b'); },
            static function () use ($client): void { $client->moderation->listAllIncidents(room: 'a b'); },
            static function () use ($client): void { $client->rooms->sendMessage('standup', ['payload' => "\xff"]); },
        ];
        foreach ($calls as $i => $call) {
            try {
                $call();
                self::fail("call {$i} was not rejected");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertCount(0, $transport->requests);
        // An id with reserved characters is escaped, not interpreted.
        $client->webhooks->delete('wh/../x?y');
        self::assertSame('https://api.example.com/v1/webhooks/wh%2F..%2Fx%3Fy', $transport->requests[0]->url);
    }

    public function testSupportsABaseUrlWithAPathPrefixAndAUserAgentSuffix(): void
    {
        $transport = new FakeTransport(FakeTransport::json(200, ['data' => []]));
        $client = new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'http://127.0.0.1:8080/proxy/', transport: $transport, userAgent: 'my-app/1.2');
        $client->webhooks->list();
        self::assertSame('http://127.0.0.1:8080/proxy/v1/webhooks', $transport->requests[0]->url);
        self::assertSame('purpleume-php/' . Version::VERSION . ' my-app/1.2', $transport->requests[0]->headers['user-agent']);
        self::assertSame(Fixtures::KEY_ID, $client->keyId);
        self::assertSame('http://127.0.0.1:8080/proxy', $client->baseUrl);
    }

    public function testValidatesClientOptions(): void
    {
        $bad = [
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'http://api.example.com'),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'ftp://api.example.com'),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, baseUrl: '/v1'),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'https://api.example.com?x=1'),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'https://api.example.com/#x'),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'https://user:pw@api.example.com'),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'http://127.0.0.1.example.com'),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, timeoutMs: 0),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, timeoutMs: -1),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, maxRetries: -1),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, maxRetries: 11),
            static fn () => new PurpleumeClient(Fixtures::API_SECRET, userAgent: "x
Injected: 1"),
        ];
        foreach ($bad as $i => $make) {
            try {
                $make();
                self::fail("option set {$i} was accepted");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $good = [
            new PurpleumeClient(Fixtures::API_SECRET),
            new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'https://api.example.com/'),
            new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'http://127.0.0.1:8080'),
            new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'http://localhost:8080'),
            new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'http://[::1]:8080'),
            new PurpleumeClient(Fixtures::API_SECRET, baseUrl: 'http://api.internal:8080', allowInsecureHttp: true),
            new PurpleumeClient(Fixtures::API_SECRET, maxRetries: 0, timeoutMs: 1),
        ];
        self::assertSame(['https://api.example.com', 'http://127.0.0.1:8080', 'http://[::1]:8080'], [$good[1]->baseUrl, $good[2]->baseUrl, $good[4]->baseUrl]);
        self::assertSame('https://api.purpleume.com', (new PurpleumeClient(Fixtures::API_SECRET))->baseUrl);
    }

    public function testListAllFollowsNextCursorAcrossPagesIncludingAnEmptyOne(): void
    {
        $transport = new FakeTransport(
            FakeTransport::json(200, ['data' => [['name' => 'a'], ['name' => 'b']], 'nextCursor' => 'c2']),
            FakeTransport::json(200, ['data' => [], 'nextCursor' => 'c3']),
            FakeTransport::json(200, ['data' => [['name' => 'c']], 'nextCursor' => null]),
        );
        $names = [];
        foreach (self::client($transport)->rooms->listAll(region: 'sjc', limit: 2) as $room) {
            $names[] = $room['name'];
        }
        self::assertSame(['a', 'b', 'c'], $names);
        self::assertSame(['GET /v1/rooms?region=sjc&limit=2', 'GET /v1/rooms?region=sjc&cursor=c2&limit=2', 'GET /v1/rooms?region=sjc&cursor=c3&limit=2'], [$transport->line(0), $transport->line(1), $transport->line(2)]);
    }

    public function testListAllIsLazyAndStopsWhenTheLoopIsLeft(): void
    {
        $transport = new FakeTransport(FakeTransport::json(200, ['data' => [['identity' => 'a'], ['identity' => 'b']], 'nextCursor' => 'next']));
        $all = self::client($transport)->participants->listAll('standup');
        self::assertCount(0, $transport->requests);
        foreach ($all as $p) {
            self::assertSame('a', $p['identity']);
            break;
        }
        self::assertCount(1, $transport->requests);
        self::assertSame('GET /v1/rooms/standup/participants', $transport->line(0));
    }

    public function testEndsOnACursorThatDoesNotAdvanceOrComesBack(): void
    {
        $same = new FakeTransport(FakeTransport::json(200, ['data' => [['id' => 'x']], 'nextCursor' => 'same']));
        self::assertCount(2, iterator_to_array(self::client($same)->events->listAll(cursor: 'start'), false));
        self::assertCount(2, $same->requests);

        $loop = new FakeTransport(
            FakeTransport::json(200, ['data' => [['id' => 1]], 'nextCursor' => 'A']),
            FakeTransport::json(200, ['data' => [['id' => 2]], 'nextCursor' => 'B']),
            FakeTransport::json(200, ['data' => [['id' => 3]], 'nextCursor' => 'A']),
        );
        self::assertCount(3, iterator_to_array(self::client($loop)->webhooks->listAllDeliveries('wh_1'), false));
        self::assertCount(3, $loop->requests);

        $given = new FakeTransport(FakeTransport::json(200, ['data' => [], 'nextCursor' => 'A']));
        self::assertCount(0, iterator_to_array(self::client($given)->moderation->listAllIncidents(cursor: 'A'), false));
        self::assertCount(1, $given->requests);
    }

    public function testThrowsAnErrorMetMidWayAfterTheItemsBeforeIt(): void
    {
        $transport = new FakeTransport(
            FakeTransport::json(200, ['data' => [['name' => 'a']], 'nextCursor' => 'c2']),
            FakeTransport::json(403, FakeTransport::errorBody('forbidden', 'no')),
        );
        $seen = [];
        try {
            foreach (self::client($transport)->rooms->listAll() as $room) {
                $seen[] = $room['name'];
            }
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame('forbidden', $e->errorCode);
        }
        self::assertSame(['a'], $seen);
    }

    public function testTurnsTheErrorEnvelopeIntoAnApiException(): void
    {
        $transport = new FakeTransport(FakeTransport::json(404, FakeTransport::errorBody('not_found', 'Room not found.'), ['X-Request-Id' => 'req_header']));
        try {
            self::client($transport)->rooms->get('standup');
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame('not_found', $e->errorCode);
            self::assertSame(404, $e->status);
            self::assertSame('Room not found.', $e->getMessage());
            self::assertSame('req_01', $e->requestId);
            self::assertNull($e->retryAfter);
            self::assertTrue(isKnownApiErrorCode($e->errorCode));
        }
    }

    public function testMapsWebhookDisabledAndPassesAnUnknownCodeThrough(): void
    {
        $transport = new FakeTransport(
            FakeTransport::json(409, FakeTransport::errorBody('webhook_disabled', 'disabled')),
            FakeTransport::json(422, FakeTransport::errorBody('brand_new_code', 'new')),
        );
        $client = self::client($transport);
        foreach ([['webhook_disabled', 409, true], ['brand_new_code', 422, false]] as [$code, $status, $known]) {
            try {
                $client->webhooks->test('wh_1');
                self::fail('no error');
            } catch (ApiException $e) {
                self::assertSame([$code, $status, $known], [$e->errorCode, $e->status, isKnownApiErrorCode($e->errorCode)]);
            }
        }
        self::assertCount(2, $transport->requests);
    }

    public function testCopesWithResponsesThatAreNotTheEnvelope(): void
    {
        $cases = [
            [new Response(400, [], 'Bad Request'), 'invalid_request', 'HTTP 400', null],
            [new Response(401, ['x-request-id' => 'req_x'], ''), 'unauthorized', 'HTTP 401', 'req_x'],
            [new Response(403, [], '{"error":"nope"}'), 'forbidden', 'HTTP 403', null],
            [new Response(418, [], '{"error":{"code":""}}'), 'unknown', 'HTTP 418', null],
            [new Response(302, ['location' => 'https://evil.example/'], ''), 'unknown', 'HTTP 302', null],
            [new Response(502, [], '<html>bad gateway</html>'), 'internal', 'HTTP 502', null],
        ];
        foreach ($cases as [$reply, $code, $message, $requestId]) {
            $transport = new FakeTransport($reply);
            try {
                self::client($transport, maxRetries: 0)->rooms->list();
                self::fail('no error');
            } catch (ApiException $e) {
                self::assertSame([$code, $message, $reply->status, $requestId], [$e->errorCode, $e->getMessage(), $e->status, $e->requestId]);
            }
        }
        // A redirect is never followed or retried.
        $redirect = new FakeTransport(new Response(307, ['location' => 'https://api.example.com/v2/rooms'], ''));
        try {
            self::client($redirect)->rooms->list();
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame(307, $e->status);
        }
        self::assertCount(1, $redirect->requests);
    }

    public function testUnreadableSuccessfulResponsesAreInvalidResponse(): void
    {
        foreach ([new Response(200, ['x-request-id' => 'req_9'], 'not json'), new Response(200, ['x-request-id' => 'req_9'], null), new Response(500, ['x-request-id' => 'req_9'], null)] as $reply) {
            $transport = new FakeTransport($reply);
            try {
                self::client($transport)->rooms->list();
                self::fail('no error');
            } catch (ApiException $e) {
                self::assertSame(['invalid_response', $reply->status, 'req_9'], [$e->errorCode, $e->status, $e->requestId]);
            }
            // Not retried: the same request would get the same answer.
            self::assertCount(1, $transport->requests);
        }
        // A 2xx that is JSON but not the expected shape.
        $transport = new FakeTransport(FakeTransport::json(200, ['data' => 'x']));
        try {
            self::client($transport)->rooms->list();
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame('invalid_response', $e->errorCode);
        }
    }

    public function testNeverRetriesA4xx(): void
    {
        $transport = new FakeTransport(FakeTransport::json(400, FakeTransport::errorBody('invalid_request', 'bad')));
        $client = self::client($transport);
        try {
            $client->rooms->list();
            self::fail('no error');
        } catch (ApiException) {
            self::assertCount(1, $transport->requests);
            self::assertSame([], $client->waits);
        }
    }

    public function testWaitsExactlyRetryAfterOn429ForAnyMethod(): void
    {
        $transport = new FakeTransport(
            FakeTransport::json(429, FakeTransport::errorBody('rate_limited', 'slow down'), ['Retry-After' => '2']),
            FakeTransport::json(201, self::ENDPOINT + ['secret' => 'whsec_x']),
        );
        $client = self::client($transport);
        $client->webhooks->create(['url' => 'https://example.com/h']);
        self::assertCount(2, $transport->requests);
        self::assertSame([2000], $client->waits);
    }

    public function testGivesUpAfterMaxRetriesAndReportsCodeStatusRequestIdAndRetryAfter(): void
    {
        $transport = new FakeTransport(FakeTransport::json(429, FakeTransport::errorBody('rate_limited', 'slow down', ['retryAfter' => 1]), ['Retry-After' => '1']));
        $client = self::client($transport);
        try {
            $client->rooms->list();
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame(['rate_limited', 429, 'req_01', 1], [$e->errorCode, $e->status, $e->requestId, $e->retryAfter]);
        }
        self::assertCount(3, $transport->requests);
        self::assertSame([1000, 1000], $client->waits);
    }

    public function testFallsBackToTheBodyRetryAfterThenToBackoff(): void
    {
        $transport = new FakeTransport(
            FakeTransport::json(429, FakeTransport::errorBody('rate_limited', 'x', ['retryAfter' => 3])),
            FakeTransport::json(429, FakeTransport::errorBody('rate_limited', 'x')),
            FakeTransport::json(200, self::EMPTY_PAGE),
        );
        $client = self::client($transport);
        $client->rooms->list();
        self::assertSame(3000, $client->waits[0]);
        self::assertGreaterThanOrEqual(500, $client->waits[1]);
        self::assertLessThanOrEqual(1000, $client->waits[1]);
    }

    public function testDoesNotSleepThroughARetryAfterLongerThanAMinute(): void
    {
        $transport = new FakeTransport(FakeTransport::json(429, FakeTransport::errorBody('rate_limited', 'x'), ['Retry-After' => '61']));
        $client = self::client($transport);
        try {
            $client->rooms->list();
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame(61, $e->retryAfter);
        }
        self::assertCount(1, $transport->requests);
        self::assertSame([], $client->waits);
    }

    public function testAcceptsRetryAfterAsAnHttpDate(): void
    {
        $date = gmdate('D, d M Y H:i:s \G\M\T', time() + 5);
        $transport = new FakeTransport(FakeTransport::json(429, '', ['Retry-After' => $date]), FakeTransport::json(200, self::EMPTY_PAGE));
        $client = self::client($transport);
        $client->rooms->list();
        self::assertCount(1, $client->waits);
        self::assertGreaterThanOrEqual(4000, $client->waits[0]);
        self::assertLessThanOrEqual(6000, $client->waits[0]);
        // A date in the past means "now": the backoff applies.
        $past = new FakeTransport(FakeTransport::json(429, '', ['Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT']), FakeTransport::json(200, self::EMPTY_PAGE));
        $client = self::client($past);
        $client->rooms->list();
        self::assertLessThanOrEqual(500, $client->waits[0]);
    }

    public function testHonoursMaxRetriesZeroOnTheClientAndPerCall(): void
    {
        $reply = FakeTransport::json(503, FakeTransport::errorBody('unavailable', 'x'));
        $a = new FakeTransport($reply);
        try {
            self::client($a, maxRetries: 0)->rooms->list();
        } catch (ApiException) {
        }
        self::assertCount(1, $a->requests);
        $b = new FakeTransport($reply);
        try {
            self::client($b)->rooms->list(options: new RequestOptions(maxRetries: 0));
        } catch (ApiException) {
        }
        self::assertCount(1, $b->requests);
        $c = new FakeTransport($reply);
        try {
            self::client($c, maxRetries: 0)->rooms->list(options: new RequestOptions(maxRetries: 3, timeoutMs: 1234));
        } catch (ApiException) {
        }
        self::assertCount(4, $c->requests);
        self::assertSame(1234, $c->requests[0]->timeoutMs);
    }

    public function testValidatesMaxRetriesAndTimeoutMsGivenPerCallBeforeSending(): void
    {
        $transport = new FakeTransport(FakeTransport::json(200, self::EMPTY_PAGE));
        $client = self::client($transport);
        foreach ([new RequestOptions(maxRetries: 11), new RequestOptions(maxRetries: -1), new RequestOptions(timeoutMs: 0)] as $options) {
            try {
                $client->rooms->list(options: $options);
                self::fail('accepted');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertCount(0, $transport->requests);
    }

    /**
     * @return array<string, array{\Closure(PurpleumeClient): mixed, int}>
     */
    public static function fiveHundreds(): array
    {
        return [
            'GET rooms.list' => [static fn (PurpleumeClient $c): mixed => $c->rooms->list(), 3],
            'DELETE rooms.close' => [static function (PurpleumeClient $c): mixed { $c->rooms->close('standup'); return null; }, 3],
            'PATCH webhooks.update' => [static fn (PurpleumeClient $c): mixed => $c->webhooks->update('wh_1', ['enabled' => true]), 3],
            'POST tokens.create (safe)' => [static fn (PurpleumeClient $c): mixed => $c->tokens->create(['room' => 'r', 'identity' => 'u']), 3],
            'POST participants.mute (safe)' => [static function (PurpleumeClient $c): mixed { $c->participants->mute('r', 'u', ['muted' => true]); return null; }, 3],
            'POST webhooks.create' => [static fn (PurpleumeClient $c): mixed => $c->webhooks->create(['url' => 'https://example.com/h']), 1],
            'POST webhooks.rotateSecret' => [static fn (PurpleumeClient $c): mixed => $c->webhooks->rotateSecret('wh_1'), 1],
            'POST webhooks.test' => [static fn (PurpleumeClient $c): mixed => $c->webhooks->test('wh_1'), 1],
            'POST webhooks.resendDelivery' => [static fn (PurpleumeClient $c): mixed => $c->webhooks->resendDelivery('wh_1', 'whd_1'), 1],
            'POST rooms.sendMessage' => [static function (PurpleumeClient $c): mixed { $c->rooms->sendMessage('r', ['payload' => 'x']); return null; }, 1],
        ];
    }

    /**
     * @param \Closure(PurpleumeClient): mixed $run
     */
    #[DataProvider('fiveHundreds')]
    public function test5xxIsRetriedOnlyForRepeatableCalls(\Closure $run, int $requests): void
    {
        $transport = new FakeTransport(FakeTransport::json(500, FakeTransport::errorBody('internal', 'x')));
        $client = self::client($transport);
        try {
            $run($client);
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame('internal', $e->errorCode);
        }
        self::assertCount($requests, $transport->requests);

        // The same with network errors.
        $network = new FakeTransport(new ConnectionException('network_error', 'GET /v1/rooms failed: connection refused'));
        try {
            $run(self::client($network));
            self::fail('no error');
        } catch (ConnectionException $e) {
            self::assertSame('network_error', $e->errorCode);
        }
        self::assertCount($requests, $network->requests);
    }

    public function testA404AfterAnUncertainTryOfAGoneIsDoneCallSucceeds(): void
    {
        $calls = [
            'closeRoom' => static function (PurpleumeClient $c): mixed { $c->rooms->close('standup'); return null; },
            'removeParticipant' => static function (PurpleumeClient $c): mixed { $c->participants->remove('standup', 'u'); return null; },
            'deleteWebhook' => static function (PurpleumeClient $c): mixed { $c->webhooks->delete('wh_1'); return null; },
        ];
        $notFound = FakeTransport::json(404, FakeTransport::errorBody('not_found', 'gone'));
        foreach ($calls as $name => $run) {
            $transport = new FakeTransport(FakeTransport::json(502, ''), $notFound);
            self::assertNull($run(self::client($transport)), $name);
            self::assertCount(2, $transport->requests);
            $network = new FakeTransport(new ConnectionException('timeout', 'timed out'), $notFound);
            self::assertNull($run(self::client($network)), $name);
            // A 404 at once is still an error.
            try {
                $run(self::client(new FakeTransport($notFound)));
                self::fail("{$name}: no error");
            } catch (ApiException $e) {
                self::assertSame('not_found', $e->errorCode);
            }
        }
        // A 404 after a 429, or after a 5xx of a kick with a ban, is still an error.
        $cases = [
            [new FakeTransport(FakeTransport::json(429, ''), $notFound), static function (PurpleumeClient $c): mixed { $c->rooms->close('standup'); return null; }],
            [new FakeTransport(FakeTransport::json(500, ''), $notFound), static function (PurpleumeClient $c): mixed { $c->participants->remove('standup', 'u', ban: true); return null; }],
        ];
        foreach ($cases as [$transport, $run]) {
            try {
                $run(self::client($transport));
                self::fail('no error');
            } catch (ApiException $e) {
                self::assertSame('not_found', $e->errorCode);
            }
        }
    }

    public function testRecoversAfter500And502AndWaitsAtLeastRetryAfterOnA503(): void
    {
        $transport = new FakeTransport(FakeTransport::json(500, ''), FakeTransport::json(502, ''), FakeTransport::json(200, self::EMPTY_PAGE));
        self::assertSame([], self::client($transport)->rooms->list()->data);
        self::assertCount(3, $transport->requests);

        $transport = new FakeTransport(FakeTransport::json(503, FakeTransport::errorBody('unavailable', 'x'), ['Retry-After' => '7']), FakeTransport::json(200, self::EMPTY_PAGE));
        $client = self::client($transport);
        $client->rooms->list();
        self::assertSame([7000], $client->waits);
    }

    public function testCapsTheBackoffAt8sAndAppliesJitterBetween50And100Percent(): void
    {
        $transport = new FakeTransport(FakeTransport::json(500, ''));
        $client = self::client($transport, maxRetries: 10);
        try {
            $client->rooms->list();
        } catch (ApiException) {
        }
        self::assertCount(10, $client->waits);
        foreach ($client->waits as $i => $wait) {
            $step = min(8000, 500 * 2 ** $i);
            self::assertGreaterThanOrEqual((int) ($step / 2), $wait, "wait {$i}");
            self::assertLessThanOrEqual($step, $wait, "wait {$i}");
        }
    }

    public function testRetriesAConnectionErrorForIdempotentRequestsOnlyAndNeverAnAbort(): void
    {
        $transport = new FakeTransport(new ConnectionException('timeout', 'GET /v1/rooms timed out after 30000 ms.'), FakeTransport::json(200, self::EMPTY_PAGE));
        $client = self::client($transport);
        $client->rooms->list();
        self::assertCount(2, $transport->requests);
        self::assertCount(1, $client->waits);

        $aborted = new FakeTransport(new ConnectionException('aborted', 'The request was aborted.'));
        try {
            self::client($aborted)->rooms->list();
            self::fail('no error');
        } catch (ConnectionException $e) {
            self::assertSame('aborted', $e->errorCode);
        }
        self::assertCount(1, $aborted->requests);
    }

    public function testTheSecretIsNotInErrorsOrRequestDumps(): void
    {
        $transport = new FakeTransport(FakeTransport::json(401, FakeTransport::errorBody('unauthorized', 'bad key')));
        try {
            self::client($transport, maxRetries: 0)->rooms->list();
        } catch (ApiException $e) {
            self::assertStringNotContainsString('AAECAwQF', (string) $e);
        }
        self::assertStringNotContainsString('AAECAwQF', print_r($transport->requests[0], true));
    }
}
