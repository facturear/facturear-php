<?php

declare(strict_types=1);

namespace Facturear;

/**
 * Los campos de una factura tienen los nombres de ARCA. Solo `impTotal` es obligatorio: el resto sale de la
 * configuración del CUIT. Las fechas van como AAAAMMDD.
 *
 * - `cuit`: CUIT emisor. Si no se manda, se usa el CUIT por defecto de la cuenta.
 * - `docTipo`, `invoiceType`, `iva[].id`: ver {@see DocType}, {@see InvoiceType} e {@see IvaRate}.
 * - `condicionIVAReceptorId`: 1 responsable inscripto, 5 consumidor final, 6 monotributo.
 * - `concepto`: 1 productos, 2 servicios, 3 los dos.
 * - `monId`: PES, DOL, 060 (euro).
 * - `emailTo`: manda el PDF a estos mails cuando ARCA autoriza (hasta 5).
 * - `items[].discount` e `items[].ivaRate`: porcentajes. En comprobantes C, `ivaRate` va 0.
 * - `cbtesAsoc`: comprobantes asociados. ARCA los exige en notas de crédito y débito.
 * - `export`: cliente del exterior, para la Factura E. `kind`: 1 bienes, 2 servicios, 4 otros.
 *   `language`: 1 español, 2 inglés, 3 portugués.
 *
 * @phpstan-type ExportData array{country: int, countryCuit: int, clientAddress: string, kind?: 1|2|4, taxId?: string, language?: 1|2|3, paymentDate?: string, paymentTerms?: string, incoterms?: string, incotermsDetail?: string, permit?: 'S'|'N', paidInSameCurrency?: bool, commercialNotes?: string}
 * @phpstan-type CreateInvoice array{
 *     impTotal: int|float,
 *     cuit?: string|null,
 *     cuitId?: string|null,
 *     description?: string|null,
 *     docTipo?: int|null,
 *     docNro?: int|null,
 *     condicionIVAReceptorId?: int|null,
 *     clientName?: string|null,
 *     clientAddress?: string|null,
 *     condicionVenta?: 'contado'|'cuenta_corriente'|'tarjeta_debito'|'tarjeta_credito'|'transferencia'|'cheque'|'otra'|null,
 *     emailTo?: list<string>|null,
 *     invoiceType?: int|null,
 *     ptoVta?: int|null,
 *     concepto?: 1|2|3|null,
 *     cbteFch?: string|null,
 *     fchServDesde?: string|null,
 *     fchServHasta?: string|null,
 *     fchVtoPago?: string|null,
 *     monId?: string|null,
 *     monCotiz?: int|float|null,
 *     export?: ExportData|null,
 *     impNeto?: int|float|null,
 *     impIVA?: int|float|null,
 *     impTrib?: int|float|null,
 *     impTotConc?: int|float|null,
 *     impOpEx?: int|float|null,
 *     iva?: list<array{id: int, baseImp: int|float, importe: int|float}>|null,
 *     tributos?: list<array{id: int, desc: string, baseImp: int|float, alic: int|float, importe: int|float}>|null,
 *     opcionales?: list<array{id: string, valor: string}>|null,
 *     compradores?: list<array{docTipo: int, docNro: int, porcentaje: int|float}>|null,
 *     periodoAsoc?: array{fchDesde: string, fchHasta: string}|null,
 *     actividades?: list<array{id: int}>|null,
 *     items?: list<array{description: string, quantity: int|float, unitPrice: int|float, discount: int|float, ivaRate: int|float, subtotal: int|float}>|null,
 *     cbtesAsoc?: list<array{tipo: int, ptoVta: int, nro: int, cuit?: string, cbteFch?: string}>|null
 * }
 * @phpstan-type Queued array{status: 'processing', batchId: string, batch?: bool, count?: int, message?: string, idempotencyKey: string, replayed: bool, ...}
 * @phpstan-type QueuedCreditNote array{status: 'processing', batchId: string, voids: string, idempotencyKey: string, replayed: bool, ...}
 * @phpstan-type Invoice array{
 *     id: string,
 *     environment: 'production'|'homologation',
 *     status: 'success'|'error'|'processing',
 *     amount: int|float,
 *     voucherNumber?: int,
 *     ptoVta?: int|null,
 *     invoiceType?: int|null,
 *     description?: string,
 *     errorMessage?: string,
 *     feCAEReq?: array<string, mixed>,
 *     feCabResp?: array<string, mixed>|null,
 *     cuit?: array<string, mixed>,
 *     voidedBy?: string|null,
 *     createdAt?: string,
 *     updatedAt?: string,
 *     ...
 * }
 * @phpstan-type Pagination array{page: int, limit: int, totalCount: int, totalPages: int, hasNextPage: bool, hasPrevPage: bool}
 */
