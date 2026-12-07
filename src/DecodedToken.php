<?php

declare(strict_types=1);

namespace Purpleume;

/**
 * The header and claims of a connection token, as returned by decodeToken(). Not verified.
 */
final class DecodedToken
{
    /**
     * @param array<string, mixed> $header `alg`, `typ`, `kid`
     * @param array<string, mixed> $claims in the order of the token: `iss`, `aud`, `sub`, `jti`,
     *                                     `iat`, `nbf`, `exp`, `room`, `region`, then the optional ones
     */
    public function __construct(
        public readonly array $header,
        public readonly array $claims,
    ) {
    }
}
