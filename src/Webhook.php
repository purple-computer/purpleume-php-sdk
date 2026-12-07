<?php

declare(strict_types=1);

namespace Purpleume;

use Purpleume\Exception\BodyTooLargeException;
use Purpleume\Exception\ValidationException;
use Purpleume\Exception\WebhookSignatureException;

/**
 * Verifies webhook deliveries.
 *
 * ```php
 * $event = Webhook::verifyRequest((string) getenv('PURPLEUME_WEBHOOK_SECRET'));
 * ```
 */
final class Webhook
{
    /** Header of the signature. */
    public const SIGNATURE_HEADER = 'Purpleume-Signature';
    /** Header of the event id. */
    public const EVENT_ID_HEADER = 'Purpleume-Event-Id';
    /** How old (or how far in the future) a signature timestamp may be, in seconds. */
    public const DEFAULT_TOLERANCE_SECONDS = 300;
    /** Largest body verifyRequest() reads by default. */
    public const DEFAULT_MAX_BODY_BYTES = 1 << 20;

    // Cap on v1 values examined, so a hostile header cannot make verification do unbounded HMAC
    // comparisons. A rotation produces two.
    private const MAX_SIGNATURES = 8;

    private function __construct()
    {
    }

    /**
     * Returns the `Purpleume-Signature` header value for `$rawBody` at `$timestamp`, with one
     * `v1` per secret. It is what the server sends; use it to test your own receiver.
     *
     * @param string|list<string>   $secrets
     */
    public static function sign(string $rawBody, string|array $secrets, int|float|\DateTimeInterface $timestamp): string
    {
        $t = (string) self::unixSeconds($timestamp, true);
        $header = 't=' . $t;
        foreach (\is_string($secrets) ? [$secrets] : $secrets as $secret) {
            $header .= ',v1=' . hash_hmac('sha256', $t . '.' . $rawBody, $secret);
        }

        return $header;
    }

    /**
     * Checks a `Purpleume-Signature` header against the raw request body and throws a
     * WebhookSignatureException if the delivery must not be trusted. Any matching `v1` is
     * accepted (two are sent while a secret rotation overlaps).
     *
     * @param string                            $rawBody         the request body exactly as received
     * @param string|list<string>|null          $signatureHeader the header value (a one-element list is accepted)
     * @param string                            $secret          the endpoint's signing secret (`whsec_...`)
     * @param int|float|null                    $tolerance       accepted age in either direction, in seconds; 0, less or null means 300
     * @param int|float|\DateTimeInterface|null $now             time to verify at; default now. For tests
     *
     * @throws WebhookSignatureException
     * @throws ValidationException when the secret is empty
     */
    public static function verifySignature(
        string $rawBody,
        string|array|null $signatureHeader,
        #[\SensitiveParameter] string $secret,
        int|float|null $tolerance = self::DEFAULT_TOLERANCE_SECONDS,
        int|float|\DateTimeInterface|null $now = null,
    ): void {
        if ($secret === '') {
            // An empty key would still "verify" a signature made with an empty key, so a missing
            // environment variable must fail loudly.
            throw new ValidationException('secret', 'the webhook signing secret is empty');
        }
        if ($tolerance !== null && is_nan((float) $tolerance)) {
            throw new ValidationException('tolerance', 'must be a number');
        }
        // Like the server and the other SDKs, 0 or less means the default.
        if ($tolerance === null || $tolerance <= 0) {
            $tolerance = self::DEFAULT_TOLERANCE_SECONDS;
        }
        $at = $now === null ? microtime(true) : self::unixSeconds($now, false);

        if (\is_array($signatureHeader)) {
            $signatureHeader = \count($signatureHeader) === 1 ? $signatureHeader[0] : null;
        }
        if ($signatureHeader === null) {
            throw new WebhookSignatureException('format', 'The Purpleume-Signature header is missing or sent more than once.');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $item = trim($part);
            $eq = strpos($item, '=');
            if ($eq === false) {
                throw self::malformed();
            }
            $key = substr($item, 0, $eq);
            $value = substr($item, $eq + 1);
            if ($key === 't') {
                if ($timestamp !== null || preg_match('/^[+-]?[0-9]{1,19}$/D', $value) !== 1) {
                    throw self::malformed();
                }
                $timestamp = self::parseInt64($value);
            } elseif ($key === 'v1') {
                if (preg_match('/^[0-9a-fA-F]{64}$/D', $value) !== 1) {
                    throw self::malformed();
                }
                if (\count($signatures) < self::MAX_SIGNATURES) {
                    $signatures[] = strtolower($value);
                }
            }
            // Unknown keys (a future v2) are ignored so old receivers keep working.
        }
        if ($timestamp === null || $signatures === []) {
            throw self::malformed();
        }

        // The signed text uses the canonical decimal form of t, like the server.
        $want = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        $matched = false;
        foreach ($signatures as $candidate) {
            // No early exit: compare every candidate in constant time.
            if (hash_equals($want, $candidate)) {
                $matched = true;
            }
        }
        if (!$matched) {
            throw new WebhookSignatureException('mismatch', 'No signature in the Purpleume-Signature header matches the body.');
        }
        // Checked after the MAC, so a sender without the secret learns nothing about our clock.
        $age = $at - $timestamp;
        if ($age > $tolerance || $age < -$tolerance) {
            throw new WebhookSignatureException('expired', 'The signature timestamp is outside the tolerance window.');
        }
    }

