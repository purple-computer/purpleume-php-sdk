<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\RequestOptions;

/**
 * One REST call, before it is sent.
 *
 * @internal
 */
final class Call
{
    /**
     * @param 'GET'|'POST'|'PATCH'|'DELETE'                $method
     * @param string                                       $path       starts with `/v1/`; segments already escaped
     * @param array<string, string|int|bool|null>          $query      null and '' members are left out
     * @param array<string, mixed>|null                    $body       sent as JSON; null members at the top are left out
     * @param bool                                         $safePost   a POST that may be repeated after a 5xx or a network
     *                                                                 error because repeating it changes nothing (minting a
     *                                                                 token, setting a mute state). Other POSTs are retried
     *                                                                 only on 429, where the server did not process them
     * @param bool                                         $public     carries no Authorization header
     * @param bool                                         $goneIsDone a DELETE whose end state is "it is not there": a 404
     *                                                                 after a try that may have gone through (a 5xx, a
     *                                                                 network failure) means that try did it
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly ?array $body = null,
        public readonly bool $safePost = false,
        public readonly bool $public = false,
        public readonly bool $goneIsDone = false,
        public readonly ?RequestOptions $options = null,
    ) {
    }
}
