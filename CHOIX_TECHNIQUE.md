# Choix techniques de la boutique HardWareHouse

Ce document justifie les choix techniques de la boutique Symfony (`hardwarehouse-sf`) : architecture, échanges avec
l'API du catalogue, données, sécurité et qualité. Il explique pourquoi chaque solution a été retenue, le code en montre
le détail. L'infrastructure réseau (Cloudflare, TLS, pare-feu) est décrite dans [INFRASTRUCTURE.md](INFRASTRUCTURE.md),
la chaîne de déploiement dans [DEPLOYMENT.md](DEPLOYMENT.md).

## 1. Deux applications, deux responsabilités

HardWareHouse repose sur deux applications versionnées séparément.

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

## 2. Stack et versions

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

## 3. Architecture de la boutique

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

## 4. Échanges avec l'API du catalogue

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

## 5. Données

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

## 6. Sécurité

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

## 7. Qualité et livraison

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
