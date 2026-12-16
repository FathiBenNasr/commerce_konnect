<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Controller;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\commerce_konnect\Service\KonnectApiClient;
use Drupal\commerce_konnect\Service\Narrow;
use Drupal\commerce_konnect\Service\PaymentRecorder;
use Drupal\commerce_konnect\Service\SecurityValidator;
use Drupal\commerce_konnect\Service\TypedService;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Webhook controller for Konnect notifications.
 *
 * SECURITY PRINCIPLES:
 * 1. ALWAYS verify signature FIRST
 * 2. NEVER trust webhook data - re-query API
 * 3. Rate limit webhooks
 * 4. Log all security events
 * 5. Idempotent processing (handle duplicates)
 *
 * @package Drupal\commerce_konnect\Controller
 *
 * PSR-1: Class names MUST be StudlyCaps
 * PSR-4: Fully qualified class name matches file path
 * PSR-12: Strict types declaration
 */
final class KonnectWebhookController extends ControllerBase {

  /**
   * Flood event name and limit: 100 webhook calls per IP and per hour.
   */
  private const FLOOD_EVENT = 'commerce_konnect.webhook';
  private const FLOOD_LIMIT = 100;
  private const FLOOD_WINDOW = 3600;

  /**
   * The Konnect API client service.
   *
   * @var \Drupal\commerce_konnect\Service\KonnectApiClient
   */
  protected $apiClient;

  /**
   * The security validator service.
   *
   * @var \Drupal\commerce_konnect\Service\SecurityValidator
   */
  protected $securityValidator;

  /**
   * Records a verified payment once (per-order lock).
   *
   * @var \Drupal\commerce_konnect\Service\PaymentRecorder
   */
  protected $paymentRecorder;

