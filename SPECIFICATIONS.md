# commerce_konnect - PHASE 0 : SPÉCIFICATIONS ABSTRAITES

**Version** : 2.0.0  
**Auteur** : CONVERGENT CLOUD COMPUTING  
**Date** : 2026-01-10  
**Drupal** : 11.x  
**Drupal Commerce** : 2.36+  
**PHP** : 8.1+

---

## 📋 VUE D'ENSEMBLE

### Objectif

Module Drupal Commerce générique permettant l'intégration de la passerelle de paiement **Konnect** (Tunisia).

**Caractéristiques** :
- ✅ Générique (réutilisable par tout site Drupal Commerce)
- ✅ Aucune dépendance projet GTH
- ✅ Open-source ready (Drupal.org)
- ✅ Production-grade (sécurité maximale)
- ✅ Multi-devise (TND, EUR, USD)

### Scope

**Inclus** :
- Payment gateway plugin Drupal Commerce
- Client API Konnect (v2.0)
- Validation webhooks sécurisée
- Interface administration
- REST API endpoints (pour apps mobiles)
- Tests complets (90%+ coverage)
- Documentation Drupal.org

**Exclus** :
- Logique métier GTH spécifique
- Intégration Odoo (module séparé)
- e-Factura Tunisia (module séparé)
- Contenus/configurations site-specific

---

## 🏗️ ARCHITECTURE MODULE

### Structure Fichiers

```
commerce_konnect/
├── README.md
├── CHANGELOG.md
├── LICENSE.txt
├── composer.json
├── commerce_konnect.info.yml
├── commerce_konnect.services.yml
├── commerce_konnect.routing.yml
├── commerce_konnect.module
├── commerce_konnect.permissions.yml
│
├── config/
│   ├── schema/
│   │   └── commerce_konnect.schema.yml
│   └── install/
│       └── commerce_payment.commerce_payment_gateway.konnect.yml
│
├── src/
│   ├── Plugin/
│   │   └── Commerce/
│   │       └── PaymentGateway/
│   │           └── Konnect.php
│   │
│   ├── PluginForm/
│   │   ├── KonnectOffsiteForm.php
│   │   └── KonnectConfigurationForm.php
│   │
│   ├── Controller/
│   │   ├── KonnectWebhookController.php
│   │   ├── KonnectReturnController.php
│   │   └── KonnectApiController.php (REST API)
│   │
│   ├── Service/
│   │   ├── KonnectApiClient.php
│   │   ├── SecurityValidator.php
│   │   └── PaymentReferenceGenerator.php
│   │
│   └── Exception/
│       └── KonnectApiException.php
│
├── tests/
│   └── src/
│       ├── Unit/
│       │   ├── KonnectApiClientTest.php
│       │   ├── SecurityValidatorTest.php
│       │   └── PaymentReferenceGeneratorTest.php
│       │
│       ├── Kernel/
│       │   └── KonnectPaymentGatewayTest.php
│       │
│       └── Functional/
│           ├── KonnectPaymentFlowTest.php
│           └── KonnectWebhookTest.php
│
└── docs/
    ├── API_DOCUMENTATION.md
    ├── SECURITY.md
    ├── INTEGRATION_GUIDE.md
    └── images/
        └── konnect-flow-diagram.png
```

---

## 🔐 EXIGENCES SÉCURITÉ

### Niveau Sécurité : MAXIMUM

**Conformité** :
- OWASP Top 10 (2021)
- PCI DSS recommendations
- Drupal Security standards

### Règles Critiques

1. **JAMAIS faire confiance webhook seul**
   ```
   Webhook reçu → TOUJOURS appeler API Konnect getPaymentDetails()
   → Vérifier montant, order_id, status
   → Seulement alors valider paiement
   ```

2. **Validation stricte webhooks**
   - Vérifier signature (si disponible)
   - Valider IP source (whitelist Konnect)
   - Rate limiting (max 10/min par order_id)
   - Idempotence (éviter double-traitement)

3. **Protection données sensibles**
   - JAMAIS logger API keys
   - JAMAIS logger numéros carte (PAN)
   - Logs sanitisés (masquer données sensibles)

4. **Input validation**
   - Tous inputs validés (types, formats, ranges)
   - Prepared statements SQL (protection injection)
   - Output escaping (protection XSS)

---

## 🌐 API KONNECT - RÉFÉRENCE

### Endpoints Utilisés

**Base URL** :
- Production : `https://api.konnect.network`
- Sandbox : `https://api.sandbox.konnect.network`

