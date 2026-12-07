<?php

declare(strict_types=1);

namespace Purpleume\Tests\Support;

use Purpleume\Exception\ConnectionException;
use Purpleume\Http\Request;
use Purpleume\Http\Response;
use Purpleume\Http\Transport;

/**
 * Records requests and answers from a queue of canned replies (the last one repeats).
 */
final class FakeTransport implements Transport
{
    /** @var list<Request> */
    public array $requests = [];

    /** @var list<Response|ConnectionException> */
    private array $queue;

    public function __construct(Response|ConnectionException ...$replies)
    {
        $this->queue = array_values($replies);
    }

    /**
     * A JSON reply.
     *
     * @param array<string, string> $headers
     */
    public static function json(int $status, mixed $body = null, array $headers = []): Response
    {
        $text = $body === null ? '' : (\is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

        return new Response($status, array_change_key_case($headers + ['Content-Type' => 'application/json'], \CASE_LOWER), $text);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    public static function errorBody(string $code, string $message, array $extra = []): array
    {
        return ['error' => ['code' => $code, 'message' => $message, 'requestId' => 'req_01'] + $extra];
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $reply = \count($this->queue) > 1 ? array_shift($this->queue) : ($this->queue[0] ?? null);
        if ($reply === null) {
            return self::json(500, self::errorBody('internal', 'no reply queued'));
        }
        if ($reply instanceof ConnectionException) {
            throw $reply;
        }

        return $reply;
    }

    /** "METHOD /path?query" of request `$i`, without the scheme and host. */
    public function line(int $i): string
    {
        $r = $this->requests[$i];
        $path = (string) parse_url($r->url, \PHP_URL_PATH);
        $query = parse_url($r->url, \PHP_URL_QUERY);

        return $r->method . ' ' . $path . (\is_string($query) && $query !== '' ? '?' . $query : '');
    }
}
