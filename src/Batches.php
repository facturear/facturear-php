<?php

declare(strict_types=1);

namespace Facturear;

/**
 * @phpstan-import-type CreateInvoice from Invoices
 * @phpstan-import-type Invoice from Invoices
 * @phpstan-import-type Queued from Invoices
 * @phpstan-import-type Pagination from Invoices
 * @phpstan-type BatchItem array{
 *     id: string,
 *     status: 'pending'|'processing'|'completed'|'error',
 *     order: int,
 *     requestBody: array<string, mixed>,
 *     responseBody: array<string, mixed>|null,
 *     cuit?: array<string, mixed>|null,
 *     ...
 * }
 * @phpstan-type Batch array{
 *     id: string,
 *     status: 'pending'|'processing'|'completed'|'completed_with_errors'|'error',
 *     totalItems: int,
 *     processedItems: int,
 *     successfulItems: int,
 *     failedItems: int,
 *     environment: 'production'|'homologation',
 *     items: list<BatchItem>,
 *     createdAt?: string,
 *     updatedAt?: string,
 *     ...
 * }
 */
final class Batches
{
    /** @internal */
    public function __construct(private readonly Facturear $client)
    {
    }

    /** @return Batch */
    public function get(string $id): array
    {
        return $this->client->json('GET', '/api/invoices/batches/' . rawurlencode($id));
    }

    /**
     * @param array{page?: int, limit?: int} $params
     * @return array{batches: list<array<string, mixed>>, pagination: Pagination}
     */
    public function list(array $params = []): array
    {
        return $this->client->json('GET', '/api/invoices/batches', $params);
    }

    /**
     * Agrega facturas a un lote que todavía no terminó.
     *
     * @param array<CreateInvoice> $invoices
     * @return Queued
     */
    public function add(string $id, array $invoices, ?string $idempotencyKey = null): array
    {
        return $this->client->queue('PATCH', '/api/invoices/batches/' . rawurlencode($id), Invoices::withoutNulls(array_values($invoices)), $idempotencyKey);
    }

    /**
     * Vuelve a encolar un ítem en error, con los mismos datos. Hasta 5 veces por ítem.
     *
     * @return array{success: bool, itemId: string, newStatus: 'pending', manualRetryCount: int}
     */
    public function retryItem(string $batchId, string $itemId): array
    {
        return $this->client->json('POST', '/api/invoices/batches/' . rawurlencode($batchId) . '/items/' . rawurlencode($itemId) . '/retry');
    }

    /**
     * Espera hasta `$wait` segundos a que el lote termine, con o sin errores.
     *
     * @return Batch
     */
    public function wait(string $id, float $wait = 60, float $poll = 1): array
    {
        $deadline = hrtime(true) / 1e9 + $wait;
        while (true) {
            $batch = $this->get($id);
            if (!in_array($batch['status'], ['pending', 'processing'], true)) {
                return $batch;
            }
            $left = $deadline - hrtime(true) / 1e9;
            if ($left <= 0) {
                throw new BatchTimeoutError($id);
            }
            Facturear::pause(min($poll, $left));
        }
    }

    /**
     * @internal
     * @param Queued $queued
     * @return Invoice
     */
    public function firstInvoice(array $queued, float $wait, float $poll): array
    {
        try {
            $batch = $this->wait($queued['batchId'], $wait, $poll);
            $item = $batch['items'][0] ?? throw new FacturearError("El lote {$batch['id']} no tiene facturas");
            $invoiceId = $item['responseBody']['invoiceId'] ?? null;
            if ($item['status'] !== 'completed' || !is_string($invoiceId)) {
                throw new InvoiceRejectedError(errorMessagesOf($item), $batch['id'], $item);
            }

            return $this->client->invoices->get($invoiceId);
        } catch (FacturearError $error) {
            // La factura ya está encolada: para no duplicarla hay que reintentar con esta clave
            $error->idempotencyKey = $queued['idempotencyKey'];
            throw $error;
        }
    }
}
