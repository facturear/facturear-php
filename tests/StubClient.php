<?php

declare(strict_types=1);

namespace Facturear\Tests;

use Facturear\Facturear;

/** Contesta lo que se le pide sin salir a la red, para lo que el mock no cubre. */
final class StubClient extends Facturear
{
    /** @var list<array{string, string, array<string, string>, ?string}> */
    public array $sent = [];

    /** @param list<array{int, array<string, string>, string}> $answers */
    public function __construct(private readonly array $answers, int $maxRetries = 3)
    {
        parent::__construct('test_sk_mock', baseUrl: 'http://stub', maxRetries: $maxRetries);
    }

    protected function send(string $method, string $url, array $headers, ?string $body): array
    {
        $this->sent[] = [$method, $url, $headers, $body];
        [$status, $received, $data] = $this->answers[min(count($this->sent), count($this->answers)) - 1];

        return ['status' => $status, 'headers' => $received, 'data' => $data];
    }
}
