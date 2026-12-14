<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

require_once __DIR__ . '/../../stubs.php';
require_once __DIR__ . '/../../../src/Service/SecurityLoggerService.php';

use Drupal\commerce_konnect\Service\SecurityLoggerService;
use PHPUnit\Framework\TestCase;

/**
 * K5 (review of 2026-12-14): security events — IPs, user ids, payment
 * references, the Splunk token — leave only over https, to a plain host.
 *
 * @group commerce_konnect
 */
final class SecurityLoggerUrlTest extends TestCase
{
    public function testOnlyHttpsWithoutCredentialsIsShippable(): void
    {
        self::assertTrue(SecurityLoggerService::isShippableUrl('https://logs.example.tn:9200/gth'));
        foreach (['http://logs.example.tn', 'ftp://logs.example.tn', 'https://', 'logs.example.tn',
                  'https://user:pw@logs.example.tn', 'https://jeton@logs.example.tn', 'file:///etc/passwd', 'gopher://127.0.0.1:6379/'] as $url) {
            self::assertFalse(SecurityLoggerService::isShippableUrl($url), $url);
        }
    }

    public function testCurlIsPinnedToHttpsWithoutRedirects(): void
    {
        $src = (string) \file_get_contents(__DIR__ . '/../../../src/Service/SecurityLoggerService.php');
        self::assertSame(2, \substr_count($src, 'self::restrictToHttps($ch);'));
        self::assertStringContainsString("CURLOPT_PROTOCOLS_STR, 'https'", $src);
        self::assertStringContainsString('CURLOPT_FOLLOWLOCATION, FALSE', $src);
    }
}
