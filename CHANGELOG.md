# Changelog

All notable changes to commerce_konnect are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.1.0] - 2026-06-16

### Added
- **Drupal 12 compatibility** (`core_version_requirement: ^10.3 || ^11 || ^12`).
- Dedicated REST API controller (`KonnectApiController`) split out as its own
  PSR-4 class for mobile app integration (init / status / methods endpoints).
- Explicit `key:key` module dependency for secure webhook-secret storage.

### Changed
- **PSR-4 compliance**: split the legacy multi-class `KonnectControllers.php`
  into one class per file (`KonnectWebhookController`, `KonnectReturnController`,
  `KonnectApiController`).
- `composer.json` now requires `drupal/core: ^10.3 || ^11.0 || ^12.0`,
  `phpunit ^10.5`, and `mglaman/phpstan-drupal ^2.0` for the Drupal 12 toolchain.
- Logger services injected via `@logger.factory` to match service constructors.

### Fixed
- Fatal `): void` return-type declarations on four service constructors
  (`KonnectApiClient`, `SecurityValidator`, `SecurityLoggerService`,
  `SecurityAuditService`).
- `Konnect::onNotify()` returned `NULL` from a `void` method.
- `services.yml` injected logger *channels* where the API client and security
  validator expected the logger *factory*.
- Return/cancel routes pointed at non-existent controller methods
  (`::handle` / `::cancel`) instead of `::handleReturn` / `::handleCancel`.
- Removed broken `configure:` route reference in `*.info.yml`.

## [3.0.1] - 2026-01-21

### Security
- HMAC-SHA256 webhook signature validation (timing-safe `hash_equals`).
- Webhook timestamp / replay-attack protection (5 min TTL, 60s clock skew).

## [3.0.0] - 2026-01-13

### Changed
- Rebuilt for Drupal Commerce 3.2+ and Drupal 10.3+/11.

## [2.0.0] - 2026-01-10

### Changed
- Complete specification-first rewrite from the 1.x line. Not backward
  compatible. Adds REST API, SecurityValidator, PaymentReferenceGenerator.

## [1.x] - Legacy

Deprecated. Migrate to 3.x.

[3.1.0]: https://git.drupalcode.org/project/commerce_konnect/-/releases/3.1.0
[3.0.1]: https://git.drupalcode.org/project/commerce_konnect/-/releases/3.0.1
[3.0.0]: https://git.drupalcode.org/project/commerce_konnect/-/releases/3.0.0
[2.0.0]: https://git.drupalcode.org/project/commerce_konnect/-/releases/2.0.0
