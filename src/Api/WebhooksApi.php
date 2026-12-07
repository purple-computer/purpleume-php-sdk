<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Page;
use Purpleume\RequestOptions;

final class WebhooksApi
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
     * Every webhook endpoint of the project.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?RequestOptions $options = null): array
    {
        return Result::data(($this->send)(new Call('GET', '/v1/webhooks', options: $options)), 'GET /v1/webhooks');
    }

    /**
     * Adds an endpoint. The signing secret is in this response only. Not retried after a server
     * or network error (a retry could create a second endpoint); on such an error, list() before
     * trying again.
     *
     * @param array<string, mixed> $input `url` and the optional `events`, `description`, `enabled`
     *
     * @return array<string, mixed> the endpoint with its `secret`
     */
    public function create(array $input, ?RequestOptions $options = null): array
    {
        return Result::object(($this->send)(new Call('POST', '/v1/webhooks', body: $input, options: $options)), 'POST /v1/webhooks');
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $webhookId, ?RequestOptions $options = null): array
    {
        $path = Paths::webhook($webhookId);

        return Result::object(($this->send)(new Call('GET', $path, options: $options)), "GET {$path}");
    }

    /**
     * Changes the fields that are set.
     *
     * @param array<string, mixed> $patch `url`, `events`, `description`, `enabled`
     *
     * @return array<string, mixed>
     */
    public function update(string $webhookId, array $patch, ?RequestOptions $options = null): array
    {
        $path = Paths::webhook($webhookId);

        return Result::object(($this->send)(new Call('PATCH', $path, body: $patch, options: $options)), "PATCH {$path}");
    }

    public function delete(string $webhookId, ?RequestOptions $options = null): void
    {
        ($this->send)(new Call('DELETE', Paths::webhook($webhookId), goneIsDone: true, options: $options));
    }

    /**
     * Returns a new signing secret. For 24 hours deliveries are signed with both the old and the
     * new secret. Never retried after a server or network error: a second rotation would discard
     * the secret of the first.
     *
     * @return array<string, mixed> the endpoint with its new `secret`
     */
    public function rotateSecret(string $webhookId, ?RequestOptions $options = null): array
    {
        $path = Paths::webhook($webhookId) . '/rotate-secret';

        return Result::object(($this->send)(new Call('POST', $path, options: $options)), "POST {$path}");
    }

    /**
     * Queues a `webhook.test` event for this endpoint.
     *
     * @return array<string, mixed> the delivery
     */
    public function test(string $webhookId, ?RequestOptions $options = null): array
    {
        $path = Paths::webhook($webhookId) . '/test';

        return Result::object(($this->send)(new Call('POST', $path, options: $options)), "POST {$path}");
    }

    /**
     * One page of delivery attempts (kept 30 days).
     *
     * @param 'pending'|'succeeded'|'failed'|'retrying'|null $status
     */
    public function listDeliveries(string $webhookId, ?string $status = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): Page
    {
        $path = Paths::webhook($webhookId) . '/deliveries';

        return Page::fromResponse(($this->send)(new Call('GET', $path, ['status' => $status, 'cursor' => $cursor, 'limit' => $limit], options: $options)), "GET {$path}");
    }

    /**
     * Every delivery of an endpoint, fetching pages as needed.
     *
     * @param 'pending'|'succeeded'|'failed'|'retrying'|null $status
     *
     * @return \Generator<int, array<string, mixed>, mixed, void>
     */
    public function listAllDeliveries(string $webhookId, ?string $status = null, ?string $cursor = null, ?int $limit = null, ?RequestOptions $options = null): \Generator
    {
        Paths::webhook($webhookId);

        return Paginator::all($cursor, fn (?string $c): Page => $this->listDeliveries($webhookId, $status, $c, $limit, $options));
    }

    /**
     * Queues a delivery again. The event keeps its `id`, so receivers can de-duplicate.
     *
     * @return array<string, mixed> the delivery
     */
    public function resendDelivery(string $webhookId, string $deliveryId, ?RequestOptions $options = null): array
    {
        $path = Paths::webhook($webhookId) . '/deliveries/' . Paths::id('deliveryId', $deliveryId) . '/resend';

        return Result::object(($this->send)(new Call('POST', $path, options: $options)), "POST {$path}");
    }
}
