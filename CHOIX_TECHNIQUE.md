# Choix techniques de HardWareHouse

Ce document justifie les choix de conception du projet HardWareHouse, comme on les expliquerait à un développeur qui
rejoint l'équipe. Les deux premières parties portent sur le projet entier : son découpage en deux applications, les
technologies, les bases de données et le paiement. La troisième répond aux questions qu'on se pose en arrivant sur le
projet (serveur web, Docker, authentification, e-mails, honeypot, tests, hébergement, cache). Les suivantes détaillent
la boutique Symfony, l'application de ce dépôt : architecture, échanges avec l'API du catalogue, données, sécurité et
qualité. Le document explique pourquoi chaque solution a été retenue, le code en montre le détail.

Le fonctionnement interne de l'API est documenté dans son dépôt (`hardwarehouse-api`, `README.md` et
`deploy/README.md`). L'infrastructure réseau (Cloudflare, TLS, pare-feu) est décrite dans
[INFRASTRUCTURE.md](INFRASTRUCTURE.md), la chaîne de déploiement de la boutique dans [DEPLOYMENT.md](DEPLOYMENT.md).

## 1. Deux applications, deux responsabilités

HardWareHouse repose sur deux applications versionnées séparément. Ce découpage répond d'abord à une exigence du
projet : concevoir une API, puis la consommer depuis une autre application. Il sépare aussi deux responsabilités qui
évoluent à des rythmes différents, la gestion du catalogue et la vente.

- **L'API du catalogue** (`hardwarehouse-api`, Next.js, MongoDB avec Prisma) gère les produits, catégories, marques,
  stocks et remises, ainsi que le back-office du catalogue.
- **La boutique** (ce dépôt, Symfony, PostgreSQL) gère tout ce qui concerne le client : vitrine, panier, tunnel de
  commande, paiement, espace client, factures et configurateur de PC.

La boutique lit le catalogue et n'y écrit qu'une seule chose : la sortie de stock d'une commande payée. Le catalogue
peut ainsi évoluer et être administré indépendamment, et une panne de l'API ne fait pas disparaître les commandes, les
comptes ni les factures, qui vivent dans la base de la boutique.

```mermaid
flowchart LR
    V[Navigateur] -->|HTTPS| B[Boutique Symfony]
    B -->|Doctrine| P[(PostgreSQL)]
    B -->|lecture HTTP| A[API du catalogue]
    B -->|session de paiement| S[Stripe Checkout]
    S -->|webhook signé| B
    B -->|message| W[Worker Messenger]
    W -->|sortie de stock, jeton| A
```

## 2. Pourquoi ces technologies

### Symfony pour la boutique

PHP occupe historiquement une place majeure dans l'e-commerce : PrestaShop, WooCommerce et Magento sont écrits en PHP,
Sylius et Shopware sont construits sur Symfony. Ce n'est pas une règle, des plateformes reposent sur Ruby, Java,
Python ou Node.js, mais une boutique en Symfony s'inscrit dans un écosystème éprouvé pour ce métier. Le choix s'appuie
aussi sur une stack maîtrisée, PHP et Symfony, ce qui réduit le risque technique du projet.

Symfony fournit en composants intégrés ce dont une boutique a besoin, et le projet s'en sert :

- **HttpClient** pour consommer l'API, avec des délais bornés et une API simulée dans les tests.
- **Messenger** pour la sortie de stock asynchrone.
- **Security** pour l'authentification et les autorisations, **Form** et **Validator** pour les saisies.
- **Doctrine** pour les données, avec des migrations versionnées.

Des bundles maintenus couvrent le reste : vérification d'e-mail, réinitialisation du mot de passe, back-office
EasyAdmin, reCAPTCHA, sitemap.

La maintenabilité tient à des garanties concrètes. Symfony promet la rétrocompatibilité entre versions mineures et
signale par des dépréciations ce qui changera à la version majeure suivante. Avec le typage de PHP 8.4, PHPStan au
niveau maximal et les conventions du framework (autowiring, attributs), le code reste lisible et vérifiable par un
autre développeur. Symfony 8.1 n'est pas une version à support long : le projet doit suivre les versions mineures, la
8.2 étant sortie en novembre 2026.

### Next.js pour l'API et son back-office

Next.js réunit dans un même projet l'interface d'administration du catalogue, en React, et les routes de l'API
(`app/api/v1`). Un framework d'API seul, comme Express ou NestJS, aurait demandé une seconde application pour
l'interface d'administration.

Le projet est en TypeScript de bout en bout. Prisma génère un client typé à partir du schéma, Zod valide les paramètres
des routes (un filtre mal formé répond 400), et les mêmes types servent à l'interface et à l'API. L'authentification du
back-office est confiée à Clerk : les routes d'écriture du back-office exigent un administrateur (`requireAdmin`), et la
sortie de stock un jeton réservé à la boutique (`requireShop`). L'API tourne sur
le même VPS que la boutique, servie par PM2 : chaque version est construite en intégration continue, puis basculée
après vérification de son état de santé.

