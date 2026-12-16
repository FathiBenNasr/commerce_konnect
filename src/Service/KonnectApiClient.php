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
    $this->walletId = Narrow::str($config->get('configuration.wallet_id'));
    // WHY: the Host header is client-controlled; URLs sent to Konnect are built
    // from configuration only (host header poisoning).
    $this->siteBaseUrl = rtrim(Narrow::str($config->get('configuration.site_base_url')), '/');

    $this->apiBaseUrl = ($mode === 'live')
      ? 'https://api.konnect.network'
      : 'https://api.sandbox.konnect.network';
  }

  /**
   * Initialize payment with Konnect.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order to pay.
   *
   * @return array{payUrl: string, paymentRef: string}
   *   The Konnect payment page and payment reference.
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
    if ($total_price === NULL) {
      throw new KonnectApiException('Order has no total');
    }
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
        $data = Narrow::map(json_decode($body, TRUE));
        $pay_url = Narrow::str($data['payUrl'] ?? NULL);
        $payment_ref = Narrow::str($data['paymentRef'] ?? NULL);

        if ($pay_url === '' || $payment_ref === '') {
          throw new KonnectApiException('Invalid API response');
        }
        if (!self::isPaymentPageUrl($pay_url)) {
          // Never send a buyer to an address that is not a Konnect page.
          throw new KonnectApiException('Konnect returned an unexpected payment page URL');
        }

        $this->logger->info('Payment initialized: @order, ref: @ref', [
          '@order' => $order_number,
          '@ref' => $payment_ref,
        ]);

        return [
          'payUrl' => $pay_url,
          'paymentRef' => $payment_ref,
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
   * Whether a URL is an HTTPS konnect.network page without credentials.
   */
  public static function isPaymentPageUrl(string $url): bool {
    $parts = parse_url($url);
    return is_array($parts)
      && ($parts['scheme'] ?? '') === 'https'
      && !isset($parts['user']) && !isset($parts['pass'])
      && preg_match('/^([a-z0-9-]+\.)*konnect\.network$/', strtolower($parts['host'] ?? '')) === 1;
  }

  /**
   * Get payment details from Konnect.
   *
   * @param string $payment_ref
   *   The 24-character Konnect payment reference.
   *
   * @return array<string, mixed>
   *   The payment, with at least paymentRef, orderId, amount, token, status.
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
      $data = Narrow::map(json_decode($body, TRUE));
      $payment = Narrow::map($data['payment'] ?? NULL);
      if ($payment === []) {
        throw new KonnectApiException('Invalid API response');
      }

      $required = ['paymentRef', 'orderId', 'amount', 'token', 'status'];
      foreach ($required as $field) {
        if (!isset($payment[$field])) {
          throw new KonnectApiException("Missing field: $field");
        }
      }

      $this->logger->info('Payment details: @ref, status: @status', [
        '@ref' => $payment_ref,
        '@status' => Narrow::str($payment['status']),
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
   *
   * @return array<string, string>
   *   The request headers.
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
