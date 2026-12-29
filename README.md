# facturear-php

SDK de [facture.ar](https://www.facture.ar) para PHP. Emite facturas electrónicas de ARCA (ex AFIP) con CAE: A, B, C, E y M, con sus notas de crédito y débito.

- Sin certificados ni WSAA en tu código: el CUIT se configura una vez en facture.ar.
- No duplica facturas: cada pedido lleva una `Idempotency-Key` y los reintentos usan la misma.
- Tipos completos en phpdoc y ninguna dependencia.
- Las pruebas en homologación son gratis y no tienen límite.

*In English: [below](#in-english).*

## Instalación

Necesita PHP 8.1 o más nuevo, con las extensiones `curl` y `json`. Para versiones más viejas, desde la 5.4, usá [facturear-php-legacy](https://github.com/facturear/facturear-php-legacy).

```bash
composer config repositories.facturear vcs https://github.com/facturear/facturear-php
composer require facturear/facturear:0.1.1
```

Creá una API key en [facture.ar/app/api-keys](https://www.facture.ar/app/api-keys) y guardala en `FACTUREAR_API_KEY`. La clave define el entorno: con `test_sk_` las facturas son de prueba, sin valor fiscal; con `prod_sk_` son comprobantes reales. Emitir en producción por API necesita un [plan pago](https://www.facture.ar/precios).

## Emitir una factura

```php
use Facturear\Facturear;
use function Facturear\caeOf;

$api = new Facturear(); // lee FACTUREAR_API_KEY

$factura = $api->invoices->createAndWait([
    'impTotal' => 15000,
    'description' => 'Clase de guitarra',
]);

echo $factura['voucherNumber'], ' ', caeOf($factura)['cae'];
```

Solo `impTotal` es obligatorio: el tipo de comprobante, el punto de venta y el concepto salen de la configuración de tu CUIT. Los campos tienen los nombres de ARCA y están todos en la [referencia de la API](https://docs.facture.ar/es/api-reference/index).

Una Factura B a un DNI, con el IVA discriminado y envío por mail:

```php
use Facturear\{DocType, InvoiceType, IvaRate};

$api->invoices->createAndWait([
    'invoiceType' => InvoiceType::FACTURA_B,
    'docTipo' => DocType::DNI,
    'docNro' => 30111222,
    'condicionIVAReceptorId' => 5,
    'clientName' => 'Juan Pérez',
    'impNeto' => 10000,
    'impIVA' => 2100,
    'impTotal' => 12100,
    'iva' => [['id' => IvaRate::IVA_21, 'baseImp' => 10000, 'importe' => 2100]],
    'emailTo' => ['cliente@example.com'],
]);
```

## Reintentar sin duplicar

El SDK reintenta solo los cortes, los `5xx` y los `429`, siempre con la misma clave. Si tu proceso se puede caer en el medio, usá una clave propia, por ejemplo el número de pedido, y repetí el mismo pedido con ella:

```php
$api->invoices->createAndWait($datos, idempotencyKey: "pedido-{$pedido->id}");
```

## Errores

| Error | Qué pasó | Qué hacer |
| --- | --- | --- |
| `InvoiceRejectedError` | ARCA la rechazó. El motivo está en `$error->messages` | Corregila y mandala con una clave nueva |
| `BatchTimeoutError` | ARCA todavía no respondió | Seguí el lote con `$api->batches->wait($error->batchId)`. No la emitas de nuevo: puede salir autorizada |
| `ApiError` | La API no aceptó el pedido: `status`, `code`, `getMessage()`, `resolution` | Decidí según `$error->code` |
| `ConnectionError` | No hubo respuesta | Reintentá con `$error->idempotencyKey` |

## Todo lo que hace

| Método | Para qué |
| --- | --- |
| `invoices->create`, `createAndWait`, `createBatch` | Emitir una factura o hasta 500 juntas |
| `invoices->list`, `get`, `pdf`, `xml` | Buscar facturas y bajar el PDF o la respuesta de ARCA |
| `invoices->email` | Mandar el PDF por mail |
| `invoices->void`, `voidAndWait` | Anular con una nota de crédito por el total |
| `batches->get`, `list`, `add`, `wait`, `retryItem` | Seguir y completar lotes |
| `webhooks->list`, `create`, `update`, `delete` | Administrar avisos (con clave de producción) |
| `verifyWebhook` | Comprobar la firma de un aviso |

## Webhooks

`verifyWebhook` necesita el cuerpo tal como llegó, antes de convertirlo de JSON:

```php
use function Facturear\verifyWebhook;

$aviso = verifyWebhook(
    file_get_contents('php://input'),
    $_SERVER['HTTP_FACTUREAR_SIGNATURE'] ?? null,
    getenv('FACTUREAR_WEBHOOK_SECRET'),
);
if ($aviso['event'] === 'invoice.completed') {
    error_log(json_encode($aviso['invoice']));
}
http_response_code(200);
```

## In English

PHP SDK for [facture.ar](https://www.facture.ar): issue Argentine electronic invoices (ARCA, formerly AFIP) and get the CAE, without handling WSAA certificates. Create a free test key at [facture.ar/app/api-keys](https://www.facture.ar/app/api-keys), set `FACTUREAR_API_KEY` and call `$api->invoices->createAndWait(['impTotal' => 15000])`. Retries reuse the same `Idempotency-Key`, so a network failure never issues the same invoice twice. Test keys run in ARCA homologation, free and without limits; production keys issue real vouchers.

## Más

- [Otros lenguajes](https://github.com/facturear)
- [Facturar desde Claude, ChatGPT o Cursor (MCP)](https://github.com/facturear/facturear-mcp)
- [Documentación](https://docs.facture.ar) y [OpenAPI](https://www.facture.ar/openapi.json)
- Ayuda: [facture.ar/soporte](https://www.facture.ar/soporte)

## Desarrollo

```bash
composer install
python3 tests/mock_server.py &   # imita la API; no emite nada
composer test
```

Licencia MIT.