### Deux bases de données, chacune à sa place

Le projet devait mettre en œuvre une base SQL et une base NoSQL. Plutôt que d'en placer une par principe, chacune
reçoit les données dont elle épouse la forme.

**MongoDB pour le catalogue.** Les caractéristiques d'un produit varient selon sa catégorie : le socket d'un
processeur, le format d'un boîtier, la puissance d'une alimentation. Une base orientée documents accepte ces structures
variables et gère nativement les listes (images, valeurs multiples d'un attribut), et son schéma évolue sans migration
lourde (`prisma db push`). Les attributs sont pourtant décrits à part, en entité-attribut-valeur, avec un code stable
pour chacun. C'est ce qui permet de filtrer par attribut quelle que soit la catégorie, ce dont les pages catégorie et
le configurateur ont besoin. Le document apporte la souplesse, les codes la cohérence.

**PostgreSQL pour les données des clients.** Commandes, paiements et factures sont des données relationnelles (un
client, ses commandes, leurs lignes, une facture) qui ne tolèrent aucune incohérence. PostgreSQL garantit l'intégrité
référentielle (clés étrangères, contraintes d'unicité) et les transactions, et la boutique s'en sert : numérotation
atomique des factures par `INSERT … ON CONFLICT`, suppression en cascade dans la base. Le volume de données n'est pas
l'argument décisif, d'autres bases le géreraient aussi. C'est l'intégrité qui l'est.

### Stripe Checkout pour le paiement

Avec Stripe Checkout, toute la page de paiement est hébergée par Stripe. La carte n'est jamais saisie sur le domaine de
la boutique et ne transite pas par ses serveurs, ce qui réduit au minimum son périmètre de conformité PCI DSS. Un
paiement intégré à la page, avec Stripe Elements, ne stockerait pas non plus la carte, mais la page de paiement serait
alors celle de la boutique : la sécurité de ses scripts deviendrait un enjeu de conformité.

Stripe prend aussi en charge l'authentification forte exigée par la DSP2 (3-D Secure) et propose PayPal sans
intégration supplémentaire. La boutique ne garde aucune donnée de carte, seulement le moyen de paiement choisi, et ne
confirme une commande qu'à réception d'un webhook dont elle a vérifié la signature.

## 3. Les questions de l'équipe

### Pourquoi Nginx, et pas Apache ?

Un seul VPS héberge les deux applications, et Nginx les sert toutes les deux : la boutique par FastCGI vers PHP-FPM
8.4, l'API par un proxy inverse vers le processus Node.js de Next.js. Apache le permettrait aussi, avec ses modules de
proxy, mais Nginx est conçu dès l'origine comme serveur web et proxy inverse à architecture événementielle, et couvre
ces deux rôles avec une configuration courte. Il porte aussi les protections liées à Cloudflare (restitution de l'IP
réelle du visiteur, Authenticated Origin Pulls), détaillées dans [INFRASTRUCTURE.md](INFRASTRUCTURE.md).

### Pourquoi Docker, et seulement en développement ?

En développement, Docker Compose fournit les services dont la boutique dépend, sans rien installer sur le poste :
PostgreSQL 16 (`compose.yaml`), la même version qu'en production, et Mailpit (`compose.override.yaml`). Chaque
développeur travaille ainsi sur la même base que la production. En production, la boutique n'est pas conteneurisée :
le VPS exécute directement Nginx, PHP-FPM et PostgreSQL, et l'intégration continue y déploie le code, migre la base et
réchauffe le cache ([DEPLOYMENT.md](DEPLOYMENT.md)).

### Pourquoi ce format d'authentification ?

La boutique est rendue côté serveur (Twig, Turbo) : l'authentification par formulaire, avec une session, est le format
naturel de Symfony Security pour ce cas. Le navigateur ne garde qu'un cookie de session, inaccessible au JavaScript
(`httponly`), limité aux requêtes du site (`samesite: lax`) et transmis en HTTPS seulement (`secure`). Un jeton JWT
stocké dans le navigateur n'apporterait rien ici, sinon une exposition aux failles XSS. Les protections qui
l'accompagnent (limitation des tentatives, vérification de l'e-mail, sessions fermées après un changement de mot de
passe) sont décrites dans la partie Sécurité.

Côté API, chaque usage a son format : une session Clerk pour les administrateurs du back-office, un jeton partagé pour
la sortie de stock, appel de serveur à serveur, et aucune authentification pour la lecture publique du catalogue.

### Pourquoi Mailpit, et pas Mailhog ?

En développement, Mailpit capture tous les e-mails envoyés par l'application et les affiche dans une interface web :
on vérifie un e-mail (contenu, pièces jointes, en-têtes) sans risque d'écrire à une vraie adresse. C'est le successeur
maintenu de Mailhog, dont le développement est arrêté, et le service que propose la recette Symfony de Mailer. En
test, le transport `null://null` n'envoie rien, et PHPUnit vérifie les e-mails produits. En production, les e-mails
partent par l'API de Brevo (question suivante), depuis `noreply@hardwarehouse.fr`, sur un domaine authentifié par DKIM.
L'adresse d'un visiteur, sur le formulaire de contact, n'est qu'une adresse de réponse.

### Pourquoi Brevo pour les e-mails et la newsletter ?

Brevo, sous-traitant français déjà cité dans la politique de confidentialité, envoie les e-mails de la boutique et gère
la newsletter, dans son offre gratuite (300 envois par jour). Les e-mails passent par le pont `symfony/brevo-mailer` en
mode API (`brevo+api://`) : seul `MAILER_DSN` change, `MailerService` reste tel quel, et l'appel HTTPS évite des
identifiants SMTP à part. La mise en service est décrite dans `DEPLOYMENT.md`.

La newsletter confie la double confirmation à Brevo. `NewsletterSubscriber` appelle
`POST /v3/contacts/doubleOptinConfirmation` (liste 7, modèle 2) : Brevo envoie l'e-mail de confirmation, garde la preuve
du consentement et n'ajoute le contact qu'après le clic, puis renvoie vers `/fr/newsletter/confirmee` (`/en/newsletter/confirmed`
en anglais). La boutique ne
garde donc aucune liste d'inscrits, et la liste vit là où partent les campagnes. Une double confirmation faite par la
boutique aurait demandé une table, des jetons et une synchronisation vers Brevo. Un formulaire hébergé par Brevo aurait
ajouté des scripts tiers, à concilier avec la CSP par nonce et le consentement.

Le formulaire du pied de page répond par le même message à toute adresse, que Brevo la connaisse déjà ou non (à
vérifier par l'essai de mise en service, Brevo ne documentant pas ses erreurs). Il porte un jeton CSRF, le même champ
piège `website` que l'inscription (rempli, la réponse reste la même, sans appel à Brevo), une mention qui renvoie à la
politique de confidentialité, et deux limites : 3 soumissions par heure et par adresse IP, et 50 e-mails de confirmation
par jour pour toute la boutique, pour garder le quota de Brevo aux e-mails des commandes. Sans clé, en préproduction, le
formulaire s'affiche mais l'inscription répond que la newsletter est indisponible.

### Et la connexion avec Google ?

La boutique ne propose pas de connexion par Google, donc aucun bundle OAuth. Un compte local suffit (adresse e-mail
vérifiée et mot de passe), et la commande en invité permet même d'acheter sans compte. Côté API, l'authentification du
back-office est confiée à Clerk.

### Pourquoi cette méthode pour le honeypot ?

Le formulaire d'inscription contient un champ `website` masqué (`display:none`) : invisible pour un humain, il est
rempli par les robots qui complètent tous les champs d'un formulaire. `HoneypotSubscriber` le contrôle après la
soumission et rejette l'inscription s'il est rempli. La méthode ne demande aucun effort à un humain, contrairement à un
captcha à résoudre. Un robot qui interprète le CSS peut l'éviter : c'est pourquoi elle s'ajoute au reCAPTCHA v3,
invisible lui aussi, et au limiteur de débit (5 inscriptions par heure).

### Comment les tests sont-ils structurés ?

Le dossier `tests/` reprend l'arborescence de `src/` : `Controller` pour les tests fonctionnels par requête HTTP,
`Service`, `DTO`, `Entity` et `Validator` pour les tests unitaires, `Components` pour les Live Components (tunnel,
configurateur), `MessageHandler` et `EventListener` pour les traitements déclenchés par des événements. Des dossiers
transverses vérifient ce qu'aucune classe ne porte seule : `Performance` (le nombre de requêtes d'une liste ne grandit
pas avec ses lignes), `SEO` (données structurées), `Templates` (CSP, jetons CSRF, cibles Turbo) et `Translation`
(catalogues). `Support` regroupe les traits qui créent les données de test, `Http` la simulation de l'API du catalogue.

Chaque test s'exécute dans une transaction annulée (DAMA Doctrine Test Bundle), sur une base recréée par les
migrations et chargée de fixtures (`make tests`) : les tests restent indépendants les uns des autres, et les
migrations sont vérifiées à chaque exécution.

### Pourquoi cette plateforme d'hébergement ?

Les deux applications tournent sur un même VPS OVH. Le projet a besoin d'un serveur qu'il maîtrise entièrement :
PHP-FPM, PostgreSQL, le worker Messenger des sorties de stock et le processus Node.js de l'API (PM2) doivent y tourner
en permanence, ce qu'un hébergement mutualisé ne permet pas. OVH héberge aussi la messagerie du domaine. Cloudflare,
placé devant le VPS, apporte la protection contre les dénis de service, le masquage de l'adresse du serveur et le CDN
des fichiers statiques ([INFRASTRUCTURE.md](INFRASTRUCTURE.md)).

### Qu'est-ce qui est mis en cache, et pourquoi ?

- **Les données de navigation de l'API** (catégories, marques, remise mise en avant), pendant 300 secondes. Elles
  changent rarement et figurent sur presque chaque page, dans le menu. Les prix, les stocks, les paniers et les
  commandes ne sont jamais mis en cache : ils doivent être exacts.
- **Les requêtes Doctrine compilées** en production : une requête DQL n'est pas réanalysée à chaque appel.
- **Le conteneur, les routes et les gabarits Twig compilés** par Symfony, réchauffés à chaque déploiement.
- **Les ressources (CSS, JavaScript, images)**, compilées par AssetMapper au déploiement, avec une empreinte dans leur
  nom : un fichier modifié change d'adresse, ce qui permet au navigateur et au CDN de les garder longtemps sans servir
  une version périmée.
- **Le sitemap**, généré en fichiers statiques au déploiement : un robot qui le lit ne déclenche aucun appel à l'API.

### Comment le parcours d'achat est-il mesuré ?

Les neuf événements e-commerce recommandés par Google (vue d'une liste et d'un produit, ajout et retrait du panier, vue
du panier, début de commande, livraison, paiement, achat) partent vers Google Analytics par Tag Manager, et seulement
après l'accord du visiteur pour la mesure d'audience. Le serveur les prépare à partir de ses propres données
(`EcommerceEventBuilder`) : montants hors taxes, TVA et port à part comme Google le demande, et aucune donnée
personnelle. Un événement qui suit une action (ajout au panier, transporteur choisi, paiement lancé) attend dans la
session (`EcommerceEventQueue`) et part une seule fois, sur la page suivante, avant ceux de la page. Le contrôleur
Stimulus `ecommerce` les pousse dans la couche de données. Les éléments qui les portent sont temporaires pour Turbo :
le bouton Retour, qui réaffiche la page depuis son cache, ne les rejoue pas.

Deux autres voies ont été écartées. Lire la page depuis Tag Manager demande `'unsafe-eval'` dans la CSP et casse au
moindre changement de gabarit. Les données structurées Schema.org de la fiche servent aux moteurs de recherche : elles
publient le prix TTC et n'existent que sur la fiche. Pour les ventes par marque et par catégorie, la ligne de commande
fige ces deux informations, comme le nom et le prix : un produit renommé ou déplacé dans le catalogue ne change pas une
vente passée.

### Pourquoi le site n'est-il pas indexé ?

La production envoie `noindex, nofollow` (variable d'environnement `SITE_INDEXABLE` à `false`), par choix. HardWareHouse
est un site d'examen : catalogue de démonstration, paiements en mode test, aucune livraison réelle. L'indexer exposerait
dans les moteurs de recherche une boutique qui n'en est pas une, sans les pages légales qu'impose un site marchand
(mentions légales, conditions générales de vente). Le référencement est pourtant prêt : titres et descriptions des pages,
URL canoniques, plan du site, données structurées Schema.org des fiches produits. Lighthouse le confirme, puisque son
seul audit de référencement en échec est cette balise `noindex`. Pour indexer le site, il faudra d'abord publier les
pages légales, puis passer `SITE_INDEXABLE` à `true`, et enfin déclarer le plan du site dans la Search Console.

## 4. Stack et versions

- **PHP 8.4** et **Symfony 8.1** (8.1.12 installée), avec Twig et les attributs PHP pour le routage, la sécurité et
  le mapping.
- **Doctrine ORM 3.6** et Doctrine Migrations sur **PostgreSQL 16**.
- **AssetMapper** et **Tailwind CSS 4** par `symfonycasts/tailwind-bundle` : les ressources passent par l'importmap de
  Symfony, sans chaîne Node à installer ni à maintenir côté boutique.
- **Symfony UX 2.36** : Turbo (navigation, cadres et flux pour les fenêtres modales), Stimulus, Live Components, Icons
  et Dropzone.
- **EasyAdmin 5.10** pour le back-office des données de la boutique (commandes, clients, transporteurs, factures). Le
  back-office du catalogue reste dans l'API.
- **Stripe** (`stripe/stripe-php` 19) pour le paiement, par Stripe Checkout.
- **Messenger** avec un transport Doctrine pour les traitements asynchrones, **Mailer** pour les e-mails, **dompdf**
  pour les factures en PDF.
- **reCAPTCHA v3** (`karser/karser-recaptcha3-bundle`), **PrestaSitemap**, et les bundles SymfonyCasts de vérification
  d'e-mail et de réinitialisation du mot de passe.

Symfony UX permet une interface interactive (tunnel en étapes, configurateur, fenêtres modales) sans framework
JavaScript séparé : le rendu reste côté serveur, l'état et les règles métier restent en PHP, là où ils sont testés.

## 5. Architecture de la boutique

L'architecture suit les conventions de Symfony, découpées par responsabilité plutôt que par couches théoriques.

- **Contrôleurs** fins, regroupés par domaine (`Controller/Api`, `Page`, `Payment`, `User`, `Admin`, `Webhook`) : ils
  lisent la requête, appellent un service et rendent une réponse.
- **Services** pour la logique métier, dont les gestionnaires (`*Manager`) du tunnel et du configurateur.
- **Live Components** (`Components/Checkout`, `Components/Configurator`) pour les interfaces à état.
- **DTO** pour les données de l'API et pour les états gardés en session.
- **Entités et dépôts Doctrine**, avec les requêtes spécifiques dans les dépôts.
- **Voters** pour les droits sur les ressources d'un client, **écouteurs** et **gestionnaires de messages** pour les
  réactions aux événements.

Il n'y a pas de couche `Domain/` séparée, ni d'interface pour chaque service : chaque service n'a qu'une
implémentation, et l'injection de dépendances suffit à les remplacer par des doubles dans les tests. Une abstraction de
plus n'apporterait ni découplage ni testabilité.

### Le tunnel de commande

Le tunnel est un seul Live Component, `CheckoutComponent`, qui révèle les étapes une à une sans recharger la page. Plutôt
qu'un contrôleur de commande monolithique, sa logique est répartie entre cinq gestionnaires :

- `CheckoutIdentityManager` : identification, connexion ou commande en invité, avec création de compte facultative.
- `CheckoutAddressManager` : adresses de livraison et de facturation.
- `CheckoutDeliveryManager` : choix du transporteur et frais de port.
- `CheckoutStateManager` : persistance de l'état du tunnel en session (DTO `CheckoutState`).
- `CheckoutFlowManager` : accès aux étapes. Chaque étape exige que les précédentes soient complétées, ce qui bloque
  aussi une action Live forgée qui sauterait directement au paiement.

### Le cycle de vie d'une commande

Une commande payée avance par trois étapes, préparer, expédier et livrer, puis peut être rétractée par le client et
remboursée. Ces transitions sont déclarées dans une machine à états du composant Workflow
(`config/packages/workflow.yaml`). Le statut reste l'enum `OrderStatus` de `Order` : le marking store
de Symfony 8.1 la lit et l'écrit directement, sans migration. Une liste de statuts modifiable à la main laissait marquer
Livrée une commande impayée. La machine à états refuse toute étape hors de son ordre, et
`php bin/console workflow:dump order --dump-format=mermaid` en tire le diagramme ci-dessous, où les transitions qui
partent de plusieurs statuts sont regroupées. Les flèches en pointillés
n'en font pas partie : le webhook Stripe (`StripePaymentEventHandler`) pose Confirmé et Annulé lui-même, et ce chemin
de paiement reste tel qu'il a été testé.

```mermaid
graph LR
    PENDING(["PENDING"])
    CONFIRMED(("CONFIRMED"))
    PROCESSING(("PROCESSING"))
    SHIPPED(("SHIPPED"))
    DELIVERED(("DELIVERED"))
    WITHDRAWAL_REQUESTED(("WITHDRAWAL_REQUESTED"))
    REFUNDED(("REFUNDED"))
    CANCELLED(("CANCELLED"))
    CONFIRMED -->|prepare| PROCESSING
    PROCESSING -->|ship| SHIPPED
    SHIPPED -->|deliver| DELIVERED
    CONFIRMED & PROCESSING & SHIPPED & DELIVERED -->|withdraw| WITHDRAWAL_REQUESTED
    CONFIRMED & PROCESSING & SHIPPED & DELIVERED & WITHDRAWAL_REQUESTED -->|refund| REFUNDED
    PENDING -.->|paiement réussi| CONFIRMED
    PENDING -.->|session expirée ou paiement annulé| CANCELLED
```

L'administration ne propose le remboursement que pour une commande payée pas encore partie et pour une rétractation.
Les autres départs de `refund` servent au webhook, qui reflète un remboursement total fait dans le tableau de bord de
Stripe.

- `OrderFulfillment` porte les trois opérations. Chacune applique la transition, enregistre, puis seulement envoie
  l'e-mail : le client n'est jamais prévenu d'une étape qui n'a pas été enregistrée. L'expédition crée une `Shipment`
  (transporteur, numéro de suivi, date), et la livraison la complète.
- Dans l'administration, la fiche d'une commande n'affiche que l'étape permise. Chaque étape ouvre une page avec un
  formulaire Symfony en POST, parce que le bouton POST d'EasyAdmin (`renderAsForm`) ne porte pas de jeton CSRF. Ce
  jeton est un jeton de session (`admin_order_transition`), pas le jeton sans état du site : l'administration ne charge
  pas le JavaScript de sa double soumission, et Symfony le refuse dès que la session l'a utilisée, par exemple après une
  connexion depuis la boutique. Une étape qui n'est plus permise (double clic, deux onglets) renvoie à la fiche avec un
  avertissement.
- Chaque étape verrouille la commande (`SELECT … FOR UPDATE`) et la relit avant de se décider, comme le webhook Stripe :
  un remboursement arrivé pendant l'étape n'est jamais écrasé.
- Le client suit les étapes sur la page de sa commande, et reçoit un e-mail à l'expédition (numéro de suivi) et à la
  livraison (invitation à laisser un avis). Le numéro de suivi s'affiche sans lien : la boutique est fictive, le numéro
  aussi.
- La rétractation en ligne (article L221-21 du Code de la consommation, obligatoire depuis le 19 juin 2026) est ouverte à
  tout client, avec ou sans compte : `/fr/retractation` retrouve la commande par sa référence et l'e-mail utilisé (débit
  limité, message neutre si rien ne correspond), puis une page de confirmation applique `withdraw`
  (`OrderWithdrawal`). Cette page fait confirmer le nom du client, la commande et l'adresse de l'accusé, comme l'exige
  l'article 11 bis de la directive 2011/83 (modifiée par la directive 2023/2673). Son formulaire porte la référence
  qu'elle affiche : une recherche faite entre-temps dans un autre onglet ne fait jamais rétracter une autre commande.
  Le délai (`WithdrawalPolicy`) court jusqu'à la fin du quatorzième jour après la livraison, prorogé jusqu'au premier
  jour ouvrable s'il expire un samedi, un dimanche ou l'un des onze jours fériés légaux (article L221-19,
  `FrenchPublicHolidays`, Pâques calculé sans l'extension calendar). L'accusé de réception part aussitôt par
  e-mail, avec la déclaration et sa date. S'il ne peut pas partir, la rétractation reste enregistrée, le client en est
  averti, et l'alerte le signale à l'administrateur. Un compte ne se supprime pas tant qu'une commande livrée est dans
  son délai : sans e-mail, le client ne pourrait plus se rétracter en ligne.
- Le remboursement (`OrderRefund`) appelle Stripe par une passerelle (`RefundGateway`, factice dans les tests), avec une
  clé d'idempotence par commande (`refund-<référence>`). Stripe rejoue pendant au moins 24 heures la réponse du premier
  appel fait avec cette clé, erreur comprise : après un refus, un nouvel essai dans la journée rend le même refus. Le
  remboursement produit ensuite un avoir (`CreditNoteGenerator`, numéro `AV-AAAA-NNNNNN` sans rupture,
  qui crédite la facture), demande le retour du stock à l'API (`POST /api/v1/stock-returns`, qui n'accepte que ce qui est
  sorti pour la commande) et envoie l'avoir au client. L'API répond 422 (`NOTHING_TO_RETURN`) quand rien n'est sorti pour
  la commande : la boutique alerte l'administrateur sans réessayer. Un 409, conflit d'écriture passager, est réessayé.
  Le webhook `charge.refunded` suit la même finalisation, et le verrou sérialise les deux chemins : une commande n'est
  remboursée qu'une fois. Si l'enregistrement échoue après le remboursement Stripe, l'identifiant du remboursement est
  journalisé, envoyé à l'administrateur et affiché sur la fiche, et le webhook reprend l'enregistrement une fois la cause
  corrigée.

### Le configurateur de PC

Le configurateur reprend la même organisation : `ConfiguratorComponent`, un état en session, et des gestionnaires aux
rôles séparés.

- `ConfiguratorCatalogManager` est le seul point d'accès à l'API.
- `ConfiguratorCompatibilityManager` porte les règles de compatibilité (socket, type de mémoire, format de carte mère,
  refroidissement, budget de puissance). Elles sont déclarées comme données dans une constante et interprétées par une
  méthode par type de règle : ajouter une règle revient à ajouter une ligne. Ce service ne dépend ni de HTTP ni de la
  base, il se teste unitairement.
- `ConfiguratorCompletenessManager` vérifie que la configuration est complète. Compatibilité et complétude sont
  séparées : une configuration incomplète peut être sauvegardée, une configuration incompatible ne le peut pas.

Les règles vivent dans la boutique, car c'est elle qui doit revalider une configuration avant de la sauvegarder ou de
l'ajouter au panier. L'API reste un catalogue générique : elle exécute des filtres d'attributs (`attr`, `attrHas`,
`attrMin`, `attrMax`) qui servent aussi aux pages catégorie. Aucun statut de validité n'est stocké : le catalogue
évolue, la compatibilité est donc recalculée à chaque ouverture et avant l'ajout au panier.

