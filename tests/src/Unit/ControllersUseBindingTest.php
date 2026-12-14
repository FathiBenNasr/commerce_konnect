<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The return route and the webhook settle an order through the shared check.
 *
 * Both controllers need a full Drupal (messenger, redirects, entity storage)
 * to run; what must not regress is that each goes through
 * SecurityValidator::verifyPaymentMatchesOrder() — tested in
 * PaymentBindingTest — and that none compares Konnect's amount, in millimes,
 * with an order total in dinars on its own again.
 *
 * @group commerce_konnect
 */
final class ControllersUseBindingTest extends TestCase
{
    private static function source(string $file): string
    {
        return (string) \file_get_contents(__DIR__ . '/../../../src/' . $file);
    }

    public function testReturnAndWebhookUseTheSharedCheck(): void
    {
        foreach (['Controller/KonnectReturnController.php', 'Controller/KonnectWebhookController.php',
                  'Plugin/Commerce/PaymentGateway/Konnect.php'] as $file) {
            $src = self::source($file);
            self::assertTrue(
                str_contains($src, '->verifyPaymentMatchesOrder(') || str_contains($src, '->validateWebhook('),
                "{$file} settles orders without SecurityValidator"
            );
            self::assertStringNotContainsString('abs(', $src, "{$file} compares amounts on its own");
        }
    }

    public function testTheValidatorChecksEveryPaymentPath(): void
    {
        self::assertStringContainsString('$this->verifyPaymentMatchesOrder(', self::source('Service/SecurityValidator.php'));
    }

    public function testNoUrlIsBuiltFromTheRequestHost(): void
    {
        foreach (['Service/KonnectApiClient.php', 'Controller/KonnectApiController.php'] as $file) {
            self::assertStringNotContainsString('getSchemeAndHttpHost', self::source($file), $file);
            self::assertStringNotContainsString("['return_url']", self::source($file), $file);
        }
    }

    /** K1: no path creates a payment on its own — all go through the locked recorder. */
    public function testEveryPathRecordsThroughTheLockedRecorder(): void
    {
        foreach (['Controller/KonnectReturnController.php', 'Controller/KonnectWebhookController.php',
                  'Plugin/Commerce/PaymentGateway/Konnect.php'] as $file) {
            $src = self::source($file);
            self::assertStringContainsString('->recordCompleted(', $src, "{$file} bypasses PaymentRecorder");
            self::assertStringNotContainsString('$payment_storage->create(', $src, "{$file} creates payments itself");
            self::assertStringNotContainsString('->save();', $src, "{$file} saves payments itself");
        }
        self::assertStringContainsString("'@lock'", (string) \file_get_contents(__DIR__ . '/../../../commerce_konnect.services.yml'));
    }

    /** K2: a failed API lookup asks Konnect to retry instead of dropping the payment. */
    public function testWebhookApiFailureAsksForARetry(): void
    {
        $src = self::source('Controller/KonnectWebhookController.php');
        self::assertMatchesRegularExpression("/new Response\\('API verification failed', 503\\)/", $src);
        self::assertStringNotContainsString("new Response('API verification failed', 200)", $src);
    }

    public function testTheDeadMultiClassControllerIsGone(): void
    {
        self::assertFalse(\file_exists(__DIR__ . '/../../../src/Controller/KonnectControllers.php'));
    }
}
