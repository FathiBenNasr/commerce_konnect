# Architecture — commerce_konnect

## Vue d'ensemble

```mermaid
flowchart LR
  client([Client]) -->|paiement| boutique[Drupal Commerce]
  boutique -->|redirection| konnect[(Konnect)]
  konnect -->|retour du client| retour[KonnectReturnController]
  konnect -->|notification signée| webhook[KonnectWebhookController]
  appli([Application]) -->|API REST| api[KonnectApiController]
  subgraph Module commerce_konnect
    plugin[Passerelle Konnect<br/>greffon Commerce]
    retour
    webhook
    api
    clientapi[KonnectApiClient]
    valid[SecurityValidator]
    ref[PaymentReferenceGenerator]
    journal[SecurityLoggerService]
  end
  plugin --> clientapi
  retour --> valid
  webhook --> valid
  api --> clientapi
  valid --> clientapi
  clientapi -->|HTTPS, clé d'API| konnect
  valid --> journal
  webhook --> journal
  cles[(Module Key :<br/>konnect_api_key,<br/>konnect_webhook_secret)] --> clientapi
  cles --> valid
```

| Composant | Rôle |
|---|---|
| `Plugin/Commerce/PaymentGateway/Konnect` | La passerelle hors site : réglages, redirection, `onReturn`, `onNotify`. |
| `KonnectReturnController` | Retour et annulation du client (`/konnect/return/{order}`, `/konnect/cancel/{order}`), réservés à qui peut voir la commande. |
| `KonnectWebhookController` | Notification de Konnect (`POST /konnect/webhook`) : débit, signature, horodatage, revérification. |
| `KonnectApiController` | API REST : lancer un paiement, lire son état, lister les moyens de paiement. |
| `KonnectApiClient` | Appels HTTPS à l'API Konnect ; lit la clé d'API dans Key. |
| `SecurityValidator` | Signature HMAC-SHA256, fraîcheur, doublons, et `verifyPaymentMatchesOrder()`. |
| `PaymentReferenceGenerator` | Référence de paiement liée au numéro de commande. |
| `SecurityLoggerService` | Journal `commerce_konnect_security`. |

## Parcours d'un paiement

```mermaid
sequenceDiagram
  actor C as Client
  participant D as Drupal Commerce
  participant M as commerce_konnect
  participant K as Konnect
  C->>D: valide son panier, choisit Konnect
  D->>M: formulaire hors site
  M->>K: initPayment (montant en millimes, portefeuille, adresses de retour)
  K-->>M: payUrl, paymentRef
  M-->>C: redirection vers la page Konnect
  C->>K: paie
  par Retour du client
    K-->>C: redirection vers /konnect/return/{commande}
    C->>M: GET /konnect/return/{commande}
  and Notification
    K->>M: POST /konnect/webhook (signé)
    M->>M: débit, signature, horodatage
  end
  M->>K: getPaymentDetails(paymentRef)
  K-->>M: état, montant, devise, portefeuille, commande
  M->>M: verifyPaymentMatchesOrder()
  alt tout correspond
    M->>D: paiement enregistré, commande validée
  else écart ou donnée manquante
    M->>M: refus journalisé, commande inchangée
  end
```

La commande n'est jamais validée sur la seule foi de la notification ou du retour : l'état du
paiement est toujours redemandé à l'API Konnect, puis comparé à la commande.

## Données

Le module ne crée aucune table : il s'appuie sur les entités de Commerce (commande, paiement,
passerelle). Les clés vivent dans le module Key, hors de la configuration exportée.
