<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * REST API controller for mobile app integration.
 */
class KonnectApiController extends ControllerBase {

  /**
   * Initializes a Konnect payment (POST /api/v1/commerce/payment/init).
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
   * Returns payment status (GET /api/v1/commerce/payment/status/{payment_ref}).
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
   * Returns available payment methods (GET /api/v1/commerce/payment/methods).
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
