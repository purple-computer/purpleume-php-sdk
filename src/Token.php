<?php

declare(strict_types=1);

namespace Purpleume;

use Purpleume\Exception\ValidationException;

/**
 * The connection token format (EdDSA JWT). Use AccessToken and the functions of the namespace
 * (decodeToken(), derivePublicKey() ...) rather than this class.
 *
 * @internal
 */
final class Token
{
    public const AUDIENCE = 'rtc';
    private const DERIVE_LABEL = 'rtc-token-v1';
    private const SIGNING_KEY_LABEL = 'rtc-token-ed25519-v1';
    private const MAX_JTI_LENGTH = 128;
    private const MAX_TOKEN_LENGTH = 16384;

    // The D modifier: `$` must not match before a trailing newline.
    private const ROOM_RE = '/^[A-Za-z0-9_.:-]{1,128}$/D';
    private const IDENTITY_RE = '/^[A-Za-z0-9_.:@-]{1,128}$/D';
    private const REGION_RE = '/^([a-z]{3}[0-9]?|global)$/D';
    // pum_sk_<ULID of the key id>_<random>. The random part is base64url and may itself contain
    // "_"; the ULID has a fixed length, so the split is unambiguous.
    private const SECRET_RE = '/^pum_sk_([0-7][0-9A-HJKMNP-TV-Z]{25})_[A-Za-z0-9_-]{43}$/D';
    private const PRINTABLE_ASCII_RE = '/^[\x21-\x7e]{1,128}$/D';
    private const SOURCES = ['camera', 'microphone', 'screen'];
    private const RESOLUTIONS = ['audio', '720p', '1080p', '2160p'];
    private const MODERATION_MODES = ['auto', 'fixed'];
    private const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    // As the server's encoder (Go, HTML escaping off) writes JSON: compact, non-ASCII raw, "/" raw,
    // < > & raw. json_encode already escapes U+2028 and U+2029 (as Go does) unless
    // JSON_UNESCAPED_LINE_TERMINATORS is given, and writes control characters as \b \t \n \f \r
    // or lowercase \u00xx, as Go does.
    private const JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR;

    private function __construct()
    {
    }

    public static function isValidRoom(mixed $s): bool
    {
        return \is_string($s) && preg_match(self::ROOM_RE, $s) === 1;
    }

    public static function isValidIdentity(mixed $s): bool
    {
        return \is_string($s) && preg_match(self::IDENTITY_RE, $s) === 1;
    }

    public static function isValidRegion(mixed $s): bool
    {
        return \is_string($s) && preg_match(self::REGION_RE, $s) === 1;
    }

    public static function keyIdFromSecret(string $apiSecret): string
    {
        if (preg_match(self::SECRET_RE, $apiSecret, $m) !== 1) {
            throw new ValidationException('apiSecret', 'is not an API key secret (expected "pum_sk_...")');
        }

        return 'key_' . $m[1];
    }

    /**
     * @return non-empty-string 32 bytes
     */
    public static function deriveTokenKeyMaterial(string $apiSecret): string
    {
        return self::nonEmpty(hash_hmac('sha256', self::DERIVE_LABEL, $apiSecret, true));
    }

    /**
     * @return non-empty-string 32 bytes
     */
    public static function deriveSigningSeed(string $apiSecret): string
    {
        return self::nonEmpty(hash_hmac('sha256', self::SIGNING_KEY_LABEL, self::deriveTokenKeyMaterial($apiSecret), true));
    }

    /**
     * @return non-empty-string
     */
    public static function nonEmpty(string $bytes): string
    {
        if ($bytes === '') {
            throw new \LogicException('unexpected empty key');
        }

        return $bytes;
    }

