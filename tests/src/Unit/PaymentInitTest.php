<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../stubs.php';
require_once __DIR__ . '/../../../src/Exception/KonnectApiException.php';
require_once __DIR__ . '/../../../src/Service/KonnectApiClient.php';
require_once __DIR__ . '/../../../src/Controller/KonnectApiController.php';

use Drupal\commerce_konnect\Controller\KonnectApiController;
use Drupal\commerce_konnect\Exception\KonnectApiException;
use Drupal\commerce_konnect\Service\KonnectApiClient;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who may start a payment, and where Konnect sends the customer back.
 *
 * Before 3.2.0 anyone with "access content" — anonymous visitors included —
 * could start a payment for any order, with return URLs of their choosing,
 * and the URLs the module built itself came from the request's Host header.
 *
 * @group commerce_konnect
 */
final class PaymentInitTest extends TestCase
{
    private \RecordingHttpClient $http;

    private function client(string $site = 'https://shop.example.tn'): KonnectApiClient
    {
        $this->http = new \RecordingHttpClient(['payUrl' => 'https://pay.konnect.network/x', 'paymentRef' => 'ABCDEFGHIJKLMNOPQRSTUVWX']);
        $reflection = new \ReflectionClass(KonnectApiClient::class);
        $client = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('httpClient')->setValue($client, $this->http);
        $reflection->getProperty('configFactory')->setValue($client, new \NullConfigFactory());
        $reflection->getProperty('logger')->setValue($client, new \RecordingLogger());
        $reflection->getProperty('apiBaseUrl')->setValue($client, 'https://api.sandbox.konnect.network');
        $reflection->getProperty('walletId')->setValue($client, 'w');
        $reflection->getProperty('siteBaseUrl')->setValue($client, $site);
        $reflection->getProperty('keyRepository')->setValue($client, new \StubKeyRepository(['konnect_api_key' => 'k']));
        \Drupal::$services['commerce_konnect.api_client'] = $client;
        return $client;
    }

    private function init(int $uid, array $body): object
    {
        \Drupal\Core\Controller\ControllerBase::$account = new \StubAccount($uid);
        \Drupal\Core\Controller\ControllerBase::$entityTypeManager = new \StubEntityTypeManager([
            new \StubOrder(12, 'GTH-1001', '100.000', 7),
        ]);
        return (new KonnectApiController(\Drupal::$services['commerce_konnect.api_client']))->initPayment(new Request(\json_encode($body)));
    }

    /** The URLs sent to Konnect come from configuration and match the routes. */
    public function testUrlsComeFromConfiguration(): void
    {
        $this->client()->initPayment(new \StubOrder(12, 'GTH-1001', '100.000'));
        $payload = $this->http->requests[0][2]['json'];

        self::assertSame('https://shop.example.tn/konnect/webhook', $payload['webhook']);
        self::assertSame('https://shop.example.tn/konnect/return/12', $payload['successUrl']);
        self::assertSame('https://shop.example.tn/konnect/cancel/12', $payload['failUrl']);
        self::assertSame(100000, $payload['amount']);
        self::assertSame('k', $this->http->requests[0][2]['headers']['x-api-key']);
    }

    /** No configured https base URL: no payment starts. */
    public function testNoSiteUrlRefuses(): void
    {
        foreach (['', 'http://shop.example.tn'] as $site) {
            $thrown = null;
            try {
                $this->client($site)->initPayment(new \StubOrder(12, 'GTH-1001', '100.000'));
            }
            catch (KonnectApiException $e) {
                $thrown = $e;
            }
            self::assertNotNull($thrown, "site URL '{$site}' accepted");
            self::assertCount(0, $this->http->requests);
        }
    }

    /** No API key: no unauthenticated call leaves. */
    public function testNoApiKeyRefuses(): void
    {
        $client = $this->client();
        (new \ReflectionProperty($client, 'keyRepository'))->setValue($client, new \StubKeyRepository([]));
        $thrown = null;
        try {
            $client->initPayment(new \StubOrder(12, 'GTH-1001', '100.000'));
        }
        catch (KonnectApiException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown);
        self::assertCount(0, $this->http->requests);
    }

