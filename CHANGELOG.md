# Changelog

All notable changes to commerce_konnect are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.3.5] - 2026-12-17

### Removed
- **The ELK and Splunk log shippers.** Security events now leave only through
  the local syslog daemon (`siem_enabled: true` in
  `commerce_konnect.security`), which forwards them to a central log server
  under its own TLS configuration. No collector URL or token is stored in
  Drupal's configuration any more. The `siem_type`, `elk_url`, `splunk_url`
  and `splunk_token` settings are ignored.

### Security
- `siem_enabled` must be the boolean `true`: a string such as `"yes"` no
  longer turns shipping on.
- Each syslog record is a single JSON line: CR/LF in a field are escaped and
  cannot forge a record of their own (tested).

## [3.3.4] - 2026-12-16

### Security
- **An order could be placed without being paid** through Commerce's standard
  payment return route: the gateway's `onReturn()` only showed a message when
  the payment reference was missing, the validation failed or the payment was
  not completed, and Commerce then moved the checkout on and placed the
  order. Every failure now throws `PaymentGatewayException`, which sends the
  customer back to the payment step.
- The buyer is only redirected to an HTTPS `konnect.network` page: any other
  `payUrl` returned by the API is refused.
- Values read from Konnect, from webhooks and from configuration are narrowed
  before use: a list or an object where a string or a number is expected is
  refused (fail closed) instead of being cast. A payment status of `true` no
  longer passes the loose status check, a timestamp such as `1765900000abc`
  is refused, and a webhook `orderId` must be a positive integer.
- Composer advisories with an unknown severity are counted as medium instead
  of vanishing from the totals; the Splunk token can no longer inject headers.

### Fixed
- **Validating a payment ended in a TypeError**: the duplicate check declared
  the order id as `int` under `strict_types`, while a loaded order's id is a
  string. It affected the gateway's return.
- The offsite form and the gateway plugin receive their services by
  injection.

### Changed
- PHPStan level `max` with **no baseline**: the 120 remaining findings are
  fixed and `phpstan-baseline.neon` is removed. 48 tests, 45 mutants.

## [3.3.3] - 2026-12-16

### Security
- The webhook rate limit (100 calls per IP and per hour) uses Drupal's flood
  control instead of a cache entry: a sliding window kept in the database,
  that a cache clear no longer resets.
- The API key and the webhook secret are read from the injected Key
  repository, and the controllers receive their services by injection: no
  more `\Drupal::service()` calls in classes.

### Changed
- Code style is checked against the Drupal and DrupalPractice standards
  (drupal/coder 9.0.1) on every push; `phpcs.xml` is now that ruleset and
  `phpcs.xml.dist` is removed. The module passes it with no error or warning.
- 42 tests, 37 mutants; PHPStan baseline down from 136 to 120 findings.

## [3.3.2] - 2026-12-16

### Fixed
- **A successful payment crashed the return page and the webhook** (since
  3.3.0): both called `ControllerBase::time()`, which does not exist. The
  clock now comes from the `datetime.time` service.
- **No payment could start**: the payment request read a phone number from the
  billing address, which has none (fatal error). The phone is now read from a
  `field_phone` field of the billing profile when there is one, else left empty.
- A payment confirmed from the gateway plugin recorded no gateway id
  (`$this->entityId` does not exist); it now records the gateway's own id.
- A Konnect API error crashed under Guzzle 8 (`RequestException::hasResponse()`
  no longer exists) instead of being reported with its HTTP status.
- A webhook whose order id points to another kind of entity is answered 404.
- `curl_close()`, deprecated in PHP 8.5, is no longer called.

### Security
- Critical security alerts are sent through Drupal's mailer instead of PHP's
  raw `mail()`: the event type can no longer inject headers (CR/LF removed),
  an invalid alert address sends nothing, and the message carries `Reply-To`
  and `Auto-Submitted: auto-generated` (RFC 3834). The context is written as
  JSON instead of `print_r()`.
- `composer audit` runs from an argument array (`proc_open`), never a shell
  string.

