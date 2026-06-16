# Upgrade Guide: v2.3.0 → v3.0.0

## Requirements Check

Before upgrading, ensure your system meets:

- ✅ PHP 8.2 or higher
- ✅ Drupal 11.3.2 or higher  
- ✅ Commerce 3.2 or higher
- ✅ Commerce Payment 3.2 or higher

## Upgrade Steps

### 1. Backup

```bash
# Backup database
drush sql:dump > backup-before-konnect-upgrade.sql

# Backup files
tar -czf commerce_konnect_backup.tar.gz web/modules/contrib/commerce_konnect
```

### 2. Update Dependencies

Update your `composer.json`:

```json
{
  "require": {
    "drupal/core": "^11.3",
    "drupal/commerce": "^3.2",
    "convergent/commerce_konnect": "^3.0"
  }
}
```

Run composer update:

```bash
composer update drupal/core drupal/commerce convergent/commerce_konnect --with-all-dependencies
```

### 3. Run Updates

```bash
drush updb -y
drush cr
```

### 4. Verify Configuration

1. Navigate to: **Commerce → Configuration → Payment → Payment gateways**
2. Edit your Konnect gateway
3. Verify settings are preserved
4. Test payment in **Test mode** first

### 5. Test

**Required tests**:
- [ ] Payment initialization works
- [ ] Webhook handling works  
- [ ] Payment completion works
- [ ] Error handling works
- [ ] Logs are recorded

### 6. Go Live

Once testing passes:
1. Switch to **Live mode**
2. Monitor logs: **Reports → Recent log messages** (filter: commerce_konnect)
3. Verify first real transaction

## Breaking Changes

### PHP 8.2 Strict Types

All PHP files now use `declare(strict_types=1)`. If you extended any classes, update your code:

```php
// Old (v2.3)
class MyCustomKonnect extends Konnect {
  public function myMethod($param) { ... }
}

// New (v3.0) - Add type hints
class MyCustomKonnect extends Konnect {
  public function myMethod(string $param): void { ... }
}
```

### Drupal 11 API Changes

If you hooked into Konnect events:

```php
// Old (Drupal 10)
\Drupal::service('commerce_konnect.api_client');

// New (Drupal 11) - Use dependency injection
public function __construct(
  private readonly KonnectApiClient $apiClient
) {}
```

### Commerce 3.2 Changes

Payment method creation now uses new API:

```php
// Old
$payment->set('amount', new Price('100', 'TND'));

// New (type-safe)
$payment->setAmount(new Price('100', 'TND'));
```

## Rollback

If upgrade fails:

```bash
# Restore database
drush sql:drop
drush sql:cli < backup-before-konnect-upgrade.sql

# Restore files  
rm -rf web/modules/contrib/commerce_konnect
tar -xzf commerce_konnect_backup.tar.gz -C web/modules/contrib/

# Downgrade composer
composer require convergent/commerce_konnect:^2.3

drush cr
```

## Support

Issues? Contact: fbennasr@convergent.tn

---

**© 2026 CONVERGENT CLOUD COMPUTING**
