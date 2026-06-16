<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_konnect\Exception\KonnectApiException;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Konnect API client service.
 *
 * Handles communication with Konnect API v2.0.
 */
class KonnectApiClient {

  /**
   * HTTP client.
   */
  protected ClientInterface $httpClient;

  /**
   * Config factory.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * Logger channel.
   */
  protected $logger;

  /**
   * API base URL.
   */
  protected string $apiBaseUrl;

  /**
   * Wallet ID (API key).
   */
  protected string $walletId;

  /**
   * Constructor.
   */
  public function __construct(
    ClientInterface $http_client,
    ConfigFactoryInterface $config_factory,
    LoggerChannelFactoryInterface $logger_factory
  ): void {
    $this->httpClient = $http_client;
    $this->configFactory = $config_factory;
    $this->logger = $logger_factory->get('commerce_konnect');

    $config = $this->configFactory->get('commerce_payment.commerce_payment_gateway.konnect');
    $mode = $config->get('mode') ?? 'test';
    $this->walletId = $config->get('configuration.wallet_id') ?? '';

    $this->apiBaseUrl = ($mode === 'live')
      ? 'https://api.konnect.network'
      : 'https://api.sandbox.konnect.network';
  }

  /**
   * Initialize payment with Konnect.
   */
  public function initPayment(OrderInterface $order, array $options = []): array {
    $billing_profile = $order->getBillingProfile();
    if (!$billing_profile) {
      throw new KonnectApiException('Order missing billing profile');
    }

    $address = $billing_profile->get('address')->first();
    if (!$address) {
      throw new KonnectApiException('Billing profile missing address');
    }

    $email = $order->getEmail();
    if (!$email) {
      throw new KonnectApiException('Order missing email');
    }

    $total_price = $order->getTotalPrice();
    $amount_millimes = $this->convertToMillimes(
      $total_price->getNumber(),
      $total_price->getCurrencyCode()
    );

    $order_number = $order->getOrderNumber();
    $base_url = \Drupal::request()->getSchemeAndHttpHost();
    $webhook_url = $base_url . '/konnect/webhook';
    $success_url = $options['return_url'] ?? $base_url . '/konnect/return?payment_ref={payment_ref}';
    $fail_url = $options['cancel_url'] ?? $base_url . '/checkout/' . $order->id() . '/payment';

    $config = $this->configFactory->get('commerce_payment.commerce_payment_gateway.konnect');
    $accepted_methods = $config->get('configuration.accepted_methods') ?? ['wallet', 'bank_card', 'e-DINAR'];
    $add_fees = $config->get('configuration.add_fees') ?? TRUE;
    $lifespan = $config->get('configuration.lifespan') ?? 60;

    $payload = [
      'receiverWalletId' => $this->walletId,
      'token' => $total_price->getCurrencyCode(),
      'amount' => $amount_millimes,
      'type' => 'immediate',
      'description' => 'Order ' . $order_number,
      'acceptedPaymentMethods' => $accepted_methods,
      'lifespan' => $lifespan,
      'checkoutForm' => TRUE,
      'addPaymentFeesToAmount' => $add_fees,
      'firstName' => $address->getGivenName() ?? 'Customer',
      'lastName' => $address->getFamilyName() ?? '',
      'phoneNumber' => $address->getPhoneNumber() ?? '',
      'email' => $email,
      'orderId' => $order_number,
      'webhook' => $webhook_url,
      'silentWebhook' => TRUE,
      'successUrl' => $success_url,
      'failUrl' => $fail_url,
    ];

    $url = $this->apiBaseUrl . '/api/v2/payments/init-payment';
    $attempt = 0;
    $max_attempts = 3;

    while ($attempt < $max_attempts) {
      try {
        $response = $this->httpClient->request('POST', $url, [
          'json' => $payload,
          'timeout' => 10,
          'headers' => ['Content-Type' => 'application/json'],
        ]);

        $body = (string) $response->getBody();
        $data = json_decode($body, TRUE);

        if (!isset($data['payUrl']) || !isset($data['paymentRef'])) {
          throw new KonnectApiException('Invalid API response');
        }

        $this->logger->info('Payment initialized: @order, ref: @ref', [
          '@order' => $order_number,
          '@ref' => $data['paymentRef'],
        ]);

        return [
          'payUrl' => $data['payUrl'],
          'paymentRef' => $data['paymentRef'],
        ];
      }
      catch (RequestException $e) {
        $attempt++;
        if ($attempt >= $max_attempts) {
          $this->logger->error('Payment init failed: @msg', ['@msg' => $e->getMessage()]);
          $exception = new KonnectApiException('Failed to initialize payment: ' . $e->getMessage(), 0, $e);
          if ($e->hasResponse()) {
            $exception->setStatusCode($e->getResponse()->getStatusCode());
          }
          throw $exception;
        }
        usleep(100000 * $attempt);
      }
    }

    throw new KonnectApiException('Unexpected error');
  }

  /**
   * Get payment details from Konnect.
   */
  public function getPaymentDetails(string $payment_ref): array {
    if (strlen($payment_ref) !== 24 || !ctype_alnum($payment_ref)) {
      throw new KonnectApiException('Invalid payment reference format');
    }

    $url = $this->apiBaseUrl . '/api/v2/payments/' . $payment_ref;

    try {
      $response = $this->httpClient->request('GET', $url, [
        'timeout' => 5,
        'headers' => ['Content-Type' => 'application/json'],
      ]);

      $body = (string) $response->getBody();
      $data = json_decode($body, TRUE);

      if (!isset($data['payment'])) {
        throw new KonnectApiException('Invalid API response');
      }

      $payment = $data['payment'];
      $required = ['paymentRef', 'orderId', 'amount', 'token', 'status'];
      foreach ($required as $field) {
        if (!isset($payment[$field])) {
          throw new KonnectApiException("Missing field: $field");
        }
      }

      $this->logger->info('Payment details: @ref, status: @status', [
        '@ref' => $payment_ref,
        '@status' => $payment['status'],
      ]);

      return $payment;
    }
    catch (RequestException $e) {
      $status = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 0;
      if ($status === 404) {
        throw (new KonnectApiException('Payment not found', 0, $e))->setStatusCode(404);
      }
      throw (new KonnectApiException('Failed to get payment', 0, $e))->setStatusCode($status);
    }
  }

  /**
   * Convert amount to millimes.
   */
  protected function convertToMillimes(string $amount, string $currency): int {
    return (int) round((float) $amount * 1000);
  }

}
