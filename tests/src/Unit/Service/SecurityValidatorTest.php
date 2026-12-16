<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit\Service;

use Drupal\commerce_konnect\Service\SecurityValidator;
use Drupal\Tests\UnitTestCase;
use Drupal\key\Entity\Key;
use Drupal\key\KeyRepositoryInterface;

/**
 * Tests for SecurityValidator service (v3.0.1).
 *
 * New tests:
 * - testVerifyWebhookSignatureValid
 * - testVerifyWebhookSignatureInvalid
 * - testValidateWebhookTimestampFresh
 * - testValidateWebhookTimestampStale
 *
 * @group commerce_konnect
 * @coversDefaultClass \Drupal\commerce_konnect\Service\SecurityValidator
 */
class SecurityValidatorTest extends UnitTestCase {

  /**
   * Security validator service.
   */
  protected SecurityValidator $securityValidator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Mock dependencies will be injected per test.
  }

  /**
   * Test HMAC signature validation with valid signature.
   *
   * @covers ::verifyWebhookSignature
   */
  public function testVerifyWebhookSignatureValid(): void {
    // Arrange.
    $webhook_content = '{"paymentRef":"ABC123","orderId":"12345","amount":50000}';
    $webhook_secret = 'test_webhook_secret_64_characters_long_example_key_for_testing';

    // Calculate expected HMAC-SHA256 signature.
    $valid_signature = hash_hmac('sha256', $webhook_content, $webhook_secret);

    // Mock Key entity.
    $key = $this->createMock(Key::class);
    $key->method('getKeyValue')->willReturn($webhook_secret);

    // Mock Key repository.
    $key_repository = $this->createMock(KeyRepositoryInterface::class);
    $key_repository->method('getKey')
      ->with('konnect_webhook_secret')
      ->willReturn($key);

    // Mock service container.
    $container = $this->createMock('Symfony\Component\DependencyInjection\ContainerInterface');
    $container->method('get')
      ->with('key.repository')
      ->willReturn($key_repository);

    \Drupal::setContainer($container);

    // Mock other dependencies.
    $api_client = $this->createMock('Drupal\commerce_konnect\Service\KonnectApiClient');
    $entity_type_manager = $this->createMock('Drupal\Core\Entity\EntityTypeManagerInterface');
    $logger_factory = $this->createMock('Drupal\Core\Logger\LoggerChannelFactoryInterface');
    $logger = $this->createMock('Psr\Log\LoggerInterface');
    $logger_factory->method('get')->willReturn($logger);

    // Create SecurityValidator instance.
    $this->securityValidator = new SecurityValidator(
      $api_client,
      $entity_type_manager,
      $logger_factory,
      $key_repository ?? $this->createMock(KeyRepositoryInterface::class)
    );

    // Act.
    $result = $this->securityValidator->verifyWebhookSignature(
      $webhook_content,
      $valid_signature
    );

    // Assert.
    $this->assertTrue($result, 'Valid HMAC signature should be accepted');
  }

  /**
   * Test HMAC signature validation with invalid signature.
   *
   * @covers ::verifyWebhookSignature
   */
  public function testVerifyWebhookSignatureInvalid(): void {
    // Arrange.
    $webhook_content = '{"paymentRef":"ABC123"}';
    $webhook_secret = 'test_secret';
    $invalid_signature = 'wrong_signature_12345';

    // Mock Key entity.
    $key = $this->createMock(Key::class);
    $key->method('getKeyValue')->willReturn($webhook_secret);

    // Mock Key repository.
    $key_repository = $this->createMock(KeyRepositoryInterface::class);
    $key_repository->method('getKey')
      ->with('konnect_webhook_secret')
      ->willReturn($key);

    // Mock service container.
    $container = $this->createMock('Symfony\Component\DependencyInjection\ContainerInterface');
    $container->method('get')
      ->with('key.repository')
      ->willReturn($key_repository);

    \Drupal::setContainer($container);

    // Mock other dependencies.
    $api_client = $this->createMock('Drupal\commerce_konnect\Service\KonnectApiClient');
    $entity_type_manager = $this->createMock('Drupal\Core\Entity\EntityTypeManagerInterface');
    $logger_factory = $this->createMock('Drupal\Core\Logger\LoggerChannelFactoryInterface');
    $logger = $this->createMock('Psr\Log\LoggerInterface');
    $logger_factory->method('get')->willReturn($logger);

    // Create SecurityValidator instance.
    $this->securityValidator = new SecurityValidator(
      $api_client,
      $entity_type_manager,
      $logger_factory,
      $key_repository ?? $this->createMock(KeyRepositoryInterface::class)
    );

    // Act.
    $result = $this->securityValidator->verifyWebhookSignature(
      $webhook_content,
      $invalid_signature
    );

    // Assert.
    $this->assertFalse($result, 'Invalid HMAC signature should be rejected');
  }

  /**
   * Test timestamp validation with fresh webhook (30 seconds old).
   *
   * @covers ::validateWebhookTimestamp
   */
  public function testValidateWebhookTimestampFresh(): void {
    // Arrange.
    $fresh_timestamp = time() - 30; // 30 seconds ago (fresh).
    $webhook_data = [
      'paymentRef' => 'ABC123',
      'timestamp' => $fresh_timestamp,
    ];

    // Mock dependencies (minimal for this test).
    $api_client = $this->createMock('Drupal\commerce_konnect\Service\KonnectApiClient');
    $entity_type_manager = $this->createMock('Drupal\Core\Entity\EntityTypeManagerInterface');
    $logger_factory = $this->createMock('Drupal\Core\Logger\LoggerChannelFactoryInterface');
    $logger = $this->createMock('Psr\Log\LoggerInterface');
    $logger_factory->method('get')->willReturn($logger);

    // Create SecurityValidator instance.
    $this->securityValidator = new SecurityValidator(
      $api_client,
      $entity_type_manager,
      $logger_factory,
      $key_repository ?? $this->createMock(KeyRepositoryInterface::class)
    );

    // Act.
    $result = $this->securityValidator->validateWebhookTimestamp($webhook_data);

    // Assert.
    $this->assertTrue($result, 'Fresh webhook (30s old) should be accepted');
  }

  /**
   * Test timestamp validation with stale webhook (6 minutes old).
   *
   * @covers ::validateWebhookTimestamp
   */
  public function testValidateWebhookTimestampStale(): void {
    // Arrange.
    $stale_timestamp = time() - 360; // 6 minutes ago (stale, max 5 min).
    $webhook_data = [
      'paymentRef' => 'ABC123',
      'timestamp' => $stale_timestamp,
    ];

    // Mock dependencies.
    $api_client = $this->createMock('Drupal\commerce_konnect\Service\KonnectApiClient');
    $entity_type_manager = $this->createMock('Drupal\Core\Entity\EntityTypeManagerInterface');
    $logger_factory = $this->createMock('Drupal\Core\Logger\LoggerChannelFactoryInterface');
    $logger = $this->createMock('Psr\Log\LoggerInterface');

    // Expect warning log (replay attack detected).
    $logger->expects($this->once())
      ->method('warning')
      ->with(
        $this->stringContains('too old'),
        $this->anything()
      );

    $logger_factory->method('get')->willReturn($logger);

    // Create SecurityValidator instance.
    $this->securityValidator = new SecurityValidator(
      $api_client,
      $entity_type_manager,
      $logger_factory,
      $key_repository ?? $this->createMock(KeyRepositoryInterface::class)
    );

    // Act.
    $result = $this->securityValidator->validateWebhookTimestamp($webhook_data);

    // Assert.
    $this->assertFalse($result, 'Stale webhook (6 min old) should be rejected (replay attack)');
  }

  /**
   * Test timestamp validation with missing timestamp field.
   *
   * @covers ::validateWebhookTimestamp
   */
  public function testValidateWebhookTimestampMissing(): void {
    // Arrange.
    $webhook_data = [
      'paymentRef' => 'ABC123',
      // No 'timestamp' field.
    ];

    // Mock dependencies.
    $api_client = $this->createMock('Drupal\commerce_konnect\Service\KonnectApiClient');
    $entity_type_manager = $this->createMock('Drupal\Core\Entity\EntityTypeManagerInterface');
    $logger_factory = $this->createMock('Drupal\Core\Logger\LoggerChannelFactoryInterface');
    $logger = $this->createMock('Psr\Log\LoggerInterface');
    $logger_factory->method('get')->willReturn($logger);

    // Create SecurityValidator instance.
    $this->securityValidator = new SecurityValidator(
      $api_client,
      $entity_type_manager,
      $logger_factory,
      $key_repository ?? $this->createMock(KeyRepositoryInterface::class)
    );

    // Act.
    $result = $this->securityValidator->validateWebhookTimestamp($webhook_data);

    // Assert.
    $this->assertFalse($result, 'Webhook without timestamp should be rejected');
  }

  /**
   * Test timestamp validation with future timestamp (clock skew).
   *
   * @covers ::validateWebhookTimestamp
   */
  public function testValidateWebhookTimestampFuture(): void {
    // Arrange.
    $future_timestamp = time() + 120; // 2 minutes in future (exceeds 60s skew).
    $webhook_data = [
      'paymentRef' => 'ABC123',
      'timestamp' => $future_timestamp,
    ];

    // Mock dependencies.
    $api_client = $this->createMock('Drupal\commerce_konnect\Service\KonnectApiClient');
    $entity_type_manager = $this->createMock('Drupal\Core\Entity\EntityTypeManagerInterface');
    $logger_factory = $this->createMock('Drupal\Core\Logger\LoggerChannelFactoryInterface');
    $logger = $this->createMock('Psr\Log\LoggerInterface');
    $logger_factory->method('get')->willReturn($logger);

    // Create SecurityValidator instance.
    $this->securityValidator = new SecurityValidator(
      $api_client,
      $entity_type_manager,
      $logger_factory,
      $key_repository ?? $this->createMock(KeyRepositoryInterface::class)
    );

    // Act.
    $result = $this->securityValidator->validateWebhookTimestamp($webhook_data);

    // Assert.
    $this->assertFalse($result, 'Future timestamp (>60s skew) should be rejected');
  }

}
