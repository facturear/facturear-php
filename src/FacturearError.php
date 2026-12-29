<?php

declare(strict_types=1);

namespace Facturear;

/** Base de todos los errores del SDK. */
class FacturearError extends \RuntimeException
{
    /** La clave del pedido, si llevaba una. Reintentá con la misma: con otra saldría una segunda factura. */
    public ?string $idempotencyKey = null;
}
