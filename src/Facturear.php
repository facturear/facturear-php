<?php

declare(strict_types=1);

namespace Facturear;

/** Cliente de la API de facture.ar. La clave define el entorno: `test_sk_` prueba, `prod_sk_` emite de verdad. */
class Facturear
{
    public const VERSION = '0.1.1';
    private const MAX_WAIT = 60.0;

    public readonly Invoices $invoices;
    public readonly Batches $batches;
    public readonly Webhooks $webhooks;
    private readonly string $baseUrl;

    /** @var \Closure(): string En una función para que la clave no aparezca en var_export() ni en serialize(). */
    private readonly \Closure $apiKey;

    /**
     * @param ?string $apiKey Por defecto, la variable de entorno FACTUREAR_API_KEY.
     * @param float $timeout Tiempo máximo de cada pedido, en segundos.
     * @param int $maxRetries Reintentos ante cortes, 5xx y 429.
     */
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        string $baseUrl = 'https://www.facture.ar',
        private readonly float $timeout = 30,
        private readonly int $maxRetries = 3,
    ) {
        $key = trim($apiKey ?? $_ENV['FACTUREAR_API_KEY'] ?? (getenv('FACTUREAR_API_KEY') ?: ''));
        if ($key === '') {
            throw new FacturearError('Falta la API key. Creala en https://www.facture.ar/app/api-keys y pasala en apiKey o en FACTUREAR_API_KEY.');
        }
        if (!preg_match('/^[!-~]+$/D', $key)) {
            throw new FacturearError('La API key tiene espacios, saltos de línea u otros caracteres inválidos.');
        }
        $this->apiKey = static fn (): string => $key;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->invoices = new Invoices($this);
        $this->batches = new Batches($this);
        $this->webhooks = new Webhooks($this);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'timeout' => $this->timeout, 'maxRetries' => $this->maxRetries];
    }

    /**
     * Un pedido a la API, con reintentos. Sirve para operaciones que el SDK todavía no cubre.
     *
     * @param array<string, scalar|null> $query
     * @param array<mixed>|object|null $body
     * @return array{status: int, headers: array<string, string>, data: string}
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        array|object|null $body = null,
        ?string $idempotencyKey = null,
        string $accept = 'application/json',
    ): array {
        $method = strtoupper($method);
        $url = $this->baseUrl . $path;
        $query = array_filter($query, fn (mixed $value): bool => $value !== null);
        if ($query !== []) {
            $query = array_map(fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, $query);
            $url .= '?' . http_build_query($query, '', '&');
        }
        $payload = $body === null ? null : self::encode($body);
        if ($idempotencyKey !== null && !preg_match('/^[ -~]{1,255}$/D', $idempotencyKey)) {
            throw new FacturearError('La clave de idempotencia tiene que tener entre 1 y 255 caracteres, sin acentos.');
        }
        // Un POST sin clave podría repetir la operación: ese no se reintenta ante un corte o un 5xx
        $repeatable = $method !== 'POST' || $idempotencyKey !== null;

        for ($attempt = 0;; $attempt++) {
            $last = $attempt >= $this->maxRetries;
            $headers = [
                'x-api-key' => ($this->apiKey)(),
                'accept' => $accept,
                'user-agent' => 'facturear-php/' . self::VERSION,
            ];
            if ($payload !== null) {
                $headers['content-type'] = 'application/json';
            }
            if ($idempotencyKey !== null) {
                $headers['idempotency-key'] = $idempotencyKey;
            }
            $response = $this->send($method, $url, $headers, $payload);
            if ($response instanceof \RuntimeException) {
                if ($last || !$repeatable) {
                    throw new ConnectionError('No hubo respuesta de ' . (parse_url($url, PHP_URL_HOST) ?: $this->baseUrl), $idempotencyKey, $response);
                }
                self::pause(self::backoff($attempt));
                continue;
            }
            $status = $response['status'];
            if ($status >= 200 && $status < 300) {
                return $response;
            }

            $decoded = json_decode($response['data'], true);
            $problem = is_array($decoded) ? $decoded : [];
            $code = (string) ($problem['code'] ?? "http_$status");
            $retryAfter = $response['headers']['retry-after'] ?? '';
            $retryAfter = preg_match('/^\d+(\.\d+)?$/D', $retryAfter) ? (float) $retryAfter : null;
            $retry = ($status === 429 && $retryAfter !== null)
                || ($status === 409 && $code === 'IDEMPOTENCY_KEY_IN_PROGRESS')
                || ($status >= 500 && $repeatable);
            if ($last || !$retry) {
                $message = $problem['detail'] ?? $problem['message'] ?? $problem['error'] ?? "HTTP $status";
                throw new ApiError(
                    $status,
                    $code,
                    is_string($message) ? $message : (string) json_encode($message, JSON_UNESCAPED_UNICODE),
                    $problem['resolution'] ?? null,
                    $problem,
                    $idempotencyKey
                );
            }
            self::pause($retryAfter === null ? self::backoff($attempt) : min($retryAfter, self::MAX_WAIT));
        }
    }

    /**
     * Igual que `request`, con la respuesta JSON ya leída.
     *
     * @param array<string, scalar|null> $query
     * @param array<mixed>|object|null $body
     * @return array<mixed>
     */
    public function json(string $method, string $path, array $query = [], array|object|null $body = null): array
    {
        return self::decode($this->request($method, $path, $query, $body));
    }

    /**
     * @internal
     * @param array<mixed>|object|null $body
     * @return array<mixed>
     */
    public function queue(string $method, string $path, array|object|null $body, ?string $idempotencyKey): array
    {
        $idempotencyKey ??= self::uuid();
        $response = $this->request($method, $path, [], $body, $idempotencyKey);

        return [
            ...self::decode($response, $idempotencyKey),
            'idempotencyKey' => $idempotencyKey,
            'replayed' => ($response['headers']['idempotent-replayed'] ?? '') === 'true',
        ];
    }

    /**
     * Un solo intento. Si no hubo respuesta, devuelve el motivo.
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, data: string}|\RuntimeException
     */
    protected function send(string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body): array|\RuntimeException
    {
        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $received = [];
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) round($this->timeout * 1000),
            CURLOPT_NOSIGNAL => true,
            // Seguir una redirección le mandaría la API key a otro servidor
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function (\CurlHandle $curl, string $line) use (&$received): int {
                [$name, $value] = explode(':', $line, 2) + [1 => ''];
                $received[strtolower($name)] = trim($value);

                return strlen($line);
            },
        ]);
        if ($body !== null || $method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body ?? '');
            if ($body === null) {
                $lines[] = 'content-type:';
            }
        }
        curl_setopt($curl, CURLOPT_HTTPHEADER, $lines);
        $data = curl_exec($curl);
        if (!is_string($data)) {
            return new \RuntimeException(curl_error($curl), curl_errno($curl));
        }

        return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $received, 'data' => $data];
    }

    /** @internal */
    public static function pause(float $seconds): void
    {
        usleep((int) ceil($seconds * 1_000_000));
    }

    /** @param array<mixed>|object $body */
    private static function encode(array|object $body): string
    {
        // Con otro valor en php.ini, 0.1 saldría como 0.10000000000000001
        $precision = ini_set('serialize_precision', '-1');
        try {
            return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } finally {
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }
    }

    /**
     * @param array{status: int, headers: array<string, string>, data: string} $response
     * @return array<mixed>
     */
    private static function decode(array $response, ?string $idempotencyKey = null): array
    {
        $data = json_decode($response['data'], true);
        if (!is_array($data)) {
            throw new ApiError($response['status'], "http_{$response['status']}", 'La API respondió algo que no es JSON', idempotencyKey: $idempotencyKey);
        }

        return $data;
    }

    private static function backoff(int $attempt): float
    {
        return min(0.5 * 2 ** $attempt, 8) * random_int(750, 1250) / 1000;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
