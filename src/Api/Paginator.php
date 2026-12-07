<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Page;

/**
 * @internal
 */
final class Paginator
{
    private function __construct()
    {
    }

    /**
     * Follows `nextCursor` until the last page.
     *
     * @param \Closure(?string): Page $fetchPage
     *
     * @return \Generator<int, array<string, mixed>, mixed, void>
     */
    public static function all(?string $cursor, \Closure $fetchPage): \Generator
    {
        // Every cursor already followed: one that comes back (A, B, A) would go round for ever.
        $seen = [];
        if ($cursor !== null && $cursor !== '') {
            $seen[$cursor] = true;
        }
        while (true) {
            $page = $fetchPage($cursor);
            foreach ($page->data as $item) {
                yield $item;
            }
            $next = $page->nextCursor;
            if ($next === null || $next === '' || isset($seen[$next])) {
                return;
            }
            $seen[$next] = true;
            $cursor = $next;
        }
    }
}
