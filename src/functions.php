<?php

declare(strict_types=1);

namespace Facturear;

/**
 * El CAE y su vencimiento (AAAAMMDD), o null si ARCA no la autorizó.
 *
 * @param array<string, mixed> $invoice
 * @return array{cae: string, expiresAt: string}|null
 */
function caeOf(array $invoice): ?array
{
    $detail = $invoice['feCabResp']['FeDetResp']['FECAEDetResponse'] ?? null;
    $first = $detail[0] ?? $detail;

    return empty($first['CAE']) ? null : ['cae' => (string) $first['CAE'], 'expiresAt' => (string) ($first['CAEFchVto'] ?? '')];
}

/**
 * Por qué falló un ítem de un lote.
 *
 * @param array<string, mixed> $item
 * @return list<string>
 */
function errorMessagesOf(array $item): array
{
    $reason = ($item['responseBody']['errorMessages'] ?? null) ?: ($item['responseBody']['error'] ?? null);
    if (!$reason) {
        return [];
    }
    $entries = is_array($reason) && array_is_list($reason) ? $reason : [$reason];

    return array_map(
        fn (mixed $entry): string => is_string($entry) ? $entry : (string) json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $entries
    );
}

/**
 * Verifica el header `Facturear-Signature` y devuelve el aviso.
 *
 * @param string $rawBody El cuerpo tal como llegó, antes de cualquier json_decode.
 * @param int $tolerance Antigüedad máxima del aviso, en segundos. 0 la ignora.
 * @param ?int $now Hora actual en segundos, para pruebas.
 * @return array<string, mixed>
 */
function verifyWebhook(
    string $rawBody,
    ?string $signature,
    #[\SensitiveParameter] string $secret,
    int $tolerance = 300,
    ?int $now = null,
): array {
    if ($secret === '') {
        throw new WebhookSignatureError('Falta el secreto de firma (whsec_...)');
    }
    $timestamp = null;
    $received = [];
    foreach (explode(',', $signature ?? '') as $part) {
        [$key, $value] = explode('=', trim($part), 2) + [1 => ''];
        if ($key === 't' && preg_match('/^[0-9]+$/D', $value)) {
            $timestamp = $value;
        } elseif ($key === 'v1' && $value !== '') {
            $received[] = strtolower($value);
        }
    }
    if ($timestamp === null || $received === []) {
        throw new WebhookSignatureError('El header Facturear-Signature falta o está mal formado');
    }

    $expected = hash_hmac('sha256', "$timestamp.$rawBody", $secret);
    $matches = array_filter($received, fn (string $value): bool => hash_equals($expected, $value));
    if ($matches === []) {
        throw new WebhookSignatureError('La firma no coincide');
    }
    if ($tolerance > 0 && abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
        throw new WebhookSignatureError('La hora del aviso está fuera de la tolerancia');
    }

    return json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
}