## 6. Échanges avec l'API du catalogue

Tous les appels passent par `ApiService`, qui centralise le client HTTP `api.client`, la désérialisation en DTO typés et
la traduction des erreurs en exceptions explicites (`ApiNotFoundException`, `ApiServerException`,
`ApiUnavailableException`). Chaque page sait ainsi réagir à une API absente ou lente sans erreur 500.

- **Délais bornés** : 3 secondes d'attente et 5 secondes au total par requête. Une API lente n'immobilise pas les
  processus PHP de la boutique.
- **Cache de 300 secondes** pour les catégories, les marques et la remise mise en avant sur l'accueil, données qui
  changent rarement. Les prix et les stocks des produits ne sont jamais mis en cache.
- **Produits actifs seulement** : les lectures publiques demandent `active=true`, passé par l'option `query` du client
  HTTP.
- **Lecture groupée** : le configurateur relit ses composants par lots de 20 identifiants
  (`GET /products?ids=…&include=attributes`) au lieu d'un appel par produit.
- **Relecture avant paiement** : le panier garde des instantanés du prix et du stock. Avant de créer la session Stripe,
  `CartService::revalidate()` relit dans l'API chaque produit du panier, met à jour les instantanés et prévient le client
  d'un changement de prix, d'un produit retiré ou d'un stock insuffisant.

