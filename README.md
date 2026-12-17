[![GitHub license](https://img.shields.io/github/license/denzaiyy/hardwarehouse-sf)](https://github.com/DenZaiyy/hardwarehouse-sf/blob/main/LICENSE)
[![GitHub latest commit](https://badgen.net/github/last-commit/DenZaiyy/hardwarehouse-sf)](https://gitHub.com/DenZaiyy/hardwarehouse-sf/commit/main/)
[![Website hardwarehouse.fr](https://img.shields.io/website-up-down-green-red/http/hardwarehouse.fr)](https://hardwarehouse.fr/)
![GitHub Actions Workflow Status](https://img.shields.io/github/actions/workflow/status/DenZaiyy/hardwarehouse-sf/ci-main.yml?label=deploy)
![GitHub Created At](https://img.shields.io/github/created-at/denzaiyy/hardwarehouse-sf)

# HardWareHouse, la boutique

Boutique en ligne de composants PC : catalogue, configurateur de PC, panier, tunnel de commande, paiement, espace
client, factures et administration des commandes. HardWareHouse est un projet réalisé pour le titre professionnel
Concepteur Développeur d'Applications : aucune commande n'est expédiée et les paiements sont en mode test.

La boutique est l'une des deux applications du projet. Elle consomme l'API du catalogue
([hardwarehouse-api](https://github.com/DenZaiyy/hardwarehouse-api), Next.js), qui gère les produits, catégories,
marques, stocks et remises, ainsi que leur back-office.

## Documentation

- [CHOIX_TECHNIQUE.md](CHOIX_TECHNIQUE.md) : pourquoi chaque choix technique (architecture, sécurité, cache, tests,
  hébergement).
- [DEPLOYMENT.md](DEPLOYMENT.md) : intégration continue, préproduction et production.
- [INFRASTRUCTURE.md](INFRASTRUCTURE.md) : Cloudflare, TLS et pare-feu du serveur.
- [.github/workflows/README.md](.github/workflows/README.md) : les workflows GitHub Actions.

## Fonctionnalités

- **Catalogue** : listes par catégorie avec filtres (marque, prix, caractéristiques), fiches produit avec avis des
  acheteurs, recherche instantanée.
- **Configurateur de PC** : seuls les composants compatibles avec les choix déjà faits sont proposés. La configuration
  se sauvegarde dans l'espace client et s'ajoute au panier.
- **Commande** : panier, tunnel en quatre étapes (identité, adresse, livraison, paiement), commande possible sans
  compte, paiement par Stripe Checkout (carte ou PayPal), facture PDF et e-mail de confirmation.
- **Espace client** : profil, adresses, commandes et factures, configurations, mot de passe, suppression du
  compte (commandes et factures conservées sans lien avec lui, refusée pendant une commande en cours ou pendant le
  délai de rétractation d'une commande livrée).
- **Mesure du parcours d'achat** : événements e-commerce de Google Analytics 4 (vues, panier, tunnel, achat), envoyés
  seulement après l'accord du visiteur, sans donnée personnelle.
- **Suivi des commandes** : une commande payée passe en préparation, puis expédiée avec son numéro de suivi, puis
  livrée, depuis sa fiche dans l'administration. Le client suit les étapes sur sa page et reçoit un e-mail à
  l'expédition et à la livraison.
- **Rétractation et remboursement** : rétractation en ligne pour tout client, avec accusé de réception par e-mail,
  remboursement Stripe depuis l'administration, avoir numéroté en PDF et retour du stock dans l'API.
- **Newsletter** : inscription depuis le pied de page, avec double confirmation par Brevo et page de confirmation.
  Les e-mails de la boutique partent par l'API de Brevo.
- **Administration** (EasyAdmin) : commandes, clients, transporteurs, factures et avis.
- **Langues** : français et anglais.

## Stack

- PHP 8.4, Symfony 8.1, Twig
- Doctrine ORM 3.6 et Doctrine Migrations, PostgreSQL 16
- AssetMapper, Tailwind CSS 4 (`symfonycasts/tailwind-bundle`, sans Node.js)
- Symfony UX : Turbo, Stimulus, Live Components, Icons, Dropzone
- EasyAdmin 5, Stripe (`stripe/stripe-php`), Messenger, Mailer, dompdf, reCAPTCHA v3, PrestaSitemap
- PHPUnit 12, PHPStan (niveau max), Easy Coding Standard, Rector

## Prérequis

- PHP 8.4 avec les extensions `ctype`, `iconv`, `intl`, `pdo_pgsql`, `dom` et `mbstring`
- Composer 2
- [Symfony CLI](https://symfony.com/download), pour le serveur local en HTTPS
- Docker et Docker Compose, pour PostgreSQL et Mailpit
- L'API du catalogue lancée en local ([hardwarehouse-api](https://github.com/DenZaiyy/hardwarehouse-api)) : sans
  elle, le catalogue reste vide
- [Stripe CLI](https://docs.stripe.com/stripe-cli), facultative, pour recevoir les webhooks de paiement en local

## Installation

```bash
git clone https://github.com/DenZaiyy/hardwarehouse-sf.git
cd hardwarehouse-sf
make install                # dépendances Composer
composer githooks:install   # hooks Git du projet (.githooks)
make up                     # PostgreSQL 16 et Mailpit (Docker Compose)
```

Créer ensuite le fichier `.env.local` (voir [Configuration](#configuration)), puis :

```bash
make migrate   # schéma de la base
make tw        # Tailwind en mode watch, dans un terminal à part
make dev       # serveur local : https://127.0.0.1:8000
```

## Configuration

Le fichier `.env` versionné contient les valeurs par défaut. Les secrets et les valeurs propres à un poste vont
dans `.env.local`, jamais versionné. En local, avec Docker Compose :

- `DATABASE_URL` : `postgresql://app:!ChangeMe!@127.0.0.1:5432/app?serverVersion=16&charset=utf8`, les identifiants
  par défaut de `compose.yaml`.
- `MAILER_DSN` : `smtp://localhost:1025`, le serveur SMTP de Mailpit.
- `API_BASE_URL` : `http://localhost:3000/api/v1/`, l'API du catalogue lancée en local, barre finale comprise.

| Variable | Rôle |
|---|---|
| `APP_SECRET` | Secret de Symfony (signatures, jetons CSRF) |
| `DEFAULT_URI` | Adresse publique de la boutique, pour les URL générées hors d'une requête HTTP (console, worker, sitemap) |
| `DATABASE_URL` | Base PostgreSQL |
| `API_BASE_URL` | Adresse de l'API du catalogue, terminée par une barre oblique |
| `SHOP_API_TOKEN` | Jeton partagé avec l'API pour les sorties de stock (même valeur des deux côtés) |
| `MESSENGER_TRANSPORT_DSN` | Transport des messages asynchrones (sorties de stock) |
| `MAILER_DSN` | Transport des e-mails |
| `FROM_EMAIL` | Adresse d'expédition, l'expéditeur validé dans Brevo en production (`noreply@hardwarehouse.fr`) |
| `BREVO_API_KEY` | Clé API de Brevo : newsletter, et `MAILER_DSN` en production. Vide, l'inscription à la newsletter répond qu'elle est indisponible |
| `ADMIN_EMAIL` | Boîte qui reçoit les messages de contact et les notifications |
| `STRIPE_SECRET_KEY` | Clé secrète Stripe (clé de test) |
| `STRIPE_WEBHOOK_SECRET` | Secret de signature des webhooks Stripe |
| `RECAPTCHA3_KEY`, `RECAPTCHA3_SECRET` | Clés reCAPTCHA v3 (inscription et contact) |
| `INVOICE_SELLER_NAME`, `INVOICE_SELLER_ADDRESS`, `INVOICE_SELLER_SIRET`, `INVOICE_SELLER_VAT_NUMBER`, `INVOICE_NOTICE` | Facultatives : identité du vendeur sur les factures (valeurs fictives par défaut) |
| `SITE_INDEXABLE` | Facultative : `1` autorise l'indexation par les moteurs de recherche (`0` par défaut) |

La configuration des serveurs de préproduction et de production est décrite dans [DEPLOYMENT.md](DEPLOYMENT.md).

## En développement

- **Mailpit** affiche les e-mails envoyés par la boutique : <http://localhost:8025>.
- **Worker Messenger** : les sorties de stock partent après le paiement, par un message asynchrone.

  ```bash
  php bin/console messenger:consume async -vv
  ```

- **Webhooks Stripe** : Stripe ne peut pas joindre `127.0.0.1`, la CLI Stripe relaie les événements. Le secret
  qu'elle affiche (`stripe listen --print-secret`) va dans `STRIPE_WEBHOOK_SECRET`, dans `.env.dev`.

  ```bash
  stripe listen --events checkout.session.completed,checkout.session.expired,payment_intent.succeeded,payment_intent.payment_failed,payment_intent.canceled,charge.refunded,charge.dispute.created --forward-to https://127.0.0.1:8000/webhook/stripe
  ```

- **Compte administrateur** : créer un compte sur `/fr/inscription`, puis lui donner le rôle de super-administrateur,
  qui comprend celui d'administrateur. L'administration est sur `/fr/admin`.

  ```bash
  php bin/console dbal:run-sql "UPDATE \"user\" SET roles = '[\"ROLE_SUPER_ADMIN\"]' WHERE email = 'votre-adresse@example.com'"
  ```

- Paiement de test : carte `4242 4242 4242 4242`, une date d'expiration future et n'importe quel code.

## Commandes

`make help` liste toutes les commandes. Les plus utiles :

| Commande | Effet |
|---|---|
| `make up`, `make down` | Démarre ou arrête PostgreSQL et Mailpit |
| `make dev`, `make stop` | Démarre ou arrête le serveur Symfony |
| `make tw` | Compile Tailwind en continu |
| `make cache` | Vide le cache |
| `make migration` | Génère une migration à partir des entités |
| `make migrate` | Applique les migrations |
| `make translate-FR`, `make translate-EN` | Extrait les nouvelles clés de traduction des gabarits et du code |
| `make quality` | Corrige le style, applique Rector, vérifie YAML, Twig et le conteneur, lance PHPStan |
| `make tests` | Lance la suite de tests |

## Tests et qualité

`make tests` recrée la base de test, joue toutes les migrations, charge les fixtures puis lance PHPUnit, avec un
rapport de couverture dans `coverage/`. Chaque test s'exécute dans une transaction annulée (DAMA Doctrine Test Bundle),
et l'API du catalogue y est simulée. Une fois la base de test créée, un fichier ou un test se lance seul :

```bash
php bin/phpunit --no-coverage tests/Controller/ContactControllerTest.php
```

Les hooks Git, installés par `composer githooks:install`, vérifient le code avant chaque commit (Easy Coding
Standard, Rector en simulation, PHPStan) et avant chaque push (`composer app:code-quality`, puis PHPUnit).
L'organisation des tests est détaillée dans [CHOIX_TECHNIQUE.md](CHOIX_TECHNIQUE.md).

## Architecture

```mermaid
flowchart LR
    V[Navigateur] --> B[Boutique Symfony]
    B --> P[(PostgreSQL)]
    B -->|lecture du catalogue| A[API du catalogue]
    B -->|paiement| S[Stripe Checkout]
    S -->|webhook signé| B
```

Les responsabilités se répartissent ainsi dans `src/` :

- `Controller/` : contrôleurs fins, regroupés par domaine (`Api`, `Page`, `Payment`, `User`, `Admin`, `Webhook`).
- `Components/` : Live Components du tunnel de commande et du configurateur.
- `Service/` : logique métier, dont `Checkout`, `Configurator`, `Catalog`, `Invoice`, `Payment`, `Pricing` et `Stock`.
  `ApiService` est le seul point d'accès à l'API du catalogue.
- `DTO/` : données reçues de l'API et états gardés en session.
- `Entity/`, `Repository/` : données de la boutique (clients, commandes, factures, paniers, configurations).
- `Security/` : Voters et vérification de l'adresse e-mail.
- `Message/`, `MessageHandler/`, `EventListener/`, `EventSubscriber/` : traitements asynchrones et réactions aux
  événements.

Les raisons de cette organisation sont dans [CHOIX_TECHNIQUE.md](CHOIX_TECHNIQUE.md).

## Base de données

En local, PostgreSQL 16 tourne dans Docker Compose (`make up`). Le schéma évolue uniquement par migrations : modifier
une entité, générer la migration avec `make migration`, la relire, puis l'appliquer avec `make migrate`. Une migration
déjà exécutée ne se modifie pas. En préproduction et en production, les migrations sont appliquées automatiquement à
chaque déploiement.

## Intégration continue et déploiement

Chaque poussée sur `dev` lance les tests, l'analyse de qualité et l'audit de sécurité des dépendances. Si tout passe,
le code est fusionné vers `test` et déployé en préproduction (`test.hardwarehouse.fr`), puis une pull request est
ouverte vers `main`. Sa fusion déploie en production, après une sauvegarde. Le détail est dans
[DEPLOYMENT.md](DEPLOYMENT.md).

## Licence

[MIT](LICENSE)