  /**
   * Request time source.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * Flood control, for the per-IP webhook rate limit.
   *
   * @var \Drupal\Core\Flood\FloodInterface
   */
  protected $flood;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    $instance = new static();
    $instance->apiClient = TypedService::get($container, 'commerce_konnect.api_client', KonnectApiClient::class);
    $instance->securityValidator = TypedService::get($container, 'commerce_konnect.security_validator', SecurityValidator::class);
    $instance->paymentRecorder = TypedService::get($container, 'commerce_konnect.payment_recorder', PaymentRecorder::class);
    $instance->time = TypedService::get($container, 'datetime.time', TimeInterface::class);
    $instance->flood = TypedService::get($container, 'flood', FloodInterface::class);
    return $instance;
  }

  /**
   * Handle webhook notification from Konnect.
   *
   * SECURITY CRITICAL FLOW:
   * 1. Rate limit check
   * 2. Signature verification (REQUIRED)
   * 3. Basic data validation
   * 4. Re-query API to verify (NEVER trust webhook)
   * 5. Idempotency check
   * 6. Process payment
   * 7. Log everything.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The HTTP request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   *
   * @see https://docs.konnect.network/webhooks
   */
  public function handle(Request $request): Response {
    $request_id = uniqid('webhook_', TRUE);

    // SECURITY 1: Rate limit check (basic implementation).
    if (!$this->checkRateLimit($request)) {
      $this->logSecurityEvent('Webhook rate limit exceeded', [
        'request_id' => $request_id,
        'ip' => $request->getClientIp(),
      ], 'critical');

      return new Response('Rate limit exceeded', 429);
    }

    // SECURITY 2: Signature verification (MANDATORY).
    $signature = $request->headers->get('X-Konnect-Signature');
    if (!$signature) {
      $this->logSecurityEvent('Webhook rejected: Missing signature', [
        'request_id' => $request_id,
        'ip' => $request->getClientIp(),
      ], 'warning');

      return new Response('Missing signature', 403);
    }

    $content = $request->getContent();

    if (!$this->securityValidator->verifyWebhookSignature($content, $signature)) {
      $this->logSecurityEvent('Webhook rejected: Invalid signature', [
        'request_id' => $request_id,
        'ip' => $request->getClientIp(),
      ], 'critical');

      return new Response('Invalid signature', 403);
    }

    // Parse webhook data after signature verification.
    $webhook_data = Narrow::map(json_decode($content, TRUE));

    // SECURITY 3: Basic data validation.
    if (!$this->validateWebhookData($webhook_data)) {
      $this->logSecurityEvent('Webhook rejected: Invalid data format', [
        'request_id' => $request_id,
      ], 'warning');

      return new Response('Invalid webhook data', 400);
    }

    // SECURITY 3.5: Timestamp validation (replay attack protection).
    if (!$this->securityValidator->validateWebhookTimestamp($webhook_data)) {
      $this->logSecurityEvent('Webhook rejected: Stale or invalid timestamp (replay attack?)', [
        'request_id' => $request_id,
        'timestamp' => $webhook_data['timestamp'] ?? 'missing',
      ], 'critical');

      return new Response('Webhook expired or invalid timestamp', 403);
    }

    $payment_ref = Narrow::str($webhook_data['paymentRef']);
    $order_id = Narrow::str($webhook_data['orderId']);

    // SECURITY 4: Re-query API to verify payment (CRITICAL).
    // NEVER trust webhook data - always verify with API.
    try {
      $payment_details = $this->apiClient->getPaymentDetails($payment_ref);
    }
    catch (\Exception $e) {
      $this->logSecurityEvent('API verification failed in webhook', [
        'request_id' => $request_id,
        'payment_ref' => $payment_ref,
        'error' => $e->getMessage(),
      ], 'error');

      // K2 (2026-12-14): 503, so that Konnect retries. A 200 here dropped a
      // real payment for good whenever the customer never came back to the
      // return URL.
      return new Response('API verification failed', 503);
    }

    // SECURITY 5: Verify webhook data matches API response.
    if (!$this->verifyWebhookMatchesApi($webhook_data, $payment_details)) {
      $this->logSecurityEvent('Webhook data mismatch with API', [
        'request_id' => $request_id,
        'payment_ref' => $payment_ref,
        'webhook_status' => $webhook_data['status'] ?? 'unknown',
        'api_status' => $payment_details['status'] ?? 'unknown',
      ], 'critical');

      return new Response('Data mismatch', 400);
    }

    // Load order.
    $order_storage = $this->entityTypeManager()->getStorage('commerce_order');
    $order = $order_storage->load($order_id);

    if (!$order instanceof OrderInterface) {
      $this->logSecurityEvent('Order not found in webhook', [
        'request_id' => $request_id,
        'order_id' => $order_id,
        'payment_ref' => $payment_ref,
      ], 'warning');

      return new Response('Order not found', 404);
    }

    // SECURITY 6: the payment the API reports is bound to this order — order
    // number, amount in millimes, currency and our receiving wallet. The order
    // was loaded from the webhook's own orderId: without this check, a genuine
    // payment for another order would settle this one.
    if (!$this->securityValidator->verifyPaymentMatchesOrder($payment_details, $order)) {
      $this->logSecurityEvent('Payment does not match order in webhook', [
        'request_id' => $request_id,
        'order_id' => $order_id,
        'payment_ref' => $payment_ref,
      ], 'critical');

      return new Response('Payment mismatch', 400);
    }

    // SECURITY 7: Idempotency check.
    $payment_storage = $this->entityTypeManager()->getStorage('commerce_payment');
    $existing_payments = $payment_storage->loadByProperties([
      'order_id' => $order->id(),
      'remote_id' => $payment_ref,
    ]);

    if (!empty($existing_payments)) {
      // Payment already processed - idempotent response.
      $this->logSecurityEvent('Duplicate webhook processed (idempotent)', [
        'request_id' => $request_id,
        'payment_ref' => $payment_ref,
        'order_id' => $order_id,
      ], 'info');

      return new Response('OK (already processed)', 200);
    }

    // Process payment if completed.
    if ($payment_details['status'] === 'completed') {
      try {
        $this->processWebhookPayment($order, $payment_ref, $payment_details);

        $this->logSecurityEvent('Webhook payment processed successfully', [
          'request_id' => $request_id,
          'payment_ref' => $payment_ref,
          'order_id' => $order_id,
          'amount' => $payment_details['amount'],
        ], 'info');

        return new Response('OK', 200);
      }
      catch (\Exception $e) {
        $this->logSecurityEvent('Webhook processing error', [
          'request_id' => $request_id,
          'payment_ref' => $payment_ref,
          'error' => $e->getMessage(),
        ], 'error');

        // Return 500 to trigger retry.
        return new Response('Processing error', 500);
      }
    }

    // Payment not completed yet.
    $this->logSecurityEvent('Webhook received for non-completed payment', [
      'request_id' => $request_id,
      'payment_ref' => $payment_ref,
      'status' => $payment_details['status'],
    ], 'info');

    return new Response('OK', 200);
  }

  /**
   * Check rate limit for webhooks.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return bool
   *   TRUE if allowed.
   */
  protected function checkRateLimit(Request $request): bool {
    // Allow 100 requests per hour per IP, through Drupal's flood control
    // (a sliding window kept in the database, shared by every web server).
    $ip = (string) $request->getClientIp();
    if (!$this->flood->isAllowed(self::FLOOD_EVENT, self::FLOOD_LIMIT, self::FLOOD_WINDOW, $ip)) {
      return FALSE;
    }
    $this->flood->register(self::FLOOD_EVENT, self::FLOOD_WINDOW, $ip);
    return TRUE;
  }

  /**
   * Validate webhook data structure.
   *
   * @param array<string, mixed> $data
   *   Webhook data ([] when the body is not a JSON object).
   *
   * @return bool
   *   TRUE if valid.
   */
  protected function validateWebhookData(array $data): bool {
    if ($data === []) {
      return FALSE;
    }

    // Required fields.
    $required_fields = ['paymentRef', 'orderId', 'status'];
    foreach ($required_fields as $field) {
      if (!isset($data[$field]) || $data[$field] === '') {
        return FALSE;
      }
    }

    // Validate paymentRef format.
    // A list or an object where a string is expected is refused here, before
    // it reaches preg_match() or the order storage.
    if (!preg_match('/^[A-Za-z0-9\-]{10,100}$/', Narrow::str($data['paymentRef']))) {
      return FALSE;
    }

    // Validate orderId is a positive integer.
    if (!preg_match('/^[1-9][0-9]{0,18}$/', Narrow::str($data['orderId']))) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Verify webhook data matches API response.
   *
   * @param array<string, mixed> $webhook_data
   *   Webhook data.
   * @param array<string, mixed> $api_data
   *   API response data.
   *
   * @return bool
   *   TRUE if match.
   */
  protected function verifyWebhookMatchesApi(array $webhook_data, array $api_data): bool {
    // Status must match.
    if ($webhook_data['status'] !== $api_data['status']) {
      return FALSE;
    }

    // Payment ref must match.
    if ($webhook_data['paymentRef'] !== $api_data['paymentRef']) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Process webhook payment.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param string $payment_ref
   *   Payment reference.
   * @param array<string, mixed> $payment_details
   *   Payment details.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  protected function processWebhookPayment($order, string $payment_ref, array $payment_details): void {
    // K1 (2026-12-14): the same locked step as the return route.
    $this->paymentRecorder->recordCompleted(
      $order,
      $payment_ref,
      $order->get('payment_gateway')->getString(),
      $this->time->getRequestTime()
    );
  }

  /**
   * Log security event.
   *
   * @param string $message
   *   Message.
   * @param array<string, mixed> $context
   *   Context.
   * @param string $level
   *   Log level (info, warning, error, critical), PSR-3.
   */
  protected function logSecurityEvent(string $message, array $context = [], string $level = 'info'): void {
    $logger = $this->getLogger('commerce_konnect_security');

    switch ($level) {
      case 'critical':
        $logger->critical($message, $context);
        break;

      case 'error':
        $logger->error($message, $context);
        break;

      case 'warning':
        $logger->warning($message, $context);
        break;

      default:
        $logger->info($message, $context);
        break;
    }
  }

}