### La sortie de stock

Une commande payée doit faire baisser le stock du catalogue. Ce traitement est asynchrone : le webhook de paiement
répond vite à Stripe, et une API momentanément indisponible ne bloque ni la confirmation de la commande ni la facture.

```mermaid
sequenceDiagram
    participant C as Client
    participant B as Boutique
    participant S as Stripe
    participant W as Worker Messenger
    participant A as API du catalogue
    C->>B: Payer
    B->>A: relecture des produits du panier
    B->>S: création de la session Checkout
    S-->>C: page de paiement hébergée
    S->>B: webhook signé (paiement confirmé)
    B->>B: commande payée, facture, e-mail
    B->>W: message RecordOrderStockExit
    W->>A: POST /stock-exits (jeton Bearer)
```

`StockExitClient` s'authentifie par un jeton partagé avec l'API. Un stock insuffisant (réponse 409) lève une exception
métier dédiée. Les erreurs passagères sont retentées par Messenger, jusqu'à trois fois, avant de rejoindre la file des
échecs. Côté API, la sortie est idempotente pour une même commande : un message rejoué ne décrémente pas deux fois.

## 7. Données

La base PostgreSQL de la boutique contient les clients, adresses, paniers, commandes, expéditions, transporteurs,
factures, avis et configurations. Le catalogue reste dans l'API : la boutique ne garde que l'identifiant d'un produit
et des instantanés.

