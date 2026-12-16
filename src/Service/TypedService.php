<?php

namespace Drupal\commerce_konnect\Service;

use Psr\Container\ContainerInterface;

/**
 * Fetches a service from the container and checks its type.
 *
 * A service replaced by another of the wrong kind (a decorator, an override in
 * services.yml) fails here, at construction, instead of at the first payment.
 */
final class TypedService {

  /**
   * Returns the service, or throws when it does not implement the type.
   *
   * @param \Psr\Container\ContainerInterface $container
   *   The service container.
   * @param string $id
   *   The service id.
   * @param class-string<T> $type
   *   The interface the service must implement.
   *
   * @return T
   *   The service.
   *
   * @throws \LogicException
   *   When the service is not of the expected type.
   *
   * @template T of object
   */
  public static function get(ContainerInterface $container, string $id, string $type): object {
    $service = $container->get($id);
    if (!$service instanceof $type) {
      throw new \LogicException(sprintf('Service %s does not implement %s.', $id, $type));
    }
    return $service;
  }

}
