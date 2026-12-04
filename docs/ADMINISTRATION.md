# Administration — commerce_konnect

**Français** · [English](ADMINISTRATION.en.md)

## Installation

Prérequis : PHP 8.2, Drupal 10.3, 11 ou 12, Commerce et Commerce Payment 3.2 ou plus, module Key
1.17 ou plus, boutique en HTTPS.

```bash
composer require drupal/key:^1.17
cd web/modules/contrib
git clone --branch v3.2.0 https://github.com/FathiBenNasr/commerce_konnect.git
drush en commerce_konnect
drush cr
drush pm:list --filter=commerce_konnect     # doit indiquer « Enabled »
```

Sur drupal.org, seule la 1.x est publiée à ce jour : `composer require drupal/commerce_konnect`
installerait la 1.1.9.

## Configuration

1. **Clés** (Configuration → Système → Clés) : créer `konnect_api_key` (clé d'API Konnect) et
   `konnect_webhook_secret` (secret des notifications). Préférer un fournisseur « fichier » ou
   « variable d'environnement » au stockage en base.
2. **Passerelle** (Commerce → Configuration → Paiement → Passerelles de paiement → Ajouter →
   Konnect) : identifiant de portefeuille, adresse publique HTTPS de la boutique, mode test.
3. **Chez Konnect** : déclarer l'adresse de notification `https://<boutique>/konnect/webhook`.
4. **Essai** : passer une commande en mode test, payer sur la page Konnect, vérifier que la
   commande est validée et que le journal ne montre aucun refus. Puis passer en mode réel.

Derrière un mandataire inverse, déclarer celui-ci dans `settings.php` (`reverse_proxy`,
`reverse_proxy_addresses`) pour que la limitation de débit voie la vraie adresse des appelants.

## Exploitation

- **Journaux** : `drush watchdog:show --type=commerce_konnect_security` (refus, écarts, débit) et
  `--type=commerce_konnect` (appels à l'API). Un « Data mismatch » ou un refus par
  `verifyPaymentMatchesOrder` signale un paiement qui ne correspond pas à sa commande : à examiner,
  jamais à « corriger » en validant la commande à la main sans avoir vérifié chez Konnect.
- **Supervision** : surveiller les réponses 4xx et 5xx sur `/konnect/webhook` dans le journal du
  serveur web ; une série de 403 indique une signature refusée (secret désaccordé).
- **Sauvegarde** : rien de propre au module. Les paiements sont des entités Commerce, sauvegardées
  avec la base ; les clés sont à sauvegarder là où leur fournisseur Key les range.
- **Rotation des clés** : changer la valeur dans Key puis chez Konnect ; aucune donnée n'est
  chiffrée avec ces clés, la rotation ne perd rien.

## Mise à jour

```bash
cd web/modules/contrib/commerce_konnect
git fetch --tags && git checkout v<version>
drush updatedb && drush cr
```

Depuis la 3.1 ou plus ancienne : la 3.2.0 exige l'adresse publique de la boutique dans les
réglages de la passerelle et la clé `konnect_api_key` dans Key ; voir [UPGRADE.md](../UPGRADE.md).

**Désinstallation** : retirer d'abord la passerelle Konnect de Commerce, puis
`drush pmu commerce_konnect`. Les paiements déjà enregistrés restent dans Commerce.

## Dépannage

| Symptôme | Cause probable | Vérification |
|---|---|---|
| Konnect absent de la liste des passerelles | Commerce Payment ou Key désactivé, cache | `drush pm:list`, `drush cr` |
| « Order missing email » à la création du paiement | commande sans adresse électronique | rendre l'adresse obligatoire au paiement |
| Notifications refusées en 403 | secret absent ou différent de celui de Konnect | clé `konnect_webhook_secret`, journal |
| Notifications refusées en 403 « expired » | horloge du serveur décalée | `timedatectl`, synchronisation NTP |
| Notifications en 429 | limitation de débit, souvent tout le trafic vu comme venant du mandataire | `reverse_proxy` dans `settings.php` |
| Commande non validée après paiement | écart montant, devise, portefeuille ou commande | journal `commerce_konnect_security` |
| Retour du client en 403 | le client n'a pas le droit de voir la commande (session perdue, autre navigateur) | il doit se reconnecter ; la notification valide la commande de son côté |
