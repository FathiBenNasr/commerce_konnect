<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Controller;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Return controller for Konnect redirections.
 *
 * SECURITY PRINCIPLE: NEVER TRUST CALLBACK DATA
 * Always re-query Konnect API to verify payment status.
 *
 * @package Drupal\commerce_konnect\Controller
 *
 * PSR-1: All files MUST use <?php tag
 * PSR-12: All files MUST use Unix LF line ending
 * PSR-4: Namespace matches directory structure
 */
final class KonnectReturnController extends ControllerBase {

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
   * {@inheritdoc}
   *
   * PSR-12: Method visibility MUST be declared
   */
  public static function create(ContainerInterface $container): self {
    $instance = new static();
    $instance->apiClient = $container->get('commerce_konnect.api_client');
    $instance->securityValidator = $container->get('commerce_konnect.security_validator');
    return $instance;
  }

  /**
   * Handle return from Konnect gateway.
   *
   * SECURITY CRITICAL:
   * 1. Validate ALL inputs
   * 2. Check user ownership
   * 3. NEVER trust callback parameters
   * 4. ALWAYS re-query API to verify payment
   * 5. Log all security events
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The commerce order (injected by routing with access check).
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The HTTP request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\BadRequestHttpException
   *   If request is invalid.
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   If access is denied.
   *
   * PSR-12: Opening braces MUST be on the same line for methods
   */
  public function handleReturn(OrderInterface $order, Request $request): Response {
    // SECURITY: Get payment reference from query (but DON'T TRUST IT).
    $payment_ref = $request->query->get('payment_ref');

    // SECURITY: Validate payment reference format.
    if (!$this->validatePaymentReference($payment_ref)) {
      $this->logSecurityEvent('Invalid payment reference format', [
        'payment_ref' => $payment_ref ?? 'null',
        'order_id' => $order->id(),
        'user_id' => $this->currentUser()->id(),
        'ip' => $request->getClientIp(),
      ]);

      $this->messenger()->addError(
        $this->t('Invalid payment reference. Please contact support.')
      );

      return $this->redirect('commerce_checkout.form', [
        'commerce_order' => $order->id(),
        'step' => 'payment',
      ]);
    }

    // SECURITY CRITICAL: Re-query Konnect API to verify payment status.
    // NEVER trust callback parameters - always verify with source.
    try {
      $payment_details = $this->apiClient->getPaymentDetails($payment_ref);
    }
    catch (\Exception $e) {
      $this->logSecurityEvent('API verification failed', [
        'payment_ref' => $payment_ref,
        'order_id' => $order->id(),
        'error' => $e->getMessage(),
      ]);

      $this->messenger()->addError(
        $this->t('Unable to verify payment. Please contact support.')
      );

      return $this->redirect('commerce_checkout.form', [
        'commerce_order' => $order->id(),
        'step' => 'payment',
      ]);
    }

    // SECURITY: Verify payment amount matches order total.
    if (!$this->verifyPaymentAmount($payment_details, $order)) {
      $this->logSecurityEvent('Payment amount mismatch', [
        'payment_ref' => $payment_ref,
        'order_id' => $order->id(),
        'expected' => $order->getTotalPrice()->getNumber(),
        'received' => $payment_details['amount'] ?? 'null',
      ]);

      $this->messenger()->addError(
        $this->t('Payment amount mismatch. Please contact support.')
      );

      return $this->redirect('commerce_checkout.form', [
        'commerce_order' => $order->id(),
        'step' => 'payment',
      ]);
    }

    // SECURITY: Verify order ID matches.
    if (!$this->verifyOrderId($payment_details, $order)) {
      $this->logSecurityEvent('Order ID mismatch', [
        'payment_ref' => $payment_ref,
        'order_id' => $order->id(),
        'payment_order_id' => $payment_details['orderId'] ?? 'null',
      ]);

      throw new AccessDeniedHttpException('Order ID mismatch');
    }

    // Process payment based on VERIFIED status from API.
    if ($payment_details['status'] === 'completed') {
      $this->processCompletedPayment($order, $payment_ref, $payment_details);

      $this->messenger()->addStatus(
        $this->t('Your payment has been successfully processed.')
      );

      return $this->redirect('commerce_checkout.form', [
        'commerce_order' => $order->id(),
        'step' => 'complete',
      ]);
    }
    elseif ($payment_details['status'] === 'pending') {
      $this->messenger()->addWarning(
        $this->t('Your payment is being processed. You will receive a confirmation email.')
      );

      return $this->redirect('commerce_order.details', [
        'commerce_order' => $order->id(),
      ]);
    }
    else {
      // Payment failed or cancelled.
      $this->logSecurityEvent('Payment not completed', [
        'payment_ref' => $payment_ref,
        'order_id' => $order->id(),
        'status' => $payment_details['status'],
      ]);

      $this->messenger()->addError(
        $this->t('Payment was not completed. Please try again.')
      );

      return $this->redirect('commerce_checkout.form', [
        'commerce_order' => $order->id(),
        'step' => 'payment',
      ]);
    }
  }