    public static function derivePublicKey(string $apiSecret): string
    {
        $keyPair = sodium_crypto_sign_seed_keypair(self::deriveSigningSeed($apiSecret));

        return self::base64url(sodium_crypto_sign_publickey($keyPair));
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Validates claims with the server's rules and returns the JSON payload, members in wire order.
     *
     * @param array<string, mixed> $c
     */
    public static function payloadJson(string $keyId, array $c): string
    {
        $iss = $c['iss'] ?? null;
        if ($iss !== null && $iss !== $keyId) {
            throw new ValidationException('iss', 'must be the key id of the API secret');
        }
        $aud = $c['aud'] ?? null;
        if ($aud !== null && $aud !== self::AUDIENCE) {
            throw new ValidationException('aud', 'must be "rtc"');
        }
        $sub = $c['sub'] ?? null;
        if (!self::isValidIdentity($sub)) {
            throw new ValidationException('identity', 'must be 1-128 characters of A-Z a-z 0-9 _ . : @ -');
        }
        $jti = $c['jti'] ?? null;
        if (!\is_string($jti) || \strlen($jti) > self::MAX_JTI_LENGTH || preg_match(self::PRINTABLE_ASCII_RE, $jti) !== 1) {
            throw new ValidationException('jti', 'must be 1-128 printable ASCII characters');
        }
        $iat = self::checkSeconds('iat', $c['iat'] ?? null);
        $nbf = self::checkSeconds('nbf', $c['nbf'] ?? null);
        $exp = self::checkSeconds('exp', $c['exp'] ?? null);
        if ($exp <= $iat) {
            throw new ValidationException('exp', 'must be after iat');
        }
        if ($exp - $iat > MAX_TTL) {
            throw new ValidationException('exp', 'exp - iat must not exceed 86400 seconds');
        }
        if ($nbf > $exp) {
            throw new ValidationException('nbf', 'must not be after exp');
        }
        $room = $c['room'] ?? null;
        if (!self::isValidRoom($room)) {
            throw new ValidationException('room', 'must be 1-128 characters of A-Z a-z 0-9 _ . : -');
        }
        $region = $c['region'] ?? null;
        if (!self::isValidRegion($region)) {
            throw new ValidationException('region', 'must be a region id such as "global"');
        }
        $name = self::checkText('name', $c['name'] ?? null, MAX_NAME_LENGTH);
        $metadata = self::checkText('metadata', $c['metadata'] ?? null, MAX_METADATA_LENGTH);
        $moderation = self::checkBoolean('moderation', $c['moderation'] ?? null);
        // Like the server and the other SDKs, an empty maxResolution / moderationMode means
        // "not set" and is left out of the token.
        $maxResolution = self::checkChoice('maxResolution', $c['maxResolution'] ?? null, self::RESOLUTIONS, 'must be "audio", "720p", "1080p" or "2160p"');
        $moderationMode = self::checkChoice('moderationMode', $c['moderationMode'] ?? null, self::MODERATION_MODES, 'must be "auto" or "fixed"');
        $grants = self::checkGrants($c['grants'] ?? null);

        $payload = [
            'iss' => $keyId,
            'aud' => self::AUDIENCE,
            'sub' => $sub,
            'jti' => $jti,
            'iat' => $iat,
            'nbf' => $nbf,
            'exp' => $exp,
            'room' => $room,
            'region' => $region,
        ];
        // Like the server, an empty name or metadata is left out.
        if ($name !== null && $name !== '') {
            $payload['name'] = $name;
        }
        if ($metadata !== null && $metadata !== '') {
            $payload['metadata'] = $metadata;
        }
        if ($grants !== null) {
            // An empty grants object is written as {}, never as [].
            $payload['grants'] = $grants === [] ? new \stdClass() : $grants;
        }
        if ($moderation !== null) {
            $payload['moderation'] = $moderation;
        }
        if ($maxResolution !== null) {
            $payload['maxResolution'] = $maxResolution;
        }
        if ($moderationMode !== null) {
            $payload['moderationMode'] = $moderationMode;
        }

        try {
            return json_encode($payload, self::JSON_FLAGS);
        } catch (\JsonException) {
            // Not reachable: every string was checked to be valid UTF-8 above.
            throw new ValidationException('claims', 'cannot be encoded as JSON');
        }
    }

    /**
     * Signs the claims with the secret key of the key pair and returns the token.
     *
     * @param array<string, mixed>               $claims
     * @param \Closure(string): non-empty-string $signDetached signs a message and returns the raw signature
     */
    public static function sign(string $keyId, \Closure $signDetached, array $claims): string
    {
        $payload = self::payloadJson($keyId, $claims);
        // The key id is "key_" + ULID, so it needs no JSON escaping.
        $header = '{"alg":"EdDSA","typ":"JWT","kid":"' . $keyId . '"}';
        $signingInput = self::base64url($header) . '.' . self::base64url($payload);

        return $signingInput . '.' . self::base64url($signDetached($signingInput));
    }

    /**
     * Returns a ULID for `$ms`: 48 bits of milliseconds, 80 random bits, in Crockford base32.
     */
    public static function newUlid(int $ms): string
    {
        $bytes = substr(pack('J', $ms), 2) . random_bytes(10);
        // 128 bits in 26 characters of 5 bits: the first character holds 3 bits.
        $out = '';
        for ($i = 0; $i < 26; $i++) {
            $v = 0;
            for ($k = 0; $k < 5; $k++) {
                $bit = $i * 5 + $k - 2;
                $v <<= 1;
                if ($bit >= 0 && (\ord($bytes[$bit >> 3]) & (0x80 >> ($bit & 7))) !== 0) {
                    $v |= 1;
                }
            }
            $out .= self::CROCKFORD[$v];
        }

        return $out;
    }

    public static function decode(string $token): DecodedToken
    {
        if ($token === '' || \strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw self::notAToken();
        }
        $parts = explode('.', $token);
        if (\count($parts) !== 3) {
            throw self::notAToken();
        }

        return new DecodedToken(self::decodeSegment($parts[0]), self::decodeSegment($parts[1]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeSegment(string $segment): array
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $segment) !== 1) {
            throw self::notAToken();
        }
        $json = base64_decode(strtr($segment, '-_', '+/'), true);
        if ($json === false) {
            throw self::notAToken();
        }
        try {
            // Decoded twice: once to tell an object from a list, once for the array.
            $object = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
            if (!$object instanceof \stdClass) {
                throw self::notAToken();
            }
            /** @var array<string, mixed> $value */
            $value = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

            return $value;
        } catch (\JsonException) {
            throw self::notAToken();
        }
    }

    private static function notAToken(): ValidationException
    {
        return new ValidationException('token', 'is not a connection token');
    }

    private static function checkSeconds(string $field, mixed $value): int
    {
        if (!\is_int($value) || $value <= 0) {
            throw new ValidationException($field, 'must be a positive integer (Unix seconds)');
        }

        return $value;
    }

    private static function checkText(string $field, mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!\is_string($value)) {
            throw new ValidationException($field, 'must be a string');
        }
        // Invalid UTF-8 cannot be sent; the server would reject or alter it. preg_match_all with
        // the u modifier fails (false) on invalid UTF-8 and otherwise counts code points.
        $count = preg_match_all('/./su', $value);
        if ($count === false || $count > $max) {
            throw new ValidationException($field, "must be well-formed text (UTF-8) of at most {$max} characters");
        }

        return $value;
    }

