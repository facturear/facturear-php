<?php

declare(strict_types=1);

namespace Facturear\Tests;

use Facturear\ApiError;
use Facturear\BatchTimeoutError;
use Facturear\ConnectionError;
use Facturear\DocType;
use Facturear\Facturear;
use Facturear\FacturearError;
use Facturear\InvoiceRejectedError;
use Facturear\InvoiceType;
use Facturear\IvaRate;
use Facturear\WebhookSignatureError;
use PHPUnit\Framework\TestCase;

use function Facturear\caeOf;
use function Facturear\errorMessagesOf;
use function Facturear\verifyWebhook;

/** Corre contra tests/mock_server.py (python3 tests/mock_server.py) o la URL de FACTUREAR_TEST_BASE_URL. */
final class SdkTest extends TestCase
{
    private Facturear $api;

    protected function setUp(): void
    {
        $this->api = $this->client('test_sk_mock');
    }

    private function client(string $apiKey, int $maxRetries = 3): Facturear
    {
        return new Facturear($apiKey, baseUrl: getenv('FACTUREAR_TEST_BASE_URL') ?: 'http://127.0.0.1:8765', maxRetries: $maxRetries);
    }

    /**
     * @template T of \Throwable
     * @param class-string<T> $class
     * @return T
     */
    private function catch(string $class, callable $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $error) {
            self::assertInstanceOf($class, $error);

            return $error;
        }
        self::fail("Se esperaba $class");
    }

    public function testEmiteYEsperaElCae(): void
    {
        $invoice = $this->api->invoices->createAndWait(['impTotal' => 15000, 'description' => 'Clase de guitarra'], poll: 0.01);
        self::assertSame('success', $invoice['status']);
        self::assertSame(['cae' => '75123456789012', 'expiresAt' => '20270110'], caeOf($invoice));
        self::assertNull(caeOf(['feCabResp' => null] + $invoice));
        self::assertSame($invoice, $this->api->invoices->get($invoice['id']));
    }

    public function testLaMismaClaveNoDuplicaLaFactura(): void
    {
        $key = 'pedido-' . bin2hex(random_bytes(8));
        $first = $this->api->invoices->create(['impTotal' => 100], $key);
        $second = $this->api->invoices->create(['impTotal' => 100], idempotencyKey: $key);
        self::assertSame($first['batchId'], $second['batchId']);
        self::assertSame([false, true, $key], [$first['replayed'], $second['replayed'], $second['idempotencyKey']]);
        $error = $this->catch(ApiError::class, fn () => $this->api->invoices->create(['impTotal' => 200], $key));
        self::assertSame([422, 'IDEMPOTENCY_KEY_REUSED', $key], [$error->status, $error->code, $error->idempotencyKey]);
    }

    public function testReintentaUn503Un429YUnCorteSinDuplicar(): void
    {
        self::assertFalse($this->api->invoices->create(['impTotal' => 1, 'description' => 'flaky'])['replayed']);
        self::assertFalse($this->api->invoices->create(['impTotal' => 1, 'description' => 'rate'])['replayed']);
        // La primera vez se encoló y se cortó la conexión: el reintento recibe esa misma respuesta
        self::assertTrue($this->api->invoices->create(['impTotal' => 1, 'description' => 'drop'])['replayed']);
    }

    public function testSinReintentosUnCorteAvisaConLaClaveUsada(): void
    {
        $once = $this->client('test_sk_mock', maxRetries: 0);
        $key = 'pedido-' . bin2hex(random_bytes(8));
        $error = $this->catch(ConnectionError::class, fn () => $once->invoices->create(['impTotal' => 1, 'description' => 'drop'], $key));
        self::assertSame($key, $error->idempotencyKey);
        self::assertNotEmpty($error->getPrevious()?->getMessage());
    }

    public function testUnRechazoDeArcaTraeElMotivo(): void
    {
        $error = $this->catch(
            InvoiceRejectedError::class,
            fn () => $this->api->invoices->createAndWait(['impTotal' => 1, 'description' => 'reject'], poll: 0.01)
        );
        self::assertStringStartsWith('10016', $error->messages[0]);
        self::assertStringStartsWith('10016', $error->getMessage());
        self::assertStringStartsWith('bat_', $error->batchId);
        self::assertSame('error', $error->item['status']);
    }

    public function testSiElLoteNoTerminaAvisaCualEs(): void
    {
        $error = $this->catch(
            BatchTimeoutError::class,
            fn () => $this->api->invoices->createAndWait(['impTotal' => 1, 'description' => 'stuck'], wait: 0.03, poll: 0.01)
        );
        self::assertStringStartsWith('bat_', $error->batchId);
        self::assertStringContainsString('no la emitas de nuevo', $error->getMessage());
    }

    public function testLosErroresDeLaApiTraenCodigoYQueHacer(): void
    {
        $error = $this->catch(ApiError::class, fn () => $this->api->invoices->create(['impTotal' => 1, 'description' => 'plan']));
        self::assertSame([403, 'PLAN_REQUIRED', 'PLAN_REQUIRED'], [$error->status, $error->code, $error->getCode()]);
        self::assertSame('https://www.facture.ar/app/planes', $error->body['upgradeUrl']);
        self::assertNotEmpty($error->resolution);
        $error = $this->catch(ApiError::class, fn () => $this->api->invoices->create(['impTotal' => 0]));
        self::assertSame(400, $error->status);
        self::assertCount(1, $error->details);
        $error = $this->catch(ApiError::class, fn () => $this->client('mala')->invoices->list());
        self::assertSame([401, 'unauthorized'], [$error->status, $error->code]);
    }

    public function testLotesCrearAgregarEsperarYReintentar(): void
    {
        $queued = $this->api->invoices->createBatch([['impTotal' => 10], ['impTotal' => 20, 'description' => 'reject']]);
        $this->api->batches->add($queued['batchId'], [['impTotal' => 30]]);
        $batch = $this->api->batches->wait($queued['batchId'], poll: 0.01);
        self::assertSame(['completed_with_errors', 2, 1], [$batch['status'], $batch['successfulItems'], $batch['failedItems']]);
        $failed = array_values(array_filter($batch['items'], fn (array $item): bool => $item['status'] === 'error'))[0];
        self::assertSame('pending', $this->api->batches->retryItem($batch['id'], $failed['id'])['newStatus']);
        self::assertSame('completed', $this->api->batches->wait($batch['id'], poll: 0.01)['status']);
        self::assertCount(1, $this->api->batches->list(['limit' => 1])['batches']);
    }

    public function testListarPdfXmlMailYAnular(): void
    {
        $invoice = $this->api->invoices->createAndWait(['impTotal' => 500, 'clientName' => 'Ana Ñandú'], poll: 0.01);
        $page = $this->api->invoices->list(['receptor' => 'Ñandú', 'limit' => 5, 'status' => 'success']);
        self::assertSame($invoice['id'], $page['invoices'][0]['id']);
        self::assertSame(5, $page['pagination']['limit']);
        self::assertStringStartsWith('%PDF-', $this->api->invoices->pdf($invoice['id']));
        self::assertStringContainsString('FECAESolicitarResponse', $this->api->invoices->xml($invoice['id']));
        self::assertSame(['ana@example.com'], $this->api->invoices->email($invoice['id'], ['ana@example.com'])['to']);
        self::assertSame(InvoiceType::NOTA_CREDITO_C, $this->api->invoices->voidAndWait($invoice['id'], poll: 0.01)['invoiceType']);
        $error = $this->catch(ApiError::class, fn () => $this->api->invoices->void($invoice['id']));
        self::assertSame(409, $error->status);
        self::assertNotEmpty($error->body['creditNoteId']);
    }

    public function testWebhooksAdministrar(): void
    {
        $hook = ['url' => 'https://example.com/facturear', 'events' => ['invoice.completed']];
        $error = $this->catch(ApiError::class, fn () => $this->api->webhooks->create($hook));
        self::assertSame('TEST_KEY_READ_ONLY', $error->code);
        $production = $this->client('prod_sk_mock');
        $created = $production->webhooks->create($hook);
        self::assertSame('whsec_mock', $created['secret']);
        $updated = $production->webhooks->update($created['id'], ['isActive' => false, 'headers' => null]);
        self::assertSame([false, null], [$updated['isActive'], $updated['headers']]);
        self::assertContains($created['id'], array_column($production->webhooks->list(), 'id'));
        self::assertSame(['success' => true], $production->webhooks->delete($created['id']));
    }

    public function testWebhooksVerificarLaFirma(): void
    {
        $body = '{"id":"evt_1","event":"invoice.completed","nota":"ñ"}';
        $signature = 't=1700000000,v1=2f31fa4796029b784fe9935a545ef51042e48ecc01c8635cd97ccb195532bbfa';
        $now = 1700000100;
        self::assertSame('evt_1', verifyWebhook($body, $signature, 'whsec_test', now: $now)['id']);
        self::assertSame('evt_1', verifyWebhook($body, str_replace('v1=', 'v1=00,v1=', $signature), 'whsec_test', now: $now)['id']);
        self::assertSame('evt_1', verifyWebhook($body, $signature, 'whsec_test', tolerance: 0)['id']);
        foreach ([["$body ", $signature, 'whsec_test'], [$body, $signature, 'whsec_otro'], [$body, $signature, '']] as $args) {
            $this->catch(WebhookSignatureError::class, fn () => verifyWebhook(...$args, now: $now));
        }
        foreach ([1700000301, 1699999699] as $late) {
            $this->catch(WebhookSignatureError::class, fn () => verifyWebhook($body, $signature, 'whsec_test', now: $late));
        }
        foreach ([null, '', 't=1700000000', 'v1=00', 't=x,v1=zz'] as $bad) {
            $this->catch(WebhookSignatureError::class, fn () => verifyWebhook($body, $bad, 'whsec_test', now: $now));
        }
    }

    public function testConfiguracion(): void
    {
        unset($_ENV['FACTUREAR_API_KEY']);
        putenv('FACTUREAR_API_KEY');
        $error = $this->catch(FacturearError::class, fn () => new Facturear());
        self::assertStringContainsString('https://www.facture.ar/app/api-keys', $error->getMessage());
        putenv('FACTUREAR_API_KEY=test_sk_entorno');
        $api = new Facturear();
        putenv('FACTUREAR_API_KEY');
        self::assertStringNotContainsString('test_sk_entorno', print_r($api, true) . @var_export($api, true));
        $error = $this->catch(FacturearError::class, fn () => new Facturear("test_sk_\nmock"));
        self::assertStringNotContainsString('mock', $error->getMessage());
        // Una clave vacía suele ser una variable sin cargar: mandarla igual dejaría la factura sin protección
        $this->catch(FacturearError::class, fn () => $this->api->invoices->create(['impTotal' => 1], ''));
    }

    public function testMotivoDeUnItemEnError(): void
    {
        self::assertSame(['10015: DocNro'], errorMessagesOf(['responseBody' => ['errorMessages' => '10015: DocNro']]));
        self::assertSame(['a', '{"code":1}'], errorMessagesOf(['responseBody' => ['errorMessages' => ['a', ['code' => 1]]]]));
        self::assertSame(['Sin punto de venta'], errorMessagesOf(['responseBody' => ['error' => 'Sin punto de venta']]));
        self::assertSame([], errorMessagesOf(['responseBody' => null]));
    }

    public function testElPedidoSaleComoLoEsperaLaApi(): void
    {
        $stub = new StubClient([[200, [], '{"status":"processing","batchId":"bat_1"}']]);
        $precision = ini_set('serialize_precision', '17');
        $stub->invoices->create([
            'impTotal' => 12100.10,
            'docTipo' => DocType::CUIT,
            'docNro' => 20301112227,
            'iva' => [['id' => IvaRate::IVA_21, 'baseImp' => 0.1, 'importe' => 2100.0]],
            'clientName' => null,
        ]);
        self::assertSame('17', ini_set('serialize_precision', (string) $precision));
        $stub->invoices->createBatch([3 => ['impTotal' => 1]]);
        $stub->invoices->void('inv/1 ñ');
        $stub->webhooks->update('wh_1', ['headers' => []]);
        $stub->invoices->list(['status' => null, 'receptor' => 'Ana & Ñ']);
        [$create, $batch, $void, $update, $list] = $stub->sent;
        self::assertSame('{"impTotal":12100.1,"docTipo":80,"docNro":20301112227,"iva":[{"id":5,"baseImp":0.1,"importe":2100}]}', $create[3]);
        self::assertStringStartsWith('facturear-php/', $create[2]['user-agent']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $create[2]['idempotency-key']);
        self::assertSame('[{"impTotal":1}]', $batch[3]);
        self::assertSame(['POST', 'http://stub/api/invoices/inv%2F1%20%C3%B1/credit-note', null], [$void[0], $void[1], $void[3]]);
        self::assertArrayNotHasKey('content-type', $void[2]);
        self::assertSame('{"headers":{}}', $update[3]);
        self::assertSame('http://stub/api/invoices?receptor=Ana+%26+%C3%91', $list[1]);
    }

    public function testQueSeReintentaYQueNo(): void
    {
        $attempts = function (callable $call, array $answer): array {
            $stub = new StubClient([$answer], maxRetries: 1);
            $error = $this->catch(ApiError::class, fn () => $call($stub));

            return [$error->code, count($stub->sent)];
        };
        // Un mail sin clave de idempotencia se podría mandar dos veces
        self::assertSame(['http_502', 1], $attempts(fn (Facturear $api) => $api->invoices->email('inv_1', 'ana@example.com'), [502, [], '<html>']));
        self::assertSame(['http_502', 1], $attempts(fn (Facturear $api) => $api->request('post', '/api/x'), [502, [], '<html>']));
        self::assertSame(['http_502', 2], $attempts(fn (Facturear $api) => $api->invoices->create(['impTotal' => 1]), [502, [], '<html>']));
        self::assertSame(['http_429', 1], $attempts(fn (Facturear $api) => $api->invoices->list(), [429, [], '{}']));
        $busy = [409, [], '{"code":"IDEMPOTENCY_KEY_IN_PROGRESS"}'];
        self::assertSame(['IDEMPOTENCY_KEY_IN_PROGRESS', 2], $attempts(fn (Facturear $api) => $api->invoices->create(['impTotal' => 1]), $busy));
        self::assertSame(['http_302', 1], $attempts(fn (Facturear $api) => $api->invoices->list(), [302, ['location' => 'http://otro/'], '']));
    }

    public function testUnErrorAlEsperarConservaLaClave(): void
    {
        $stub = new StubClient([[200, [], '{"status":"processing","batchId":"bat_1"}'], [500, [], '']], maxRetries: 0);
        $error = $this->catch(ApiError::class, fn () => $stub->invoices->createAndWait(['impTotal' => 1], 'pedido-2'));
        self::assertSame([500, 'pedido-2'], [$error->status, $error->idempotencyKey]);
        foreach (['reject' => 60, 'stuck' => 0.03] as $description => $wait) {
            $key = bin2hex(random_bytes(8));
            $error = $this->catch(
                FacturearError::class,
                fn () => $this->api->invoices->createAndWait(['impTotal' => 1, 'description' => $description], $key, $wait, 0.01)
            );
            self::assertSame($key, $error->idempotencyKey);
        }
        $this->catch(FacturearError::class, fn () => $this->api->invoices->create(['impTotal' => 1], str_repeat('x', 256)));
    }
}