    /**
     * Verifies a webhook delivery and returns the event.
     *
     * Deliveries may repeat: de-duplicate on `$event->id`. An event type this version of the SDK
     * does not know is returned as it is; keep a default branch.
     *
     * @param string                            $rawBody         the request body exactly as received (not re-encoded JSON)
     * @param string|list<string>|null          $signatureHeader the `Purpleume-Signature` header
     * @param string                            $secret          the endpoint's signing secret (`whsec_...`)
     * @param int|float|null                    $tolerance       accepted age in either direction, in seconds; 0, less or null means 300
     * @param int|float|\DateTimeInterface|null $now             time to verify at; default now. For tests
     *
     * @throws WebhookSignatureException when the delivery must not be trusted
     * @throws ValidationException       when the secret is empty
     */
    public static function verify(
        string $rawBody,
        string|array|null $signatureHeader,
        #[\SensitiveParameter] string $secret,
        int|float|null $tolerance = self::DEFAULT_TOLERANCE_SECONDS,
        int|float|\DateTimeInterface|null $now = null,
    ): WebhookEvent {
        self::verifySignature($rawBody, $signatureHeader, $secret, $tolerance, $now);
        $parsed = null;
        if (preg_match('//u', $rawBody) === 1) {
            try {
                $object = json_decode($rawBody, false, 512, \JSON_THROW_ON_ERROR);
                if ($object instanceof \stdClass) {
                    $parsed = json_decode($rawBody, true, 512, \JSON_THROW_ON_ERROR);
                }
            } catch (\JsonException) {
                $parsed = null;
            }
        }
        if (!\is_array($parsed)
            || !\is_string($parsed['id'] ?? null) || $parsed['id'] === ''
            || !\is_string($parsed['type'] ?? null) || $parsed['type'] === '') {
            throw new WebhookSignatureException('payload', 'The signature is valid but the body is not a purpleUMe event.');
        }

        /** @var array<string, mixed> $parsed */
        return WebhookEvent::fromPayload($parsed);
    }

    /**
     * Verifies the current request: reads the raw body from `php://input` and the header from
     * `$_SERVER` (`HTTP_PURPLEUME_SIGNATURE`). Pass `$rawBody` and `$server` when your framework
     * has already read them (the body must be the bytes as received).
     *
     * @param array<string, mixed>|null $server   default `$_SERVER`
     * @param int                       $maxBytes largest body read from php://input; a larger one throws BodyTooLargeException
     *
     * @throws WebhookSignatureException when the delivery must not be trusted
     * @throws BodyTooLargeException     answer 413
     * @throws ValidationException       when the secret is empty
     */
    public static function verifyRequest(
        #[\SensitiveParameter] string $secret,
        int|float|null $tolerance = self::DEFAULT_TOLERANCE_SECONDS,
        ?string $rawBody = null,
        ?array $server = null,
        int $maxBytes = self::DEFAULT_MAX_BODY_BYTES,
        int|float|\DateTimeInterface|null $now = null,
    ): WebhookEvent {
        if ($secret === '') {
            throw new ValidationException('secret', 'the webhook signing secret is empty');
        }
        $server ??= $_SERVER;
        $header = $server['HTTP_PURPLEUME_SIGNATURE'] ?? null;
        $rawBody ??= self::readInput($maxBytes);

        return self::verify($rawBody, \is_string($header) ? $header : null, $secret, $tolerance, $now);
    }

    /**
     * The event id header of the current request (`Purpleume-Event-Id`), or null. The verified
     * event carries the same id; prefer `$event->id`.
     *
     * @param array<string, mixed>|null $server default `$_SERVER`
     */
    public static function eventIdHeader(?array $server = null): ?string
    {
        $server ??= $_SERVER;
        $value = $server['HTTP_PURPLEUME_EVENT_ID'] ?? null;

        return \is_string($value) ? $value : null;
    }

    private static function readInput(int $maxBytes): string
    {
        $stream = fopen('php://input', 'rb');
        if ($stream === false) {
            return '';
        }
        try {
            $body = stream_get_contents($stream, $maxBytes + 1);
        } finally {
            fclose($stream);
        }
        if ($body === false) {
            return '';
        }
        if (\strlen($body) > $maxBytes) {
            throw new BodyTooLargeException($maxBytes);
        }

        return $body;
    }

    private static function malformed(): WebhookSignatureException
    {
        return new WebhookSignatureException('format', 'The Purpleume-Signature header is malformed.');
    }

    /**
     * Parses a decimal of at most 19 digits that fits in a signed 64-bit integer.
     */
    private static function parseInt64(string $value): int
    {
        $negative = $value[0] === '-';
        $digits = ltrim($value, '+-');
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return 0;
        }
        $limit = $negative ? '9223372036854775808' : '9223372036854775807';
        if (\strlen($digits) > 19 || (\strlen($digits) === 19 && strcmp($digits, $limit) > 0)) {
            throw self::malformed();
        }
        if ($negative && $digits === '9223372036854775808') {
            return \PHP_INT_MIN;
        }
        $n = (int) $digits;

        return $negative ? -$n : $n;
    }

    private static function unixSeconds(int|float|\DateTimeInterface $value, bool $floor): int|float
    {
        if ($value instanceof \DateTimeInterface) {
            $s = (float) $value->format('U.u');
        } else {
            $s = $value;
        }
        if (!is_finite((float) $s)) {
            throw new ValidationException('now', 'must be a date or Unix seconds');
        }

        return $floor ? (int) floor($s) : $s;
    }
}
