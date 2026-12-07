<?php

declare(strict_types=1);

namespace Purpleume\Tests;

use PHPUnit\Framework\TestCase;
use Purpleume\Exception\ApiException;
use Purpleume\Exception\ConnectionException;
use Purpleume\Http\CurlTransport;
use Purpleume\Http\Request;
use Purpleume\PurpleumeClient;
use Purpleume\Tests\Support\Fixtures;
use Purpleume\Version;

/**
 * CurlTransport against PHP's built-in web server on a local port.
 */
final class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private static $process;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $router = __DIR__ . '/Support/stub-server.php';
        $null = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open([\PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        self::assertIsResource($process);
        self::$process = $process;
        self::$base = "http://127.0.0.1:{$port}";
        for ($i = 0; $i < 100; $i++) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($conn !== false) {
                fclose($conn);

                return;
            }
            usleep(50000);
        }
        self::fail('the built-in server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$process)) {
            proc_terminate(self::$process);
            proc_close(self::$process);
        }
        self::$process = null;
    }

    /**
     * @param 'GET'|'POST'|'PATCH'|'DELETE' $method
     */
    private static function request(string $method, string $path, ?string $body = null, int $timeoutMs = 10000, int $max = 1 << 20): Request
    {
        $headers = ['accept' => 'application/json', 'user-agent' => 'test/1'];
        if ($body !== null) {
            $headers['content-type'] = 'application/json';
        }

        return new Request($method, self::$base . $path, $headers, $body, $timeoutMs, $max);
    }

    public function testSendsMethodHeadersAndBody(): void
    {
        $res = (new CurlTransport())->send(self::request('PATCH', '/echo?x=1', '{"a":"日本"}'));
        self::assertSame(200, $res->status);
        self::assertSame('req_stub', $res->header('X-Request-Id'));
        $echo = json_decode((string) $res->body, true);
        self::assertIsArray($echo);
        self::assertSame('PATCH', $echo['method']);
        self::assertSame('x=1', $echo['query']);
        self::assertSame('{"a":"日本"}', $echo['body']);
        self::assertIsArray($echo['headers']);
        self::assertSame('application/json', $echo['headers']['content-type']);
        self::assertSame('test/1', $echo['headers']['user-agent']);
        self::assertArrayNotHasKey('expect', $echo['headers']);
    }

    public function testABodylessPostSendsNoContentType(): void
    {
        $res = (new CurlTransport())->send(self::request('POST', '/echo'));
        $echo = json_decode((string) $res->body, true);
        self::assertIsArray($echo);
        self::assertIsArray($echo['headers']);
        self::assertSame('POST', $echo['method']);
        self::assertSame('', $echo['body']);
        self::assertArrayNotHasKey('content-type', $echo['headers']);
    }

    public function testDoesNotFollowRedirects(): void
    {
        $res = (new CurlTransport())->send(self::request('GET', '/redirect'));
        self::assertSame(302, $res->status);
        self::assertSame('/echo', $res->header('location'));
    }

    public function testStopsReadingABodyLargerThanTheLimit(): void
    {
        foreach (['/big', '/big-unknown-length'] as $path) {
            $res = (new CurlTransport())->send(self::request('GET', $path, max: 1000));
            self::assertSame(200, $res->status, $path);
            self::assertNull($res->body, $path);
        }
        $res = (new CurlTransport())->send(self::request('GET', '/big', max: 4096));
        self::assertSame(4096, \strlen((string) $res->body));
    }

    public function testTimesOut(): void
    {
        try {
            (new CurlTransport())->send(self::request('GET', '/slow', timeoutMs: 300));
            self::fail('no timeout');
        } catch (ConnectionException $e) {
            self::assertSame('timeout', $e->errorCode);
        }
    }

    public function testANetworkErrorIsAConnectionException(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket); // nobody listens there any more
        try {
            (new CurlTransport())->send(new Request('GET', "http://{$name}/", [], null, 5000, 1000));
            self::fail('no error');
        } catch (ConnectionException $e) {
            self::assertSame('network_error', $e->errorCode);
        }
    }

    public function testTheClientEndToEnd(): void
    {
        $client = new PurpleumeClient(Fixtures::API_SECRET, baseUrl: self::$base, maxRetries: 0);
        try {
            $client->rooms->get('standup');
            self::fail('no error');
        } catch (ApiException $e) {
            self::assertSame(['not_found', 404, 'no such path'], [$e->errorCode, $e->status, $e->getMessage()]);
        }
        // Under /echo the stub answers with what it received.
        $echo = new PurpleumeClient(Fixtures::API_SECRET, baseUrl: self::$base . '/echo', maxRetries: 0, userAgent: 'it/1');
        $got = $echo->webhooks->create(['url' => 'https://example.com/h', 'description' => null]);
        self::assertSame('POST', $got['method']);
        self::assertSame('/echo/v1/webhooks', $got['path']);
        self::assertSame('{"url":"https://example.com/h"}', $got['body']);
        self::assertIsArray($got['headers']);
        self::assertSame('Bearer ' . Fixtures::API_SECRET, $got['headers']['authorization']);
        self::assertSame('purpleume-php/' . Version::VERSION . ' it/1', $got['headers']['user-agent']);
        self::assertSame('application/json', $got['headers']['accept']);
    }
}
