<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_konnect\Unit;

require_once __DIR__ . '/../../stubs.php';
require_once __DIR__ . '/../../../src/Service/SecurityLoggerService.php';

use Drupal\commerce_konnect\Service\SecurityLoggerService;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\Mail\MailManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Critical alerts go through Drupal's mailer, never a raw mail() call.
 *
 * @group commerce_konnect
 */
final class SecurityAlertTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $sent = [];

    private function service(?string $alertEmail, bool $withMailer = true): SecurityLoggerService
    {
        $config = new class ($alertEmail) implements ConfigFactoryInterface {
            public function __construct(private ?string $alert) {}
            public function get($name)
            {
                $values = $name === 'system.site' ? ['mail' => 'notifications@example.tn'] : ['alert_email' => $this->alert];
                return new class ($values) {
                    /** @param array<string, mixed> $v */
                    public function __construct(private array $v) {}
                    public function get($key = '') { return $this->v[$key] ?? null; }
                };
            }
        };
        $logger = new class extends \RecordingLogger implements LoggerChannelInterface {};
        $sent = &$this->sent;
        $mailer = new class ($sent) implements MailManagerInterface {
            /** @param array<int, array<string, mixed>> $sent */
            public function __construct(private array &$sent) {}
            public function getInstance(array $options)
            {
                $sent = &$this->sent;
                return new class ($sent) implements MailInterface {
                    /** @param array<int, array<string, mixed>> $sent */
                    public function __construct(private array &$sent) {}
                    public function format(array $message) { return $message; }
                    public function mail(array $message) { $this->sent[] = $message; return true; }
                };
            }
        };
        return new SecurityLoggerService($logger, $config, $withMailer ? $mailer : null);
    }

    private function alert(SecurityLoggerService $service, string $type): void
    {
        $m = new \ReflectionMethod($service, 'triggerAlert');
        $m->invoke($service, $type, 'Payment mismatch', ['timestamp' => 1765900000, 'ip_address' => '192.0.2.1']);
    }

    public function testTheAlertIsAnAutomaticMessageWithAReadReplyTo(): void
    {
        $this->alert($this->service('securite@example.tn'), 'payment_fraud');
        self::assertCount(1, $this->sent);
        $mail = $this->sent[0];
        self::assertSame('securite@example.tn', $mail['to']);
        self::assertSame('auto-generated', $mail['headers']['Auto-Submitted']);
        self::assertSame('notifications@example.tn', $mail['headers']['Reply-To']);
        self::assertStringContainsString('192.0.2.1', $mail['body'][0]);
    }

    public function testTheEventTypeCannotAddHeaders(): void
    {
        $this->alert($this->service('securite@example.tn'), "x\r\nBcc: victim@example.org");
        self::assertStringNotContainsString("\n", $this->sent[0]['subject']);
        self::assertStringNotContainsString("\r", $this->sent[0]['subject']);
    }

    public function testNoValidAddressOrNoMailerSendsNothing(): void
    {
        $this->alert($this->service(null), 'payment_fraud');
        $this->alert($this->service("a@example.tn\nBcc: b@example.org"), 'payment_fraud');
        $this->alert($this->service('securite@example.tn', false), 'payment_fraud');
        self::assertCount(0, $this->sent);
    }

    public function testNoRawMailOrShellString(): void
    {
        $logger = (string) \file_get_contents(__DIR__ . '/../../../src/Service/SecurityLoggerService.php');
        $audit = (string) \file_get_contents(__DIR__ . '/../../../src/Service/SecurityAuditService.php');
        self::assertSame(0, \preg_match('/(?<![>:\w])mail\(/', $logger));
        self::assertStringNotContainsString('exec(', $audit);
        self::assertStringContainsString("proc_open(['composer', 'audit', '--format=json']", $audit);
    }
}