**Version API** : 2.0

### 1. Initialize Payment

**Endpoint** : `POST /api/v2/payments/init-payment`

**Request** :
```json
{
  "receiverWalletId": "6137ad140c181c5eb44a7f88",
  "token": "TND",
  "amount": 285410,
  "type": "immediate",
  "description": "Subscription Standard - Monthly",
  "acceptedPaymentMethods": ["wallet", "bank_card", "e-DINAR"],
  "lifespan": 60,
  "checkoutForm": true,
  "addPaymentFeesToAmount": true,
  "firstName": "John",
  "lastName": "Doe",
  "phoneNumber": "+21612345678",
  "email": "john.doe@example.com",
  "orderId": "2026-001",
  "webhook": "https://example.com/konnect/webhook",
  "silentWebhook": true,
  "successUrl": "https://example.com/checkout/complete",
  "failUrl": "https://example.com/checkout/cancel"
}
```

**Response** :
```json
{
  "payUrl": "https://gateway.konnect.network/pay?payment_ref=6392d70408ac861bcea30337",
  "paymentRef": "6392d70408ac861bcea30337"
}
```

### 2. Get Payment Details

**Endpoint** : `GET /api/v2/payments/{paymentRef}`

**Response** :
```json
{
  "payment": {
    "paymentRef": "6392d70408ac861bcea30337",
    "orderId": "2026-001",
    "amount": 285410,
    "token": "TND",
    "status": "completed",
    "createdAt": "2026-01-09T14:25:00Z",
    "paidAt": "2026-01-09T14:30:00Z"
  }
}
```

**Statuts possibles** :
- `pending` : En attente paiement
- `completed` : Paiement réussi
- `failed` : Paiement échoué
- `cancelled` : Annulé par utilisateur

### 3. Webhook (Konnect → Site)

**Endpoint** : `POST https://yoursite.com/konnect/webhook`

**Payload** :
```json
{
  "paymentRef": "6392d70408ac861bcea30337",
  "orderId": "2026-001",
  "amount": 285410,
  "status": "completed"
}
```

**⚠️ CRITIQUE** : Ne JAMAIS faire confiance webhook seul. Toujours appeler `GET /payments/{ref}`.

---

## 📊 BUSINESS RULES

### Montants

**CRITIQUE** : Konnect utilise **millimes** (1 TND = 1000 millimes)

```
Prix utilisateur : 285.410 TND
Envoi Konnect   : 285410 (× 1000)
```

**Algorithme** :
```php
$amount_millimes = (int) round($amount_decimal * 1000);
// 285.410 → 285410
```

### Devises Supportées

- `TND` : Dinar Tunisien (millimes)
- `EUR` : Euro (centimes × 10, car 1 EUR = 1000 millimes virtuellement)
- `USD` : Dollar US (centimes × 10)

**Conversion** :
```
100.50 EUR → 100500 (× 1000)
50.25 USD → 50250 (× 1000)
```

### Méthodes Paiement

**Acceptées** :
- `wallet` : Portefeuille Konnect
- `bank_card` : Carte bancaire (Visa, Mastercard)
- `e-DINAR` : e-DINAR (carte prépayée Poste Tunisienne)

**Configuration** : Administrables via UI Drupal

### Frais Paiement

**Option** : `addPaymentFeesToAmount`

- `true` : Frais ajoutés au montant (utilisateur paie frais)
- `false` : Frais déduits du montant (marchand paie frais)

**Défaut** : `true` (recommandé)

### Timeout Paiement

**Lifespan** : Durée validité lien paiement (minutes)

- **Défaut** : 60 minutes
- **Minimum** : 10 minutes
- **Maximum** : 1440 minutes (24h)

**Après expiration** : Paiement automatiquement annulé

---

## 🔄 WORKFLOWS

### Workflow 1 : Paiement Réussi (Normal)

```
1. Utilisateur clique "Payer"
   ↓
2. Drupal appelle initPayment() API Konnect
   ↓
3. Konnect retourne payUrl + paymentRef
   ↓
4. Drupal redirige vers payUrl (passerelle Konnect)
   ↓
5. Utilisateur paie (carte/wallet/e-DINAR)
   ↓
6. Konnect envoie webhook → Drupal
   ↓
7. Drupal appelle getPaymentDetails(paymentRef) [VALIDATION]
   ↓
8. Si status = completed ET montant correct:
   → Marquer payment completed
   → Marquer order completed
   → Envoyer confirmation email
   ↓
9. Konnect redirige → successUrl
   ↓
10. Drupal affiche "Paiement réussi"
```

