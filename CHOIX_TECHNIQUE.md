# Choix techniques de HardWareHouse

Ce document justifie les choix de conception du projet HardWareHouse. Les deux premières parties portent sur le projet
entier : son découpage en deux applications, les technologies, les bases de données et le paiement. Les suivantes
détaillent la boutique Symfony, l'application de ce dépôt : architecture, échanges avec l'API du catalogue, données,
sécurité et qualité. Le document explique pourquoi chaque solution a été retenue, le code en montre le détail.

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

## 3. Stack et versions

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

## 4. Architecture de la boutique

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

## 5. Échanges avec l'API du catalogue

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

## 6. Données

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
  paiements simultanés ne peuvent pas recevoir le même numéro. Le PDF est rangé dans `var/invoices`, hors du dossier
  public, et servi par un contrôleur qui vérifie que la commande appartient au client.
- **Intégrité** : le schéma évolue par migrations Doctrine versionnées, exécutées à chaque déploiement. La base supprime
  elle-même le panier d'un client supprimé et les lignes de ce panier (`ON DELETE CASCADE`).
- **Performances** : les listes chargent leurs relations par jointure (lignes et facture des commandes, auteur des
  avis, articles des configurations), et un test vérifie que le nombre de requêtes d'une liste ne grandit pas avec ses
  lignes.

## 7. Sécurité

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
- Des Voters (`AddressVoter`, `OrderVoter`, `ConfigurationVoter`, `ProductReviewVoter`) vérifient qu'une ressource
  appartient bien au client. La ressource d'un autre client répond 404 et non 403 : la réponse ne révèle pas qu'elle
  existe.

### Protection des formulaires et du navigateur

- Jetons CSRF sur les formulaires et sur chaque suppression.
- Politique de sécurité du contenu avec un nonce par requête (`CspNonceListener`) : `default-src 'none'`, scripts
  autorisés par nonce avec `strict-dynamic`, `form-action 'self'`, `frame-ancestors 'none'` et `base-uri 'self'`. Les
  domaines tiers nécessaires (consentement aux cookies, mesure d'audience, reCAPTCHA) sont listés explicitement.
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

## 8. Qualité et livraison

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
