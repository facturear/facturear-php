<?php

declare(strict_types=1);

namespace Facturear;

/** No hubo respuesta: se cortó la conexión o se acabó el tiempo. La causa sale de getPrevious(). */
class ConnectionError extends FacturearError
{
    public function __construct(string $message, ?string $idempotencyKey = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->idempotencyKey = $idempotencyKey;
    }
}
