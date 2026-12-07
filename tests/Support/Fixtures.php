<?php

declare(strict_types=1);

namespace Purpleume\Tests\Support;

final class Fixtures
{
    public const API_SECRET = 'pum_sk_01JCM4T8Z2Q0V7N3K5R9XB6DYE_AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8';
    public const KEY_ID = 'key_01JCM4T8Z2Q0V7N3K5R9XB6DYE';

    public static function data(string $name): string
    {
        return \dirname(__DIR__) . '/data/' . $name;
    }

    /**
     * A file of the repository this SDK is developed in (as sdk/php), or null when the SDK is not
     * inside it (an export, an installed package).
     */
    public static function repoFile(string $relative): ?string
    {
        $root = \dirname(__DIR__, 4);
        if (realpath($root . '/sdk/php') !== realpath(\dirname(__DIR__, 2))) {
            return null;
        }
        $path = $root . '/' . $relative;

        return is_file($path) ? $path : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function readJson(string $path): array
    {
        $text = file_get_contents($path);
        if ($text === false) {
            throw new \RuntimeException("cannot read {$path}");
        }
        $value = json_decode($text, true, 512, \JSON_THROW_ON_ERROR);
        if (!\is_array($value)) {
            throw new \RuntimeException("{$path} is not a JSON object");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return non-empty-string
     */
    public static function nonEmpty(string $s): string
    {
        if ($s === '') {
            throw new \RuntimeException('empty');
        }

        return $s;
    }

    public static function base64urlDecode(string $s): string
    {
        $out = base64_decode(strtr($s, '-_', '+/'), true);
        if ($out === false) {
            throw new \RuntimeException('not base64url');
        }

        return $out;
    }
}
