<?php

declare(strict_types=1);

namespace Purpleume\Exception;

/**
 * Thrown by `Webhook::verifyRequest()` when the request body exceeds the limit. Answer 413.
 * `errorCode` is `body_too_large`.
 */
final class BodyTooLargeException extends PurpleumeException
{
    public function __construct(public readonly int $limit)
    {
        parent::__construct('body_too_large', "request body is larger than {$limit} bytes");
    }
}
