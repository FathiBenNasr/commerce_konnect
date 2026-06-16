<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit\Service;

use Drupal\commerce_konnect\Service\PaymentReferenceGenerator;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Tests\UnitTestCase;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests for PaymentReferenceGenerator service.
 *
 * @coversDefaultClass \Drupal\commerce_konnect\Service\PaymentReferenceGenerator
 * @group commerce_konnect
 */
class PaymentReferenceGeneratorTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The payment reference generator.
   */
  protected PaymentReferenceGenerator $generator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->generator = new PaymentReferenceGenerator();
  }

  /**
   * Test generate payment reference.
   *
   * @covers ::generate
   */
  public function testGenerate(): void {
    $order = $this->prophesize(OrderInterface::class);
    $order->getOrderNumber()->willReturn('2026-001');

    $result = $this->generator->generate(
      $order->reveal(),
      'abc123def456ghi789jkl012'
    );

    $this->assertEquals('GTH-KONNECT-2026-001-abc123def456ghi789jkl012', $result);
  }

  /**
   * Test generate with order number containing dashes.
   *
   * @covers ::generate
   */
  public function testGenerateWithDashesInOrderNumber(): void {
    $order = $this->prophesize(OrderInterface::class);
    $order->getOrderNumber()->willReturn('2026-01-15-ABC');

    $result = $this->generator->generate(
      $order->reveal(),
      'xyz789'
    );

    $this->assertEquals('GTH-KONNECT-2026-01-15-ABC-xyz789', $result);
  }

  /**
   * Test parse payment reference.
   *
   * @covers ::parse
   */
  public function testParse(): void {
    $result = $this->generator->parse('GTH-KONNECT-2026-001-abc123def456ghi789jkl012');

    $this->assertIsArray($result);
    $this->assertEquals('2026-001', $result['order_number']);
    $this->assertEquals('abc123def456ghi789jkl012', $result['konnect_ref']);
  }

  /**
   * Test parse with order number containing dashes.
   *
   * @covers ::parse
   */
  public function testParseWithDashes(): void {
    $result = $this->generator->parse('GTH-KONNECT-2026-01-15-ABC-xyz789');

    $this->assertEquals('2026-01-15-ABC', $result['order_number']);
    $this->assertEquals('xyz789', $result['konnect_ref']);
  }

  /**
   * Test parse with invalid format.
   *
   * @covers ::parse
   */
  public function testParseInvalidFormat(): void {
    $result = $this->generator->parse('INVALID-FORMAT-123');

    $this->assertEmpty($result);
  }

  /**
   * Test parse with no konnect ref.
   *
   * @covers ::parse
   */
  public function testParseNoKonnectRef(): void {
    $result = $this->generator->parse('GTH-KONNECT-2026-001');

    $this->assertEmpty($result);
  }

}
