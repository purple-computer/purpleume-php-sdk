<?php

declare(strict_types=1);

namespace Purpleume\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Purpleume\Exception\BodyTooLargeException;
use Purpleume\Exception\ValidationException;
use Purpleume\Exception\WebhookSignatureException;
use Purpleume\Tests\Support\Fixtures;
use Purpleume\Webhook;

use function Purpleume\isKnownEventType;

use const Purpleume\EVENT_TYPES;

final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSwXz0oG5uT1vE';
    private const OLD_SECRET = 'whsec_dGhpcy1pcy1hLXRlc3Qtb25seS1zZWNyZXQtMDAwMDE';
    private const T = 1763164800;

    /**
     * @return array<string, mixed>
     */
    private static function file(): array
    {
        return Fixtures::readJson(Fixtures::data('signature_vectors.json'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(string $key): array
    {
        $list = self::file()[$key] ?? null;
        self::assertIsArray($list);
        $out = [];
        foreach ($list as $v) {
            self::assertIsArray($v);
            /** @var array<string, mixed> $v */
            $out[] = $v;
        }

        return $out;
    }

    private static function failure(\Closure $fn): string
    {
        try {
            $fn();
        } catch (WebhookSignatureException $e) {
            return $e->reason;
        } catch (\Throwable) {
            return 'other error';
        }

        return 'no error';
    }

    private static function envelope(string $type, ?string $region, mixed $data): string
    {
        return json_encode([
            'id' => 'evt_01JCM4T8Z2Q0V7N3K5R9XB6DYE',
            'type' => $type,
            'created' => self::T,
            'region' => $region,
            'project' => 'prj_01JCM4T8Z2Q0V7N3K5R9XB6DYE',
            'apiVersion' => '2026-11-15',
            'data' => $data,
        ], \JSON_THROW_ON_ERROR);
    }

    public function testAgreesOnTheHeaderNameAndTheTolerance(): void
    {
        self::assertSame(self::file()['headerName'], Webhook::SIGNATURE_HEADER);
        self::assertSame(self::file()['toleranceSeconds'], Webhook::DEFAULT_TOLERANCE_SECONDS);
        self::assertGreaterThanOrEqual(5, \count(self::list('vectors')));
        self::assertGreaterThanOrEqual(7, \count(self::list('invalid')));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function validVectors(): array
    {
        $out = [];
        foreach (self::list('vectors') as $v) {
            $out[(string) json_encode($v['name'])] = [$v];
        }

        return $out;
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidVectors(): array
    {
        $out = [];
        foreach (self::list('invalid') as $v) {
            $out[(string) json_encode($v['name'])] = [$v];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $v
     */
    #[DataProvider('validVectors')]
    public function testValidVector(array $v): void
    {
        self::assertIsString($v['body']);
        self::assertIsString($v['header']);
        self::assertIsInt($v['timestamp']);
        self::assertIsArray($v['secrets']);
        /** @var list<string> $secrets */
        $secrets = $v['secrets'];
        self::assertSame($v['header'], Webhook::sign($v['body'], $secrets, $v['timestamp']));
        foreach ($secrets as $secret) {
            Webhook::verifySignature($v['body'], $v['header'], $secret, now: $v['timestamp']);
            // The edges of the window are inside it.
            Webhook::verifySignature($v['body'], $v['header'], $secret, now: $v['timestamp'] + 300);
            Webhook::verifySignature($v['body'], $v['header'], $secret, now: new \DateTimeImmutable('@' . ($v['timestamp'] - 300)));
        }
    }

    /**
     * @param array<string, mixed> $v
     */
    #[DataProvider('invalidVectors')]
    public function testInvalidVector(array $v): void
    {
        self::assertIsString($v['body']);
        self::assertIsString($v['header']);
        self::assertIsString($v['secret']);
        self::assertIsInt($v['timestamp']);
        $at = $v['verifyAt'] ?? $v['timestamp'];
        self::assertIsInt($at);
        $body = $v['body'];
        $header = $v['header'];
        $secret = $v['secret'];
        self::assertSame($v['error'], self::failure(static fn () => Webhook::verifySignature($body, $header, $secret, now: $at)));
        self::assertSame($v['error'], self::failure(static fn () => Webhook::verify($body, $header, $secret, now: $at)));
    }

    public function testReturnsTheParsedEvent(): void
    {
        $body = self::envelope('webhook.test', null, ['message' => 'hi']);
        $event = Webhook::verify($body, Webhook::sign($body, self::SECRET, self::T), self::SECRET, now: self::T);
        self::assertSame('evt_01JCM4T8Z2Q0V7N3K5R9XB6DYE', $event->id);
        self::assertSame('webhook.test', $event->type);
        self::assertSame(self::T, $event->created);
        self::assertNull($event->region);
        self::assertSame('prj_01JCM4T8Z2Q0V7N3K5R9XB6DYE', $event->project);
        self::assertSame('2026-11-15', $event->apiVersion);
        self::assertSame(['message' => 'hi'], $event->data);
        self::assertSame(json_decode($body, true), $event->payload);
    }

    /**
     * @return array<string, array{string|list<string>|null, string}>
     */
    public static function headerForms(): array
    {
        $body = self::envelope('webhook.test', null, ['message' => 'hi']);
        $good = Webhook::sign($body, self::SECRET, self::T);
        $v1 = substr($good, (int) strpos($good, 'v1='));
        $hex = substr($v1, 3);
        $zeros = 'v1=' . str_repeat('0', 64);
        $t = self::T;

        return [
            'canonical' => [$good, 'no error'],
            'spaces after commas' => [str_replace(',', ', ', $good), 'no error'],
            'v1 first' => ["{$v1},t={$t}", 'no error'],
            'unknown scheme ignored' => ["{$good},v2=abc", 'no error'],
            'a wrong v1 before the right one' => ["t={$t},{$zeros},{$v1}", 'no error'],
            'uppercase hex digits' => ["t={$t},v1=" . strtoupper($hex), 'no error'],
            'header as a one-element list' => [[$good], 'no error'],
            'timestamp with a plus sign' => ["t=+{$t},{$v1}", 'no error'],
            'timestamp with leading zeros' => ["t=00{$t},{$v1}", 'no error'],
            'missing header' => [null, 'format'],
            'header sent twice' => [[$good, $good], 'format'],
            'empty list' => [[], 'format'],
            'empty' => ['', 'format'],
            'garbage' => ['hello', 'format'],
            'two timestamps' => ["{$good},t={$t}", 'format'],
            'timestamp not a number' => ["t=abc,{$v1}", 'format'],
            'timestamp fractional' => ["t={$t}.5,{$v1}", 'format'],
            'timestamp beyond int64' => ["t=99999999999999999999,{$v1}", 'format'],
            'timestamp just beyond int64' => ["t=9223372036854775808,{$v1}", 'format'],
            'timestamp below int64' => ["t=-9223372036854775809,{$v1}", 'format'],
            'timestamp int64 max is well-formed but stale' => ["t=9223372036854775807,{$v1}", 'mismatch'],
            'timestamp int64 min is well-formed but stale' => ["t=-9223372036854775808,{$v1}", 'mismatch'],
            'v1 not hex' => ["t={$t},v1=zz", 'format'],
            'v1 too short' => ["t={$t},v1=abcd", 'format'],
            'v1 too long' => ["t={$t},{$v1}00", 'format'],
            'v1 with trailing newline' => ["t={$t},{$v1}\n", 'no error'],
            'uppercase key' => ["t={$t},V1={$hex}", 'format'],
            'only an unknown scheme' => ["t={$t},v2=abc", 'format'],
            'only a wrong v1' => ["t={$t},{$zeros}", 'mismatch'],
            'the right v1 as the ninth candidate' => ["t={$t}" . str_repeat(",{$zeros}", 8) . ",{$v1}", 'mismatch'],
        ];
    }

    /**
     * @param string|list<string>|null $header
     */
    #[DataProvider('headerForms')]
    public function testHeaderForm(string|array|null $header, string $want): void
    {
        $body = self::envelope('webhook.test', null, ['message' => 'hi']);
        self::assertSame($want, self::failure(static fn () => Webhook::verify($body, $header, self::SECRET, now: self::T)));
    }

    public function testHonoursToleranceInBothDirectionsAndDefaultsToTheRealClock(): void
    {
        $body = self::envelope('webhook.test', null, ['message' => 'hi']);
        $good = Webhook::sign($body, self::SECRET, self::T);
        $verify = static fn (int|float|null $now, int|float|null $tolerance = Webhook::DEFAULT_TOLERANCE_SECONDS): \Closure => static fn () => Webhook::verify($body, $good, self::SECRET, $tolerance, $now);
        self::assertSame('expired', self::failure($verify(now: self::T + 11, tolerance: 10)));
        self::assertSame('expired', self::failure($verify(now: self::T - 11, tolerance: 10)));
        self::assertSame('no error', self::failure($verify(now: self::T - 10, tolerance: 10)));
        // No `now`: a 2025 timestamp is stale today, a fresh one is not.
        self::assertSame('expired', self::failure($verify(null)));
        $fresh = Webhook::sign($body, self::SECRET, new \DateTimeImmutable());
        self::assertSame('no error', self::failure(static fn () => Webhook::verify($body, $fresh, self::SECRET)));
        // 0, less or null means the default of 300 seconds (like the server and the other SDKs).
        self::assertSame('no error', self::failure($verify(now: self::T + 300, tolerance: 0)));
        self::assertSame('no error', self::failure($verify(now: self::T + 300, tolerance: null)));
        self::assertSame('expired', self::failure($verify(now: self::T + 301, tolerance: -5)));
        $this->expectException(ValidationException::class);
        Webhook::verify($body, $good, self::SECRET, tolerance: \NAN);
    }

    public function testChecksTheSignatureBeforeTheTimestamp(): void
    {
        // A stale header with a wrong signature reports the mismatch, so a sender without the
        // secret cannot probe the receiver's clock.
        $body = self::envelope('webhook.test', null, ['message' => 'hi']);
        $header = 't=' . self::T . ',v1=' . str_repeat('0', 64);
        self::assertSame('mismatch', self::failure(static fn () => Webhook::verify($body, $header, self::SECRET, now: self::T + 100000)));
    }

    public function testAcceptsEitherSecretDuringARotation(): void
    {
        $body = self::envelope('webhook.test', null, ['message' => 'hi']);
        $header = Webhook::sign($body, [self::SECRET, self::OLD_SECRET], self::T);
        self::assertSame(2, substr_count($header, 'v1='));
        self::assertSame('no error', self::failure(static fn () => Webhook::verify($body, $header, self::SECRET, now: self::T)));
        self::assertSame('no error', self::failure(static fn () => Webhook::verify($body, $header, self::OLD_SECRET, now: self::T)));
        self::assertSame('mismatch', self::failure(static fn () => Webhook::verify($body, $header, 'whsec_other', now: self::T)));
    }

    public function testNeverVerifiesWithAnEmptySecret(): void
    {
        $body = self::envelope('webhook.test', null, ['message' => 'hi']);
        $forged = Webhook::sign($body, '', self::T);
        try {
            Webhook::verify($body, $forged, '', now: self::T);
            self::fail('verified with an empty secret');
        } catch (ValidationException $e) {
            self::assertSame('secret', $e->field);
        }
        $this->expectException(ValidationException::class);
        Webhook::verifyRequest('', rawBody: $body, server: ['HTTP_PURPLEUME_SIGNATURE' => $forged], now: self::T);
    }

    public function testRejectsAWellSignedBodyThatIsNotAnEvent(): void
    {
        $junk = ['', '[]', 'null', '"x"', '{"type":"webhook.test"}', '{"id":"evt_1"}', '{"id":"","type":"x"}', '{"id":1,"type":"x"}', 'not json', "{\"id\":\"evt_1\",\"type\":\"webhook.test\",\"x\":\"\xff\"}"];
        foreach ($junk as $body) {
            $header = Webhook::sign($body, self::SECRET, self::T);
            self::assertSame('payload', self::failure(static fn () => Webhook::verify($body, $header, self::SECRET, now: self::T)), $body);
        }
    }

    public function testReturnsAnEventTypeItDoesNotKnowAsItIs(): void
    {
        $future = self::envelope('recording.finished', 'sjc', ['x' => 1]);
        $event = Webhook::verify($future, Webhook::sign($future, self::SECRET, self::T), self::SECRET, now: self::T);
        self::assertSame('recording.finished', $event->type);
        self::assertFalse(isKnownEventType($event->type));
        self::assertTrue(isKnownEventType('room.started'));
        self::assertSame(['x' => 1], $event->data);
        self::assertSame('sjc', $event->region);
        self::assertCount(13, EVENT_TYPES);
    }

    public function testModerationPausedWithoutARoom(): void
    {
        $data = ['account' => 'acct_1', 'reason' => 'quota', 'room' => null, 'resumesAt' => '2027-01-07T00:00:00Z', 'usedMinutes' => 60, 'limitMinutes' => 60];
        $body = self::envelope('moderation.paused', null, $data);
        $event = Webhook::verify($body, Webhook::sign($body, self::SECRET, self::T), self::SECRET, now: self::T);
        self::assertTrue(isKnownEventType($event->type));
        self::assertTrue(isKnownEventType('moderation.resumed'));
        self::assertNull($event->region);
        self::assertSame($data, $event->data);
    }

    public function testIsByteExact(): void
    {
        $body = self::envelope('webhook.test', null, ['message' => 'hi']);
        $good = Webhook::sign($body, self::SECRET, self::T);
        self::assertSame('mismatch', self::failure(static fn () => Webhook::verify($body . ' ', $good, self::SECRET, now: self::T)));
        $nonAscii = null;
        foreach (self::list('vectors') as $v) {
            if (\is_string($v['name']) && str_starts_with($v['name'], 'non-ASCII')) {
                $nonAscii = $v;
            }
        }
        self::assertNotNull($nonAscii);
        self::assertIsString($nonAscii['body']);
        self::assertIsString($nonAscii['header']);
        self::assertIsInt($nonAscii['timestamp']);
        self::assertIsArray($nonAscii['secrets']);
        self::assertIsString($nonAscii['secrets'][0]);
        $event = Webhook::verify($nonAscii['body'], $nonAscii['header'], $nonAscii['secrets'][0], now: $nonAscii['timestamp']);
        self::assertSame('participant.joined', $event->type);
        // Latin-1 bytes of the same text are a different body.
        $latin1 = '';
        foreach ((array) preg_split('//u', $nonAscii['body'], -1, \PREG_SPLIT_NO_EMPTY) as $ch) {
            $latin1 .= self::latin1((string) $ch);
        }
        self::assertSame('mismatch', self::failure(static fn () => Webhook::verify($latin1, $nonAscii['header'], $nonAscii['secrets'][0], now: $nonAscii['timestamp'])));
    }

    /** One UTF-8 character as Latin-1 (`?` when it has no Latin-1 form). */
    private static function latin1(string $ch): string
    {
        return match (\strlen($ch)) {
            1 => $ch,
            2 => (($cp = ((\ord($ch[0]) & 0x1f) << 6) | (\ord($ch[1]) & 0x3f)) < 256) ? \chr($cp) : '?',
            default => '?',
        };
    }

    public function testVerifyRequestReadsTheHeaderFromServerVariables(): void
    {
        $body = self::envelope('room.started', 'sjc', ['room' => ['name' => 'standup', 'sid' => 'rm_1']]);
        $header = Webhook::sign($body, self::SECRET, self::T);
        $server = ['HTTP_PURPLEUME_SIGNATURE' => $header, 'HTTP_PURPLEUME_EVENT_ID' => 'evt_01JCM4T8Z2Q0V7N3K5R9XB6DYE', 'CONTENT_TYPE' => 'application/json'];
        $event = Webhook::verifyRequest(self::SECRET, rawBody: $body, server: $server, now: self::T);
        self::assertSame('room.started', $event->type);
        self::assertSame($event->id, Webhook::eventIdHeader($server));
        self::assertNull(Webhook::eventIdHeader([]));
        self::assertSame('format', self::failure(static fn () => Webhook::verifyRequest(self::SECRET, rawBody: $body, server: [], now: self::T)));
        self::assertSame('format', self::failure(static fn () => Webhook::verifyRequest(self::SECRET, rawBody: $body, server: ['HTTP_PURPLEUME_SIGNATURE' => [$header]], now: self::T)));
        // From the CLI, php://input is empty: the body does not match.
        self::assertSame('mismatch', self::failure(static fn () => Webhook::verifyRequest(self::SECRET, server: $server, now: self::T)));
        self::assertSame(1 << 20, Webhook::DEFAULT_MAX_BODY_BYTES);
        self::assertSame('Purpleume-Event-Id', Webhook::EVENT_ID_HEADER);
        $tooLarge = new BodyTooLargeException(1000);
        self::assertSame('body_too_large', $tooLarge->errorCode);
    }
}
