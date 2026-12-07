<?php

declare(strict_types=1);

namespace Purpleume;

use Purpleume\Api\Call;
use Purpleume\Api\EventsApi;
use Purpleume\Api\ModerationApi;
use Purpleume\Api\ParticipantsApi;
use Purpleume\Api\RegionsApi;
use Purpleume\Api\RoomsApi;
use Purpleume\Api\TokensApi;
use Purpleume\Api\UsageApi;
use Purpleume\Api\WebhooksApi;
use Purpleume\Exception\ApiException;
use Purpleume\Exception\ConnectionException;
use Purpleume\Exception\ValidationException;
use Purpleume\Http\CurlTransport;
use Purpleume\Http\Request;
use Purpleume\Http\Response;
use Purpleume\Http\Transport;

/**
 * Client of the purpleUMe REST API.
 *
 * ```php
 * $client = new PurpleumeClient((string) getenv('PURPLEUME_API_SECRET'));
 * foreach ($client->rooms->listAll() as $room) {
 *     echo $room['name'], "\n";
 * }
 * ```
 */
class PurpleumeClient
{
    public const DEFAULT_BASE_URL = 'https://api.purpleume.com';
    public const DEFAULT_TIMEOUT_MS = 30000;
    public const DEFAULT_MAX_RETRIES = 2;
    /** The most `maxRetries` may be (as in the other SDKs). */
    private const MAX_RETRIES_LIMIT = 10;
    private const MAX_TIMEOUT_MS = 2147483647;
    private const RETRY_BASE_DELAY_MS = 500;
    private const RETRY_MAX_DELAY_MS = 8000;
    /** A required wait longer than this is not waited for; the error is thrown instead. */
    private const MAX_RETRY_AFTER_MS = 60000;
    /** A response body larger than this is not read (the other SDKs stop at the same size). */
    private const MAX_RESPONSE_BYTES = 16 << 20;

    /** Id of the API key (`key_...`) the client authenticates with. */
    public readonly string $keyId;
    public readonly string $baseUrl;

    public readonly TokensApi $tokens;
    public readonly RegionsApi $regions;
    public readonly RoomsApi $rooms;
    public readonly ParticipantsApi $participants;
    public readonly UsageApi $usage;
    public readonly WebhooksApi $webhooks;
    public readonly EventsApi $events;
    public readonly ModerationApi $moderation;

    /**
     * The Authorization header values, by instance. Kept outside the object, so that the secret
     * does not show up in var_dump(), print_r(), var_export() or a cast to array.
     *
     * @var \WeakMap<self, string>|null
     */
    private static ?\WeakMap $authorizations = null;
    private readonly int $timeoutMs;
    private readonly int $maxRetries;
    private readonly Transport $transport;
    private readonly string $userAgent;

    /**
     * @param string         $apiSecret         API key secret (`pum_sk_...`). Server-side only
     * @param string         $baseUrl           `http://` is accepted for loopback hosts only, unless `allowInsecureHttp`
     * @param int            $timeoutMs         time limit of one attempt
     * @param int            $maxRetries        how often a failed request is retried; 0 disables retries
     * @param Transport|null $transport         sends the requests; default CurlTransport
     * @param string         $userAgent         appended to the User-Agent header `purpleume-php/<version>`, for example `my-app/1.2`
     * @param bool           $allowInsecureHttp allow an `http://` base URL for a host that is not loopback. The API key
     *                                          secret then travels unencrypted: for test setups only
     *
     * @throws ValidationException
     */
    public function __construct(
        #[\SensitiveParameter] string $apiSecret,
        string $baseUrl = self::DEFAULT_BASE_URL,
        int $timeoutMs = self::DEFAULT_TIMEOUT_MS,
        int $maxRetries = self::DEFAULT_MAX_RETRIES,
        ?Transport $transport = null,
        string $userAgent = '',
        bool $allowInsecureHttp = false,
    ) {
        $this->keyId = Token::keyIdFromSecret($apiSecret);
        self::authorizations()[$this] = 'Bearer ' . $apiSecret;
        $this->baseUrl = self::checkBaseUrl($baseUrl, $allowInsecureHttp);
        $this->timeoutMs = self::checkTimeoutMs($timeoutMs);
        $this->maxRetries = self::checkMaxRetries($maxRetries);
        if (preg_match('/[\r\n]/', $userAgent) === 1) {
            throw new ValidationException('userAgent', 'must not contain line breaks');
        }
        $this->userAgent = 'purpleume-php/' . Version::VERSION . ($userAgent !== '' ? ' ' . $userAgent : '');
        $this->transport = $transport ?? new CurlTransport();

        $send = fn (Call $call): mixed => $this->request($call);
        $this->tokens = new TokensApi($send);
        $this->regions = new RegionsApi($send);
        $this->rooms = new RoomsApi($send);
        $this->participants = new ParticipantsApi($send);
        $this->usage = new UsageApi($send);
        $this->webhooks = new WebhooksApi($send);
        $this->events = new EventsApi($send);
        $this->moderation = new ModerationApi($send);
    }