### Changed
- Quality gates on every push: PHPStan at level `max` (existing findings kept
  in `phpstan-baseline.neon`, which may only shrink), Psalm taint analysis,
  phpcs on changed files, gitleaks, semgrep, osv-scanner, tests and mutants
  (40 tests, 34 mutants). The Drupal coding-standard ruleset moves to
  `phpcs.xml.dist`.
- The drupal.org publication announced in 3.3.1 is still pending.

## [3.3.1] - 2026-12-16

### Changed
- **Published on drupal.org as the 3.x branch**: `composer require
  drupal/commerce_konnect:^3.3` now installs it. Until now only 1.x was
  published there, so the Update module reported 3.x as an unsupported release.
- `version` and `project` are no longer written in `commerce_konnect.info.yml`:
  the drupal.org packaging script adds them, and a duplicate key breaks the
  file.

## [3.3.0] - 2026-12-14

### Security
- **A payment is recorded once.** The customer's return, the webhook and the
  gateway's `onReturn` each checked for an existing payment and then created
  one: when the return and the webhook arrived together, the order could get
  two completed payments for its full total. All three now go through one
  service, `commerce_konnect.payment_recorder`, which checks and saves under a
  per-order lock (`@lock`). A lock held too long by another request makes the
  call fail, so that the customer or Konnect retries.
- **The webhook asks for a retry when Konnect's API cannot be reached** (503,
  was 200): a real payment was lost whenever the customer did not come back
  to the shop.
- **Only an order still in checkout and unpaid opens a Konnect session**:
  `POST /api/v1/commerce/payment/init` answers 409 for a paid, completed or cancelled order.
- **Security events leave only over https**: the ELK and Splunk URLs must be
  `https://` without credentials; cURL is pinned to https, without redirects
  (the Splunk token would follow them).

### Upgrade
- New service `commerce_konnect.payment_recorder`: clear the caches
  (`drush cr`) after copying the module.

## [3.2.0] - 2026-10-25

### Documentation
- Contact and security reports go to the published address, contact@convergent.tn.
- Internal hand-off notes removed from the repository.
- Documentation to the Convergent standard: README in French and English, administration guide,
  architecture (Mermaid), security (entry points, personal data, threats), SECURITY.md.
- Module description no longer claims an OWASP ASVS certification.

### Security
- **A payment settles an order only if it is that order's payment.** The return
  route and the webhook compared Konnect's amount, in millimes, with the order
  total in dinars: an honest 100 TND payment (100000) was refused, and a
  100-millime payment was accepted for a 100 TND order. The webhook never
  compared the order, and nothing compared the currency or the receiving wallet.
  One check, `SecurityValidator::verifyPaymentMatchesOrder()`, now serves the
  return route, the webhook and the gateway plugin: order number, exact amount
  in millimes (integer), currency, and our wallet — anything missing refuses.
- **Payment API reserved to the order's owner.** `POST /api/v1/commerce/payment/init`
  accepted anyone with "access content" (anonymous visitors included) for any
  order, with return URLs from the request body. It now requires a logged-in
  customer with "access checkout", the CSRF header token, and ownership of the
  order; another customer's order answers like a missing one (404). The status
  endpoint applies the same owner check. Body URLs are ignored.
- **No URL built from the `Host` header.** Webhook, return and cancel URLs come
  from the new *Public site URL* setting (HTTPS required) and match the actual
  routes (`/konnect/return/{order}`, `/konnect/cancel/{order}`); the former
  success URL `/konnect/return?payment_ref=…` matched no route.
- **Konnect API key** sent as `x-api-key`, from the Key module (`konnect_api_key`);
  without it no call leaves. Requests were sent unauthenticated.
- Internal error messages are no longer returned to API clients; the expected
  webhook signature prefix is no longer logged.

### Removed
- `src/Controller/KonnectControllers.php`, a dead duplicate of the three
  controllers (same class names, webhook without signature check): a fatal
  redeclaration if ever loaded.

### Changed
- `KonnectApiClient::initPayment()` no longer takes an `$options` argument;
  `convertToMillimes()` becomes the public static `toMillimes()`.

### Added
- Standalone tests that run without Drupal (`php tests/run.php`):
  `PaymentBindingTest`, `PaymentInitTest`, `ControllersUseBindingTest`, each
  proven by mutation (`tests/mutations/paiement.json`).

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