- **Instantanés** : une ligne de panier, de commande ou de configuration garde le nom, le slug, l'image et le prix
  unitaire du moment, une commande garde le nom du transporteur choisi. Une commande et sa facture restent exactes
  même si le catalogue change ou si un transporteur est renommé.
- **Prix toutes taxes comprises** : l'API stocke les prix hors taxes, logique de gestion. La boutique affiche partout
  le prix TTC calculé par `PriceCalculator` (TVA de 20 %), comme l'impose l'arrêté du 3 décembre 1987 sur l'affichage
  des prix au consommateur. Le prix affiché est toujours le TTC, le hors taxes n'apparaît qu'en complément (fiche produit, détail de la
  facture, administration).
- **Factures** : la numérotation annuelle est atomique (`INSERT … ON CONFLICT DO UPDATE` sur `invoice_counter`), deux
  paiements simultanés ne peuvent pas recevoir le même numéro. Factures et avoirs sont datés à l'heure de Paris, par
  l'horloge injectée : un paiement à 0 h 30 le 1er janvier ouvre bien la numérotation de la nouvelle année. Le PDF est
  rangé dans `var/invoices`, hors du dossier public, et servi par un contrôleur qui vérifie que la commande appartient
  au client.
- **Intégrité** : le schéma évolue par migrations Doctrine versionnées, exécutées à chaque déploiement. La base supprime
  elle-même le panier d'un client supprimé et les lignes de ce panier (`ON DELETE CASCADE`).