    /**
     * @return array{keyId: string, baseUrl: string}
     */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId, 'baseUrl' => $this->baseUrl];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A PurpleumeClient holds an API secret and cannot be serialized.');
    }

    /**
     * @return \WeakMap<self, string>
     */
    private static function authorizations(): \WeakMap
    {
        return self::$authorizations ??= new \WeakMap();
    }

    /**
     * Not clonable: the secret is held by instance.
     */
    private function __clone()
    {
    }

    /**
     * Waits between retries. Protected so that tests can record the waits instead.
     */
    protected function sleepMs(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /**
     * Sends a call, with the retries, and returns the decoded JSON (null for an empty body).
     */
    private function request(Call $call): mixed
    {
        $url = $this->baseUrl . $call->path;
        $query = [];
        foreach ($call->query as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $query[$key] = \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', \PHP_QUERY_RFC1738);
        }
        $payload = null;
        if ($call->body !== null) {
            $body = array_filter($call->body, static fn (mixed $v): bool => $v !== null);
            try {
                $payload = json_encode($body === [] ? new \stdClass() : $body, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new ValidationException('body', 'cannot be encoded as JSON: ' . $e->getMessage());
            }
        }
        // The same limits as the client's own: unbounded retries would never end on a 429.
        $timeoutMs = $call->options?->timeoutMs === null ? $this->timeoutMs : self::checkTimeoutMs($call->options->timeoutMs);
        $maxRetries = $call->options?->maxRetries === null ? $this->maxRetries : self::checkMaxRetries($call->options->maxRetries);
        $repeatable = $call->method !== 'POST' || $call->safePost;

        $headers = ['accept' => 'application/json', 'user-agent' => $this->userAgent];
        if ($payload !== null) {
            $headers['content-type'] = 'application/json';
        }
        if (!$call->public) {
            $headers['authorization'] = self::authorizations()[$this];
        }
        $request = new Request($call->method, $url, $headers, $payload, $timeoutMs, self::MAX_RESPONSE_BYTES);

        // An earlier try may have been applied: it ended in a 5xx or without a response.
        $uncertain = false;
        for ($attempt = 0; ; $attempt++) {
            $last = $attempt >= $maxRetries;
            try {
                $res = $this->transport->send($request);
            } catch (ConnectionException $e) {
                if ($e->errorCode !== 'aborted' && !$last && $repeatable) {
                    $uncertain = true;
                    $this->sleepMs(self::backoff($attempt));
                    continue;
                }
                throw $e;
            }
            if ($res->status === 404 && $uncertain && $call->goneIsDone) {
                return null;
            }
            if ($res->body === null) {
                // Not retried: the same request would get the same answer.
                throw self::invalidResponse($res, "The response of {$call->method} {$call->path} is larger than " . self::MAX_RESPONSE_BYTES . ' bytes.');
            }
            if ($res->status >= 200 && $res->status < 300) {
                if ($res->status === 204 || $res->body === '') {
                    return null;
                }
                try {
                    return json_decode($res->body, true, 512, \JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw self::invalidResponse($res, "The response of {$call->method} {$call->path} is not JSON.", $e);
                }
            }
            $error = self::toApiException($res);
            if ($last) {
                throw $error;
            }
            if ($res->status === 429) {
                // Not processed, so any method may be repeated.
                $wait = $error->retryAfter !== null && $error->retryAfter > 0 ? $error->retryAfter * 1000 : self::backoff($attempt);
            } elseif ($res->status >= 500 && $repeatable) {
                $uncertain = true;
                $wait = max(self::backoff($attempt), ($error->retryAfter ?? 0) * 1000);
            } else {
                throw $error;
            }
            if ($wait > self::MAX_RETRY_AFTER_MS) {
                throw $error;
            }
            $this->sleepMs($wait);
        }
    }

    private static function checkBaseUrl(string $baseUrl, bool $allowInsecureHttp): string
    {
        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new ValidationException('baseUrl', 'must be an absolute URL');
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])
            || str_contains($baseUrl, '?') || str_contains($baseUrl, '#')) {
            throw new ValidationException('baseUrl', 'must not contain a query, a fragment or credentials');
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if ($scheme === 'http') {
            if (!$allowInsecureHttp && !self::isLoopback($host)) {
                throw new ValidationException('baseUrl', 'must use https (http is accepted for loopback hosts only)');
            }
        } elseif ($scheme !== 'https') {
            throw new ValidationException('baseUrl', 'must use https');
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $scheme . '://' . $host . $port . rtrim($parts['path'] ?? '', '/');
    }

    private static function isLoopback(string $host): bool
    {
        return $host === 'localhost' || $host === '[::1]' || preg_match('/^127(?:\.[0-9]{1,3}){3}$/D', $host) === 1;
    }

    private static function checkTimeoutMs(int $v): int
    {
        if ($v <= 0 || $v > self::MAX_TIMEOUT_MS) {
            throw new ValidationException('timeoutMs', 'must be a positive number of milliseconds up to ' . self::MAX_TIMEOUT_MS);
        }

        return $v;
    }

    private static function checkMaxRetries(int $v): int
    {
        if ($v < 0 || $v > self::MAX_RETRIES_LIMIT) {
            throw new ValidationException('maxRetries', 'must be an integer between 0 and ' . self::MAX_RETRIES_LIMIT);
        }

        return $v;
    }

    private static function codeForStatus(int $status): string
    {
        return match (true) {
            $status === 400 => 'invalid_request',
            $status === 401 => 'unauthorized',
            $status === 403 => 'forbidden',
            $status === 404 => 'not_found',
            $status === 429 => 'rate_limited',
            $status >= 500 => 'internal',
            default => 'unknown',
        };
    }

    /**
     * Reads a Retry-After header (seconds or an HTTP date) as seconds.
     */
    private static function parseRetryAfter(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $v = trim($value);
        if (preg_match('/^[0-9]{1,9}$/D', $v) === 1) {
            return (int) $v;
        }
        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $v, new \DateTimeZone('UTC'));
        if ($date === false) {
            return null;
        }

        return max(0, (int) ceil(((float) $date->format('U.u')) - microtime(true)));
    }

    /**
     * Builds the error of a non-2xx response. The `code` of the envelope is kept as sent even
     * when it is not in API_ERROR_CODES (the API may add codes); without an envelope the code is
     * derived from the status.
     */
    private static function toApiException(Response $res): ApiException
    {
        $requestId = $res->header('x-request-id');
        $retryAfter = null;
        $code = self::codeForStatus($res->status);
        $message = "HTTP {$res->status}";
        $decoded = json_decode((string) $res->body, true);
        $env = \is_array($decoded) ? ($decoded['error'] ?? null) : null;
        if (\is_array($env) && \is_string($env['code'] ?? null) && $env['code'] !== '') {
            $code = $env['code'];
            if (\is_string($env['message'] ?? null)) {
                $message = $env['message'];
            }
            if (\is_string($env['requestId'] ?? null) && $env['requestId'] !== '') {
                $requestId = $env['requestId'];
            }
            $ra = $env['retryAfter'] ?? null;
            if ((\is_int($ra) || \is_float($ra)) && $ra > 0 && $ra < 1e9) {
                $retryAfter = (int) ceil($ra);
            }
        }
        $retryAfter = self::parseRetryAfter($res->header('retry-after')) ?? $retryAfter;

        return new ApiException($code, $message, $res->status, $requestId, $retryAfter);
    }

    /**
     * A response the SDK cannot read (not JSON, or too large): an ApiException with code
     * `invalid_response` and the response's status, as in the other SDKs.
     */
    private static function invalidResponse(Response $res, string $message, ?\Throwable $previous = null): ApiException
    {
        return new ApiException('invalid_response', $message, $res->status, $res->header('x-request-id'), null, $previous);
    }

    /**
     * The wait before retry number `$attempt + 1`: capped exponential with jitter (50-100 % of the step).
     */
    private static function backoff(int $attempt): int
    {
        $step = min(self::RETRY_MAX_DELAY_MS, self::RETRY_BASE_DELAY_MS * 2 ** min($attempt, 20));

        return (int) round($step * (0.5 + 0.5 * (random_int(0, 1000000) / 1000000)));
    }
}
