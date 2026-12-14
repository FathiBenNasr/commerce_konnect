<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;

/**
 * Records a verified, completed Konnect payment — once.
 *
 * The customer's return, the Konnect webhook and the gateway plugin's onReturn
 * all settle an order. Each used to "check whether a payment exists, then
 * create one" on its own: when the return and the webhook arrive together —
 * the normal case — both could see nothing and both create a completed
 * payment for the full total (CWE-367, review of 2026-12-14, finding K1).
 *
 * WHY a per-order lock and not only the (order, remote_id) check: the check
 * and the save are two statements; only a lock held across both makes them
 * one step. The lock is per order so that two different Konnect sessions for
 * the same order cannot both complete it either.
 *
 * The caller has already verified the payment against Konnect's API and the
 * order (SecurityValidator::verifyPaymentMatchesOrder).
 */
final class PaymentRecorder {

  /**
   * Seconds the lock is held at most (a save takes milliseconds).
   */
  public const LOCK_TIMEOUT = 30.0;

  /**
   * Seconds to wait for a concurrent request holding the lock.
   */
  public const LOCK_WAIT = 10;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Name of the lock guarding one order's settlement.
   */
  public static function lockName(OrderInterface $order): string {
    return 'commerce_konnect:order:' . (string) $order->id();
  }

  /**
   * Creates the completed payment unless this order already has it.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order, already bound to the payment by the caller.
   * @param string $payment_ref
   *   Konnect's payment reference (remote id).
   * @param string $gateway_id
   *   The payment gateway entity id.
   * @param int $time
   *   Request time, for the authorized/completed timestamps.
   *
   * @return object|null
   *   The new payment entity, or NULL when it had already been recorded.
   *
   * @throws \RuntimeException
   *   When another request keeps the lock: the caller answers with an error
   *   so that Konnect (webhook) or the customer (return) retries.
   */
  public function recordCompleted(OrderInterface $order, string $payment_ref, string $gateway_id, int $time): ?object {
    $name = self::lockName($order);
    if (!$this->lock->acquire($name, self::LOCK_TIMEOUT)) {
      $this->lock->wait($name, self::LOCK_WAIT);
      if (!$this->lock->acquire($name, self::LOCK_TIMEOUT)) {
        throw new \RuntimeException('Konnect: payment of order ' . (string) $order->id() . ' is being recorded by another request');
      }
    }
    try {
      $storage = $this->entityTypeManager->getStorage('commerce_payment');
      // Re-checked UNDER the lock: this is the check that counts.
      $existing = $storage->loadByProperties([
        'order_id' => $order->id(),
        'remote_id' => $payment_ref,
      ]);
      if (!empty($existing)) {
        return NULL;
      }
      $payment = $storage->create([
        'state' => 'completed',
        'amount' => $order->getTotalPrice(),
        'payment_gateway' => $gateway_id,
        'order_id' => $order->id(),
        'remote_id' => $payment_ref,
        'remote_state' => 'completed',
        'authorized' => $time,
        'completed' => $time,
      ]);
      $payment->save();
      return $payment;
    }
    finally {
      $this->lock->release($name);
    }
  }

}