### Workflow 2 : Webhook Invalide (Attaque)

```
1. Attaquant envoie webhook forgé:
   POST /konnect/webhook
   { "paymentRef": "FAKE123", "status": "completed" }
   ↓
2. Drupal reçoit webhook
   ↓
3. Drupal appelle getPaymentDetails("FAKE123")
   ↓
4. Konnect retourne 404 Not Found
   ↓
5. Drupal rejette webhook
   → Logger tentative (security.log)
   → Retourne 400 Bad Request
   ↓
6. Paiement PAS validé (attaque bloquée ✅)
```

### Workflow 3 : Paiement Échoué

```
1-4. [Même que Workflow 1]
   ↓
5. Utilisateur annule OU paiement échoue
   ↓
6. Konnect envoie webhook status="failed"
   ↓
7. Drupal appelle getPaymentDetails() [VALIDATION]
   ↓
8. Si status = failed:
   → Marquer payment failed
   → Order reste pending
   ↓
9. Konnect redirige → failUrl
   ↓
10. Drupal affiche "Paiement échoué, réessayez"
```

### Workflow 4 : Timeout (Pas de Webhook)

```
1-4. [Même que Workflow 1]
   ↓
5. Utilisateur ferme fenêtre (pas de paiement)
   ↓
6. 60 minutes passent (lifespan)
   ↓
7. Konnect expire paiement (aucun webhook envoyé)
   ↓
8. Cron Drupal (toutes les heures):
   → Vérifie payments "pending" > 2h
   → Appelle getPaymentDetails() pour chaque
   → Si status = cancelled → Marquer payment cancelled
```

---

## 🛠️ SERVICES DRUPAL

### 1. commerce_konnect.api_client

**Service** : `KonnectApiClient`

**Responsabilité** : Communication avec API Konnect

**Méthodes** :

#### initPayment()
```php
public function initPayment(
  OrderInterface $order,
  array $options = []
): array
```

**Params** :
- `$order` : Commande Drupal Commerce
- `$options` : Options additionnelles (return_url, cancel_url)

**Returns** :
```php
[
  'payUrl' => 'https://gateway.konnect.network/pay?ref=xxx',
  'paymentRef' => 'xxx'
]
```

**Throws** :
- `KonnectApiException` : Si erreur API (timeout, 500, etc.)

**Algorithm** :
1. Extraire billing profile de l'order
2. Calculer montant total en millimes
3. Générer orderId unique
4. Construire payload API
5. Appeler POST /api/v2/payments/init-payment
6. Parser réponse
7. Retourner payUrl + paymentRef

---

#### getPaymentDetails()
```php
public function getPaymentDetails(string $payment_ref): array
```

**Params** :
- `$payment_ref` : Référence paiement Konnect (24 caractères)

**Returns** :
```php
[
  'paymentRef' => 'xxx',
  'orderId' => '2026-001',
  'amount' => 285410,
  'token' => 'TND',
  'status' => 'completed',
  'paidAt' => '2026-01-09T14:30:00Z'
]
```

**Throws** :
- `KonnectApiException` : Si paymentRef invalide ou API erreur

**Algorithm** :
1. Valider format payment_ref (24 caractères alphanumériques)
2. Appeler GET /api/v2/payments/{payment_ref}
3. Parser réponse
4. Retourner détails

---

### 2. commerce_konnect.security_validator

**Service** : `SecurityValidator`

**Responsabilité** : Validation sécurité webhooks et paiements

**Méthodes** :

#### validateWebhook()
```php
public function validateWebhook(
  array $webhook_data,
  OrderInterface $order
): bool
```

**Params** :
- `$webhook_data` : Données webhook reçues
- `$order` : Commande associée

**Returns** : `TRUE` si valide, `FALSE` sinon

**Algorithm** :
1. Appeler getPaymentDetails($webhook_data['paymentRef'])
2. Vérifier orderId correspond order->getOrderNumber()
3. Vérifier amount correspond order->getTotalPrice() (en millimes)
4. Vérifier status cohérent
5. Vérifier pas déjà traité (duplicate check)
6. Retourner TRUE si tout OK

**WHY** : Protection contre :
- Webhook forgé (paymentRef invalide)
- Order ID switching attack
- Amount tampering
- Replay attack (double paiement)

---

#### isPaymentDuplicate()
```php
public function isPaymentDuplicate(
  string $payment_ref,
  int $order_id
): bool
```

**Params** :
- `$payment_ref` : Référence paiement
- `$order_id` : ID commande

