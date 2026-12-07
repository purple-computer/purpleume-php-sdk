<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\RequestOptions;

/**
 * `POST /v1/tokens`: tokens minted by the server. AccessToken does the same locally.
 */
final class TokensApi
{
    /**
     * @param \Closure(Call): mixed $send
     *
     * @internal
     */
    public function __construct(private readonly \Closure $send)
    {
    }

    /**
     * Mints a connection token on the server. Unlike local signing, the server fills in the
     * project's default region and checks the account and the region.
     *
     * @param array<string, mixed> $request `room`, `identity` and the optional `region`, `ttl`,
     *                                      `name`, `metadata`, `grants` (an array or a Grants),
     *                                      `moderation`, `maxResolution`, `moderationMode`
     *
     * @return array<string, mixed> `token`, `expiresAt`, `region`, `rtcUrl`
     */
    public function create(array $request, ?RequestOptions $options = null): array
    {
        // Safe to repeat: minting has no side effect on the server.
        return Result::object(($this->send)(new Call('POST', '/v1/tokens', body: Paths::objects($request, ['grants']), safePost: true, options: $options)), 'POST /v1/tokens');
    }
}
