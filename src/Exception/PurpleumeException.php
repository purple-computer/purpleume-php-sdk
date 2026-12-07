<?php

declare(strict_types=1);

namespace Purpleume\Exception;

/**
 * Base class of every exception this SDK throws. `errorCode` is machine-readable
 * (`getCode()` stays 0: PHP reserves it for integers).
 */
class PurpleumeException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
