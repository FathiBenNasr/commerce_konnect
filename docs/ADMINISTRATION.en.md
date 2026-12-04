# Administration — commerce_konnect

[Français](ADMINISTRATION.md) · **English**

## Installation

Requirements: PHP 8.2, Drupal 10.3, 11 or 12, Commerce and Commerce Payment 3.2 or later, Key
module 1.17 or later, shop over HTTPS.

```bash
composer require drupal/key:^1.17
cd web/modules/contrib
git clone --branch v3.2.0 https://github.com/FathiBenNasr/commerce_konnect.git
drush en commerce_konnect
drush cr
drush pm:list --filter=commerce_konnect     # must say "Enabled"
```

On drupal.org only 1.x is published so far: `composer require drupal/commerce_konnect` would install
1.1.9.

## Configuration

1. **Keys** (Configuration → System → Keys): create `konnect_api_key` (Konnect API key) and
   `konnect_webhook_secret` (notification secret). Prefer a "file" or "environment variable"
   provider to database storage.
2. **Gateway** (Commerce → Configuration → Payment → Payment gateways → Add → Konnect): wallet ID,
   public HTTPS address of the shop, test mode.
3. **At Konnect**: register the notification address `https://<shop>/konnect/webhook`.
4. **Trial**: place an order in test mode, pay on the Konnect page, check that the order is
   completed and that the log shows no refusal. Then switch to live mode.

Behind a reverse proxy, declare it in `settings.php` (`reverse_proxy`, `reverse_proxy_addresses`) so
that rate limiting sees the callers' real address.

## Operations

- **Logs**: `drush watchdog:show --type=commerce_konnect_security` (refusals, mismatches, rate) and
  `--type=commerce_konnect` (API calls). A "Data mismatch" or a `verifyPaymentMatchesOrder` refusal
  flags a payment that does not match its order: investigate it, never "fix" it by completing the
  order by hand without checking at Konnect.
- **Monitoring**: watch 4xx and 5xx responses on `/konnect/webhook` in the web server log; a run of
  403s means a refused signature (mismatched secret).
- **Backup**: nothing module-specific. Payments are Commerce entities, backed up with the database;
  back up the keys wherever their Key provider stores them.
- **Key rotation**: change the value in Key and at Konnect; nothing is encrypted with these keys, so
  rotation loses nothing.

## Upgrade

```bash
cd web/modules/contrib/commerce_konnect
git fetch --tags && git checkout v<version>
drush updatedb && drush cr
```

From 3.1 or older: 3.2.0 requires the shop's public address in the gateway settings and the
`konnect_api_key` key in Key; see [UPGRADE.md](../UPGRADE.md).

**Uninstall**: first remove the Konnect gateway from Commerce, then `drush pmu commerce_konnect`.
Payments already recorded stay in Commerce.

## Troubleshooting

| Symptom | Likely cause | Check |
|---|---|---|
| Konnect missing from the gateway list | Commerce Payment or Key disabled, cache | `drush pm:list`, `drush cr` |
| "Order missing email" when creating the payment | order without an email address | make the address required at checkout |
| Notifications refused with 403 | secret missing or different from Konnect's | `konnect_webhook_secret` key, log |
| Notifications refused with 403 "expired" | server clock drift | `timedatectl`, NTP sync |
| Notifications answered 429 | rate limit, often all traffic seen as coming from the proxy | `reverse_proxy` in `settings.php` |
| Order not completed after payment | amount, currency, wallet or order mismatch | `commerce_konnect_security` log |
| Customer return answered 403 | the customer may not view the order (lost session, other browser) | they must log in again; the notification completes the order on its side |
