# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/2.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.0] - 2026-01-10

### Changed
- **BREAKING**: Complete refactoring from v1.x
- Rewritten from scratch with specification-first approach
- Maximum security implementation (webhook validation)
- Full PSR-1, PSR-12, PSR-4 compliance
- 90%+ test coverage
- Comprehensive documentation

### Added
- REST API endpoints for mobile apps
- PaymentReferenceGenerator service
- SecurityValidator service with anti-fraud protection
- Support for EUR and USD currencies
- Comprehensive PHPUnit test suite
- OpenAPI 3.1 contract documentation

### Removed
- Legacy v1.x code (incompatible)
- Deprecated configuration options

### Migration from v1.x

⚠️ **Version 2.0.0 is NOT backward compatible with 1.x**

If upgrading from v1.x:
1. Backup database
2. Disable old module: `drush pm-uninstall commerce_konnect`
3. Remove v1.x files
4. Install v2.0.0: `composer require drupal/commerce_konnect:^2.0`
5. Enable: `drush en commerce_konnect`
6. Reconfigure payment gateway (new settings structure)

---

## [1.1.x] - Previous versions

Deprecated. Not maintained. Migrate to 2.0.0.

## [1.0.x] - Previous versions

Deprecated. Not maintained. Migrate to 2.0.0.

---

[Unreleased]: https://git.drupalcode.org/project/commerce_konnect/-/compare/2.0.0...HEAD
[2.0.0]: https://git.drupalcode.org/project/commerce_konnect/-/releases/2.0.0
