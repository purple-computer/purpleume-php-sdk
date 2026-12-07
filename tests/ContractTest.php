<?php

declare(strict_types=1);

namespace Purpleume\Tests;

use PHPUnit\Framework\TestCase;
use Purpleume\Page;
use Purpleume\PurpleumeClient;
use Purpleume\Tests\Support\FakeTransport;
use Purpleume\Tests\Support\Fixtures;

use const Purpleume\API_ERROR_CODES;
use const Purpleume\EVENT_TYPES;

/**
 * Contract test against the REST API document. It reads api/openapi.yaml from the repository
 * (the SDK has no YAML dependency, so the few facts it needs are read from the text) and is
 * skipped when the file is not there, for example in a published package.
 */
final class ContractTest extends TestCase
{
    private static function spec(): string
    {
        $path = Fixtures::repoFile('api/openapi.yaml');
        if ($path === null) {
            self::markTestSkipped('api/openapi.yaml is not here');
        }

        return str_replace("\r\n", "\n", (string) file_get_contents($path));
    }

    /**
     * Values of `components.schemas.<name>.enum`.
     *
     * @return list<string>
     */
    private static function schemaEnum(string $text, string $name): array
    {
        $start = strpos($text, "\n    {$name}:\n");
        self::assertNotFalse($start, "{$name} schema not found");
        $block = substr($text, $start + 1);
        $enumAt = strpos($block, "\n      enum:\n");
        self::assertNotFalse($enumAt, "{$name} enum not found");
        $values = [];
        foreach (explode("\n", substr($block, $enumAt + \strlen("\n      enum:\n"))) as $line) {
            if (preg_match('/^ {8}- ([a-z_.]+)\s*$/D', $line, $m) !== 1) {
                break;
            }
            $values[] = $m[1];
        }

        return $values;
    }

    /**
     * operationIds whose 200 response is a page (carries `nextCursor`).
     *
     * @return list<string>
     */
    private static function pagedOperations(string $text): array
    {
        $from = (int) strpos($text, "\npaths:\n");
        $to = (int) strpos($text, "\ncomponents:\n");
        $parts = \array_slice((array) preg_split('/\n\s+operationId: /', substr($text, $from, $to - $from)), 1);
        $ops = [];
        foreach ($parts as $part) {
            $part = (string) $part;
            if (str_contains($part, 'nextCursor')) {
                $ops[] = trim(explode("\n", $part)[0]);
            }
        }

        return $ops;
    }

    /**
     * The paged method of the SDK for each paged operation of the API.
     *
     * @return array<string, \Closure(PurpleumeClient, string, int): Page>
     */
    private static function paged(): array
    {
        return [
            'listRooms' => static fn (PurpleumeClient $c, string $cursor, int $limit): Page => $c->rooms->list(cursor: $cursor, limit: $limit),
            'listParticipants' => static fn (PurpleumeClient $c, string $cursor, int $limit): Page => $c->participants->list('standup', cursor: $cursor, limit: $limit),
            'listWebhookDeliveries' => static fn (PurpleumeClient $c, string $cursor, int $limit): Page => $c->webhooks->listDeliveries('wh_1', cursor: $cursor, limit: $limit),
            'listEvents' => static fn (PurpleumeClient $c, string $cursor, int $limit): Page => $c->events->list(cursor: $cursor, limit: $limit),
            'listModerationIncidents' => static fn (PurpleumeClient $c, string $cursor, int $limit): Page => $c->moderation->listIncidents(cursor: $cursor, limit: $limit),
        ];
    }

    public function testKnowsEveryErrorCodeOfTheApi(): void
    {
        $codes = self::schemaEnum(self::spec(), 'ErrorCode');
        self::assertGreaterThan(5, \count($codes));
        self::assertSame([], array_values(array_diff($codes, API_ERROR_CODES)), 'codes missing from API_ERROR_CODES');
    }

    public function testEventTypesEqualTheEventTypeEnumOfTheApi(): void
    {
        $types = self::schemaEnum(self::spec(), 'EventType');
        self::assertGreaterThan(5, \count($types));
        self::assertSame($types, EVENT_TYPES);
    }

    public function testHasAPagedMethodForEveryPaginatedListOperation(): void
    {
        $ops = self::pagedOperations(self::spec());
        self::assertContains('listParticipants', $ops);
        $paged = self::paged();
        self::assertSame([], array_values(array_filter($ops, static fn (string $op): bool => !isset($paged[$op]))), 'paginated operations without a paged SDK method');
        foreach ($ops as $op) {
            $transport = new FakeTransport(FakeTransport::json(200, ['data' => [], 'nextCursor' => 'next']));
            $client = new PurpleumeClient(Fixtures::API_SECRET, maxRetries: 0, transport: $transport);
            $page = $paged[$op]($client, 'c1', 7);
            self::assertSame([[], 'next'], [$page->data, $page->nextCursor], $op);
            parse_str((string) parse_url($transport->requests[0]->url, \PHP_URL_QUERY), $q);
            self::assertSame(['c1', '7'], [$q['cursor'] ?? null, $q['limit'] ?? null], $op);
        }
    }
}
