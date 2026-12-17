<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\Mail\MailManagerInterface;

/**
 * Enhanced security logging, with optional shipping to syslog.
 *
 * OWASP A09 - Security Logging and Monitoring Failures.
 *
 * Provides structured logging with optional syslog shipping.
 *
 * @package Drupal\commerce_konnect\Service
 */
final class SecurityLoggerService {

  /**
   * The logger.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The mail manager, for critical alerts (none: alerts are only logged).
   *
   * @var \Drupal\Core\Mail\MailManagerInterface|null
   */
  protected ?MailManagerInterface $mailManager;

  /**
   * Constructs a SecurityLoggerService.
   *
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Mail\MailManagerInterface|null $mail_manager
   *   The mail manager.
   */
  public function __construct(
    LoggerChannelInterface $logger,
    ConfigFactoryInterface $config_factory,
    ?MailManagerInterface $mail_manager = NULL,
  ) {
    $this->logger = $logger;
    $this->configFactory = $config_factory;
    $this->mailManager = $mail_manager;
  }

  /**
   * Log security event with structured data.
   *
   * @param string $event_type
   *   Event type (webhook_rejected, payment_fraud, etc).
   * @param string $severity
   *   Severity level (info, warning, error, critical).
   * @param string $message
   *   Log message.
   * @param array<string, mixed> $context
   *   Context data.
   */
  public function logSecurityEvent(
    string $event_type,
    string $severity,
    string $message,
    array $context = [],
  ): void {
    // Add security metadata.
    $structured_context = $context + [
      'event_type' => $event_type,
      'timestamp' => time(),
      'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
      'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
      'request_id' => uniqid('req_', TRUE),
    ];

    // Log to Drupal.
    switch ($severity) {
      case 'critical':
        $this->logger->critical($message, $structured_context);
        break;

      case 'error':
        $this->logger->error($message, $structured_context);
        break;

      case 'warning':
        $this->logger->warning($message, $structured_context);
        break;

      default:
        $this->logger->info($message, $structured_context);
        break;
    }

    // Ship to syslog if configured.
    $this->shipToSiem($event_type, $severity, $message, $structured_context);

    // Trigger alerts for critical events.
    if ($severity === 'critical') {
      $this->triggerAlert($event_type, $message, $structured_context);
    }
  }

  /**
   * Ship log to the local syslog daemon.
   *
   * WHY (3.3.5): syslog only. The local daemon (rsyslog, journald) forwards
   * the events to a central log server under its own TLS configuration: no
   * URL, token or collector credential lives in Drupal's configuration. The
   * HTTP shippers of earlier versions were removed.
   *
   * @param string $event_type
   *   Event type.
   * @param string $severity
   *   Severity level.
   * @param string $message
   *   Log message.
   * @param array<string, mixed> $context
   *   Context data.
   */
  protected function shipToSiem(
    string $event_type,
    string $severity,
    string $message,
    array $context,
  ): void {
    $config = $this->configFactory->get('commerce_konnect.security');
    if ($config->get('siem_enabled') !== TRUE) {
      return;
    }

    // One JSON line: CR/LF in a field are escaped, so a value cannot forge
    // a syslog record of its own.
    $syslog_message = (string) json_encode([
      'service' => 'commerce_konnect',
      'event_type' => $event_type,
      'severity' => $severity,
      'message' => $message,
      'context' => $context,
    ], JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

    syslog($this->getSyslogPriority($severity), $syslog_message);
  }

  /**
   * Trigger alert for critical events.
   *
   * @param string $event_type
   *   Event type.
   * @param string $message
   *   Alert message.
   * @param array<string, mixed> $context
   *   Context data.
   */
  protected function triggerAlert(
    string $event_type,
    string $message,
    array $context,
  ): void {
    $config = $this->configFactory->get('commerce_konnect.security');
    $alert_email = $config->get('alert_email');

    if (!is_string($alert_email) || !filter_var($alert_email, FILTER_VALIDATE_EMAIL) || $this->mailManager === NULL) {
      return;
    }
    $site_mail = $this->configFactory->get('system.site')->get('mail');
    $site_mail = is_string($site_mail) && filter_var($site_mail, FILTER_VALIDATE_EMAIL) ? $site_mail : $alert_email;

    // WHY: never the raw PHP mail function. The event type reaches a header:
    // CR/LF are removed so that it cannot add headers (CWE-93). Automatic
    // mail carries Reply-To and Auto-Submitted (RFC 3834), so that replies and
    // absence notices go to a mailbox that is read.
    $subject = '[SECURITY ALERT] commerce_konnect: ' . str_replace(["\r", "\n"], ' ', $event_type);
    $body = sprintf(
      "CRITICAL SECURITY EVENT\n\nEvent Type: %s\nMessage: %s\nTimestamp: %s\nIP: %s\n\nContext:\n%s",
      $event_type,
      $message,
      date('Y-m-d H:i:s', is_int($context['timestamp'] ?? NULL) ? $context['timestamp'] : time()),
      is_string($context['ip_address'] ?? NULL) ? $context['ip_address'] : '',
      (string) json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
    );

    $mailer = $this->mailManager->getInstance(['module' => 'commerce_konnect', 'key' => 'security_alert']);
    if (!$mailer instanceof MailInterface) {
      $this->logger->error('Security alert e-mail: no mail plugin.');
      return;
    }
    $mail = [
      'id' => 'commerce_konnect_security_alert',
      'module' => 'commerce_konnect',
      'key' => 'security_alert',
      'to' => $alert_email,
      'from' => $site_mail,
      'reply-to' => $site_mail,
      'langcode' => 'en',
      'params' => [],
      'subject' => $subject,
      'body' => [$body],
      'headers' => [
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8; format=flowed; delsp=yes',
        'Content-Transfer-Encoding' => '8Bit',
        'From' => $site_mail,
        'Sender' => $site_mail,
        'Return-Path' => $site_mail,
        'Reply-To' => $site_mail,
        'Auto-Submitted' => 'auto-generated',
      ],
    ];
    if (!$mailer->mail($mailer->format($mail))) {
      $this->logger->error('Security alert e-mail could not be sent.');
    }
  }

  /**
   * Get syslog priority for severity.
   *
   * @param string $severity
   *   Severity level.
   *
   * @return int
   *   Syslog priority constant.
   */
  protected function getSyslogPriority(string $severity): int {
    $priorities = [
      'critical' => LOG_CRIT,
      'error' => LOG_ERR,
      'warning' => LOG_WARNING,
      'info' => LOG_INFO,
    ];

    return $priorities[$severity] ?? LOG_INFO;
  }

}
