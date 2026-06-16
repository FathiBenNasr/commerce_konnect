# REST API Documentation - commerce_konnect v2.0.0

**Base URL**: `https://yourdomain.com`  
**API Version**: 2.0.0  
**Authentication**: Drupal user session (OAuth2 Bearer Token)

---

## 📋 Overview

The commerce_konnect module provides REST API endpoints for mobile app integration. These endpoints allow mobile apps to initialize payments, check payment status, and retrieve available payment methods.

**OpenAPI Specification**: See `commerce_konnect_OPENAPI_v2.0.0.yaml`

---

## 🔐 Authentication

All API endpoints require authentication via Drupal user session.

### Cookie-based (Web)

```http
POST /user/login
Content-Type: application/json

{
  "name": "user@example.com",
  "pass": "password"
}
```

### Token-based (Mobile)

```http
GET /api/v1/commerce/payment/init
Authorization: Bearer YOUR_SESSION_TOKEN
```

---

## 🚀 Endpoints

### 1. Initialize Payment

Initialize Konnect payment for an order. Returns payment URL for webview/browser redirect.

**Endpoint**: `POST /api/v1/commerce/payment/init`

**Request**:
```json
{
  "order_id": 123,
  "return_url": "myapp://payment/success",
  "cancel_url": "myapp://payment/cancel"
}
```

**Parameters**:

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `order_id` | integer | Yes | Drupal Commerce order ID |
| `return_url` | string (URI) | No | Custom return URL (deep link for apps) |
| `cancel_url` | string (URI) | No | Custom cancel URL |

**Response** (200 OK):
```json
{
  "success": true,
  "data": {
    "payment_url": "https://gateway.sandbox.konnect.network/pay?ref=abc123...",
    "payment_ref": "abc123def456ghi789jkl012",
    "expires_at": "2026-01-10T11:00:00Z"
  },
  "timestamp": "2026-01-10T10:00:00Z"
}
```

**Error Responses**:

| Status | Code | Message |
|--------|------|---------|
| 401 | UNAUTHORIZED | User not logged in |
| 404 | NOT_FOUND | Order not found |
| 422 | VALIDATION_ERROR | Invalid order_id or missing required fields |
| 500 | INTERNAL_ERROR | Konnect API error |

**Example** (cURL):
```bash
curl -X POST https://example.com/api/v1/commerce/payment/init \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -d '{"order_id": 123, "return_url": "myapp://success"}'
```

**Example** (JavaScript):
```javascript
const response = await fetch('/api/v1/commerce/payment/init', {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
    'Authorization': 'Bearer ' + token
  },
  body: JSON.stringify({
    order_id: 123,
    return_url: 'myapp://payment/success',
    cancel_url: 'myapp://payment/cancel'
  })
});

const data = await response.json();
if (data.success) {
  // Open payment_url in webview
  window.location.href = data.data.payment_url;
}
```

---

### 2. Get Payment Status

Check payment status. Useful for polling payment completion.

**Endpoint**: `GET /api/v1/commerce/payment/status/{payment_ref}`

**Parameters**:

| Field | Type | Description |
|-------|------|-------------|
| `payment_ref` | string (path) | Konnect payment reference (24 chars) |

**Response** (200 OK):
```json
{
  "success": true,
  "data": {
    "status": "completed",
    "order_id": 123,
    "amount": "285.410",
    "currency": "TND",
    "paid_at": "2026-01-10T10:05:00Z"
  },
  "timestamp": "2026-01-10T10:10:00Z"
}
```

**Status Values**:

| Status | Description |
|--------|-------------|
| `pending` | Payment initiated, awaiting user action |
| `completed` | Payment successful |
| `failed` | Payment failed (card declined, insufficient funds) |
| `cancelled` | User cancelled or payment expired |

**Error Responses**:

| Status | Code | Message |
|--------|------|---------|
| 404 | NOT_FOUND | Payment reference not found |

**Example** (cURL):
```bash
curl https://example.com/api/v1/commerce/payment/status/abc123def456ghi789jkl012 \
  -H "Authorization: Bearer YOUR_TOKEN"
```

**Example** (React Native):
```javascript
// Poll payment status every 3 seconds
const pollPaymentStatus = async (paymentRef) => {
  const interval = setInterval(async () => {
    const response = await fetch(
      `/api/v1/commerce/payment/status/${paymentRef}`,
      {
        headers: { 'Authorization': `Bearer ${token}` }
      }
    );
    
    const data = await response.json();
    
    if (data.data.status === 'completed') {
      clearInterval(interval);
      // Show success screen
      navigation.navigate('OrderComplete');
    } else if (data.data.status === 'failed') {
      clearInterval(interval);
      // Show error screen
      Alert.alert('Payment failed', 'Please try again');
    }
  }, 3000);
};
```