final class Invoices
{
    /** @internal */
    public function __construct(private readonly Facturear $client)
    {
    }

    /**
     * Encola una factura. Responde enseguida, antes que ARCA: el resultado llega al lote o por webhook.
     * Guardá `idempotencyKey`: reenviar con la misma clave no duplica la factura.
     *
     * @param CreateInvoice $invoice
     * @return Queued
     */
    public function create(array $invoice, ?string $idempotencyKey = null): array
    {
        return $this->client->queue('POST', '/api/invoices', (object) self::withoutNulls($invoice), $idempotencyKey);
    }

    /**
     * Encola de 1 a 500 facturas en un lote. La clave vale para el lote entero.
     *
     * @param array<CreateInvoice> $invoices
     * @return Queued
     */
    public function createBatch(array $invoices, ?string $idempotencyKey = null): array
    {
        return $this->client->queue('POST', '/api/invoices', self::withoutNulls(array_values($invoices)), $idempotencyKey);
    }

    /**
     * Emite una factura y espera a ARCA hasta `$wait` segundos, consultando cada `$poll`.
     *
     * @param CreateInvoice $invoice
     * @return Invoice La factura autorizada.
     * @throws InvoiceRejectedError Si ARCA la rechazó.
     * @throws BatchTimeoutError Si tarda más de `$wait`.
     */
    public function createAndWait(array $invoice, ?string $idempotencyKey = null, float $wait = 60, float $poll = 1): array
    {
        return $this->client->batches->firstInvoice($this->create($invoice, $idempotencyKey), $wait, $poll);
    }

    /**
     * Busca facturas. `limit` va de 1 a 100 y `comprobante` es el número sin el punto de venta.
     *
     * @param array{page?: int, limit?: int, status?: 'success'|'error'|'processing', cuit?: string, cuitId?: string, comprobante?: string|int, tipo?: int, receptor?: string, search?: string} $params
     * @return array{invoices: list<Invoice>, pagination: Pagination}
     */
    public function list(array $params = []): array
    {
        return $this->client->json('GET', '/api/invoices', $params);
    }

    /** @return Invoice */
    public function get(string $id): array
    {
        return $this->client->json('GET', '/api/invoices/' . rawurlencode($id));
    }

    /** El PDF del comprobante. */
    public function pdf(string $id): string
    {
        return $this->client->request('GET', '/api/invoices/' . rawurlencode($id) . '/pdf', ['download' => true], accept: 'application/pdf')['data'];
    }

    /** La respuesta de ARCA en XML. */
    public function xml(string $id): string
    {
        return $this->client->request('GET', '/api/invoices/' . rawurlencode($id) . '/xml', accept: 'application/xml')['data'];
    }

    /**
     * Manda el PDF por mail, a entre 1 y 5 direcciones.
     *
     * @param string|list<string> $to
     * @return array{sent: bool, to: list<string>}
     */
    public function email(string $id, string|array $to, ?string $message = null): array
    {
        return $this->client->json('POST', '/api/invoices/' . rawurlencode($id) . '/email', body: self::withoutNulls(['to' => $to, 'message' => $message]));
    }

    /**
     * Anula la factura entera con una nota de crédito. En producción no se puede deshacer.
     *
     * @return QueuedCreditNote
     */
    public function void(string $id, ?string $idempotencyKey = null): array
    {
        return $this->client->queue('POST', '/api/invoices/' . rawurlencode($id) . '/credit-note', null, $idempotencyKey);
    }

    /**
     * Anula la factura y espera la nota de crédito autorizada.
     *
     * @return Invoice
     */
    public function voidAndWait(string $id, ?string $idempotencyKey = null, float $wait = 60, float $poll = 1): array
    {
        return $this->client->batches->firstInvoice($this->void($id, $idempotencyKey), $wait, $poll);
    }

    /**
     * @internal
     * @param array<mixed> $value
     * @return array<mixed>
     */
    public static function withoutNulls(array $value): array
    {
        $clean = array_map(
            fn (mixed $entry): mixed => is_array($entry) ? self::withoutNulls($entry) : $entry,
            array_filter($value, fn (mixed $entry): bool => $entry !== null)
        );

        return array_is_list($value) ? array_values($clean) : $clean;
    }
}
