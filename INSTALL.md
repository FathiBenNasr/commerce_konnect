# Installation Guide - Commerce Konnect v3.0.0

## Prerequisites

### System Requirements
- **PHP**: 8.2 or higher
- **Drupal**: 11.3.2 or higher
- **Composer**: 2.x
- **Database**: MySQL 8.0+ or PostgreSQL 13+

### Drupal Modules Required
- Commerce Core: ^3.2
- Commerce Payment: ^3.2

## Installation Methods

### Method 1: Composer (Recommended)

```bash
# Navigate to your Drupal root
cd /path/to/drupal

# Require module
composer require convergent/commerce_konnect:^3.0

# Enable module
drush en commerce_konnect -y

# Clear cache
drush cr
```

### Method 2: Manual Installation

1. Download release: `commerce_konnect_v3.0.0_drupal11.3_commerce3.2.tar.gz`

2. Extract to modules directory:
```bash
tar -xzf commerce_konnect_v3.0.0_drupal11.3_commerce3.2.tar.gz
mv commerce_konnect_v3.0.0 /path/to/drupal/web/modules/contrib/commerce_konnect
```

3. Enable module:
```bash
drush en commerce_konnect -y
drush cr
```

## Configuration

### 1. Create Payment Gateway

1. Navigate to: **Commerce → Configuration → Payment → Payment gateways**
2. Click **Add payment gateway**
3. Fill in:
   - **Label**: Konnect Payment
   - **Plugin**: Konnect
   - **Mode**: Test (for testing) or Live (production)

4. Click **Save**

### 2. Configure Konnect Settings

In the gateway configuration form:

**API Credentials**:
- **Wallet ID**: Your Konnect wallet ID (24 chars alphanumeric). Every payment
  reported by Konnect must have been made to this wallet, or it is refused.
- **Public site URL**: the HTTPS base URL of the shop (for example
  `https://shop.example.tn`). The webhook, return and cancel URLs sent to Konnect
  are built from it — never from the request's `Host` header. Required since 3.2.0.
- **API Key**: stored in the Key module under the id `konnect_api_key` (sent as the
  `x-api-key` header). Without it, no call to Konnect leaves. Required since 3.2.0.

**Payment Flow**:
- **Mode**: 
  - `Test`: Use sandbox environment (gateway.sandbox.konnect.network)
  - `Live`: Use production environment (gateway.konnect.network)

**Advanced Settings** (optional):
- **Payment Reference Prefix**: Custom prefix for payment references (default: "PAY-")
- **Webhook Secret**: Auto-generated secret for webhook validation

### 3. Test Configuration

**Test Mode**:
1. Set Mode to **Test**
2. Use test Wallet ID: `TEST_WALLET_ID`
3. Create test order
4. Complete payment with test card (see Konnect docs)
5. Verify webhook receipt in logs: **Reports → Recent log messages**

**Logs to check**:
- `commerce_konnect`: Payment operations
- `commerce_konnect_security`: Security events

### 4. Go Live

Once testing succeeds:

1. Switch Mode to **Live**
2. Update Wallet ID to production value
3. Update API Key to production value
4. Monitor first transactions closely

## Verification

### Verify Installation

```bash
# Check module is enabled
drush pml | grep konnect

# Expected output:
# commerce_konnect (Konnect Payment Gateway)  Enabled

# Run validation script
cd web/modules/contrib/commerce_konnect
./validate.sh
```

### Verify Gateway

```bash
# List payment gateways
drush ev "print_r(\Drupal::entityTypeManager()->getStorage('commerce_payment_gateway')->loadMultiple());"
```

Should show your Konnect gateway.

## Troubleshooting

### Module won't enable

**Error**: `Missing dependencies`

**Solution**:
```bash
composer require drupal/commerce:^3.2 drupal/commerce_payment:^3.2
drush cr
drush en commerce_konnect -y
```

### Gateway not appearing

**Error**: Gateway plugin not found

**Solution**:
```bash
drush cr
drush pmu commerce_konnect -y
drush en commerce_konnect -y
```

### Webhook not working

**Check**:
1. URL accessible publicly: `https://yoursite.com/konnect/webhook`
2. POST requests allowed
3. No HTTP auth on webhook endpoint
4. Logs show webhook attempts: **Reports → Recent log messages** (filter: commerce_konnect_security)

**Debug**:
```bash
# Test webhook endpoint
curl -X POST https://yoursite.com/konnect/webhook \
  -H "Content-Type: application/json" \
  -d '{"test": true}'

# Should return 200 (even if data invalid)
```

### Payment stuck in "Pending"

**Causes**:
- Webhook not received
- API connection failed
- Invalid payment reference

**Solution**:
1. Check logs: `commerce_konnect` and `commerce_konnect_security`
2. Verify Konnect dashboard shows payment
3. Manually verify payment via API
4. Check webhook endpoint is publicly accessible

## Security Checklist

Before going live:

- [ ] HTTPS enabled on site
- [ ] Wallet ID and API Key stored securely (environment variables recommended)
- [ ] Test mode disabled (set Mode to "Live")
- [ ] Webhook endpoint accessible
- [ ] Logs monitored
- [ ] Firewall allows Konnect IPs
- [ ] `./validate.sh` passes all checks
- [ ] Composer audit clean: `composer audit`

## Support

**Documentation**: See `README.md` and `docs/` folder

**Issues**: 
- Drupal.org: https://www.drupal.org/project/issues/commerce_konnect
- Email: fbennasr@convergent.tn

**Security**: Report vulnerabilities to fbennasr@convergent.tn (PGP key available on request)

---

**© 2026 CONVERGENT CLOUD COMPUTING**
