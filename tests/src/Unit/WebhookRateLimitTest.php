<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

require_once __DIR__ . '/../../stubs.php';
require_once __DIR__ . '/../../../src/Controller/KonnectWebhookController.php';

use Drupal\commerce_konnect\Controller\KonnectWebhookController;
use Drupal\Core\Flood\FloodInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The webhook rate limit goes through Drupal's flood control, per IP.
 *
 * @group commerce_konnect
 */
final class WebhookRateLimitTest extends TestCase
{
    /** An in-memory flood: counts registrations per event and identifier. */
    private function flood(): FloodInterface
    {
        return new class implements FloodInterface {
            /** @var array<string, int> */
            public array $counts = [];
            public function register($name, $window = 3600, $identifier = null)
            {
                $this->counts["$name|$identifier"] = ($this->counts["$name|$identifier"] ?? 0) + 1;
            }
            public function isAllowed($name, $threshold, $window = 3600, $identifier = null)
            {
                return ($this->counts["$name|$identifier"] ?? 0) < $threshold;
            }
        };
    }

    private function allowed(KonnectWebhookController $c, string $ip): bool
    {
        return (new \ReflectionMethod($c, 'checkRateLimit'))->invoke($c, new Request('', $ip));
    }

    public function testTheHundredAndFirstCallOfAnHourIsRefusedForThatIpOnly(): void
    {
        $r = new \ReflectionClass(KonnectWebhookController::class);
        $c = $r->newInstanceWithoutConstructor();
        $flood = $this->flood();
        $r->getProperty('flood')->setValue($c, $flood);

        for ($i = 0; $i < 100; $i++) {
            self::assertTrue($this->allowed($c, '192.0.2.10'), "call {$i}");
        }
        self::assertFalse($this->allowed($c, '192.0.2.10'));
        self::assertTrue($this->allowed($c, '198.51.100.7'));
        self::assertSame(100, $flood->counts['commerce_konnect.webhook|192.0.2.10']);
    }

    public function testNoCacheCounterIsLeft(): void
    {
        $src = (string) \file_get_contents(__DIR__ . '/../../../src/Controller/KonnectWebhookController.php');
        self::assertStringNotContainsString('\Drupal::cache()', $src);
    }
}
