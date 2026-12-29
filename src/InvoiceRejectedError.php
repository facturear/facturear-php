<?php

declare(strict_types=1);

namespace Facturear;

/** ARCA rechazó la factura, o no pasó la validación. Corregila y mandala con una clave nueva. */
class InvoiceRejectedError extends FacturearError
{
    /**
     * @param list<string> $messages
     * @param array<string, mixed> $item
     */
    public function __construct(
        public readonly array $messages,
        public readonly string $batchId,
        public readonly array $item,
    ) {
        parent::__construct(implode('; ', $messages) ?: 'La factura fue rechazada');
    }
}
