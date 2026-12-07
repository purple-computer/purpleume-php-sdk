<?php

declare(strict_types=1);

namespace Purpleume;

/**
 * A verified webhook event. `type` may be one this version of the SDK does not know
 * (isKnownEventType() is then false): keep a default branch.
 */
final class WebhookEvent
{
    /**
     * @param string               $id         unique id of the event; the same across retries and resends: de-duplicate on it
     * @param string               $type       for example `participant.joined`
     * @param int|null             $created    Unix seconds
     * @param string|null          $region     null for project-wide events
     * @param array<string, mixed> $data       the event's data, decoded JSON
     * @param array<string, mixed> $payload    the whole decoded body
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly ?int $created,
        public readonly ?string $region,
        public readonly ?string $project,
        public readonly ?string $apiVersion,
        public readonly array $data,
        public readonly array $payload,
    ) {
    }

    /**
     * @param array<string, mixed> $payload with a non-empty string `id` and `type`
     *
     * @internal
     */
    public static function fromPayload(array $payload): self
    {
        $str = static fn (string $key): ?string => \is_string($payload[$key] ?? null) ? $payload[$key] : null;
        $created = $payload['created'] ?? null;
        $data = $payload['data'] ?? null;
        /** @var array<string, mixed> $data */
        $data = \is_array($data) ? $data : [];

        return new self(
            (string) $str('id'),
            (string) $str('type'),
            \is_int($created) ? $created : null,
            $str('region'),
            $str('project'),
            $str('apiVersion'),
            $data,
            $payload,
        );
    }
}