    private static function checkBoolean(string $field, mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }
        if (!\is_bool($value)) {
            throw new ValidationException($field, 'must be a boolean');
        }

        return $value;
    }

    /**
     * @param list<string> $choices
     */
    private static function checkChoice(string $field, mixed $value, array $choices, string $message): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!\is_string($value) || !\in_array($value, $choices, true)) {
            throw new ValidationException($field, $message);
        }

        return $value;
    }

    /**
     * @return array<string, bool|list<string>>|null
     */
    private static function checkGrants(mixed $grants): ?array
    {
        if ($grants === null) {
            return null;
        }
        if ($grants instanceof Grants) {
            $grants = $grants->toArray();
        } elseif ($grants instanceof \stdClass) {
            $grants = (array) $grants;
        }
        // An array stands for a JSON object; a non-empty list is not one.
        if (!\is_array($grants) || ($grants !== [] && array_is_list($grants))) {
            throw new ValidationException('grants', 'must be a Grants object or an array of publish, subscribe, sources, message');
        }
        $out = [];
        $publish = self::checkBoolean('grants.publish', $grants['publish'] ?? null);
        if ($publish !== null) {
            $out['publish'] = $publish;
        }
        $subscribe = self::checkBoolean('grants.subscribe', $grants['subscribe'] ?? null);
        if ($subscribe !== null) {
            $out['subscribe'] = $subscribe;
        }
        $sources = $grants['sources'] ?? null;
        if ($sources !== null) {
            if (!\is_array($sources) || !array_is_list($sources)) {
                throw new ValidationException('grants.sources', 'must be a list');
            }
            $seen = [];
            foreach ($sources as $s) {
                if (!\is_string($s) || !\in_array($s, self::SOURCES, true) || isset($seen[$s])) {
                    throw new ValidationException('grants.sources', 'has an unknown or repeated source');
                }
                $seen[$s] = true;
            }
            // An empty list is kept: it means no source may be published.
            $out['sources'] = $sources;
        }
        $message = self::checkBoolean('grants.message', $grants['message'] ?? null);
        if ($message !== null) {
            $out['message'] = $message;
        }

        return $out;
    }
}
