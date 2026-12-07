<?php

declare(strict_types=1);

namespace Purpleume\Exception;

/**
 * An error response of the REST API.
 *
 * `errorCode` is the stable code of the API (see `Purpleume\API_ERROR_CODES`). It is kept as sent
 * even when this version does not know it; `unknown` when the response carried no error envelope
 * (a proxy answered) and the status maps to no code; `invalid_response` when the SDK could not
 * read the response (a 2xx that is not JSON, or a body larger than 16 MiB).
 */
final class ApiException extends PurpleumeException
{
    /**
     * @param int         $status     HTTP status
     * @param string|null $requestId  identifies the request in purpleUMe's logs; quote it to support
     * @param int|null    $retryAfter seconds the server asked to wait (429, sometimes 503)
     */
    public function __construct(
        string $errorCode,
        string $message,
        public readonly int $status,
        public readonly ?string $requestId = null,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($errorCode, $message, $previous);
    }
}
