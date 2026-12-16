<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\key\KeyRepositoryInterface;

/**
 * Security validator service for Konnect payments.
 */
class SecurityValidator {

  /**
   * Konnect API client.
   */
  protected KonnectApiClient $apiClient;

  /**
   * Entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Logger channel.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Key repository, holding the webhook secret.
   */
  protected KeyRepositoryInterface $keyRepository;

  /**
   * Constructor.
   */
  public function __construct(
    KonnectApiClient $api_client,
    EntityTypeManagerInterface $entity_type_manager,
    LoggerChannelFactoryInterface $logger_factory,
    KeyRepositoryInterface $key_repository,
  ) {
    $this->apiClient = $api_client;
    $this->keyRepository = $key_repository;
    $this->entityTypeManager = $entity_type_manager;
    $this->logger = $logger_factory->get('commerce_konnect');
  }

  /**
   * Validate webhook data via API verification.
   *
   * @param array<string, mixed> $webhook_data
   *   Webhook data; only paymentRef is read.
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order the payment claims to settle.
   *
   * @return bool
   *   TRUE if Konnect reports a payment for this order.
   */
  public function validateWebhook(array $webhook_data, OrderInterface $order): bool {
    // Step 1: Extract paymentRef.
    $payment_ref = Narrow::str($webhook_data['paymentRef'] ?? NULL);
    if ($payment_ref === '') {
      $this->logger->warning('Webhook missing paymentRef');
      return FALSE;
    }

    // Step 2: Call API to verify.
    try {
      $payment_details = $this->apiClient->getPaymentDetails($payment_ref);
    }
    catch (\Exception $e) {
      $this->logger->warning('Webhook validation failed - API error: @msg', [
        '@msg' => $e->getMessage(),
      ]);
      return FALSE;
    }

    // Steps 3-5: the payment Konnect reports is the one this order asked for.
    if (!$this->verifyPaymentMatchesOrder($payment_details, $order)) {
      return FALSE;
    }

    // Step 6: Verify status is valid.
    $valid_statuses = ['pending', 'completed', 'failed', 'cancelled'];
    // Strict: a loose in_array() accepted TRUE as a valid status.
    if (!in_array(Narrow::str($payment_details['status'] ?? NULL), $valid_statuses, TRUE)) {
      $this->logger->warning('Invalid payment status: @status', [
        '@status' => $payment_details['status'],
      ]);
      return FALSE;
    }

    // Step 7: Check for duplicate.
    if ($this->isPaymentDuplicate($payment_ref, (string) $order->id())) {
      $this->logger->info('Duplicate webhook ignored: @ref', ['@ref' => $payment_ref]);
      return TRUE;
    }

    // Step 8: All checks passed.
    $this->logger->info('Webhook validated successfully: @ref', ['@ref' => $payment_ref]);
    return TRUE;
  }

