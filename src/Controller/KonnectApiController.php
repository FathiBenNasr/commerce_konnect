<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Controller;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\commerce_konnect\Service\KonnectApiClient;
use Drupal\commerce_konnect\Service\Narrow;
use Drupal\commerce_konnect\Service\TypedService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * REST API controller for mobile app integration.
 */
final class KonnectApiController extends ControllerBase {

  /**
   * Konnect API client.
   */
  protected KonnectApiClient $apiClient;

  /**
   * Constructs the controller.
   */
  public function __construct(KonnectApiClient $api_client) {
    $this->apiClient = $api_client;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(TypedService::get($container, 'commerce_konnect.api_client', KonnectApiClient::class));
  }

  /**
   * Initializes a Konnect payment (POST /api/v1/commerce/payment/init).
   *
   * Only for the customer who owns the order. The return and cancel URLs are
   * computed by KonnectApiClient: any URL in the request body is ignored.
   */
  public function initPayment(Request $request): JsonResponse {
    $data = json_decode($request->getContent(), TRUE);
    $order_id = is_array($data)
      ? filter_var($data['order_id'] ?? NULL, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
      : FALSE;

    if ($order_id === FALSE) {
      return $this->error('VALIDATION_ERROR', 'order_id required', 422);
    }

    $order = $this->loadOwnedOrder(['order_id' => $order_id]);
    if ($order === NULL) {
      return $this->error('NOT_FOUND', 'Order not found', 404);
    }

    // K3 (2026-12-14): only an order still in checkout and not yet paid opens
    // a Konnect session — no second payment of a paid order, none for a
    // cancelled one.
    if ($order->getState()->getId() !== 'draft' || $order->isPaid()) {
      return $this->error('ORDER_NOT_PAYABLE', 'Order cannot be paid', 409);
    }

    $api_client = $this->apiClient;

    try {
      $result = $api_client->initPayment($order);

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
      // WHY: the exception text (Guzzle, configuration) stays in the log; the
      // client gets a generic message (CWE-209).
      $this->getLogger('commerce_konnect')->error('initPayment failed for order @order: @msg', [
        '@order' => $order->id(),
        '@msg' => $e->getMessage(),
      ]);
      return $this->error('INTERNAL_ERROR', 'Payment initialization failed', 500);
    }
  }

  /**
   * Returns payment status (GET /api/v1/commerce/payment/status/{payment_ref}).
   *
   * Only for the customer who owns the order the payment belongs to; any other
   * caller gets the same 404 as for an unknown reference.
   */
  public function getPaymentStatus(string $payment_ref): JsonResponse {
    $api_client = $this->apiClient;

    try {
      $payment_details = $api_client->getPaymentDetails($payment_ref);
    }
    catch (\Exception $e) {
      return $this->error('NOT_FOUND', 'Payment not found', 404);
    }

    if ($this->loadOwnedOrder(['order_number' => Narrow::str($payment_details['orderId'] ?? NULL)]) === NULL) {
      return $this->error('NOT_FOUND', 'Payment not found', 404);
    }

    return new JsonResponse([
      'success' => TRUE,
      'data' => [
        'status' => $payment_details['status'],
        'order_id' => $payment_details['orderId'],
        'amount' => number_format(Narrow::int($payment_details['amount'] ?? NULL) / 1000, 3, '.', ''),
        'currency' => $payment_details['token'],
        'paid_at' => $payment_details['paidAt'] ?? NULL,
      ],
      'timestamp' => date('c'),
    ]);
  }

  /**
   * The order matching $properties, if the current user owns it.
   *
   * WHY: one answer (NULL) for "does not exist" and "not yours", so the API is
   * no oracle for enumerating orders (IDOR, CWE-639). Anonymous users own
   * nothing here.
   *
   * @param array<string, int|string> $properties
   *   Order fields to match.
   *
   * @return \Drupal\commerce_order\Entity\OrderInterface|null
   *   The order, or NULL when it does not exist or is not the user's.
   */
  protected function loadOwnedOrder(array $properties): ?OrderInterface {
    $account = $this->currentUser();
    if ($account->isAnonymous()) {
      return NULL;
    }

    $orders = $this->entityTypeManager()->getStorage('commerce_order')->loadByProperties($properties);
    $order = reset($orders);
    if (!$order instanceof OrderInterface || (int) $order->getCustomerId() !== (int) $account->id()) {
      return NULL;
    }

    return $order;
  }

  /**
   * A JSON error response.
   */
  protected function error(string $code, string $message, int $status): JsonResponse {
    return new JsonResponse([
      'success' => FALSE,
      'error' => ['code' => $code, 'message' => $message],
      'timestamp' => date('c'),
    ], $status);
  }

  /**
   * Returns available payment methods (GET /api/v1/commerce/payment/methods).
   */
  public function getPaymentMethods(): JsonResponse {
    $config = $this->config('commerce_payment.commerce_payment_gateway.konnect');
    $methods = $config->get('configuration.accepted_methods');
    $methods = is_array($methods) ? array_filter($methods, 'is_string') : ['wallet', 'bank_card', 'e-DINAR'];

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
