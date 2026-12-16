<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Exception;

/**
 * Exception thrown when Konnect API calls fail.
 *
 * Used for:
 * - Network timeouts
 * - HTTP errors (400, 500, etc.)
 * - Invalid API responses
 * - Authentication failures.
 *
 * SPEC: Phase 0 § Architecture
 */
class KonnectApiException extends \Exception {

  /**
   * HTTP status code (if applicable).
   *
   * @var int|null
   */
  protected ?int $statusCode = NULL;

  /**
   * Konnect API error details (if available).
   *
   * @var array
   */
  protected array $errorDetails = [];

  /**
   * Set HTTP status code.
   *
   * @param int $code
   *   HTTP status code.
   *
   * @return $this
   */
  public function setStatusCode(int $code): self {
    $this->statusCode = $code;
    return $this;
  }

  /**
   * Get HTTP status code.
   *
   * @return int|null
   *   Status code or NULL if not HTTP error.
   */
  public function getStatusCode(): ?int {
    return $this->statusCode;
  }

  /**
   * Set error details from API response.
   *
   * @param array $details
   *   Error details from Konnect API.
   *
   * @return $this
   */
  public function setErrorDetails(array $details): self {
    $this->errorDetails = $details;
    return $this;
  }

  /**
   * Get error details.
   *
   * @return array
   *   Error details.
   */
  public function getErrorDetails(): array {
    return $this->errorDetails;
  }

}