  /**
   * Binds a payment, as reported by the Konnect API, to an order.
   *
   * The single check used by the return route, the webhook and the gateway
   * plugin. Every field must match; anything missing refuses (fail closed):
   * - orderId: the order number sent by KonnectApiClient::initPayment();
   * - amount: in millimes, as sent — the order total is in dinars;
   * - token: the order currency;
   * - receiver wallet: ours, or a payment made to the attacker's own wallet
   *   under our order number would settle the order.
   *
   * @param array<string, mixed> $payment_details
   *   The "payment" object returned by KonnectApiClient::getPaymentDetails().
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order the payment claims to settle.
   *
   * @return bool
   *   TRUE only if the payment is for this order, this amount, this currency
   *   and our wallet.
   */
  public function verifyPaymentMatchesOrder(array $payment_details, OrderInterface $order): bool {
    $total_price = $order->getTotalPrice();
    if ($total_price === NULL) {
      return FALSE;
    }

    $checks = [
      'orderId' => [Narrow::str($payment_details['orderId'] ?? NULL), (string) $order->getOrderNumber()],
      'amount' => [
        is_int($payment_details['amount'] ?? NULL) ? $payment_details['amount'] : NULL,
        KonnectApiClient::toMillimes($total_price->getNumber()),
      ],
      'token' => [Narrow::str($payment_details['token'] ?? NULL), $total_price->getCurrencyCode()],
      'receiverWallet' => [self::receiverWallet($payment_details), $this->apiClient->getWalletId()],
    ];

    foreach ($checks as $field => [$got, $expected]) {
      if ($expected === '' || $got !== $expected) {
        $this->logger->warning('SECURITY: Konnect payment @field mismatch for order @order', [
          '@field' => $field,
          '@order' => $order->id(),
        ]);
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * The receiver wallet id of a payment, whichever shape the API returns.
   *
   * @param array<string, mixed> $payment_details
   *   The payment.
   *
   * @return string|null
   *   The wallet id, or NULL when absent.
   */
  protected static function receiverWallet(array $payment_details): ?string {
    $wallet = $payment_details['receiverWalletId'] ?? $payment_details['receiverWallet'] ?? NULL;
    if (is_array($wallet)) {
      $wallet = $wallet['_id'] ?? $wallet['id'] ?? NULL;
    }
    return is_string($wallet) ? $wallet : NULL;
  }

  /**
   * Check if payment already processed.
   *
   * WHY: an entity id is a string once loaded from the database; declared as
   * int under strict_types, every validation ended in a TypeError.
   */
  public function isPaymentDuplicate(string $payment_ref, int|string $order_id): bool {
    $storage = $this->entityTypeManager->getStorage('commerce_payment');

    $query = $storage->getQuery()
      ->condition('remote_id', $payment_ref)
      ->condition('order_id', $order_id)
      ->accessCheck(FALSE)
      ->count();

    $count = $query->execute();

    return $count > 0;
  }

  /**
   * Validate payment reference format.
   */
  public function validatePaymentRefFormat(string $payment_ref): bool {
    if (strlen($payment_ref) !== 24) {
      return FALSE;
    }

    if (!ctype_alnum($payment_ref)) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Verify webhook HMAC-SHA256 signature.
   *
   * CRITICAL SECURITY METHOD - Prevents webhook forgery.
   *
   * OWASP ASVS V8.2: Verify cryptographic signatures
   * OWASP ASVS V8.3: Use timing-safe comparison
   *
   * Algorithm:
   * 1. Get webhook secret from Key module (NOT from config)
   * 2. Calculate HMAC-SHA256(webhook_body, secret)
   * 3. Compare with received signature (timing-safe)
   *
   * @param string $content
   *   Raw webhook body (JSON string).
   * @param string $received_signature
   *   Signature from X-Konnect-Signature header.
   *
   * @return bool
   *   TRUE if signature valid, FALSE otherwise.
   */
  public function verifyWebhookSignature(string $content, string $received_signature): bool {
    // Step 1: Get webhook secret from Key module (secure storage).
    $key = $this->keyRepository->getKey('konnect_webhook_secret');

    if ($key === NULL) {
      $this->logger->critical('SECURITY: Webhook secret key not configured');
      return FALSE;
    }

    $webhook_secret = $key->getKeyValue();

    if (empty($webhook_secret)) {
      $this->logger->critical('SECURITY: Webhook secret is empty');
      return FALSE;
    }

    // Step 2: Calculate expected HMAC-SHA256 signature.
    $expected_signature = hash_hmac('sha256', $content, $webhook_secret);

    // Step 3: Timing-safe comparison (prevents timing attacks).
    // CRITICAL: Use hash_equals() NOT == for security.
    if (!hash_equals($expected_signature, $received_signature)) {
      // WHY: no part of the expected signature in the log — it is derived from
      // the secret, and a log reader must not get closer to forging one.
      $this->logger->warning('SECURITY: Invalid webhook signature');
      return FALSE;
    }

    // Step 4: Signature valid.
    $this->logger->debug('Webhook signature validated successfully');
    return TRUE;
  }

  /**
   * Validate webhook timestamp (replay attack protection).
   *
   * Rejects webhooks older than 5 minutes (stale).
   * Rejects webhooks from future (clock skew max 1 minute).
   *
   * OWASP ASVS V9.1: Reject stale requests
   *
   * @param array<string, mixed> $webhook_data
   *   Webhook payload.
   *
   * @return bool
   *   TRUE if timestamp fresh, FALSE if stale or invalid.
   */
  public function validateWebhookTimestamp(array $webhook_data): bool {
    // Step 1: Check timestamp field exists.
    // A timestamp that is not plainly an integer is refused, like a missing
    // one: (int) cast a list or a word to 0 or 1.
    $webhook_timestamp = Narrow::int($webhook_data['timestamp'] ?? NULL);
    if ($webhook_timestamp <= 0) {
      $this->logger->warning('SECURITY: Webhook missing timestamp field');
      return FALSE;
    }
    $current_timestamp = time();

    // Step 2: Calculate age.
    $age_seconds = $current_timestamp - $webhook_timestamp;

    // Step 3: Reject if older than 5 minutes (300 seconds).
    $max_age_seconds = 300;

    if ($age_seconds > $max_age_seconds) {
      $this->logger->warning('SECURITY: Webhook too old (replay attack?)', [
        'age_seconds' => $age_seconds,
        'max_age' => $max_age_seconds,
        'webhook_timestamp' => date('Y-m-d H:i:s', $webhook_timestamp),
      ]);
      return FALSE;
    }

    // Step 4: Reject if from future (allow 60s clock skew).
    $max_future_skew = 60;

    if ($age_seconds < -$max_future_skew) {
      $this->logger->warning('SECURITY: Webhook from future (clock skew)', [
        'age_seconds' => $age_seconds,
        'webhook_timestamp' => date('Y-m-d H:i:s', $webhook_timestamp),
      ]);
      return FALSE;
    }

    // Step 5: Timestamp valid.
    return TRUE;
  }

}
