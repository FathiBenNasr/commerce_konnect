<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Service;

use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Security audit service for dependency scanning.
 *
 * OWASP A06 - Vulnerable and Outdated Components.
 *
 * Integrates with composer audit to scan for known vulnerabilities.
 *
 * @package Drupal\commerce_konnect\Service
 */
final class SecurityAuditService {

  use StringTranslationTrait;

  /**
   * The logger.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * The messenger.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected MessengerInterface $messenger;

  /**
   * Constructs a SecurityAuditService.
   *
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger.
   */
  public function __construct(
    LoggerChannelInterface $logger,
    MessengerInterface $messenger,
  ) {
    $this->logger = $logger;
    $this->messenger = $messenger;
  }

  /**
   * Run composer audit to check for vulnerabilities.
   *
   * @return array{vulnerabilities_found: int, packages_checked: int, critical: list<array<string, string>>, high: list<array<string, string>>, medium: list<array<string, string>>, low: list<array<string, string>>}
   *   Audit results with vulnerabilities found.
   */
  public function runComposerAudit(): array {
    $results = [
      'vulnerabilities_found' => 0,
      'packages_checked' => 0,
      'critical' => [],
      'high' => [],
      'medium' => [],
      'low' => [],
    ];

    try {
      // An argument array, never a shell string.
      $json_output = '';
      $process = proc_open(['composer', 'audit', '--format=json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
      if (is_resource($process)) {
        $json_output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
      }
      $audit_data = Narrow::map(json_decode($json_output, TRUE));

      foreach (Narrow::map($audit_data['advisories'] ?? NULL) as $package => $advisories) {
        $results['packages_checked']++;
        if (!is_array($advisories)) {
          continue;
        }

        foreach ($advisories as $advisory) {
          $advisory = Narrow::map($advisory);
          // An unknown or missing severity counts as medium, never as a
          // bucket of its own that the totals below would not see.
          $severity = strtolower(Narrow::str($advisory['severity'] ?? NULL));
          if (!in_array($severity, ['critical', 'high', 'medium', 'low'], TRUE)) {
            $severity = 'medium';
          }
          $results['vulnerabilities_found']++;

          $vulnerability = [
            'package' => $package,
            'cve' => Narrow::str($advisory['cve'] ?? NULL) ?: 'N/A',
            'title' => Narrow::str($advisory['title'] ?? NULL) ?: 'Unknown',
            'link' => Narrow::str($advisory['link'] ?? NULL),
          ];

          $results[$severity][] = $vulnerability;

          // Log critical and high vulnerabilities.
          if ($severity === 'critical' || $severity === 'high') {
            $this->logger->critical('Security vulnerability found: @package - @title (CVE: @cve)', [
              '@package' => $package,
              '@title' => $vulnerability['title'],
              '@cve' => $vulnerability['cve'],
            ]);
          }
        }
      }

      return $results;
    }
    catch (\Exception $e) {
      $this->logger->error('Composer audit failed: @error', [
        '@error' => $e->getMessage(),
      ]);
      return $results;
    }
  }

  /**
   * Check if module dependencies have known vulnerabilities.
   *
   * @return bool
   *   TRUE if secure, FALSE if vulnerabilities found.
   */
  public function checkModuleSecurity(): bool {
    $results = $this->runComposerAudit();

    if ($results['vulnerabilities_found'] > 0) {
      $this->logger->warning('Found @count vulnerabilities in dependencies', [
        '@count' => $results['vulnerabilities_found'],
      ]);

      if (!empty($results['critical']) || !empty($results['high'])) {
        $this->messenger->addError(
          $this->t('CRITICAL: Security vulnerabilities found in dependencies. Update immediately!')
        );
        return FALSE;
      }

      return FALSE;
    }

    $this->logger->info('No vulnerabilities found in dependencies');
    return TRUE;
  }

  /**
   * Get vulnerability report for admin display.
   *
   * @return array<string, mixed>
   *   Formatted report data.
   */
  public function getVulnerabilityReport(): array {
    $results = $this->runComposerAudit();

    return [
      'total_vulnerabilities' => $results['vulnerabilities_found'],
      'packages_checked' => $results['packages_checked'],
      'by_severity' => [
        'critical' => count($results['critical']),
        'high' => count($results['high']),
        'medium' => count($results['medium']),
        'low' => count($results['low']),
      ],
      'details' => $results,
      'scan_time' => time(),
    ];
  }

}
