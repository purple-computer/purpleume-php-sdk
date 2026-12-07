<?php

declare(strict_types=1);

namespace Purpleume;

use Purpleume\Exception\ValidationException;

/**
 * Signs connection tokens locally, without a network call.
 *
 * ```php
 * $at = new AccessToken((string) getenv('PURPLEUME_API_SECRET'));
 * $token = $at->mint(room: 'standup', identity: 'user-42');
 * ```
 */
final class AccessToken
{
    public const MIN_TTL = MIN_TTL;
    public const DEFAULT_TTL = DEFAULT_TTL;
    public const MAX_TTL = MAX_TTL;
    public const DEFAULT_REGION = DEFAULT_REGION;
    public const MAX_NAME_LENGTH = MAX_NAME_LENGTH;
    public const MAX_METADATA_LENGTH = MAX_METADATA_LENGTH;

    /** Id of the API key (`key_...`). */
    public readonly string $keyId;

    /** Ed25519 public key that verifies this key's tokens, base64url without padding. */
    public readonly string $publicKey;

    /**
     * The derived Ed25519 secret keys, by instance. Kept outside the object, so that a key does not
     * show up in var_dump(), print_r(), var_export() or a cast to array.
     *
     * @var \WeakMap<self, non-empty-string>|null
     */
    private static ?\WeakMap $secretKeys = null;

    /**
     * @param string $apiSecret API key secret (`pum_sk_...`). Server-side only.
     *
     * @throws ValidationException when `$apiSecret` is not an API key secret (the message never contains it)
     */
    public function __construct(#[\SensitiveParameter] string $apiSecret)
    {
        $this->keyId = Token::keyIdFromSecret($apiSecret);
        $keyPair = sodium_crypto_sign_seed_keypair(Token::deriveSigningSeed($apiSecret));
        $this->publicKey = Token::base64url(sodium_crypto_sign_publickey($keyPair));
        self::secretKeys()[$this] = Token::nonEmpty(sodium_crypto_sign_secretkey($keyPair));
    }

    /**
     * Returns a signed connection token for one participant in one room.
     *
     * @param string                                  $room           1-128 characters of A-Z a-z 0-9 _ . : -
     * @param string                                  $identity       your id for the participant: 1-128 characters of A-Z a-z 0-9 _ . : @ -
     * @param string                                  $region         normally left out: the default `global` lets purpleUMe place the room.
     *                                                                A locally signed token never falls back to the project's default region
     * @param int                                     $ttl            seconds until the token expires: 60 to 86400
     * @param string|null                             $name           display name shown to other participants (at most 128 characters)
     * @param string|null                             $metadata       opaque string delivered to other participants and in webhooks (at most 1024 characters)
     * @param Grants|array<string, mixed>|null        $grants         what the participant may do; omit to allow everything
     * @param bool|null                               $moderation     `true` turns moderation on for this participant's video; `false` turns it off
     *                                                                if the project allows token overrides
     * @param string|null                             $maxResolution  `audio`, `720p`, `1080p` or `2160p`: the room's maximum resolution; `720p` when omitted. The first participant fixes it
     * @param string|null                             $moderationMode `auto` or `fixed`: the room's moderation mode; the project's setting when omitted. Honoured only
     *                                                                if the project allows token overrides
     * @param string|null                             $jti            token id; default a fresh ULID
     * @param int|float|\DateTimeInterface|null        $now            issue time (Unix seconds or a date); default now. For tests
     *
     * @throws ValidationException before anything is signed
     */
    public function mint(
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
        if ($ttl < MIN_TTL || $ttl > MAX_TTL) {
            throw new ValidationException('ttl', 'must be an integer number of seconds between 60 and 86400');
        }
        if ($now === null) {
            $ms = (int) floor(microtime(true) * 1000);
        } elseif ($now instanceof \DateTimeInterface) {
            $ms = (int) $now->format('Uv');
        } else {
            if (!is_finite((float) $now)) {
                throw new ValidationException('now', 'must be a date or Unix seconds');
            }
            $ms = (int) floor($now * 1000);
        }
        if ($ms <= 0) {
            throw new ValidationException('now', 'must be a date or Unix seconds');
        }
        $iat = intdiv($ms, 1000);

        return Token::sign($this->keyId, $this->signer(), [
            'sub' => $identity,
            'jti' => $jti ?? Token::newUlid($ms),
            'iat' => $iat,
            'nbf' => $iat,
            'exp' => $iat + $ttl,
            'room' => $room,
            'region' => $region,
            'name' => $name,
            'metadata' => $metadata,
            'grants' => $grants,
            'moderation' => $moderation,
            'maxResolution' => $maxResolution,
            'moderationMode' => $moderationMode,
        ]);
    }

    /**
     * Signs fully specified claims. Most callers want mint(); this is for callers that control
     * `jti`, `iat`, `nbf` and `exp` themselves. `iss` and `aud` are filled in (if given, they
     * must be the key id and `rtc`).
     *
     * @param array<string, mixed> $claims `sub`, `jti`, `iat`, `nbf`, `exp`, `room`, `region` and
     *                                     the optional `name`, `metadata`, `grants`, `moderation`,
     *                                     `maxResolution`, `moderationMode`
     *
     * @throws ValidationException
     */
    public function sign(array $claims): string
    {
        return Token::sign($this->keyId, $this->signer(), $claims);
    }

    /**
     * @return \Closure(string): non-empty-string
     */
    private function signer(): \Closure
    {
        $secretKey = self::secretKeys()[$this];

        return static fn (string $message): string => sodium_crypto_sign_detached($message, $secretKey);
    }

    /**
     * @return \WeakMap<self, non-empty-string>
     */
    private static function secretKeys(): \WeakMap
    {
        return self::$secretKeys ??= new \WeakMap();
    }

    /**
     * Not clonable: the key is held by instance.
     */
    private function __clone()
    {
    }

    /**
     * @return array{keyId: string, publicKey: string}
     */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId, 'publicKey' => $this->publicKey];
    }

    public function __serialize(): array
    {
        throw new \LogicException('An AccessToken holds a signing key and cannot be serialized.');
    }
}
