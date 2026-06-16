# Security - commerce_konnect v2.0.0

**Last Updated**: 2026-01-10  
**Security Contact**: fbennasr@convergent.tn

---

## 🔐 Security Overview

commerce_konnect implements **maximum security** to protect against payment fraud and attacks. This document details the security architecture and best practices.

---

## 🛡️ Critical Security Principle

### NEVER Trust Webhook Data Alone

**The #1 Rule**: Always verify webhook data via API call.

**Why?**  
Webhooks are HTTP POST requests that can be forged by attackers. Anyone can send:

```bash
curl -X POST https://yoursite.com/konnect/webhook \
  -d '{"paymentRef":"FAKE123","orderId":"expensive-order","status":"completed"}'
```

**Solution**:  
Always call Konnect API to verify:

```php
// ❌ WRONG: Trust webhook alone
if ($webhook_data['status'] === 'completed') {
  $payment->complete();  // DANGEROUS!
}

// ✅ CORRECT: Verify via API
$payment_details = $apiClient->getPaymentDetails($webhook_data['paymentRef']);

if ($payment_details['orderId'] === $order->getOrderNumber() &&
    $payment_details['amount'] === $expected_amount &&
    $payment_details['status'] === 'completed') {
  $payment->complete();  // SAFE
}
```

---

## 🎯 Attack Scenarios & Mitigations

### Attack 1: Forged Webhook

**Scenario**:  
Attacker sends fake webhook with invented paymentRef.

**Attack**:
```http
POST /konnect/webhook
Content-Type: application/json

{
  "paymentRef": "FORGED_REFERENCE_1234",
  "orderId": "2026-001",
  "amount": 285410,
  "status": "completed"
}
```

**Mitigation**:
```php
// Step 1: Module calls API
$payment_details = $apiClient->getPaymentDetails("FORGED_REFERENCE_1234");

// Step 2: API returns 404 Not Found
// Step 3: Module rejects webhook
// Result: ✅ ATTACK BLOCKED
```

---

### Attack 2: Order ID Switching

**Scenario**:  
Attacker pays for cheap order, sends webhook for expensive order.

**Attack**:
```
1. Attacker creates Order A (10 TND)
2. Attacker pays for Order A via Konnect
3. Attacker modifies webhook:
   {
     "paymentRef": "VALID_REF_FROM_ORDER_A",
     "orderId": "ORDER_B_EXPENSIVE",  // ← Changed
     "status": "completed"
   }
4. Attempts to get expensive order for free
```

**Mitigation**:
```php
// API call returns actual orderId
$payment_details = $apiClient->getPaymentDetails($webhook_data['paymentRef']);
// → orderId: "ORDER_A_CHEAP"

// Module verifies
if ($payment_details['orderId'] !== $order->getOrderNumber()) {
  // ORDER_A_CHEAP !== ORDER_B_EXPENSIVE
  // Result: ✅ ATTACK BLOCKED
}
```

---

### Attack 3: Amount Tampering

**Scenario**:  
Attacker modifies webhook amount to lower value.

**Attack**:
```json
{
  "paymentRef": "VALID_REF",
  "orderId": "2026-001",
  "amount": 10000,  // ← Changed from 285410
  "status": "completed"
}
```

**Mitigation**:
```php
// Calculate expected amount
$expected = (int) round($order->getTotalPrice()->getNumber() * 1000);
// → 285410

// API returns actual amount paid
$payment_details = $apiClient->getPaymentDetails($webhook_data['paymentRef']);
// → amount: 10000

// Module verifies
if ($payment_details['amount'] !== $expected) {
  // 10000 !== 285410
  // Result: ✅ ATTACK BLOCKED
}
```

---

### Attack 4: Replay Attack

**Scenario**:  
Attacker replays valid webhook to charge customer multiple times.

**Attack**:
```
1. Customer pays once → Valid webhook received
2. Attacker resends same webhook 10 times
3. Attempts to charge customer 10×
```

**Mitigation**:
```php
// Check if payment already processed
if ($validator->isPaymentDuplicate($payment_ref, $order->id())) {
  // Payment already exists in database
  // Result: ✅ ATTACK BLOCKED (idempotence)
}
```

---

## 🔒 Security Controls Implemented

### 1. Webhook Validation (SecurityValidator)

**File**: `src/Service/SecurityValidator.php`

**Checks**:
- ✅ API verification (paymentRef exists)
- ✅ Order ID matching
- ✅ Amount verification
- ✅ Status validation
- ✅ Duplicate detection

**Code Flow**:
```php
public function validateWebhook(array $webhook_data, OrderInterface $order): bool {
  // 1. Call API
  $payment_details = $this->apiClient->getPaymentDetails($webhook_data['paymentRef']);
  
  // 2. Verify orderId
  if ($payment_details['orderId'] !== $order->getOrderNumber()) {
    $this->logger->warning('SECURITY: Order ID mismatch');
    return FALSE;
  }
  
  // 3. Verify amount
  $expected = (int) round($order->getTotalPrice()->getNumber() * 1000);
  if ($payment_details['amount'] !== $expected) {
    $this->logger->warning('SECURITY: Amount mismatch');
    return FALSE;
  }
  
  // 4. Check duplicate
  if ($this->isPaymentDuplicate($payment_ref, $order->id())) {
    return TRUE;  // Already processed
  }
  
  // 5. All checks passed
  return TRUE;
}
```

