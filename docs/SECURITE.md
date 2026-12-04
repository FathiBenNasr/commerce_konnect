# Sécurité — commerce_konnect

Référentiels : OWASP Top 10, ASVS niveau 2, RGPD et loi tunisienne 2004-63. Ce document dit ce que
le module protège et comment ; il ne vaut pas certification.

## Points d'entrée

| Point d'entrée | Authentification | Contrôles |
|---|---|---|
| `POST /konnect/webhook` | aucune session : **signature HMAC-SHA256** (`X-Konnect-Signature`, secret `konnect_webhook_secret` dans Key) | débit limité par adresse, horodatage de moins de 5 minutes (60 s d'avance tolérées), doublons refusés, état revérifié auprès de l'API Konnect |
| `GET /konnect/return/{commande}`, `/konnect/cancel/{commande}` | droit de voir la commande (`commerce_order.view`) | état redemandé à l'API, `verifyPaymentMatchesOrder()` |
| `POST /api/v1/commerce/payment/init` | client connecté, « access checkout », jeton CSRF en en-tête | propriété de la commande vérifiée ; la commande d'un autre répond comme une commande absente (404) ; adresses de retour du corps ignorées |
| `GET /api/v1/commerce/payment/status/{ref}` | client connecté, « access checkout » | propriété de la commande vérifiée |
| `GET /api/v1/commerce/payment/methods` | « access content » | lecture seule, aucune donnée de commande |
| Réglages de la passerelle | administrateur Commerce | adresse publique en HTTPS exigée |

Aucune adresse n'est construite à partir de l'en-tête `Host` : retours et notification partent de
l'adresse publique configurée.

## Données personnelles

Pour créer un paiement, le module transmet à Konnect le prénom, le nom, le téléphone et l'adresse
électronique de la commande, avec son montant et son numéro : c'est ce que la page de paiement
Konnect affiche et ce dont le prestataire de paiement a besoin. Le module ne stocke rien de plus
que Commerce (aucune table propre) et ne voit jamais les données de carte, saisies chez Konnect.

Le journal `commerce_konnect_security` garde les refus avec la référence de paiement, la commande
et l'adresse IP de l'appelant ; sa durée de conservation est celle du journal Drupal du site
(module dblog ou syslog), à régler par l'exploitant.

## Menaces prises en compte

| Menace | Parade |
|---|---|
| Paiement d'un petit montant présenté pour une grosse commande | montant exact en millimes, entier, comparé à la commande (corrigé en 3.2.0) |
| Paiement d'une autre commande, d'une autre devise ou vers un autre portefeuille | `verifyPaymentMatchesOrder()` compare commande, devise et portefeuille ; tout champ manquant refuse |
| Fausse notification | signature HMAC obligatoire, puis état relu à l'API Konnect : la notification seule ne valide rien |
| Rejeu d'une notification | horodatage de moins de 5 minutes, référence de paiement déjà traitée refusée |
| Paiement lancé pour la commande d'autrui | API réservée au propriétaire, jeton CSRF (corrigé en 3.2.0 : l'API était ouverte aux anonymes) |
| Empoisonnement de l'en-tête `Host` | adresses construites depuis la configuration |
| Fuite de la clé d'API | rangée dans Key, hors de la configuration exportée et des journaux |
| Inondation de la notification | limitation de débit par adresse IP (cache Drupal) |

## Limites connues

- La limitation de débit repose sur l'adresse IP vue par Drupal : derrière un mandataire inverse,
  configurer `reverse_proxy` dans `settings.php`, sinon toutes les requêtes semblent venir du
  mandataire.
- La signature des notifications suppose que le compte Konnect les signe avec le secret partagé :
  à vérifier avec Konnect lors de la mise en service. Sans notification acceptée, la commande est
  validée au retour du client.
- Aucun essai de bout en bout contre l'environnement de test Konnect n'est automatisé.
