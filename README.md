# purpleume/purpleume

Server SDK for [purpleUMe](https://purpleume.com), real-time video with built-in video moderation.

It does three things, none of which touch media:

- **mint connection tokens** locally, without a network call,
- **call the REST API** (rooms, participants, usage, webhooks, events, moderation),
- **verify webhook deliveries** and give you the events.

Use it on your server only. The API key secret (`pum_sk_...`) must never reach a browser or a
mobile app; those use the client SDKs with a token minted here.

- PHP 8.3 or later with the `sodium`, `curl` and `json` extensions. Most PHP builds include
  them; on RHEL, AlmaLinux and Rocky Linux, install `php-sodium` from EPEL. No other runtime
  dependencies.

## Install

```sh
composer require purpleume/purpleume
```

Preview release (`0.1.0-beta.1`) during beta testing: the API can still change between preview
versions. Composer picks a preview only when asked for it: `composer require purpleume/purpleume:0.1.0-beta.1`
(or `"minimum-stability": "beta"` in your `composer.json`).

```php
use Purpleume\AccessToken;
use Purpleume\PurpleumeClient;
use Purpleume\Webhook;
```

## Mint a token for a browser client

A connection token lets one participant join one room in one region. Signing is local: the SDK
derives the signing key from your API key secret and makes no request.

```php
use Purpleume\AccessToken;

$accessToken = new AccessToken((string) getenv('PURPLEUME_API_SECRET'));

// In your own, authenticated endpoint:
$token = $accessToken->mint(
    room: 'standup',             // 1-128 characters of A-Z a-z 0-9 _ . : -
    identity: 'user-42',         // your id for the participant; A-Z a-z 0-9 _ . : @ -
    ttl: 600,                    // seconds, 60 to 86400; default 3600
    name: 'Aiko',                // optional display name (at most 128 characters)
    metadata: '{"role":"host"}', // optional opaque string (at most 1024 characters)
);
// Send $token to the browser; there: `await room.connect(token)`.
```

`Purpleume\createToken($apiSecret, room: ..., identity: ...)` is a one-line form of the same.

Arguments:

| Argument | Meaning |
| --- | --- |
| `room`, `identity` | Required |
| `region` | Normally left out: the default `'global'` lets purpleUMe place the room, and the client connects to `wss://global.rtc.purpleume.com/rtc`. A locally signed token never falls back to the project's default region. `$client->regions->list()` lists the regions |
| `ttl` | Lifetime in seconds. Expiry does not disconnect a participant who already joined |
| `grants` | `new Grants(publish:, subscribe:, sources:, message:)` (or an array with those keys). Everything left `null` is allowed. `sources: []` allows no source at all. `message` allows sending messages to the room (receiving needs no grant) |
| `moderation` | `true` turns moderation on for this participant's video even where the project's setting is off; `false` turns it off only if the project allows token overrides |
| `maxResolution` | The room's maximum resolution: `'audio'`, `'720p'` (the default when omitted), `'1080p'` (Business plan) or `'2160p'` (4K, Enterprise plan). The first participant fixes the room's class; a value above the project's plan is refused when joining. `''` is the same as omitting it |
| `moderationMode` | The room's moderation mode: `'auto'` (one frame every 1-5 seconds) or `'fixed'` (one frame every second, paid plans). Omitted (or `''`) keeps the project's setting. Honoured only if the project allows token overrides; the first participant fixes the room's mode |
| `jti`, `now` | Token id and issue time. For tests; by default a fresh ULID and the current time |

A viewer who may watch but not publish:

```php
use Purpleume\Grants;

$accessToken->mint(room: 'town-hall', identity: 'viewer-7', grants: new Grants(publish: false));
```

Invalid input throws a `ValidationException` (with `field`) before anything is signed. The checks
are the server's own, so the SDK never produces a token the media server would refuse for its shape.

`Purpleume\decodeToken($token)` returns a `DecodedToken` (`header`, `claims`) for debugging. It does
**not** verify the signature or the expiry: never base a decision on it.

If you would rather have the server mint the token (it fills in the project's default region and
checks the account and the region), use `$client->tokens->create(['room' => ..., 'identity' => ...])`.

## Mint a token for WHIP ingest

An encoder (OBS Studio, GStreamer, FFmpeg) publishes into a room over WHIP with the same kind of
token as its bearer token: the token is the stream key.

```php
$region = 'global'; // the default
$token = $accessToken->mint(
    room: 'keynote',
    identity: 'studio-encoder',
    region: $region,
    // Checked on every (re)connect of the encoder, never while a session runs:
    // cover the event plus a margin. The maximum is 24 hours.
    ttl: 4 * 3600,
    name: 'Studio',
    grants: new Grants(publish: true, subscribe: false, sources: ['camera', 'microphone']),
);

$whipUrl = "https://{$region}.rtc.purpleume.com/whip";
// OBS: Service "WHIP", Server = $whipUrl, Bearer Token = $token.
```

Mint one token per stream, treat it like a password, and to cut a stream off remove the
participant (`$client->participants->remove($room, $identity, ban: true)`).

## List rooms and kick a participant

```php
use Purpleume\PurpleumeClient;

$client = new PurpleumeClient((string) getenv('PURPLEUME_API_SECRET'));

// One page...
$page = $client->rooms->list(limit: 50);
var_dump($page->data, $page->nextCursor);

// ...or every room, fetching pages as needed (a Generator).
foreach ($client->rooms->listAll() as $room) {
    echo $room['name'], ' ', $room['participantCount'], "\n";
}

// Participants page the same way (default 100 per page, at most 500).
$first = $client->participants->list('standup', limit: 500);
foreach ($client->participants->listAll('standup') as $p) {
    echo $p['identity'], ' ', $p['connection'], "\n";
}

// Kick. With `ban: true` the identity cannot rejoin until its current tokens expire.
$client->participants->remove('standup', 'user-42', ban: true);

// Stop forwarding someone's microphone without removing them.
$client->participants->mute('standup', 'user-7', ['muted' => true, 'sources' => ['microphone']]);
```

Responses are decoded JSON objects (associative arrays) with the field names of the REST API.
`region` defaults to the project's default region everywhere it is optional.

### All operations

| Call | HTTP |
| --- | --- |
| `$client->tokens->create($request)` | `POST /v1/tokens` |
| `$client->regions->list()` | `GET /v1/regions` (public: the secret is not sent). Each region lists its `edges`, which users normally connect through, and its `cores` (`global`: Fremont, Amsterdam), a cover the client SDKs connect to only when no edge can be used |
| `$client->rooms->list(region:, cursor:, limit:)`, `->listAll(...)` | `GET /v1/rooms` |
| `$client->rooms->get($room, region:)` | `GET /v1/rooms/{room}` |
| `$client->rooms->close($room, region:)` | `DELETE /v1/rooms/{room}` |
| `$client->rooms->sendMessage($room, ['payload' => ..., 'topic' => ..., 'to' => [...]], region:)` | `POST /v1/rooms/{room}/messages` |
| `$client->participants->list($room, region:, cursor:, limit:)`, `->listAll($room, ...)` | `GET /v1/rooms/{room}/participants` |
| `$client->participants->remove($room, $identity, region:, ban:)` | `DELETE /v1/rooms/{room}/participants/{identity}` |
| `$client->participants->mute($room, $identity, ['muted' => ..., 'sources' => ...], region:)` | `POST .../participants/{identity}/mute` |
| `$client->usage->get(from:, to:, granularity:, region:)` | `GET /v1/usage` (`freeTier` is per billing period: `periodStart` / `periodEnd`) |
| `$client->webhooks->list()`, `->create($input)`, `->get($id)`, `->update($id, $patch)`, `->delete($id)` | `/v1/webhooks`, `/v1/webhooks/{id}` |
| `$client->webhooks->rotateSecret($id)` | `POST /v1/webhooks/{id}/rotate-secret` |
| `$client->webhooks->test($id)` | `POST /v1/webhooks/{id}/test` |
| `$client->webhooks->listDeliveries($id, status:, cursor:, limit:)`, `->listAllDeliveries(...)` | `GET /v1/webhooks/{id}/deliveries` |
| `$client->webhooks->resendDelivery($id, $deliveryId)` | `POST .../deliveries/{deliveryId}/resend` |
| `$client->events->list(type:, since:, cursor:, limit:)`, `->listAll(...)` | `GET /v1/events` |
| `$client->moderation->getSettings()`, `->updateSettings($patch)` | `/v1/moderation/settings` |
| `$client->moderation->listIncidents(region:, room:, since:, cursor:, limit:)`, `->listAllIncidents(...)` | `GET /v1/moderation/incidents` |

`list` returns one `Page` (`data`, `nextCursor`; `nextCursor` is `null` on the last page).
`listAll` is a Generator over every item; it fetches the next page only when the loop gets
there. `since` takes a `DateTimeInterface` or an RFC 3339 string. Every method takes a last
argument `options: new RequestOptions(timeoutMs: ..., maxRetries: ...)`.

Client arguments:

| Argument | Default | |
| --- | --- | --- |
| `apiSecret` | required | `pum_sk_...` |
| `baseUrl` | `https://api.purpleume.com` | `http://` is accepted for loopback hosts only, unless `allowInsecureHttp: true` |
| `timeoutMs` | `30000` | Time limit of one attempt |
| `maxRetries` | `2` | `0` disables retries |
| `transport` | `CurlTransport` | Inject your own `Purpleume\Http\Transport` (proxy, instrumentation, tests). `new CurlTransport([CURLOPT_PROXY => ...])` passes extra curl options |
| `userAgent` | | Appended to `purpleume-php/<version>` |

## Receive and verify a webhook

purpleUMe POSTs each event as JSON with a `Purpleume-Signature: t=<unix>,v1=<hex>` header.
`Webhook::verify` checks the signature in constant time, rejects timestamps more than 5 minutes
old or in the future, accepts either secret while a rotation overlaps (two `v1` values), and
returns a `WebhookEvent` (`id`, `type`, `created`, `region`, `project`, `apiVersion`, `data`).
It throws a `WebhookSignatureException` (`reason`: `format`, `mismatch`, `expired` or `payload`)
otherwise.

**The signature covers the raw bytes of the body.** Verify the body as received; re-encoding a
decoded body does not reproduce it.

Plain PHP:

```php
use Purpleume\Exception\WebhookSignatureException;
use Purpleume\Webhook;

$secret = (string) getenv('PURPLEUME_WEBHOOK_SECRET'); // whsec_..., shown once when the endpoint is created

try {
    // Reads php://input and the Purpleume-Signature header from $_SERVER.
    $event = Webhook::verifyRequest($secret);
} catch (WebhookSignatureException $e) {
    http_response_code(400);
    exit;
}

switch ($event->type) {
    case 'participant.joined':
        error_log($event->data['participant']['identity'] . ' joined ' . $event->data['room']['name']);
        break;
    case 'moderation.flagged':
        error_log($event->data['category'] . ' ' . $event->data['score'] . ' ' . $event->data['action']);
        break;
    default:
        break; // keep a default: new event types can appear
}
http_response_code(204);
```

With a framework, pass the raw body and the header yourself:

```php
// Laravel
$event = Webhook::verify($request->getContent(), $request->header('Purpleume-Signature'), $secret);

// Symfony
$event = Webhook::verify($request->getContent(), $request->headers->get('Purpleume-Signature'), $secret);

// PSR-7
$event = Webhook::verify((string) $request->getBody(), $request->getHeaderLine('Purpleume-Signature'), $secret);
```

Rules of the road:

- Answer `2xx` within 10 seconds; anything else is retried (up to 8 attempts over about a day).
  Do slow work after responding.
- Deliveries are not ordered and may repeat. De-duplicate on `$event->id`, which never changes
  across retries and resends.
- Missed something? `$client->events->listAll(since: ...)` lists the last 30 days.
- `Webhook::verify($rawBody, $signatureHeader, $secret, tolerance: 300, now: ...)` is the
  underlying function; `Webhook::verifySignature(...)` checks the signature only.
  `Webhook::sign($body, $secret, $timestamp)` produces a valid header, for tests of your own receiver.
- `verifyRequest` reads at most 1 MiB (`maxBytes:`) and throws `BodyTooLargeException` beyond it: answer 413.
- An empty `secret` throws: a missing environment variable must not turn verification off.

Event types (`Purpleume\EVENT_TYPES`; `Purpleume\isKnownEventType($type)`):

| `type` | `data` |
| --- | --- |
| `room.started`, `room.finished` | `room` (`usage` on `room.finished`) |
| `participant.joined`, `participant.left` | `room`, `participant` (`reason`, `durationSeconds` on `participant.left`) |
| `track.published`, `track.unpublished` | `room`, `participant`, `track` |
| `moderation.flagged` | `room`, `participant`, `category`, `score`, `action` ... |
| `moderation.unavailable`, `moderation.recovered` | the region's moderation availability |
| `moderation.paused` | the account's moderation was paused: `account`, `reason` (`quota`, `review`, or a value added later), `room` (or `null`), `resumesAt` (or `null`); with the monthly limit also `usedMinutes` and `limitMinutes`. No video is analysed; it keeps flowing with fail mode `open` and is held back with `closed`. `$event->region` is `null` when `room` is |
| `moderation.resumed` | `account`, `reason` (of the pause that ended), `room` (or `null`) |
| `usage.free_tier_threshold` | `meter`, `percent`, `used`, `included`, and the billing period `periodStart` / `periodEnd`; `$event->region` is `null` |
| `webhook.test` | `message` |

## Error handling and retries

```php
use Purpleume\Exception\ApiException;
use Purpleume\Exception\ConnectionException;
use Purpleume\Exception\ValidationException;

try {
    $room = $client->rooms->get('standup');
} catch (ApiException $e) {
    // $e->errorCode   stable, machine-readable: 'not_found', 'rate_limited', 'forbidden', ...
    // $e->status      HTTP status
    // $e->getMessage() for humans; may change
    // $e->requestId   quote it when contacting support
    // $e->retryAfter  seconds the server asked to wait (429, sometimes 503)
    if ($e->errorCode === 'not_found') {
        $room = null; // the room is not active
    } else {
        throw $e;
    }
} catch (ConnectionException $e) {
    // $e->errorCode: 'network_error' | 'timeout'
    throw $e;
} catch (ValidationException $e) {
    // $e->field: the argument the SDK rejected before sending anything
    throw $e;
}
```

The documented REST codes are in `Purpleume\API_ERROR_CODES`: `invalid_request`, `unauthorized`,
`forbidden`, `account_suspended`, `not_found`, `rate_limited`, `limit_exceeded`, `region_unknown`,
`region_at_capacity`, `moderation_unavailable_in_region`, `plan_resolution_limit`,
`payment_method_required`, `webhook_disabled` (409: test send or resend to a disabled endpoint),
`internal` and `unavailable`. The API may add codes: an unknown code is passed through unchanged in
`$e->errorCode` (`Purpleume\isKnownApiErrorCode($e->errorCode)` is then `false`), so decide on it by
`$e->status`. A response the SDK cannot read (a 2xx that is not JSON, or a body larger than
16 MiB) is an `ApiException` with code `invalid_response` and the response's status, as in the
other server SDKs.

Every exception extends `Purpleume\Exception\PurpleumeException` and has an `errorCode` (PHP keeps
`getCode()` for integers; it is `0`). The API secret is never logged and never part of an
exception message; a client or an `AccessToken` passed to `var_dump`, `print_r` or `var_export`
does not show it, and neither can be serialized.

What is retried automatically (at most `maxRetries` times, default 2):

| Situation | Retried for | Wait |
| --- | --- | --- |
| `429` | every method (the request was not processed) | `Retry-After`; if it exceeds 60 s the exception is thrown instead |
| `5xx`, network error, timeout | `GET`, `DELETE`, `PATCH`, and the two `POST`s that are safe to repeat: `tokens->create` and `participants->mute` | 0.5 s, 1 s, 2 s ... capped at 8 s, with jitter; at least `Retry-After` if the response has one |
| other `4xx`, redirects | never | |

`webhooks->create`, `webhooks->rotateSecret`, `webhooks->test`, `webhooks->resendDelivery` and
`rooms->sendMessage` are **not** repeated after a `5xx` or a network error, because the first
attempt may have taken effect (a second endpoint, a second rotation that discards the first new
secret, a duplicate delivery). After such an error, look before trying again (`webhooks->list()`,
`listDeliveries`).

`rooms->close`, `participants->remove` (without `ban`) and `webhooks->delete` return normally when
a retry gets `404` after a `5xx` or a network error: the first attempt did the work. A `404` at
the first attempt, or after a kick with `ban: true` (the ban may not have been written), is thrown
as `not_found`.

## Example

[`examples/server.php`](examples/server.php) is a complete token server and webhook receiver on
PHP's built-in web server:

```sh
composer install
PURPLEUME_API_SECRET=pum_sk_... PURPLEUME_WEBHOOK_SECRET=whsec_... php -S 127.0.0.1:3000 examples/server.php
curl 'http://127.0.0.1:3000/token?room=standup&identity=user-42'
```

## Notes on the token format

Tokens are EdDSA (Ed25519) JWTs. The signing key is not the API key secret but an Ed25519 key
derived from it: `keyMaterial = HMAC-SHA256(secret, "rtc-token-v1")` (`Purpleume\deriveTokenKeyMaterial`),
then the 32-byte seed `HMAC-SHA256(keyMaterial, "rtc-token-ed25519-v1")` (`Purpleume\deriveSigningSeed`).
The key material signs tokens: keep it as secret as the API secret. purpleUMe's media servers hold
only the public key (`$accessToken->publicKey`, `Purpleume\derivePublicKey`), which verifies tokens
but cannot create them. The key id (`key_<ULID>`) in `kid` and `iss` is taken from the secret
(`pum_sk_<ULID>_<random>`). Signing uses ext-sodium. Ed25519 signatures are deterministic, so for
a given input the SDK produces exactly the bytes the purpleUMe server and the other server SDKs
produce (same claim order, same JSON escaping, including `\u2028` / `\u2029` and `{}` for empty
grants). `name` and `metadata` must be valid UTF-8: invalid bytes are rejected rather than signed
differently.

## Development

```sh
composer install
vendor/bin/phpunit    # token and signature vectors, REST client against a fake transport
vendor/bin/phpstan    # level max
```

`tests/data/` holds copies of the canonical test vectors of the purpleUMe server and of the Go
SDK's extra token vectors. Inside the main repository, a test fails when a copy differs from its
source.

## License

Apache License 2.0 (`Apache-2.0`). Copyright 2026 Purple Computer, Inc. See [`LICENSE`](LICENSE) and [`NOTICE`](NOTICE).