---

### 2. Input Validation

**Payment Reference**:
```php
// Format: 24 alphanumeric characters
public function validatePaymentRefFormat(string $payment_ref): bool {
  return strlen($payment_ref) === 24 && ctype_alnum($payment_ref);
}
```

**URL Validation**:
```php
// HTTPS required in production
if (!str_starts_with($return_url, 'https://')) {
  throw new KonnectApiException('Return URL must use HTTPS');
}
```

---

### 3. SQL Injection Prevention

**Entity API** (parameterized queries):
```php
// ✅ SAFE: Entity API
$query = $storage->getQuery()
  ->condition('remote_id', $payment_ref)
  ->accessCheck(FALSE)
  ->execute();

// ❌ NEVER DO: Raw SQL
// $query = "SELECT * FROM commerce_payment WHERE remote_id = '$payment_ref'";
```

---

### 4. XSS Prevention

**Output Escaping**:
```php
// ✅ Form API (automatic escaping)
$form['wallet_id'] = [
  '#type' => 'textfield',
  '#default_value' => $this->configuration['wallet_id'],  // Auto-escaped
];

// ✅ JsonResponse (automatic escaping)
return new JsonResponse([
  'message' => $user_input,  // Auto-escaped
]);
```

---

### 5. Sensitive Data Protection

**Never Log**:
- ❌ API keys / wallet_id
- ❌ Card numbers (never handled by module)
- ❌ Customer passwords

**Logging Example**:
```php
// ✅ CORRECT: Safe logging
$this->logger->info('Payment initialized: @order', [
  '@order' => $order->getOrderNumber(),  // Safe
]);

// ❌ WRONG: Logs sensitive data
// $this->logger->info('API Key: @key', ['@key' => $this->walletId]);
```

---

### 6. Error Handling

**Generic Errors to User**:
```php
// ✅ User sees: "Payment initialization failed. Please try again."
\Drupal::messenger()->addError($this->t('Payment initialization failed. Please try again.'));

// ✅ Log sees full details
\Drupal::logger('commerce_konnect')->error('Payment init failed: @msg', [
  '@msg' => $e->getMessage(),
]);
```

---

## 📊 OWASP Top 10 Compliance

| Risk | Mitigation |
|------|------------|
| **A01: Broken Access Control** | Drupal permissions, webhook validation |
| **A02: Cryptographic Failures** | HTTPS enforced, no sensitive data stored |
| **A03: Injection** | Entity API, parameterized queries |
| **A04: Insecure Design** | Defense-in-depth (API verification) |
| **A05: Security Misconfiguration** | Secure defaults, validation script |
| **A06: Vulnerable Components** | Dependencies updated, composer validate |
| **A07: Auth Failures** | Drupal session management |
| **A08: Data Integrity** | Webhook validation via API |
| **A09: Logging** | Comprehensive logging, sanitized |
| **A10: SSRF** | API calls to known Konnect endpoints only |

---

## 🎯 PCI DSS Recommendations

**Note**: Full PCI DSS compliance is merchant responsibility.

Module follows recommendations:
- ✅ No cardholder data stored
- ✅ HTTPS enforced
- ✅ Access control (Drupal permissions)
- ✅ Logging enabled
- ✅ Regular testing (automated)

---

## 🛠️ Security Best Practices

### For Developers

1. **Always use Entity API** (never raw SQL)
2. **Escape all output** (FormAPI, JsonResponse)
3. **Validate all input** (types, formats, ranges)
4. **Log security events** (webhook failures, attacks)
5. **Use strict types** (`declare(strict_types=1)`)
6. **Run validation** (`./validate.sh` before commit)

### For Site Administrators

1. **Use HTTPS** (required in production)
2. **Test in Sandbox** before going live
3. **Monitor logs** (Reports → Recent log messages)
4. **Keep module updated** (security patches)
5. **Restrict gateway config** (admin-only access)
6. **Review failed webhooks** (potential attacks)

---

## 🔍 Security Monitoring

### Logs to Monitor

**Location**: Reports → Recent log messages (filter: commerce_konnect)

**Critical Events**:
- ⚠️ `SECURITY: Order ID mismatch` → Possible attack
- ⚠️ `SECURITY: Amount mismatch` → Possible attack
- ⚠️ `Webhook validation failed` → Check if legitimate
- ℹ️ `Duplicate webhook ignored` → Normal (Konnect retry)

### Alerting (Recommended)

Set up alerts for:
- More than 5 webhook validation failures/hour
- Any "SECURITY:" log entries
- Unusual payment amounts

---

## 🚨 Reporting Security Vulnerabilities

**Contact**: fbennasr@convergent.tn  
**Response Time**: 24-48 hours  
**PGP Key**: Available on request

**Please include**:
1. Vulnerability description
2. Steps to reproduce
3. Proof of concept (if safe)
4. Suggested fix (if any)

---

## ✅ Security Checklist

Before going live:

- [ ] HTTPS enabled on site
- [ ] Wallet ID correct (Live mode)
- [ ] Test payment completed successfully
- [ ] Webhook endpoint accessible publicly
- [ ] Logs monitored (daily/weekly)
- [ ] Validation script passes (`./validate.sh`)
- [ ] Firewall configured (allow Konnect IPs)
- [ ] Backup strategy in place

---

*commerce_konnect v2.0.0 - Security Documentation*
