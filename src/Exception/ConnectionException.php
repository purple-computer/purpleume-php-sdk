<?php

declare(strict_types=1);

namespace Purpleume\Exception;

/**
 * The request did not get a response. `errorCode` is `network_error`, `timeout` or `aborted`.
 */
final class ConnectionException extends PurpleumeException
{
}