**Returns** : `TRUE` si déjà traité, `FALSE` sinon

**Algorithm** :
1. Query database : `SELECT * FROM commerce_payment WHERE remote_id = $payment_ref`
2. Si trouvé → retourner TRUE (duplicate)
3. Sinon → retourner FALSE

**WHY** : Éviter double-charging si webhook reçu 2×

---

### 3. commerce_konnect.payment_reference_generator

**Service** : `PaymentReferenceGenerator`

**Responsabilité** : Génération références paiement uniques

**Méthodes** :

#### generate()
```php
public function generate(
  OrderInterface $order,
  string $konnect_ref
): string
```

**Params** :
- `$order` : Commande Drupal
- `$konnect_ref` : Référence retournée par Konnect

**Returns** : `"GTH-KONNECT-2026-001-6392d70408ac861bcea30337"`

**Format** : `GTH-KONNECT-{order_number}-{konnect_ref}`

**Algorithm** :
1. Extraire order_number : `$order->getOrderNumber()`
2. Construire : `"GTH-KONNECT-" . $order_number . "-" . $konnect_ref`
3. Retourner

**WHY** :
- Traçabilité (lien order ↔ paiement Konnect)
- Réconciliation bancaire facilitée
- Support client (recherche rapide)

---

## 🎨 PLUGIN DRUPAL COMMERCE

### Konnect Payment Gateway

**Class** : `Drupal\commerce_konnect\Plugin\Commerce\PaymentGateway\Konnect`

**Annotation** :
```php
/**
 * Provides Konnect payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "konnect",
 *   label = "Konnect",
 *   display_label = "Konnect (Wallet, Cards, e-DINAR)",
 *   modes = {
 *     "test" = "Sandbox",
 *     "live" = "Production"
 *   },
 *   forms = {
 *     "offsite-payment" = "Drupal\commerce_konnect\PluginForm\KonnectOffsiteForm",
 *   },
 *   payment_type = "payment_default",
 *   requires_billing_information = TRUE,
 * )
 */
```

**Configuration** :
- API Key (wallet ID)
- Mode (test/live)
- Accepted payment methods (wallet, cards, e-DINAR)
- Add fees to amount (true/false)
- Payment lifespan (minutes)

**Méthodes** :

#### onReturn()
```php
public function onReturn(
  OrderInterface $order,
  Request $request
): void
```

**Params** :
- `$order` : Commande
- `$request` : HTTP request (retour depuis Konnect)

**Algorithm** :
1. Extraire payment_ref depuis URL query
2. Vérifier payment_ref valide
3. Charger payment entity associé
4. Si payment déjà completed → skip (idempotence)
5. Appeler SecurityValidator->validateWebhook()
6. Si valide → Marquer payment completed
7. Rediriger checkout complete

---

#### onNotify()
```php
public function onNotify(Request $request): Response
```

**Params** :
- `$request` : Webhook request de Konnect

**Returns** : HTTP Response (200 OK ou 400 Bad Request)

**Algorithm** :
1. Parser JSON body
2. Valider structure (paymentRef, orderId, status présents)
3. Charger order depuis orderId
4. Si order inexistant → 400 Bad Request
5. Charger payment entity
6. Si payment déjà completed → 200 OK (idempotence)
7. Appeler SecurityValidator->validateWebhook()
8. Si invalide → 400 Bad Request + log security warning
9. Si valide :
   - Marquer payment completed/failed selon status
   - Déclencher order state transition
   - 200 OK

**WHY** : Webhook handler principal, sécurité maximale

---

## 🌐 REST API (Mobile Apps)

### Endpoints

#### POST /api/v1/commerce/payment/init

**Purpose** : Initialiser paiement (apps mobiles)

**Request** :
```json
{
  "order_id": 123,
  "return_url": "myapp://payment/success",
  "cancel_url": "myapp://payment/cancel"
}
```

**Response** :
```json
{
  "success": true,
  "data": {
    "payment_url": "https://gateway.konnect.network/pay?ref=xxx",
    "payment_ref": "xxx",
    "expires_at": "2026-01-09T15:30:00Z"
  },
  "timestamp": "2026-01-09T14:30:00Z"
}
```

**Errors** :
- 401 : Non authentifié
- 404 : Order inexistant
- 422 : Validation échouée

---

#### GET /api/v1/commerce/payment/status/{payment_ref}

**Purpose** : Vérifier statut paiement (polling apps)