---

### 3. Get Payment Methods

Retrieve list of enabled payment methods.

**Endpoint**: `GET /api/v1/commerce/payment/methods`

**Response** (200 OK):
```json
{
  "success": true,
  "data": {
    "methods": [
      {
        "id": "wallet",
        "label": "Konnect Wallet",
        "enabled": true
      },
      {
        "id": "bank_card",
        "label": "Credit/Debit Card",
        "enabled": true
      },
      {
        "id": "e-DINAR",
        "label": "e-DINAR Card",
        "enabled": true
      }
    ]
  }
}
```

**Example** (cURL):
```bash
curl https://example.com/api/v1/commerce/payment/methods \
  -H "Authorization: Bearer YOUR_TOKEN"
```

---

## 🔄 Payment Flow (Mobile App)

### Standard Flow

```
1. User adds items to cart
   ↓
2. Proceeds to checkout
   ↓
3. App calls: POST /api/v1/commerce/payment/init
   ↓
4. App receives payment_url
   ↓
5. App opens payment_url in webview
   ↓
6. User completes payment on Konnect gateway
   ↓
7. Konnect redirects to return_url (deep link)
   ↓
8. App calls: GET /api/v1/commerce/payment/status/{ref}
   ↓
9. If status = "completed" → Show success screen
```

### With Polling (Alternative)

```
1-6. [Same as above]
   ↓
7. App polls GET /api/v1/commerce/payment/status/{ref}
   every 3 seconds
   ↓
8. When status changes to "completed" → Show success
```

---

## ⚠️ Error Handling

### Error Response Format

All error responses follow this structure:

```json
{
  "success": false,
  "error": {
    "code": "ERROR_CODE",
    "message": "Human-readable error message",
    "details": "Additional context (optional)"
  },
  "timestamp": "2026-01-10T10:00:00Z"
}
```

### Error Codes

| Code | HTTP Status | Description |
|------|-------------|-------------|
| `UNAUTHORIZED` | 401 | User not logged in or session expired |
| `FORBIDDEN` | 403 | User lacks permissions |
| `NOT_FOUND` | 404 | Resource not found |
| `VALIDATION_ERROR` | 422 | Invalid input data |
| `INTERNAL_ERROR` | 500 | Server or API error |

### Best Practices

```javascript
// Always handle errors
try {
  const response = await fetch('/api/v1/commerce/payment/init', { ... });
  const data = await response.json();
  
  if (!data.success) {
    // Handle API error
    console.error('API Error:', data.error.code, data.error.message);
    Alert.alert('Error', data.error.message);
    return;
  }
  
  // Success
  console.log('Payment URL:', data.data.payment_url);
} catch (error) {
  // Handle network error
  console.error('Network Error:', error);
  Alert.alert('Network Error', 'Please check your connection');
}
```

---

## 🔒 Security

### HTTPS Required

All API calls MUST use HTTPS in production.

### Rate Limiting

- **Default**: 100 requests/minute per user
- Exceeding limit returns HTTP 429 (Too Many Requests)

### CORS

API endpoints support CORS for web apps:

```http
Access-Control-Allow-Origin: *
Access-Control-Allow-Methods: GET, POST
Access-Control-Allow-Headers: Content-Type, Authorization
```

---

## 📊 Response Times

Expected response times (p95):

| Endpoint | Response Time |
|----------|---------------|
| `/init` | 2-5 seconds (calls Konnect API) |
| `/status/{ref}` | 1-3 seconds (calls Konnect API) |
| `/methods` | < 100ms (cached) |

---

## 🧪 Testing

### Sandbox Mode

Use Test mode in gateway configuration:

```http
POST /api/v1/commerce/payment/init
```

Returns sandbox payment URL:
```
https://gateway.sandbox.konnect.network/pay?ref=...
```

### Test Cards

Konnect provides test cards in Sandbox mode. See Konnect documentation.

---

## 📝 Changelog

### v2.0.0 (2026-01-10)

- Initial REST API release
- Endpoints: init, status, methods
- Mobile app support

---

## 🆘 Support

**API Issues**: fbennasr@convergent.tn  
**Documentation**: https://www.drupal.org/docs/contributed-modules/commerce-konnect

---

*commerce_konnect v2.0.0 - API Documentation*
