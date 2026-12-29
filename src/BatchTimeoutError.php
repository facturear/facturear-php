<?php

declare(strict_types=1);

namespace Facturear;

/**
 * El lote no terminó en el tiempo pedido. La factura todavía puede salir autorizada: seguí el lote
 * con `$api->batches->wait($error->batchId)` y no la emitas de nuevo con otra clave.
 */
class BatchTimeoutError extends FacturearError
{
    public function __construct(public readonly string $batchId)
    {
        parent::__construct(
            "El lote $batchId no terminó a tiempo. Seguilo con batches->wait(): "
            . 'la factura todavía puede salir autorizada, no la emitas de nuevo.'
        );
    }
}
