<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\Mail\MailManagerInterface;

/**
 * Enhanced security logging with SIEM integration.
 *
 * OWASP A09 - Security Logging and Monitoring Failures.
 *
 * Provides structured logging with optional SIEM shipping.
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

    // Ship to SIEM if configured.
    $this->shipToSiem($event_type, $severity, $message, $structured_context);

    // Trigger alerts for critical events.
    if ($severity === 'critical') {
      $this->triggerAlert($event_type, $message, $structured_context);
    }
  }

  /**
   * Ship log to SIEM (Syslog, ELK, Splunk, etc).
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
    $siem_enabled = $config->get('siem_enabled') ?? FALSE;

    if (!$siem_enabled) {
      return;
    }

    $siem_type = $config->get('siem_type') ?? 'syslog';

    try {
      switch ($siem_type) {
        case 'syslog':
          $this->shipToSyslog($event_type, $severity, $message, $context);
          break;

        case 'elk':
          $this->shipToElk($event_type, $severity, $message, $context);
          break;

        case 'splunk':
          $this->shipToSplunk($event_type, $severity, $message, $context);
          break;
      }
    }
    catch (\Exception $e) {
      // Don't fail if SIEM shipping fails.
      $this->logger->warning('SIEM shipping failed: @error', [
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Ship to Syslog.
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
  protected function shipToSyslog(
    string $event_type,
    string $severity,
    string $message,
    array $context,
  ): void {
    $syslog_message = (string) json_encode([
      'service' => 'commerce_konnect',
      'event_type' => $event_type,
      'severity' => $severity,
      'message' => $message,
      'context' => $context,
    ], JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

    $priority = $this->getSyslogPriority($severity);
    syslog($priority, $syslog_message);
  }

  /**
   * Ship to ELK Stack (Elasticsearch).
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
  protected function shipToElk(
    string $event_type,
    string $severity,
    string $message,
    array $context,
  ): void {
    $config = $this->configFactory->get('commerce_konnect.security');
    $elk_url = Narrow::str($config->get('elk_url'));

    if ($elk_url === '') {
      return;
    }

    $data = [
      '@timestamp' => date('c'),
      'service' => 'commerce_konnect',
      'event_type' => $event_type,
      'severity' => $severity,
      'message' => $message,
      'context' => $context,
    ];

    if (!self::isShippableUrl($elk_url)) {
      return;
    }

    // Ship via HTTP POST.
    $ch = curl_init($elk_url);
    self::restrictToHttps($ch);
    curl_setopt($ch, CURLOPT_POST, TRUE);
    curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_exec($ch);
    unset($ch);
  }

  /**
   * Whether a configured log collector URL may receive security events.
   *
   * WHY (K5, 2026-12-14): the events carry IP addresses, user ids and payment
   * references, and the Splunk call carries its token. Over http:// they travel
   * in clear; with credentials in the URL they end up in logs. https:// with a
   * host and no userinfo only.
   */
  public static function isShippableUrl(string $url): bool {
    $parts = parse_url($url);
    return is_array($parts)
      && strtolower($parts['scheme'] ?? '') === 'https'
      && ($parts['host'] ?? '') !== ''
      && !isset($parts['user'])
      && !isset($parts['pass']);
  }

  /**
   * HTTPS only, no redirect: a redirect would carry the token elsewhere.
   *
   * @param \CurlHandle $ch
   *   The cURL handle.
   */
  private static function restrictToHttps(\CurlHandle $ch): void {
    curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'https');
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, FALSE);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, TRUE);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
  }

  /**
   * Ship to Splunk.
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
  protected function shipToSplunk(
    string $event_type,
    string $severity,
    string $message,
    array $context,
  ): void {
    $config = $this->configFactory->get('commerce_konnect.security');
    $splunk_url = Narrow::str($config->get('splunk_url'));
    // The token reaches a header: CR/LF would add headers of their own.
    $splunk_token = str_replace(["\r", "\n"], '', Narrow::str($config->get('splunk_token')));

    if ($splunk_url === '' || $splunk_token === '' || !self::isShippableUrl($splunk_url)) {
      return;
    }

    $event = [
      'time' => time(),
      'source' => 'commerce_konnect',
      'sourcetype' => 'drupal:security',
      'event' => [
        'event_type' => $event_type,
        'severity' => $severity,
        'message' => $message,
        'context' => $context,
      ],
    ];

    // Ship via Splunk HEC.
    $ch = curl_init($splunk_url . '/services/collector');
    self::restrictToHttps($ch);
    curl_setopt($ch, CURLOPT_POST, TRUE);
    curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($event, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
      'Authorization: Splunk ' . $splunk_token,
      'Content-Type: application/json',
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_exec($ch);
    unset($ch);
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