- **Performances** : les listes chargent leurs relations par jointure (lignes et facture des commandes, auteur des
  avis, articles des configurations), et un test vérifie que le nombre de requêtes d'une liste ne grandit pas avec ses
  lignes.

## 8. Sécurité

La boutique applique une défense en profondeur. Les couches réseau sont décrites dans
[INFRASTRUCTURE.md](INFRASTRUCTURE.md), cette partie couvre l'application.

### Authentification et mots de passe

- Connexion par formulaire, limitée à 5 tentatives (`login_throttling`), option Se souvenir de moi valable une semaine.
- Adresse e-mail vérifiée par lien signé, réinitialisation du mot de passe par jeton à durée limitée (bundles
  SymfonyCasts).
- Hachage choisi par Symfony (`algorithm: auto`), qui suit les recommandations de la version installée.
- Politique de mot de passe (`PasswordRequirements`) : 12 à 32 caractères, avec au moins une majuscule, une minuscule,
  un chiffre et un caractère spécial.
- Un changement de mot de passe ou de rôle ferme les autres sessions du compte (`User::isEqualTo()`).

### Autorisations

- `access_control` réserve l'administration aux administrateurs, la gestion des utilisateurs aux super-administrateurs
  et l'espace client aux clients connectés.
- Chaque contrôleur de l'administration porte aussi son propre `#[IsGranted]` (`ROLE_ADMIN`, `ROLE_SUPER_ADMIN` pour les
  utilisateurs). Les attributs PHP ne s'héritent pas : celui de la classe parente `AbstractSecuredCrudController` ne
  protégeait aucun écran. `AdminControllersRoleTest` fait échouer la CI dès qu'un contrôleur l'oublie. Les deux
  protections sont indépendantes : une règle `access_control` qui cesse de correspondre aux routes, comme lors du passage
  au préfixe de la langue, ne laisse plus l'administration ouverte.
