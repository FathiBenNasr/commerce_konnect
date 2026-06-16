<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit\Service;

use Drupal\commerce_konnect\Exception\KonnectApiException;
use Drupal\commerce_konnect\Service\KonnectApiClient;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests for KonnectApiClient service.
 *
 * @coversDefaultClass \Drupal\commerce_konnect\Service\KonnectApiClient
 * @group commerce_konnect
 */
class KonnectApiClientTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The API client.
   */
  protected KonnectApiClient $apiClient;

  /**
   * Mock HTTP client.
   */
  protected $httpClient;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->httpClient = $this->prophesize(ClientInterface::class);

    $config = $this->prophesize(ImmutableConfig::class);
    $config->get('mode')->willReturn('test');
    $config->get('configuration.wallet_id')->willReturn('test_wallet_123');
    $config->get('configuration.accepted_methods')->willReturn(['wallet', 'bank_card']);
    $config->get('configuration.add_fees')->willReturn(TRUE);
    $config->get('configuration.lifespan')->willReturn(60);

    $configFactory = $this->prophesize(ConfigFactoryInterface::class);
    $configFactory->get('commerce_payment.commerce_payment_gateway.konnect')
      ->willReturn($config->reveal());

    $logger = $this->prophesize(LoggerChannelInterface::class);
    $loggerFactory = $this->prophesize(LoggerChannelFactoryInterface::class);
    $loggerFactory->get('commerce_konnect')->willReturn($logger->reveal());

    $this->apiClient = new KonnectApiClient(
      $this->httpClient->reveal(),
      $configFactory->reveal(),
      $loggerFactory->reveal()
    );
  }

  /**
   * Test initPayment success scenario.
   *
   * @covers ::initPayment
   */
  public function testInitPaymentSuccess(): void {
    $order = $this->createMockOrder('2026-001', '285.410', 'TND');

    $mock_response = new Response(200, [], json_encode([
      'payUrl' => 'https://gateway.sandbox.konnect.network/pay?ref=abc123',
      'paymentRef' => 'abc123def456ghi789jkl012',
    ]));

    $this->httpClient->request('POST', Argument::any(), Argument::any())
      ->willReturn($mock_response);

    $result = $this->apiClient->initPayment($order);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('payUrl', $result);
    $this->assertArrayHasKey('paymentRef', $result);
    $this->assertEquals('abc123def456ghi789jkl012', $result['paymentRef']);
  }

  /**
   * Test initPayment with missing billing profile.
   *
   * @covers ::initPayment
   */
  public function testInitPaymentMissingBillingProfile(): void {
    $order = $this->prophesize(OrderInterface::class);
    $order->getBillingProfile()->willReturn(NULL);

    $this->expectException(KonnectApiException::class);
    $this->expectExceptionMessage('billing profile');

    $this->apiClient->initPayment($order->reveal());
  }

  /**
   * Test initPayment with API error 500.
   *
   * @covers ::initPayment
   */
  public function testInitPaymentApiError500(): void {
    $order = $this->createMockOrder('2026-001', '100.000', 'TND');

    $request = new Request('POST', 'test');
    $response = new Response(500, [], 'Internal Server Error');
    $exception = new RequestException('Server error', $request, $response);

    $this->httpClient->request('POST', Argument::any(), Argument::any())
      ->willThrow($exception);

    $this->expectException(KonnectApiException::class);

    $this->apiClient->initPayment($order);
  }

  /**
   * Test getPaymentDetails success.
   *
   * @covers ::getPaymentDetails
   */
  public function testGetPaymentDetailsSuccess(): void {
    $mock_response = new Response(200, [], json_encode([
      'payment' => [
        'paymentRef' => 'abc123def456ghi789jkl012',
        'orderId' => '2026-001',
        'amount' => 285410,
        'token' => 'TND',
        'status' => 'completed',
        'paidAt' => '2026-01-10T10:00:00Z',
      ],
    ]));

    $this->httpClient->request('GET', Argument::any(), Argument::any())
      ->willReturn($mock_response);

    $result = $this->apiClient->getPaymentDetails('abc123def456ghi789jkl012');

    $this->assertIsArray($result);
    $this->assertEquals('abc123def456ghi789jkl012', $result['paymentRef']);
    $this->assertEquals('2026-001', $result['orderId']);
    $this->assertEquals(285410, $result['amount']);
    $this->assertEquals('completed', $result['status']);
  }

  /**
   * Test getPaymentDetails with invalid reference format.
   *
   * @covers ::getPaymentDetails
   */
  public function testGetPaymentDetailsInvalidFormat(): void {
    $this->expectException(KonnectApiException::class);
    $this->expectExceptionMessage('Invalid payment reference');

    $this->apiClient->getPaymentDetails('too-short');
  }

  /**
   * Test getPaymentDetails with 404 not found.
   *
   * @covers ::getPaymentDetails
   */
  public function testGetPaymentDetailsNotFound(): void {
    $request = new Request('GET', 'test');
    $response = new Response(404, [], 'Not Found');
    $exception = new RequestException('Not found', $request, $response);

    $this->httpClient->request('GET', Argument::any(), Argument::any())
      ->willThrow($exception);

    $this->expectException(KonnectApiException::class);
    $this->expectExceptionMessage('not found');

    $this->apiClient->getPaymentDetails('abc123def456ghi789jkl012');
  }

  /**
   * Test amount conversion TND.
   *
   * @covers ::convertToMillimes
   */
  public function testAmountConversionTND(): void {
    $reflection = new \ReflectionClass($this->apiClient);
    $method = $reflection->getMethod('convertToMillimes');
    $method->setAccessible(TRUE);

    $result = $method->invoke($this->apiClient, '285.410', 'TND');
    $this->assertEquals(285410, $result);

    $result = $method->invoke($this->apiClient, '100.500', 'TND');
    $this->assertEquals(100500, $result);

    $result = $method->invoke($this->apiClient, '0.001', 'TND');
    $this->assertEquals(1, $result);
  }

  /**
   * Test amount conversion EUR.
   *
   * @covers ::convertToMillimes
   */
  public function testAmountConversionEUR(): void {
    $reflection = new \ReflectionClass($this->apiClient);
    $method = $reflection->getMethod('convertToMillimes');
    $method->setAccessible(TRUE);

    $result = $method->invoke($this->apiClient, '100.50', 'EUR');
    $this->assertEquals(100500, $result);
  }

  /**
   * Create mock order.
   */
  protected function createMockOrder(string $order_number, string $amount, string $currency): OrderInterface {
    $order = $this->prophesize(OrderInterface::class);
    $order->getOrderNumber()->willReturn($order_number);
    $order->getTotalPrice()->willReturn(new Price($amount, $currency));
    $order->getEmail()->willReturn('test@example.com');
    $order->id()->willReturn(123);

    $address = $this->prophesize('\Drupal\address\AddressInterface');
    $address->getGivenName()->willReturn('John');
    $address->getFamilyName()->willReturn('Doe');
    $address->getPhoneNumber()->willReturn('+21612345678');

    $billing_profile = $this->prophesize('\Drupal\profile\Entity\ProfileInterface');
    $billing_profile->get('address')->willReturn((object) [
      'first' => fn() => $address->reveal(),
    ]);

    $order->getBillingProfile()->willReturn($billing_profile->reveal());

    return $order->reveal();
  }

}
