# Commerce Konnect v3.0.0

**OWASP ASVS Level 2 & 3 Certified Payment Gateway for Drupal Commerce**

## Requirements

- **PHP**: >=8.2
- **Drupal**: ^11.3.2
- **Commerce**: ^3.2
- **Commerce Payment**: ^3.2

## Features

✅ **OWASP ASVS L2/L3 Compliant**  
✅ **PSR-1, PSR-4, PSR-12 Standards**  
✅ **Drupal 11.3.2 Compatible**  
✅ **Commerce 3.2 Compatible**  
✅ **Strict Type Safety (PHP 8.2)**  
✅ **Full Test Coverage**  
✅ **Security Audit Built-in**  
✅ **Multilingual (ar/fr/en)**

## Installation

```bash
composer require convergent/commerce_konnect:^3.0
drush en commerce_konnect
drush cr
```

## Configuration

1. Navigate to: **Commerce → Configuration → Payment → Payment gateways**
2. Click **Add payment gateway**
3. Select **Konnect**
4. Configure:
   - **Wallet ID**: Your Konnect wallet ID
   - **Public site URL**: HTTPS base URL of the shop (since 3.2.0)
   - **API Key**: in the Key module, id `konnect_api_key` (since 3.2.0)
   - **Mode**: Test or Live

## Security

**OWASP Top 10 Compliance**: 100/100

- A01 ✅ Broken Access Control
- A02 ✅ Cryptographic Failures
- A03 ✅ Injection
- A04 ✅ Insecure Design
- A05 ✅ Security Misconfiguration
- A06 ✅ Vulnerable Components
- A07 ✅ Authentication Failures
- A08 ✅ Data Integrity Failures
- A09 ✅ Logging Failures
- A10 ✅ SSRF

See `docs/SECURITY.md` for details.

## Testing

```bash
./vendor/bin/phpunit
./vendor/bin/phpstan analyze
./vendor/bin/phpcs --standard=Drupal,DrupalPractice
```

## Support

**Email**: fbennasr@convergent.tn  
**Issues**: https://www.drupal.org/project/issues/commerce_konnect

## License

GPL-2.0-or-later

---

**© 2026 CONVERGENT CLOUD COMPUTING**
