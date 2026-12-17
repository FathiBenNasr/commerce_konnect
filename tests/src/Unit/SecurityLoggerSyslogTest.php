<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service {

    /**
     * Captures the module's unqualified syslog() calls (namespace fallback).
     */
    function syslog(int $priority, string $message): bool
    {
        $GLOBALS['konnect_syslog'][] = [$priority, $message];
        return true;
    }
}

namespace Drupal\Tests\commerce_konnect\Unit {

    require_once __DIR__ . '/../../stubs.php';
    require_once __DIR__ . '/../../../src/Service/SecurityLoggerService.php';

    use Drupal\commerce_konnect\Service\SecurityLoggerService;
    use Drupal\Core\Config\ConfigFactoryInterface;
    use Drupal\Core\Logger\LoggerChannelInterface;
    use PHPUnit\Framework\TestCase;

    /**
     * 3.3.5: security events leave only through the local syslog daemon.
     *
     * @group commerce_konnect
     */
    final class SecurityLoggerSyslogTest extends TestCase
    {
        /** @param array<string, mixed> $values */
        private function service(array $values): SecurityLoggerService
        {
            $config = new class ($values) implements ConfigFactoryInterface {
                /** @param array<string, mixed> $v */
                public function __construct(private array $v) {}
                public function get($name)
                {
                    return new class ($this->v) {
                        /** @param array<string, mixed> $v */
                        public function __construct(private array $v) {}
                        public function get($key = '') { return $this->v[$key] ?? null; }
                    };
                }
            };
            $logger = new class extends \RecordingLogger implements LoggerChannelInterface {};
            return new SecurityLoggerService($logger, $config);
        }

        public function testEnabledEventsGoToSyslogAsOneJsonLine(): void
        {
            $GLOBALS['konnect_syslog'] = [];
            $this->service(['siem_enabled' => true])
                ->logSecurityEvent("forged\nrecord", 'error', "line1\r\nline2", ['ref' => 'abc']);
            self::assertCount(1, $GLOBALS['konnect_syslog']);
            [$priority, $line] = $GLOBALS['konnect_syslog'][0];
            self::assertSame(LOG_ERR, $priority);
            self::assertStringNotContainsString("\n", $line);
            self::assertStringNotContainsString("\r", $line);
            $data = \json_decode($line, true);
            self::assertTrue(\is_array($data));
            self::assertSame('commerce_konnect', $data['service']);
            self::assertSame("line1\r\nline2", $data['message']);
            self::assertSame('abc', $data['context']['ref']);
        }

        public function testDisabledOrNonBooleanFlagSendsNothing(): void
        {
            $GLOBALS['konnect_syslog'] = [];
            $this->service([])->logSecurityEvent('t', 'info', 'm');
            $this->service(['siem_enabled' => false])->logSecurityEvent('t', 'info', 'm');
            $this->service(['siem_enabled' => 'yes'])->logSecurityEvent('t', 'info', 'm');
            self::assertCount(0, $GLOBALS['konnect_syslog']);
        }

        public function testNoNetworkShipperRemains(): void
        {
            $src = (string) \file_get_contents(__DIR__ . '/../../../src/Service/SecurityLoggerService.php');
            foreach (['curl_', 'splunk', 'elk_url', 'fsockopen', 'stream_socket_client'] as $needle) {
                self::assertStringNotContainsString($needle, \strtolower($src), $needle);
            }
        }
    }
}
