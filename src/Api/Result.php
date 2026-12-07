<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Exception\ApiException;

/**
 * Shapes of decoded responses.
 *
 * @internal
 */
final class Result
{
    private function __construct()
    {
    }

    /**
     * @return array<string, mixed>
     */
    public static function object(mixed $response, string $what): array
    {
        if (!\is_array($response)) {
            throw new ApiException('invalid_response', "The response of {$what} is not a JSON object.", 200);
        }

        /** @var array<string, mixed> $response */
        return $response;
    }

    /**
     * The `data` list of a `{ "data": [...] }` response.
     *
     * @return list<array<string, mixed>>
     */
    public static function data(mixed $response, string $what): array
    {
        $data = \is_array($response) ? ($response['data'] ?? null) : null;
        if (!\is_array($data) || !array_is_list($data)) {
            throw new ApiException('invalid_response', "The response of {$what} has no data list.", 200);
        }
        $out = [];
        foreach ($data as $item) {
            if (!\is_array($item)) {
                throw new ApiException('invalid_response', "The response of {$what} has no data list.", 200);
            }
            /** @var array<string, mixed> $item */
            $out[] = $item;
        }

        return $out;
    }
}
