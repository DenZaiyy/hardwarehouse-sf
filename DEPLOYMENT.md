# Guide de Déploiement CI/CD - HardwareHouse

Ce guide vous explique comment configurer le déploiement automatique complet de votre application Symfony sur votre VPS OVH via GitHub Actions.

> Pour la configuration réseau en production (Cloudflare, verrouillage de l'origine, pare-feu), voir [INFRASTRUCTURE.md](INFRASTRUCTURE.md).

## Pipeline de Déploiement

```mermaid
graph LR
    A[dev] -->|Push + CI| B[test]
    B -->|CI + Tests| P[Préproduction]
    P -->|Déploiement réussi| C[PR to main]
    C -->|Manual Merge| D[main]
    D -->|Auto Deploy| E[Production]
```

### Workflow Automatisé :
1. **`dev`** → Push → Quality + Audit + Tests → Auto-merge vers `test`
2. **`test`** → Re-tests → Déploiement en préproduction (`test.hardwarehouse.fr`, sauté tant que la variable `PREPROD_ENABLED` ne vaut pas `true`) → Création PR automatique vers `main`
3. **`main`** → Merge manuel → Triple validation → Déploiement production

## Prérequis

### Sur votre VPS OVH :
- **PHP 8.4+** avec extensions (ctype, iconv, json, mbstring, pdo_mysql)
- **Composer 2.x**
- **Git**
- **Nginx ou Apache**
- **MySQL/MariaDB** ou **PostgreSQL**
- **Accès SSH** configuré avec clés

### Sur GitHub :
- Repository avec branches `dev`, `test`, `main`
- Permissions Actions activées
- Secrets configurés (voir section dédiée)

## Configuration du Serveur

### 1. Structure recommandée
```bash
/var/www/hardwarehouse/              # Projet principal
~/backups/hardwarehouse/             # Sauvegardes avant mise en production (les 5 dernières)
├── deploy-20261105_143022/          # database.dump, files.tar.gz, commit.txt
├── deploy-20261106_091045/
```

Les chemins et l'utilisateur de ce guide (`/var/www/hardwarehouse`, `deploy`) sont des exemples. La CI lit le vrai
chemin dans le secret `PROJECT_PATH`. Sur le serveur actuel, le projet est dans le dossier personnel de
l'utilisateur de déploiement, `~/symfony` : les commandes de ce guide se lancent depuis ce dossier.

### 2. Utilisateur de déploiement
```bash
# Créer utilisateur deploy
sudo adduser deploy
sudo usermod -aG www-data deploy
sudo usermod -aG sudo deploy

# Configuration SSH
sudo -u deploy ssh-keygen -t rsa -b 4096 -C "deploy@hardwarehouse"
```

### 3. Permissions et propriétés
```bash
# Ownership
sudo chown -R deploy:www-data /var/www/hardwarehouse/

# Permissions Symfony
sudo chmod -R 775 /var/www/hardwarehouse/var/
sudo chmod -R 755 /var/www/hardwarehouse/public/
sudo chmod +x /var/www/hardwarehouse/bin/console
```

### 4. Configuration Nginx & SSL

> **Votre VPS dispose déjà de :**
> - Configuration Nginx optimisée pour votre domaine
> - Certificat SSL via Certbot (Let's Encrypt)
> - Renouvellement automatique HTTPS

> Le site étant proxifié par Cloudflare en production, la configuration Nginx réelle inclut aussi le module `real_ip` et l'Authenticated Origin Pulls (mTLS) — détaillés dans [INFRASTRUCTURE.md](INFRASTRUCTURE.md#5-restitution-de-lip-réelle-du-visiteur-real_ip). L'exemple ci-dessous ne couvre que la base Nginx/Certbot.

**Configuration recommandée pour le mode maintenance :**
```nginx
server {
    listen 443 ssl http2;
    server_name votre-domaine.com;

    # Certificats SSL (gérés par Certbot)
    ssl_certificate /etc/letsencrypt/live/votre-domaine.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/votre-domaine.com/privkey.pem;

    root /var/www/hardwarehouse/public;
    index index.php;

    # Mode maintenance pour déploiements zero-downtime
    if (-f /var/www/hardwarehouse/var/maintenance.flag) {
        return 503;
    }

    error_page 503 @maintenance;
    location @maintenance {
        rewrite ^(.*)$ /maintenance.html break;
    }

    # Configuration Symfony existante...
    location / {
        try_files $uri $uri/ /index.php$is_args$args;
    }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        internal;
    }
}

# Redirection HTTP vers HTTPS (probablement déjà configurée)
server {
    listen 80;
    server_name votre-domaine.com;
    return 301 https://$server_name$request_uri;
}
```

**Vérification SSL :**
```bash
# Statut du certificat
sudo certbot certificates

# Test renouvellement
sudo certbot renew --dry-run
```

### 5. Stripe : webhook de la production

Tant que la boutique reste un projet d'examen (bandeau de démonstration, aucun paiement réel), la production
utilise elle aussi les clés de l'**environnement de test** de Stripe, comme la préproduction. Les deux serveurs
partagent cet environnement, et chacun y a besoin de **sa propre destination** (Workbench > Webhooks), abonnée
aux événements traités par `StripeWebhookController` (liste de l'étape 6 de la [préproduction](#préproduction-testhardwarehousefr)) :

| Destination | URL | Secret reporté dans |
|---|---|---|
| `HWH-PROD` | `https://hardwarehouse.fr/webhook/stripe` | `STRIPE_WEBHOOK_SECRET` du `.env.local` de la production |
| `HWH-TEST` | `https://test.hardwarehouse.fr/webhook/stripe` | `STRIPE_WEBHOOK_SECRET` du `.env.local` de la préproduction |

Chaque destination a son propre secret `whsec_…`, créé avec elle : une destination recréée impose de reporter
son nouveau secret. Symfony relit `.env.local` à chaque requête, il n'y a rien à redémarrer.

Chaque destination reçoit tous les événements de l'environnement : la préproduction reçoit aussi ceux des
commandes de production, et inversement. Une commande inconnue du serveur est ignorée (réponse 200,
`Stripe event matches no order` dans le journal) : ce n'est pas une erreur.

**Sans destination de production, les commandes payées restent « En attente »** (incident du 1er décembre
2026) : seul le webhook signé confirme une commande, la page de succès ne prouve rien. Pour rattraper une
commande restée en attente, renvoyer depuis Stripe son événement `checkout.session.completed` (Workbench >
Événements > Renvoyer) : si elle est toujours « En attente », la commande est confirmée et son PaymentIntent
lui est rattaché (une commande annulée entre-temps reste annulée). Renvoyer ensuite
son `charge.refunded` si le paiement a été remboursé, car un remboursement ne retrouve la commande que par ce
PaymentIntent. Le traitement est idempotent : un événement renvoyé deux fois ne confirme pas deux fois.

Destination en erreur : ouvrir une tentative de livraison dans Workbench et lire sa réponse.

- `400 Invalid signature` : le `STRIPE_WEBHOOK_SECRET` du serveur n'est pas celui de la destination ;
- `401` : l'authentification HTTP de la préproduction intercepte le webhook (voir la `map` de l'étape 5) ;
- `403` avec une page Cloudflare : une règle de sécurité de Cloudflare bloque Stripe, à exempter pour
  `/webhook/stripe` ;
- `500` : lire le journal du jour, `var/log/prod-AAAA-MM-JJ.log`.

Au passage aux clés réelles (`sk_live_…`), créer la destination dans l'environnement de production de Stripe
et reporter son secret.

### 6. Brevo : e-mails et newsletter

La boutique envoie ses e-mails par l'API de Brevo (pont `symfony/brevo-mailer`) et inscrit à la newsletter par la double
confirmation de Brevo (liste 7, modèle 2, fixés dans `config/services.yaml`). Réglages faits une fois dans Brevo :
domaine authentifié (code Brevo, DKIM `brevo1` et `brevo2`, DMARC existant gardé), expéditeur `noreply@hardwarehouse.fr`,
clé API restreinte (Emails transactionnels et contact en écriture, rien d'autre).

Dans `/var/www/hardwarehouse/.env.local`, avec un éditeur (`nano`), jamais avec `echo >>` :

```bash
BREVO_API_KEY=xkeysib-...
MAILER_DSN=brevo+api://${BREVO_API_KEY}@default
```

- Sans `BREVO_API_KEY`, le formulaire s'affiche mais l'inscription répond que la newsletter est indisponible, sans erreur :
  c'est le cas voulu en préproduction, qui garde aussi `MAILER_DSN=null://null`.
- Au-delà de 50 e-mails de confirmation dans la journée, l'inscription répond aussi « indisponible » (journal `error`) :
  le quota quotidien de Brevo reste aux e-mails des commandes.
- Symfony relit `.env.local` à chaque requête, mais le worker Messenger garde l'ancien DSN : après la bascule,
  `sudo systemctl restart hardwarehouse-messenger`.
- Si le blocage des IP inconnues est actif dans Brevo (Sécurité, IP autorisées), y ajouter l'IP du VPS, l'IPv6 aussi s'il
  sort en IPv6 : sinon Brevo refuse les appels, même avec une clé valide.
- La clé expire le 17 décembre 2027, ou après 90 jours sans appel : sans aucun envoi pendant trois mois, en générer une
  nouvelle.
- Suivi des clics des e-mails transactionnels coupé dans Brevo (Réglages, Emails transactionnels) : les liens de
  réinitialisation du mot de passe et des commandes ne passent pas par un domaine de Brevo.

Mise en service, dans cet ordre : déployer le code, ajouter `BREVO_API_KEY`, s'inscrire avec sa propre adresse (e-mail
de confirmation, clic, page `/fr/newsletter/confirmee`, contact dans la liste 7), puis se réinscrire avec la même
adresse : le message doit rester le même, sans ligne d'erreur dans `var/log/`. Brevo ne documente pas ses réponses
d'erreur : cet essai valide le traitement d'une adresse déjà inscrite. Ensuite, basculer `MAILER_DSN`, redémarrer le
worker et vérifier un e-mail réel, par exemple une réinitialisation de mot de passe.

## Secrets GitHub Requis

Dans `Settings > Secrets and variables > Actions` :

### **Déploiement SSH**
```env
HOST=123.45.67.89                    # IP de votre VPS
USERNAME=deploy                      # Utilisateur SSH
PORT=22                              # Port SSH
SSH_PRIVATE_KEY=-----BEGIN OPENSSH... # Clé privée dédiée à GitHub Actions (ed25519, sans passphrase)
PROJECT_PATH=/var/www/hardwarehouse  # Chemin du projet
```

> Aucun mot de passe : celui de l'utilisateur SSH ouvre aussi `sudo`, il ne doit pas quitter le serveur. La clé sert
> aux seuls déploiements. Générée sans passphrase (`ssh-keygen -t ed25519 -N "" -f ~/.ssh/hardwarehouse-sf-deploy`),
> elle est autorisée pour l'utilisateur SSH avec l'option `restrict` (ni redirection de port, ni terminal, dont le
> script de déploiement n'a pas besoin), puis copiée dans le secret par
> `gh secret set SSH_PRIVATE_KEY < ~/.ssh/hardwarehouse-sf-deploy`. Pour la révoquer, il suffit de supprimer sa ligne
> dans `~/.ssh/authorized_keys` du serveur.

### **Base de données (Tests)**
> **Configuration PostgreSQL automatique**
> Les tests utilisent maintenant une configuration PostgreSQL intégrée sans secrets requis.

### **Préproduction** (environnement GitHub `preprod`)
```env
PREPROD_PROJECT_PATH=/var/www/hardwarehouse-test   # Chemin de la préproduction, distinct de PROJECT_PATH
```
> Si `HOST`, `USERNAME`, `PORT` et `SSH_PRIVATE_KEY` sont rattachés à l'environnement `prod`, les recopier aussi dans `preprod`.

### **Auto-merge dev→test**
```env
PAT_TOKEN=ghp_xxxxxxxxxxxx           # Personal Access Token GitHub
```
> **Créer PAT :** GitHub → Settings → Developer settings → Personal access tokens → Generate new token
> **Permissions :** `repo`, `workflow`, `write:packages`

## Workflows et Processus

### **ci-dev.yml** - Branche `dev`
**Déclenchement :** Push ou PR sur `dev`
```
Jobs:
├── quality     # ECS, Rector, PHPStan, Lint
├── audit       # Composer security audit
├── tests       # PHPUnit avec PostgreSQL
└── auto-merge  # Auto-merge vers test si succès
```

### **ci-test.yml** - Branche `test`
**Déclenchement :** Push sur `test`
```
Jobs:
├── quality      # Re-validation qualité
├── audit        # Re-audit sécurité
├── tests        # Re-tests complets
├── deploy-test  # Déploiement en préproduction (voir section dédiée), sauté sans PREPROD_ENABLED=true
└── create-pr    # PR vers main si les tests passent et que la préproduction est à jour ou sautée (créée, ou mise à jour si déjà ouverte)
```

### **ci-main.yml** - Branche `main`
**Déclenchement :** Push sur `main` (après merge PR)
```
Jobs:
├── quality          # Triple validation
├── audit            # Triple audit
├── tests            # Triple tests
└── deploy-production # Déploiement VPS
```

## Préproduction (`test.hardwarehouse.fr`)

La branche `test` est déployée sur une seconde instance du même VPS avant toute PR vers `main` : la PR
n'est créée que si ce déploiement réussit. La préproduction exécute le même `make prod` que la
production, dans son propre dossier, avec sa propre base et ses propres clés (Stripe en mode test,
aucun e-mail réel).

### Mise en place sur le serveur (une seule fois)

1. **DNS (Cloudflare)** : enregistrement `test` proxifié, comme le domaine principal et `api`.
2. **Code** :
   ```bash
   sudo -u deploy git clone <url-du-depot> /var/www/hardwarehouse-test
   cd /var/www/hardwarehouse-test && sudo -u deploy git checkout test
   ```
3. **Base PostgreSQL dédiée** :
   ```bash
   sudo -u postgres createuser --pwprompt hardwarehouse_test
   sudo -u postgres createdb --owner=hardwarehouse_test hardwarehouse_test
   ```
4. **`.env.local`** (jamais versionné) :
   ```env
   APP_ENV=prod
   APP_SECRET=<nouvelle valeur, différente de la production>
   DEFAULT_URI=https://test.hardwarehouse.fr
   DATABASE_URL="postgresql://hardwarehouse_test:<mot-de-passe>@127.0.0.1:5432/hardwarehouse_test?serverVersion=16&charset=utf8"
   API_BASE_URL=https://api.hardwarehouse.fr/api/v1/   # API de production ; barre finale requise
   SHOP_API_TOKEN=                             # vide : aucune sortie de stock sur l'API de production
   MAILER_DSN=null://null                      # aucun e-mail réel depuis la préproduction
   FROM_EMAIL=<identique à la production>
   ADMIN_EMAIL=<identique à la production>
   MESSENGER_TRANSPORT_DSN=<identique à la production>
   STRIPE_SECRET_KEY=sk_test_...               # clés de test uniquement
   STRIPE_WEBHOOK_SECRET=whsec_...             # secret du point de terminaison de test (étape 6)
   RECAPTCHA3_KEY=...                          # clé autorisant test.hardwarehouse.fr (étape 7)
   RECAPTCHA3_SECRET=...
   SYMFONY_TRUSTED_PROXIES=<identique à la production>
   ```
5. **Nginx** : dupliquer le bloc serveur de production en remplaçant `server_name` par
   `test.hardwarehouse.fr` (sans `www.` : le certificat universel de Cloudflare ne couvre qu'un niveau de
   sous-domaine), `root` par `/var/www/hardwarehouse-test/public` et le chemin du `maintenance.flag`, avec
   la même configuration Cloudflare (`real_ip`, Authenticated Origin Pulls, voir
   [INFRASTRUCTURE.md](INFRASTRUCTURE.md)). Le certificat Let's Encrypt de production ne couvre pas
   `test.hardwarehouse.fr`, et le mode Full (strict) de Cloudflare le refuserait (erreur 526) : utiliser un
   certificat d'origine Cloudflare (SSL/TLS > Origin Server, nom `test.hardwarehouse.fr`, valable 15 ans).
   Seul Cloudflare le reconnaît, ce qui suffit puisque l'origine n'accepte que Cloudflare ; il évite aussi
   la validation Let's Encrypt, que l'authentification et la redirection HTTPS gêneraient. En tête du
   fichier, hors du bloc `server` :
   ```nginx
   # Stripe doit pouvoir notifier les paiements sans authentification. La décision se prend sur l'URI
   # d'origine : un `auth_basic off` dans `location = /webhook/stripe` ne suffit pas, car `try_files`
   # renvoie la requête en interne vers /index.php, dont le bloc hérite de l'authentification (401).
   map $request_uri $hwh_preprod_auth {
       /webhook/stripe  off;
       default          "Préproduction HardWareHouse";
   }
   ```
   Puis, dans le bloc `server` :
   ```nginx
   # La préproduction ne doit pas être référencée
   add_header X-Robots-Tag "noindex, nofollow" always;

   # Accès réservé (fichier créé avec htpasswd), sauf pour le webhook Stripe
   auth_basic $hwh_preprod_auth;
   auth_basic_user_file /etc/nginx/.htpasswd-hardwarehouse-test;
   ```
   Contrôle : sans identifiants, `https://test.hardwarehouse.fr/` répond 401, et un `POST` sur
   `/webhook/stripe` répond 400 (signature absente), jamais 401.
6. **Stripe (environnement de test)** : dans Workbench, onglet **Webhooks**, ajouter une destination
   « endpoint de webhook » vers `https://test.hardwarehouse.fr/webhook/stripe`, avec les événements
   traités par `StripeWebhookController` (les mêmes qu'en production) : `checkout.session.completed`,
   `checkout.session.expired`, `payment_intent.succeeded`, `payment_intent.payment_failed`,
   `payment_intent.canceled`, `charge.refunded` et `charge.dispute.created`. Reporter ensuite son secret
   `whsec_…` dans `STRIPE_WEBHOOK_SECRET`. Ce secret appartient au point de terminaison : changer les clés
   API ne le modifie pas. La production, qui utilise aussi l'environnement de test, y a sa propre
   destination et son propre secret (voir [Stripe : webhook de la production](#5-stripe--webhook-de-la-production)).
   En local, Stripe ne peut pas joindre `127.0.0.1` : la CLI Stripe relaie
   les événements et affiche son secret (`stripe listen --print-secret`), à mettre dans `.env.dev`, le
   fichier local du développement, ignoré par Git et chargé après `.env.local` (`--skip-verify` si le
   certificat local de Symfony est refusé) :
   ```bash
   # Depuis la CLI 1.5x, les événements relayés doivent être nommés (ou --all-snapshot pour tous)
   stripe listen \
     --events checkout.session.completed,checkout.session.expired,payment_intent.succeeded,payment_intent.payment_failed,payment_intent.canceled,charge.refunded,charge.dispute.created \
     --forward-to https://127.0.0.1:8000/webhook/stripe
   ```
7. **reCAPTCHA** : ajouter `test.hardwarehouse.fr` aux domaines autorisés de la clé, ou créer une clé dédiée.
8. **GitHub** : créer l'environnement `preprod` (Settings > Environments) et ses secrets (voir
   [Secrets GitHub Requis](#secrets-github-requis)). Le job refuse de s'exécuter si
   `PREPROD_PROJECT_PATH` est vide ou identique à `PROJECT_PATH`. Créer enfin la variable de dépôt
   `PREPROD_ENABLED` avec la valeur `true` (Settings > Secrets and variables > Actions, onglet Variables) :
   tant qu'elle n'existe pas, le job de préproduction est sauté et la PR vers `main` est créée dès que les
   tests passent.
9. **Premier déploiement** : lancer `make prod` à la main dans le dossier (création de la base et
   migrations), puis vérifier le site avant de pousser sur `test`. Le job de la CI ne fait que mettre à
   jour un dépôt existant (`git fetch`, `git reset --hard origin/test`, `make prod`) : le clone, la base,
   le `.env.local` et les ACL de `var/` (voir [Worker Messenger](#worker-messenger-sorties-de-stock)) et de
   `public/uploads/` se font à la main, une fois. `public/uploads/images/` est ignoré par Git : sans lui,
   EasyAdmin et l'envoi d'avatar tentent de le créer sous `www-data`, qui n'a pas le droit d'écrire dans
   `public/` (erreur 500 sur le formulaire des transporteurs) :
   ```bash
   mkdir -p public/uploads/images/carriers
   sudo setfacl -dR -m u:www-data:rwX -m u:$(whoami):rwX public/uploads
   sudo setfacl -R -m u:www-data:rwX -m u:$(whoami):rwX public/uploads
   ```
   Écrire le `.env.local` à partir du modèle ci-dessus plutôt que copier celui de la production :
   une variable oubliée donne une erreur explicite, au lieu de pointer en silence vers la production.

### Limite connue

La préproduction lit l'API de production. Depuis que la boutique fait sortir du stock les articles
des commandes payées (`POST /api/v1/stock-exits`), une commande de test en préproduction décrémenterait
le stock réel : **laisser `SHOP_API_TOKEN` vide en préproduction**. Les sorties de stock y partent alors
dans la file des échecs avec un message explicite, jusqu'à ce qu'une API de préproduction existe. Il en va de même
pour les retours de stock des commandes remboursées (`POST /api/v1/stock-returns`).

Le configurateur (`/configurations/new`) interroge l'API avec ses filtres d'attributs (`attr`, `attrHas`, `attrMin`,
`attrMax`) et sa lecture groupée (`GET /products?ids=…&include=attributes`). Tant que l'API de production ne les a
pas reçus (runbook de l'API, `deploy/README.md`, section Schéma et attributs du configurateur), la préproduction
affiche à la place des listes le message d'indisponibilité du catalogue. L'API se déploie donc avant la boutique.

Les attributs à valeurs multiples (`MULTI_SELECT`, étapes 5 et 6 du même runbook) ne s'écrivent en base qu'après la
mise en production de cette boutique. Une version antérieure ne connaît pas ce type dans `App\Enum\AttributeType` :
la désérialisation de `GET /products/{slug}` échoue alors pour chaque produit qui en porte un (processeurs, boîtiers,
refroidissements). Entre les deux, le configurateur affiche des listes incomplètes, sans erreur.

## Processus de Déploiement Production

### **Phase 1 : Validation Locale**
- Checkout optimisé (`fetch-depth: 1`)
- Setup PHP 8.4 + Composer
- Cache Composer intelligent
- Validation `composer.json`
- Dry-run installation

### **Phase 2 : Déploiement SSH Optimisé**
```bash
# Sauvegarde avant toute modification (voir Sauvegardes et restauration, plus bas) : le script de la
# version à déployer, pris seul, le code qui tourne ne change pas encore. Un échec arrête le déploiement.
git fetch origin --prune
git checkout origin/main -- bin/backup-before-deploy.sh
sh bin/backup-before-deploy.sh "$HOME/backups/hardwarehouse"

# Mode maintenance temporaire
touch var/maintenance.flag

# Mise à jour code
git reset --hard origin/main

# Dépendances optimisées
composer install --no-dev --optimize-autoloader --classmap-authoritative

# Assets avec cache
php bin/console asset-map:compile
php bin/console importmap:install
php bin/console tailwind:build --minify

# Base de données
php bin/console doctrine:migrations:migrate --no-interaction --env=prod

# Cache Symfony optimisé : cache:clear le préchauffe à côté puis l'échange. Pas de --no-warmup suivi de
# cache:warmup : une requête servie entre les deux recrée des fichiers que le préchauffage ne peut plus écraser
php bin/console cache:clear --env=prod

# Permissions et services
sudo chown -R www-data:www-data var/ public/
sudo systemctl reload php8.4-fpm
sudo nginx -t && sudo systemctl reload nginx

# Fin mode maintenance
rm -f var/maintenance.flag

# Health check
php bin/console about --env=prod
```

## Optimisations Performance

### **Cache Strategy**
- Cache Composer partagé entre jobs
- Clés de cache spécialisées par workflow
- Restoration en cascade pour maximiser hits

### **Déploiement Optimizations**
- `--classmap-authoritative` Composer
- Cache Symfony pré-chauffé
- `--minify` Tailwind CSS
- Mode maintenance zero-downtime
- Concurrency control production

## Variables d'Environnement Serveur

Créez `/var/www/hardwarehouse/.env.local` :
```bash
# Production Environment
APP_ENV=prod
APP_SECRET=votre-secret-32-caracteres-aleatoires
DATABASE_URL="postgresql://user:password@127.0.0.1:5432/hardwarehouse_prod?serverVersion=16&charset=utf8"
MAILER_DSN=smtp://localhost:587
# Avec Brevo (section 6 de la configuration du serveur) : MAILER_DSN=brevo+api://${BREVO_API_KEY}@default
BREVO_API_KEY=...

# Sorties de stock : même valeur que la variable SHOP_API_TOKEN de l'API (openssl rand -hex 32)
SHOP_API_TOKEN=...

# Facultatif : identité du vendeur sur les factures (valeurs fictives par défaut, voir config/services.yaml)
# INVOICE_SELLER_NAME, INVOICE_SELLER_ADDRESS, INVOICE_SELLER_SIRET, INVOICE_SELLER_VAT_NUMBER, INVOICE_NOTICE

# Facultatif : indexation par les moteurs de recherche, coupée par défaut (projet d'examen, rien n'est vendu).
# 1 l'autorise (balise robots index, follow), sans redéploiement.
# SITE_INDEXABLE=0

# Cache & Performance
REDIS_URL=redis://localhost:6379
OPCACHE_ENABLE=1

# Monitoring
LOG_LEVEL=error
```

## Workflow de Développement

### **Développement Quotidien**
```bash
# 1. Travail sur dev
git checkout dev
git pull origin dev

# 2. Développement + commits
git add .
git commit -m "feat: nouvelle fonctionnalité"

# 3. Push → déclenchement CI automatique
git push origin dev
# → Quality check → Audit → Tests → Auto-merge vers test

# 4. Validation sur test
# → Tests sur environnement test → PR automatique vers main

# 5. Review et merge manuel
# GitHub Interface : Review PR test→main → Merge

# 6. Déploiement automatique
# → Triple validation → Déploiement production
```

### **Points de Contrôle**
- **Seule action manuelle :** Merge PR `test → main`
- **Triple sécurité :** Tests sur dev, test, et main
- **Protection :** Environment production avec review
- **Monitoring :** Logs à chaque étape

## Monitoring et Logs

### **GitHub Actions**
- Interface Actions pour tous les workflows
- Artifacts d'audit sécurité téléchargeables
- Métriques de performance par job

### **Serveur Production**
```bash
# Logs de déploiement
tail -f /var/log/syslog | grep deploy

# Logs Symfony : un fichier par jour (rotating_file, 10 jours), depuis le dossier du projet
tail -f var/log/prod-$(date +%F).log
grep -hE "CRITICAL|ERROR" var/log/prod-$(date +%F).log | tail -n 5   # dernières erreurs

# Logs Nginx
tail -f /var/log/nginx/access.log
tail -f /var/log/nginx/error.log

# Status services
systemctl status php8.4-fpm nginx mysql
```

### **Health Checks**
```bash
# Application Symfony
php bin/console about --env=prod

# Database connectivity
php bin/console doctrine:query:sql "SELECT 1"

# Cache status
ls -la var/cache/prod/

# Permissions
find var/ -not -writable -type d
```

## Dépannage Avancé

### **Sauvegardes et restauration**

Avant chaque mise en production, `ci-main.yml` lance `bin/backup-before-deploy.sh` avant de toucher au serveur.
Le script crée `~/backups/hardwarehouse/deploy-AAAAMMJJ_HHMMSS/`, lisible par le seul compte du déploiement :

- `database.dump` : la base PostgreSQL au format de `pg_restore`, prise avant les migrations
- `files.tar.gz` : `.env.local`, les factures (`var/invoices/`) et les images envoyées (`public/uploads/`)
- `commit.txt` : le commit qui était en production

Les identifiants de la base sont lus comme Symfony les lit (`DATABASE_URL`) et passés à `pg_dump` par
l'environnement, jamais en argument. Seules les 5 dernières sauvegardes `deploy-*` sont gardées. Les copies
complètes faites avant novembre 2026 (`backup-*`, plusieurs Go) ne sont pas touchées par le script : les supprimer
à la main une fois une première sauvegarde `deploy-*` vérifiée (`pg_restore --list database.dump`).

### **Échec de Déploiement**

Un échec avant `make prod` laisse le site tel quel : corriger la cause, puis relancer le job (GitHub Actions →
Re-run failed jobs). Un échec pendant `make prod` laisse le site en maintenance :

```bash
cd "$PROJECT_PATH"
BACKUP=$(ls -1d ~/backups/hardwarehouse/deploy-* | tail -n 1)

# Code précédent
git reset --hard "$(cat "$BACKUP/commit.txt")"

# Base d'avant les migrations, seulement si une migration a échoué ou abîmé des données :
# les commandes passées depuis la sauvegarde seraient perdues. Mot de passe : celui de DATABASE_URL
pg_restore --clean --if-exists --no-owner -h 127.0.0.1 -U UTILISATEUR_DE_LA_BASE -d hardwarehouse_prod "$BACKUP/database.dump"

make prod
rm -f var/maintenance.flag
```

`files.tar.gz` ne sert que si `.env.local`, des factures ou des images ont été perdus : `tar -xzf "$BACKUP/files.tar.gz"`
depuis le dossier du projet.

### **Problèmes Fréquents**

#### **Timeout SSH**
```yaml
# Dans ci-main.yml, ajustez :
timeout: 600s
```

#### **Permissions**
```bash
sudo chown -R www-data:www-data /var/www/hardwarehouse/var/
sudo chmod -R 775 /var/www/hardwarehouse/var/
```

#### **Cache Symfony Corrompu**
```bash
rm -rf var/cache/prod/
php bin/console cache:clear --env=prod
php bin/console cache:warmup --env=prod
```

#### **Assets Non Générés**
```bash
php bin/console asset-map:compile
php bin/console importmap:install
php bin/console tailwind:build --minify
```

## Métriques de Performance

### **Temps d'Exécution Moyens**
- **Quality Analysis :** ~2-3 min
- **Security Audit :** ~1-2 min
- **Tests Suite :** ~3-5 min
- **Production Deploy :** ~3-4 min
- **Total Pipeline :** ~10-15 min

### **Optimisations Actives**
- Cache hits Composer : ~80%
- Parallel job execution
- Incremental builds
- Selective cache invalidation

## Ressources Utiles

### **Documentation**
- [INFRASTRUCTURE.md](INFRASTRUCTURE.md) — Cloudflare, verrouillage de l'origine, pare-feu réseau
- [Symfony Deployment](https://symfony.com/doc/current/deployment.html)
- [GitHub Actions](https://docs.github.com/en/actions)
- [Composer Optimization](https://getcomposer.org/doc/articles/autoloader-optimization.md)

### **Support**
En cas de problème, vérifiez dans l'ordre :
1. Logs GitHub Actions
2. Logs serveur production
3. Logs application Symfony
4. Status services système

---

**Votre pipeline CI/CD est maintenant complètement automatisé et optimisé.**

## Worker Messenger (sorties de stock)

Quand une commande est payée, le webhook Stripe met en file un message `RecordOrderStockExit` (transport
`async`) : la réponse à Stripe n'attend pas l'API du catalogue. Un worker envoie ensuite les lignes de la
commande à `POST /api/v1/stock-exits`. **Sans worker, les messages restent dans `messenger_messages` et
le stock ne baisse jamais.** Un remboursement met de même en file un message `RecordOrderStockReturn`, que le worker
envoie à `POST /api/v1/stock-returns`.

Cette route de l'API se déploie **avant** la boutique qui l'appelle. Son index unique se crée avec elle : le job
`deploy-vps` de l'API (CircleCI) lance `prisma db push` sur la base de production avant chaque mise en service, et rien
n'est à lancer sur le VPS. Sans cet index, deux envois simultanés pourraient rendre deux fois le stock.

Créer le service avec l'éditeur de systemd, qui évite les pièges du copier-coller dans le shell (lignes
repliées, espaces ajoutés) :
```bash
sudo systemctl edit --force --full hardwarehouse-messenger.service
```
Contenu, en remplaçant `/chemin/du/projet` par le chemin **absolu** du projet sur le serveur (systemd ne
comprend pas `~`) ; un `\` doit être le dernier caractère de sa ligne :
```ini
[Unit]
Description=HardWareHouse worker Messenger
After=network.target postgresql.service

[Service]
User=www-data
WorkingDirectory=/chemin/du/projet
ExecStart=/usr/bin/php8.4 \
  /chemin/du/projet/bin/console \
  messenger:consume async \
  --time-limit=3600 \
  --memory-limit=128M --env=prod
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```
```bash
sudo systemd-analyze verify /etc/systemd/system/hardwarehouse-messenger.service   # rien = valide
systemctl show hardwarehouse-messenger -p ExecStart --no-pager                    # commande lancée
sudo systemctl enable --now hardwarehouse-messenger
systemctl status hardwarehouse-messenger --no-pager                              # active (running)
sudo journalctl -u hardwarehouse-messenger -n 50 --no-pager                      # sudo : groupe adm requis sinon
php bin/console messenger:stats --env=prod                                       # messages en attente
```
`www-data` (l'utilisateur de PHP-FPM) doit pouvoir lire le projet et écrire dans `var/`. En production,
le worker ne journalise que les erreurs ; `messenger:stats` montre la file.

`make prod` termine par `messenger:stop-workers` : le worker s'arrête proprement après son message en
cours et systemd le relance avec le nouveau code.

Ce signal passe par le cache de l'application (`var/share/prod/pools/app/`), qu'écrivent à la fois `www-data`
(PHP-FPM, worker) et l'utilisateur du déploiement. Avec les seuls propriétaires et droits Unix, un dossier
créé par `www-data` reste fermé à l'utilisateur du déploiement : la commande affiche alors
`Failed to save key "workers.restart_requested_timestamp" … Permission denied`, puis `[OK]` à tort, et le
worker garde l'ancien code jusqu'à sa relance horaire (`--time-limit=3600`). Donner les droits aux deux
utilisateurs par ACL, comme le recommande la documentation de Symfony, une fois, depuis le dossier du
projet et en tant qu'utilisateur du déploiement (paquet `acl` requis) :
```bash
sudo setfacl -dR -m u:www-data:rwX -m u:$(whoami):rwX var   # fichiers à venir
sudo setfacl -R -m u:www-data:rwX -m u:$(whoami):rwX var    # fichiers existants
php bin/console messenger:stop-workers --env=prod             # plus d'erreur : le worker redémarre
```

**Reprises et échecs.** Une API injoignable ou en erreur fait réessayer le message 3 fois, avec un délai
croissant ; il passe ensuite dans la file `failed`. Un refus n'est pas réessayé : un stock insuffisant
(409) envoie aussi une alerte à `ADMIN_EMAIL`, pour décider entre réassort et remboursement ; un jeton
refusé ou absent part directement dans la file `failed`. Après correction :
```bash
php bin/console messenger:failed:show --env=prod
php bin/console messenger:failed:retry --env=prod
```

**Côté API**, une seule fois : définir `SHOP_API_TOKEN` (même valeur que la boutique) dans
`~/hardwarehouse-api/shared/.env.local` sur le VPS, puis recharger l'API (`pm2 reload next-api`). L'index unique
qui rend la sortie idempotente est créé par `prisma db push`, que le déploiement de l'API lance à chaque mise en
production (`hardwarehouse-api/deploy/README.md`).

**Factures.** Les PDF sont rangés dans `var/invoices/prod/AAAA/`, hors de `public/` : ils sont servis
uniquement à leur titulaire par `/profile/orders/{référence}/invoice`. Ils font partie de la sauvegarde prise
avant chaque mise en production (voir Sauvegardes et restauration).
