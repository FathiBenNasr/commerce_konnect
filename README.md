# commerce_konnect

**Français** · [English](README.en.md)

> Module Drupal Commerce qui encaisse les paiements par la passerelle tunisienne
> [Konnect](https://konnect.network/) : le client paie sur la page Konnect, puis la commande n'est
> validée que si le paiement correspond exactement à cette commande.

| | |
|---|---|
| Version | 3.2.0 |
| Drupal | 10.3, 11 ou 12 |
| Commerce | 3.2 ou plus |
| Licence | GPL-2.0-or-later |
| Dépôt de référence | `git.convergent.tn/fbennasr/commerce_konnect` (miroir : GitHub) |

## Fonctionnalités

- Passerelle de paiement **hors site** pour Drupal Commerce : le client est redirigé vers Konnect,
  puis ramené sur la boutique.
- **Contrôle du paiement contre la commande** : numéro de commande, montant exact en millimes,
  devise et portefeuille destinataire. Tout écart ou toute donnée manquante refuse le paiement
  (depuis la 3.2.0).
- **Notification de Konnect** (webhook) signée, horodatée, limitée en débit, puis revérifiée auprès
  de l'API Konnect avant de toucher à la commande.
- **API de paiement** pour les applications : lancer un paiement et lire son état, réservés au
  client propriétaire de la commande.
- Clé d'API rangée dans le module **Key**, jamais dans la configuration exportée.
- Interface traduite en arabe, en français et en anglais.

## Prérequis

- PHP 8.2 ou plus.
- Drupal 10.3, 11 ou 12, avec Commerce et Commerce Payment 3.2 ou plus.
- Le module [Key](https://www.drupal.org/project/key) 1.17 ou plus.
- Un compte marchand Konnect : identifiant de portefeuille et clé d'API (mode test et mode réel).
- Une boutique servie en **HTTPS** : Konnect doit pouvoir joindre l'adresse de notification.

La branche `1.1.x` (Drupal 9.4 à 11, Commerce 2.x) reste publiée mais n'est plus maintenue.

## Installation

Sur drupal.org, seule la branche 1.x est publiée à ce jour (1.1.9) : `composer require
drupal/commerce_konnect` installe donc l'ancienne version. Pour la 3.2.0 :

```bash
composer require drupal/key:^1.17
cd web/modules/contrib
git clone --branch v3.2.0 https://github.com/FathiBenNasr/commerce_konnect.git
drush en commerce_konnect
drush cr
```

Le détail est dans [docs/ADMINISTRATION.md](docs/ADMINISTRATION.md).

## Configuration

1. Créer dans **Key** deux clés : `konnect_api_key` (la clé d'API Konnect) et `konnect_webhook_secret`
   (le secret qui signe les notifications ; sans lui, toute notification est refusée).
2. **Commerce → Configuration → Paiement → Passerelles de paiement → Ajouter**, choisir **Konnect**.
3. Renseigner l'identifiant de portefeuille, l'**adresse publique HTTPS** de la boutique (elle sert
   à construire les adresses de retour et de notification, jamais l'en-tête `Host`) et le mode
   (test ou réel).
4. Déclarer chez Konnect l'adresse de notification `https://<boutique>/konnect/webhook`.

## Utilisation

Le client choisit Konnect au moment de payer et règle sur la page Konnect. Au retour, et à la
notification de Konnect, le module redemande l'état du paiement à l'API et ne valide la commande
que si tout correspond. Une application peut aussi passer par l'API :

| Méthode | Chemin | Accès |
|---|---|---|
| `POST` | `/api/v1/commerce/payment/init` | client connecté, propriétaire de la commande, jeton CSRF |
| `GET` | `/api/v1/commerce/payment/status/{payment_ref}` | client connecté, propriétaire |
| `GET` | `/api/v1/commerce/payment/methods` | permission « access content » |

Le format des requêtes est décrit dans [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md).

## Architecture

Le module ajoute un greffon de passerelle Commerce, trois contrôleurs (retour et annulation,
notification, API) et quatre services (client de l'API Konnect, validation, références de
paiement, journal de sécurité). Les schémas sont dans [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Sécurité

Les points d'entrée, les données traitées et les menaces prises en compte sont décrits dans
[docs/SECURITE.md](docs/SECURITE.md). La 3.2.0 corrige deux failles réelles des versions
précédentes (montant et commande non comparés, API ouverte aux visiteurs anonymes) : voir
[CHANGELOG.md](CHANGELOG.md). Pour signaler une vulnérabilité : [SECURITY.md](SECURITY.md).

## Tests

```bash
php tests/run.php
```

Le lanceur autonome exécute les tests unitaires sans installation de Drupal (22 tests au
4 décembre 2026). Avec les dépendances de développement installées par Composer,
`./vendor/bin/phpunit` lance les mêmes tests. **Aucun essai de bout en bout contre l'environnement
de test Konnect n'est automatisé** : faites un paiement en mode test avant de passer en réel.

## Dépannage

- **La passerelle n'apparaît pas** : vérifier que Commerce Payment et Key sont activés, puis `drush cr`.
- **Les commandes ne se valident pas** : vérifier que l'adresse de notification est joignable depuis
  Internet en HTTPS et que l'adresse publique configurée est la bonne ; le journal Drupal
  (`drush watchdog:show --type=commerce_konnect_security`) dit pourquoi un paiement a été refusé.
- **« Data mismatch » dans le journal** : le paiement ne correspond pas à la commande (montant,
  devise ou portefeuille) ; c'est voulu, la commande n'est pas validée.

Plus de cas dans [docs/ADMINISTRATION.md](docs/ADMINISTRATION.md#dépannage).

## Documentation

| Document | Objet |
|---|---|
| [docs/ADMINISTRATION.md](docs/ADMINISTRATION.md) | Installer, configurer, exploiter, mettre à jour, dépanner |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Composants et parcours d'un paiement |
| [docs/SECURITE.md](docs/SECURITE.md) | Points d'entrée, données, menaces |
| [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md) | API REST (en anglais) |
| [UPGRADE.md](UPGRADE.md) | Passage des versions précédentes (en anglais) |

## Historique

Voir [CHANGELOG.md](CHANGELOG.md).

## Licence

GPL-2.0-or-later, comme Drupal : voir [LICENSE.txt](LICENSE.txt).

## Auteur

Convergent Cloud Computing — <contact@convergent.tn>