- Des Voters (`AddressVoter`, `OrderVoter`, `ConfigurationVoter`, `ProductReviewVoter`) vérifient qu'une ressource
  appartient bien au client. La ressource d'un autre client répond 404 et non 403 : la réponse ne révèle pas qu'elle
  existe.

### Protection des formulaires et du navigateur

- Jetons CSRF sur les formulaires et sur chaque suppression.
- Politique de sécurité du contenu avec un nonce par requête (`CspNonceListener`) : `default-src 'none'`, scripts
  autorisés par nonce avec `strict-dynamic`, `form-action 'self'`, `frame-ancestors 'none'` et `base-uri 'self'`. Les
  domaines tiers nécessaires (mesure d'audience, reCAPTCHA) sont listés explicitement. Le bandeau de consentement
  (CookieConsent) et les polices sont servis par la boutique, sans domaine tiers. Les domaines publicitaires de Google
  (signaux, doubleclick) restent bloqués : le bandeau ne demande que la mesure d'audience.
- Anti-robots : reCAPTCHA v3 (seuil de 0,5) sur l'inscription et le contact, champ piège sur l'inscription, limiteurs
  de débit (inscription : 5 par heure, contact : 2 par minute et 5 par heure).
- Fichiers envoyés : l'avatar est validé deux fois, par la contrainte `Image` du formulaire puis par le type MIME dans
  `ImageUploadService` (JPEG, PNG ou WEBP).

### Paiement, erreurs et secrets

- Le paiement passe par la page hébergée de Stripe Checkout, carte bancaire ou PayPal : les données de carte ne
  transitent jamais par le serveur de la boutique, ce qui réduit le périmètre PCI DSS.
- Les webhooks Stripe sont vérifiés par leur signature (`Webhook::constructEvent`) avant tout traitement.
- Le visiteur ne voit que des messages génériques, le détail d'une erreur reste dans les journaux.
- Les secrets (clés Stripe, jeton de l'API, clés reCAPTCHA) sont des variables d'environnement, jamais versionnées.
- Les dépendances sont auditées à chaque intégration continue (`composer audit`) et surveillées par Dependabot.

## 9. Qualité et livraison

- **Analyse statique** : PHPStan au niveau maximal sur `src`.
- **Style** : Easy Coding Standard, vérifié par un hook Git avant chaque commit.
- **Tests** : PHPUnit 12, avec DAMA Doctrine Test Bundle (chaque test s'exécute dans une transaction annulée) et une
  API du catalogue simulée par `MockHttpClient`. Les tests couvrent les services, les contrôleurs, les Live Components,
  les messages asynchrones et le nombre de requêtes des listes.
- **Livraison** : chaque poussée sur `dev` lance tests, qualité et audit, fusionne vers `test`, déploie en préproduction
  et ouvre une pull request vers `main`. Sa fusion déploie en production après une sauvegarde. Le détail est dans
  [DEPLOYMENT.md](DEPLOYMENT.md).
- **Internationalisation** : routes localisées (`/fr`, `/en`), traductions en français et en anglais, sitemap
  multilingue généré au déploiement.