**Response** :
```json
{
  "success": true,
  "data": {
    "status": "completed",
    "order_id": 123,
    "amount": "285.410",
    "currency": "TND",
    "paid_at": "2026-01-09T14:30:00Z"
  },
  "timestamp": "2026-01-09T14:35:00Z"
}
```

**Statuts** :
- `pending` : En attente
- `completed` : Payé
- `failed` : Échoué
- `cancelled` : Annulé

---

#### GET /api/v1/commerce/payment/methods

**Purpose** : Liste méthodes paiement disponibles

**Response** :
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

---

## 🧪 TESTS - SPÉCIFICATIONS

### Couverture Requise

**Minimum** : 90% code coverage  
**Cible** : 95%+

### Tests Unitaires

**KonnectApiClientTest** :
- `testInitPaymentSuccess()` : Init payment successful
- `testInitPaymentApiError()` : API returns 500
- `testInitPaymentTimeout()` : Timeout after 10s
- `testGetPaymentDetailsSuccess()` : Get details valid ref
- `testGetPaymentDetailsInvalidRef()` : Invalid ref returns 404
- `testAmountConversionTND()` : 285.410 TND → 285410
- `testAmountConversionEUR()` : 100.50 EUR → 100500

**SecurityValidatorTest** :
- `testValidateWebhookSuccess()` : Valid webhook accepted
- `testValidateWebhookInvalidRef()` : Fake ref rejected
- `testValidateWebhookAmountTampering()` : Amount mismatch rejected
- `testValidateWebhookOrderIdSwitch()` : Order ID switch rejected
- `testIsPaymentDuplicateTrue()` : Duplicate detected
- `testIsPaymentDuplicateFalse()` : Not duplicate

**PaymentReferenceGeneratorTest** :
- `testGenerateFormat()` : GTH-KONNECT-{order}-{ref}
- `testGenerateUniqueness()` : Each call unique

### Tests Fonctionnels

**KonnectPaymentFlowTest** :
- `testCompletePaymentFlow()` : End-to-end success
- `testFailedPaymentFlow()` : Payment fails
- `testCancelledPaymentFlow()` : User cancels
- `testExpiredPaymentFlow()` : Payment expires

**KonnectWebhookTest** :
- `testWebhookValidProcessing()` : Valid webhook processed
- `testWebhookInvalidRejected()` : Invalid webhook rejected
- `testWebhookDuplicateIdempotent()` : Duplicate webhook ignored
- `testWebhookRateLimiting()` : Rate limit enforced

### Tests Sécurité

**Security Attack Scenarios** :
- `testWebhookForgeryBlocked()` : Forged webhook blocked
- `testOrderIdSwitchBlocked()` : Order ID switch attack blocked
- `testAmountTamperingBlocked()` : Amount tampering blocked
- `testReplayAttackBlocked()` : Replay attack blocked
- `testSQLInjectionBlocked()` : SQL injection attempts blocked

---

## 📚 DOCUMENTATION REQUISE

### 1. README.md

**Sections** :
- Installation (composer, drush)
- Configuration (admin UI)
- Usage (checkout flow)
- Troubleshooting (common issues)
- Contributing (guidelines)
- License (GPL-2.0+)

### 2. API_DOCUMENTATION.md

**Sections** :
- REST API endpoints (detailed)
- Request/Response examples
- Error codes
- Rate limiting
- Authentication

### 3. SECURITY.md

**Sections** :
- Security architecture
- Webhook validation process
- Attack mitigations
- Reporting vulnerabilities
- Security checklist

### 4. INTEGRATION_GUIDE.md

**Sections** :
- Getting API credentials (Konnect)
- Module setup step-by-step
- Testing (sandbox mode)
- Going live (production)
- Monitoring payments

### 5. CHANGELOG.md

**Format** : Keep a Changelog (https://keepachangelog.com/)

**Sections** :
- [Unreleased]
- [2.0.0] - 2026-01-10
  - Added: Initial release

---

## 🎯 CRITÈRES SUCCÈS PHASE 0

- [ ] Architecture complète définie
- [ ] Business rules exhaustives documentées
- [ ] Workflows détaillés (diagrammes séquence)
- [ ] Services Drupal spécifiés (signatures, algorithmes)
- [ ] Sécurité maximale (règles critiques)
- [ ] Tests specs complètes (90%+ coverage)
- [ ] Documentation outline complète
- [ ] Aucun code généré (specs uniquement)

---

*Phase 0 Spécifications - commerce_konnect v2.0.0*
*Prochaine étape : Phase 0.5 (Skeletons)*
