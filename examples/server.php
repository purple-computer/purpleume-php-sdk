<?php

// A token server and a webhook receiver on PHP's built-in web server (no framework).
//
//   composer install          (once, inside sdk/php, when running from the repository)
//   PURPLEUME_API_SECRET=pum_sk_... PURPLEUME_WEBHOOK_SECRET=whsec_... php -S 127.0.0.1:3000 examples/server.php
//
//   GET  /token?room=standup&identity=user-42   -> {"token": "...", "region": "global"}   (for the browser SDK)
//   GET  /whip-token?room=standup&identity=obs  -> {"token": "...", "url": "https://global.rtc.purpleume.com/whip"}
//   POST /webhooks/purpleume                    <- purpleUMe delivers events here
//
// In a real application, authenticate the caller of /token and /whip-token and decide the room
// and identity yourself: whoever gets a token can join.

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Purpleume\AccessToken;
use Purpleume\Exception\BodyTooLargeException;
use Purpleume\Exception\ValidationException;
use Purpleume\Exception\WebhookSignatureException;
use Purpleume\Grants;
use Purpleume\Webhook;
use Purpleume\WebhookEvent;

function env(string $name, string $default = ''): string
{
    $value = getenv($name);

    return \is_string($value) && $value !== '' ? $value : $default;
}

function respond(int $status, mixed $value): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($value, \JSON_UNESCAPED_SLASHES);
}

function query(string $name): string
{
    $value = $_GET[$name] ?? '';

    return \is_string($value) ? $value : '';
}

/**
 * Deliveries can repeat; remember the ids already handled. A file is enough for this example
 * (each request of the built-in server is a fresh PHP run); use your database in production
 * (a unique index on the event id is enough).
 */
function firstDelivery(string $eventId): bool
{
    $file = sys_get_temp_dir() . '/purpleume-example-seen.txt';
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        return true;
    }
    try {
        flock($handle, \LOCK_EX);
        $seen = explode("\n", (string) stream_get_contents($handle));
        if (\in_array($eventId, $seen, true)) {
            return false;
        }
        fseek($handle, 0, \SEEK_END);
        fwrite($handle, $eventId . "\n");

        return true;
    } finally {
        flock($handle, \LOCK_UN);
        fclose($handle);
    }
}

function handleEvent(WebhookEvent $event): void
{
    $data = $event->data;
    $room = \is_array($data['room'] ?? null) ? $data['room'] : [];
    $participant = \is_array($data['participant'] ?? null) ? $data['participant'] : [];
    $str = static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '';
    $line = match ($event->type) {
        'participant.joined' => "{$str($participant['identity'] ?? '')} joined {$str($room['name'] ?? '')}",
        'participant.left' => "{$str($participant['identity'] ?? '')} left {$str($room['name'] ?? '')} ({$str($data['reason'] ?? '')})",
        'room.finished' => "room {$str($room['name'] ?? '')} finished: " . (\is_array($data['usage'] ?? null) ? $str($data['usage']['participantMinutes'] ?? 0) : '0') . ' participant minutes',
        'moderation.flagged' => "flagged {$str($data['category'] ?? '')} ({$str($data['score'] ?? '')}) in {$str($room['name'] ?? '')}: {$str($data['action'] ?? '')}",
        'webhook.test' => "test event: {$str($data['message'] ?? '')}",
        // Other types, including ones added after this SDK was released.
        default => "event {$event->type}",
    };
    error_log($line);
}

$apiSecret = env('PURPLEUME_API_SECRET');
$webhookSecret = env('PURPLEUME_WEBHOOK_SECRET');
$region = env('PURPLEUME_REGION', 'global');
if ($apiSecret === '' || $webhookSecret === '') {
    respond(500, ['error' => 'Set PURPLEUME_API_SECRET and PURPLEUME_WEBHOOK_SECRET.']);

    return;
}

$method = \is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$uri = \is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
$path = (string) parse_url($uri, \PHP_URL_PATH);

try {
    // Signing is local: no request to purpleUMe is made when a token is minted.
    $accessToken = new AccessToken($apiSecret);

    if ($method === 'GET' && $path === '/token') {
        $token = $accessToken->mint(
            room: query('room'),
            identity: query('identity'),
            region: $region,
            ttl: 600, // long enough to join; a participant who joined is not disconnected at expiry
        );
        respond(200, ['token' => $token, 'region' => $region]);
    } elseif ($method === 'GET' && $path === '/whip-token') {
        // The token is the stream key of a WHIP encoder (OBS, GStreamer, FFmpeg). It is checked on
        // every (re)connect, so it must outlive the stream: event length plus a margin, 24 hours at most.
        $token = $accessToken->mint(
            room: query('room'),
            identity: query('identity'),
            region: $region,
            ttl: 4 * 3600,
            name: 'Studio encoder',
            grants: new Grants(publish: true, subscribe: false, sources: ['camera', 'microphone']),
        );
        respond(200, ['token' => $token, 'url' => "https://{$region}.rtc.purpleume.com/whip"]);
    } elseif ($method === 'POST' && $path === '/webhooks/purpleume') {
        // The signature covers the bytes as sent: verifyRequest reads php://input raw.
        $event = Webhook::verifyRequest($webhookSecret);
        if (firstDelivery($event->id)) {
            handleEvent($event);
        }
        // Answer 2xx within 10 seconds; do slow work after responding.
        http_response_code(204);
    } else {
        respond(404, ['error' => 'not found']);
    }
} catch (WebhookSignatureException) {
    respond(400, ['error' => 'invalid signature']);
} catch (BodyTooLargeException) {
    respond(413, ['error' => 'body too large']);
} catch (ValidationException $e) {
    respond(400, ['error' => $e->getMessage()]);
} catch (\Throwable $e) {
    error_log((string) $e);
    respond(500, ['error' => 'internal error']);
}
