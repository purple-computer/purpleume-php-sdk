<?php

declare(strict_types=1);

namespace Purpleume\Exception;

/**
 * A webhook delivery that must not be trusted. `reason`:
 * - `format`: the signature header is missing or malformed,
 * - `mismatch`: no `v1` value matches the body and secret,
 * - `expired`: the timestamp is outside the tolerance window,
 * - `payload`: the signature is good but the body is not an event.
 *
 * `errorCode` is `webhook_signature_<reason>`.
 */
final class WebhookSignatureException extends PurpleumeException
{
    public const FORMAT = 'format';
    public const MISMATCH = 'mismatch';
    public const EXPIRED = 'expired';
    public const PAYLOAD = 'payload';

    /**
     * @param 'format'|'mismatch'|'expired'|'payload' $reason
     */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct('webhook_signature_' . $reason, $message);
    }
}
