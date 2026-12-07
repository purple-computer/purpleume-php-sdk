<?php

declare(strict_types=1);

namespace Purpleume\Exception;

/**
 * An input the SDK rejected before doing anything. `errorCode` is `invalid_request`.
 */
final class ValidationException extends PurpleumeException
{
    /**
     * @param string $field the offending argument, for example `room` or `grants.sources`
     */
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct('invalid_request', $field . ': ' . $message);
    }
}
