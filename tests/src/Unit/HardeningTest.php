<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

require_once __DIR__ . '/../../stubs.php';
require_once __DIR__ . '/../../../src/Exception/KonnectApiException.php';
require_once __DIR__ . '/../../../src/Service/KonnectApiClient.php';
require_once __DIR__ . '/../../../src/Service/SecurityValidator.php';
require_once __DIR__ . '/../../../src/Controller/KonnectWebhookController.php';

use Drupal\commerce_konnect\Controller\KonnectWebhookController;
use Drupal\commerce_konnect\Exception\KonnectApiException;
use Drupal\commerce_konnect\Service\KonnectApiClient;
use Drupal\commerce_konnect\Service\SecurityValidator;
use PHPUnit\Framework\TestCase;

/**
 * Defects found while bringing PHPStan to level max (16 December 2026).
 *
 * @group commerce_konnect
 */
final class HardeningTest extends TestCase
{
    private const WALLET = 'wallet-of-the-shop';
    private const REF = 'ABCDEFGHIJKLMNOPQRSTUVWX';

    /** @param array<string, mixed> $answer */
    private function client(array $answer): KonnectApiClient
    {
        $r = new \ReflectionClass(KonnectApiClient::class);
        $client = $r->newInstanceWithoutConstructor();
        $r->getProperty('httpClient')->setValue($client, new \RecordingHttpClient($answer));
        $r->getProperty('configFactory')->setValue($client, new \NullConfigFactory());
        $r->getProperty('logger')->setValue($client, new \RecordingLogger());
        $r->getProperty('apiBaseUrl')->setValue($client, 'https://api.sandbox.konnect.network');
        $r->getProperty('walletId')->setValue($client, self::WALLET);
        $r->getProperty('siteBaseUrl')->setValue($client, 'https://shop.example.tn');
        $r->getProperty('keyRepository')->setValue($client, new \StubKeyRepository(['konnect_api_key' => 'k']));
        return $client;
    }

    private function validator(KonnectApiClient $client, int $existingPayments = 0): SecurityValidator
    {
        $r = new \ReflectionClass(SecurityValidator::class);
        $validator = $r->newInstanceWithoutConstructor();
        $r->getProperty('apiClient')->setValue($validator, $client);
        $r->getProperty('logger')->setValue($validator, new \RecordingLogger());
        $r->getProperty('entityTypeManager')->setValue($validator, new class ($existingPayments) implements \Drupal\Core\Entity\EntityTypeManagerInterface {
            public function __construct(private int $n) {}
            public function getStorage($type)
            {
                return new class ($this->n) {
                    public function __construct(private int $n) {}
                    public function getQuery()
                    {
                        return new class ($this->n) {
                            public function __construct(private int $n) {}
                            public function condition($f, $v) { return $this; }
                            public function accessCheck($b) { return $this; }
                            public function count() { return $this; }
                            public function execute() { return $this->n; }
                        };
                    }
                };
            }
        });
        return $validator;
    }

    /** @return array<string, mixed> */
    private static function payment(array $over = []): array
    {
        return ['payment' => $over + [
            'paymentRef' => self::REF, 'orderId' => 'GTH-1001', 'amount' => 100000,
            'token' => 'TND', 'status' => 'completed', 'receiverWalletId' => self::WALLET,
        ]];
    }

    /** An order loaded from the database has a string id: no TypeError. */
    public function testAnHonestPaymentOfAStringIdOrderValidates(): void
    {
        $order = new \StubOrder('12', 'GTH-1001', '100.000');
        self::assertTrue($this->validator($this->client(self::payment()))->validateWebhook(['paymentRef' => self::REF], $order));
    }

    /** A loose in_array() took TRUE for a valid status. */
    public function testAStatusThatIsNotAStringIsRefused(): void
    {
        $order = new \StubOrder('12', 'GTH-1001', '100.000');
        foreach ([true, 1, ['completed']] as $status) {
            $client = $this->client(self::payment(['status' => $status]));
            self::assertFalse($this->validator($client)->validateWebhook(['paymentRef' => self::REF], $order));
        }
    }

    public function testATimestampThatIsNotAnIntegerIsRefused(): void
    {
        $validator = $this->validator($this->client([]));
        self::assertTrue($validator->validateWebhookTimestamp(['timestamp' => \time()]));
        foreach ([[\time()], 'soon', true, null, 0, \time() . 'abc', \time() . '.5'] as $timestamp) {
            self::assertFalse($validator->validateWebhookTimestamp(['timestamp' => $timestamp]));
        }
    }

    public function testTheBuyerIsOnlySentToAKonnectPage(): void
    {
        self::assertTrue(KonnectApiClient::isPaymentPageUrl('https://gateway.sandbox.konnect.network/pay?x=1'));
        foreach (['http://gateway.konnect.network/pay', 'https://konnect.network.evil.tn/pay',
                  'https://user:pw@gateway.konnect.network/', 'https://evilkonnect.network/', 'javascript:alert(1)'] as $url) {
            self::assertFalse(KonnectApiClient::isPaymentPageUrl($url), $url);
        }
        $thrown = null;
        try {
            $this->client(['payUrl' => 'https://phish.example.org/pay', 'paymentRef' => self::REF])
                ->initPayment(new \StubOrder(12, 'GTH-1001', '100.000'));
        }
        catch (KonnectApiException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown);
    }

    /** A list where a string is expected is refused, not a TypeError. */
    public function testWebhookFieldsOfTheWrongShapeAreRefused(): void
    {
        $c = (new \ReflectionClass(KonnectWebhookController::class))->newInstanceWithoutConstructor();
        $check = new \ReflectionMethod($c, 'validateWebhookData');
        self::assertTrue($check->invoke($c, ['paymentRef' => self::REF, 'orderId' => '12', 'status' => 'completed']));
        foreach ([['paymentRef' => [self::REF]], ['orderId' => ['12']], ['orderId' => '1.5'], ['orderId' => '0']] as $bad) {
            self::assertFalse($check->invoke($c, $bad + ['paymentRef' => self::REF, 'orderId' => '12', 'status' => 'completed']), \json_encode($bad));
        }
        self::assertFalse($check->invoke($c, []));
    }

    /** Commerce places the order whenever onReturn() returns: every failure throws. */
    public function testTheGatewayReturnThrowsOnEveryFailure(): void
    {
        $src = (string) \file_get_contents(__DIR__ . '/../../../src/Plugin/Commerce/PaymentGateway/Konnect.php');
        $start = \strpos($src, 'public function onReturn(');
        $end = \strpos($src, 'public function onNotify(');
        self::assertTrue($start !== false && $end !== false);
        $body = \substr($src, (int) $start, (int) $end - (int) $start);
        self::assertStringNotContainsString('return;', $body);
        self::assertStringNotContainsString('addError(', $body);
        self::assertSame(5, \substr_count($body, 'throw new PaymentGatewayException('));
        self::assertStringContainsString("!== 'completed') {\n      throw new PaymentGatewayException(", $body);
    }
}
