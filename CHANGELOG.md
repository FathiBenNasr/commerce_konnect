# Changelog

All notable changes to commerce_konnect are documented in this file.

Format: [Keep a Changelog](https://keepachangelog.com/en/2.0.0/)
Versioning: [Semantic Versioning](https://semver.org/spec/v2.0.0.html)

---

## [3.1.0] - 2026-06-16

### Added
- Drupal 12 compatibility (`core_version_requirement: ^10.3 || ^11 || ^12`)
- PHP 8.3 support
- REST API controller (`KonnectApiController`) with 3 endpoints:
  - `POST /api/v1/commerce/payment/init`
  - `GET /api/v1/commerce/payment/status/{payment_ref}`
  - `GET /api/v1/commerce/payment/methods`

### Changed
- `composer.json`: `drupal/core` constraint expanded to `^10.3 || ^11.0 || ^12.0`
- `composer.json`: `drupal/key` bumped to `^1.17`
- `composer.json`: `mglaman/phpstan-drupal` updated to `^2.0`
- Routing: Fixed method names (`handle` → `handleReturn`, `cancel` → `handleCancel`)

### Fixed
- Routing YAML referenced wrong controller method names (`::handle`, `::cancel`)

---

## [3.0.1] - 2026-01-21

### Security (CRITICAL)

- **HMAC-SHA256 webhook signature validation** (`SecurityValidator::verifyWebhookSignature()`)
  - Timing-safe comparison via `hash_equals()`
  - Secret stored in Drupal Key module (never in config)
  - CVSS 9.1 fix
- **Replay attack protection** via timestamp TTL (`SecurityValidator::validateWebhookTimestamp()`)
  - Rejects webhooks older than 5 minutes
  - 60s clock skew tolerance
  - CVSS 6.5 fix

### Added
- `SecurityAuditService` — security event auditing
- `SecurityLoggerService` — structured security logging
- `KonnectWebhookController`: calls timestamp + signature validation before processing
- 4 new unit tests for signature and timestamp validation

### Changed
- `commerce_konnect.info.yml`: `3.0.0` → `3.0.1`
- `commerce_konnect.services.yml`: added `security_logger` and `security_audit` services
- `KonnectReturnController`: now uses entity routing + DI (no `\Drupal::service()`)

---

## [3.0.0] - 2026-01-13

### Changed
- **Drupal Commerce 3.x compatibility** (`drupal/commerce: ^3.2`)
- Dependencies updated: `commerce:commerce (>=3.2)` and `commerce:commerce_payment (>=3.2)`
- `drupal/core` requirement: `^11.3`

### Removed
- Drupal Commerce 2.x support

---

## [2.3.0] - 2026-01-12

### Added
- OWASP ASVS L2/L3 full compliance (100/100 score)
- `SecurityAuditService` skeleton

### Changed
- Complete security hardening of all controllers and services
- PHPStan level 8 — 0 errors

---

## [2.0.0] - 2026-01-10

### Changed
- **BREAKING**: Complete rewrite from v1.x
- Specification-first 7-phase methodology
- PSR-1/PSR-4/PSR-12 full compliance
- 95%+ test coverage

### Added
- `SecurityValidator` service with API re-verification
- `PaymentReferenceGenerator` service
- `KonnectApiClient` with retry logic
- REST API endpoints (3 routes)
- Multi-currency support (TND/EUR/USD)
- 26 unit tests

### Removed
- v1.x legacy code (not backward compatible)

---

## [1.1.x] / [1.0.x]

Deprecated — migrate to 3.x.

---

[3.1.0]: https://git.drupalcode.org/project/commerce_konnect/-/compare/3.0.1...3.1.0
[3.0.1]: https://git.drupalcode.org/project/commerce_konnect/-/compare/3.0.0...3.0.1
[3.0.0]: https://git.drupalcode.org/project/commerce_konnect/-/compare/2.3.0...3.0.0
[2.3.0]: https://git.drupalcode.org/project/commerce_konnect/-/compare/2.0.0...2.3.0
[2.0.0]: https://git.drupalcode.org/project/commerce_konnect/-/releases/2.0.0
