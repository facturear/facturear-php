<?php

declare(strict_types=1);

namespace Facturear;

/**
 * @phpstan-type WebhookEvent 'invoice.completed'|'invoice.failed'|'batch.completed'|'draft.review_required'|'dfe.message.received'|'tax_account.updated'
 * @phpstan-type Webhook array{id: string, url: string, events: list<WebhookEvent>, headers?: array<string, string>|null, isActive: bool, ...}
 */
final class Webhooks
{
    /** @internal */
    public function __construct(private readonly Facturear $client)
    {
    }

    /** @return list<Webhook> */
    public function list(): array
    {
        return $this->client->json('GET', '/api/webhooks');
    }

    /**
     * Necesita una clave de producción. `secret` viene una sola vez: guardalo.
     *
     * @param array{url: string, events: list<WebhookEvent>, headers?: array<string, string>} $webhook
     * @return array{id: string, url: string, events: list<WebhookEvent>, headers?: array<string, string>|null, isActive: bool, secret: string, ...}
     */
    public function create(array $webhook): array
    {
        return $this->client->json('POST', '/api/webhooks', body: self::body($webhook));
    }

    /**
     * Cambia solo los campos que mandás. `headers` en null los borra.
     *
     * @param array{url?: string, events?: list<WebhookEvent>, headers?: array<string, string>|null, isActive?: bool} $changes
     * @return Webhook
     */
    public function update(string $id, array $changes): array
    {
        return $this->client->json('PUT', '/api/webhooks/' . rawurlencode($id), body: self::body($changes));
    }

    /** @return array{success: bool} */
    public function delete(string $id): array
    {
        return $this->client->json('DELETE', '/api/webhooks/' . rawurlencode($id));
    }

    /** @param array<string, mixed> $fields */
    private static function body(array $fields): object
    {
        // En PHP un array vacío sale como [], y la API espera un objeto
        if (isset($fields['headers'])) {
            $fields['headers'] = (object) $fields['headers'];
        }

        return (object) $fields;
    }
}
