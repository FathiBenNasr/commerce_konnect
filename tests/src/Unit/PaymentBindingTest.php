<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../stubs.php';
require_once __DIR__ . '/../../../src/Exception/KonnectApiException.php';
require_once __DIR__ . '/../../../src/Service/KonnectApiClient.php';
require_once __DIR__ . '/../../../src/Service/SecurityValidator.php';

use Drupal\commerce_konnect\Service\KonnectApiClient;
use Drupal\commerce_konnect\Service\SecurityValidator;

/**
 * A Konnect payment settles an order only if it is that order's payment.
 *
 * Before 3.2.0 the return route and the webhook compared Konnect's amount, in
 * millimes, with the order total in dinars: an honest 100 TND payment
 * (100000) was refused, and a 100-millime payment was accepted for a 100 TND
 * order. Neither the currency nor the receiving wallet was compared, and the
 * webhook never compared the order at all. These tests run without Drupal
 * (standalone stubs: `php tests/run.php`).
 *
 * @coversDefaultClass \Drupal\commerce_konnect\Service\SecurityValidator
 * @group commerce_konnect
 */
final class PaymentBindingTest extends TestCase
{
    private const WALLET = '5f7a209aeb3f76490ac4a3d1';

    private function validator(): SecurityValidator
    {
        $client = (new \ReflectionClass(KonnectApiClient::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(KonnectApiClient::class, 'walletId'))->setValue($client, self::WALLET);

        $reflection = new \ReflectionClass(SecurityValidator::class);
        $validator  = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('apiClient')->setValue($validator, $client);
        $reflection->getProperty('logger')->setValue($validator, new \RecordingLogger());
        return $validator;
    }

    /** Konnect's answer for an honest payment of $order. */
    private static function payment(array $over = []): array
    {
        return $over + [
            'paymentRef' => 'ABCDEFGHIJKLMNOPQRSTUVWX',
            'orderId' => 'GTH-1001',
            'amount' => 100000,
            'token' => 'TND',
            'status' => 'completed',
            'receiverWalletId' => self::WALLET,
        ];
    }

    private static function order(): \StubOrder
    {
        return new \StubOrder(12, 'GTH-1001', '100.000');
    }

    /** 100 TND paid as 100000 millimes, to our wallet, for this order: accepted. */
    public function testAnHonestPaymentInMillimesIsAccepted(): void
    {
        self::assertTrue($this->validator()->verifyPaymentMatchesOrder(self::payment(), self::order()));
    }

    /** The wallet may come back as an object. */
    public function testTheWalletAsAnObjectIsUnderstood(): void
    {
        $payment = self::payment(['receiverWalletId' => null, 'receiverWallet' => ['_id' => self::WALLET]]);
        unset($payment['receiverWalletId']);
        self::assertTrue($this->validator()->verifyPaymentMatchesOrder($payment, self::order()));
    }

    /** 100 millimes (0.1 TND) presented for a 100 TND order: refused. */
    public function testAnAmountInDinarsIsRefused(): void
    {
        self::assertFalse($this->validator()->verifyPaymentMatchesOrder(self::payment(['amount' => 100]), self::order()));
    }

    /** One millime short: refused — the comparison is exact. */
    public function testOneMillimeShortIsRefused(): void
    {
        self::assertFalse($this->validator()->verifyPaymentMatchesOrder(self::payment(['amount' => 99999]), self::order()));
    }

    /** An amount sent as a string or a float is not trusted. */
    public function testANonIntegerAmountIsRefused(): void
    {
        self::assertFalse($this->validator()->verifyPaymentMatchesOrder(self::payment(['amount' => '100000']), self::order()));
        self::assertFalse($this->validator()->verifyPaymentMatchesOrder(self::payment(['amount' => 100000.0]), self::order()));
    }

    /** A genuine payment for another order does not settle this one. */
    public function testAPaymentForAnotherOrderIsRefused(): void
    {
        self::assertFalse($this->validator()->verifyPaymentMatchesOrder(self::payment(['orderId' => 'GTH-1002']), self::order()));
    }

    /** A payment to someone else's wallet does not settle our order. */
    public function testAPaymentToAnotherWalletIsRefused(): void
    {
        self::assertFalse($this->validator()->verifyPaymentMatchesOrder(
            self::payment(['receiverWalletId' => 'ffffffffffffffffffffffff']), self::order()));
        $payment = self::payment();
        unset($payment['receiverWalletId']);
        self::assertFalse($this->validator()->verifyPaymentMatchesOrder($payment, self::order()), 'missing wallet');
    }

    /** Same number, other currency: refused. */
    public function testAnotherCurrencyIsRefused(): void
    {
        self::assertFalse($this->validator()->verifyPaymentMatchesOrder(self::payment(['token' => 'EUR']), self::order()));
    }

    /** No wallet configured on our side: nothing can match. */
    public function testNoConfiguredWalletRefusesEverything(): void
    {
        $validator = $this->validator();
        $client = (new \ReflectionProperty(SecurityValidator::class, 'apiClient'))->getValue($validator);
        (new \ReflectionProperty(KonnectApiClient::class, 'walletId'))->setValue($client, '');
        self::assertFalse($validator->verifyPaymentMatchesOrder(self::payment(['receiverWalletId' => '']), self::order()));
    }
}