  /**
   * Handle cancellation from Konnect gateway.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The commerce order.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The HTTP request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   */
  public function handleCancel(OrderInterface $order, Request $request): Response {
    $this->logSecurityEvent('Payment cancelled by user', [
      'order_id' => $order->id(),
      'user_id' => $this->currentUser()->id(),
    ]);

    $this->messenger()->addWarning(
      $this->t('Payment was cancelled. You can try again.')
    );

    return $this->redirect('commerce_checkout.form', [
      'commerce_order' => $order->id(),
      'step' => 'payment',
    ]);
  }

  /**
   * Validate payment reference format.
   *
   * @param string|null $payment_ref
   *   The payment reference.
   *
   * @return bool
   *   TRUE if valid.
   *
   * PSR-1: Method names MUST be camelCase
   */
  protected function validatePaymentReference(?string $payment_ref): bool {
    if ($payment_ref === NULL || $payment_ref === '') {
      return FALSE;
    }

    // Konnect payment references: alphanumeric + dashes, 10-100 chars.
    return (bool) preg_match('/^[A-Za-z0-9\-]{10,100}$/', $payment_ref);
  }

  /**
   * Verify payment amount matches order total.
   *
   * @param array $payment_details
   *   Payment details from API.
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return bool
   *   TRUE if amounts match.
   */
  protected function verifyPaymentAmount(array $payment_details, OrderInterface $order): bool {
    if (!isset($payment_details['amount'])) {
      return FALSE;
    }

    $expected_amount = $order->getTotalPrice()->getNumber();
    $received_amount = (string) $payment_details['amount'];

    // Convert to float for comparison (handle minor rounding).
    $expected_float = (float) $expected_amount;
    $received_float = (float) $received_amount;

    // Allow 0.01 difference for rounding.
    return abs($expected_float - $received_float) < 0.01;
  }

  /**
   * Verify order ID matches.
   *
   * @param array $payment_details
   *   Payment details from API.
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return bool
   *   TRUE if order IDs match.
   */
  protected function verifyOrderId(array $payment_details, OrderInterface $order): bool {
    if (!isset($payment_details['orderId'])) {
      return FALSE;
    }

    return $payment_details['orderId'] === $order->id();
  }

  /**
   * Process completed payment.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param string $payment_ref
   *   Payment reference.
   * @param array $payment_details
   *   Payment details from API.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  protected function processCompletedPayment(
    OrderInterface $order,
    string $payment_ref,
    array $payment_details
  ): void {
    $payment_storage = $this->entityTypeManager()->getStorage('commerce_payment');

    // Check if payment already exists.
    $existing_payments = $payment_storage->loadByProperties([
      'order_id' => $order->id(),
      'remote_id' => $payment_ref,
    ]);

    if (!empty($existing_payments)) {
      // Payment already processed.
      $this->logSecurityEvent('Duplicate payment attempt', [
        'payment_ref' => $payment_ref,
        'order_id' => $order->id(),
      ]);
      return;
    }

    // Create payment entity.
    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = $payment_storage->create([
      'state' => 'completed',
      'amount' => $order->getTotalPrice(),
      'payment_gateway' => $order->get('payment_gateway')->target_id,
      'order_id' => $order->id(),
      'remote_id' => $payment_ref,
      'remote_state' => 'completed',
      'authorized' => $this->time()->getRequestTime(),
      'completed' => $this->time()->getRequestTime(),
    ]);

    $payment->save();

    // Log successful payment.
    $this->logSecurityEvent('Payment completed successfully', [
      'payment_ref' => $payment_ref,
      'order_id' => $order->id(),
      'amount' => $order->getTotalPrice()->getNumber(),
      'payment_id' => $payment->id(),
    ]);
  }

  /**
   * Log security event.
   *
   * @param string $message
   *   Log message.
   * @param array $context
   *   Context data.
   *
   * PSR-3: Logger interface compliant
   */
  protected function logSecurityEvent(string $message, array $context = []): void {
    $this->getLogger('commerce_konnect_security')->info($message, $context);
  }

  /**
   * Check access for return routes.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   *
   * Custom access check for extra security
   */
  public function checkAccess(OrderInterface $order, AccountInterface $account): AccessResultInterface {
    // User must own the order OR be an administrator.
    if ($order->getCustomerId() === (int) $account->id()) {
      return AccessResult::allowed()->cachePerUser()->addCacheableDependency($order);
    }

    if ($account->hasPermission('administer commerce_order')) {
      return AccessResult::allowed()->cachePerPermissions()->addCacheableDependency($order);
    }

    return AccessResult::forbidden('User does not own order')->cachePerUser();
  }

}
