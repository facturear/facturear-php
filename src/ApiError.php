<?php

declare(strict_types=1);

namespace Facturear;

/** La API respondió con un error. `code` es estable: usalo para decidir qué hacer. */
class ApiError extends FacturearError
{
    /** @var string El código de la API, por ejemplo PLAN_REQUIRED. También sale de getCode(). */
    public $code;

    /** Errores de validación, si los hay. */
    public readonly mixed $details;

    /**
     * @param ?string $resolution Qué conviene hacer, en palabras de la API.
     * @param array<string, mixed> $body La respuesta completa.
     */
    public function __construct(
        public readonly int $status,
        string $code,
        string $message,
        public readonly ?string $resolution = null,
        public readonly array $body = [],
        ?string $idempotencyKey = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->code = $code;
        $this->idempotencyKey = $idempotencyKey;
        $this->details = $body['details'] ?? null;
    }
}
