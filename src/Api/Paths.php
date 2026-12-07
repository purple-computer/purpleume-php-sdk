<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Exception\ValidationException;
use Purpleume\Token;

/**
 * Validated, escaped path segments and query values.
 *
 * @internal
 */
final class Paths
{
    private function __construct()
    {
    }

    public static function room(string $room): string
    {
        if (!Token::isValidRoom($room)) {
            throw new ValidationException('room', 'must be 1-128 characters of A-Z a-z 0-9 _ . : -');
        }

        return '/v1/rooms/' . rawurlencode($room);
    }

    public static function participant(string $room, string $identity): string
    {
        $base = self::room($room);
        if (!Token::isValidIdentity($identity)) {
            throw new ValidationException('identity', 'must be 1-128 characters of A-Z a-z 0-9 _ . : @ -');
        }

        return $base . '/participants/' . rawurlencode($identity);
    }

    public static function id(string $field, string $id): string
    {
        if ($id === '' || \strlen($id) > 128) {
            throw new ValidationException($field, 'is required');
        }

        return rawurlencode($id);
    }

    public static function webhook(string $webhookId): string
    {
        return '/v1/webhooks/' . self::id('webhookId', $webhookId);
    }

    /**
     * A date as RFC 3339 in UTC with milliseconds; a string is passed as it is.
     */
    public static function since(\DateTimeInterface|string|null $value): ?string
    {
        if ($value === null || \is_string($value)) {
            return $value;
        }

        return \DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Turns empty arrays of the members that are JSON objects into objects, so that they are
     * sent as {} and not as [].
     *
     * @param array<string, mixed> $body
     * @param list<string>         $objectMembers
     *
     * @return array<string, mixed>
     */
    public static function objects(array $body, array $objectMembers): array
    {
        foreach ($objectMembers as $member) {
            if (isset($body[$member]) && $body[$member] === []) {
                $body[$member] = new \stdClass();
            }
        }

        return $body;
    }
}
