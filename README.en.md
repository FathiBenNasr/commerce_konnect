# commerce_konnect

[Français](README.md) · **English**

> Drupal Commerce module that takes payments through the Tunisian [Konnect](https://konnect.network/)
> gateway: the customer pays on the Konnect page, and the order is completed only if the payment
> matches that exact order.

| | |
|---|---|
| Version | 3.2.0 |
| Drupal | 10.3, 11 or 12 |
| Commerce | 3.2 or later |
| License | GPL-2.0-or-later |
| Reference repository | `git.convergent.tn/fbennasr/commerce_konnect` (mirror: GitHub) |

## Features

- **Off-site** payment gateway for Drupal Commerce: the customer is redirected to Konnect, then
  brought back to the shop.
- **Payment checked against the order**: order number, exact amount in millimes, currency and
  receiving wallet. Any mismatch or missing field refuses the payment (since 3.2.0).
- Konnect **notification** (webhook) signed, time-stamped, rate-limited, then re-checked against the
  Konnect API before the order is touched.
- **Payment API** for applications: start a payment and read its status, restricted to the
  customer who owns the order.
- API key stored in the **Key** module, never in exported configuration.
- Interface translated into Arabic, French and English.

## Requirements

- PHP 8.2 or later.
- Drupal 10.3, 11 or 12, with Commerce and Commerce Payment 3.2 or later.
- The [Key](https://www.drupal.org/project/key) module 1.17 or later.
- A Konnect merchant account: wallet ID and API key (test and live mode).
- A shop served over **HTTPS**: Konnect must be able to reach the notification address.

The `1.1.x` branch (Drupal 9.4 to 11, Commerce 2.x) stays published but is no longer maintained.

## Installation

On drupal.org only the 1.x branch is published so far (1.1.9): `composer require
drupal/commerce_konnect` therefore installs the old version. For 3.2.0:

```bash
composer require drupal/key:^1.17
cd web/modules/contrib
git clone --branch v3.2.0 https://github.com/FathiBenNasr/commerce_konnect.git
drush en commerce_konnect
drush cr
```

Details in [docs/ADMINISTRATION.en.md](docs/ADMINISTRATION.en.md).

## Configuration

1. In **Key**, create two keys: `konnect_api_key` (the Konnect API key) and `konnect_webhook_secret`
   (the secret that signs notifications; without it every notification is refused).
2. **Commerce → Configuration → Payment → Payment gateways → Add**, choose **Konnect**.
3. Enter the wallet ID, the shop's **public HTTPS address** (used to build the return and
   notification addresses, never the `Host` header) and the mode (test or live).
4. Register the notification address `https://<shop>/konnect/webhook` with Konnect.

## Usage

The customer chooses Konnect at checkout and pays on the Konnect page. On return, and on Konnect's
notification, the module asks the API for the payment status again and completes the order only if
everything matches. An application can also use the API:

| Method | Path | Access |
|---|---|---|
| `POST` | `/api/v1/commerce/payment/init` | logged-in customer who owns the order, CSRF token |
| `GET` | `/api/v1/commerce/payment/status/{payment_ref}` | logged-in customer, owner |
| `GET` | `/api/v1/commerce/payment/methods` | "access content" permission |

Request formats are described in [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md).

## Architecture

The module adds a Commerce gateway plugin, three controllers (return and cancel, notification, API)
and four services (Konnect API client, validation, payment references, security log). Diagrams are
in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Security

Entry points, data processed and the threats addressed are described in
[docs/SECURITE.md](docs/SECURITE.md) (French). Version 3.2.0 fixes two real flaws of earlier
versions (amount and order not compared, API open to anonymous visitors): see
[CHANGELOG.md](CHANGELOG.md). To report a vulnerability: [SECURITY.md](SECURITY.md).

## Tests

```bash
php tests/run.php
```

The standalone runner executes the unit tests without a Drupal installation (22 tests as of
4 December 2026). With the Composer development dependencies installed, `./vendor/bin/phpunit` runs
the same tests. **No end-to-end test against the Konnect test environment is automated**: make a
test-mode payment before going live.

## Troubleshooting

- **The gateway does not appear**: check that Commerce Payment and Key are enabled, then `drush cr`.
- **Orders are not completed**: check that the notification address is reachable from the Internet
  over HTTPS and that the configured public address is right; the Drupal log
  (`drush watchdog:show --type=commerce_konnect_security`) says why a payment was refused.
- **"Data mismatch" in the log**: the payment does not match the order (amount, currency or wallet);
  this is intended, the order is not completed.

More cases in [docs/ADMINISTRATION.en.md](docs/ADMINISTRATION.en.md#troubleshooting).

## Documentation

| Document | Purpose |
|---|---|
| [docs/ADMINISTRATION.en.md](docs/ADMINISTRATION.en.md) | Install, configure, operate, upgrade, troubleshoot |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Components and the path of a payment |
| [docs/SECURITE.md](docs/SECURITE.md) | Entry points, data, threats (French) |
| [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md) | REST API |
| [UPGRADE.md](UPGRADE.md) | Upgrading from earlier versions |

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

GPL-2.0-or-later, like Drupal: see [LICENSE.txt](LICENSE.txt).

## Author

Convergent Cloud Computing — <contact@convergent.tn>
