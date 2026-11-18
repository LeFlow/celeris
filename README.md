# Celeris Cache

Plugin WordPress de performance : cache de pages, préchargement, optimisation des fichiers CSS/JS, des médias et des polices, maintenance de la base de données. Aucun service externe, aucun CDN : tout fonctionne sur le serveur du site.

- **Version :** 1.0.0
- **Prérequis :** PHP 8.2 ou plus (testé en 8.5), WordPress 6.5 ou plus (testé en 7.1), WooCommerce facultatif (testé en 11.2, compatible HPOS).
- **Serveurs :** Apache ou nginx. Sous nginx, un extrait de configuration facultatif permet de servir les pages en cache sans PHP.
- **Langues :** interface en anglais, traduction française fournie.

## Sommaire

1. [Installation](#installation)
2. [Remplacer WP Rocket](#remplacer-wp-rocket)
3. [Ce que fait chaque section](#ce-que-fait-chaque-section)
4. [nginx](#nginx)
5. [Vérifier que tout fonctionne](#vérifier-que-tout-fonctionne)
6. [Compatibilités automatiques](#compatibilités-automatiques)
7. [Désactivation, suppression](#désactivation-suppression)
8. [Fichiers créés hors du plugin](#fichiers-créés-hors-du-plugin)
9. [Pour les développeurs](#pour-les-développeurs)

## Installation

1. Copier le dossier `celeris-cache` dans `wp-content/plugins/` (FTP, ou « Téléverser une extension » avec l'archive zip).
2. Activer **Celeris Cache** dans la liste des extensions.
3. Ouvrir le menu **Celeris** : le tableau de bord doit indiquer « Le cache est actif » et toutes les lignes de l'encadré **Installation** doivent être vertes.

À l'activation, le plugin :
- écrit `wp-content/advanced-cache.php` (le « drop-in » qui sert les pages en cache) ;
- ajoute `define( 'WP_CACHE', true ); // Celeris Cache` en haut de `wp-config.php` ;
- crée sa configuration dans `wp-content/celeris-cache-config/` et sa table `{préfixe}celeris_preload` ;
- lance un premier préchargement du cache.

Si `wp-config.php` n'est pas modifiable, un message indique la ligne à ajouter à la main.

## Remplacer WP Rocket

Deux plugins de cache ne peuvent pas fonctionner ensemble (ils se disputent `advanced-cache.php`). Ordre recommandé :

1. Sauvegarder les fichiers et la base.
2. Noter les réglages utiles de WP Rocket (URL et cookies exclus, paramètres d'URL, exclusions JS).
3. **Désactiver WP Rocket** (il retire son drop-in et repasse `WP_CACHE` à false).
4. Activer Celeris Cache, puis reporter les exclusions dans **Celeris › Règles avancées** et **Celeris › CSS et JavaScript**.
5. Si le tableau de bord signale un problème : **Celeris › Outils › Réparer l'installation**.
6. Une fois tout vérifié, supprimer WP Rocket. Les dossiers `wp-content/cache/wp-rocket/` et `wp-content/wp-rocket-config/` peuvent alors être supprimés, ainsi que les constantes `WP_ROCKET_*` de `wp-config.php`.

Celeris détecte WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache et une dizaine d'autres plugins de cache, et prévient tant qu'ils sont actifs.

## Ce que fait chaque section

| Section | Rôle | Réglages par défaut |
|---|---|---|
| **Tableau de bord** | État de l'installation, statistiques, actions rapides (vider ou diagnostiquer une page), compatibilités actives. | — |
| **Cache** | Cache de pages pour les visiteurs non connectés, durée de vie, en-têtes de diagnostic. | Actif, 10 h |
| **Pages en cache** | Liste des pages en cache, vidage page par page. | — |
| **Préchargement** | Régénère le cache en arrière-plan après chaque vidage ; préchargement des liens au survol (API de WordPress). | Actif, 20 pages/min |
| **CSS et JavaScript** | Minification CSS, scripts différés, scripts retardés jusqu'à la première interaction, emojis. | Tout désactivé sauf emojis |
| **Médias** | Chargement différé des images et iframes, dimensions manquantes, aperçu léger YouTube. | Actif, sauf YouTube |
| **Polices** | Google Fonts hébergées localement (RGPD), font-display: swap, préchargement de polices, préconnexion. | Swap actif |
| **Maintenance** | Nettoyage de la base (manuel ou automatique), options chargées à chaque page, Heartbeat. | Heartbeat ralenti ; nettoyage automatique désactivé |
| **Règles avancées** | URL, cookies et paramètres exclus ; vidages automatiques supplémentaires. | — |
| **Diagnostic** | Explique en clair pourquoi une page est (ou n'est pas) servie depuis le cache. | — |
| **Outils** | Extrait nginx, export / import des réglages, réparation, réinitialisation. | — |

Ce qui n'est **jamais** mis en cache : visiteurs connectés, panier non vide, pages panier / commande / compte de WooCommerce, requêtes POST, URL avec paramètres inconnus, recherche, 404, flux RSS, réponses `no-store` ou `private`, redirections, pages avec `X-Robots-Tag`.

Ce qu'il faut activer **une option à la fois**, en vérifiant les pages ensuite : minification CSS, scripts différés, scripts retardés, aperçu YouTube. Un élément qui ne fonctionne plus s'exclut dans la liste prévue à cet effet. Pour comparer, ajouter `?celeris-no-optimize` à l'adresse d'une page (administrateurs uniquement) : elle s'affiche sans optimisation.

Le nettoyage de la base **supprime définitivement** : faire une sauvegarde avant le premier. Les commandes WooCommerce ne sont jamais touchées ; la corbeille et les indésirables ne sont supprimés qu'après 7 et 15 jours ; les sauvegardes automatiques de l'éditeur sont toujours conservées.

## nginx

Sans configuration particulière, les pages en cache sont servies par PHP (déjà très rapide). Pour qu'nginx les serve directement, **Celeris › Outils** fournit deux extraits à copier, propres au site (chemins, cookies exclus) :

1. un bloc à ajouter dans `server { }` ;
2. la directive `try_files` à utiliser dans `location / { }`.

Tester avec `nginx -t`, recharger nginx, puis vérifier une page avec la section **Diagnostic**. Les extraits dépendent des cookies exclus : les mettre à jour sur le serveur après avoir modifié ce réglage.

> Important : avec ces règles, nginx sert les fichiers de `wp-content/cache/celeris/` **même si le plugin a disparu**. En cas de suppression du plugin par FTP, retirer aussi ces règles (voir plus bas).

## Vérifier que tout fonctionne

- **Tableau de bord** : bandeau vert « Le cache est actif », encadré Installation tout vert.
- **Diagnostic** : saisir une adresse publique, cliquer sur Analyser. Le verdict attendu est « Cette page est servie depuis le cache », avec les temps de réponse sans et avec cache.
- En ligne de commande : `curl -I https://exemple.fr/` puis une seconde fois ; l'en-tête `X-Celeris-Cache` passe de `MISS` à `HIT`. En cas de `BYPASS` ou de refus, l'en-tête `X-Celeris-Reason` donne la raison.
- Un site dont l'accueil redirige les visiteurs anonymes (site réservé aux clients) ne peut pas bénéficier du cache de pages : le diagnostic et le préchargement l'indiquent. Les optimisations (polices, médias, CSS/JS, Heartbeat, base de données) restent utiles.

## Compatibilités automatiques

Activées seulement si le thème ou le plugin concerné est présent (liste visible dans le tableau de bord) :

| Thème / plugin | Ce que fait Celeris |
|---|---|
| WooCommerce | Exclut panier, commande et compte (toutes langues) ; vide la page produit lors d'un changement de stock ; ne retarde pas les scripts des pages de paiement ; refuse le cache en présence des cookies de session et de produits consultés. |
| Sublanguage | Vide aussi les traductions d'une page ; avec la détection automatique de langue, ne met pas en cache les adresses sans préfixe de langue. |
| Impreza / UpSolution Core | En-têtes, blocs réutilisables, modèles et options du thème vident tout le cache. |
| Complianz | La bannière de consentement n'est jamais retardée. |
| Spam protection without captcha | Les pages contenant un formulaire protégé ne sont pas mises en cache. |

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
| `wp-content/celeris-cache-config/<hôte>.php` | Configuration lue par le drop-in. |
| `wp-content/cache/celeris/<hôte>/` | Pages en cache (`index.html`, `index-https.html` et leurs versions `.gz`). |
| `wp-content/cache/celeris/_fonts/` | Google Fonts hébergées localement. |
| `wp-content/cache/celeris/_assets/` | Copies minifiées des feuilles de style. |
| Table `{préfixe}celeris_preload` | File d'attente du préchargement. |
| Options `celeris_*` | Réglages et état. |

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
src/Admin/                 Interface (page unique) et API REST celeris/v1
assets/                    CSS et JS de l'interface, chargeur des scripts retardés
languages/                 Traduction française (.po / .mo) et compilateur
```

Conventions : `declare(strict_types=1)` partout, comparaisons strictes, commentaires en français, chaînes traduisibles en anglais (text domain `celeris-cache`).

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
| `celeris_cache_localized_urls` | URL dans les autres langues (modules multilingues). |
| `celeris_cache_global_post_types` | Types de contenus qui vident tout le cache. |
| `celeris_cache_global_options` / `celeris_cache_global_option_prefixes` | Options qui vident tout le cache. |
| `celeris_optimize_page` | Désactiver les optimisations sur une page. |
| `celeris_scripts_optimize_page` | Désactiver scripts différés et retardés sur une page. |
| `celeris_delay_js_exclusions` | Mots-clés des scripts jamais retardés. |
| `celeris_optimized_html` | HTML final, avant envoi et mise en cache. |
| `celeris_preload_urls` / `celeris_preload_max_urls` | Liste et nombre maximal d'URL préchargées. |
| `celeris_db_protected_post_types` | Types de contenus jamais supprimés par le nettoyage. |
| `celeris_cache_purged_all` / `celeris_cache_purged_url` / `celeris_cache_purged_expired` | Actions après un vidage. |

Un script peut demander à ne jamais être retardé avec l'attribut `data-no-delay` ; une image ou une iframe à ne jamais être différée avec `data-no-lazy` ou la classe `no-lazy`.

## Historique

### 1.0.0

Première version : cache de pages (drop-in + nginx facultatif), préchargement, préchargement des liens, minification CSS, scripts différés et retardés, chargement différé des médias, aperçu YouTube, Google Fonts locales, nettoyage de la base, Heartbeat, diagnostic, export / import des réglages, compatibilités WooCommerce (HPOS), Sublanguage, Impreza, Complianz, Spam protection without captcha.
