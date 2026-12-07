<?php

declare(strict_types=1);

namespace Purpleume;

use Purpleume\Exception\ApiException;

/**
 * One page of a list.
 */
final class Page
{
    /**
     * @param list<array<string, mixed>> $data       the items, decoded JSON objects
     * @param string|null                $nextCursor cursor of the next page; null on the last page
     */
    public function __construct(
        public readonly array $data,
        public readonly ?string $nextCursor,
    ) {
    }

    /**
     * @internal
     */
    public static function fromResponse(mixed $response, string $what): self
    {
        if (!\is_array($response) || !\is_array($response['data'] ?? null) || !array_is_list($response['data'])) {
            throw new ApiException('invalid_response', "The response of {$what} is not a page.", 200);
        }
        $data = [];
        foreach ($response['data'] as $item) {
            if (!\is_array($item)) {
                throw new ApiException('invalid_response', "The response of {$what} is not a page.", 200);
            }
            /** @var array<string, mixed> $item */
            $data[] = $item;
        }
        $next = $response['nextCursor'] ?? null;

        return new self($data, \is_string($next) && $next !== '' ? $next : null);
    }
}
