<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use CommerceGuys\Addressing\AddressInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_konnect\Exception\KonnectApiException;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\key\KeyRepositoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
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
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Key repository, holding the API key.
   */
  protected KeyRepositoryInterface $keyRepository;

  /**
   * API base URL.
   */
  protected string $apiBaseUrl;

  /**
   * Receiving wallet ID.
   */
  protected string $walletId;

  /**
   * Public HTTPS base URL of this site, from configuration — never the request.
   */
  protected string $siteBaseUrl;

  /**
   * Constructor.
   */
  public function __construct(
    ClientInterface $http_client,
    ConfigFactoryInterface $config_factory,
    LoggerChannelFactoryInterface $logger_factory,
    KeyRepositoryInterface $key_repository,
  ) {
    $this->httpClient = $http_client;
    $this->keyRepository = $key_repository;
    $this->configFactory = $config_factory;
    $this->logger = $logger_factory->get('commerce_konnect');

    $config = $this->configFactory->get('commerce_payment.commerce_payment_gateway.konnect');
    $mode = $config->get('mode') ?? 'test';
    $this->walletId = $config->get('configuration.wallet_id') ?? '';
    // WHY: the Host header is client-controlled; URLs sent to Konnect are built
    // from configuration only (host header poisoning).
    $this->siteBaseUrl = rtrim((string) ($config->get('configuration.site_base_url') ?? ''), '/');

    $this->apiBaseUrl = ($mode === 'live')
      ? 'https://api.konnect.network'
      : 'https://api.sandbox.konnect.network';
  }

  /**
   * Initialize payment with Konnect.
   */
  public function initPayment(OrderInterface $order): array {
    if (!str_starts_with($this->siteBaseUrl, 'https://')) {
      throw new KonnectApiException('Konnect gateway: site base URL is not configured (https:// required)');
    }

    $billing_profile = $order->getBillingProfile();
    if (!$billing_profile) {
      throw new KonnectApiException('Order missing billing profile');
    }

    $address = $billing_profile->get('address')->first();
    if (!$address instanceof AddressInterface) {
      throw new KonnectApiException('Billing profile missing address');
    }

    $email = $order->getEmail();
    if (!$email) {
      throw new KonnectApiException('Order missing email');
    }

    $total_price = $order->getTotalPrice();
    $amount_millimes = self::toMillimes($total_price->getNumber());

    $order_number = $order->getOrderNumber();
    // WHY: return and cancel URLs are computed here, never taken from the
    // client (open redirect from a genuine Konnect page, CWE-601). They match
    // the routes commerce_konnect.return and commerce_konnect.cancel; Konnect
    // appends ?payment_ref=… to the success URL.
    $webhook_url = $this->siteBaseUrl . '/konnect/webhook';
    $success_url = $this->siteBaseUrl . '/konnect/return/' . $order->id();
    $fail_url = $this->siteBaseUrl . '/konnect/cancel/' . $order->id();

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
      'firstName' => ($address->getGivenName() ?? '') ?: 'Customer',
      'lastName' => $address->getFamilyName() ?? '',
      // An address has no phone number; a profile may carry one in field_phone.
      'phoneNumber' => $billing_profile->hasField('field_phone') ? $billing_profile->get('field_phone')->getString() : '',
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
          'headers' => $this->headers(),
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
          if ($e instanceof BadResponseException) {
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
        'headers' => $this->headers(),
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
      $status = $e instanceof BadResponseException ? $e->getResponse()->getStatusCode() : 0;
      if ($status === 404) {
        throw (new KonnectApiException('Payment not found', 0, $e))->setStatusCode(404);
      }
      throw (new KonnectApiException('Failed to get payment', 0, $e))->setStatusCode($status);
    }
  }

  /**
   * Converts a dinar amount to millimes, the unit of the Konnect API.
   *
   * Public and static so that every comparison with a Konnect amount uses the
   * very conversion that produced it.
   */
  public static function toMillimes(string $amount): int {
    return (int) round((float) $amount * 1000);
  }

  /**
   * The receiving wallet ID ('' when not configured).
   */
  public function getWalletId(): string {
    return $this->walletId;
  }

  /**
   * Request headers, with the API key from the Key module.
   *
   * @throws \Drupal\commerce_konnect\Exception\KonnectApiException
   *   When the key is missing: no call leaves without authentication.
   */
  protected function headers(): array {
    $key = $this->keyRepository->getKey('konnect_api_key');
    $api_key = $key ? (string) $key->getKeyValue() : '';
    if ($api_key === '') {
      throw new KonnectApiException('Konnect API key (Key module: konnect_api_key) is not configured');
    }
    return ['Content-Type' => 'application/json', 'x-api-key' => $api_key];
  }

}
