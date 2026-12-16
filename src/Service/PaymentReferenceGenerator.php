<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\commerce_order\Entity\OrderInterface;

/**
 * Payment reference generator service.
 */
class PaymentReferenceGenerator {

  /**
   * Generate payment reference.
   */
  public function generate(OrderInterface $order, string $konnect_ref): string {
    $order_number = $order->getOrderNumber();
    return "GTH-KONNECT-{$order_number}-{$konnect_ref}";
  }

  /**
   * Parse payment reference to extract components.
   *
   * @param string $payment_ref
   *   A reference built by generate().
   *
   * @return array{order_number: string, konnect_ref: string}|array{}
   *   Its parts, or [] when it is not one of ours.
   */
  public function parse(string $payment_ref): array {
    if (!str_starts_with($payment_ref, 'GTH-KONNECT-')) {
      return [];
    }

    $remainder = substr($payment_ref, 12);
    $parts = explode('-', $remainder);

    if (count($parts) < 2) {
      return [];
    }

    $konnect_ref = array_pop($parts);
    $order_number = implode('-', $parts);

    return [
      'order_number' => $order_number,
      'konnect_ref' => $konnect_ref,
    ];
  }

}
