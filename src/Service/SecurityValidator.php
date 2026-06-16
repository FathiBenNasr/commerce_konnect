<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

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
   */
  protected $logger;

  /**
   * Constructor.
   */
  public function __construct(
    KonnectApiClient $api_client,
    EntityTypeManagerInterface $entity_type_manager,
    LoggerChannelFactoryInterface $logger_factory
  ): void {
    $this->apiClient = $api_client;
    $this->entityTypeManager = $entity_type_manager;
    $this->logger = $logger_factory->get('commerce_konnect');
  }

  /**
   * Validate webhook data via API verification.
   */
  public function validateWebhook(array $webhook_data, OrderInterface $order): bool {
    // Step 1: Extract paymentRef.
    if (!isset($webhook_data['paymentRef'])) {
      $this->logger->warning('Webhook missing paymentRef');
      return FALSE;
    }

    $payment_ref = $webhook_data['paymentRef'];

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

    // Step 3: Verify orderId matches.
    $expected_order_id = $order->getOrderNumber();
    if ($payment_details['orderId'] !== $expected_order_id) {
      $this->logger->warning('SECURITY: Order ID mismatch. Expected: @expected, Got: @got', [
        '@expected' => $expected_order_id,
        '@got' => $payment_details['orderId'],
      ]);
      return FALSE;
    }

    // Step 4: Calculate expected amount.
    $total_price = $order->getTotalPrice();
    $expected_amount = (int) round((float) $total_price->getNumber() * 1000);

    // Step 5: Verify amount matches.
    if ($payment_details['amount'] !== $expected_amount) {
      $this->logger->warning('SECURITY: Amount mismatch. Expected: @expected, Got: @got', [
        '@expected' => $expected_amount,
        '@got' => $payment_details['amount'],
      ]);
      return FALSE;
    }

    // Step 6: Verify status is valid.
    $valid_statuses = ['pending', 'completed', 'failed', 'cancelled'];
    if (!in_array($payment_details['status'], $valid_statuses)) {
      $this->logger->warning('Invalid payment status: @status', [
        '@status' => $payment_details['status'],
      ]);
      return FALSE;
    }

    // Step 7: Check for duplicate.
    if ($this->isPaymentDuplicate($payment_ref, $order->id())) {
      $this->logger->info('Duplicate webhook ignored: @ref', ['@ref' => $payment_ref]);
      return TRUE;
    }

    // Step 8: All checks passed.
    $this->logger->info('Webhook validated successfully: @ref', ['@ref' => $payment_ref]);
    return TRUE;
  }

  /**
   * Check if payment already processed.
   */
  public function isPaymentDuplicate(string $payment_ref, int $order_id): bool {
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
    $key_repository = \Drupal::service('key.repository');
    $key = $key_repository->getKey('konnect_webhook_secret');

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
      $this->logger->warning('SECURITY: Invalid webhook signature', [
        'expected_prefix' => substr($expected_signature, 0, 10),
        'received_prefix' => substr($received_signature, 0, 10),
      ]);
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
   * @param array $webhook_data
   *   Webhook payload.
   *
   * @return bool
   *   TRUE if timestamp fresh, FALSE if stale or invalid.
   */
  public function validateWebhookTimestamp(array $webhook_data): bool {
    // Step 1: Check timestamp field exists.
    if (!isset($webhook_data['timestamp'])) {
      $this->logger->warning('SECURITY: Webhook missing timestamp field');
      return FALSE;
    }

    $webhook_timestamp = (int) $webhook_data['timestamp'];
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
