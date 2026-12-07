<?php

declare(strict_types=1);

namespace Purpleume;

/**
 * Per-call options, accepted as the last argument (`options:`) of every REST method.
 */
final class RequestOptions
{
    /**
     * @param int|null $timeoutMs  overrides the client's `timeoutMs` for this call
     * @param int|null $maxRetries overrides the client's `maxRetries` for this call
     */
    public function __construct(
        public readonly ?int $timeoutMs = null,
        public readonly ?int $maxRetries = null,
    ) {
    }
}
