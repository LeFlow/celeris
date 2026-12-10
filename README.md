# Celeris Cache

Plugin WordPress de performance : cache de pages, préchargement, optimisation des fichiers CSS/JS, des médias et des polices, maintenance de la base de données. Aucun service externe, aucun CDN : tout fonctionne sur le serveur du site.

- **Version :** 1.70.11
- **Auteur :** DSI - Florent PRIEUR
- **Prérequis :** PHP 8.1 ou plus (testé en 8.3 et 8.5 ; en 8.1 : syntaxe, API d'administration, minification et drop-in), WordPress 6.5 ou plus (testé en 7.1), WooCommerce facultatif (testé en 11.2, compatible HPOS).
- **Serveurs :** Apache (ou LiteSpeed) ou nginx. Les pages en cache peuvent être servies sans PHP : réglage facultatif sous Apache, extrait de configuration facultatif sous nginx.
- **Langues :** interface en anglais, traduction française fournie.

## Sommaire

1. [Installation](#installation)
2. [Passer d'une autre extension de cache à Celeris](#passer-dune-autre-extension-de-cache-à-celeris)
3. [Ce que fait chaque section](#ce-que-fait-chaque-section)
4. [nginx](#nginx)
5. [Vérifier que tout fonctionne](#vérifier-que-tout-fonctionne)
6. [Compatibilités automatiques](#compatibilités-automatiques)
7. [Recettes de compatibilité](#recettes-de-compatibilité)
8. [Désactivation, suppression](#désactivation-suppression)
9. [Fichiers créés hors du plugin](#fichiers-créés-hors-du-plugin)
10. [Pour les développeurs](#pour-les-développeurs)

## Installation

1. Copier le dossier `celeris-cache` dans `wp-content/plugins/` (FTP, ou « Téléverser une extension » avec l'archive zip).
2. Activer **Celeris Cache** dans la liste des extensions.
3. Ouvrir le menu **Celeris** : le tableau de bord doit indiquer « Le cache est actif » et toutes les lignes de l'encadré **Installation** doivent être vertes.

À l'activation, le plugin :
- écrit `wp-content/advanced-cache.php` (le « drop-in » qui sert les pages en cache) ;
- ajoute `define( 'WP_CACHE', true ); // Celeris Cache` en haut de `wp-config.php` ;
- crée sa configuration dans `wp-content/celeris-cache-config/` et sa table `{préfixe}celeris_preload`.

Le cache étant vide, le préchargement de tout le site démarre aussitôt (réglage **Celeris › Préchargement › Relancer le préchargement automatiquement**, actif par défaut).

Si `wp-config.php` n'est pas modifiable, un message indique la ligne à ajouter à la main.

## Passer d'une autre extension de cache à Celeris

Celeris s'installe aussi bien sur un site sans extension de cache que sur un site qui en utilise déjà une. Deux extensions de cache de pages ne peuvent pas fonctionner ensemble : elles se disputent `advanced-cache.php` et le HTML des pages. Pour changer :

1. Sauvegarder les fichiers et la base.
2. Si l'extension actuelle permet d'exporter ses réglages, les exporter (utile pour l'étape 4 avec WP Rocket, ou pour revenir en arrière).
3. **Désactiver l'autre extension** : elle retire normalement son drop-in et ses règles `.htaccess`.
4. Activer Celeris Cache et régler ses sections. **Facultatif, depuis WP Rocket** : **Celeris › Outils › Importer des réglages** reprend un fichier exporté par WP Rocket (**Réglages › WP Rocket › Outils › Exporter les réglages**). Un aperçu liste les réglages repris (avec leur valeur) et ceux qui ne le sont pas, avec la raison (fonction absente de Celeris, service externe, comportement différent). Rien n'est modifié avant « Appliquer ces réglages ». Les clés de licence et d'API du fichier ne sont jamais enregistrées ; une liste vide dans le fichier ne vide pas la liste correspondante de Celeris.
5. Si le tableau de bord signale un problème : **Celeris › Outils › Réparer l'installation**.
6. Une fois tout vérifié, supprimer l'ancienne extension, puis ce qu'elle a laissé (son dossier sous `wp-content/cache/`, son dossier de configuration, ses constantes dans `wp-config.php` ; pour WP Rocket : `wp-content/cache/wp-rocket/`, `wp-content/wp-rocket-config/`, constantes `WP_ROCKET_*`).

Revenir à l'extension précédente se fait dans l'autre sens : désactiver Celeris (son drop-in, ses règles `.htaccess` et son cache sont retirés), puis réactiver l'autre extension.

Celeris repère un autre outil de cache ou d'optimisation à ce qu'il fait sur le disque, sans liste de noms, et prévient tant qu'il est actif : `advanced-cache.php` écrit par un autre outil ; dossier de `wp-content/cache/` autre que le sien encore alimenté : modifié depuis moins de deux jours **et** après que Celeris l'a vu une première fois (référence enregistrée ; les fichiers d'une extension désactivée ou supprimée, même écrits juste avant, ne sont jamais signalés ; « Réparer l'installation » prend une nouvelle référence) ; règles de cache dans le `.htaccess` du site (redirection vers des fichiers d'un autre dossier de `wp-content/cache/`, directives `CacheLookup` ou `CacheEnable` du serveur). Filtre : `celeris_cache_conflicts`.

## Ce que fait chaque section

| Section | Rôle | Réglages par défaut |
|---|---|---|
| **Tableau de bord** | État de l'installation, statistiques, actions rapides (vider ou diagnostiquer une page), compatibilités actives. | — |
| **Cache** | Cache de pages pour les visiteurs non connectés, durée de vie, ancienne copie servie pendant sa régénération (facultatif), cache séparé pour les mobiles (facultatif), en-têtes de diagnostic. Les pages qui contiennent des jetons de sécurité (nonces) sont régénérées au plus tard toutes les 10 h, quelle que soit la durée réglée. Cache navigateur des fichiers statiques (CSS, JS et polices 1 an, images et médias 6 mois), avec vérification des en-têtes réellement servis. | Actif, 10 h, cache navigateur actif |
| **Pages en cache** | Liste des pages en cache, vidage page par page. | — |
| **Préchargement** | Génère les pages en arrière-plan : tout le site après un vidage complet ou la suppression des pages expirées (accueil en premier), seulement les pages vidées après la modification d'un contenu, ou à la demande (bouton « Précharger maintenant »). Les lots s'enchaînent seuls sur le serveur, sans dépendre des visites ni de l'écran ouvert. Vitesse adaptée au serveur (plafond réglable) : repos après chaque page (la moitié de sa durée, toute sa durée si le serveur est occupé), jusqu'à 3 pages générées en même temps seulement sur un serveur rapide. Liste des pages en échec et des pages exclues avec leur raison ; préchargement des liens au survol (API de WordPress). | Actif, relance automatique, 45 pages/min au plus |
| **CSS et JavaScript** | Minification CSS, petites feuilles de style intégrées dans la page, retrait du CSS inutilisé (expérimental, feuilles complètes chargées après l'affichage ou à la première interaction), scripts différés, scripts retardés jusqu'à la première interaction (exclusions automatiques des modules de compatibilité : bannière de consentement… ; celles de confort désactivables, jamais celles de la bannière de consentement), emojis. | Tout désactivé sauf emojis, petites feuilles intégrées (10 Ko au plus) et exclusions automatiques des modules |
| **Médias** | Chargement différé des images et iframes (les premières images significatives chargées immédiatement : logos SVG et pictogrammes non comptés ; quand le haut du contenu, jusqu’au premier sous-titre `<h2>`, contient l’image ou la bannière principale, les images placées après sont toujours différées — filtre `celeris_lazyload_fold` pour revenir au seul décompte), format WebP ou AVIF des tailles d’image créées par WordPress pour les nouvelles photos JPEG (formats proposés selon le serveur), copies WebP des photos JPEG existantes servies aux navigateurs qui les acceptent, dimensions manquantes, images de fond (attribut `style`) chargées à l'approche de l'écran, aperçu léger YouTube, rendu différé des sections du bas de page (content-visibility). | Actif, sauf images de fond, YouTube, rendu différé et conversion WebP/AVIF |
| **Polices** | Google Fonts hébergées localement (RGPD), y compris les polices `fonts.gstatic.com` déclarées directement dans les feuilles du site ou dans un bloc `<style>` et préchargées automatiquement (caractères latins, graisses 400 et 700, 4 fichiers au plus), font-display: swap, polices d'icônes invisibles jusqu'à leur arrivée (font-display: block, polices reconnues à leurs caractères réservés aux icônes), préchargement de polices, préconnexion. | Swap actif, préchargement automatique actif (avec l'hébergement local), icônes : désactivé |
| **Maintenance** | Nettoyage de la base (manuel ou automatique), options chargées à chaque page, Heartbeat. | Heartbeat ralenti ; nettoyage automatique désactivé |
| **Compatibilité** | Assistant de compatibilité (recette du site, trouvée sur le site lui-même pour son thème et ses extensions) ; modules automatiques actifs ; recettes des services externes courants (Google Analytics, Tag Manager, reCAPTCHA…) : un interrupteur par service, activé = recette appliquée ; désactivé, le service est optimisé comme le reste du site. | Tous désactivés (aucune recette appliquée) |
| **Core Web Vitals** | Mesure du LCP, de l'INP et du CLS chez les vrais visiteurs (75e centile sur 28 jours, par appareil et par page). Priorité de chargement à l'image principale (LCP) : observée chez les visiteurs si la mesure est active, sinon devinée dans le premier écran. | Mesure désactivée, priorité active |
| **Règles avancées** | URL, cookies et paramètres exclus ; vidages automatiques supplémentaires. | — |
| **Diagnostic** | Explique en clair pourquoi une page est (ou n'est pas) servie depuis le cache. | — |
| **Outils** | Extrait nginx, export / import des réglages, réparation, réinitialisation. | — |

Ce qui n'est **jamais** mis en cache : visiteurs connectés, panier non vide, pages panier / commande / compte de WooCommerce, requêtes POST, URL avec paramètres inconnus, recherche, 404, flux RSS, réponses `no-store` ou `private`, redirections.

Pages avec un en-tête `X-Robots-Tag` (par exemple un site non public : « Demander aux moteurs de recherche de ne pas indexer ce site ») : elles sont mises en cache sous le nom `index[-https].noindex.html.php`, avec leurs en-têtes, et toujours servies par PHP, qui renvoie l'en-tête à chaque visite. Apache et nginx ne les servent jamais directement.

Ce qu'il faut activer **une option à la fois**, en vérifiant les pages ensuite : minification CSS, retrait du CSS inutilisé, scripts différés, scripts retardés, aperçu YouTube. Un élément qui ne fonctionne plus s'exclut dans la liste prévue à cet effet. Pour comparer, ajouter `?celeris-no-optimize` à l'adresse d'une page (administrateurs uniquement) : elle s'affiche sans optimisation.

Le nettoyage de la base **supprime définitivement** : faire une sauvegarde avant le premier. Les commandes WooCommerce ne sont jamais touchées ; la corbeille et les indésirables ne sont supprimés qu'après 7 et 15 jours ; les sauvegardes automatiques de l'éditeur sont toujours conservées.

## nginx

Sans configuration particulière, les pages en cache sont servies par PHP (déjà très rapide). Pour qu'nginx les serve directement, **Celeris › Outils** fournit deux extraits à copier, propres au site (chemins, cookies exclus) :

1. un bloc à ajouter dans `server { }` ;
2. les deux lignes à utiliser dans `location / { }` (`try_files`, et `expires` pour la durée de cache des pages servies, à la place de toute autre directive `expires` de cette location) ;
3. le bloc du cache navigateur des fichiers statiques (directive `expires`, qui conserve les en-têtes définis au niveau du serveur, contrairement à `add_header`).

Tester avec `nginx -t`, recharger nginx, puis vérifier une page avec la section **Diagnostic**. Les extraits dépendent des cookies exclus : les mettre à jour sur le serveur après avoir modifié ce réglage.

> Important : avec ces règles, nginx sert les fichiers de `wp-content/cache/celeris/` **même si le plugin a disparu**. En cas de suppression du plugin par FTP, retirer aussi ces règles (voir plus bas).

## Vérifier que tout fonctionne

- **Tableau de bord** : bandeau vert « Le cache est actif », encadré Installation tout vert.
- **Diagnostic** : saisir une adresse publique, cliquer sur Analyser. Le verdict attendu est « Cette page est servie depuis le cache », avec les temps de réponse sans et avec cache.
- En ligne de commande : `curl -I https://exemple.fr/` puis une seconde fois ; l'en-tête `X-Celeris-Cache` passe de `MISS` à `HIT`. En cas de `BYPASS` ou de refus, l'en-tête `X-Celeris-Reason` donne la raison.
- **Temps de génération** : avec les en-têtes de diagnostic, une page générée (`MISS`) porte aussi un en-tête `Server-Timing`, affiché dans l'onglet Réseau du navigateur (Minutage) : durée de WordPress, de chaque optimisation (Google Fonts, CSS, YouTube, scripts retardés, images, filtres), de l'écriture dans le cache, et total.
- **Préchargement qui n'avance pas tout seul** : il s'appuie sur des appels du site à lui-même. Si le serveur les bloque, l'écran Préchargement l'indique ; ajouter alors chez l'hébergeur une tâche planifiée (cron) qui appelle `https://exemple.fr/wp-cron.php` chaque minute.
- Un site dont l'accueil redirige les visiteurs anonymes (site réservé aux clients) ne peut pas bénéficier du cache de pages : le diagnostic et le préchargement l'indiquent. Les optimisations (polices, médias, CSS/JS, Heartbeat, base de données) restent utiles.

## Compatibilités automatiques

Activées seulement si le thème ou le plugin concerné est présent (liste visible dans le tableau de bord) :

| Thème / plugin | Ce que fait Celeris |
|---|---|
| WooCommerce (seule exception, sur ses fonctions publiques) | Exclut panier, commande et compte dès le drop-in (toutes langues, `wc_get_page_id()`), ainsi que toute autre page reconnue comme telle par WooCommerce (`is_cart()`, `is_checkout()`, `is_account_page()`) ou contenant ses blocs publics de panier, de commande ou de compte (signalée comme page personnelle) ; vide la page produit lors d'un changement de stock (actions documentées) ; refuse le cache en présence des cookies de panier, de session et de produits consultés ; les commandes (`wc_get_order_types()`) ne sont jamais supprimées par le nettoyage de la base ; Heartbeat reste actif sur l'écran de modification d'une commande ; réglages de la boutique et mode « Bientôt disponible » : tout le cache est vidé quand ils changent, et un visiteur muni du lien de prévisualisation privé (cookie `woo-share`) n'est jamais servi depuis le cache ni enregistré. Vérifié sur WooCommerce 11.3.1. |

**Formulaires (base générique, sans module)** : une page qui contient un formulaire envoyé en POST n'est pas mise en cache si sa réponse pose un cookie que seul le serveur peut poser (attribut `HttpOnly`) : protections contre le spam, jetons de session… Une copie en cache ne poserait jamais ce cookie, et l'envoi du formulaire échouerait. Ne comptent pas : la suppression d'un cookie, le cookie de session PHP (règles des sessions), les cookies lisibles par les scripts (langue, compteurs de vues : vérifié dans le code de Polylang et de Post Views Counter, `httponly` à faux). Raison affichée : `form-cookie`. Les pages sans formulaire restent en cache.

**Pages personnelles (base générique « boutique », sans module)** : une page qui demande à ne pas être mise en cache (constante `DONOTCACHEPAGE`, ou en-tête `Cache-Control` contenant `private` envoyé par `nocache_headers()` à un visiteur anonyme ; l'en-tête d'une session PHP vide n'en contient pas) est une page personnelle : panier, commande, compte client, espace membre, réservation, quelle que soit l'extension. Elle n'est jamais mise en cache (comme avant), ses scripts ne sont ni différés ni retardés (paiement, champs de carte, redirections automatiques), et le préchargement l'écarte (raison « délibérée »). La page boutique est vidée avec les produits comme archive de leur type de contenu. Le diagnostic reconnaît une redirection vers un compte client à son adresse (`login`, `connexion`, `account`, `compte`, `membre`, `client`…). Fonctions : `Optimizer::isPersonalPage()`, `Optimizer::optimizesScripts()`.

**Consentement (base générique, sans module)** : une bannière de consentement est reconnue par ce qu'elle est, sans connaître l'extension (`Celeris\Consent`). Ses scripts ne sont jamais retardés, quel que soit le réglage des exclusions automatiques ; ses feuilles de style ne sont ni intégrées dans la page ni réduites ; ses scripts différés passent en tête des scripts différés (juste après jQuery si jQuery est différé, sinon avant le premier script différé ; avec leurs réglages et leur code en ligne ; seulement si leurs dépendances déclarées à WordPress sont jQuery ou d'autres scripts de consentement), pour que la bannière s'affiche sans attendre les scripts du thème. Signes reconnus : vocabulaire du consentement dans le chemin du fichier, son domaine ou l'identifiant de la balise (`cookie`, `consent`, `gdpr`, `rgpd`, `dsgvo`, `lgpd`, `ccpa`, `privacy-banner`, mot entier `cmp`), jamais dans le code écrit dans la page (où `document.cookie` est courant) ; normes dans le code écrit dans la page : interface IAB TCF (`__tcfapi`), GPP (`__gpp`), valeurs par défaut du mode consentement de Google (`gtag('consent', 'default', …)`) ; réglages et code en ligne d'un script reconnu, selon la convention de WordPress (`<handle>-js-extra`, `-before`, `-after`) ; feuilles de style dont l'identifiant commence par le préfixe du nom d'un script reconnu (ex. `cmplz-banner-1-optin-css` pour le script `cmplz-cookiebanner`), sauf préfixes de moins de 4 lettres ou trop courants (`wp`, `woocommerce`, `theme`…). Couvre notamment Complianz, CookieYes, Cookie Notice, Cookiebot, OneTrust, Usercentrics, CookieScript, Borlabs Cookie, GDPR Cookie Compliance, les amorces TCF et l'API WP Consent. Une détection en trop garde un script non retardé (ex. la bibliothèque `js-cookie`) : un peu de vitesse perdue, jamais de bannière manquante. Non reconnus (aucun signe dans leurs fichiers, module retiré en 1.14.0) : tarteaucitron.js, Real Cookie Banner (sauf ses scripts en ligne marqués `data-no-defer`), Axeptio (sauf son mode consentement Google) ; ajouter leurs scripts dans « Scripts jamais retardés » et, si « Différer les scripts » est actif, dans « Scripts à ne pas différer » (liste distincte), ou passer l'assistant de compatibilité. Filtres : `celeris_consent_script`, `celeris_consent_priority`.

**Contenus globaux (base générique, sans module)** : un contenu **sans page à lui** (`is_post_type_viewable()` faux) mais modifiable dans l'administration (`show_ui`) n'existe que pour être inséré dans d'autres pages : en-tête, pied de page, bloc, modèle, grille, formulaire ou bannière d'un thème ou d'un constructeur. Quand un utilisateur qui a le droit de le modifier le publie, le modifie ou le retire, tout le cache est vidé ; une commande passée, un formulaire envoyé par un visiteur ou une tâche planifiée ne vident rien. Les **options du thème** sont reconnues à leur nom : une option qui contient le nom du thème actif (parent ou enfant, lu sur le site ; mot entier, tirets et soulignés confondus) vide tout le cache quand un utilisateur qui peut modifier l'apparence l'enregistre (envoi de formulaire ou requête AJAX ; jamais l'affichage d'une page, le battement de cœur, une tâche planifiée ni une donnée temporaire). Les types reconnus sont listés dans Règles avancées, « Types de contenus qui vident tout le cache ». Limites : un thème dont l'option ne porte pas son nom entier n'est couvert que par la durée de vie du cache (ajouter le préfixe par le filtre `celeris_cache_global_option_prefixes`) ; un élément affiché selon une condition (date, heure…) n'empêche plus la mise en cache de la page : la page garde la version du moment où elle a été enregistrée. Filtre : `celeris_cache_shared_content_edit`.

**Traductions (base générique, sans module)** : les versions d'une page dans les autres langues sont lues dans ses liens `<link rel="alternate" hreflang="…">`, norme suivie par les extensions de traduction et de référencement (Polylang, WPML, TranslatePress, Weglot, extensions SEO…), sans connaître l'extension. Quand une page est vidée, Celeris lit ces liens dans sa copie en cache, puis vide aussi ses traductions (seulement les adresses du site, sans paramètre ; un seul niveau : chaque page liste toutes ses langues) ; l'accueil entraîne ainsi l'accueil de chaque langue. Le préchargement ajoute à sa file les traductions de chaque page en cache qu'il traite, si elles n'y sont pas déjà (jamais remises en attente : pas de boucle). Limites : un site de traduction sans liens `hreflang` n'est pas couvert (seule la durée de vie du cache s'applique) ; une traduction de texte enregistrée dans l'éditeur d'une extension (sans modifier la page) ne vide rien : utiliser « Vider tout le cache ». Filtre : `celeris_cache_alternate_urls`.

**Langue choisie d'après le navigateur (règle générique du moteur)** : une page n'est pas mise en cache si sa réponse porte `Vary: Accept-Language` (raison `vary-language`), ou si sa langue (`<html lang>`, langue principale : `fr-FR` = `fr`) contredit celle que ses propres liens `hreflang` déclarent pour son adresse (raison `language-mismatch`, `Engine\PageCache::contradictsDeclaredLanguage()`). Cas typique : une extension qui affiche une même adresse dans la langue du navigateur ; la copie dans la langue déclarée par l'adresse est gardée, les autres jamais. Conséquence : une fois la page en cache, un visiteur d'une autre langue reçoit la langue déclarée par l'adresse (il peut changer de langue avec le sélecteur). Pour garder la détection avec le cache, faire **rediriger** les adresses sans langue vers la langue du visiteur (une redirection n'est jamais mise en cache) : avec Sublanguage, cocher l'affichage du préfixe de la langue par défaut (constaté avec Sublanguage 2.14 : redirection 302 vers `/fr/…` ou `/en/…`).

Celeris fonctionne sur n'importe quel site, avec ou sans ces thèmes et plugins : le moteur ne contient aucun code propre à l'un d'eux, et un module absent ou inactif ne change rien. Règles de conception des modules : voir [Modules de compatibilité](#modules-de-compatibilité).

**Politique de sécurité du contenu (CSP) stricte** : deux traitements écrivent du code dans la page. Le premier est « Retarder les scripts jusqu'à la première interaction » : son chargeur `<script id="celeris-delay-js">` est écrit dans la page, puis il recrée chaque script retardé. Le second est « Différer les scripts », pour le code jQuery écrit dans la page : ce code devient `src="data:text/javascript;base64,…"`. Une CSP dont `script-src` n'autorise ni `'unsafe-inline'` ni `data:` bloque ces scripts : ils ne s'exécutent pas, et la console du navigateur l'indique. Sur un tel site, laisser le retardement désactivé, ou autoriser ces sources dans la politique. Les pages dont la politique porte un jeton unique (`'nonce-…'`, en-tête ou balise `<meta>`) ne sont jamais mises en cache.

## Recettes de compatibilité

Celeris ne livre **aucune recette pour un thème ou une extension** (depuis 1.10.0) : pour le thème et les extensions d'un site, quels qu'ils soient, l'**assistant de compatibilité** (ci-dessous) trouve sur le site lui-même les scripts à ne pas retarder et propose la **recette du site**. Seules restent livrées les recettes des **services externes courants** (dossier `recipes/`, un fichier JSON par service), qu'aucune analyse ne peut détecter. Une recette complète des réglages existants : scripts jamais retardés, scripts à ne pas différer, feuilles à ne pas minifier, exclusions du chargement différé, classes toujours gardées, sections toujours dessinées.

- **Jamais appliquée d'office** : l'utilisateur l'applique, enregistre, puis vérifie ses pages. À l'écran, interrupteur activé = recette appliquée (depuis la 1.68.0) : il est désactivé par défaut, et c'est en l'activant qu'on applique la recette (réglage `recipes_enabled` : il liste les recettes appliquées).
- **Réversible** : les ajouts s'appliquent au moment de l'optimisation, sans modifier les valeurs saisies à la main ; retirer une recette (désactiver son interrupteur) retire exactement ce qu'elle avait ajouté. Ils sont affichés sous chaque réglage concerné.
- **Sans effet sur la sécurité** : une recette ne peut ni exclure une page du cache, ni ajouter un cookie, ni vider le cache. Ces besoins relèvent des modules automatiques.
- **Locale** : aucun serveur distant ; les recettes sont mises à jour avec les versions de Celeris.
- **Sans coût pour les visiteurs** : les ajouts sont calculés dans l'administration (enregistrement des réglages, mise à jour, plugin activé ou désactivé, thème changé) ; le site public ne lit jamais les fichiers JSON.
- **Surveillance des mises à jour** (`Recipes\UpdateWatch`) : après la mise à jour, l'activation ou la désactivation d'une extension, un changement de thème (contrôle une minute après, et une fois par jour pour les mises à jour faites hors de l'administration), Celeris relit **sans navigateur** le code HTML des pages de l'assistant (paramètre `celeris-scan`, page générée, jamais lue dans le cache) et compare leurs scripts (identifiant, sinon chemin du fichier) à ceux relevés après la dernière analyse terminée (référence prise en tâche de fond). De nouveaux scripts : message dans l'administration (tableau de bord, Extensions, Thèmes, Mises à jour, pages de Celeris) qui nomme les mises à jour et les scripts, avec un bouton vers l'assistant ; « Ignorer » ajoute ces scripts à la référence. Aucun nouveau script : pas de message. Jamais d'analyse : message après une mise à jour si le retardement des scripts est actif. Rien n'est appliqué automatiquement : l'analyse a besoin d'un navigateur et reste lancée par l'administrateur. Mécanisme générique : versions et listes de scripts, aucun nom de thème ou d'extension.
- **Import WP Rocket** : ses « exclusions en un clic » activent la recette de service correspondante quand elle existe ; sinon, les mots-clés de WP Rocket sont repris dans « Scripts jamais retardés ».
- **Recettes de thèmes et d'extensions retirées (1.10.0)** : sur un site où elles étaient appliquées, leurs ajouts sont **conservés tels quels** à la mise à jour (option `celeris_recipes_kept`, différence entre les ajouts calculés avant et après le retrait, sans aucun nom dans le code : `Recipes::keepRetired()`), affichés dans la section Compatibilité (« Conservé des recettes retirées ») et supprimables d'un clic une fois l'assistant passé et la recette du site appliquée. Le site ne change donc pas à la mise à jour. Les recettes retirées sont rangées dans `archive/recipes/` (copie complète du catalogue d'avant dans `archive/recipes-sauvegarde-2026-12-03/`).

**Assistant de compatibilité (recette du site)** : pour le thème et les extensions du site (Celeris n'en connaît aucun), l'assistant de la section Compatibilité trouve les scripts à ne pas retarder sur le site lui-même. Pages proposées (`Assistant::suggestedPages()`, 12 au plus, toutes cochées) : l'accueil, le dernier contenu de chaque type consultable (`is_post_type_viewable()`), les listes des types qui en ont, puis des contenus choisis pour couvrir le plus d'éléments différents (codes courts, blocs hors blocs courants de l'éditeur, formulaires, iframes), lus dans le contenu, sans connaître aucun thème ni extension ; d'autres adresses peuvent être ajoutées. Chaque page choisie (20 au plus) est affichée dans le navigateur de l'administrateur, dans un cadre, sans aucun geste, en largeur ordinateur puis mobile : sans retardement des scripts (référence, chargée deux fois pour repérer ce qui change de toute façon), puis avec. Les éléments de contenu du haut de page (un écran et demi : textes, images, fonds, champs) sont comparés (visibilité, position, taille), ainsi que les erreurs JavaScript. En cas de différence, les scripts responsables sont cherchés par dichotomie dans l'ordre de la page (environ log2(n) chargements par script trouvé). Le résultat est proposé comme **recette du site** (liste de « scripts jamais retardés », avec le compte rendu de chaque page), à activer par l'utilisateur comme une recette livrée ; rien n'est appliqué sans lui. Limites : seul l'affichage sans geste est comparé (menus, formulaires à vérifier à la main) ; la largeur mobile ne change pas l'agent du navigateur (un contenu propre aux mobiles via `wp_is_mobile()` n'est pas comparé) ; une à deux minutes par page. Une analyse faite avec les recettes activées (sans « repartir de zéro »), sans aucun écart ou dont les écarts sont enregistrés comme recette du site, note chaque recette livrée appliquée comme **contrôlée sur ce site** avec la version installée de son thème ou plugin : quand cette version est plus récente que la version vérifiée de la recette, l'avertissement laisse la place à « Contrôlée sur ce site par l'assistant de compatibilité le …, avec la version … », jusqu'à la prochaine mise à jour du thème ou du plugin.

Recettes livrées (services externes ; mêmes mots-clés que les exclusions « en un clic » de WP Rocket 3.24.1) : Google Analytics, Google Tag Manager / gtag.js, Google reCAPTCHA, Cloudflare Turnstile, Adobe Fonts, Google AdSense, Google Maps (API JavaScript) — statistiques, protection des formulaires, polices, publicités et cartes dès l'arrivée, sur toutes les pages.

Vérifiés sans recette nécessaire (affichage identique sans geste, avec et sans scripts retardés, en mobile et en ordinateur ; premier clic sur le menu mobile fonctionnel) :

- Contact Form 7 6.2.6 : le clic sur « Envoyer » est mémorisé puis rejoué une fois ses scripts chargés (envoi et messages d'erreur sans rechargement de la page) ;
- thèmes Hello Elementor 3.5.2, Kadence 1.6.0.1, GeneratePress 3.6.1, OceanWP 4.2.9 ;
- Wordfence 9.1.1, ShortPixel Image Optimizer 6.6.2 (réglages par défaut), AltText.ai 1.10.46, FluentSMTP 2.4.5, UpdraftPlus 1.26.16, Duplicate Page 4.5.9, All in One SEO 5.0.6.1 (rien ajouté aux pages publiques, hors balises de référencement) ;
- Fluent Forms 6.2.17 (validation au premier clic, affichage identique) ;
- Kadence Blocks 3.9.2 gratuit (animations : script fourni par Kadence Blocks Pro ou le thème Kadence, absent ici ; élément visible) ;
- Smart Slider 3 3.5.1.41 : carrousel affiché à l'identique (ses fichiers sont ajoutés à la page après l'optimisation de Celeris, qui ne les modifie pas).

## Désactivation, suppression

- **Désactivation** (depuis l'administration) : retire `advanced-cache.php`, la ligne `WP_CACHE` ajoutée par Celeris, le cache, la configuration et les tâches planifiées. Les réglages sont conservés.
- **Suppression** (depuis l'administration, après désactivation) : supprime aussi les réglages et la table de préchargement.
- **Suppression par FTP sans désactivation** : WordPress ne prévient pas le plugin. Le site continue de fonctionner (le drop-in reste en place mais ne fait plus rien s'il ne trouve plus le plugin), mais il faut retirer à la main :
  - `wp-content/advanced-cache.php` ;
  - la ligne `define( 'WP_CACHE', true ); // Celeris Cache` dans `wp-config.php` ;
  - les dossiers `wp-content/cache/celeris/` et `wp-content/celeris-cache-config/` ;
  - **les règles nginx** si elles ont été installées (sinon nginx continue de servir des pages figées).

## Fichiers créés hors du plugin

| Emplacement | Contenu |
|---|---|
| `wp-content/advanced-cache.php` | Drop-in qui sert les pages en cache (régénéré automatiquement). |
| `wp-config.php` | Une ligne `define( 'WP_CACHE', true ); // Celeris Cache`. |
| `.htaccess` (Apache, LiteSpeed) | Bloc `# BEGIN Celeris` … `# END Celeris` en tête du fichier : cache navigateur des fichiers statiques, par extension de fichier (`mod_headers`), et envoi des copies WebP des images existantes (`mod_rewrite`, en-tête `Vary: Accept`) si le réglage est actif. Rien n'est modifié en dehors de ces marqueurs ; le bloc est retiré à la désactivation. Si le fichier n'est pas modifiable, la section Cache affiche les règles à copier. |
| `wp-content/celeris-cache-config/<hôte>.php` | Configuration lue par le drop-in. |
| `wp-content/cache/celeris/<hôte>/` | Pages en cache (voir ci-dessous). |
| `wp-content/cache/celeris/_fonts/` | Google Fonts hébergées localement. |
| `wp-content/cache/celeris/_assets/` | Copies minifiées des feuilles de style. |
| `wp-content/uploads/**/<image>.jpg.webp` | Copies WebP des photos JPEG (réglage « Images existantes en WebP »), supprimées avec leur image ou par le bouton « Supprimer les copies WebP » (laissées en place à la désinstallation : supprimer les copies avant). |
| Table `{préfixe}celeris_preload` | File d'attente du préchargement. |
| Table `{préfixe}celeris_vitals` | Mesures Core Web Vitals des visiteurs (28 jours au plus). |
| Options `celeris_*` | Réglages et état. |

Une page qui contient des jetons de sécurité est accompagnée d'un fichier `index-https.html.nonces.php` (liste des actions des jetons) : sa présence limite la durée de vie de la page à 10 h (la moitié de la durée de validité d'un jeton, moins une marge).

**Où sont stockées les pages HTML ?** Dans `wp-content/cache/celeris/<hôte>/`, un dossier par adresse, qui reproduit le chemin de la page. Exemple pour `https://exemple.fr/services/contact/` : `wp-content/cache/celeris/exemple.fr/services/contact/index-https.html` (`index.html` en http), avec sa version compressée `index-https.html.gz` pour nginx. Une page envoyée avec un en-tête `X-Robots-Tag` (site non indexable, préproduction) est enregistrée sous `index-https.noindex.html.php`, toujours servie par PHP. Les fichiers de travail (`.headers.php` : en-têtes de sécurité ; `.nonces.php` : jetons ; `.noindex.html.php`) commencent par `<?php __halt_compiler();` : demandés par leur adresse, ils ne renvoient rien, même sans règle du serveur. La liste des pages en cache, avec leur date et leur taille, est dans **Celeris › Pages en cache**.

Les fichiers et dossiers créés dans `wp-content/cache/celeris/` reçoivent les droits `FS_CHMOD_FILE` / `FS_CHMOD_DIR` s'ils sont définis dans `wp-config.php`, sinon 644 / 755, quel que soit le masque de création de PHP : le serveur web peut toujours les lire.

## Pour les développeurs

### Organisation du code

```
celeris-cache.php          Point d'entrée, autoloader, déclaration HPOS
templates/                 Modèle du drop-in advanced-cache.php
src/Engine/                Moteur du cache, chargé AVANT WordPress (aucune fonction WP)
src/                       Réglages, configuration, drop-in, vidage, cycle de vie
src/Optimizer/             Optimisations du HTML (polices, CSS, JS, médias, YouTube)
src/Preload/               Préchargement du cache et des liens
src/Maintenance/           Nettoyage de la base, Heartbeat
src/Compat/                Compatibilités automatiques (interface Integration)
src/Recipes/               Recettes de compatibilité : catalogue, détection, calcul des ajouts, assistant (recette du site)
recipes/                   Recettes livrées : services externes seulement (un fichier JSON par service)
src/Admin/                 Interface (page unique) et API REST celeris/v1
assets/                    CSS et JS de l'interface, chargeur des scripts retardés
languages/                 Traduction française (.po / .mo) et compilateur
tools/                     Outils de développement, exclus de l'archive distribuée
```

### Modules de compatibilité

Un module (`src/Compat/`, interface `Integration`) adapte Celeris à un thème ou à un plugin précis. Il est déclaré dans `Compat\Registry` et ne s'active que si sa méthode `isAvailable()` détecte le thème ou le plugin concerné (constante, fonction ou classe) : sur les autres sites, il n'est pas chargé.

Règles à respecter pour tout module, existant ou nouveau :

1. **Le moteur ne dépend jamais d'un module.** Un module agit uniquement par les filtres documentés du moteur (`celeris_delay_js_exclusions`, `celeris_rucss_safelist`, `celeris_lcp_backgrounds`…). Si un besoin n'a pas de filtre, on ajoute un filtre générique au moteur, jamais une condition sur un thème ou un plugin.
2. **Un module ne corrige qu'une incompatibilité constatée et vérifiée** sur le thème ou le plugin réel (version notée dans le commentaire du module). Pas de règle par confort ou par supposition.
3. **Toute exclusion « de confort » reste désactivable** par l'utilisateur : exclusions du retardement via `celeris_delay_js_exclusions`, coupées par le réglage `delay_js_module_exclusions`. Seules les obligations légales ou les fonctions indispensables passent par les filtres toujours appliqués : `celeris_delay_js_required_exclusions` (bannière de consentement), `celeris_scripts_optimize_page` (pages de paiement).
4. **Un mécanisme générique est toujours préféré** quand il existe : attribut `data-celeris-nodelay`, classes `no-lazy` / `skip-lazy`, listes d'exclusion et liste de sécurité des réglages. Un module n'est justifié que si ces moyens ne suffisent pas ou imposeraient à chaque utilisateur de trouver lui-même la bonne règle.

### Recettes

Format d'une recette (`recipes/<id>.json`, nom du fichier = identifiant). Celeris ne livre que des recettes de type `service` ; les types `plugin` et `theme` restent acceptés pour une recette ajoutée par le filtre `celeris_recipes` (extension ou site qui fournit la sienne) :

```json
{
  "id": "plugin-exemple",
  "type": "plugin",
  "name": "Nom affiché",
  "detect": { "plugin": "dossier/fichier-principal.php" },
  "verified": { "version": "1.2.3", "date": "2026-12-01", "source": "fichier du plugin qui justifie la recette" },
  "summary": "Phrase en anglais (traduite dans le .po) : ce qui se passe quand la recette est activée, et son coût éventuel.",
  "without": "Phrase en anglais (traduite dans le .po) : ce qui se passe quand elle est désactivée.",
  "speed": "slower",
  "adds": { "delay_js_exclusions": ["mot-clé"], "rucss_safelist": ["classe-*"] },
  "wp_rocket": ["identifiant d'une exclusion « en un clic » de WP Rocket (facultatif)"]
}
```

- `type` : `plugin` (`detect.plugin`), `theme` (`detect.theme` : dossier du thème parent ou enfant) ou `service` (sans `detect`, toujours proposé) ; `verified.version` obligatoire sauf pour un service.
- `without` et `speed` : obligatoires pour une recette livrée (facultatifs pour une recette ajoutée par le filtre `celeris_recipes`). `speed` : `faster` (la page s'affiche plus tôt), `light` (coût négligeable) ou `slower` (des scripts s'exécutent pendant le chargement). Affichés dans la section Compatibilité (« Activé (recette appliquée) : », « Désactivé (optimisé) : », étiquette de vitesse « Si activé : … »).
- `adds` : seulement `delay_js_exclusions`, `js_exclusions`, `css_exclusions`, `css_async`, `lazyload_exclusions`, `rucss_safelist`, `lazy_render_markers`.
- `pages_containing` (facultatif) : textes dont l'un doit figurer dans le HTML de la page pour que la recette s'y applique (par exemple l'identifiant d'un script que le plugin ne charge que sur certaines pages). Choisir un texte qui ne peut pas apparaître ailleurs (pas un nom de classe, présent aussi dans les feuilles de style écrites dans la page). Interdit avec `js_exclusions` et `lazy_render_markers`, décidés avant que la page soit écrite.
- Refusés : mots-clés trop larges (`jquery`, `js`, `wp-content`…), adresses complètes, fichiers générés pour un site (`uploads/…<domaine>….js`). Une recette invalide est ignorée et signalée dans la section Compatibilité.
- Contrôle : `php tools/check-recipes.php` (code de sortie 1 en cas d'erreur).

Règles de rédaction :

1. Service seulement (aucune recette livrée pour un thème ou une extension : l'assistant s'en charge sur chaque site). Mots-clés vérifiés sur le code réel du service, date notée dans `verified`.
2. Testée sur un site de développement, avec et sans la recette : l'élément concerné fonctionne avant le premier geste, le reste reste optimisé.
3. Mots-clés les plus courts possible sans être trop larges.
4. Jamais rien de propre à un site.
5. Ajoutée aux notes de version (`NOTES-DE-VERSION.md`) et à l'historique.

Un module (code) n'est justifié que pour ce qu'une recette ne peut pas faire : sécurité, droit, contenu périmé, besoin de PHP.

### Mesurer les performances

`tools/bench.mjs` lance Lighthouse en ligne de commande (profils mobile et ordinateur), plusieurs passages par page, et retient la médiane : score, FCP, LCP, TBT, CLS, Speed Index, TTFB, élément LCP et décomposition du LCP. Il nécessite Node 18 ou plus, Google Chrome et l'accès à npm.

```
node tools/bench.mjs --url https://exemple.test/ --runs 5 --profiles mobile,desktop --modes warm,cold
```

- `warm` : page déjà en cache ; `cold` : page générée à chaque passage (cache vidé par `--purge-cmd`, sinon contourné par un paramètre d'adresse unique).
- `--config "nom=commande"` (répétable) compare des configurations : la commande (WP-CLI par exemple) est lancée avant chaque série.
- Rapports JSON et récapitulatif (`summary.md`, `summary.json`) dans `bench-results/`.

Conventions : `declare(strict_types=1)` partout, comparaisons strictes, commentaires en français, chaînes traduisibles en anglais (text domain `celeris-cache`).

Compatibilité PHP : le plugin accepte la version de PHP la plus récente **et la précédente** encore répandue sur les serveurs, actuellement 8.1. Ne pas utiliser de syntaxe ni de fonction apparue après 8.1 (`readonly class`, types `true` / `false` / `null` seuls, types DNF, constantes dans les traits, extension `Random`…). Contrôle avant chaque version : `php -l` avec PHP 8.1 sur tous les fichiers et sur le drop-in généré, et recherche de `PHP_VERSION_ID` (le modèle `templates/advanced-cache.php.tpl` contient son propre seuil).

### Traductions

Après modification du fichier `languages/celeris-cache-fr_FR.po` :

```
php languages/compile-mo.php
```

### Filtres et actions

| Hook | Rôle |
|---|---|
| `celeris_cache_excluded_paths` | Chemins exclus du cache (expressions régulières partielles). |
| `celeris_cache_rejected_cookies` | Cookies (préfixes) qui empêchent le cache. |
| `celeris_cache_store_page` | Autoriser ou refuser l'enregistrement d'une page. |
| `celeris_cache_post_urls` | URL à vider quand un contenu change. |
| `celeris_cache_localized_urls` | URL dans les autres langues, calculées par une extension (aucun module ne l'utilise depuis 1.9.0 : les traductions passent par les liens `hreflang`). |
| `celeris_cache_alternate_urls` | Versions d'une page dans les autres langues lues dans ses liens `hreflang`, retenues pour le vidage et le préchargement. Second argument : adresse de la page. |
| `celeris_cache_global_post_types` | Types de contenus qui vident tout le cache. |
| `celeris_cache_shared_content_edit` | Modification d'un contenu sans page à lui qui vide tout le cache (booléen, contenu). |
| `celeris_cache_global_options` / `celeris_cache_global_option_prefixes` | Options qui vident tout le cache. |
| `celeris_optimize_page` | Désactiver les optimisations sur une page. |
| `celeris_scripts_optimize_page` | Désactiver scripts différés et retardés sur une page (jamais appelé pour une page personnelle, déjà exclue). |
| `celeris_vitals_path_daily_limit` | Nombre maximal de mesures des visiteurs enregistrées par jour pour une même page (500 par défaut), dans la limite du jour (`celeris_vitals_daily_limit`, 5000). |
| `celeris_status_checks` | Contrôles ajoutés à l'état de l'installation (tableau de bord), chacun `key`, `label`, `ok`, `help` ; utilisé par le module WooCommerce (géolocalisation). Ils ne changent pas l'état du cache de pages. |
| `celeris_delay_js_exclusions` | Mots-clés des scripts jamais retardés, ajoutés par les modules pour l'affichage sans interaction (désactivables : « Retarder aussi les scripts gardés par les modules de compatibilité »). Second argument : HTML de la page traitée, pour limiter une exclusion aux pages qui en ont besoin ; chaîne vide dans l'administration (liste de toutes les exclusions possibles). |
| `celeris_consent_script` | Script reconnu comme celui d'une bannière de consentement, jamais retardé (booléen, adresse, identifiant). |
| `celeris_delay_js_required_exclusions` | Mots-clés des scripts jamais retardés quel que soit ce réglage (bannière de consentement, scripts déclarés indispensables par un thème). |
| `celeris_lazyload_fold` | `false` : pas de limite du premier écran pour le chargement différé des images (seul le nombre d'images chargées immédiatement compte). |
| `celeris_image_format_sources` | Types d'image convertis au format WebP / AVIF choisi (`image/jpeg` par défaut). |
| `celeris_optimized_html` | HTML final, avant envoi et mise en cache. |
| `celeris_optimizer_settings` | Réglages appliqués à une page (après les recettes) ; utilisé par l'assistant de compatibilité. |
| `celeris_preload_urls` / `celeris_preload_max_urls` | Liste et nombre maximal d'URL préchargées. |
| `celeris_cache_page_nonces` | Actions des jetons de sécurité présents dans une page (limite sa durée de vie). |
| `celeris_cache_vary_allowed` | En-têtes de la demande qu'une page peut citer dans `Vary` tout en étant mise en cache (à n'ajouter que s'ils ne changent pas la page). |
| `celeris_local_ssl_verify` | Vérification du certificat pour les demandes du site à lui-même : `true` ou `false` pour l'imposer, `null` (défaut) pour l'essai automatique (vérifié si le certificat du site est accepté). |
| `celeris_vitals_daily_limit` | Nombre maximal de mesures Core Web Vitals enregistrées par jour (5 000). |
| `celeris_vitals_address_limit` | Mesures Core Web Vitals acceptées d'une même adresse IP (ou d'un même bloc IPv6 /64) par tranche de 10 minutes (30 ; 0 : sans limite). |
| `celeris_vitals_address_path_limit` | Mesures d'une même adresse IP gardées avec leur image principale, par page et par tranche de 28 jours (2 ; 0 : sans limite). Au-delà, la mesure est gardée sans son image. À garder sous la moitié de 5 (mesures nécessaires au choix de l'image) : une seule adresse ne doit pas pouvoir choisir l'image. |
| `celeris_lcp_backgrounds` | Images de fond du premier écran déclarées ailleurs que dans un attribut `style` ou un bloc `<style>` de la page (feuille externe d'un thème, par exemple) : liste de `['offset' => position dans le segment, 'url' => …]`. |
| `celeris_lazy_render_skip_markers` | Textes qui, présents dans une section, la gardent hors du rendu différé (animations au défilement, compteurs). Par défaut, mots courants de ces effets : `animat`, `counter`, `data-scroll`, `reveal`, `parallax`, `fade`, `zoom-in`, `slide-in`, `flip-`. |
| `celeris_rucss_safelist` | Classes et identifiants dont les règles sont toujours gardées lors du retrait du CSS inutilisé (« * » final : préfixe). |
| `celeris_rucss_exclusions` | Feuilles (mots-clés de l'adresse ou de l'identifiant) jamais réduites. Contient par défaut le vocabulaire du consentement. |
| `celeris_css_inline_exclusions` | Feuilles jamais intégrées dans la page. |
| `celeris_consent_priority` | Laisser les scripts de consentement à leur place d'origine (remplace `celeris_complianz_priority`, retiré en 1.14.0). |
| `celeris_recipes` | Recettes ajoutées par un développeur (tableaux au format des fichiers JSON), validées comme celles du plugin. |
| `celeris_db_protected_post_types` | Types de contenus jamais supprimés par le nettoyage (commandes : module WooCommerce). Les contenus d'un type non déclaré (extension désactivée) ne sont jamais supprimés non plus. |
| `celeris_heartbeat_is_editor` | `true` : l'écran d'administration courant modifie un contenu (verrou par Heartbeat), Heartbeat y suit le réglage de l'éditeur. |
| `celeris_login_urls` | Adresses des pages de connexion, en plus de `wp-login.php` et des adresses reconnues à leurs mots (diagnostic du préchargement). |
| `celeris_cache_purged_all` / `celeris_cache_purged_url` / `celeris_cache_purged_tree` / `celeris_cache_purged_expired` | Actions après un vidage (relancent le préchargement si la relance automatique est active). |

Un script peut demander à ne jamais être retardé avec l'attribut `data-no-delay`. Plus généralement, tout attribut dont le nom se termine par `no-delay`, `nodelay`, `no-defer`, `no-optimize`, `nooptimize` ou `noptimize` (après un tiret ou en début de nom : `data-no-optimize`, `data-noptimize`, `data-no-defer`, `data-<outil>-nooptimize`…) est respecté, quel que soit l'outil qui l'a prévu ; aucune liste de noms d'outils (une valeur `0` ou `false` est ignorée ; `data-cfasync`, très répandu sur des scripts de statistiques, ne l'est pas) ; une image, une iframe ou un élément à image de fond à ne jamais être différé avec `data-no-lazy` ou la classe `no-lazy`.

## Historique

### 1.70.11

- Audit de sécurité de la 1.70.10 (aucun constat moyen ou plus).
- G-01 : `PageCache::canonicalUrl()` couvre la page des articles (`is_home()` avec une page demandée) : ses variantes (`/blog-/`, `/blog~/`), affichées par WordPress sans redirection, ne sont plus mises en cache (`non-canonical`). Vérifié sur le site de test avec une page des articles posée par un fichier temporaire : adresse réelle mise en cache, trois variantes refusées.
- G-02 : limite des images principales par adresse et par page passée d'un jour à une tranche de 28 jours (`Beacon::pathWindow()`), 2 par défaut : sur 28 jours glissants, une adresse en fournit au plus 4, sous les 5 mesures nécessaires au choix (`Store::LCP_MIN_SAMPLES`). Compteurs `celeris_vp_` de la 1.70.10 supprimés à la mise à jour (noms à tranche d'un jour, jamais retirés par le nettoyage). Texte de confidentialité modifié. Vérifié : 2 acceptées puis refusées, anciens compteurs supprimés.
- G-03 : `Beacon::addressId()` ramène à l'IPv4 les adresses `::ffff:a.b.c.d` et NAT64 `64:ff9b::/96` (sinon toutes partageaient le même /64). Vérifié par appel direct.
- G-04 : `Urls::verifyLocalSsl()` : un certificat accepté une fois est retenu (option `celeris_local_ssl_seen`) et toujours vérifié ensuite ; un refus ultérieur fait échouer les demandes et ajoute une ligne à l'état de l'installation (`Urls::localSslBroken()`). Autre échec de l'essai (délai) : vérification gardée, nouvel essai dans une heure. Option retirée au changement de domaine et à la désinstallation. Vérifié avec des réponses simulées (refus, délai, accepté puis refusé, filtre).
- G-05 : règles Apache des copies compressées : `Content-Encoding` et type HTML seulement pour une copie atteinte par les règles de Celeris (variable `CELERIS_SERVED` / `REDIRECT_CELERIS_SERVED`), `ForceType application/gzip` sinon. Vérifié sur un Apache 2.4 d'essai (règles en contexte de dossier) : copie servie en HTML compressé (HIT), fichier du même nom ailleurs et copie demandée directement en `application/gzip`.
- G-07 : `purgeAll()`, `purgeTree()` et `purgeExpired()` sans effet si l'hôte du site n'est pas reconnu (le dossier du cache entier aurait été visé). Non testé (lecture du code).
- G-08 : import WP Rocket : valeurs non textuelles ignorées, sans avertissement PHP. Vérifié.
- Non retenus : G-06 (écritures simultanées de `.htaccess` par une autre extension, cas rare), G-09 (adresse sans hôte acceptée, jamais utilisée).

### 1.70.10

- Audit de sécurité de la 1.70.9, F-01 (mesures Core Web Vitals) : quotas du jour contrôlés avant tout compteur par adresse (`Store::quotaReached()`, simple lecture), un envoi refusé n'écrit plus rien en base. Limite par adresse abaissée de 60 à 30 par 10 minutes (4 320 par jour, sous le quota de 5 000). Nouvelle limite par adresse, par page et par jour (`Beacon::withinPathLimit()`, 3, filtre `celeris_vitals_address_path_limit`) : au-delà, mesure gardée sans `lcp_src`, un seul poste ne choisit plus l'image préchargée. Compteurs `celeris_vp_<jour>_<empreinte>` nettoyés par la tâche horaire et à la désinstallation ; compteur commun `Beacon::countUnder()`. Texte de la politique de confidentialité mis à jour.
- F-02 : `Preloader::kick()` n'envoie plus la clé de préchargement quand `Urls::verifyLocalSsl()` est faux ; WP-Cron et l'écran d'administration prennent le relais. Clé interne du diagnostic et du préchargement des pages inchangée.
- F-04 : garde `ABSPATH` en tête de `src/Engine/PageCache.php` et `src/Engine/Request.php`.
- F-05 : témoin des en-têtes de sécurité renommé `.security-headers.php`, écrit avec `PageCache::FILE_GUARD` ; l'ancien `.security-headers-php` est supprimé à la prochaine écriture, un témoin sans protection est ignoré à la lecture. `.htaccess` « Require all denied » écrit dans `wp-content/celeris-cache-config/` par `Config::write()`, recréé par `Lifecycle::maybeUpgrade()` s'il manque (sous nginx, la garde `ABSPATH` des fichiers suffit).
- F-03 (`X-Forwarded-Proto`) : non modifié, déjà protégé par `is_ssl()`.

### 1.70.9

- Audit externe, CC-06 : `Urls::verifyLocalSsl()` vérifie le certificat dès que l'accueil répond avec vérification (essai `wp_remote_head`, résultat gardé un jour dans le transitoire `celeris_local_ssl` ; échec de certificat → sans vérification un jour, autre échec → une heure). `https_local_ssl_verify` à true l'impose ; nouveau filtre `celeris_local_ssl_verify` (true, false ou null). Préchargement en parallèle : `verify` et autorités de WordPress (`ca-bundle.crt`) appliqués à chaque sous-requête par `curl.before_multi_add` (en mode multiple, Requests ne les appliquait pas : la vérification demandée échouait même avec un certificat valide) ; sans la classe des crochets, retour aux requêtes une par une. Vérifié : site autosigné → sans vérification, pages 200 ; vérification forcée → refus (cURL 60) ; certificat public valide en parallèle → 200, certificat autosigné public → refus.
- Relecture des parcours cités par la veille publique de l'audit (téléchargement des polices Google, suppression de dossiers) : domaines fixés sans redirection, noms filtrés, signature des polices contrôlée ; chemins de vidage normalisés, `..` refusé. Vérifié sous Windows : un segment `.. ` (espace ou point final) ne remonte pas d'un dossier. `Filesystem::deleteTree()` : jonction Windows (ni lien ni dossier pour PHP) retirée par `rmdir` si `unlink` échoue ; vérifié : dossier supprimé, fichier de la cible intact.

### 1.70.8

- Correction de la 1.70.7 sous nginx : l'extrait des pages et le bloc du cache navigateur avaient chacun un `expires` dans `server { }` (nginx refusait la configuration). L'extrait des pages calcule `$celeris_page_expires` (durées du cache navigateur reprises par `BrowserCache::nginxTypeLines()` si actif, `epoch` pour une copie servie) et `Nginx::locationSnippet()` ajoute `expires $celeris_page_expires;` dans `location /`. Vérifié avec nginx 1.30.4 (et `nginx -t` en 1.22.0), les deux blocs dans un ordre puis dans l'autre, et le bloc du cache navigateur seul : pages `no-cache`, CSS un an, dossiers `deny all` en 403. Message « règles nginx à recopier » (partie pages) pour les sites mis à jour sous nginx avec « Servir les pages par nginx » (`celeris_nginx_legacy_pages`).
- Audit externe, CC-08 : règle mobile de nginx alignée sur `Request::isMobile()` (un `Sec-CH-UA-Mobile` non vide décide seul). `Vary: User-Agent, Sec-CH-UA-Mobile` proposé en commentaire (`add_header Vary $celeris_vary;`, variable remplie seulement pour une copie servie) : actif, il masque les `add_header` du bloc `http`. Vérifié : valeur atypique → version ordinateur ; `?1` → mobile ; ligne activée → `Vary` sur les pages servies seulement.
- Audit externe, CC-05 (WebP nginx) : `NginxServe::checkWebp()` relève sur l'accueil `NginxServe::IMAGE_HEADERS` (HSTS, `X-Content-Type-Options`, `Cross-Origin-Resource-Policy`), les enregistre (`celeris_nginx_image_headers`, valeurs sans `"`, `\`, `$`, accolade ni caractère de contrôle) et signale ceux absents de l'image ; `WebpCopies::nginxRules()` les reprend en `add_header … always`. Vérifié sur nginx : images JPEG et WebP avec HSTS et `nosniff`.
- Audit externe, CC-10 : compteur par adresse des mesures Core Web Vitals augmenté en une opération (`wp_cache_incr` avec cache d'objets, sinon `INSERT … ON DUPLICATE KEY UPDATE` conditionnel dans les options, tranche de 10 minutes dans le nom, nettoyage horaire) ; quotas par jour et par page comptés sous `GET_LOCK` de MySQL. Vérifié : 12 processus simultanés, limite 5 → 5 mesures (12 avant) ; mesures ordinaires reçues (204, enregistrées). Non testé : le chemin du cache d'objets persistant.

### 1.70.7

- Audit externe, CC-03 : `BrowserCache::nginxRules()` sans `location` par expression, qui l'emportaient sur les `location` par préfixe du site (deny, internal) : `set $celeris_expires off;`, un `if ($uri ~* …)` par famille, `expires $celeris_expires;` au niveau du serveur (variable recalculée à chaque redirection interne). Vérifié avec nginx 1.30.4 (et `nginx -t` en 1.22.0) : avant, fichiers d'un dossier `deny all` servis (200) ; après, 403 ; CSS public un an, JPEG/WebP inchangés, adresse `.css` passée à PHP sans durée. Message « règles nginx à recopier » pour les sites mis à jour depuis une version antérieure (`celeris_nginx_legacy_browser`, levé par le contrôle des règles nginx). Le bloc WebP garde sa `location` (adresses limitées aux dossiers année/mois de la médiathèque).
- Audit externe, CC-01 : `Vary` sur un en-tête hors de `PageCache::VARY_ALLOWED` → raison `vary-unknown`, page non enregistrée ; filtre `celeris_cache_vary_allowed`. Vérifié : `Vary: CF-IPCountry` refusé, `Accept-Encoding, Origin` mis en cache, en-tête ajouté par le filtre mis en cache.

### 1.70.6

- Audit de sécurité externe de la 1.70.4 : constats vérifiés dans le code, corrections des points confirmés (détail et constats non retenus dans l'audit, hors dépôt).
- `PageCache::serve()` : en-têtes de sécurité du même nom renvoyés avec `header($line, false)` après le premier (deux CSP). Vérifié : HIT servi par PHP avec les deux `Content-Security-Policy`.
- `keepSecurityHeader()` : en-tête trop long ou trop nombreux → raison `security-headers`, page non enregistrée ; `writeSecurityHeaders()` rend un booléen, page non enregistrée si le fichier n'est pas écrit. Vérifié : page à 11 en-têtes non mise en cache, raison affichée.
- `PageCache::store()` : ordre jetons, en-têtes, `.htaccess` d'Apache, `.gz`, page ; contrôle du vidage après la page qui retire aussi le `.gz` (Apache choisissait un `.gz` resté seul). Vérifié : `.gz` identique à la page.
- `Styles::loadAsync()` et `GoogleFonts` : liens avec `integrity` laissés tels quels. Vérifié pour le CSS différé ; non vérifié en page pour Google Fonts.
- `Preloader` : clé lue par `get_body_params()`, `redirection => 0`. Vérifié : clé dans le corps 204, dans l'adresse 401.
- `ApacheServe` : `Header merge Vary Sec-CH-UA-Mobile` avec la version mobile séparée. Vérifié avec Apache 2.4.68 : `Vary: User-Agent,Accept-Encoding,Sec-CH-UA-Mobile`.

### 1.70.5

- En-têtes de sécurité des copies servies par Apache : `PageCache::writeApacheHeaders()` écrit, dans le dossier de la page, un `.htaccess` recalculé à chaque enregistrement à partir des fichiers `.headers.php` des variantes (`index`, `-https`, `-mobile`), supprimé s'il n'y en a plus. Chaque groupe est limité à l'adresse exacte de sa copie (`<If "%{REQUEST_URI} in { '…/index-https.html', '…/index-https.html.gz' }">`), car un `.htaccess` vaut aussi pour les sous-dossiers (pages enfants). `%` doublé ; valeur contenant `\`, `${` ou un caractère de contrôle non écrite (signalée par l'état de l'installation) ; adresse du dossier contenant `'`, `"`, `%`, `$`, `{` ou `}` : pas de fichier. Nouvelle clé de configuration `apache_cache_url` (vide sans service par Apache). Vérifié avec Apache 2.4.68 : bloc Celeris réel, copies servies par Apache (`X-Celeris-Server: apache`) avec leurs en-têtes, ordinateur et mobile, compressées ou non ; valeurs entre guillemets, `%`, deux `Content-Security-Policy` ; page enfant sans les en-têtes du parent ; dossier avec espace. Vérifié aussi avec `AllowOverride FileInfo` seul (déjà nécessaire aux règles de réécriture). Non vérifié : hébergeur qui donne à `wp-content` des droits plus restreints que ceux de la racine du site.
- `Purger::purgeAll()` retire les résultats gardés du contrôle des en-têtes de sécurité.
- Textes du réglage `cache_security_headers_php` et de l'aide de l'état de l'installation (cas Apache, coût mesuré) ; ligne `Header always set` avec `%%` au lieu de « valeur à écrire à la main ».

### 1.70.4

- Audit de non-régression des versions 1.69.0 à 1.70.3 (deux relectures indépendantes, constats vérifiés) : aucune faille, régressions corrigées.
- Attributs des balises remplacées (`Styles::ATTRS`, `YouTube::IFRAME_REGEX`, `Scripts::deferInline`) : valeurs entre guillemets jamais au-delà d'un `<`. Avec `"[^"]*"`, un guillemet orphelin faisait parcourir toute la page (« JIT stack limit exhausted » dès environ 220 Ko) et `(string) null` vidait la page, que le garde-fou de l'optimiseur remplaçait par l'original : plus aucune optimisation, sans message. Les appels rendent maintenant `?? $html` (étape sautée seule). Une valeur qui contient une balise (`title="a><img …>"`) n'est pas remplacée : la balise reste telle quelle (protection de la 1.69.0 conservée) ; une apostrophe dans une valeur sans guillemets ne fait plus disparaître le contenu suivant. Vérifié : 1,2 Mo avec guillemet orphelin en 1 ms ; sur le site de test, page de 500 Ko avec une telle balise optimisée comme sans elle (29 scripts retardés, 4 feuilles intégrées).
- `Html::headEnd()` : parcours par `strpos` (plus d'expression sur tout l'en-tête : un élément de plus d'1 Mo dépassait la limite de retour arrière), `<!-->` reconnu, `<style-xxx>` n'est plus pris pour `<style>`, et repli sur la première balise `</head>` pour un document mal formé. Chargeur des scripts retardés sans `</head>` : après `<head>` ou le doctype, jamais avant (mode de compatibilité). Vérifié sur 7 cas (JSON, script non fermé, style de 1,5 Mo, commentaire vide, attribut contenant `<script>`, élément personnalisé).
- Garde-fou du `.htaccess` (régression de la 1.70.1) : mesure de l'accueil seulement quand le bloc change (`update()`), plus dans `sync()` ; « injoignable » seulement si les deux demandes échouent ; mesure réutilisée pour le bloc sans service ; pas de contrôle d'après l'écriture sans mesure possible ; `isWritten()` compare avec le bloc attendu ; transitoire retiré à l'enregistrement des réglages (nouvel essai) ; refus de la seule règle de protection → désactivation du service par Apache, pas du cache navigateur déjà inactif. Vérifié (Apache simulé) : bloc inchangé 0 requête, écriture 4, site injoignable 4 avec bloc sans service, demande lente seule → service écrit.
- Contrôle des en-têtes de sécurité : jamais pendant l'affichage de la page de réglages (`Status::collect(false)`, `pending`, contrôle lancé par le script après l'affichage) ; délai 5 s ; sauté si le site est injoignable ; chemin réencodé ; valeur contenant `$` (nginx) ou `%` (Apache) non recopiée. Vérifié : rendu 42 ms (contrôle reporté), API 1,2 s à froid.
- Mesures : IPv6 regroupée par /64 pour la limite par adresse ; schéma 3, marques recalculées en PHP par chemin distinct (la formule SQL de la 1.70.3 ne traitait ni les caractères encodés ni les barres doublées). Vérifié : chemins encodé, à barres doublées et sans barre finale migrés avec la bonne marque.
- Désinstallation : transitoires `celeris_sec_headers_*` supprimés ; suppression des copies WebP protégée (`try`).

### 1.70.3

- Audit de sécurité de la 1.68.0, suite (F-04 : mesures des visiteurs falsifiables). Marque de page `Store::pathHash()` : chemin normalisé (`Request::normalizePath()`, caractères décodés, barres doublées retirées) sans barre finale, utilisée pour le quota par page, l'enregistrement et les images LCP ; chemin enregistré sans barres doublées ; schéma 2 de la table, marques des mesures existantes recalculées (`MD5(TRIM(TRAILING '/' FROM path))`). Limite par adresse IP (`Beacon::withinAddressLimit()`, 60 mesures par 10 minutes, filtre `celeris_vitals_address_limit`) : compteur transitoire nommé par une empreinte HMAC de l'adresse (clé du site), jamais l'adresse elle-même ; transitoires retirés à la désinstallation. Revient sur l'examen de la 1.66.0 (« une limite par adresse IP couperait les vraies mesures derrière un proxy ») : 60 par 10 minutes dépassent le quota du jour, seule une pointe est coupée. Texte de la politique de confidentialité complété. Vérifié sur le site de test : 5 formes de l'accueil avec une limite de 3 → 3 mesures, une seule marque ; 8 envois d'une même adresse avec une limite de 5 → 5 mesures, une autre adresse acceptée ensuite ; mesures et compteurs d'essai supprimés ; schéma passé de 1 à 2.

### 1.70.2

- Audit de sécurité de la 1.68.0, suite (F-10) : la page analysée par l'assistant s'exécute dans un cadre de même origine que l'écran de Celeris, avec la session de l'administrateur. Pas d'isolation technique : une autre origine ou un cadre « bac à sable » sans `allow-same-origin` priverait les scripts de leurs cookies et de leur stockage (différences fausses), et un `sandbox` partiel ou un jeton masqué se contournent (le script de la page peut appeler l'administration avec la session). La mise en garde de l'écran de l'assistant le dit désormais explicitement (scripts exécutés avec la session d'administrateur, comme lors d'une visite connectée ; un script malveillant pourrait agir au nom de l'administrateur) ; traduction française corrigée.

### 1.70.1

- Audit de sécurité de la 1.68.0, suite (F-06) : garde-fou du `.htaccess` aveugle quand le site ne peut pas se joindre lui-même (code 0, jugé sain avant comme après l'écriture). `BrowserCache::sync()` demande l'accueil avant d'écrire quand le service par Apache est actif : injoignable → bloc écrit sans les règles du service (`apacheRules(false)`), transitoire `celeris_htaccess_unverified` (« apache », un jour) et message d'administration. Écriture sans contrôle du cache navigateur ou des règles WebP : transitoire « blind » et message demandant de vérifier le site. Transitoire retiré à la première écriture contrôlée ; il suspend aussi la réécriture automatique de `Lifecycle` (sinon deux demandes à chaque page de l'administration). Vérifié sur le site de test (Apache simulé, demandes vers le site bloquées) : bloc écrit sans `CELERIS_HTTPS` avec le cache navigateur, transitoire « apache » ; site de nouveau joignable → service écrit, transitoire retiré ; `.htaccess` du site de test remis à l'identique. Non vérifié sur un vrai Apache.

### 1.70.0

- Audit de sécurité de la 1.68.0, suite (F-03, F-05, F-11).
- Paramètres ignorés : toute requête portant un paramètre ignoré avec une valeur n'enregistre plus la page générée (raison `ignored-param`, `PageCache::$ignoredWithValue`) ; la copie existante reste servie. Remplace la recherche de la valeur dans la page (plus de 3 caractères, telle quelle, HTML, URL, JSON), contournable par une valeur courte ou transformée, ou lue par `filter_input()` / `REQUEST_URI` d'origine. Vérifié sur le site de test : page absente + `?utm_source=abc` → `MISS ignored-param`, rien d'enregistré ; page en cache + même paramètre → `HIT` ; `?utm_source=` vide → enregistrée.
- Scripts retardés : jeton aléatoire par page générée (`Scripts::delayToken()`), porté par chaque script retardé (`data-celeris-delay`) et par le chargeur (`data-token`) ; `delay.js` ne sélectionne que `script[type="celeris/delay"][data-celeris-delay="<jeton>"]`. Un `<script type="celeris/delay">` injecté par une faille d'une autre extension n'est plus exécuté au premier geste. Vérifié dans Chrome sans interface (délai d'une seconde) : script retardé portant le jeton exécuté, script injecté sans jeton non exécuté ; 28 scripts retardés de la page marqués du jeton ; jeton différent à chaque génération.
- Assistant : jeton d'analyse lié à un cookie `celeris_probe` (HttpOnly, SameSite=Strict, chemin du site) posé au début de l'analyse, dont seule l'empreinte est gardée ; l'adresse d'analyse relevée dans un journal ou des statistiques ne suffit plus. Validité de 15 minutes renouvelée à chaque page analysée, 2 heures au plus ; cookie retiré en fin d'analyse. Vérifié sur le site de test : adresse sans cookie ou avec un mauvais cookie → page normale ; bon cookie → mode analyse ; durée maximale dépassée → refus et jeton retiré. Non vérifié : analyse complète dans le navigateur de l'administration.

### 1.69.2

- Ligne « en-têtes de sécurité » de l'état de l'installation indépendante du témoin du cache (retiré à chaque vidage : la croix disparaissait sans correction). `Status::compareSecurityHeaders()` demande la page notée par le moteur (sinon l'accueil) avec un paramètre inconnu (générée par PHP) pour relever les en-têtes de sécurité envoyés et leurs valeurs, puis deux fois sans paramètre ni cookie (la seconde est la copie du serveur) ; seuls les en-têtes absents de la copie sont signalés. Aide affichée sous la ligne (`.cel-check-help`) : réglage à activer, ou lignes `Header always set` (Apache) / `add_header … always;` (nginx) avec les valeurs relevées, guillemets et barres obliques inverses échappés. Résultat gardé 10 minutes. `PageCache::SECURITY_HEADERS` devenue publique. Vérifié sur le site de test (nginx) avec une extension d'essai temporaire envoyant `X-Frame-Options` et `Referrer-Policy` : après vidage complet, ligne rouge avec les deux noms et les lignes nginx ; page dont la copie porte les en-têtes : ligne verte ; extension d'essai retirée. Non vérifié : variante Apache sur un serveur réel, affichage dans un navigateur.

### 1.69.1

- En-têtes de sécurité des pages servies par Apache ou nginx : le témoin `.security-headers-php` du dossier du domaine garde les noms des en-têtes envoyés par PHP (lignes `h:`) et jusqu'à 5 pages concernées (lignes `p:`), réécrit seulement s'il change (`PageCache::noteUnprotected()`). L'état de l'installation affiche les noms manquants et, en info-bulle, les pages ; il demande deux fois une page concernée sans cookie (la seconde est servie par le serveur) et ne signale que les en-têtes absents de la réponse : un en-tête déclaré dans le `.htaccess` ou le bloc `server` fait passer la ligne au vert (`Status::securityHeadersCheck()`, résultat gardé une heure, clé selon le contenu du témoin). Vérifié sur le site de test : fusion du témoin, en-têtes présents (ligne verte), absents (ligne rouge avec leurs noms), témoin d'avant cette version (message d'origine). Non vérifié sous Apache ni dans un navigateur.

### 1.69.0

- Audit de sécurité indépendant de la 1.68.0 (quatre relectures séparées : moteur, administration, règles serveur, optimisations), constats vérifiés puis corrigés :
- Variantes d'adresse des archives : la règle `non-canonical` (adresse nettoyée par WordPress, même contenu) s'applique aussi aux catégories, étiquettes, taxonomies et auteurs, comparés à `get_term_link()` / `get_author_posts_url()`, numéro de page retiré (`PageCache::canonicalUrl()`). Avant, `/category/x-/`, `/category/x~~/`… avaient chacune leur copie : disque rempli par un visiteur, contenu retiré encore lisible, exclusions contournées. Vérifié sur le site de test : variantes en `MISS non-canonical`, archive et page d'auteur réelles en cache.
- nginx : bloc du cache navigateur précédé d'une consigne (après les règles `deny`/`internal` : nginx retient la première location par expression qui correspond, et un bloc placé avant servait les fichiers d'un dossier interdit) ; location WebP limitée à la racine d'uploads et aux dossiers année/mois, expression entre guillemets ; règle des fichiers de travail du cache étendue aux noms en `.php` de la 1.67.0. Vérifié sur une instance nginx 1.30 isolée : WebP servi pour `uploads/2026/12/`, JPEG pour un autre sous-dossier, 403 pour un dossier interdit déclaré avant et pour un fichier de travail.
- Service par Apache : aucune règle si le chemin du cache contient `%` ou `$` (lus par mod_rewrite comme des références `%1`/`$1` : réécriture vers un autre fichier, toutes les pages en 404).
- Garde-fou du `.htaccess` : codes de l'accueil relevés avant et après l'écriture ; un passage de 200 à 404 compte comme une panne. Réglage désactivé selon la partie présente (service par Apache, sinon images WebP, sinon cache navigateur) : avant, tout `RewriteCond` (aussi dans les règles WebP) désactivait le service par Apache même inactif, et le même bloc refusé était réécrit à chaque enregistrement. Messages par réglage (transitoire en liste). Logique vérifiée par essai des cas ; non essayé sur un hébergeur qui refuse des directives.
- Désinstallation : copies WebP supprimées (`WebpCopies::deleteAll()`).
- Insertions dans l'en-tête (chargeur du retardement, fonds, polices d'icônes, rendu différé, préchargement des fonds LCP) avant la vraie balise `</head>`, hors scripts, styles et commentaires (`Optimizer\Html::headEnd()`) : un `</head>` écrit dans un JSON-LD ne coupe plus le script. Remplacement des balises marquées (feuilles intégrées, chargées plus tard, CSS utile ; iframes YouTube ; scripts en ligne différés) avec des valeurs d'attributs lues entre guillemets : un `>` dans un attribut ne coupe plus la balise. Vérifié par essais isolés et sur les deux sites locaux (chargeur dans l'en-tête, feuilles intégrées, aucun marqueur restant).
- Fichiers `index.php` des dossiers et `.htaccess` nouveau créés sans écriture pour le groupe et les autres (`PageCache::writeSilence()`) ; `.htaccess` en lien symbolique : la cible est modifiée.

### 1.68.0

- Interrupteurs des recettes (section Compatibilité : recette du site et recettes des services) dans le sens attendu : **activé = recette appliquée**, désactivé = optimisé (recette non appliquée, état par défaut). Avant, ils suivaient la règle « activé = optimisé » de l'écran : on lançait l'assistant, on obtenait une recette, et il fallait désactiver son interrupteur pour l'appliquer ; un interrupteur activé laissait croire la recette appliquée. Cases sans `data-invert` ; réglage `recipes_enabled` inchangé (liste des recettes appliquées) : aucune migration, aucun changement sur les sites, seul l'affichage s'inverse. Lignes « Activé (recette appliquée) : » puis « Désactivé (optimisé) : » (`Page::recipeStates()`), étiquettes « Si activé : … », consignes de l'assistant, de la recette du site, de la confirmation de suppression, de l'avertissement de version et de l'introduction adaptées (18 chaînes). Les modules de compatibilité gardent « activé = module actif ». Vérifié sur le site de test : 8 interrupteurs de recettes sans inversion, textes nouveaux seulement, recette du site existante affichée désactivée (non appliquée), comme avant la mise à jour.

### 1.67.1

- Mise à jour en attente : Celeris installe une nouvelle version au chargement d'une page de l'administration (`admin_init`). Une page de réglages ouverte avant la mise à jour envoie ses actions par l'API, qui ne passe pas par `admin_init` : le drop-in restait celui de l'ancienne version, et « Vérifier les règles nginx » concluait à tort « Le cache est désactivé ou pas installé ». Les contrôles des règles nginx et du cache navigateur, et l'état de l'installation (`/status`), terminent d'abord la mise à jour en attente (`Lifecycle::maybeUpgrade()`, réservé aux administrateurs comme les autres routes). Vérifié sur le site de test : code passé en 1.67.1 sans recharger l'administration, contrôle nginx demandé par l'API → mise à jour faite, drop-in à jour, règles « Appliquées ».
- Réglages non enregistrés : « Vérifier les règles nginx » et « Vérifier à nouveau » (cache navigateur) contrôlent les réglages enregistrés (fichier témoin de l'interrupteur, cookies exclus…). Avec des changements pas encore enregistrés, ils affichent « Des réglages ont été modifiés sans être enregistrés : enregistrez-les d'abord » au lieu d'un résultat qui contredit l'écran (interrupteur affiché activé, contrôle « Interrupteur désactivé »). Non vérifié dans un navigateur (syntaxe du script contrôlée).

### 1.67.0

- Fichiers de travail du cache protégés sans règle du serveur : les fichiers lus seulement par PHP portent un nom en `.php` (`index….html.headers.php`, `index….html.nonces.php`, `index….noindex.html.php` et ses propres fichiers) et commencent par `<?php __halt_compiler();` (`PageCache::FILE_GUARD`). Demandés par leur adresse, ils sont exécutés par PHP, qui s'arrête sur cette première ligne sans analyser la suite : réponse vide, même sous nginx sans les règles de Celeris (mode de secours, développeur sans accès à la configuration du serveur). Avant, ils n'étaient refusés que par les règles du serveur ; sans elles, une page « noindex » ouverte à son adresse arrivait sans son en-tête `X-Robots-Tag`. Celeris retire la première ligne à la lecture ; un fichier qui ne la porte pas est ignoré (page régénérée, en-têtes et jetons non lus). La règle du `.htaccess` refuse aussi les nouveaux noms (403). Les règles nginx ne changent pas : rien à recopier ni à recharger. Les listes et nettoyages du cache (pages en cache, statistiques, pages expirées, pages à jetons, autres langues, domaines inutilisés, mesures des visiteurs) suivent les nouveaux noms ; le nettoyage des pages à jetons retire aussi leur fichier d'en-têtes. Le changement de version vide le cache : les fichiers des versions précédentes disparaissent. Vérifié sur le site de test (nginx 1.30, règles d'avant la 1.58.0) : page « noindex » servie depuis le cache avec `X-Robots-Tag` et `X-Frame-Options`, en-têtes de sécurité renvoyés par PHP pour une page normale, jetons relus, fichiers de travail demandés par leur adresse en réponse vide (200, 0 octet), y compris avec du code PHP invalide dans la page, vidage d'une adresse et nettoyage des pages à jetons complets. Non vérifié : Apache (règle contrôlée seulement sur son expression).

### 1.66.0

Audit de sécurité indépendant de la 1.65.0 (quatre relecteurs, constats vérifiés un par un) :

- `wp-config.php` (constat élevé) : la ligne `WP_CACHE` était insérée avant `declare(strict_types=1)` quand une ligne vide ou un commentaire le précédait, ce qui mettait tout le site en erreur fatale. Position lue avec les jetons de PHP (`token_get_all()`) après la balise d'ouverture et le dernier `declare`, puis résultat relu ; dans les cas non gérés (`declare` à bloc, texte avant `<?php`), rien n'est écrit et la ligne reste à ajouter à la main. Vérifié sur 9 formes de fichier (`php -l` sur chaque résultat).
- Variantes d'adresse : WordPress affiche un contenu demandé sous un nom approchant (`/article!/`, `/article-/`, `/article~/`). Chaque variante créait sa propre copie, que le vidage de l'adresse réelle ne retirait pas : contenu retiré encore lisible, disque rempli par un visiteur. Refus `non-canonical` dès que le chemin demandé, nettoyé segment par segment comme WordPress (`sanitize_title_for_query()`), désigne l'adresse réelle sans lui être identique. Une adresse réelle choisie par le site (autre page) n'est pas concernée. Vérifié sur le site de test.
- Règles nginx : les `add_header` ajoutés au bloc `server` en 1.58.0 masquaient ceux du bloc `http` (HSTS, CSP de l'hébergeur). Les pages servies par nginx reçoivent leur `Cache-Control: no-cache` par `expires epoch` (variable `$celeris_expires`), sans `add_header`, et `Vary` n'est plus envoyé sur ces pages (il ne servait qu'aux caches intermédiaires, qui revalident toujours la page). `Vary: Accept` revient dans la `location` des images de la médiathèque, seul endroit où un cache intermédiaire en a besoin, avec un commentaire sur les en-têtes à y recopier. Le contrôle des règles attend aussi l'en-tête `Expires` ; une mise à jour depuis 1.58.0 à 1.65.x signale aussi les règles WebP à recopier (option `celeris_nginx_legacy_webp`, levée par « Vérifier les règles nginx », retirée à la désinstallation). Le contrôle WebP n'interroge plus une médiathèque servie par un autre domaine et lit les dossiers un par un jusqu'à la première copie. Vérifié sur nginx 1.22 et 1.30 avec un en-tête posé dans le bloc `http`.
- Garde-fou du `.htaccess` : l'accueil est demandé avant l'écriture ; il ne revient en arrière que si l'accueil fonctionnait avant et répond 403 ou 5xx après. Un 503 (maintenance) ne compte plus. La règle qui protège les fichiers de travail du cache est sans distinction de casse (`[NC]`) et n'est écrite qu'avec des permaliens réécrits ou le service par Apache : sans `FollowSymLinks`, une règle de réécriture vaudrait 403 sur tout le site. Elle suit un changement de permaliens.
- Désactivation groupée : un vidage programmé par une autre extension désactivée dans la même requête recréait la configuration, le cache et le bloc `.htaccess` après la désactivation de Celeris (`Purger::$halted`). La désinstallation retire aussi ces restes.
- Consentement : la place du script de consentement est cherchée sur une copie de la page où commentaires et contenus de `script`, `style`, `textarea`, `title`, `template` et `noscript` sont masqués à longueur égale. La bannière n'est plus insérée dans un commentaire conditionnel ou une chaîne JavaScript. Vérifié sur 5 pages types.
- Retardement : seuls les scripts du même domaine sont préchargés au premier geste ; ceux d'autres domaines ne sont demandés qu'à leur insertion, où un outil de consentement qui bloque les scripts peut les arrêter. L'attribut `onload` d'un script retardé est recopié sur la nouvelle balise et exécuté par le navigateur (plus de `new Function`, refusé par une CSP sans `unsafe-eval`).
- Constats faibles :
  - une requête refusée n'efface plus une copie écrite depuis son propre début (des requêtes refusées en boucle empêchaient la page d'être servie depuis le cache) ;
  - un vidage survenu pendant l'écriture d'une page retire la copie écrite ;
  - avec `WP_HOME` défini, un autre domaine dont l'accueil a été mis en cache depuis moins de deux jours est gardé (site servi sous plusieurs domaines) ;
  - un verrou de préchargement échu ne bloque plus la rotation de la clé ;
  - un vidage complet déjà programmé plus tard (30 minutes, Auteur) est avancé à l'écart de l'utilisateur courant (5 minutes, Éditeur) ;
  - mesures des visiteurs : chaque page affichée porte une marque de son chemin, renvoyée avec la mesure ; les archives non mises en cache sont acceptées, un chemin inventé reste refusé ;
  - le report du code jQuery écrit dans la page suit la même règle des attributs « ne pas optimiser » que le retardement, et ne touche pas un script de consentement ;
  - réseau multisite où Celeris est resté actif : seul le super-administrateur l'administre ;
  - nettoyage des métadonnées orphelines : celles rattachées à l'identifiant 0 sont gardées ;
  - un filtre `celeris_capability` plus large que `manage_options` n'ouvre plus le menu ni les scripts de l'écran ;
  - import des réglages : service par Apache ou nginx forcé avant l'écriture (une seule mise à jour) ;
  - `arg_separator.input` vide n'empêche plus la mise en cache des adresses à paramètres.
- Sans changement après examen : mesures falsifiables par un visiteur (effet limité aux performances ; une limite par adresse IP couperait les vraies mesures derrière un proxy), droits de la configuration (déjà examiné en 1.65.0), cadre de l'assistant (déjà signalé dans l'écran).

### 1.65.0

Derniers points de l'audit indépendant de la 1.46.0 :

- Version mobile (M-02) : sans « Cache séparé pour les mobiles », une page générée pour un mobile qui a demandé l'appareil à WordPress (`wp_is_mobile()` vrai pendant la génération : thème ou extension qui affiche autre chose aux mobiles) n'est plus enregistrée, sinon elle serait servie à tous (raison `mobile-page`, expliquée dans le diagnostic). La version ordinateur, enregistrée par une visite d'ordinateur ou le préchargement, sert ensuite aussi les mobiles. Les pages qui n'interrogent pas l'appareil restent enregistrées pour tous. Vérifié sur le site de test.
- Préchargement (F-20) : il se présente avec l'agent d'un navigateur ordinaire, suivi du marqueur `Celeris preload` (`Request::DESKTOP_USER_AGENT`). Une extension qui reconnaît les robots (bannière masquée, contenu réduit) ne produit plus une page différente de celle des visiteurs. Le marqueur reste reconnu par Celeris et par les règles Apache et nginx déjà installées. Vérifié : préchargement reconnu, cache rempli après un vidage.
- En-têtes de sécurité avec le service direct (M-05) : le réglage « Garder les en-têtes de sécurité avec Apache ou nginx » reste désactivé par défaut. Quand Apache ou nginx sert les pages et qu'une page enregistrée envoyait des en-têtes de sécurité depuis PHP, l'état de l'installation le signale, avec le réglage à activer ou la configuration du serveur à compléter. Le témoin `.security-headers-php` est placé dans le dossier du domaine et retiré avec son cache. Vérifié.
- Droits des fichiers (I-16) : sans changement. Restreindre la lecture de la configuration au seul propriétaire bloquerait le site quand WP-CLI ou une tâche planifiée la réécrit sous un autre utilisateur que le serveur web. La clé qu'elle contient est renouvelée chaque semaine (1.56.0) et le fichier ne renvoie rien s'il est demandé par le web.

### 1.64.0

Derniers constats informatifs de l'audit indépendant de la 1.46.0 (I-17, I-18) :

- Documentation : nouvelle note sur les politiques de sécurité du contenu (CSP) strictes, incompatibles avec le chargeur du retardement et le report du code jQuery écrit dans la page (O-04).
- Sans changement, après examen :
  - Les en-têtes des copies servies par Apache s'appliquent à tout fichier nommé `index[-https][-mobile].html[.gz]` du site. Hors du cache, ils ajoutent au pire `Cache-Control: no-cache`. Les limiter au dossier du cache demanderait des conditions Apache (`<If>`, variables après redirection interne) que tous les hébergeurs n'acceptent pas : le risque pour le service direct serait plus grand que le gain.
  - Les fichiers `.headers` orphelins sont déjà supprimés à la réécriture d'une page sans en-têtes à garder, et avec les pages expirées.
  - L'expiration des copies servies directement dépend de la tâche horaire (déjà documenté) ; le coût d'une page très chargée reste linéaire.
  - Requêtes vers une adresse choisie par un administrateur qui change l'adresse du site : pouvoir déjà détenu par l'administrateur.
  - `tools/bench.mjs` est un outil de développement, absent de l'archive livrée.

### 1.63.0

Constats informatifs de l'audit indépendant de la 1.46.0 :

- Paramètres d'adresse ignorés (C-06, I-15) : sur un serveur où PHP découpe aussi les paramètres sur un autre caractère que `&` (`arg_separator.input = "&;"`), une adresse comme `?utm_source=x;p=5` était prise pour un seul paramètre de suivi, alors que WordPress voyait aussi `p=5`. La page générée pouvait être enregistrée sous l'adresse sans paramètre. Une adresse qui contient l'un de ces séparateurs n'est plus mise en cache (`query-string`). Avec le réglage par défaut de PHP, rien ne change. Vérifié avec les deux réglages.
- Politique de sécurité à jeton unique déclarée dans la page (`<meta http-equiv="Content-Security-Policy">` avec `'nonce-…'`) : page jamais mise en cache, comme avec l'en-tête (`csp-nonce`, C-09). Vérifié sur une page réelle, à côté d'une page ordinaire toujours mise en cache.
- Diagnostic d'une adresse (I-12) : 40 secondes au plus en tout ; chaque requête attend au plus le temps restant, et celles qui restent après ce délai ne sont pas faites (contrôle signalé comme non fait). Il pouvait auparavant enchaîner environ 13 requêtes de 10 secondes.
- Sans changement (I-15) : port retiré de l'en-tête Host (les pages sont générées avec l'adresse du site, pas avec Host), `session_start()` après `nocache_headers()` (déjà traité par la règle des sessions), course entre vidage et écriture (déjà bornée par le marqueur de vidage).

### 1.62.0

Constats informatifs de l'audit indépendant de la 1.46.0 :

- Nettoyage de la base, révisions (I-09) : seules sont supprimées les révisions des contenus que le nettoyage peut toucher (type déclaré par WordPress ou une extension active, hors types protégés comme les commandes, filtre `celeris_db_protected_post_types`), ou dont le contenu n'existe plus. Les révisions des contenus d'une extension désactivée sont gardées, comme ces contenus eux-mêmes. Vérifié sur quatre cas.
- Détection des autres outils de cache (I-13) : 20 000 lectures au plus par détection, tous dossiers de `wp-content/cache/` confondus, au lieu de plusieurs millions possibles. Mesuré : 0,7 s pour un dossier de 24 000 fichiers.
- I-14 (vidages ciblés déclenchés par des visiteurs) : pas de changement ; WordPress refuse déjà un commentaire posté moins de 15 secondes après le précédent.

### 1.61.0

Constats informatifs de l'audit indépendant de la 1.46.0 :

- Préchargement : « Arrêter » n'efface plus le verrou d'un lot en cours. Ce lot s'arrête de lui-même (file vide) et le libère, et un second lot ne peut plus démarrer pendant qu'il tourne. Un verrou expiré est toujours repris (I-04).
- Adresses du site : une adresse dont l'hôte porte un second port (`hote:8080:8080`, que `parse_url()` laisse dans l'hôte) n'est plus reconnue comme une adresse du site (`Urls::isOwnUrl()`, I-06).
- Import WP Rocket : son nettoyage automatique de la base, qui n'a jamais été repris (suppressions définitives), est annoncé dans les réglages non repris et non plus dans les réglages importés (I-07).
- Interface d'administration : un paramètre envoyé sous forme de tableau donne une valeur vide, jamais le texte « Array » ni d'avertissement PHP (I-11).
- I-10 (optimisation des tables d'une autre installation de même préfixe) était déjà réglé : seules les tables de cette installation sont optimisées.
- Vérifié sur le site de test : verrou gardé après l'arrêt, adresses à double port refusées, aperçu de l'import, routes appelées avec un tableau.

### 1.60.0

- Règles nginx manquantes ou d'avant la 1.58.0 : message visible sur tous les écrans de l'administration (aussi celui de Celeris), seulement sous nginx et seulement si un contrôle les trouve absentes ou anciennes. Il disparaît dès qu'un contrôle les trouve à jour.
  - Pages en cache, avec « Servir les pages en cache par nginx » actif : l'accueil envoyé par PHP signale des règles absentes ; l'accueil envoyé par nginx sans `Cache-Control: no-cache` signale des règles d'avant la 1.58.0, ou des `add_header` propres à `location /`.
  - Images WebP, avec « Images existantes en WebP » actif : une image JPEG de la médiathèque qui a sa copie WebP est demandée avec `Accept: image/webp`. Si elle revient en JPEG, les règles sont absentes ou d'avant la 1.58.0. Sans copie WebP sur le disque, rien n'est signalé.
- Contrôle : bouton « Vérifier les règles nginx » de la section Cache, qui affiche aussi le résultat des images WebP. Contrôle automatique toutes les 6 heures par la tâche horaire, dans une requête servie par nginx (`NginxServe::audit()`, `NginxServe::checkWebp()`, option `celeris_nginx_outdated`, retirée à la désinstallation). Un réglage désactivé entre-temps retire aussitôt sa partie du message.
- Vérifié sur le site de test avec des réponses simulées de nginx (anciennes règles, pages à jour sans WebP, règles complètes, règles absentes ; réglages désactivés ; serveur Apache). Les en-têtes simulés sont ceux relevés sur nginx 1.22 et 1.30 pour la 1.58.0. Contrôle non vérifié sur un vrai site sous nginx.

### 1.59.0

Constats faibles de l'audit indépendant de la 1.46.0 :

- Mesures des visiteurs (F-05) : la route d'envoi n'existe que si la mesure est activée (404 sinon) ; une mesure n'est enregistrée que pour une vraie page du site (copie présente dans le cache, accueil ou contenu reconnu par WordPress, `Beacon::knownPath()`), et une même page ne prend pas plus de 500 mesures par jour (filtre `celeris_vitals_path_daily_limit`). Un envoi forgé avec des chemins inventés ne remplit plus le quota du jour ni le rapport. Vérifié : route 404 puis 204, chemins réels acceptés, chemins inventés et `..` refusés, limite par page.
- Préchargement des liens (F-23) : les exclusions du cache avec ancres (`^…$`) ou groupes d'alternatives (`/(panier|cart)/.*`) sont converties en motifs d'URL (un motif par alternative, 64 au plus) au lieu d'être ignorées ; celles qui restent impossibles à convertir (classes de caractères, répétitions…) sont nommées sous la liste « Ne jamais précharger ces liens ». Vérifié sur 8 motifs et à l'affichage.

### 1.58.0

Règles nginx (constat F-12 de l'audit indépendant de la 1.46.0). Elles sont copiées à la main dans la configuration du serveur : à remplacer par les nouvelles, puis recharger nginx.

- Pages servies par nginx sans PHP : `Cache-Control: no-cache` et `Vary: Accept-Encoding` (plus `User-Agent` avec la version mobile séparée), comme les pages servies par PHP ou Apache. Ils sont posés au niveau du bloc `server` par des variables, vides et donc non envoyés pour toute autre réponse. Une `location` qui a ses propres `add_header` n'hérite pas de ceux du bloc `server` : y recopier les deux lignes (commentaire dans l'extrait).
- Copies WebP : `Vary: Accept` posé de la même façon. La `location` des images n'a plus d'`add_header` et garde donc ceux du bloc `server` (HSTS…).
- Copies WebP, défaut corrigé : les `if` placés dans la `location` créaient un contexte sans `try_files`, et nginx envoyait toujours le JPEG. Le choix du WebP est fait au niveau du bloc `server` ; dans la `location` ne reste que `if (!-f $request_filename) { return 404; }` (sûr dans un `if`) : jamais de copie WebP sans son original.
- Vérifié sur nginx 1.22 et 1.30 avec un en-tête HSTS au niveau du bloc `server` : WebP aux navigateurs qui l'acceptent, JPEG aux autres, `Vary: Accept` et HSTS sur les deux ; 404 si l'original manque ; en-têtes sur les pages en cache, aucun ajout sur les réponses de PHP et les autres fichiers.

### 1.57.0

- Garde-fou du `.htaccess` étendu à toute écriture du bloc Celeris, et plus seulement au service des pages par Apache : un hébergeur qui interdit les directives `Header` du cache navigateur rendait tout le site inaccessible (erreur 500) sans retour en arrière. L'accueil est demandé aussitôt après l'écriture ; en cas d'erreur 500 ou 403, l'ancien fichier est remis et le réglage en cause désactivé (« Servir les pages par Apache » si le bloc en contient les règles, sinon « Cache navigateur »), avec un message propre à chacun (constat F-09 de l'audit indépendant de la 1.46.0). Vérifié : écriture normale sur le serveur de test, puis erreur 500 simulée (ancien fichier remis à l'identique, cache navigateur désactivé, message affiché).

### 1.56.0

Constats faibles de l'audit indépendant de la 1.46.0 :

- Ancien domaine : quand l'adresse du site change sans passer par le réglage « Adresse web du site » (constante `WP_HOME`, recherche-remplacement en base, copie de `wp-content`), la configuration et les pages de l'ancien domaine restaient sur le disque, servies sans fin par Apache ou nginx sans être vidées ni expirer. Le nettoyage horaire retire maintenant toute configuration et tout dossier de pages d'un autre domaine que celui du site (`Purger::removeOtherHosts()`). Il garde les fichiers de protection, les feuilles de style et polices (`_assets`, `_fonts`) et les fichiers en cours d'écriture (F-11). Vérifié sur le site de test.
- La clé interne (requêtes du site vers lui-même) et la clé du préchargement sont renouvelées chaque semaine par la tâche horaire, jamais pendant un lot de préchargement ; la configuration du drop-in est réécrite avec la nouvelle clé (`Config::rotateKeys()`). Une clé interceptée derrière un proxy ou un CDN ne sert pas longtemps (F-06). Vérifié : premier passage sans changement, rien avant une semaine, rien pendant un lot, puis clés renouvelées et configuration réécrite.

### 1.55.0

Optimiseur (constats O-01 à O-03 de l'audit indépendant de la 1.46.0, accessibles seulement par du HTML non filtré : thème, extension, rôle `unfiltered_html`) :

- Images de fond différées : la page était coupée au premier `<h2` trouvé dans le texte, même écrit dans une valeur d'attribut ou un commentaire ; marquer la suite à part pouvait alors transformer ce texte en balise et rendre actifs des attributs qui ne l'étaient pas. La coupure n'est acceptée que si le processeur HTML de WordPress, lisant le début de la page, s'arrête entre deux éléments (`Backgrounds::cleanCut()`, `paused_at_incomplete_token()`). Vérifié : coupure refusée dans un attribut ou un commentaire, acceptée sur un vrai `<h2>`.
- Report des scripts en ligne qui utilisent jQuery (`Scripts::deferInline()`) : les commentaires HTML et les `<textarea>` sont reconnus avant les scripts et laissés tels quels ; un `<script` écrit dedans n'absorbe plus la suite de la page. Vérifié.
- Polices d'icônes : les éléments vides (`<i class="…"></i>`) sont repérés par le processeur HTML de WordPress au lieu d'une expression régulière au temps de calcul cubique sur du HTML mal formé (`IconFonts::emptyElementClasses()`, calculé une fois par page). Résultats identiques sur 10 pages du site de test ; page piège de 13 Ko : 0,003 s au lieu de 0,62 s.

### 1.54.0

Constats faibles de l'audit indépendant de la 1.46.0 :

- OPcache réglé pour ne jamais relire les fichiers (`opcache.validate_timestamps=0`) et réservant son invalidation à d'autres dossiers (`opcache.restrict_api`) : la configuration réécrite à l'enregistrement des réglages n'était pas prise en compte avant un redémarrage de PHP, sans aucun signe. Signalé dans l'état de l'installation (contrôle `opcache`, F-27). Vérifié avec les deux valeurs de `restrict_api`.
- Nouveau filtre `celeris_status_checks` : contrôles ajoutés à l'état de l'installation par un module ou une extension, sans changer l'état du cache de pages.
- Module WooCommerce : « Emplacement du client par défaut » réglé sur « Géolocaliser » (sans prise en charge du cache) signalé dans l'état de l'installation (les prix et taxes du pays du premier visiteur seraient montrés à tous) ; un changement de ce réglage vide tout le cache (F-21). Vérifié sur le site de test.
- Consentement : le conseil pour une bannière non reconnue cite aussi « Scripts à ne pas différer », liste distincte de « Scripts jamais retardés » (F-19).

### 1.53.0

Administration et assistant de compatibilité (audit indépendant de la 1.46.0) :

- Analyse de l'assistant : quand le site envoie plusieurs en-têtes `Content-Security-Policy`, seule la dernière était gardée sur les pages analysées, et les protections des autres disparaissaient. Chacune est maintenant gardée, avec seulement `frame-ancestors` remplacé par `'self'` (`Assistant::allowFrame()`, constat F-18). Vérifié par une requête réelle.
- Assistant : une adresse saisie ou cochée en `http://` sur un site en `https` est analysée avec le protocole du site ; le jeton d'analyse ne part jamais en clair. Pages proposées : même protocole que le site exigé (`isOwnUrl(…, true)`) (F-25).
- Import d'un fichier de réglages Celeris : même règle de serveur qu'à l'enregistrement (service par Apache seulement sous Apache, par nginx seulement sous nginx) ; les valeurs refusées sont nommées dans le message au lieu de disparaître sans explication (F-24).

### 1.52.0

Mesures des visiteurs et routes publiques (audit indépendant de la 1.46.0) :

- Image principale (LCP) mise en priorité d'après les mesures : le « contexte d'image » était reconnu par une expression régulière sur le texte qui précède l'adresse. Un texte de commentaire (`src=/…/lourde.png`) ou la valeur d'un autre attribut (`alt="x src=…"`), joints à de fausses mesures, pouvaient faire précharger une image lourde par tous les visiteurs (constat P-02). L'adresse doit maintenant être la valeur d'un attribut d'image de la balise ouverte, dont les attributs précédents sont parcourus un par un (`LcpPriority::inAttribute()`) ; un `url()` doit être dans un bloc `<style>` ou dans l'attribut `style`. Vérifié sur 12 cas et deux balises pièges (temps négligeable).
- Routes publiques `/vitals/collect` et `/preload/run` absentes de la liste `/wp-json/` (`show_in_index`), comme les routes d'administration : elles ne révèlent plus l'extension (I-03). Toujours appelables (vérifié).
- Mesure reçue : corps de plus de 4 Ko ignoré sans être décodé, profondeur JSON limitée (I-05).
- Script de mesure absent des résultats de recherche et des pages introuvables : leur adresse peut contenir ce que le visiteur a tapé (F-22).

### 1.51.0

Fichiers du serveur (audit indépendant de la 1.46.0) :

- `.htaccess` aux fins de ligne Windows (CRLF) : le repère `# BEGIN WordPress` n'était pas trouvé (`$` ne correspond pas avant `\r`) et le bloc Celeris était écrit en tête du fichier, avant les règles du site ; `isWritten()` échouait aussi, d'où une réécriture à chaque page d'administration. Repère accepté avec `\r`, comparaison sans tenir compte des fins de ligne (F-03). Vérifié par essai : bloc placé après les règles du site et avant celui de WordPress, retrait identique à l'octet près.
- Garde-fou du `.htaccess` : après un retour arrière (site en erreur 403 ou 5xx), plus de nouvel essai d'écriture à chaque page de l'administration pendant un jour (`Lifecycle::maybeUpgrade()`, F-08). L'enregistrement des réglages réessaie toujours.
- `wp-config.php` : la ligne `WP_CACHE` est insérée après les `declare(...)` de tête (une instruction avant `declare(strict_types=1)` est une erreur fatale de PHP) ; une définition de `WP_CACHE` non littérale (`getenv()`…) n'est plus doublée, elle est laissée à l'administrateur (F-10). Vérifié par `php -l` sur des fichiers d'essai, LF et CRLF.

### 1.50.0

Vidages du cache (audit indépendant de la 1.46.0) :

- Vidage complet reporté (écart minimal entre deux vidages automatiques) : les vidages ciblés de la même requête étaient abandonnés. Une page dépubliée, passée en privé ou mise à la corbeille par un Éditeur peu après un autre vidage restait servie jusqu'au vidage reporté (jusqu'à environ 5 minutes). Ils sont maintenant faits tout de suite, seul le vidage complet est reporté (`Purger::flush()`, constat F-01). Vérifié par essai.
- Désactivation de Celeris : le vidage de fin de requête (`deactivated_plugin` → `Hooks::onExtensionsChanged()`) recréait la configuration du domaine, le bloc `.htaccess` et les tâches du préchargement que la désactivation venait de retirer. Il n'a plus lieu pour Celeris lui-même (F-02). Vérifié par essai (défaut reproduit avec l'ancien code, puis corrigé ; réactivation normale).
- Vidages complets répétés déclenchés par un utilisateur qui ne peut modifier que ses propres contenus (Auteur, Contributeur ; sans `edit_others_posts`) : espacés de 30 minutes au lieu de 5 (`Purger::LIMITED_PURGE_INTERVAL`). Un Auteur qui réenregistrait un bloc réutilisable en boucle pouvait garder le cache vide en permanence (F-17).

### 1.49.0

- Fichiers de travail du cache (constat F-07 de l'audit indépendant de la 1.46.0) : les fichiers lus seulement par PHP (`.headers` : en-têtes enregistrés ; `.nonces` : actions des jetons ; `.noindex.html` : pages à servir par PHP avec leurs en-têtes) étaient lisibles directement à leur adresse sous `/wp-content/cache/celeris/`, sans leurs en-têtes (X-Robots-Tag, sécurité). Ils sont refusés (403) :
  - Apache : règle de réécriture sans condition en tête du bloc Celeris du `.htaccess` (`RewriteRule (^|/)cache/celeris/.+(\.headers|\.nonces|\.noindex\.html)$ - [F]`), qui n'exige que le module de réécriture déjà utilisé par WordPress. Vérifié sur Apache 2.4 avec `AllowOverride FileInfo` seulement : pages servies par réécriture, pages et feuilles de style lues directement toujours en 200.
  - nginx : `location ~ …/(\.headers|\.nonces|\.noindex\.html)$ { deny all; }` en tête de l'extrait à placer dans `server { }` (à recopier dans la configuration). Vérifié sur nginx 1.22 avec `try_files`.
  - Les pages elles-mêmes (`index*.html`) restent lisibles directement : elles sont servies ainsi par Apache et nginx, et le diagnostic mesure ce service.

### 1.48.0

Constats de l'audit indépendant de la 1.46.0 :

- Adresses inventées (M-04) : WordPress affiche une page aussi pour `page..../`, `page%20/` ou `/PAGE/`, et chaque variante créait sa propre copie ; un visiteur pouvait remplir le disque (dossiers distincts sur les systèmes de fichiers sensibles à la casse). Un segment terminé par un point ou une espace n'est plus mis en cache (`Request::bypassReason()`), ni l'adresse d'un contenu qui ne diffère de son adresse réelle (`wp_get_canonical_url()`) que par la casse (`PageCache::refusalReason()`). Nouvelle raison `non-canonical`. Vérifié sur le site de test.
- Paramètres de suivi recopiés dans la page (F-14) : toutes les valeurs des paramètres ignorés sont contrôlées (100 au plus ; au-delà, la page n'est pas enregistrée), au lieu des 20 premières ; formes recherchées en plus : sans tenir compte de la casse, `urlencode` et JSON (`\/`).
- Jetons de sécurité personnels (F-15) : un identifiant de visiteur anonyme non numérique (`t_…`, filtre `nonce_user_logged_out`) était converti en 0 et le jeton n'était pas reconnu comme personnel.
- Cookie des contenus protégés par mot de passe : une constante `PASS_COOKIE` personnalisée est ajoutée aux cookies qui interdisent le cache, comme `LOGGED_IN_COOKIE` (F-16).

### 1.47.0

- Copies WebP (constat M-03 de l'audit indépendant de la 1.46.0) : le renommage des envois nommés comme une copie (`photo.jpg.webp` → `photo-jpg.webp`) ne portait que sur le nom envoyé (`wp_handle_upload_prefilter`, `wp_handle_sideload_prefilter`). Un nom comme `photo.jpg%.webp`, `photo.jpg#.webp` ou `photo.jpg.webp.` passait, puis WordPress le nettoyait en `photo.jpg.webp` : un Auteur pouvait remplacer, auprès des navigateurs qui acceptent le WebP, une image d'un autre pas encore convertie (vérifié). La même règle est maintenant appliquée au nom nettoyé (filtre `sanitize_file_name`, appelé par `wp_unique_filename()` avant le contrôle des noms déjà pris, donc sans risque d'écraser un fichier), pour tous les envois, y compris `wp_upload_bits()` (vérifié). Toujours actif, même réglage désactivé.
- Désinstallation : la tâche planifiée des copies WebP (`celeris_webp_copies`) est aussi retirée.

### 1.46.1

Correction d'un défaut de la 1.43.0 (audit indépendant de la 1.46.0, constat M-01) :

- Le contrôle « extension désactivée sans passer par sa désactivation » (`PageCache::captureBuffer()`) retirait la configuration du domaine dès que `plugins_loaded` avait eu lieu sans que Celeris soit chargé. Or WordPress ne charge aucune extension sur `wp-activate.php` (`WP_INSTALLING`) tout en déclenchant `plugins_loaded` : une seule requête anonyme vers `/wp-activate.php/` (chemin transmis à PHP par Apache) supprimait la configuration, et plus aucune page n'était servie depuis le cache jusqu'à l'enregistrement des réglages (vérifié par essai). Même effet quand une autre extension terminait la requête avant Celeris. La page n'est toujours pas enregistrée dans ce cas, mais la configuration n'est retirée que si Celeris est absent de la liste enregistrée des extensions actives (valeur brute de `active_plugins`, jamais pendant `wp_installing()` ni en multisite) (`PageCache::pluginInactive()`).
- Un chemin qui contient un fichier PHP suivi d'un chemin (`…/fichier.php/…`) n'est plus traité comme une page (raison `excluded-file`).
- Configuration du domaine absente (supprimée à la main ou par la 1.43.0 à 1.46.0) : réécrite à la visite suivante d'un administrateur dans l'administration (`Lifecycle::maybeUpgrade()`).

### 1.46.0

Deux nouveaux réglages de la section Cache, désactivés par défaut :

- **Mettre en cache seulement les pages générées sans cookie** (`cache_cookieless_only`) : une page n'est enregistrée que si la requête ne porte aucun cookie (raison `request-cookies` sinon) ; le préchargement, sans cookie, remplit le cache. Protège contre une page personnalisée par un cookie que Celeris ne connaît pas (bannière de consentement rendue côté serveur, devise, préférences), qui serait sinon servie à tous (constat K-07 de l'audit indépendant du 9 décembre 2026).
- **Garder les en-têtes de sécurité avec Apache ou nginx** (`cache_security_headers_php`) : une page qui a des en-têtes de sécurité posés en PHP (CSP, `X-Frame-Options`, HSTS…) est enregistrée sous le nom réservé à PHP (`.noindex.html`, jamais servi par Apache ni nginx) et servie par le drop-in avec ses en-têtes (vérifié par essai sous nginx) (K-01).

### 1.45.0

- « Différer les scripts » : les scripts d'outils de consentement reconnus (`Consent::isConsentScript()`) ne sont jamais différés, comme pour le retardement. Avant, une balise de mesure asynchrone pouvait s'exécuter avant la bannière et partir sans consentement (constat R-03 de l'audit indépendant du 9 décembre 2026).
- `delay.js` : un clic dans une bannière de consentement (élément dont l'identifiant ou la classe contient `cookie`, `consent` ou `gdpr`) n'est plus retenu jusqu'au chargement des scripts retardés ; le choix du visiteur part tout de suite (P-05).
- Assistant, page analysée : la politique de sécurité du site posée en PHP (`Content-Security-Policy`) est complétée au lieu d'être remplacée ; seule sa directive `frame-ancestors` devient `'self'` (`Assistant::withFrameAncestors()`). Avant, ses autres protections (`script-src`…) disparaissaient pendant l'analyse (R-07, vérifié par essai).

### 1.44.0

- Feuilles de style intégrées, réduites (CSS inutilisé) ou chargées sans blocage : les marqueurs posés par Celeris sur les balises `<link>` à remplacer (`data-celeris-inline`, `data-celeris-used`, `data-celeris-async`) portent un jeton aléatoire propre à la requête (`Styles::token()`). Le remplacement se fait par expression régulière sur le HTML : un texte de la page qui imitait un marqueur (valeur d'attribut) pouvait être pris pour une balise, et le `<style>` inséré faisait sortir de l'attribut, d'où un attribut d'événement actif (vérifié par essai, avant et après). Non joignable par un rédacteur (le filtre kses de WordPress neutralise le `<` dans les attributs, vérifié) : durcissement contre du HTML écrit par un rôle `unfiltered_html` ou une extension (constats O-01 et O-05 de l'audit indépendant du 9 décembre 2026).

### 1.43.0

- `.htaccess` : le bloc Celeris est placé juste avant `# BEGIN WordPress` (en tête du fichier s'il n'existe pas). Les règles du site écrites avant le bloc de WordPress (accès refusé par adresse ou par IP en mod_rewrite, maintenance) s'appliquent donc avant que Celeris serve une page en cache. Avant, le bloc en tête avec `[L]` les court-circuitait (constat K-02 de l'audit indépendant du 9 décembre 2026).
- Extension désactivée sans passer par sa désactivation (dossier renommé puis remis, mise à jour interrompue) : à la fin d'une requête, si WordPress n'a pas chargé Celeris, rien n'est enregistré et la configuration du domaine est supprimée, ce qui arrête aussi le service par Apache et nginx (vérifié par essai). Activation : le cache laissé par une installation précédente est vidé (F-04).
- Copies WebP sous Apache : `Vary: Accept` aussi pour les images en `.JPG` / `.JPEG` (F-10).

### 1.42.0

Robustesse et secrets (audit indépendant du 9 décembre 2026) :

- Clés (lancement du préchargement, clé interne) envoyées seulement au site lui-même, avec le schéma de son adresse (`Urls::isOwnUrl($url, true)`) : lancement du préchargement vers `rest_url()` (filtrable), contrôle des règles nginx, diagnostic ; pages préchargées demandées avec le schéma du site (`set_url_scheme`), jamais en clair vers un site en https (X-02).
- Dossiers du cache : un `index.php` vide dans chaque dossier créé (`PageCache::makeDir()`), pour qu'un serveur qui affiche le contenu des dossiers ne liste ni les adresses en cache, ni les fichiers `.headers`, `.nonces` et `.noindex.html` ; il n'est jamais supprimé seul par le nettoyage des pages expirées, qui retire le dossier quand il ne reste que lui (X-03).
- Fichiers PHP générés (configuration, drop-in) : temporaire terminé par `.tmp.php` (exécuté et non affiché s'il restait, X-04) et droits sans écriture du groupe ni des autres, même si `FS_CHMOD_FILE` le permet (C-06).
- Capture de la page (`PageCache::capture()`) : une erreur pendant l'analyse ou l'écriture (filtre d'une extension qui lève une exception) laisse la page envoyée telle quelle, sans l'enregistrer ; avant, page blanche (vérifié par essai) (C-07).
- Parcours de dossiers (pages expirées, pages à jetons, statistiques) : un dossier supprimé en même temps par un vidage n'arrête plus la tâche horaire (F-12).

### 1.41.0

- Vidages complets automatiques (pas demandés par un administrateur) : 30 secondes d'écart, porté à 5 minutes tant qu'ils se répètent (un autre dans les 10 dernières minutes, option `celeris_cache_last_auto_purge`, `Purger::interval()`). Avant, un Auteur qui modifiait une composition réutilisable en boucle vidait tout le cache, et relançait un préchargement complet, toutes les 30 secondes (constats R-02 et F-07 de l'audit indépendant du 9 décembre 2026).
- Terme créé par un utilisateur qui ne gère pas la taxonomie, **y compris un visiteur anonyme** (formulaire public d'une extension) : aucun vidage. Tâches planifiées et WP-CLI vident toujours.

### 1.40.0

Cohérence (audit indépendant du 9 décembre 2026) :

- Capacité : `Admin::allowed()` exige toujours `manage_options`, plus la capacité du filtre `celeris_capability` si elle est plus restreinte ; utilisée partout (routes, écran, notices, surveillance des mises à jour, mise à jour de l'installation, paramètre de contournement de l'optimiseur, assistant). Avant, un filtre qui renvoyait `read` ouvrait l'administration de Celeris aux abonnés (X-01).
- Import WP Rocket : le nettoyage automatique de la base n'est jamais repris, comme pour l'import Celeris (`SettingsTransfer::KEPT_ON_IMPORT`) (A-01).
- `wp-config.php` : jamais remplacé s'il est protégé en écriture ; droits d'origine remis après le renommage, temporaire toujours supprimable (sous Windows, une copie avec les identifiants pouvait rester). Avec `DISALLOW_FILE_MODS`, `wp-config.php` n'est jamais modifié, ni à l'activation, ni à la mise à jour, ni par « Réparer » ; Celeris écrit toujours ses propres fichiers (drop-in, configuration, `.htaccess`) et l'avis demande d'ajouter `WP_CACHE` à la main (F-06).
- Recette du site : mots-clés soumis aux mêmes règles que les recettes livrées (`Catalog::valueError()` : mots trop larges comme `jquery` ou `wp-content`, adresses complètes) (R-04).
- Vidage d'un contenu d'un type consultable mais non « public » (`is_post_type_viewable`) (R-08).
- `Urls::isOwnUrl()` refuse tout quand l'hôte du site n'est pas reconnu (IDN en Unicode, IPv6) (P-03).

### 1.39.0

- Image principale préchargée dans le `<head>` (`LcpPriority::preloadBackgrounds()`, mesures des visiteurs ou image devinée) : l'adresse doit figurer dans la page à un endroit où l'image est affichée, c'est-à-dire attribut d'image (`src`, `srcset`, `data-src`, `data-bg`, `poster`…), `url()` d'un style, ou données d'un script (`\/`, seulement dans un bloc `<script>`) (`imageContext()`, `insideScript()`), et une image du site doit exister sur le disque. Avant, une adresse citée n'importe où (lien `<a href>`, `og:image`, texte d'un commentaire) suffisait : de fausses mesures pouvaient faire précharger par tous une image lourde, ou absente et donc une page 404 générée à chaque visite (constat P-01 de l'audit indépendant du 9 décembre 2026).

### 1.38.0

Refus d'enregistrement supplémentaires (audit indépendant du 9 décembre 2026) :

- paramètre ignoré (`utm_*`, `gclid`…) avec une valeur (raison `ignored-param`, depuis la 1.70.0 ; avant, seulement si la valeur de plus de 3 caractères figurait telle quelle, encodée HTML ou URL dans la page générée) : la copie existante est servie, la page générée n'est pas enregistrée ; ces paramètres sont retirés de `$_GET`, mais restent lisibles par `filter_input()` ou `getenv()` ; un thème qui en recopiait un faisait enregistrer, sous l'adresse sans paramètre, une page servie à tous (vérifié par essai avec `filter_input()`) (C-01) ;
- jeton de sécurité créé pour un visiteur anonyme identifié (filtre `nonce_user_logged_out` renvoyant un identifiant non nul, `Nonces::hasPersonal()`, raison `personal-nonce`) (C-04) ;
- `Vary: Cookie` quand la requête porte des cookies, et `Vary: User-Agent` (ou `Sec-CH-UA-Mobile`) pour un mobile sans version mobile séparée (raison `vary-personal`) : la version d'un visiteur ou d'un mobile n'est plus servie à tous ; une requête sans cookie, ou d'ordinateur, reste enregistrée (K-07, C-02) ;
- `Pragma: no-cache` sans `Cache-Control` (C-11).

### 1.37.0

- Copies WebP des JPEG :
  - un fichier envoyé dont le nom se termine par `.jpg.webp` ou `.jpeg.webp` est renommé à l'envoi (`photo.jpg.webp` devient `photo-jpg.webp`, filtres `wp_handle_upload_prefilter` et `wp_handle_sideload_prefilter`, `WebpCopies::onUpload()`), même réglage désactivé. Avant, un Auteur pouvait téléverser `photo.jpg.webp` (nom gardé par WordPress, vérifié) et faire servir son image à la place de `photo.jpg` d'un autre, à tous les navigateurs qui acceptent le WebP (constat W-1 de l'audit indépendant du 9 décembre 2026) ;
  - image remplacée (métadonnées mises à jour, `wp_update_attachment_metadata`) : lot de conversion programmé, la copie plus ancienne que l'image est refaite ; contrôle quotidien (option `celeris_webp_checked`) pour une image remplacée sous le même nom par FTP (F-03).

### 1.36.0

- Clé interne du site (`Config::internalKey()`, option `celeris_internal_key`, 64 caractères hexadécimaux, écrite dans la configuration du domaine), envoyée par les requêtes que le site s'adresse à lui-même :
  - en-têtes de diagnostic à la demande (`X-Celeris-Debug`) : la section Diagnostic les obtient même quand le réglage « Afficher les en-têtes de diagnostic » est désactivé ; ce réglage est désormais **désactivé par défaut** pour les nouvelles installations (les installations existantes gardent leur choix). Avant, activés par défaut, ils révélaient à tous les visiteurs les cookies refusés, les paramètres ignorés et les exclusions (constats S-05 et E-13 de l'audit du 9 décembre 2026) ;
  - sonde du contrôle des règles nginx (`X-Celeris-Probe`) : réponse seulement avec la clé ; un visiteur ne peut plus s'en servir pour reconnaître Celeris (N-14) ;
  - préchargement (`X-Celeris-Preload`) : l'agent « Celeris preload » n'est reconnu qu'avec la clé (`Request::isPreload()`) ; un visiteur qui l'imitait ne fait plus supprimer les copies expirées (S-19).
- Cache navigateur Apache : `Cache-Control: max-age=…` sans `public`, pour qu'un cache partagé ne garde pas des fichiers protégés par une authentification HTTP (F-08).
- Désinstallation : clé interne, durée du préchargement, transients `celeris_htaccess_reverted`, `celeris_conflicts_detected`, `celeris_probe_*`, `celeris_rucss_js_*`, `celeris_gf_*` et `celeris_gff_*` supprimés (N-17).
- Banc d'essai (`tools/bench.mjs`, non livré) : Lighthouse lancé sans interpréteur de commandes (N-18).

### 1.35.0

Durcissements issus des constats informatifs de l'audit du 9 décembre 2026 :

- Administration : routes REST absentes de l'index public `/wp-json/` (`show_in_index`, A-06) ; capacité exigée filtrable (`celeris_capability`, `Admin::capability()`, A-07) ; « Réparer l'installation » refusée si `DISALLOW_FILE_MODS` est défini (A-07) ; JSON d'état écrit avec `JSON_HEX_TAG | JSON_HEX_AMP` (un motif d'exclusion contenant `<!--<script` ne casse plus l'écran, A-05) ; serveur inconnu affiché par son nom seul, sans version ni modules (A-09).
- Détection des autres outils de cache gardée 10 minutes (`celeris_conflicts_detected`), au lieu d'un parcours de dossiers à chaque écran d'administration (R-08).
- WooCommerce : pages panier, commande et compte exclues aussi quand leur adresse contient des caractères accentués (chemin décodé, comme celui comparé par le moteur) (R-06).
- Filtres de WordPress `heartbeat_settings`, `cron_schedules` et exclusions du préchargement des liens : une valeur qui n'est pas un tableau, renvoyée par une autre extension, ne provoque plus d'erreur fatale (P-05).
- Plans du site : lecture arrêtée au nombre maximal d'adresses, plan déjà lu ignoré (P-06).
- Liste des pages en cache : adresses ré-encodées segment par segment (`#`, `%`), le bouton « Vider » vise la bonne page (X-05).
- Règle nginx des copies WebP : chemin des médias échappé (X-04). Échec de la remise en ordre du consentement noté dans le journal avec `WP_DEBUG` (X-03).
- `<noscript>` du chargement sans blocage des feuilles : adresse reconstruite avec `esc_url` (I-12). Dimensions d'images lues seulement sur des fichiers image (O-05). Mesures : chemin terminé par un saut de ligne refusé (N-22). Assistant : paramètres sous forme de tableau ignorés sans avertissement PHP (I-17).
- Outils de développement (non livrés) : `tools/check-recipes.php` limité à la ligne de commande (X-07) ; `bench-results/` exclu du dépôt (A-04).

### 1.34.0

- Drop-in : chargement du moteur, de la configuration et service des pages dans un `try`/`catch (\Throwable)` : une configuration tronquée ou un moteur à moitié mis à jour laisse WordPress générer la page au lieu d'une erreur 500 pour tous (vérifié avec une configuration coupée) (constats I-02 et E-12 de l'audit du 9 décembre 2026).
- Écritures : fichier temporaire supprimé si l'écriture échoue (`writeAtomic()`, I-03) et créé avec le masque `0022` (configuration et drop-in inclus à chaque requête, E-11).
- `wp-config.php` (`DropIn::writeWpConfig()`) : un lien symbolique est suivi (le fichier pointé est modifié, le lien reste) (N-07) ; fichier temporaire au nom aléatoire de 128 bits terminé par `.php`, créé en `0077` (X-02, S-09) ; plus d'écriture directe quand le dossier est inscriptible mais que le renommage échoue, et l'écriture directe (dossier non inscriptible) est relue, l'original remis en cas d'écart (N-06).
- Session PHP remplie puis fermée tôt (`session_write_close()`) : page non enregistrée (I-01).
- Cookie de connexion au nom personnalisé (`LOGGED_IN_COOKIE`) refusé comme celui par défaut (I-05) ; noms de cookies venus du filtre `celeris_cache_rejected_cookies` validés comme ceux des réglages avant d'entrer dans `.htaccess` et nginx (N-20).
- Réponse avec `Refresh` (redirection différée) ou `Content-Disposition: attachment` : jamais mise en cache (E-14).
- Vidage d'une adresse contenant `[`, `]`, `*` ou `?` : ces caractères ne sont plus des jokers de `glob()` (`Filesystem::globEscape()`) ; vider `/a[bc]/` ne vide plus `/ab/` et `/ac/` et vide bien `/a[bc]/` (I-04).
- Suppressions (`Filesystem::deleteTree()`) : un dossier qui est un lien est supprimé sans toucher au contenu pointé (F-13) ; un élément supprimé en même temps par un autre processus est ignoré, sans erreur fatale (F-14).
- Nettoyage des restes APCu (1.21.0) limité aux clés de cette installation (X-06).
- Assistant de compatibilité : avertissement sur les scripts tiers exécutés dans l'écran d'administration pendant l'analyse (N-03, choix de ne pas isoler le cadre pour garder une analyse fidèle).

### 1.33.0

- Authentification HTTP (`Authorization`, `REDIRECT_HTTP_AUTHORIZATION`, `PHP_AUTH_USER`) : la requête n'est ni servie depuis le cache ni enregistrée (raison `authorization`), y compris par Apache (`RewriteCond %{HTTP:Authorization} =""`) et l'extrait nginx (`$http_authorization`). Avant, une page générée pour une personne identifiée sur un site protégé par mot de passe était servie aux autres (constat S-07 de l'audit du 9 décembre 2026).
- Réponse refusée au cache :
  - `Cache-Control` de `nocache_headers()` sans `no-store` ni `private` (`no-cache` avec `max-age=0` ou `must-revalidate`, envoyé aux visiteurs jusqu'à WordPress 6.7) (`PageCache::isNoCacheHeader()`, aussi dans `Optimizer::isPersonalPage()`) (E-01) ;
  - `Vary: *` ou `Vary: Authorization` (raison `vary-personal`) (N-08).
- Paramètres ignorés contenant `.` ou `[` : la clé réellement créée par PHP (`ref_id`, `a`) est retirée elle aussi avant le chargement de WordPress (S-06).
- Cookie refusé contenant `[` (`panier[id]`) : le nom avant `[`, clé de `$_COOKIE` pour PHP, est refusé aussi (F-02).

### 1.32.0

- Service des pages par Apache (`.htaccess`, réécrit automatiquement à la mise à jour) et extrait nginx (à recopier dans la configuration du serveur) :
  - pages servies seulement si l'extension est encore installée (`src/Engine/PageCache.php` présent) : un dossier supprimé sans désactivation ne laisse plus servir indéfiniment des pages jamais vidées (constat N-05 de l'audit du 9 décembre 2026) ;
  - pages servies seulement pour un domaine dont la configuration existe (`celeris-cache-config/<hôte>.php`) : jamais l'ancien domaine d'un site qui en a changé (S-12) ;
  - Apache : version `.gz` servie seulement avec mod_headers (sinon page envoyée sans `Content-Encoding`, illisible) (N-04) ;
  - nginx : agent du préchargement exclu, comme pour Apache et PHP (N-19).
- Changement de l'adresse du site vers un autre domaine (`update_option_home`, `Hooks::onHomeChanged()`) : configuration et copies de l'ancien domaine supprimées (S-12).
- Exclusions d'adresses : une adresse est exclue sous ses deux formes, avec et sans barre oblique finale, qui partagent le même fichier en cache (`Request::bypassReason()`). Avant, avec l'exclusion `/panier/(.*)`, la page `/panier` était mise en cache, puis servie par Apache ou nginx pour `/panier/` (S-11).
- Copies WebP : servies seulement si le JPEG existe encore (Apache `RewriteCond %{REQUEST_FILENAME} -f`, nginx `if (!-f $request_filename)`) (F-09).

### 1.31.0

- Nettoyage de la base :
  - commentaires indésirables supprimés selon la date de leur marquage (`_wp_trash_meta_time`, posée par WordPress), à défaut selon celle du commentaire (classé indésirable dès l'envoi). Avant, seule la date du commentaire comptait : un ancien commentaire marqué par erreur était supprimé définitivement au passage suivant, sans le délai de 15 jours annoncé (constat A-02 de l'audit du 9 décembre 2026) ;
  - contenus et commentaires dans la corbeille sans date de mise à la corbeille : date de modification (ou du commentaire) au lieu d'une suppression immédiate (S-18) ;
  - optimisation des tables : les tables d'une autre installation WordPress de la même base dont le préfixe commence pareil (`wp_` et `wp_boutique_`, reconnues à leurs tables `options` et `posts`) ne sont plus touchées (A-01).
- Import d'un fichier de réglages Celeris : le nettoyage automatique de la base (`db_auto`, `db_auto_items`, `db_revisions_keep`) n'est jamais repris du fichier, les valeurs actuelles sont gardées (`SettingsTransfer::KEPT_ON_IMPORT`). Avant, un fichier reçu d'un tiers pouvait activer chaque nuit la suppression de toutes les révisions, sans la confirmation du nettoyage manuel (A-03).

### 1.30.0

- Aperçu YouTube : les zones mises de côté (`script`, `style`, `textarea`, `template`, commentaires) non fermées le sont jusqu'à la fin de la page, en une seule passe. Avant, des milliers de `<textarea>` non fermés dans un article faisaient parcourir la page autant de fois (35 s pour 80 000 balises, mesuré ; moins d'une seconde désormais), et un visiteur pouvait répéter ce coût en ajoutant un paramètre à l'adresse (constat N-13 de l'audit du 9 décembre 2026).
- CSS inutilisé : si le relevé des classes de la page échoue (limite de PCRE sur une page très lourde, `UnusedCss::tokens()` renvoie `null`), les feuilles sont laissées entières. Avant, la page paraissait sans classes et était mise en cache presque sans styles (I-14).
- Tampon de capture par blocs de 8 Mo (`PageCache::MAX_PAGE_SIZE`) : une réponse plus grande (téléchargement envoyé par PHP, page démesurée) part au fil de l'eau sans être gardée en entier en mémoire, et n'est pas mise en cache (E-05, E-15).

### 1.29.0

- Polices Google hébergées localement :
  - nom des fichiers enregistrés (`GoogleFonts::fontFileName()`) : extension de police seulement (`woff2`, `woff`, `ttf`, `otf`, `eot`, `woff2` par défaut), aucun autre point dans le nom ni dans les dossiers (`x.php` devient `x-php.woff2`, `.htaccess` devient `htaccess.woff2`) : un fichier enregistré ne peut être ni exécuté par le serveur, ni pris pour une configuration. Les domaines Google fixés et la signature de police rendaient déjà ce cas inexploitable ; durcissement lié à la faille CVE-2026-125812 de WP Rocket (constat N-23 de l'audit du 9 décembre 2026) ;
  - téléchargements sans redirection et limités pendant le transfert (`limit_response_size` : 5 Mo par police, 1 Mo par feuille) ; 40 téléchargements au plus par requête ; adresse d'origine recopiée en commentaire sans fin de commentaire possible (I-15, O-06) ;
  - préchargement automatique limité aux polices hébergées par Celeris sur le site (chemin `…/cache/celeris/_fonts/files/`, même domaine) (O-04).
- Polices d'icônes : seules les feuilles `.css` liées sont lues (20 au plus par page), et une règle `@font-face` contenant `<` n'est jamais recopiée dans le bloc `<style>` ajouté à la page (S-14, X-01).
- Minification CSS : adresses entre guillemets décodées selon les échappements CSS (`\31 0`, `\e9`) au lieu de ceux du C (`stripcslashes`), puis caractères de contrôle, `<` et `>` encodés (`CssMinifier::unescape()`) (O-03).

### 1.28.0

- Vidages complets automatiques espacés d'au moins 30 secondes (`Purger::MIN_PURGE_INTERVAL`) quand ils ne viennent pas d'un administrateur et ne changent pas la configuration : le suivant est reporté et regroupé en un seul (tâche `celeris_cache_deferred_purge`, retirée à la désactivation et à la désinstallation). Les vidages demandés par un administrateur (bouton, enregistrement des réglages) restent immédiats (constats R-02 et N-09 de l'audit du 9 décembre 2026).
- Termes (`Hooks::onTermChanged()`) : vidage complet seulement pour une taxonomie affichée sur le site (`is_taxonomy_viewable`) ; un terme créé par un utilisateur qui ne gère pas la taxonomie (étiquette ajoutée par un Contributeur) ne vide rien, il n'apparaît nulle part avant une publication. Avant, chaque étiquette créée vidait tout le cache et relançait le préchargement complet (R-02).
- Compilation des recettes (`Recipes::maybeCompile()`) réservée aux pages d'administration d'un administrateur, hors `admin-ajax.php` : un visiteur anonyme ne peut plus la déclencher, ni le vidage complet qui peut la suivre (A-08).

### 1.27.0

- `.htaccess` :
  - le bloc Celeris est retiré ligne par ligne, sans expression régulière (`BrowserCache::withoutBlock()`) ; un bloc ouvert sans fin laisse le fichier intact (`not-writable`). Avant, sur un bloc non fermé suivi d'environ 1,1 Mo, l'échec de l'expression vidait le fichier : règles de WordPress et protections (`AuthType`, `Require`) perdues (constat F-03 de l'audit du 9 décembre 2026) ;
  - écriture par un fichier temporaire (`.htaccess.celeris-….tmp`, non servi par Apache) renommé, droits de l'original conservés, repli sur l'écriture directe (`writeFile()`) : Apache ne lit jamais un fichier vide ou à moitié écrit (S-10) ; même écriture pour la remise de l'ancien fichier par le garde-fou ;
  - BOM UTF-8 gardé en tête du fichier au lieu d'être déplacé après le bloc (F-11) ;
  - garde-fou après l'écriture des règles de service : accueil demandé sans paramètre (passage par les règles) puis avec ; erreur 5xx **ou 403** (réécriture interdite) : ancien fichier remis et réglage désactivé (F-10).
- Dossier du cache : `index.php` vide à la racine (`Filesystem::protectDir()`, à l'installation, à la réparation et à la mise à jour), pour qu'un serveur qui affiche le contenu des dossiers ne liste plus les hôtes, les marqueurs et les fichiers de travail (S-20).

### 1.26.0

- En-têtes de sécurité conservés avec les pages en cache servies par PHP : `Content-Security-Policy` (et `-Report-Only`), `X-Frame-Options`, `Strict-Transport-Security`, `Referrer-Policy`, `Permissions-Policy`, `X-Content-Type-Options`, `Cross-Origin-Opener-Policy`, `-Embedder-Policy`, `-Resource-Policy` posés par WordPress, le thème ou une extension sont écrits dans un fichier à côté de la page (`index….html.headers`, `PageCache::headersFile()`, avant la page, 10 lignes de 8 Ko au plus) et renvoyés à chaque visite, relus avec la même liste. Avant, seule la première visite était protégée ; les suivantes, servies depuis le cache, ne l'étaient plus (cadres permis, CSP absente). La page reste servie par Apache et nginx, qui ne peuvent pas rejouer ces en-têtes : la description des deux réglages de service direct demande de les déclarer dans la configuration du serveur (constat F-01 de l'audit du 9 décembre 2026).
- Page avec une `Content-Security-Policy` à jeton unique (`'nonce-…'`) : jamais enregistrée (raison `csp-nonce`, expliquée dans le Diagnostic), car le même jeton serait servi à tous.
- Version mobile séparée : `Vary: User-Agent, Sec-CH-UA-Mobile` sur les pages servies par PHP, pour qu'un proxy ou un CDN garde une copie par appareil (F-05).

### 1.25.0

- Assistant de compatibilité, jeton d'analyse : un seul jeton valable par utilisateur (métadonnée `celeris_probe_token`), retiré au lancement d'une nouvelle analyse et à la fin de chaque analyse, terminée, arrêtée ou en erreur (nouvelle route `POST /assistant/end`, appelée par `assistant.js`, ainsi qu'à l'enregistrement et au contrôle). Avant, chaque jeton restait valable 2 heures, et plusieurs à la fois (constat S-04 de l'audit du 9 décembre 2026). Métadonnée supprimée à la désinstallation.
- Page analysée : `X-Frame-Options: SAMEORIGIN` et `Content-Security-Policy: frame-ancestors 'self'` au lieu du retrait de `X-Frame-Options` (affichable dans le cadre de l'écran de Celeris, jamais dans celui d'un autre site, même si le site interdit tout cadre) ; `Referrer-Policy: no-referrer` (le jeton, dans l'adresse, n'est plus transmis aux services appelés par la page) ; `Cache-Control: no-store` (jamais gardée par un proxy ou un CDN). Pas de `private`, que l'optimiseur prendrait pour une page personnelle (R-05).

### 1.24.0

- Requêtes du site vers lui-même : contrôle unique `Urls::isOwnUrl()` (http ou https, même hôte que l'adresse du site, **même port**, sans identifiants `user:pass@`), appliqué :
  - au préchargement, juste avant chaque visite (`Preloader::prepare()`, adresse ignorée avec la raison `invalid-url`), quelle que soit l'origine de l'adresse (plan du site, vidage, « Toujours vider ces URL », liens de traduction, filtres) ;
  - aux réglages « Toujours vider ces URL » et « Plans du site à précharger » (forme `//hôte:port/` comprise) ;
  - aux liens de traduction lus dans les pages en cache (`Alternates::absolute()`) ;
  - aux pages proposées par l'assistant (`Assistant::suggestedPages()`, et cases cochées dans `assistant.js`, qui ne passaient pas par le contrôle des adresses saisies : le jeton d'analyse est transmis dans l'adresse) ;
  - aux pages lues par la surveillance des mises à jour (`UpdateWatch::scan()`, désormais sans redirection et limitée à 2 Mo).

  Avant, une adresse du même domaine sur un autre port (`https://site:6379/`) faisait interroger un autre service du serveur à chaque modification de contenu (constats P-03, S-16, N-12, R-04, N-11 de l'audit du 9 décembre 2026). `Collector::isSiteUrl()` délègue à la même fonction.
- Vérification du certificat des requêtes du site vers lui-même réglée partout par le filtre de WordPress `https_local_ssl_verify` (`Urls::verifyLocalSsl()`, faux par défaut comme dans WordPress) : diagnostic, contrôles nginx, Apache et WebP, préchargement (y compris en parallèle, où la vérification n'est plus coupée sur chaque sous-requête si le filtre la demande), surveillance des mises à jour. Avant, elle était coupée en dur à 6 endroits, sans moyen de la réactiver (S-17).

### 1.23.0

- Multisite refusé : l'activation sur un réseau WordPress est annulée avec un message (`Lifecycle::activate()` : `deactivate_plugins()` puis `wp_die()`, avant toute écriture). Le cache, le drop-in, `wp-config.php`, le `.htaccess` et le fichier témoin nginx sont communs à tout le réseau, et chaque réglage était à la portée de l'administrateur de n'importe quel sous-site (`manage_options`) : vidage ou désactivation du cache de tous les sites, réécriture de `wp-config.php` et du `.htaccess` (constat S-02 de l'audit du 9 décembre 2026). Une installation antérieure sur un réseau affiche un avis d'erreur sur tous les écrans d'administration (`Admin::notices()`), sans rien changer d'office.

### 1.22.0

- Image principale (LCP) préchargée : seulement un fichier image (extensions `jpg`, `jpeg`, `jpe`, `png`, `gif`, `webp`, `avif`, `svg`, `bmp`, `LcpPriority::isImage()`), du site ou d'un domaine déclaré (`LcpPriority::allowed()`, désormais public). Appliqué aux nouvelles mesures (`Beacon::source()`), aux mesures déjà stockées et à tout préchargement ajouté dans le `<head>` (`preloadBackgrounds()`), y compris pour l'image devinée. Avant, une dizaine de fausses mesures pouvait faire précharger par chaque visiteur une vidéo, une archive ou une adresse PHP jamais mise en cache (`xmlrpc.php`, API REST), qui démarrait WordPress à chaque visite même quand Apache ou nginx servent la page (constats P-01 et N-02 de l'audit du 9 décembre 2026).
- Image devinée (`LcpGuess`) : les commentaires et le contenu de `<textarea>`, `<noscript>`, `<script>`, `<template>` et `<title>` sont ignorés (`maskInert()`, positions conservées, bloc non fermé masqué jusqu'à la fin) : une balise `<img>` écrite dans une zone de texte par un Auteur n'est plus prise pour l'image principale (O-01).
- Mesures des visiteurs : refusées si le navigateur indique une autre origine (`Origin` différent du domaine et du port du site, `Sec-Fetch-Site` autre que `same-origin` ou `none`, `Beacon::sameOrigin()`) ; une requête sans ces en-têtes reste acceptée (P-02). Compteur quotidien lu dans la table (`COUNT(*)` sur l'index du jour, `Store::countDay()`) au lieu d'une option lue puis réécrite, qui perdait des envois simultanés (S-15) ; l'ancienne option `celeris_vitals_quota` n'est plus écrite. Script de mesure absent des pages personnelles (`Optimizer::isPersonalPage()` : panier, commande, compte) et pendant une analyse de l'assistant (P-08, R-05).

### 1.21.1

- Assistant de compatibilité : le mode analyse ne définit plus `DONOTCACHEPAGE` (`Recipes\Assistant::register()`). Depuis 1.15.0, `Optimizer::isPersonalPage()` y voyait une page personnelle : aucun script n'était retardé pendant l'analyse, chaque page était jugée « rien à garder », les recettes appliquées étaient notées comme contrôlées sur le site (`Recipes::recordSiteCheck()`) et UpdateWatch prenait une référence faussée. La page analysée reste hors du cache : son adresse porte le paramètre d'analyse, qui contourne le cache, et le filtre `celeris_cache_store_page` renvoie faux. Une page réellement personnelle (panier…) garde son propre `DONOTCACHEPAGE`, comme pour un visiteur. Constat R-01 de l'audit de sécurité du 9 décembre 2026.

### 1.21.0

- Cache mémoire (APCu) retiré : aucun gain mesuré (1.19.0 et 1.20.0), le coût d'une page servie par PHP vient du démarrage de PHP et non de la lecture du fichier, que le système garde déjà en mémoire. Supprimés : `src/Engine/RamCache.php`, `src/Admin/RamStatus.php`, réglages `ram_cache` et `ram_cache_mb`, carte « Cache en mémoire vive (RAM) », routes `/ram` et `/ram/clear`, en-tête `X-Celeris-Ram`, paramètre `$locked` de `Page::toggle()` et classe `cel-field-locked`. À la mise à jour, l'option `celeris_ram_secret` et les clés APCu `celeris:` encore présentes sont retirées (`Lifecycle::removeRamCache()`). Conservé de 1.19.0 : les messages du diagnostic nginx. Étudié et écarté : un cache sur tmpfs (`/dev/shm` ou montage dédié) servi par Apache ou nginx, sans gain attendu face au cache de fichiers du système, avec des risques (mémoire partagée par tous les comptes, sans quota ; montage réservé à root ; lien symbolique exigé par Apache).

### 1.20.0

- Sécurité du cache mémoire (APCu) : chaque copie mise en mémoire est signée (HMAC SHA-256 du chemin du fichier, de sa signature `fstat`, des en-têtes et du contenu) avec un secret aléatoire de 64 caractères (option `celeris_ram_secret`, non chargée d'office, supprimée à la désinstallation), écrit dans le fichier de configuration du domaine et jamais dans APCu. Une copie modifiée, fabriquée par un autre site du même groupe de processus PHP, écrite avec un autre secret ou par une version antérieure est refusée et retirée ; la page est servie depuis le disque. Les en-têtes d'une copie en mémoire passent par la même liste que ceux des fichiers (`X-Robots-Tag` seulement, sans retour à la ligne, `PageCache::isStoredHeader()`) ; sinon la copie est ignorée. Sans secret dans la configuration (configuration d'une version antérieure), le cache mémoire reste inactif jusqu'à sa réécriture.

### 1.19.1

- Section Cache, carte « Cache en mémoire vive (RAM) » : sans APCu, l'interrupteur « Garder en mémoire les pages les plus visitées » et le budget mémoire sont grisés et non modifiables (`disabled`, classe `cel-field-locked` ; nouveau paramètre `$locked` de `Page::toggle()`). Avant, l'interrupteur paraissait utilisable et l'enregistrement le remettait à « non » sans prévenir.

### 1.19.0

- Cache mémoire facultatif des pages servies par PHP (`src/Engine/RamCache.php`, réglages `ram_cache`, désactivé par défaut, et `ram_cache_mb`, 32 Mo, de 8 à 1024 ; carte « Cache en mémoire vive (RAM) » de la section Cache). Une page en cache servie au moins `MIN_HITS` (2) fois par le drop-in est copiée dans la mémoire partagée APCu (au plus 2 Mo par page, durée de vie 24 h), puis envoyée depuis la mémoire tant que son fichier garde la même signature (`fstat` : taille, date, inode, date de changement, périphérique) ; mise en mémoire au moins 2 s après l'écriture du fichier (pas d'inode sous Windows). Le fichier reste la référence : vidage, expiration et régénération s'appliquent aussitôt. Budget par installation (clés préfixées par l'empreinte du dossier du cache), plafonné à la moitié de `apc.shm_size` (APCu partagé, vidé entièrement quand il est plein avec `apc.ttl=0`) ; les copies mises en mémoire le plus tôt sortent d'abord. Index modifié sous verrou APCu (`apcu_add`, 5 s) : verrou pris, la page n'est pas mise en mémoire cette fois. Copies retirées au vidage complet, à la désactivation de l'extension et quand le réglage est coupé (toutes les clés de l'installation, par `APCUIterator`) ; copies dont le fichier a disparu retirées après le vidage d'une page, d'une arborescence ou des pages expirées (`RamCache::prune()`). Réglage forcé à « non » à l'enregistrement si APCu n'est pas actif. Fichier chargé par `PageCache` seulement si le réglage est actif. En-tête de diagnostic `X-Celeris-Ram: HIT|MISS`, `Server-Timing` « Cache (PHP, RAM) ». État et statistiques (`src/Admin/RamStatus.php`, routes `/ram` et `/ram/clear`) : APCu, état, mémoire utilisée, pages servies depuis la mémoire ou le disque (réponses 304 et HEAD non comptées). Mesuré sur le site de test (Windows, nginx, PHP 8.5 en FastCGI, APCu 5.1.28, 150 visites par série) : aucun gain mesurable (temps PHP médian 1,1 ms avec, 1,0 ms sans) ; mémoire APCu propre à chaque processus PHP-CGI sous Windows (une copie par processus).
- Diagnostic, « Chemin de réponse » sous nginx : interrupteur nginx actif mais page servie par PHP signalé (règles absentes ou nginx non rechargé, renvoi vers « Vérifier les règles nginx ») ; sinon, conseil d'ajouter les extraits de la section Cache puis d'activer l'interrupteur (au lieu de la section Outils).

### 1.18.5

- Section Cache : seul le réglage du serveur détecté est affiché. « Servir les pages en cache par Apache, sans PHP » seulement sur un serveur qui lit les `.htaccess` (plus de ligne grisée « Indisponible » sous nginx) ; « Servir les pages en cache par nginx, sans PHP » seulement sous nginx ; aucun des deux sur un autre serveur. À l'enregistrement depuis l'administration, le réglage de l'autre serveur est forcé à « non » (`nginx_direct` hors nginx, comme `apache_direct` hors Apache).

### 1.18.4

- Administration : quand le serveur ne transmet pas les adresses `/wp-json/` à WordPress (réponse 404 qui ne vient pas de WordPress : nginx sans règle pour WordPress, réécriture absente), les écrans de Celeris passent par `index.php?rest_route=…` (`restFallback`, localisé dans `Admin.php` ; repli dans `api()` de `assets/admin.js`, `assets/assistant.js` et `assets/images.js`). Avant, l'enregistrement des réglages échouait avec « Une erreur s'est produite ».

### 1.18.3

- Cache, sous nginx : interrupteur « Servir les pages en cache par nginx, sans PHP » (réglage `nginx_direct`, désactivé par défaut, `src/NginxServe.php`). PHP ne peut ni modifier la configuration de nginx ni la recharger : les extraits de `Nginx` sont ajoutés une fois, et ne servent les pages que si le fichier témoin `wp-content/cache/celeris/.nginx-on` existe (`if (!-f …)`, évalué à chaque requête). Le réglage crée ou supprime ce fichier (enregistrement des réglages, installation, mise à jour s'il a disparu) ; le vidage du cache ne le touche pas, la désactivation de l'extension le supprime avec le dossier du cache. Bouton « Vérifier les règles nginx » (route REST `POST /nginx/check`) : l'accueil est demandé avec l'en-tête `X-Celeris-Probe: 1`, auquel le drop-in répond toujours `X-Celeris-Server: php` ; son absence signifie que PHP n'a pas été démarré. Signale aussi des règles d'avant 1.18.3 (pages servies sans PHP alors que l'interrupteur est désactivé). Les extraits de la section Outils contiennent la même condition.

### 1.18.2

- Cache, serveur qui ne lit pas les `.htaccess` (`BrowserCache::isApache()` faux, nginx notamment) : « Servir les pages en cache par Apache, sans PHP » est affiché indisponible (interrupteur grisé, sans `data-setting`) et forcé à « non » à l'enregistrement des réglages (`RestController::saveSettings()`, requête de l'administration seulement : en ligne de commande le serveur n'est pas connu). Sous nginx, son équivalent « Servir les pages en cache par nginx, sans PHP » s'affiche juste en dessous avec les extraits de `Nginx` à copier (mêmes extraits que la section Outils). Un serveur nginx placé devant Apache, qui transmet les pages à Apache, reste vu comme Apache : le réglage y reste disponible.

### 1.18.1

- Ronds de résultat (diagnostic d'une page, environnement serveur) : infobulle au survol et nom accessible (OK, À vérifier, Problème, Information), via `icon()` de `assets/admin.js`. Légende ajoutée sous « Environnement serveur », comme sous le diagnostic.

### 1.18.0

- Diagnostic d'une page : nouvelle ligne « Chemin de réponse » pour une page servie depuis le cache (`Inspector::responsePath()`). Programme qui l'envoie (Apache sans PHP, ou PHP), temps de réponse médian de 5 requêtes faites depuis le serveur lui-même, et comparaison avec le même fichier demandé à son adresse publique (envoyé par le serveur web, sans PHP) : gain estimé, puis conseil adapté au serveur (réglage Apache, règles nginx, écart négligeable). Signale aussi des règles Apache activées mais non appliquées (`.htaccess` non lu, mod_rewrite absent, serveur placé devant Apache), et une réponse sans en-tête de diagnostic alors qu'une copie existe (probablement envoyée par nginx ou par un cache placé devant le site). Adresses avec paramètres et pages avec `X-Robots-Tag` : toujours servies par PHP, signalé comme tel.
- En-têtes de diagnostic (réglage `debug_header`) : `X-Celeris-Server: php` sur une copie envoyée par le drop-in (les règles Apache envoient déjà `apache`) et `Server-Timing: celeris-hit;dur=…` (temps passé depuis le début de la requête, démarrage de PHP compris). Permet de séparer le temps de PHP de l'attente dans le serveur web.
- Outils : carte « Environnement serveur » (`src/Admin/Environment.php`, route REST `GET /environment`, administrateurs seulement). Lecture seule, aucun service externe, aucune commande système : type d'hébergement estimé avec niveau de confiance et indices (poste local, conteneur, mutualisé, VPS, dédié), système, serveur web et modules Apache visibles, PHP et OPcache, base de données, mémoire de la machine, limite mémoire du compte (cgroups v1 et v2), processeurs et charge, système de fichiers du cache, stockage en mémoire (`/dev/shm` : type, taille, droits), caches d'objets disponibles (aucune connexion). Termine par un avis sur un cache en mémoire vive : d'abord vérifier le chemin de réponse ; sans stockage en mémoire, ou sans quota vérifiable, le cache sur disque reste le choix sûr. Une information inaccessible (open_basedir, système masqué) est affichée comme non mesurable, jamais estimée. Mesures détaillées seulement sous Linux.
- Vidage complet : plus d'avertissement PHP quand le dossier du cache ne peut pas être renommé (dossier verrouillé, Windows) ; il est alors supprimé directement, comme avant.
- Pas de cache en mémoire vive ajouté : sur un serveur Linux, les pages en cache lues souvent sont déjà en mémoire (cache de pages du système), et le gain mesurable vient de l'envoi sans PHP. Relevé GTmetrix (Londres) sur un hébergement réel : même fichier en cache servi par PHP, Backend 189 ms ; demandé directement au serveur web, 62 ms.

### 1.17.1

- Auteur indiqué dans l'en-tête de l'extension (`Author: DSI - Florent PRIEUR`, liste des extensions de WordPress) et en tête du README.

### 1.17.0

- Pages en cache servies par Apache sans démarrer PHP (`src/ApacheServe.php`, réglage `apache_direct`, désactivé par défaut, section Cache) : règles mod_rewrite ajoutées en tête du bloc Celeris du `.htaccess` (`BrowserCache::apacheRules()`), avant celles de WordPress. Mêmes conditions que le drop-in et que l'extrait nginx : GET ou HEAD, chaîne de requête vide (paramètres ignorés : drop-in), chemin terminé par `/` sans `..`, hôte en minuscules sans port, agent du préchargement exclu, cookies refusés (motif `"!(^|;\s*)(…)"` sur l'en-tête Cookie, issu de `rejected_cookies_regex`), suffixes `-https` (HTTPS, port 443, `X-Forwarded-Proto`) et `-mobile` (cache mobile séparé : `Sec-CH-UA-Mobile` décisif s'il est présent, sinon mêmes repères que `Engine\Request::isMobile()`). Version `.gz` aux navigateurs qui l'acceptent (`ForceType text/html`, `Content-Encoding: gzip`, `no-gzip` contre la recompression) ; en-têtes `Cache-Control: no-cache`, `Vary: Accept-Encoding` (+ `User-Agent` avec le cache mobile), `X-Celeris-Cache: HIT` et `X-Celeris-Server: apache` (en-têtes de diagnostic). Règles réécrites à l'enregistrement des réglages et quand la configuration change (`Purger::flush()`), retirées à la désactivation.
- Garde-fou : après écriture de règles de réécriture, l'accueil est demandé (`BrowserCache::breaksSite()`) ; une erreur 500 remet l'ancien `.htaccess`, désactive le réglage et affiche un message (`celeris_htaccess_reverted`).
- Limite : Apache ne connaît pas l'âge des fichiers ; une copie expirée reste servie jusqu'au nettoyage horaire (au plus une heure de plus ; pages avec jetons de sécurité : marge de deux heures). Pages avec `X-Robots-Tag` : autre nom de fichier, toujours servies par PHP.
- Vérifié sur le site de test (Apache 2.4.68, Laragon) : première version des règles refusée par Apache (`RewriteCond: bad flag delimiters`, `!` placé hors des guillemets d'un motif avec espace) → erreur 500, `.htaccess` restauré à la main, puis motif corrigé (`"!…"`) et garde-fou ajouté ; garde-fou essayé avec une règle invalide : `reverted`, `.htaccess` remis à l'identique, réglage désactivé, message prévu. Règles corrigées : accueil, boutique, produit servis par Apache (`HIT`, `apache`, gzip) ; contenu décompressé identique au fichier en cache, une seule compression ; sans compression : fichier `.html` identique ; HEAD sans corps ; version mobile servie au téléphone, version ordinateur avec `Sec-CH-UA-Mobile: ?0` (empreinte identique au fichier) ; passent par PHP : utilisateur connecté et panier (cookies), paramètre de suivi (drop-in, `HIT`), autre paramètre, préchargement de Celeris, POST, adresse sans barre finale, hôte en majuscules, panier (chemin exclu) ; cookies sans rapport et valeur de cookie ressemblant à un nom refusé : Apache ; `/boutique/%2e%2e/` : chemin résolu par Apache avant les règles (page parente publique). Produit modifié : copie supprimée, régénérée avec le nouveau titre, puis servie par Apache. Page affichée normalement dans Chrome. Réglage désactivé : règles retirées, page servie par le drop-in. Temps jusqu'au premier octet (300 requêtes, médiane) : accueil 1,53 → 0,91 ms, boutique 1,47 → 1,10 ms, produit 1,50 → 1,15 ms (poste local rapide ; gain réel à mesurer sur l'hébergement).

### 1.16.1

- Correction de l'alerte « autre outil de cache » (1.16.0) : les dossiers de WP Rocket désactivé (`wp-content/cache/wp-rocket`, `background-css`), modifiés moins de deux jours plus tôt, étaient signalés à tort. Un dossier n'est plus signalé que s'il change après que Celeris l'a vu : référence des dates de modification (élément le plus récent sur trois niveaux) dans l'option `celeris_cache_conflict_seen` (`Conflicts::folderTimes()`, `latestTime()`), relevée au premier contrôle sans signal, mise à jour quand un dossier apparaît ou disparaît, reprise par « Réparer l'installation » (`Conflicts::resetSeen()`, route `repair`) ; option supprimée à la désinstallation.
- Vérifié sur le site de test (dossiers simulés) : fichiers d'une extension désactivée écrits juste avant la première vue : aucun signe ; contrôle suivant sans changement : aucun signe ; nouveaux fichiers écrits ensuite : signalé, et encore au contrôle suivant ; après « Réparer l'installation » : aucun signe ; dossiers supprimés : aucun signe, référence vidée.

### 1.16.0

- Base générique « formulaires » : `PageCache::headersRefusalReason()` note le premier cookie `HttpOnly` posé par la réponse (`isServerOnlyCookie()` : ni suppression — valeur vide, `deleted`, `Max-Age` ≤ 0, date passée —, ni cookie de session PHP) ; `refusalReason()` refuse la page (`form-cookie`) si elle contient un `<form … method="post">`. Raison ajoutée aux raisons délibérées du préchargement et au diagnostic (texte traduit).
- Module `Compat\SpamProtection` rangé dans `archive/Compat/` : plus aucun module propre à une extension en dehors de WooCommerce.
- `Compat\Conflicts` réécrit sans liste de noms : `detected()` (dossiers de `wp-content/cache/` autres que celui de Celeris avec un élément modifié depuis moins de deux jours, sur trois niveaux au plus et 200 éléments par dossier ; `.htaccess` : `RewriteRule`/`RewriteCond` vers `wp-content/cache/<autre dossier>`, `CacheLookup`, `CacheEnable` ; filtre `celeris_cache_conflicts`). Message d'administration et contrôle « Aucune autre extension de cache » de l'état du site : signes trouvés au lieu des noms d'extensions.
- Vérifié sur le site de test : Spam protection without captcha 1.2 installée (wordpress.org) et activée : article avec formulaire de commentaire non mis en cache (`form-cookie`, `Set-Cookie: spwc_cookie2=…; HttpOnly`), page sans formulaire et accueil en cache ; envoi réel d'un commentaire avec le cookie posé par le serveur : accepté (302, commentaire en attente) ; sans ce cookie (cas d'une copie en cache) : refusé (403, « Cookie check failed ») ; extension désactivée : article avec commentaires de nouveau en cache, produit WooCommerce (formulaire d'ajout au panier en POST) en cache ; `agence-web` : accueil, contact (formulaire en POST) et page de l'agence en cache. Conflits : aucun signe sur le site tel quel ; dossier récent simulé dans `wp-content/cache/` : signalé ; même dossier vieux de cinq jours : non signalé ; `.htaccess` avec une règle vers un autre dossier de cache, puis avec `CacheLookup` : signalé ; `.htaccess` restauré à l'identique : aucun signe ; Autoptimize 3.1.17 installé et actif (absent de l'ancienne liste) : « fichiers de cache récents dans wp-content/cache/autoptimize », message traduit ; Autoptimize retiré ensuite.

### 1.15.0

- Étape 5 du plan du 2026-12-01 : base générique « boutique / pages personnelles » et module WooCommerce réécrit sur ses fonctions publiques.
- `Optimizer::isPersonalPage()` : `DONOTCACHEPAGE`, ou `Cache-Control` avec `private` (visiteur anonyme) ; `Optimizer::optimizesScripts()` utilisé par `Scripts::applyDefer()`, `delay()` et `deferInline()` avant le filtre `celeris_scripts_optimize_page`.
- `RestController::isLoginUrl()` : mots entiers du chemin (`login`, `signin`, `connexion`, `connect`, `account`, `compte`, `member(s)`, `membre(s)`, `espace`, `client`, `customer`, `anmelden`, `konto`) en plus de `wp-login.php` et du filtre.
- Module WooCommerce : retirés `optimizeScripts()` (remplacé par la page personnelle), `allowStorage()` (le moteur respecte déjà `DONOTCACHEPAGE`), `loginUrls()` (adresse reconnue), `removeOrderPagesFromPreload()` (recherche SQL des codes courts et des blocs dans le contenu ; pages refusées par le préchargement), `addShopUrl()` (la page boutique est l'archive des produits, déjà vidée), liste fixe des types de commandes (seul `wc_get_order_types()` reste). Restent, sur fonctions, actions, réglages et noms de blocs publics : chemins exclus, page personnelle pour les doublons (blocs), stock, réglages de la boutique, cookies, commandes protégées, écran de commande.
- Réglages d'extension qui videraient tout le cache (option au nom d'une extension active) : non retenu ; les réglages de la boutique restent listés dans le module.
- Vérifié sur le site de test (WooCommerce 11.3.1), même relevé avant et après : panier, commande, compte exclus dès le drop-in, sans script retardé ; produit et boutique en cache (31 et 25 scripts retardés) ; page dupliquée avec le bloc panier non enregistrée (`donotcachepage`), sans script retardé ; cookies de panier et de session : pas de cache ; vidage du produit, de l'accueil, de la boutique et de la catégorie après un changement de stock ; 17 réglages de la boutique ; « Mon compte » reconnue dans le diagnostic. Différences attendues : `shop_subscription` n'est plus ajouté d'office (présent dans `wc_get_order_types()` quand une extension d'abonnements l'enregistre) ; pages de panier plus retirées du préchargement d'avance (écartées sans requête, raison `excluded-uri`, ou après une requête, raison `donotcachepage`). Parcours réel : ajout au panier (`?add-to-cart`) → cookies de session et de panier posés → produit, boutique et panier servis hors cache avec le produit dans le panier ; stock passé de 10 à 7 → page produit vidée puis régénérée (« 7 en stock »). Sans WooCommerce (extension d'essai temporaire) : page signalée par `nocache_headers()` (raison `no-store`) et page avec `DONOTCACHEPAGE` jamais en cache, 0 script retardé ou différé ; page ordinaire : en cache, 25 scripts retardés.

### 1.14.0

- Étape 4 terminée : plus aucun module de consentement. Modules `Compat\Complianz` et `Compat\ConsentBanners` (version réduite de 1.13.0 : `archive/Compat/ConsentBanners-reduit-1.13.0.php`) rangés dans `archive/Compat/`. Réglage `compat_disabled` conservé (sans effet tant qu'aucun module n'est facultatif).
- `Consent::handles()` (scripts de consentement déclarés à WordPress, utilisé par `Scripts::delay()`), `Consent::stylesheetKeywords($html)` (vocabulaire + préfixes des noms des scripts reconnus, `Styles::optimizeSheets()`), `Consent::prioritize()` (étape « consent » de l'optimiseur, après le rendu différé ; dépendances lues dans `wp_scripts()` ; filtre `celeris_consent_priority`, remplace `celeris_complianz_priority`).
- Texte des modules automatiques : « pages personnelles, panier, formulaires ».
- Perdu : protection automatique de tarteaucitron.js, Real Cookie Banner et Axeptio (fichiers sans aucun signe du consentement).
- Vérifié : page d'accueil d'`agence-web` (Complianz 7.5.7) identique avec le module (1.13.0) et sans (1.14.0), à des identifiants aléatoires du thème près (mêmes scripts dans le même ordre, réglages et script de la bannière non retardés, juste après jQuery ; feuille `cmplz-banner-1-optin-css` réduite en copie minifiée seulement, ni intégrée ni réduite) ; bannière affichée en 0,32 s (Chrome, deux fois) et 0,33 s (Firefox), page en cache ; page factice : bloc de consentement (réglages, script, code après) placé après jQuery différé, ou avant le premier script différé ; laissé en place s'il dépend d'un script qui n'est pas de consentement ou si `celeris_consent_priority` vaut false ; déplacé s'il dépend de jQuery ; préfixe `wp` ignoré ; 17 cas de reconnaissance inchangés.

### 1.13.0

- Base générique « consentement » (étape 4 du plan du 2026-12-01) : `src/Consent.php` (`isConsentScript()`, `stylesheetKeywords()`, filtre `celeris_consent_script`). `Optimizer\Scripts::delay()` ne retarde jamais un script reconnu, ni ses réglages et son code en ligne (`consentHandles()` : balises `<handle>-js` avec fichier reconnues, puis `<handle>-js-extra|before|after`). Mots du consentement ajoutés par défaut aux filtres `celeris_css_inline_exclusions` et `celeris_rucss_exclusions`.
- Module `Compat\ConsentBanners` réduit à tarteaucitron.js, Real Cookie Banner et Axeptio (aucun signe du consentement dans leurs fichiers) ; version complète rangée dans `archive/Compat/ConsentBanners.php`. Module Complianz inchangé.
- Vérifié : 17 cas (bannières courantes, amorce TCF, mode consentement Google, API WP Consent reconnus ; Google Analytics, script en ligne lisant `document.cookie`, scripts de thème et de Contact Form 7 retardables ; `js-cookie` reconnu en trop) ; page factice : `cmplz-cookiebanner-js-extra` et son script jamais retardés, script de thème et ses réglages retardés ; site de test, retardement actif, sans module pour elles : bannières CookieYes 3.5.9 et Cookie Notice 3.1.21 affichées sans geste en 1,3 s et 0,9 s (14 autres scripts retardés) ; Real Cookie Banner : fichiers non retardés grâce au module réduit ; `agence-web` (Complianz) : bannière en 0,3-0,4 s sur page en cache.

### 1.12.0

- Base générique « contenus globaux » (étape 3 du plan du 2026-12-01) ; module `Compat\UpSolution` rangé dans `archive/Compat/`.
- `Purger::queuePost()` : un contenu dont le type n'a pas de page à lui (`is_post_type_viewable()` faux) et a une interface d'administration (`show_ui`), modifié hors tâche planifiée par un utilisateur qui a `edit_post` sur lui, vide tout le cache (`isSharedContentEdit()`, filtre `celeris_cache_shared_content_edit`) ; sinon, comportement d'avant (contenu public : ses adresses ; non public : rien). `Purger::sharedContentTypes()` liste ces types sous « Types de contenus qui vident tout le cache ».
- `Hooks::onOptionUpdated()` : option dont le nom contient celui du thème actif (`get_template()`, `get_stylesheet()` ; minuscules, `-` = `_`, mot entier entre `_`, 3 caractères au moins) enregistrée en POST hors battement de cœur et hors tâche planifiée par un utilisateur qui a `edit_theme_options` → vidage complet (`isThemeOptionsSave()`) ; `_transient*`, `_site_transient*` et `celeris*` ignorées.
- Perdu : pas de cache refusé pour une page dont un élément à affichage conditionnel UpSolution est caché (aucun signal générique : UpSolution Core ne le signale qu'avec WP Rocket).
- Textes : présentation des modules automatiques (« langue des pages » retiré, plus aucun module de langue depuis 1.9.1), « Vidage automatique » et aide du réglage des types de contenus.
- Vérifié sur le site de test (Impreza 9.5.1, UpSolution Core 8.40.1, WooCommerce) : types reconnus `wp_block`, `wp_navigation`, `shop_order`, `us_testimonial`, `us_header`, `us_content_template`, `us_page_block`, `us_grid_layout` (avec Kadence Blocks : en-têtes, formulaires… ; avec Real Cookie Banner : cookies et bloqueurs de la bannière ; aucun avec Contact Form 7, Elementor, Fluent Forms, Forminator, WPForms, MetaSlider, Smart Slider, WPBakery, Slider Revolution) ; en-tête publié ou modifié par l'administrateur : tout le cache ; modifié par une tâche planifiée ou sans utilisateur : seulement l'accueil et ses archives ; article : ses adresses ; option `usof_options_Impreza` (enregistrée par UpSolution Core en AJAX) en POST administrateur : tout le cache ; en GET, battement de cœur, tâche planifiée, visiteur, `_transient_impreza_…`, `astra-settings`, `impressions_count`, `wpcf7` : rien ; option factice au nom du thème par le vrai crochet `updated_option` : tout le cache.

### 1.11.0

- Surveillance des mises à jour du thème et des extensions (`Recipes\UpdateWatch`, option `celeris_update_watch`, tâche `celeris_update_watch`) : relevé des versions (thème parent et enfant, extensions actives, Celeris excepté) ; contrôle une minute après `upgrader_process_complete`, `activated_plugin`, `deactivated_plugin`, `switch_theme`, et chaque jour ; scripts des pages de l'assistant (`Assistant::suggestedPages()`) relus sans navigateur (`UpdateWatch::scan()`, `scriptsOf()` : identifiant, sinon chemin du fichier, ceux de Celeris ignorés) et comparés à la référence relevée après la dernière analyse terminée (`recordAnalysis()`, appelée par les routes `assistant/checked` et `assistant/save`, analyse « Partir de zéro » comprise). Message d'administration avec les changements, les nouveaux scripts, « Ouvrir l'assistant de compatibilité » et « Ignorer » (`admin-post`, jeton de sécurité ; scripts ajoutés à la référence). Ligne d'état sous l'assistant. Tâches retirées à la désactivation, option et tâches supprimées à la désinstallation.
- Vérifié sur le site de test : référence de 118 scripts relevée en 25 s (12 pages) ; contrôle sans mise à jour : rien ; mise à jour simulée Impreza 9.5.1 → 9.6.1 et UpSolution Core 8.40.1 → 9.6.1 (copies fournies) : les deux mises à jour nommées et le nouveau script `us_responsive_state_class` trouvé (le site de test n'a pas d'en-tête Impreza, d'où l'absence de `us_header_state_class`), message affiché sur le tableau de bord et pas sur l'écran des articles ; « Ignorer » : message retiré, script ajouté à la référence ; retour en 9.5.1 : changement noté, aucun message ; fin d'analyse par la route REST : relevé de référence programmé.

### 1.10.0

- Recettes de thèmes et d'extensions retirées du catalogue livré (14 : Impreza ×2, Astra, Elementor ×2, Slider Revolution, Forminator, WPForms Lite, Spectra, MetaSlider, WP Go Maps, galerie WooCommerce, Post Views Counter, Polylang), rangées dans `archive/recipes/` ; sauvegarde complète du catalogue d'avant (21 recettes) dans `archive/recipes-sauvegarde-2026-12-03/`. Restent les 7 recettes de services externes. Le thème et les extensions de chaque site passent par l'assistant (recette du site).
- Transition sans changement sur les sites : `Recipes::compile()` conserve, dans l'option `celeris_recipes_kept`, la différence entre les ajouts calculés avant et après le retrait des recettes appliquées qui ne sont plus au catalogue (`keepRetired()`, aucun nom dans le code) ; `Recipes::apply()` et `added()` les appliquent comme avant (conditions de pages comprises). Section Compatibilité : encadré « Conservé des recettes retirées » (recettes, mots-clés, conditions) avec la marche à suivre et le bouton de suppression (route REST `POST /recipes/kept/delete`, `Recipes::deleteKept()`, cache vidé). Option supprimée à la désinstallation.
- Section Compatibilité : introduction réécrite (assistant pour le thème et les extensions, interrupteurs pour les services) ; section « Recettes pour les plugins et le thème de ce site » affichée seulement si une recette de ce type est ajoutée par le filtre `celeris_recipes` ; description du menu « Assistant et exceptions des services ».
- Vérifié sur le site de test (recettes Impreza appliquées avant la mise à jour) : ajouts effectifs identiques avant et après, champ par champ et conditions comprises ; scripts du thème toujours non retardés après la mise à jour ; suppression par le bouton : scripts de nouveau retardés, rien de conservé ; écran : encadré affiché, 7 services, plus de section de recettes de thème.

### 1.9.1

- Règle générique « langue choisie d'après le navigateur » dans le moteur (`Engine\PageCache::refusalReason()`) : pas de mise en cache d'une réponse `Vary: Accept-Language` (`vary-language`) ni d'une page dont `<html lang>` contredit la langue déclarée pour son adresse par ses propres liens `hreflang` (`language-mismatch` ; liens `alternate` de l'en-tête, même domaine, `x-default` ignoré, comparaison sur la langue principale). Les deux raisons sont des exclusions voulues pour le préchargement et sont expliquées par le diagnostic.
- Module Sublanguage retiré (`src/Compat/Sublanguage.php` supprimé ; version complète déjà dans `archive/Compat/`) : la règle générique le remplace. Plus de module de langue.
- Vérifié sur le site de test : 16 cas de la règle (adresse déclarée fr affichée en anglais, relative, encodée, entre apostrophes, x-default seul, adresse absente des liens, autre domaine, variantes régionales, canonical, lien hors de l'en-tête) ; Sublanguage 2.14 installé depuis wordpress.org (fr sans préfixe, en sous `/en/`, détection automatique) : copie anglaise de `/page-d-exemple/` refusée (`language-mismatch`), copie française gardée et servie, `/en/page-d-exemple/` en cache ; avec le préfixe de la langue par défaut affiché, redirection 302 vers la langue du visiteur (jamais en cache) et pages `/fr/…`, `/en/…` en cache ; aucun refus avec TranslatePress 3.4.1, Polylang 3.9.2 ni sans extension de langue.

### 1.9.0

- Base générique « traductions » (deuxième étape du passage aux mécanismes génériques) : `Celeris\Alternates` lit les liens `<link rel="alternate" hreflang>` de l'en-tête d'une page (copie en cache, 256 Ko lus au plus, 100 liens au plus, adresses du site sans paramètre, la page elle-même exclue ; filtre `celeris_cache_alternate_urls`).
  - Vidage : `Purger::flush()` ajoute aux adresses à vider les traductions lues dans leurs copies en cache, avant de les supprimer (un niveau).
  - Préchargement : `Preloader::discoverAlternates()` ajoute à la file, par `Queue::addMissing()` (`INSERT IGNORE` : une adresse déjà présente n'est jamais remise en attente), les traductions de chaque page en cache traitée par le lot, générée ou déjà présente.
- Modules Polylang, WPML et TranslatePress rangés dans `archive/Compat/` ; module Sublanguage réduit à sa protection (pas de cache des adresses sans préfixe de langue avec la détection automatique), son vidage des traductions passant par la base générique. Plus de vidage du dossier d'une langue quand une traduction est enregistrée dans l'éditeur de TranslatePress (ajouté en 1.7.8) : aucun signal générique.
- Nouvelle recette `plugin-polylang` (Polylang 3.9.2, `src/integrations/cache/cache-compat.php`) : script du cookie de langue (`pll_cookie_script`) jamais retardé, ce que faisait le module.
- Vérifié sur le site de test, sans module de langue : 12 cas de lecture des liens (relatifs, sans protocole, autre domaine, paramètre, `x-default`, `rel` multiple, lien hors de l'en-tête) ; TranslatePress 3.4.1 (fr/en) : modifier une page vide la page et l'accueil dans les deux langues ; préchargement depuis une file sans aucune adresse anglaise : 24 pages anglaises découvertes pour 25 françaises (dont catégories, produit, article), file terminée sans boucle ; Polylang 3.9.2 (fr/en, traduction au nom différent `/test-cf7/` ↔ `/en/test-cf7-en/`) : vidage dans les deux sens, accueils compris ; recette Polylang : script non retardé appliquée, retardé retirée.

### 1.8.2

- Interrupteurs dans le sens « activé = optimisé » partout (retour d'un utilisateur : activer une option doit optimiser) :
  - recettes (section Compatibilité, recette du site comprise) : interrupteur **activé = plugin, thème ou service optimisé** (recette non appliquée, état par défaut), **désactivé = recette appliquée**. Lignes « Activé (optimisé) » et « Désactivé (recette appliquée) » ; étiquettes « Si désactivé : un peu moins rapide / sans coût notable » ; textes de l'assistant, de la recette du site et de l'avertissement de version (« si vous l'appliquez (interrupteur désactivé) ») adaptés ; section « Recettes appliquées sans effet ». Réglage `recipes_enabled` inchangé (liste des recettes appliquées) : cases `data-multi data-invert` ;
  - « Exceptions des modules de compatibilité » devient « Retarder aussi les scripts gardés par les modules de compatibilité » : activé = `delay_js_module_exclusions` à `false`. Attribut `data-invert` étendu aux interrupteurs simples (`Page::toggle()`, paramètre `$invert` ; `assets/admin.js`) ;
  - `Page::recipeStates()` : chaque ligne n'est affichée que si son texte existe ;
  - option des polices d'icônes (`icon_fonts_block`, section Polices) renommée « Pas d'icônes en carrés ou en lettres pendant le chargement » (avant : « Icônes invisibles jusqu'à l'arrivée de leur police ») : le titre dit ce que l'activation améliore. Même réglage.
- Vérifié : affichage des deux sites, interrupteurs dans le bon état d'après les réglages enregistrés, bascule sans enregistrement dans le navigateur (voir notes de version).

### 1.8.1

- Textes des interrupteurs sans ambiguïté (retour d'un utilisateur : pour mieux optimiser, il fallait parfois désactiver une option) :
  - recettes présentées comme des **exceptions** à l'optimisation : introduction de la section Compatibilité (toutes désactivées, l'optimisation est complète ; n'en activer une que si une page ne fonctionne pas sans elle), description de la section dans le menu (« Exceptions pour les plugins, thèmes et services »), lignes d'état « Activée (exception) » et « Désactivée (optimisation complète) », étiquettes de vitesse lues comme le coût de l'activation (« Si activée : un peu moins rapide », « Si activée : sans coût notable ») ;
  - module facultatif : l'interrupteur dit maintenant ce qui est actif (« Module Complianz (désactivable pour des essais) », activé = module actif), au lieu de « Désactiver le module… » qu'il fallait activer pour désactiver. Attribut `data-invert` des cases `data-multi` (`assets/admin.js`) : case cochée = valeur absente de la liste ; le réglage `compat_disabled` ne change pas ;
  - « Exclusions automatiques des modules de compatibilité » renommé « Exceptions des modules de compatibilité (scripts gardés hors du retardement) » ;
  - les autres interrupteurs, relus, font tous ce que dit leur titre une fois activés (l'activation optimise, sauf les exceptions ci-dessus, le diagnostic et les choix d'affichage, décrits comme tels).

### 1.8.0

- Moteur sans nom d'extension, de thème ni d'outil tiers (première étape du passage aux mécanismes génériques) :
  - scripts « ne pas retarder » (`Optimizer\Scripts::asksNoDelay()`) : attribut reconnu à son nom (`NO_DELAY_NAME` : nom terminé par `no-delay`, `nodelay`, `no-defer`, `no-optimize`, `nooptimize` ou `noptimize`, après un tiret ou en début de nom), au lieu d'une liste qui nommait des outils (`data-nowprocket`, `nitro-exclude`, `data-jetpack-boost="ignore"` ne sont plus reconnus ; `data-no-optimize`, `data-noptimize`, `data-no-defer`, `data-no-delay` et tout `data-<outil>-nooptimize` le restent) ;
  - copies WebP des images existantes (`Optimizer\WebpCopies::jpegFiles()`) : seulement les dossiers année/mois et la racine du dossier uploads (rangement de la médiathèque par WordPress), au lieu d'exclure des dossiers par le nom d'extensions (`updraft`, `wc-logs`, `wpforms`, `us-assets`). Des copies déjà créées dans d'autres dossiers ne sont plus listées ni supprimées par le bouton « Supprimer les copies WebP » ;
  - rendu différé (`Optimizer\LazyRender::DEFAULT_SKIP_MARKERS`) : sections laissées telles quelles reconnues à des mots courants des effets animés (`animat`, `counter`, `data-scroll`, `reveal`, `parallax`, `fade`, `zoom-in`, `slide-in`, `flip-`), au lieu de noms de bibliothèques (`data-aos`, `wow`).
- Module de compatibilité facultatif (`Compat\Registry::isOptional()`, constante `OPTIONAL` de la classe du module, réglage `compat_disabled`, section Compatibilité) : interrupteur « Désactiver le module … (essais uniquement) » sous les modules automatiques, pour comparer le site avec et sans le module. Seul Complianz est facultatif. Module désactivé : barré dans la liste, aucun de ses filtres branché. `Registry::detected()` liste les modules présents, actifs ou non.
- Vérifié sur le site de test : 14 cas d'attributs (dont valeurs `0`/`false`, `data-cfasync`, noms proches comme `data-nodelayed`) ; mêmes 21 photos parcourues qu'avant pour les copies WebP, toutes les photos de la médiathèque couvertes ; marqueurs : AOS, WOW, `data-scroll`, compteurs et animations de thème reconnus sans leur nom, sections ordinaires non touchées, sur la page de test du rendu différé, sections 16 (compteur) et 17 (texte animé) gardées telles quelles ; module Complianz (copie d'`agence-web`, 7.5.7, activée le temps du test) : interrupteur affiché, exclusions obligatoires `complianz`/`cmplz` retirées quand il est désactivé et rétablies ensuite. Non vérifié : effet sur la bannière (Complianz non configuré sur le site de test).

### 1.7.9

- Recettes livrées contrôlées sur le site par l'assistant de compatibilité : `Recipes::recordSiteCheck()` note, dans l'option `celeris_recipes_checked` (date, version installée de chaque recette appliquée, d'après `compiled()['applied']`), une analyse sans écart (nouvelle route `POST /assistant/checked`, appelée par `assets/assistant.js`) ou dont les écarts sont enregistrés comme recette du site (`/assistant/save`) ; rien n'est noté pour une analyse « en repartant de zéro » (paramètre `bare`). `Recipes::checkedOnSite()` : la ligne de la recette affiche « Contrôlée sur ce site… » (classe `cel-recipe-checked`) au lieu de l'avertissement de version tant que la version installée est celle de l'analyse. Avertissement complété : vérification possible avec l'assistant, analyse à lancer avec la recette activée. Option supprimée à la désinstallation. Mécanisme générique : aucun code de thème ou de plugin, aucune mise à jour de Celeris nécessaire après la mise à jour d'un thème ou d'un plugin.
- Vérifié sur le site de test (version vérifiée d'une recette abaissée le temps du test) : avertissement avant analyse et après une analyse « en repartant de zéro » ; mention « Contrôlée sur ce site… » après une analyse avec les recettes et après l'enregistrement d'une recette du site ; avertissement de retour quand la version installée diffère de celle de l'analyse ; route refusée sans connexion (401).

### 1.7.8

- Vidage d'une adresse avec toutes les pages placées sous elle : `Purger::queueTree()` / `Purger::purgeTree()` (dossier renommé puis supprimé, comme le vidage complet ; l'accueil ou une adresse hors du site revient à un vidage complet ou est refusée), action `celeris_cache_purged_tree`, préchargement de ces pages (`Preloader::onPurgedTree()`, `Queue::requeuePrefix()` : pages déjà connues de la file remises en attente, adresse vidée en premier).
- TranslatePress (`Compat\TranslatePress::onTranslationsSaved()`) : traductions enregistrées dans l'éditeur → vidage du dossier de chaque langue traduite (clés de `strings`, comparées à `translation-languages` ; accueil de la langue par `url_converter::get_url_for_language`) au lieu de tout le cache ; tout le cache si une langue n'a pas de dossier propre ou si la demande n'est pas reconnue ; jeton de TranslatePress vérifié (`save_translations` / `gettext_save_translations`). Même défaut que celui corrigé dans WP Rocket 3.24.2 (enregistrement TranslatePress qui vidait tout le cache).
- Google Fonts hébergées localement (`GoogleFonts::isFont()`, `isFontCss()`) : fichier de police enregistré seulement s'il commence par la signature d'un format de police (woff2, woff, TrueType, OpenType) et pèse 5 Mo au plus ; feuille Google enregistrée seulement si elle ne contient que des règles `@font-face` et des commentaires, sans `<`, 1 Mo au plus, et si toutes ses polices sont ensuite servies par le site. Équivalent de la correction de sécurité de WP Rocket 3.24.2 (validation des fichiers de polices et CSS mis en cache).
- Vérifié sur le site de test : 16 cas de polices (vraies réponses de Google : Roboto, Open Sans, Noto Sans JP, police par texte ; page HTML, script, police trop lourde, CSS avec autre règle, balise ou `@import` refusés), téléchargement complet de Lora (14 polices, aucune adresse externe restante) ; TranslatePress 3.4.1 activé le temps du test : traduction anglaise → pages `/en/` vidées et remises en file, pages françaises conservées ; textes en français (langue par défaut sans dossier) → vidage complet ; mauvais jeton → rien.

### 1.7.7

- Diagnostic : `Admin\Inspector::diagnose()`, ligne « Copie mobile » avec les mêmes états que la copie principale (`ok` présente, `warn` expirée selon `lifespan`, `info` absente) au lieu de `info` en dur ; légende des quatre symboles sous le résultat (`Page::diagnostic()`, styles `.cel-legend`).

### 1.7.6

- Sécurité, constat S-01 de `docs/AUDIT-SECURITE-2026-11-27.md` (mesures des visiteurs falsifiables, route publique `celeris/v1/vitals/collect`) :
  - `Vitals\Beacon::source()` : image LCP retenue seulement sur le domaine du site ou un domaine de `preconnect_domains` (`Beacon::allowedHost()`), jamais un dossier (chemin terminé par `/`) ; sinon `lcp_src` vide ;
  - `Vitals\LcpPriority::sources()` : mêmes règles appliquées aux mesures déjà en base ;
  - `LcpPriority::match()` : comparaison exacte des adresses de `src`, `data-src` et des candidats de `srcset`/`data-srcset` (domaine en minuscules, sans paramètres, `rawurldecode`), au lieu de `str_contains` ;
  - `LcpPriority::preloadBackgrounds()` : `<link rel="preload">` émis seulement si l'adresse figure dans la page (`inPage()` : adresse complète, éventuellement précédée du domaine du site, aussi sous forme échappée `\/`), jamais d'après les seules mesures.
  - Vérifié : attaque reproduite avant correction (préchargement externe sur la page d'accueil en cache), plus reproduite après ; 29 cas construits ; fiche produit et page à bandeau du site de test.

### 1.7.5

- `Optimizer\IconFonts` (réglage `icon_fonts_block`, section Polices, désactivé par défaut, étape « Icon fonts » après l'étape CSS) : les `@font-face` en `font-display: swap` ou `fallback` des polices d'icônes passent en `block`. Police d'icônes = police principale (premier nom de `font-family`, ou valeur de repli de `var(--x, "Famille")`) d'une règle qui insère un caractère de la zone à usage privé (U+E000–U+F8FF, U+F0000–U+10FFFD, par `content` ou par une variable CSS), ou d'une règle dont une classe figure, sur un **élément vide** du HTML, avec une classe d'une règle qui insère un tel caractère ; exclue dès qu'une règle l'applique sans pseudo-élément à un élément visé sans classe (`body`, `h1`, `input`…). Sources : blocs `<style>` (réécrits sur place) et feuilles locales liées, 2 Mo au plus (`@font-face` redéclarée en `block` dans `<style id="celeris-icon-fonts">` avant `</head>`, adresses rendues absolues par `WP_Http::make_absolute_url()`). Polices sans `font-display` ou en `optional` : inchangées. Contrepartie : la piste Lighthouse « Affichage de la police » (sans poids dans le score) cite ces polices ; constaté en production, mobile 2,9 s d'attente estimée. Vérifié : 9 cas construits, rendu dans Chrome avec polices retenues (carrés sans le réglage, icônes invisibles puis affichées avec), copie d'une page en production (Font Awesome et Material Icons en `block`, Lato, Montserrat et Poppins inchangées, 16 ms), pages du site de test.
- Administration : `Page::toggle()` accepte un 4e argument, le texte « désactivé ». Les 30 interrupteurs de réglages l'ont : description affichée en « Activé : » / « Désactivé : » (classe `cel-states`, mêmes styles `:has` que les recettes). Description de `preload_auto` raccourcie (sa phrase « Désactivé » est passée dans la ligne dédiée).

### 1.7.4

- Recette `plugin-complianz-banner` retirée (rangée dans `archive/recipes/`, non livrée). Complianz 7.5.7 (`cookiebanner/js/complianz.js`) affiche sa bannière dès que `bannerLink.sheet` existe ; avec `Styles::loadAsync()` (`media="print"` puis `onload`), la feuille est téléchargée avant que son `onload` rende le média : dans cet intervalle, la bannière, déplacée en tête de `<body>`, s'affichait sans styles (531 px, position statique) et poussait la page. Constaté sur un site en production avec un relevé image par image (environ 1 chargement sur 4 sur ordinateur, CLS 0,817) ; la vérification de la 1.7.1 avait lu `revealBanner()` sans voir que `sheet` existe pour une feuille au média `print`. Une recette activée absente du catalogue est ignorée par `Recipes::compile()`.
- `css_async` : description du réglage et commentaire de `Styles::loadAsync()` corrigés (jamais pour un élément affiché par un script au chargement).

### 1.7.3

- `LazyRender::refreshScript()` : l'événement `resize` n'est plus envoyé qu'après un défilement d'au moins un écran (`scrollY > innerHeight`) ; les changements de hauteur survenus avant sont regroupés en un seul envoi à ce moment-là. En 1.7.2, des sections différées changeaient de hauteur dès le chargement (première mesure avec la hauteur d'attente, puis dessin des sections proches de l'écran) : `resize` partait sans défilement (constaté sur le site de test). Le saut de page mesuré en production (CLS 0,81), d'abord attribué à ce `resize`, venait en réalité de la recette `plugin-complianz-banner` (voir 1.7.4) ; ce changement reste une précaution. Vérifié sur le site de test (Impreza 9.5.1, bannière pleine hauteur) : aucun `resize` au chargement, déclenchement des compteurs inchangé.

### 1.7.2

- Recettes : deux champs ajoutés au format, `without` (ce qui se passe quand la recette est désactivée) et `speed` (`faster`, `light` ou `slower` : effet de l'activation sur la vitesse). Facultatifs pour les recettes ajoutées par le filtre `celeris_recipes`, exigés par `tools/check-recipes.php` pour les recettes livrées ; les 21 recettes livrées sont complétées et leur `summary` réécrit pour ne décrire que l'état activé.
- Section Compatibilité : chaque recette affiche « Activée : » et « Désactivée : », la ligne de l'état actuel de l'interrupteur mise en avant en CSS (`:has`), une étiquette d'effet sur la vitesse et les détails techniques (mots-clés, pages concernées, version vérifiée) dans un bloc replié ; avertissement visible quand la version installée est plus récente que la version vérifiée. Même présentation pour la recette du site.
- `LazyRender` : script `celeris-lazy-render-refresh` (non retardé) en bas de page. Un `ResizeObserver` suit les sections `data-celeris-render="lazy"` ; quand l'une change de hauteur (hauteur d'attente remplacée par la vraie au premier dessin), `resize` est envoyé à `window` 150 ms après le dernier changement, pour que les scripts qui mémorisent la position des éléments (compteurs, apparitions au défilement) la recalculent. Avant : déclenchement trop tard (positions faussées par les hauteurs d'attente des sections au-dessus), même avec les marqueurs `lazy_render_markers` qui ne protègent que la section de l'élément. Reproduit puis vérifié sur le site de test (Impreza 9.5.1, 14 sections avant un compteur, ordinateur et mobile).
- Recette `theme-impreza` renommée « Impreza: header, touch screens and animated sections » (elle porte les `lazy_render_markers` `us_animate_` et `w-counter`).

### 1.7.1

- Image principale devinée (`LcpGuess::stylesheetBackgrounds()`) : les blocs `<style>` placés dans la page par Celeris (`data-celeris-inline`, `data-celeris-used`) sont lus, car ils contiennent les règles du site ; seuls les styles générés par Celeris (identifiant `celeris-…`) sont ignorés. Auparavant, une image de fond déclarée dans une petite feuille intégrée ou dans le CSS réduit n'était pas reconnue : pas de préchargement prioritaire, et pas de limite du premier écran pour le chargement différé. Test `lcp_test` adapté ; vérifié sur un site local (image du portfolio différée, fond de la bannière préchargé).
- Réglage `css_async` (« Feuilles chargées sans bloquer l'affichage », section CSS et JavaScript, vide par défaut, champ de recette) : `Styles::loadAsync()` passe les feuilles correspondantes (mot-clé dans l'adresse ou l'identifiant) en `media="print"` avec `onload` vers leur média d'origine, garde la balise et son identifiant, ajoute une copie `<noscript>` ; appliqué après la minification, l'intégration et le CSS réduit, y compris aux feuilles exclues de ces traitements ; feuilles déjà asynchrones (attribut `onload` ou `media="print"`) inchangées.
- Recette `plugin-complianz-banner` (Complianz 7.5.7) : `css_async` reçoit `cmplz-banner-`. Vérifié dans le code de Complianz (`enqueue_banner_css()`, `cmplzEnsureBannerCss()`, `revealBanner()` : bannière cachée par `cmplz-hidden` jusqu'à l'application de sa feuille) et dans Chrome sur la page d'accueil d'un site local transformée (5 passages, profil mobile d'AnalysePerf) : FCP médian 2 092 ms → 1 632 ms, bannière jamais visible sans styles (position fixe dès son apparition). Avec une latence de 150 ms, pas de différence mesurable (1 540 contre 1 536 ms).

### 1.7.0

- Fichiers de l'écran d'administration (`assets/*.css|js`) chargés avec la version de Celeris suivie de la date du fichier (`Admin::assetVersion()`) : un fichier modifié sans changement de version n'est plus servi dans son ancienne forme par le cache navigateur (un an).
- Recherche dans l'écran (`assets/search.js`, champ de l'en-tête) : index construit dans le navigateur à partir de l'écran (titres et descriptions des sections, des réglages `.cel-field` et des sous-titres de cartes), recherche sans accents ni casse, tous les mots requis, quelques équivalences anglaises ; résultat ouvert par la navigation habituelle (`#section`), réglage mis en évidence et son contrôle activé. Raccourcis « / » et Ctrl+K, liste accessible (combobox, flèches, Entrée, Échap).
- Diagnostic, test réel : le temps « sans cache » d'une page déjà en cache était celui de la requête servie par le cache ; il est maintenant mesuré par une requête qui contourne le cache (paramètre `celeris-diagnostic`, page générée sans être enregistrée). Vérifié : 1,81 s à 3,46 s sans cache, 4 à 18 ms avec cache sur le site de test.
- Images existantes en WebP (réglage `image_webp_existing`, section Médias, désactivé par défaut, `Optimizer\WebpCopies`) : copies `photo.jpg.webp` des JPEG de la médiathèque, d'après le rangement de WordPress (dossiers année/mois `uploads/AAAA/MM/` et racine du dossier uploads ; les autres dossiers, créés par des extensions ou des thèmes, ne sont pas parcourus), créées par lots (tâche planifiée `celeris_webp_copies`, 20 s par lot, une minute de pause ; ou lots de 12 s depuis l'écran, `POST /webp/run`) avec l'éditeur d'images de WordPress (orientation EXIF appliquée, écriture sous un nom temporaire puis renommage), gardées si au moins 5 % plus légères (sinon mémorisées dans `celeris_webp_skipped`), images de plus de 25 Mpx ignorées. Livraison sans réécriture du HTML : règles `mod_rewrite` dans le bloc Celeris du `.htaccess` (`%{HTTP_ACCEPT}` contient `image/webp`, adresse dans le dossier uploads, copie non vide → `%{REQUEST_URI}.webp`, type `image/webp`) et `Vary: Accept` sur les JPEG et leurs copies ; règles nginx équivalentes (`try_files $uri$celeris_webp $uri`). Le bloc `.htaccess` est commun au cache navigateur et aux copies WebP (`BrowserCache::apacheRules()`). Copie supprimée avec son image (filtre `wp_delete_file`) ; contrôle de la livraison (`WebpCopies::check()` : une image demandée avec et sans WebP accepté). Vérifié sur le site de test (Apache) : 18 copies sur 21 images (158 Ko gagnés ; 3 originaux gardés en JPEG, copie pas plus légère) ; même adresse servie en WebP (43,6 Ko) à un navigateur qui l'accepte et en JPEG (68,1 Ko) aux autres, avec `Vary: Accept` ; photo marquée « tournée » (orientation 6, 400×100) convertie dans le bon sens (100×400) ; copie supprimée avec son image ; retour arrière complet (copies supprimées, règles retirées, JPEG servi).
- Assistant de compatibilité (section Compatibilité, `src/Recipes/Assistant.php`, `assets/assistant.js`) : comparaison, dans le navigateur de l'administrateur, de pages affichées sans geste sans puis avec retardement des scripts, et recherche par dichotomie des scripts responsables d'une différence ; résultat enregistré dans l'option `celeris_site_recipe` (recette du site, identifiant `site-assistant` dans `recipes_enabled`, ajoutée par `Recipes::compile()` à `delay_js_exclusions`, empreinte comprise dans `Recipes::signature()`). Mode sonde côté serveur : paramètres `celeris-probe` (jeton à usage limité de 2 h, transitoire `celeris_probe_*`, créé par `POST /assistant/start` et valable seulement pour un utilisateur ayant le droit de gérer Celeris), `celeris-probe-mode` (`ref` : sans retardement ; `delay` : avec, sans délai automatique) et `celeris-probe-keep` (empreintes des scripts gardés) ; page rendue pour un visiteur non connecté, jamais mise en cache (`DONOTCACHEPAGE`, paramètre d'URL), `X-Frame-Options` retiré, enregistreur d'erreurs JavaScript en tête de page, scripts retardés marqués `data-celeris-probe` / `data-celeris-probe-keyword` (`Scripts::probeKeyword()` : chemin du fichier, sinon identifiant de la balise, sinon nom le plus long et non courant du code). Nouveau filtre `celeris_optimizer_settings` (réglages appliqués à une page). Routes `POST /assistant/save` et `/assistant/delete`. Vérifié sur le site de test (thème Impreza, recettes livrées désactivées) : 3 pages analysées en 3 min 07 ; scripts trouvés identiques en substance aux recettes écrites à la main (jQuery, réglages et cœur du thème, diaporama du thème ; scripts de Slider Revolution) ; sur la page réelle, sans geste, diaporama invisible sans la recette du site (0 calque affiché), affiché avec (8) ; jeton inconnu ou d'un abonné refusé ; mots-clés et compte rendu nettoyés.
- Ancienne copie servie pendant sa régénération (réglage `cache_serve_stale`, section Cache, désactivé par défaut) : une page expirée depuis moins du délai `stale_grace` de la configuration du drop-in (durée de vie, 2 h au plus ; 0 sans préchargement automatique) est servie avec `X-Celeris-Cache: STALE` (`PageCache::isServableStale()`), sauf aux requêtes du préchargement (`Request::isPreload()`, agent `Celeris preload`), qui la régénèrent, et sauf si elle contient des jetons de sécurité (fichier `.nonces`). Le nettoyage horaire (`Purger::purgeExpired()`) ne supprime que les pages expirées depuis plus que ce délai et relance le préchargement s'il reste des pages expirées gardées (`celeris_cache_purged_expired` reçoit leur nombre en second argument ; `Preloader::onPurgedExpired()` ne relance pas un préchargement en cours si rien n'a été supprimé). Diagnostic : STALE compté comme servi par le cache. Vérifié sur le site de test : copie expirée servie (4 ms) sans régénération par la visite, régénérée par le préchargement (versions ordinateur et mobile), jamais servie avec des jetons ni au-delà du délai, nettoyage horaire conforme, comportement inchangé réglage désactivé.
- Rythme du préchargement (`Preloader::pause()`, `Preloader::parallel()`) : repos après chaque groupe de pages d'au moins la moitié de sa durée (toute sa durée s'il a été deux fois plus lent que la moyenne), une seule page à la fois quand la génération dépasse 2 s (auparavant, des pages lentes faisaient monter le parallélisme jusqu'à 3).
- Mise à jour : le changement de version vide tout le cache (la 1.6.1 était déjà installée en production).

### 1.6.1

- Préchargement des polices Google hébergées sur le site et déclarées dans les feuilles du site (étape `fontpreload` de l'optimiseur, après l'étape CSS, `GoogleFonts::preloadStylesheetFonts()`) : blocs `<style>` de la page et feuilles locales liées lus, mêmes règles que pour les feuilles Google Fonts (sous-ensemble latin, graisses 400 et 700 sans italique, 4 fichiers au plus, sinon aucun), réglage « Précharger les polices Google hébergées ». Mesuré sur un mobile ralenti (site de test) : police reçue vers 0,7 s au lieu de 1,4 à 1,6 s, premier affichage retardé d'environ 0,2 s.
- « Différer aussi jQuery » : un script local qui nomme jQuery dans son code sans le déclarer comme dépendance (`wp_enqueue_script(…, array(), …)`, oubli fréquent dans les thèmes enfants et les extensions maison) reçoit `jquery` dans ses dépendances (`Scripts::usesUndeclaredJquery()`), pour que WordPress l'imprime après jQuery ; auparavant, placé avant jQuery, il s'exécutait avant lui et échouait (« jQuery is not defined »). Seulement si jQuery est différé et déjà demandé par la page (jamais de jQuery ajouté à une page qui ne l'utilisait pas), pour un fichier `.js` local de 512 Ko au plus. Vérifié : erreur reproduite sans la correction (jQuery en bas de page, script dans le `<head>`), script exécuté après jQuery avec elle, aussi avec les scripts retardés.
- Google Fonts hébergées sur le site, aussi quand les règles `@font-face` vers `fonts.gstatic.com` sont écrites directement dans une feuille du site (thème qui recopie Google Fonts dans son CSS regroupé, par exemple) ou dans un bloc `<style>` de la page, et plus seulement pour les liens vers `fonts.googleapis.com`. Concerne les feuilles que Celeris traite (copie minifiée, feuille intégrée, CSS utilisé ; une feuille `.min.css` qui déclare de telles polices est désormais copiée). Chaque fichier de police est téléchargé en fin de requête (`_fonts/files/…`, même emplacement que les autres polices) ; tant qu'il manque, la page garde l'adresse Google et n'est pas mise en cache, et la copie minifiée de la feuille n'est pas créée (`Styles::MINIFIER_VERSION` passe à 3 : copies existantes recréées). Après un échec, adresse Google gardée pendant une heure sans bloquer le cache. Vérifié avec le CSS regroupé d'Impreza (« Merge Google Fonts styles into single CSS file ») : plus aucune requête vers Google, avec CSS réduit, après le premier geste et avec la minification seule.
- Cache séparé pour les mobiles (réglage `cache_mobile_separate`, section Cache, désactivé par défaut) : version mobile de chaque page, `index[-https]-mobile.html` à côté de `index[-https].html`. Mobile reconnu comme par `wp_is_mobile()` de WordPress (en-tête `Sec-CH-UA-Mobile` prioritaire, sinon repères `Mobile`, `Android`, `Silk/`, `Kindle`, `BlackBerry`, `Opera Mini`, `Opera Mobi` dans User-Agent ; le filtre `wp_is_mobile` n'est pas appliqué, le drop-in s'exécutant avant WordPress). Préchargement des deux versions (navigateur mobile `Request::MOBILE_USER_AGENT`), une adresse n'étant terminée que si ses deux versions le sont ; vidage commun (fichiers `index*.html` du dossier) ; liste des pages en cache avec la mention « Mobile » ; diagnostic d'une adresse avec l'état de la copie mobile ; règles nginx avec la variable `$celeris_mobile`. Import WP Rocket : `do_caching_mobile_files` (avec `cache_mobile`). Vérifié : détection identique à celle de WordPress sur 12 navigateurs et en-têtes, versions servies au bon appareil, préchargement de 22 pages en double.
- Règles des modules de compatibilité (README, « Modules de compatibilité ») ; le moteur ne contient plus de code propre à un thème ou à un plugin :
  - module Impreza retiré (il n'est plus chargé ; code conservé hors du plugin livré, dans `archive/`) ;
  - code WooCommerce du moteur déplacé dans son module, par des filtres génériques : cookies de panier (`woocommerce_items_in_cart`, `woocommerce_cart_hash`), commandes protégées du nettoyage, écran de modification d'une commande pour Heartbeat (`celeris_heartbeat_is_editor`), page « Mon compte » comme page de connexion (`celeris_login_urls`) ;
  - nettoyage de la base : seuls les contenus d'un type déclaré par WordPress ou une extension active sont supprimés (ceux d'une extension désactivée, jamais) ;
  - activation ou désactivation d'une extension, changement de thème : la configuration est réécrite une seconde fois à la requête suivante, quand les modules de la nouvelle situation sont chargés (auparavant, à l'activation de WooCommerce, ses exclusions n'y figuraient qu'au réglage suivant) ;
  - le filtre `celeris_delay_js_exclusions` reçoit le HTML de la page en second argument.
- « Différer aussi jQuery » : le code écrit dans la page qui utilise jQuery (`jQuery(`, `jQuery.`, `$(`, `$.`) devient un script différé au même endroit (adresse `data:`), exécuté dans l'ordre du document, après jQuery. Auparavant il s'exécutait avant jQuery différé et échouait (« jQuery is not defined ») ; constaté avec le code que WordPress ajoute lui-même avant jQuery UI (`jQuery.uiBackCompat`), présent sur les pages Elementor. Seulement si jQuery est réellement différé sur la page ; scripts retardés non concernés.
- Scripts retardés et « Différer aussi jQuery » : un script en ligne retardé qui utilise jQuery reçoit l'attribut `defer`, pour que le chargeur l'exécute après jQuery (lui-même différé) ; auparavant, au premier geste, il s'exécutait avant et échouait (« jQuery is not defined », constaté avec Forminator).
- Impreza : module UpSolution Core (contenus globaux, options du thème, affichage conditionnel) et deux recettes (en-tête et écrans tactiles ; animations et compteurs), vérifiés sur Impreza 9.5.1 et UpSolution Core 8.40.1. Ils remplacent l'ancien module mis de côté dans `archive/`.
- Modules Polylang et TranslatePress : traductions et accueil de chaque langue vidés et préchargés.
- « Différer aussi jQuery » : un script qui dépend de jQuery (dépendances déclarées à WordPress, directes ou indirectes) et auquel son plugin ajoute lui-même `async` (filtre `script_loader_tag`) perd `async` et garde `defer` quand jQuery est différé : il s'exécute après jQuery. Auparavant, il pouvait s'exécuter avant lui (« jQuery is not defined », selon l'ordre d'arrivée des fichiers) ; constaté avec Slider Revolution 6.8.1 sur un site Impreza, diaporama non démarré. Sans jQuery différé, rien ne change.
- Recette Post Views Counter (comptage des visites sans geste), vérifiée sur 1.8.3. Vérifiés sans recette nécessaire (rien ajouté aux pages publiques) : Wordfence 9.1.1, ShortPixel Image Optimizer 6.6.2 (réglages par défaut), AltText.ai 1.10.46, FluentSMTP 2.4.5, UpdraftPlus 1.26.16, Duplicate Page 4.5.9 ; All in One SEO 5.0.6.1 n'ajoute que des balises de référencement.
- Recette Slider Revolution (diaporamas du moteur 6), vérifiée sur 6.8.1 avec un diaporama exporté d'un site : seulement sur les pages qui contiennent un diaporama (WP Rocket applique les mêmes mots-clés à toutes les pages). Import WP Rocket : « Revolution Slider » repris.
- Image principale devinée : une image de fond déclarée dans un bloc `<style>` de la page est reconnue pour un élément du premier écran. Prudence : règles de premier niveau seulement (hors `@media`, `@supports`…), blocs écrits par le site (pas ceux produits par Celeris, résultat identique quels que soient les réglages CSS ; ni `media="print"`), comparaison du seul dernier élément de chaque sélecteur, et seulement s'il ne contient que des classes, un identifiant et un nom de balise (pas de pseudo-classe ni d'attribut). Le premier candidat dans l'ordre du document l'emporte (image, attribut `style`, feuille de la page, filtre). Remplace de façon générique la lecture propre à Impreza de l'ancien module. Vérifié sur une rangée Impreza à image de fond (préchargement ajouté) ; environ 15 ms pour 270 Ko de CSS écrit dans la page.
- Module des bannières de consentement (CookieYes, Cookie Notice, tarteaucitron.js, Real Cookie Banner, Axeptio) : leurs scripts ne sont jamais retardés (avec les scripts retardés, les bannières de CookieYes et de Cookie Notice n'apparaissaient pas avant le premier geste). Real Cookie Banner fournit lui-même les chemins aléatoires de ses fichiers.
- Scripts retardés et différés : les attributs « ne pas optimiser » posés par les plugins (`data-nowprocket`, `data-no-optimize`, `data-noptimize`, `nitro-exclude`, `data-no-defer`, `data-wpmeteor-nooptimize`, `data-jetpack-boost="ignore"`) sont respectés ; ils sont listés sous « Scripts jamais retardés ».
- Recettes de compatibilité (section Compatibilité, réglage `recipes_enabled`, aucune activée par défaut) : listes de mots-clés livrées dans `recipes/`, proposées pour les plugins et le thème présents et pour les services courants, activées par l'utilisateur, appliquées au moment de l'optimisation sans modifier les valeurs saisies. Ajouts calculés dans l'administration (option `celeris_recipes_compiled`, recalculée quand les réglages, la version, les plugins actifs ou le thème changent). Premières recettes : Google Analytics, Google Tag Manager / gtag.js, Google reCAPTCHA. Import WP Rocket : les exclusions « en un clic » activent les recettes correspondantes. Filtre `celeris_recipes` ; contrôle `tools/check-recipes.php`. Vérifié sur un WordPress 7.1.5 avec WooCommerce 11.3.1 : détection, calcul, fusion, retardement réel des scripts avec et sans recette, désactivation, recalcul après désactivation d'un plugin, import de l'export WP Rocket du 25/11, affichage de la section en français.
- WooCommerce, mode « Bientôt disponible » (activé par défaut sur une nouvelle boutique), deux défauts corrigés, constatés sur WooCommerce 11.3.1 :
  - à l'ouverture de la boutique, seules les pages liées à la page panier (que WooCommerce republie) étaient vidées : les autres pages en cache affichaient encore « Bientôt disponible ». Le changement de ce mode vide maintenant tout le cache ;
  - une page vue avec le lien de prévisualisation privé (le vrai site) était enregistrée puis servie à tous les visiteurs, avant l'ouverture. Le cookie `woo-share` exclut maintenant du cache.
- Mise à jour : le changement de version vide tout le cache (la 1.6.0 était déjà installée sur un site de production : sans nouveau numéro, ses pages en cache n'auraient pas été régénérées).

### 1.6.0

- Chargement différé des images : quand le haut du contenu (jusqu'au premier sous-titre `<h2>`) contient l'image ou la bannière principale, les images placées après sont toujours différées, même si le nombre d'« images chargées immédiatement » n'est pas atteint. Auparavant, une page dont la bannière est une image de fond chargeait immédiatement les premières images du contenu, hors de l'écran. Sans premier écran sûr, comportement inchangé ; filtre `celeris_lazyload_fold`.
- Scripts retardés : le chargeur rend la main au navigateur toutes les 30 ms environ (`scheduler.yield`, sinon `MessageChannel`), ordre d'exécution inchangé. Vérifié dans Chrome : 12 scripts en ligne de 12 ms, une tâche longue de 145 ms avant, aucune après.
- Format WebP ou AVIF des tailles d'image créées par WordPress pour les nouvelles photos JPEG (réglage « Format des tailles d'image créées par WordPress », section Médias, inchangé par défaut). Filtre natif `image_editor_output_format` ; formats proposés selon la bibliothèque d'images du serveur ; choix d'une autre extension respecté ; filtre `celeris_image_format_sources`.
- Mise à jour : le changement de version vide tout le cache, les pages sont régénérées avec ces optimisations.

### 1.5.0

- Images de fond chargées à l'approche de l'écran (réglage « Chargement différé des images de fond », section Médias, désactivé par défaut) : fonds écrits dans l'attribut `style` des éléments situés après le premier écran (même découpage que la recherche de l'image principale). L'attribut `style` n'est pas modifié : l'élément reçoit `data-celeris-bg`, une règle `background-image:none!important` (active seulement si JavaScript l'est, via une classe posée sur `<html>`) empêche le téléchargement, un `IntersectionObserver` (marge 300 px) la lève à l'approche ; les éléments ajoutés ensuite par un script (copies d'un carrousel) sont suivis, tout est rétabli avant une impression ou sans `IntersectionObserver`. Jamais concernés : premier écran, image LCP mesurée, déclarations `!important`, `var()` et `image-set()`, exclusions du chargement différé, `<noscript>` et `<template>`. Import WP Rocket : « LazyLoad for CSS background images » repris.
- Retrait du CSS inutilisé : réglage « Charger les feuilles complètes à la première interaction » (désactivé par défaut). La feuille complète devient une balise inerte, activée sur place (ordre des feuilles conservé) au premier geste du visiteur, à la fin des scripts retardés ou avant une impression ; `<noscript>` de secours inchangé. Auparavant (et toujours par défaut), elle était téléchargée et appliquée dès la fin du chargement : poids, analyse du CSS et règles inutilisées restaient comptés.
- Scripts retardés : (1) au déclenchement, tous les fichiers sont demandés en parallèle (`<link rel="preload" as="script">`, mêmes `crossorigin` / `integrity`), l'exécution reste une à une dans l'ordre ; auparavant chaque fichier attendait l'exécution du précédent. (2) Réglage « Exclusions automatiques des modules de compatibilité » (actif par défaut) : désactivé, les scripts gardés hors du retardement par un module pour l'affichage sans interaction (thème) sont retardés aussi ; la bannière de consentement reste exclue (nouveau filtre `celeris_delay_js_required_exclusions`, utilisé par le module Complianz). Les exclusions désactivables sont listées sous le réglage.
- Vérifié hors WordPress (bibliothèque HTML API seule, PHP 8.1) et dans Chrome sans interface : marquage, exclusions, téléchargements réels des fonds avant et après défilement ; feuille complète ni demandée ni appliquée avant l'interaction ; ordre d'exécution et préchargement des scripts retardés. Reste à mesurer sur des sites réels.

### 1.4.0

- Retrait du CSS inutilisé, calculé sur le serveur, sans service externe (réglage « Retirer le CSS inutilisé (expérimental) », désactivé par défaut). Pour chaque grande feuille de style locale, Celeris garde les règles dont les classes, identifiants et balises figurent dans la page, et les écrit dans un bloc `<style>` à la place exacte du `<link>` ; la feuille complète reste chargée sans bloquer l'affichage (`media="print"` puis `onload`, `<noscript>` de secours), si bien qu'un style ajouté plus tard par un script est toujours disponible.
- Calcul prudent : pseudo-classes et attributs ignorés (la règle est jugée sur le reste), `@font-face`, `@keyframes`, `@import`, règles imbriquées et feuilles mal formées laissés tels quels ; caractères échappés gérés (`.md\:flex`). Sont aussi gardées les classes ajoutées par le code en ligne (`classList.add`, `addClass`, modèles HTML), et les noms relevés entre guillemets dans les **scripts locaux de la page** (classes ajoutées, éléments créés : onglets transformés en accordéon, barres, fenêtres ; préfixes comme `'state_' + état`), mémorisés par fichier. Liste de sécurité réglable (« Classes toujours gardées », `*` final pour un préfixe) et filtre `celeris_rucss_safelist` ; classes d'état courantes (`active`, `open`, `sticky`, `is-*`…) gardées par défaut. Feuilles exclues : liste « ne pas minifier », filtre `celeris_rucss_exclusions` (feuille de la bannière Complianz).
- Vérifié sur 6 pages d'un site Impreza (accueil, service, contact, agence, réalisations, article) en mobile et en ordinateur : toutes les règles réellement utilisées par Chrome après exécution du JavaScript (couverture CSS) sont présentes dans le CSS gardé ; captures de la page avec ce seul CSS identiques à l'original. Lighthouse local (mobile, compression gzip) : premier affichage 2,0 → 1,1 s (accueil) et 2,0 → 0,9 s (service). Calcul : environ 130 ms par page générée (une fois, la page est ensuite servie depuis le cache).

### 1.3.4

- Complianz : le script de la bannière est déplacé dans le HTML final de la page (et non plus dans la file des scripts de WordPress) : juste après jQuery si jQuery est différé, sinon avant le premier script différé, avec ses réglages (`-extra`, `-before`) et son code en ligne (`-after`). Le résultat ne dépend plus du thème ni du moment où chaque script est imprimé : sur un site Impreza 9.5.1 avec jQuery différé, les versions 1.3.2 et 1.3.3 laissaient le script après ceux du thème. Laissé en place si Complianz charge TCF ou Instagram, si son script n'est pas différé, ou sans autre script différé ; filtre `celeris_complianz_priority`.
- Cache navigateur : règles réécrites dans `.htaccess` à l'ouverture de l'administration (administrateur, Apache) quand le réglage est actif et qu'elles manquent. Une activation par WP-CLI (Apache non détecté en ligne de commande) ou un `.htaccess` remplacé par un déploiement les laissait absentes jusqu'au prochain enregistrement des réglages.
- Vérifié sur un WordPress 7.1.5 vierge (thème Twenty Twenty-Five, sans Impreza), sans puis avec Complianz : activation, drop-in, cache, préchargement autonome (13/13), vidage ciblé, toutes les optimisations, écran et routes REST d'administration, désactivation et réactivation, journal PHP vide.

### 1.3.3

- Optimiseur : une réponse qui n'est pas du HTML (fichier, PDF, export, JSON envoyés par une extension sur `template_redirect`) est transmise telle quelle, par blocs de 1 Mo, au lieu d'être gardée entière en mémoire. Corrige une régression de la 1.3.1 (tampon ouvert au début de `template_redirect`) : un gros fichier pouvait dépasser la mémoire de PHP.
- Complianz, script de la bannière : quand jQuery est différé mais pas encore demandé au moment de l'en-tête (thème qui ajoute ses scripts en bas de page, comme Impreza), le script n'est plus placé dans l'en-tête, où il se serait exécuté avant jQuery. Il reste en bas de page, placé en tête de la file juste après jQuery, avant les scripts du thème. Ce placement en bas de page sert aussi de rattrapage si le déplacement dans l'en-tête n'a pas eu lieu (constaté sur un site Impreza 9.5.1 avec jQuery différé : script resté après ceux du thème).

### 1.3.2

- Petites feuilles de style intégrées dans la page (réglage « Intégrer les petites feuilles de style », 10 Ko au plus une fois minifiées, 0 pour désactiver ; fonctionne aussi sans la minification) : le bloc `<style>` prend la place exacte du `<link>`, chemins relatifs réécrits, attribut `media` conservé. Jamais intégrées : feuilles externes, alternatives, désactivées, chargées par `onload`, avec `@import`, celles de la liste « ne pas minifier » et celles des modules de compatibilité (filtre `celeris_css_inline_exclusions`). Une requête bloquante de moins par feuille avant le premier affichage, comme WordPress pour les styles des blocs.
- Complianz : le script de la bannière passe en tête des scripts différés (dans l'en-tête, toujours en `defer`). Il était ajouté en bas de page après les scripts du thème : la bannière, élément LCP fréquent sur mobile, attendait leur exécution. Si jQuery est différé, il reste exécuté avant Complianz (qui le teste au démarrage et réactive après consentement des scripts qui peuvent en dépendre). Laissé à sa place si le script a des dépendances (TCF, Instagram) ou du code en ligne. Filtre `celeris_complianz_priority` pour revenir au comportement d'origine. Sa feuille de style n'est jamais intégrée (Complianz la cherche par son `<link>`).

### 1.3.1

- Optimisations appliquées même quand un mode maintenance ou une page d'attente affiche sa page sur `template_redirect` puis arrête PHP (cas du mode maintenance d'Impreza, priorité 11). Le tampon de l'optimiseur s'ouvrait en fin de ce crochet et ne démarrait jamais : la page était mise en cache sans minification, chargement différé des images, image LCP prioritaire ni retardement des scripts. Il s'ouvre désormais au début du crochet ; la décision d'optimiser la page (pages exclues, filtre `celeris_optimize_page`) est prise une fois la page complète.

### 1.3.0

- Préchargement automatique (réglage « Relancer le préchargement automatiquement », actif par défaut) : tout le site après un vidage complet (bouton, réglages enregistrés, mise à jour, activation) ou la suppression des pages expirées, en commençant par l'accueil ; seulement les pages vidées après la modification d'un contenu. Les pages déjà en cache et valables sont passées sans requête.
- Exécution autonome : à la fin de chaque lot, le site s'appelle lui-même (requête non bloquante, protégée par une clé) pour lancer le suivant. Le préchargement ne dépend plus des visites (une page servie depuis le cache ne déclenche pas WP-Cron) ni de l'écran ouvert. Si le serveur bloque ces appels, l'écran le signale et propose une tâche cron ; WP-Cron et l'écran ouvert prennent le relais.
- Vitesse adaptative : le réglage « pages par minute » devient un plafond (45 par défaut, au lieu de 20 ; un site resté sur 20 passe à 45 à la mise à jour, une valeur choisie à la main est conservée). Celeris mesure le temps de génération des pages (moyenne glissante) et ralentit quand le serveur peine : 55 - 5 × durée en secondes, 5 pages par minute au moins (même règle que WP Rocket). Quand une page met plus longtemps que l'intervalle entre deux pages, jusqu'à 3 pages sont générées en même temps (bibliothèque Requests de WordPress, vérification du certificat désactivée sur chaque sous-requête cURL comme pour une requête simple). Seules les pages réellement générées comptent ; chaque page dispose du délai complet (30 s), même en fin de lot. L'écran Préchargement affiche la vitesse actuelle.
- En-tête `Server-Timing` (avec les en-têtes de diagnostic) : temps de génération d'une page, étape par étape.
- Import WP Rocket : « Activer le préchargement » active aussi la relance automatique, comme dans WP Rocket. Les exclusions « en un clic » du retard des scripts (Google Analytics, Tag Manager, reCAPTCHA…) sont reprises dans « Scripts jamais retardés », à partir des motifs concrets présents dans l'export.
- Cache navigateur des fichiers statiques (réglage actif par défaut, section Cache) : CSS, JS et polices gardés un an (WordPress versionne leurs adresses), images et médias six mois. Apache / LiteSpeed : règles par extension dans `.htaccess` entre marqueurs, retirées à la désactivation ; nginx : bloc à copier (Outils). Les en-têtes réellement servis sont vérifiés (section Cache et tableau de bord) ; si `.htaccess` n'est pas modifiable ou si le serveur ne le lit pas, les règles à copier sont affichées. Import WP Rocket : activé, WP Rocket l'appliquant toujours.
- Image principale devinée sans mesures des visiteurs : dans le premier écran (de `<main>` au premier `<h2>`), la première grande image reçoit `fetchpriority="high"`, ou l'image de fond de la première section concernée est préchargée depuis le `<head>`. Rien n'est fait si une ressource est déjà marquée prioritaire dans le premier écran (thème, extension). La priorité que WordPress donne parfois à une image placée plus bas (bannière en image de fond) est retirée. Module Impreza : lecture des fonds de rangées déclarés dans `us-design-options-css` (règles hors `@media`, rangées masquées sur un format d'écran ignorées). Les mesures des visiteurs, quand elles existent, remplacent l'estimation.
- Chargement différé : les images SVG, intégrées (`data:`) et les pictogrammes de moins de 100 px ne comptent plus parmi les « premières images chargées immédiatement ».
- Google Fonts hébergées localement : préchargement automatique des fichiers latins des graisses 400 et 700 (4 au plus ; au-delà, rien), pour que la police soit là au premier affichage. Cause mesurée du CLS mobile d'un site Impreza : changement de police (font-display: swap) sur le texte du premier écran.
- Scripts retardés jusqu'à la première interaction : exclusions automatiques pour Impreza (jQuery de WordPress, fichier regroupé `us-assets`, scripts des thèmes parent et enfant, réglages en ligne `$us`), sinon le haut de page animé resterait masqué jusqu'au premier geste. Chargeur inséré sans commentaires ni indentation (environ 2 Ko de moins par page).
- Rendu différé des sections (réglage « Dessiner les sections du bas au défilement », section Médias, désactivé par défaut) : `content-visibility: auto` et une hauteur d'attente sur les sections de premier niveau de `<main>` à partir de la quatrième, sauf sections collantes et sections contenant des animations au défilement ou des compteurs. Équivalent local du « rendu différé » de WP Rocket, qui choisit ses sections avec ses serveurs.
- Outil de mesure `tools/bench.mjs` (développement, hors archive).

### 1.2.0

- Jetons de sécurité : Celeris repère les jetons (nonces) créés pour les visiteurs anonymes et réellement écrits dans la page (formulaires, API REST, panier…). Ces pages sont régénérées au plus tard toutes les 10 h, même si la durée de vie réglée est plus longue ou illimitée ; les autres gardent la durée réglée, qui peut donc être allongée sans risque. Le diagnostic indique les jetons trouvés.
- Core Web Vitals (section dédiée, désactivée par défaut) : un petit script mesure le LCP, l'INP et le CLS des visiteurs non connectés et les envoie au site lui-même (ni cookie, ni adresse IP enregistrée, ni identifiant, aucun service externe ; 5 000 mesures par jour au plus, 500 par page, 60 par adresse IP et par 10 minutes, compteur nommé par une empreinte de l'adresse ; conservées 28 jours). Le tableau de bord affiche le 75e centile, comme Google, par appareil et pour les pages les plus visitées. Texte proposé pour la politique de confidentialité.
- Priorité à l'image principale : l'image observée comme élément LCP dans au moins la moitié des visites d'une page (5 minimum) est chargée en premier : `fetchpriority="high"` sans chargement différé pour une balise image, préchargement depuis le `<head>` pour une image de fond (sauf si le thème la précharge déjà).

### 1.1.0

- Préchargement uniquement à la demande (bouton « Précharger maintenant ») : il ne démarre plus après un vidage du cache, une mise à jour de contenu, l'expiration des pages ni l'activation du plugin. Un préchargement automatique encore programmé par une version antérieure est arrêté à la mise à jour. Chaque lancement redemande toutes les pages, y compris celles en échec.
- Préchargement : les redirections et les pages que le site demande de ne pas mettre en cache (`DONOTCACHEPAGE`, `no-store`, recherche…) sont comptées parmi les « exclues », avec leur raison dans une liste dédiée, et non plus en échec. Une redirection vers un autre domaine a son propre message (vérifier les règles de redirection du site).
- WooCommerce : les pages de panier, de commande ou de compte en double sont signalées par `DONOTCACHEPAGE` (raison claire dans le diagnostic) et retirées du préchargement.
- Import des réglages exportés par WP Rocket (Outils › Importer des réglages), avec aperçu : réglages repris et valeurs, réglages non repris et raison, clés de licence ignorées.
### 1.0.3

- Module de compatibilité WPML (API publique `wpml_*` uniquement) : vidage des traductions d'un contenu et préchargement de toutes les langues.
- Préchargement : une page écartée parce que le cache a été vidé pendant sa génération (mise à jour du plugin, vidage complet) reste en attente et est reprise au lot suivant, au lieu d'être comptée en échec pendant 24 h.
- WooCommerce : une page de panier, de commande ou de compte autre que celles des réglages (ancienne page encore publiée, doublon en anglais `/cart/`, `/checkout/`, `/my-account/`…) n'est plus mise en cache. Elle l'était, avec ses jetons de sécurité (connexion impossible après expiration du jeton).

### 1.0.2

- PHP 8.1 accepté (8.2 exigé auparavant), dans le plugin et dans le drop-in (`PHP_VERSION_ID < 80100`) : le code n'utilisait rien de propre à 8.2. Les serveurs ne passent pas tous à une nouvelle version de PHP dès sa sortie.
- Droits des fichiers : pages en cache, CSS minifiés et polices locales sont créés en 644 (dossiers en 755), ou selon `FS_CHMOD_FILE` / `FS_CHMOD_DIR`. Avec un masque de création strict (PHP-FPM), nginx les refusait (403) : site sans mise en forme une fois la minification CSS activée.

### 1.0.1

- Pages avec un en-tête `X-Robots-Tag` (site non public, préproduction) : mises en cache sous `index[-https].noindex.html` et toujours servies par PHP avec leur en-tête, au lieu d'être refusées.
- Préchargement : une page enregistrée sous sa forme « noindex » n'est plus comptée en échec.
- Après une mise à jour du plugin, et lors d'un vidage complet demandé dans l'administration, les pages en échec sont retentées (elles étaient sinon ignorées pendant 24 h).

### 1.0.0

Première version : cache de pages (drop-in + nginx facultatif), préchargement, préchargement des liens, minification CSS, scripts différés et retardés, chargement différé des médias, aperçu YouTube, Google Fonts locales, nettoyage de la base, Heartbeat, diagnostic, export / import des réglages, compatibilités WooCommerce (HPOS), Sublanguage, Impreza, Complianz, Spam protection without captcha.
