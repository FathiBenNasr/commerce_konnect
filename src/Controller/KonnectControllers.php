<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Webhook controller for Konnect notifications.
 */
class KonnectWebhookController extends ControllerBase {

  /**
   * Handle webhook from Konnect.
   */
  public function handle(Request $request): Response {
    $content = $request->getContent();
    $webhook_data = json_decode($content, TRUE);

    if (!$webhook_data || !isset($webhook_data['paymentRef'], $webhook_data['orderId'])) {
      return new Response('Invalid webhook data', 400);
    }

    $order_storage = $this->entityTypeManager()->getStorage('commerce_order');
    $orders = $order_storage->loadByProperties(['order_number' => $webhook_data['orderId']]);

    if (empty($orders)) {
      return new Response('Order not found', 400);
    }

    $order = reset($orders);

    /** @var \Drupal\commerce_konnect\Service\SecurityValidator $validator */
    $validator = \Drupal::service('commerce_konnect.security_validator');

    if (!$validator->validateWebhook($webhook_data, $order)) {
      return new Response('Webhook validation failed', 400);
    }

    /** @var \Drupal\commerce_konnect\Service\KonnectApiClient $api_client */
    $api_client = \Drupal::service('commerce_konnect.api_client');
    $payment_details = $api_client->getPaymentDetails($webhook_data['paymentRef']);

    $payment_storage = $this->entityTypeManager()->getStorage('commerce_payment');

    if ($payment_details['status'] === 'completed') {
      $payments = $payment_storage->loadByProperties([
        'order_id' => $order->id(),
        'remote_id' => $webhook_data['paymentRef'],
      ]);

      if (empty($payments)) {
        $payment = $payment_storage->create([
          'state' => 'completed',
          'amount' => $order->getTotalPrice(),
          'payment_gateway' => 'konnect',
          'order_id' => $order->id(),
          'remote_id' => $webhook_data['paymentRef'],
          'remote_state' => 'completed',
        ]);
        $payment->save();
      }
    }

    return new Response('OK', 200);
  }

}

/**
 * Return controller for Konnect redirections.
 */
class KonnectReturnController extends ControllerBase {

  /**
   * Handle return from Konnect gateway.
   */
  public function handle(Request $request): Response {
    $payment_ref = $request->query->get('payment_ref');

    if (!$payment_ref) {
      $this->messenger()->addError($this->t('Payment reference missing'));
      return $this->redirect('commerce_checkout.form', [
        'commerce_order' => $request->query->get('order_id', 0),
        'step' => 'payment',
      ]);
    }

    /** @var \Drupal\commerce_konnect\Service\KonnectApiClient $api_client */
    $api_client = \Drupal::service('commerce_konnect.api_client');

    try {
      $payment_details = $api_client->getPaymentDetails($payment_ref);

      if ($payment_details['status'] === 'completed') {
        $this->messenger()->addStatus($this->t('Payment successful'));
      }
      else {
        $this->messenger()->addWarning($this->t('Payment status: @status', [
          '@status' => $payment_details['status'],
        ]));
      }
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Payment verification failed'));
    }

    return $this->redirect('<front>');
  }

}

/**
 * REST API controller for mobile apps.
 */
class KonnectApiController extends ControllerBase {

  /**
   * Initialize payment (POST /api/v1/commerce/payment/init).
   */
  public function initPayment(Request $request): JsonResponse {
    $data = json_decode($request->getContent(), TRUE);

    if (!isset($data['order_id'])) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'order_id required'],
        'timestamp' => date('c'),
      ], 422);
    }

    $order_storage = $this->entityTypeManager()->getStorage('commerce_order');
    $order = $order_storage->load($data['order_id']);

    if (!$order) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => ['code' => 'NOT_FOUND', 'message' => 'Order not found'],
        'timestamp' => date('c'),
      ], 404);
    }

    /** @var \Drupal\commerce_konnect\Service\KonnectApiClient $api_client */
    $api_client = \Drupal::service('commerce_konnect.api_client');

    try {
      $options = [];
      if (isset($data['return_url'])) {
        $options['return_url'] = $data['return_url'];
      }
      if (isset($data['cancel_url'])) {
        $options['cancel_url'] = $data['cancel_url'];
      }

      $result = $api_client->initPayment($order, $options);

      return new JsonResponse([
        'success' => TRUE,
        'data' => [
          'payment_url' => $result['payUrl'],
          'payment_ref' => $result['paymentRef'],
          'expires_at' => date('c', strtotime('+60 minutes')),
        ],
        'timestamp' => date('c'),
      ]);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => ['code' => 'INTERNAL_ERROR', 'message' => $e->getMessage()],
        'timestamp' => date('c'),
      ], 500);
    }
  }

  /**
   * Get payment status (GET /api/v1/commerce/payment/status/{payment_ref}).
   */
  public function getPaymentStatus(string $payment_ref): JsonResponse {
    /** @var \Drupal\commerce_konnect\Service\KonnectApiClient $api_client */
    $api_client = \Drupal::service('commerce_konnect.api_client');

    try {
      $payment_details = $api_client->getPaymentDetails($payment_ref);

      return new JsonResponse([
        'success' => TRUE,
        'data' => [
          'status' => $payment_details['status'],
          'order_id' => $payment_details['orderId'],
          'amount' => number_format($payment_details['amount'] / 1000, 3, '.', ''),
          'currency' => $payment_details['token'],
          'paid_at' => $payment_details['paidAt'] ?? NULL,
        ],
        'timestamp' => date('c'),
      ]);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => ['code' => 'NOT_FOUND', 'message' => 'Payment not found'],
        'timestamp' => date('c'),
      ], 404);
    }
  }

  /**
   * Get payment methods (GET /api/v1/commerce/payment/methods).
   */
  public function getPaymentMethods(): JsonResponse {
    $config = \Drupal::config('commerce_payment.commerce_payment_gateway.konnect');
    $methods = $config->get('configuration.accepted_methods') ?? ['wallet', 'bank_card', 'e-DINAR'];

    $labels = [
      'wallet' => 'Konnect Wallet',
      'bank_card' => 'Credit/Debit Card',
      'e-DINAR' => 'e-DINAR Card',
    ];

    $result = [];
    foreach ($methods as $method) {
      $result[] = [
        'id' => $method,
        'label' => $labels[$method] ?? $method,
        'enabled' => TRUE,
      ];
    }

    return new JsonResponse([
      'success' => TRUE,
      'data' => ['methods' => $result],
    ]);
  }

}