    /** The owner starts the payment; return URLs in the body are ignored. */
    public function testTheOwnerStartsThePaymentAndBodyUrlsAreIgnored(): void
    {
        $this->client();
        $response = $this->init(7, ['order_id' => 12, 'return_url' => 'https://evil.example/', 'cancel_url' => 'https://evil.example/']);

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->http->requests[0][2]['json'];
        self::assertSame('https://shop.example.tn/konnect/return/12', $payload['successUrl']);
        self::assertSame('https://shop.example.tn/konnect/cancel/12', $payload['failUrl']);
    }

    /** K3: a paid or cancelled order opens no new Konnect session. */
    public function testOnlyADraftUnpaidOrderIsPayable(): void
    {
        foreach ([['completed', false], ['canceled', false], ['draft', true]] as [$state, $paid]) {
            $this->client();
            \Drupal\Core\Controller\ControllerBase::$account = new \StubAccount(7);
            \Drupal\Core\Controller\ControllerBase::$entityTypeManager = new \StubEntityTypeManager([
                new \StubOrder(12, 'GTH-1001', '100.000', 7, 'TND', $state, $paid),
            ]);
            $response = (new KonnectApiController(\Drupal::$services['commerce_konnect.api_client']))->initPayment(new Request(\json_encode(['order_id' => 12])));
            self::assertSame(409, $response->getStatusCode(), "{$state}/" . ($paid ? 'paid' : 'unpaid'));
            self::assertCount(0, $this->http->requests, 'Konnect called for an unpayable order');
        }
    }

    /** Another customer's order answers exactly like a missing one. */
    public function testAnotherCustomersOrderIs404(): void
    {
        $this->client();
        $other   = $this->init(8, ['order_id' => 12]);
        $missing = $this->init(8, ['order_id' => 999]);

        self::assertSame(404, $other->getStatusCode());
        self::assertSame($missing->data['error'], $other->data['error']);
        self::assertCount(0, $this->http->requests);
    }

    /** Anonymous visitors own no order. */
    public function testAnonymousIs404(): void
    {
        $this->client();
        self::assertSame(404, $this->init(0, ['order_id' => 12])->getStatusCode());
        // An anonymous checkout leaves customer_id at 0: matching "0 === 0"
        // would hand every guest order to every anonymous visitor.
        \Drupal\Core\Controller\ControllerBase::$entityTypeManager = new \StubEntityTypeManager([
            new \StubOrder(13, 'GTH-1002', '50.000', 0),
        ]);
        $response = (new KonnectApiController(\Drupal::$services['commerce_konnect.api_client']))->initPayment(new Request(\json_encode(['order_id' => 13])));
        self::assertSame(404, $response->getStatusCode(), 'guest order handed to an anonymous visitor');
        self::assertCount(0, $this->http->requests);
    }

    /** A non-integer order_id is a validation error. */
    public function testInvalidOrderIdIs422(): void
    {
        $this->client();
        foreach ([['order_id' => '12 OR 1=1'], ['order_id' => 0], []] as $body) {
            self::assertSame(422, $this->init(7, $body)->getStatusCode());
        }
    }

    /** An internal failure reaches the client as a generic message. */
    public function testInternalErrorsDoNotLeak(): void
    {
        $this->client('');   // initPayment throws: site URL not configured
        $response = $this->init(7, ['order_id' => 12]);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('Payment initialization failed', $response->data['error']['message']);
    }

    /** A payment's status is shown to its order's owner only. */
    public function testStatusIsForTheOwnerOnly(): void
    {
        $this->client();
        (new \ReflectionProperty(KonnectApiClient::class, 'httpClient'))->setValue(
            \Drupal::$services['commerce_konnect.api_client'],
            new \RecordingHttpClient(['payment' => [
                'paymentRef' => 'ABCDEFGHIJKLMNOPQRSTUVWX', 'orderId' => 'GTH-1001',
                'amount' => 100000, 'token' => 'TND', 'status' => 'completed',
            ]])
        );
        \Drupal\Core\Controller\ControllerBase::$entityTypeManager = new \StubEntityTypeManager([
            new \StubOrder(12, 'GTH-1001', '100.000', 7),
        ]);

        foreach ([7 => 200, 8 => 404, 0 => 404] as $uid => $expected) {
            \Drupal\Core\Controller\ControllerBase::$account = new \StubAccount($uid);
            $response = (new KonnectApiController(\Drupal::$services['commerce_konnect.api_client']))->getPaymentStatus('ABCDEFGHIJKLMNOPQRSTUVWX');
            self::assertSame($expected, $response->getStatusCode(), "uid {$uid}");
        }
    }
}
