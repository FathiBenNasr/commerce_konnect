<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;

/**
 * Enhanced security logging with SIEM integration.
 *
 * OWASP A09 - Security Logging and Monitoring Failures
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
   * Constructs a SecurityLoggerService.
   *
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   */
  public function __construct(
    LoggerChannelInterface $logger,
    ConfigFactoryInterface $config_factory
  ) {
    $this->logger = $logger;
    $this->configFactory = $config_factory;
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
   * @param array $context
   *   Context data.
   */
  public function logSecurityEvent(
    string $event_type,
    string $severity,
    string $message,
    array $context = []
  ): void {
    // Add security metadata
    $structured_context = $context + [
      'event_type' => $event_type,
      'timestamp' => time(),
      'ip_address' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
      'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
      'request_id' => uniqid('req_', TRUE),
    ];

    // Log to Drupal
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

    // Ship to SIEM if configured
    $this->shipToSiem($event_type, $severity, $message, $structured_context);

    // Trigger alerts for critical events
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
   * @param array $context
   *   Context data.
   */
  protected function shipToSiem(
    string $event_type,
    string $severity,
    string $message,
    array $context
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
      // Don't fail if SIEM shipping fails
      $this->logger->warning('SIEM shipping failed: @error', [
        '@error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Ship to Syslog.
   */
  protected function shipToSyslog(
    string $event_type,
    string $severity,
    string $message,
    array $context
  ): void {
    $syslog_message = json_encode([
      'service' => 'commerce_konnect',
      'event_type' => $event_type,
      'severity' => $severity,
      'message' => $message,
      'context' => $context,
    ]);

    $priority = $this->getSyslogPriority($severity);
    syslog($priority, $syslog_message);
  }

  /**
   * Ship to ELK Stack (Elasticsearch).
   */
  protected function shipToElk(
    string $event_type,
    string $severity,
    string $message,
    array $context
  ): void {
    $config = $this->configFactory->get('commerce_konnect.security');
    $elk_url = $config->get('elk_url');

    if (!$elk_url) {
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

    if (!self::isShippableUrl((string) $elk_url)) {
      return;
    }

    // Ship via HTTP POST
    $ch = curl_init($elk_url);
    self::restrictToHttps($ch);
    curl_setopt($ch, CURLOPT_POST, TRUE);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_exec($ch);
    curl_close($ch);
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
   */
  protected function shipToSplunk(
    string $event_type,
    string $severity,
    string $message,
    array $context
  ): void {
    $config = $this->configFactory->get('commerce_konnect.security');
    $splunk_url = $config->get('splunk_url');
    $splunk_token = $config->get('splunk_token');

    if (!$splunk_url || !$splunk_token || !self::isShippableUrl((string) $splunk_url)) {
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

    // Ship via Splunk HEC
    $ch = curl_init($splunk_url . '/services/collector');
    self::restrictToHttps($ch);
    curl_setopt($ch, CURLOPT_POST, TRUE);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($event));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
      'Authorization: Splunk ' . $splunk_token,
      'Content-Type: application/json',
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_exec($ch);
    curl_close($ch);
  }

  /**
   * Trigger alert for critical events.
   *
   * @param string $event_type
   *   Event type.
   * @param string $message
   *   Alert message.
   * @param array $context
   *   Context data.
   */
  protected function triggerAlert(
    string $event_type,
    string $message,
    array $context
  ): void {
    $config = $this->configFactory->get('commerce_konnect.security');
    $alert_email = $config->get('alert_email');

    if (!$alert_email) {
      return;
    }

    $subject = '[SECURITY ALERT] commerce_konnect: ' . $event_type;
    $body = sprintf(
      "CRITICAL SECURITY EVENT\n\nEvent Type: %s\nMessage: %s\nTimestamp: %s\nIP: %s\n\nContext:\n%s",
      $event_type,
      $message,
      date('Y-m-d H:i:s', $context['timestamp']),
      $context['ip_address'],
      print_r($context, TRUE)
    );

    mail($alert_email, $subject, $body);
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
