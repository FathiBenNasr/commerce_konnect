<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Calls to methods that do not exist in the Drupal, Commerce, Address and
 * Guzzle versions of the shop (found by PHPStan, 16 December 2026).
 *
 * Each one was a fatal error on a payment path: the return and the webhook
 * crashed after a successful payment, the payment could not even start, and
 * an API error crashed instead of being reported. The controllers need a full
 * Drupal to run, so the shipped source is checked here; PHPStan in the quality
 * gate catches any new call of the same kind.
 *
 * @group commerce_konnect
 */
final class RuntimeApiTest extends TestCase
{
    private static function source(string $file): string
    {
        return (string) \file_get_contents(__DIR__ . '/../../../src/' . $file);
    }

    public function testControllersTakeTheClockFromTheContainer(): void
    {
        foreach (['Controller/KonnectReturnController.php', 'Controller/KonnectWebhookController.php'] as $file) {
            $src = self::source($file);
            self::assertStringNotContainsString('$this->time()', $src, "{$file}: ControllerBase has no time()");
            self::assertStringContainsString("\$instance->time = TypedService::get(\$container, 'datetime.time', TimeInterface::class);", $src, $file);
            self::assertStringContainsString('$this->time->getRequestTime()', $src, $file);
        }
    }

    public function testThePaymentRecordsTheGatewayId(): void
    {
        $src = self::source('Plugin/Commerce/PaymentGateway/Konnect.php');
        self::assertStringNotContainsString('$this->entityId', $src, 'PaymentGatewayBase has no $entityId');
        self::assertStringContainsString('(string) $this->parentEntity->id()', $src);
    }

    public function testAnAddressHasNoPhoneNumber(): void
    {
        self::assertStringNotContainsString('->getPhoneNumber(', self::source('Service/KonnectApiClient.php'));
    }

    public function testApiErrorsReadTheResponseOnlyWhereGuzzleHasOne(): void
    {
        $src = self::source('Service/KonnectApiClient.php');
        self::assertStringNotContainsString('->hasResponse()', $src, 'Guzzle 8 RequestException has no hasResponse()');
        self::assertSame(2, \substr_count($src, '$e instanceof BadResponseException'));
    }
}
