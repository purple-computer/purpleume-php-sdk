<?php

declare(strict_types=1);

namespace Purpleume;

/** Shortest lifetime of a connection token in seconds. */
const MIN_TTL = 60;
/** Lifetime of a connection token when `ttl` is left out. */
const DEFAULT_TTL = 3600;
/** Longest lifetime of a connection token in seconds. */
const MAX_TTL = 86400;
/** Region of a locally signed token when `region` is left out: purpleUMe places the room. */
const DEFAULT_REGION = 'global';
/** Longest display name, in characters (code points). */
const MAX_NAME_LENGTH = 128;
/** Longest metadata string, in characters (code points). */
const MAX_METADATA_LENGTH = 1024;

/**
 * Error codes of the REST API. The list can grow: an unknown code is passed through as sent.
 */
const API_ERROR_CODES = [
    'invalid_request',
    'unauthorized',
    'forbidden',
    'account_suspended',
    'not_found',
    'rate_limited',
    'limit_exceeded',
    'region_unknown',
    'region_at_capacity',
    'moderation_unavailable_in_region',
    'plan_resolution_limit',
    'payment_method_required',
    'webhook_disabled',
    'internal',
    'unavailable',
];

/**
 * Event types this version of the SDK knows. Webhook deliveries of other types are returned as they are.
 */
const EVENT_TYPES = [
    'room.started',
    'room.finished',
    'participant.joined',
    'participant.left',
    'track.published',
    'track.unpublished',
    'moderation.flagged',
    'moderation.unavailable',
    'moderation.recovered',
    'moderation.paused',
    'moderation.resumed',
    'usage.free_tier_threshold',
    'webhook.test',
];

/**
 * Returns the key id (`key_<ULID>`) of an API key secret (`pum_sk_<ULID>_<random>`).
 * The exception never contains the secret.
 *
 * @throws Exception\ValidationException
 */
function keyIdFromSecret(string $apiSecret): string
{
    return Token::keyIdFromSecret($apiSecret);
}

/**
 * Returns `HMAC-SHA256(key = secret, message = "rtc-token-v1")` (32 raw bytes): the input of the
 * signing key. Whoever has it can sign tokens, so keep it as secret as the API secret. It does
 * not verify anything; to verify a token, use derivePublicKey().
 */
function deriveTokenKeyMaterial(string $apiSecret): string
{
    return Token::deriveTokenKeyMaterial($apiSecret);
}

/**
 * Returns the 32-byte Ed25519 seed of the signing key (raw bytes):
 * `HMAC-SHA256(key = deriveTokenKeyMaterial(secret), message = "rtc-token-ed25519-v1")`.
 */
function deriveSigningSeed(string $apiSecret): string
{
    return Token::deriveSigningSeed($apiSecret);
}

/**
 * Returns the Ed25519 public key that verifies the tokens of an API key, as base64url without
 * padding (what purpleUMe's media servers hold).
 */
function derivePublicKey(string $apiSecret): string
{
    return Token::derivePublicKey($apiSecret);
}

/** Reports whether `$s` is a legal room name. */
function isValidRoom(mixed $s): bool
{
    return Token::isValidRoom($s);
}

/** Reports whether `$s` is a legal participant identity. */
function isValidIdentity(mixed $s): bool
{
    return Token::isValidIdentity($s);
}

/** Reports whether `$s` has the shape of a region id (`global`, `sjc`, `ams1`). */
function isValidRegion(mixed $s): bool
{
    return Token::isValidRegion($s);
}

/**
 * Returns the header and claims of a token WITHOUT verifying the signature or the expiry.
 * A debugging aid: never base a decision on its result.
 *
 * @throws Exception\ValidationException when the string is not a connection token
 */
function decodeToken(string $token): DecodedToken
{
    return Token::decode($token);
}

/**
 * Mints one token: shorthand for `(new AccessToken($apiSecret))->mint(...)`, with the same
 * arguments as AccessToken::mint().
 *
 * @param Grants|array<string, mixed>|null      $grants
 * @param string|null                          $maxResolution  `audio`, `720p`, `1080p` or `2160p`; '' or null for not set
 * @param string|null                          $moderationMode `auto` or `fixed`; '' or null for not set
 *
 * @throws Exception\ValidationException
 */
function createToken(
    #[\SensitiveParameter] string $apiSecret,
    string $room,
    string $identity,
    string $region = DEFAULT_REGION,
    int $ttl = DEFAULT_TTL,
    ?string $name = null,
    ?string $metadata = null,
    Grants|array|null $grants = null,
    ?bool $moderation = null,
    ?string $maxResolution = null,
    ?string $moderationMode = null,
    ?string $jti = null,
    int|float|\DateTimeInterface|null $now = null,
): string {
    return (new AccessToken($apiSecret))->mint(
        room: $room,
        identity: $identity,
        region: $region,
        ttl: $ttl,
        name: $name,
        metadata: $metadata,
        grants: $grants,
        moderation: $moderation,
        maxResolution: $maxResolution,
        moderationMode: $moderationMode,
        jti: $jti,
        now: $now,
    );
}

/**
 * Signs fully specified claims: shorthand for `(new AccessToken($apiSecret))->sign($claims)`.
 *
 * @param array<string, mixed> $claims
 *
 * @throws Exception\ValidationException
 */
function signClaims(string $apiSecret, array $claims): string
{
    return (new AccessToken($apiSecret))->sign($claims);
}

/**
 * Whether `$code` is one of the documented REST codes. An ApiException keeps a code this version
 * does not know as sent; switch on the known ones and fall back to `status` for the rest.
 */
function isKnownApiErrorCode(mixed $code): bool
{
    return \is_string($code) && \in_array($code, API_ERROR_CODES, true);
}

/** Reports whether `$type` is an event type this version of the SDK knows. */
function isKnownEventType(mixed $type): bool
{
    return \is_string($type) && \in_array($type, EVENT_TYPES, true);
}
