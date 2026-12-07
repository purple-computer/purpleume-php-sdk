<?php

declare(strict_types=1);

namespace Purpleume\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Purpleume\AccessToken;
use Purpleume\Exception\ValidationException;
use Purpleume\Grants;
use Purpleume\PurpleumeClient;
use Purpleume\Tests\Support\Fixtures;

use function Purpleume\createToken;
use function Purpleume\decodeToken;
use function Purpleume\derivePublicKey;
use function Purpleume\deriveSigningSeed;
use function Purpleume\deriveTokenKeyMaterial;
use function Purpleume\isValidIdentity;
use function Purpleume\isValidRegion;
use function Purpleume\isValidRoom;
use function Purpleume\keyIdFromSecret;
use function Purpleume\signClaims;

use const Purpleume\DEFAULT_REGION;
use const Purpleume\DEFAULT_TTL;
use const Purpleume\MAX_METADATA_LENGTH;
use const Purpleume\MAX_NAME_LENGTH;
use const Purpleume\MAX_TTL;
use const Purpleume\MIN_TTL;

final class TokenTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function canonicalVectors(): array
    {
        return self::vectors('token_vectors.json');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function extraVectors(): array
    {
        return self::vectors('extra_token_vectors.json');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    private static function vectors(string $file): array
    {
        $vectors = Fixtures::readJson(Fixtures::data($file))['vectors'] ?? null;
        self::assertIsArray($vectors);
        $out = [];
        foreach ($vectors as $v) {
            self::assertIsArray($v);
            $name = $v['name'] ?? null;
            self::assertIsString($name);
            /** @var array<string, mixed> $v */
            $out[$name] = [$v];
        }

        return $out;
    }

    private static function segment(string $token, int $i): string
    {
        return Fixtures::base64urlDecode(explode('.', $token)[$i] ?? '');
    }

    /**
     * Asserts that the SDK reproduces a vector byte for byte.
     *
     * @param array<string, mixed> $v
     */
    private function check(array $v): void
    {
        $secret = $v['secret'];
        $claims = $v['claims'];
        $token = $v['token'];
        $payloadJson = $v['payloadJson'];
        self::assertIsString($secret);
        self::assertIsArray($claims);
        self::assertIsString($token);
        self::assertIsString($payloadJson);
        /** @var array<string, mixed> $claims */
        if (isset($v['keyMaterialHex'])) {
            self::assertSame($v['keyMaterialHex'], bin2hex(deriveTokenKeyMaterial($secret)));
        }
        if (isset($v['ed25519SeedHex'])) {
            self::assertSame($v['ed25519SeedHex'], bin2hex(deriveSigningSeed($secret)));
        }
        if (isset($v['publicKey'])) {
            self::assertSame($v['publicKey'], derivePublicKey($secret));
            self::assertSame($v['publicKey'], (new AccessToken($secret))->publicKey);
        }
        self::assertSame($claims['iss'], keyIdFromSecret($secret));
        $signed = signClaims($secret, $claims);
        self::assertSame($payloadJson, self::segment($signed, 1));
        if (isset($v['headerJson'])) {
            self::assertSame($v['headerJson'], self::segment($signed, 0));
        }
        self::assertSame($token, $signed);
        // The signature verifies with the public key alone (what media servers hold).
        [$h, $p, $s] = explode('.', $signed);
        self::assertTrue(sodium_crypto_sign_verify_detached(
            Fixtures::nonEmpty(Fixtures::base64urlDecode($s)),
            "{$h}.{$p}",
            Fixtures::nonEmpty(Fixtures::base64urlDecode(derivePublicKey($secret))),
        ));
        $decoded = decodeToken($signed);
        self::assertSame(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $claims['iss']], $decoded->header);
        self::assertSame($claims, $decoded->claims);
    }

    /**
     * @param array<string, mixed> $v
     */
    #[DataProvider('canonicalVectors')]
    public function testCanonicalVector(array $v): void
    {
        $this->check($v);
    }

    /**
     * @param array<string, mixed> $v
     */
    #[DataProvider('extraVectors')]
    public function testExtraVector(array $v): void
    {
        $this->check($v);
    }

    public function testVectorFilesAreNotEmpty(): void
    {
        self::assertGreaterThanOrEqual(4, \count(self::canonicalVectors()));
        self::assertGreaterThanOrEqual(6, \count(self::extraVectors()));
    }

    public function testMintReproducesTheVectorsWhoseNbfEqualsIat(): void
    {
        $usable = 0;
        foreach (self::canonicalVectors() as $name => [$v]) {
            $c = $v['claims'];
            self::assertIsArray($c);
            if ($c['nbf'] !== $c['iat']) {
                continue;
            }
            $usable++;
            /** @var array<string, mixed> $c */
            $iat = $c['iat'];
            $exp = $c['exp'];
            self::assertIsString($v['secret']);
            self::assertIsInt($iat);
            self::assertIsInt($exp);
            $options = [
                'room' => $c['room'],
                'identity' => $c['sub'],
                'region' => $c['region'],
                'ttl' => $exp - $iat,
                'name' => $c['name'] ?? null,
                'metadata' => $c['metadata'] ?? null,
                'grants' => $c['grants'] ?? null,
                'moderation' => $c['moderation'] ?? null,
                'maxResolution' => $c['maxResolution'] ?? null,
                'moderationMode' => $c['moderationMode'] ?? null,
                'jti' => $c['jti'],
                'now' => $iat,
            ];
            $o = self::mintOptions($options);
            self::assertSame($v['token'], createToken(
                $v['secret'],
                room: $o['room'],
                identity: $o['identity'],
                region: $o['region'],
                ttl: $o['ttl'],
                name: $o['name'],
                metadata: $o['metadata'],
                grants: $o['grants'],
                moderation: $o['moderation'],
                maxResolution: $o['maxResolution'],
                moderationMode: $o['moderationMode'],
                jti: $o['jti'],
                now: $o['now'],
            ), $name);
            $at = new AccessToken($v['secret']);
            $options['now'] = new \DateTimeImmutable('@' . $iat);
            self::assertSame($v['token'], self::mintWith($at, $options), $name);
            // The same with a Grants object.
            if (\is_array($c['grants'] ?? null)) {
                $g = $c['grants'];
                $sources = $g['sources'] ?? null;
                if ($sources !== null) {
                    self::assertIsArray($sources);
                    $sources = array_values(array_map(static fn (mixed $s): string => \is_string($s) ? $s : '', $sources));
                }
                $options['grants'] = new Grants(
                    publish: \is_bool($g['publish'] ?? null) ? $g['publish'] : null,
                    subscribe: \is_bool($g['subscribe'] ?? null) ? $g['subscribe'] : null,
                    sources: $sources,
                    message: \is_bool($g['message'] ?? null) ? $g['message'] : null,
                );
                self::assertSame($v['token'], self::mintWith($at, $options), $name);
            }
        }
        self::assertGreaterThanOrEqual(3, $usable);
    }

    public function testExtraVectorsCoverTheEscapesThatDifferFromPlainJsonEncode(): void
    {
        $payload = static function (string $name): string {
            $v = self::extraVectors()[$name][0] ?? null;
            self::assertIsArray($v);
            self::assertIsString($v['payloadJson']);

            return $v['payloadJson'];
        };
        // U+2028 / U+2029 are escaped, never raw.
        $separators = $payload('line-and-paragraph-separators');
        self::assertStringContainsString('"name":"a\u2028b\u2029c"', $separators);
        self::assertStringNotContainsString("\u{2028}", $separators);
        self::assertStringNotContainsString("\u{2029}", $separators);
        // < > & and / stay raw.
        self::assertStringContainsString('"metadata":"a=1&b=<2>&c=/"', $payload('html-and-slash'));
        // DEL is raw, other control characters are escaped.
        self::assertStringContainsString("\\u001f\x7f end", $payload('control-characters'));
        self::assertStringContainsString('"grants":{},"moderation":false}', $payload('empty-grants-and-false-flags'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function vectorCopies(): array
    {
        return [
            'token_vectors.json' => ['token_vectors.json', 'internal/token/testdata/vectors.json'],
            'signature_vectors.json' => ['signature_vectors.json', 'internal/webhook/testdata/signature_vectors.json'],
            'extra_token_vectors.json' => ['extra_token_vectors.json', 'sdk/go/testdata/extra_token_vectors.json'],
        ];
    }

    /**
     * The files under tests/data are copies. When the main repository is around (this SDK is
     * developed inside it), they must not have drifted.
     */
    #[DataProvider('vectorCopies')]
    public function testVectorCopyEqualsItsSource(string $local, string $source): void
    {
        $sourcePath = Fixtures::repoFile($source);
        if ($sourcePath === null) {
            self::markTestSkipped("{$source} is not here (not inside the main repository)");
        }
        $read = static fn (string $path): string => str_replace("\r\n", "\n", (string) file_get_contents($path));
        self::assertSame($read($sourcePath), $read(Fixtures::data($local)), "tests/data/{$local} differs from {$source}: copy it again");
    }

    public function testConstants(): void
    {
        self::assertSame([60, 3600, 86400, 'global', 128, 1024], [MIN_TTL, DEFAULT_TTL, MAX_TTL, DEFAULT_REGION, MAX_NAME_LENGTH, MAX_METADATA_LENGTH]);
        self::assertSame(MIN_TTL, AccessToken::MIN_TTL);
        self::assertSame(MAX_TTL, AccessToken::MAX_TTL);
        self::assertSame(DEFAULT_REGION, AccessToken::DEFAULT_REGION);
    }

    public function testMintFillsInIssAudJtiIatNbfExp(): void
    {
        $at = new AccessToken(Fixtures::API_SECRET);
        $before = time();
        $decoded = decodeToken($at->mint(room: 'standup', identity: 'user-42', region: 'sjc'));
        $claims = $decoded->claims;
        self::assertSame(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => Fixtures::KEY_ID], $decoded->header);
        self::assertSame(Fixtures::KEY_ID, $claims['iss']);
        self::assertSame('rtc', $claims['aud']);
        self::assertIsInt($claims['iat']);
        self::assertGreaterThanOrEqual($before, $claims['iat']);
        self::assertLessThanOrEqual(time(), $claims['iat']);
        self::assertSame($claims['iat'], $claims['nbf']);
        self::assertSame($claims['iat'] + 3600, $claims['exp']);
        self::assertIsString($claims['jti']);
        self::assertMatchesRegularExpression('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $claims['jti']);
        self::assertSame(['iss', 'aud', 'sub', 'jti', 'iat', 'nbf', 'exp', 'room', 'region'], array_keys($claims));
        self::assertNotSame($claims['jti'], decodeToken($at->mint(room: 'standup', identity: 'user-42'))->claims['jti']);
    }

    public function testRegionDefaultsToGlobal(): void
    {
        $at = new AccessToken(Fixtures::API_SECRET);
        self::assertSame('global', decodeToken($at->mint(room: 'r', identity: 'u'))->claims['region']);
        self::assertSame('global', decodeToken(createToken(Fixtures::API_SECRET, room: 'r', identity: 'u'))->claims['region']);
        self::assertSame('ams', decodeToken($at->mint(room: 'r', identity: 'u', region: 'ams'))->claims['region']);
    }

    public function testUlidEncodesTheTimeInItsFirstTenCharacters(): void
    {
        $now = new \DateTimeImmutable('2026-11-15T00:00:00.123Z');
        $jti = decodeToken((new AccessToken(Fixtures::API_SECRET))->mint(room: 'r', identity: 'u', now: $now))->claims['jti'];
        self::assertIsString($jti);
        $ms = 0;
        foreach (str_split(substr($jti, 0, 10)) as $ch) {
            $ms = $ms * 32 + (int) strpos('0123456789ABCDEFGHJKMNPQRSTVWXYZ', $ch);
        }
        self::assertSame((int) $now->format('Uv'), $ms);
    }

    public function testKeepsTheWireOrderWhateverOrderTheArgumentsComeIn(): void
    {
        $token = (new AccessToken(Fixtures::API_SECRET))->mint(
            moderation: false,
            grants: ['message' => false, 'sources' => ['screen'], 'subscribe' => false, 'publish' => true],
            metadata: 'm',
            name: 'n',
            jti: 'j',
            now: 1794700800,
            room: 'standup',
            identity: 'user-42',
            region: 'sjc',
        );
        self::assertSame(
            '{"iss":"' . Fixtures::KEY_ID . '","aud":"rtc","sub":"user-42","jti":"j","iat":1794700800,"nbf":1794700800,"exp":1794704400,"room":"standup","region":"sjc","name":"n","metadata":"m","grants":{"publish":true,"subscribe":false,"sources":["screen"],"message":false},"moderation":false}',
            self::segment($token, 1),
        );
    }

    public function testEmptyGrantsAreAnObjectAndEmptySourcesStayAList(): void
    {
        $at = new AccessToken(Fixtures::API_SECRET);
        foreach ([[], new Grants()] as $grants) {
            self::assertStringContainsString('"grants":{}', self::segment($at->mint(room: 'r', identity: 'u', grants: $grants), 1));
        }
        // sign() also takes the stdClass of a decoded JSON object.
        $claims = ['sub' => 'u', 'jti' => 'j', 'iat' => 1794700800, 'nbf' => 1794700800, 'exp' => 1794704400, 'room' => 'r', 'region' => 'sjc', 'grants' => new \stdClass()];
        self::assertStringEndsWith('"grants":{}}', self::segment($at->sign($claims), 1));
        self::assertStringContainsString('"grants":{"sources":[]}', self::segment($at->mint(room: 'r', identity: 'u', grants: new Grants(sources: [])), 1));
        self::assertSame('{"publish":false}', json_encode(new Grants(publish: false)));
        self::assertSame('{}', json_encode(new Grants()));
    }

    public function testOmitsEmptyNameAndMetadata(): void
    {
        $claims = decodeToken((new AccessToken(Fixtures::API_SECRET))->mint(room: 'r', identity: 'u', name: '', metadata: ''))->claims;
        self::assertArrayNotHasKey('name', $claims);
        self::assertArrayNotHasKey('metadata', $claims);
    }

    /**
     * @return array<string, array{array<string, mixed>, string|null}>
     */
    public static function validationCases(): array
    {
        $long = str_repeat('a', 129);
        $smile = "\u{1F600}";
        $hiragana = "\u{3042}";

        return [
            'baseline' => [[], null],
            'room empty' => [['room' => ''], 'room'],
            'room with space' => [['room' => 'my room'], 'room'],
            'room with @' => [['room' => 'a@b'], 'room'],
            'room too long' => [['room' => $long], 'room'],
            'room 128' => [['room' => substr($long, 0, 128)], null],
            'room with trailing newline' => [['room' => "standup\n"], 'room'],
            'identity empty' => [['identity' => ''], 'identity'],
            'identity with slash' => [['identity' => 'a/b'], 'identity'],
            'identity with @' => [['identity' => 'a@b.example'], null],
            'identity too long' => [['identity' => $long], 'identity'],
            'identity with trailing newline' => [['identity' => "u\n"], 'identity'],
            'region uppercase' => [['region' => 'SJC'], 'region'],
            'region with digit' => [['region' => 'ams1'], null],
            'region global' => [['region' => 'global'], null],
            'region glob' => [['region' => 'glob'], 'region'],
            'region globals' => [['region' => 'globals'], 'region'],
            'region Global' => [['region' => 'Global'], 'region'],
            'region global with trailing newline' => [['region' => "global\n"], 'region'],
            'ttl 59' => [['ttl' => 59], 'ttl'],
            'ttl 60' => [['ttl' => 60], null],
            'ttl 86400' => [['ttl' => 86400], null],
            'ttl 86401' => [['ttl' => 86401], 'ttl'],
            'name 128 code points (512 bytes)' => [['name' => str_repeat($smile, 128)], null],
            'name 129' => [['name' => str_repeat($hiragana, 129)], 'name'],
            'name with invalid UTF-8' => [['name' => "a\xffb"], 'name'],
            'name with an encoded surrogate' => [['name' => "a\xed\xa0\xbdb"], 'name'],
            'name truncated in a character' => [['name' => substr($smile, 0, 2)], 'name'],
            'metadata 1024' => [['metadata' => str_repeat($hiragana, 1024)], null],
            'metadata 1025' => [['metadata' => str_repeat('m', 1025)], 'metadata'],
            'metadata with invalid UTF-8' => [['metadata' => "\xc0\xaf"], 'metadata'],
            'unknown source' => [['grants' => ['sources' => ['webcam']]], 'grants.sources'],
            'repeated source' => [['grants' => new Grants(sources: ['camera', 'camera'])], 'grants.sources'],
            'sources not a list' => [['grants' => ['sources' => 'camera']], 'grants.sources'],
            'sources a map' => [['grants' => ['sources' => ['a' => 'camera']]], 'grants.sources'],
            'publish not a boolean' => [['grants' => ['publish' => 'yes']], 'grants.publish'],
            'message not a boolean' => [['grants' => ['message' => 1]], 'grants.message'],
            'grants a list' => [['grants' => [true, false]], 'grants'],
            'unknown maxResolution' => [['maxResolution' => '4k'], 'maxResolution'],
            'empty maxResolution' => [['maxResolution' => ''], null],
            'maxResolution 2160p' => [['maxResolution' => '2160p'], null],
            'moderationMode fixed' => [['moderationMode' => 'fixed'], null],
            'moderationMode auto' => [['moderationMode' => 'auto'], null],
            'unknown moderationMode' => [['moderationMode' => 'adaptive'], 'moderationMode'],
            'jti with space' => [['jti' => 'a b'], 'jti'],
            'jti non-ASCII' => [['jti' => $hiragana], 'jti'],
            'jti too long' => [['jti' => $long], 'jti'],
            'jti empty' => [['jti' => ''], 'jti'],
            'now zero' => [['now' => 0], 'now'],
            'now infinite' => [['now' => \INF], 'now'],
        ];
    }

    /**
     * The arguments of mint() in `$o`, checked for their types (the tests pass wrong values on purpose).
     *
     * @param array<string, mixed> $o
     *
     * @return array{room: string, identity: string, region: string, ttl: int, name: ?string, metadata: ?string, grants: Grants|array<string, mixed>|null, moderation: ?bool, maxResolution: ?string, moderationMode: ?string, jti: ?string, now: int|float|\DateTimeInterface|null}
     */
    private static function mintOptions(array $o): array
    {
        $str = static function (string $key, bool $optional) use ($o): ?string {
            $v = $o[$key] ?? null;
            if ($v === null && $optional) {
                return null;
            }
            self::assertIsString($v, $key);

            return $v;
        };
        $grants = $o['grants'] ?? null;
        self::assertTrue($grants === null || $grants instanceof Grants || \is_array($grants));
        /** @var Grants|array<string, mixed>|null $grants */
        $moderation = $o['moderation'] ?? null;
        self::assertTrue($moderation === null || \is_bool($moderation));
        $ttl = $o['ttl'] ?? DEFAULT_TTL;
        self::assertIsInt($ttl);
        $now = $o['now'] ?? null;
        self::assertTrue($now === null || \is_int($now) || \is_float($now) || $now instanceof \DateTimeInterface);

        return [
            'room' => (string) $str('room', false),
            'identity' => (string) $str('identity', false),
            'region' => $str('region', true) ?? DEFAULT_REGION,
            'ttl' => $ttl,
            'name' => $str('name', true),
            'metadata' => $str('metadata', true),
            'grants' => $grants,
            'moderation' => $moderation,
            'maxResolution' => $str('maxResolution', true),
            'moderationMode' => $str('moderationMode', true),
            'jti' => $str('jti', true),
            'now' => $now,
        ];
    }

    /**
     * @param array<string, mixed> $o
     */
    private static function mintWith(AccessToken $at, array $o): string
    {
        $o = self::mintOptions($o);

        return $at->mint(
            room: $o['room'],
            identity: $o['identity'],
            region: $o['region'],
            ttl: $o['ttl'],
            name: $o['name'],
            metadata: $o['metadata'],
            grants: $o['grants'],
            moderation: $o['moderation'],
            maxResolution: $o['maxResolution'],
            moderationMode: $o['moderationMode'],
            jti: $o['jti'],
            now: $o['now'],
        );
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('validationCases')]
    public function testValidation(array $change, ?string $field): void
    {
        $at = new AccessToken(Fixtures::API_SECRET);
        $options = $change + ['room' => 'standup', 'identity' => 'user-42', 'region' => 'sjc'];
        if ($field === null) {
            self::assertNotSame('', self::mintWith($at, $options));

            return;
        }
        try {
            self::mintWith($at, $options);
            self::fail('no exception');
        } catch (ValidationException $e) {
            self::assertSame($field, $e->field);
            self::assertSame('invalid_request', $e->errorCode);
            self::assertStringStartsWith($field . ': ', $e->getMessage());
        }
    }

    public function testSignRejectsAForeignKeyIdAndImpossibleTimes(): void
    {
        $at = new AccessToken(Fixtures::API_SECRET);
        $good = ['sub' => 'u', 'jti' => 'j', 'iat' => 1794700800, 'nbf' => 1794700800, 'exp' => 1794704400, 'room' => 'r', 'region' => 'sjc'];
        self::assertNotSame('', $at->sign($good));
        self::assertNotSame('', $at->sign($good + ['iss' => Fixtures::KEY_ID, 'aud' => 'rtc']));
        $bad = [
            ['iss' => 'key_01JCM4W0X1Y2Z3A4B5C6D7E8F9'],
            ['aud' => 'api'],
            ['exp' => 1794700800],
            ['exp' => 1794700800 + 86401],
            ['nbf' => 1794704401],
            ['iat' => 0],
            ['iat' => 1794700800.5],
            ['iat' => '1794700800'],
            ['sub' => null],
            ['room' => 7],
            ['moderation' => 1],
            ['name' => 7],
        ];
        foreach ($bad as $change) {
            try {
                $at->sign($change + $good);
                self::fail('accepted ' . json_encode($change));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsAnythingThatIsNotAnApiKeySecretWithoutEchoingIt(): void
    {
        $bad = [
            '',
            'whsec_abc',
            'pum_sk_',
            'pum_sk_01JCM4T8Z2Q0V7N3K5R9XB6DYE',
            'pum_sk_01JCM4T8Z2Q0V7N3K5R9XB6DYE_',
            'pum_sk_81JCM4T8Z2Q0V7N3K5R9XB6DYE_SUPERSECRETVALUE',
            'pum_sk_01JCM4T8Z2Q0V7N3K5R9XB6DY_SUPERSECRETVALUE',
            'pum_sk_01JCM4T8Z2Q0V7N3K5R9XB6DYE_SUPER SECRET',
            'pum_sk_01JCM4T8Z2Q0V7N3K5R9XB6DYE_SUPERSECRETAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
            'pum_sk_01JCM4T8Z2Q0V7N3K5R9XB6DYE_SUPERSECRETAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
            "pum_sk_01JCM4T8Z2Q0V7N3K5R9XB6DYE_SUPERSECRETAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA\n",
        ];
        $makers = [
            static fn (string $s): mixed => new AccessToken($s),
            static fn (string $s): mixed => new PurpleumeClient($s),
            static fn (string $s): mixed => createToken($s, room: 'r', identity: 'u', region: 'sjc'),
            static fn (string $s): mixed => keyIdFromSecret($s),
        ];
        foreach ($bad as $secret) {
            foreach ($makers as $make) {
                try {
                    $make($secret);
                    self::fail('accepted ' . json_encode($secret));
                } catch (ValidationException $e) {
                    self::assertSame('apiSecret', $e->field);
                    self::assertStringNotContainsString('SUPER', $e->getMessage());
                    self::assertStringNotContainsString('SUPER', (string) $e);
                }
            }
        }
    }

    public function testDoesNotRevealTheSecretOrTheDerivedKeyWhenPrinted(): void
    {
        $keyMaterialHex = bin2hex(deriveTokenKeyMaterial(Fixtures::API_SECRET));
        $seed = deriveSigningSeed(Fixtures::API_SECRET);
        $secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(Fixtures::nonEmpty($seed)));
        foreach ([new AccessToken(Fixtures::API_SECRET), new PurpleumeClient(Fixtures::API_SECRET)] as $value) {
            ob_start();
            var_dump($value);
            $dump = (string) ob_get_clean();
            $texts = [
                $dump,
                print_r($value, true),
                var_export($value, true),
                print_r((array) $value, true),
                (string) json_encode($value),
            ];
            foreach ($texts as $text) {
                self::assertStringNotContainsString('AAECAwQF', $text);
                self::assertStringNotContainsString(substr($keyMaterialHex, 0, 16), $text);
                self::assertStringNotContainsString(substr(bin2hex($seed), 0, 16), $text);
                self::assertStringNotContainsString(substr($seed, 0, 8), $text);
                self::assertStringNotContainsString(substr($secretKey, 0, 8), $text);
            }
            try {
                serialize($value);
                self::fail('serialized');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDecodeRejectsStringsThatAreNotTokens(): void
    {
        foreach (['', 'a.b', 'a.b.c.d', '!!!.e30.sig', 'e30.bm90LWpzb24.sig', 'bnVsbA.e30.sig', 'W10.e30.sig', str_repeat('x', 20000)] as $token) {
            try {
                decodeToken($token);
                self::fail('decoded ' . substr($token, 0, 20));
            } catch (ValidationException $e) {
                self::assertSame('token', $e->field);
            }
        }
    }

    public function testDecodeDoesNotVerify(): void
    {
        $token = createToken(Fixtures::API_SECRET, room: 'r', identity: 'u', region: 'sjc');
        $broken = substr($token, 0, (int) strrpos($token, '.')) . '.AAAA';
        self::assertSame('u', decodeToken($broken)->claims['sub']);
    }

    public function testEmptyMaxResolutionAndModerationModeMeanNotSet(): void
    {
        $at = new AccessToken(Fixtures::API_SECRET);
        $options = ['room' => 'r', 'identity' => 'u', 'region' => 'sjc', 'jti' => 'j', 'now' => 1794700800];
        $empty = self::mintWith($at, $options + ['maxResolution' => '', 'moderationMode' => '']);
        $claims = decodeToken($empty)->claims;
        self::assertArrayNotHasKey('maxResolution', $claims);
        self::assertArrayNotHasKey('moderationMode', $claims);
        self::assertSame(createToken(Fixtures::API_SECRET, room: 'r', identity: 'u', region: 'sjc', jti: 'j', now: 1794700800), $empty);
    }

    public function testFormatChecks(): void
    {
        self::assertTrue(isValidRoom('town.hall:2026-11_a'));
        self::assertFalse(isValidRoom('a b'));
        self::assertFalse(isValidRoom(null));
        self::assertTrue(isValidIdentity('viewer:7@example.com'));
        self::assertFalse(isValidIdentity('a/b'));
        self::assertTrue(isValidRegion('sjc'));
        self::assertTrue(isValidRegion('ams1'));
        self::assertFalse(isValidRegion('ams12'));
        self::assertFalse(isValidRegion('us-east'));
        self::assertTrue(isValidRegion('global'));
        foreach (['glob', 'globals', 'Global', "global\n"] as $bad) {
            self::assertFalse(isValidRegion($bad), $bad);
        }
    }
}
