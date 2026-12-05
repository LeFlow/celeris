# Archive : modules retirés

Ce dossier n'est **pas chargé** par Celeris (le chargement automatique ne lit que `src/`) et n'est pas livré dans l'archive du plugin (`.gitattributes`, `export-ignore`).

## `Compat/SpamProtection.php`

**Retiré en 1.16.0 (5 décembre 2026)**, remplacé par la base générique « formulaires » (`PageCache`, raison `form-cookie`) : une page avec un formulaire en POST dont la réponse pose un cookie `HttpOnly` n'est pas enregistrée. Spam protection without captcha 1.2 pose `spwc_cookie2` (`HttpOnly`) sur toutes les pages et le vérifie à l'envoi : vérifié sur le site de test (commentaire accepté avec le cookie, refusé sans).

- **Différence** : le module ne refusait que les pages où l'extension chargeait son script (formulaires qu'elle protège) ; la règle générique refuse toute page avec un formulaire en POST tant que ce cookie est posé (ex. formulaire d'ajout au panier d'une boutique). Un peu moins de pages en cache sur ces sites, jamais de formulaire en échec.
- **Pour le réactiver** : accord explicite, revérification, tests, retour dans `src/Compat/` et dans `Compat\Registry::MODULES`.

## `Compat/Complianz.php`, `Compat/ConsentBanners-reduit-1.13.0.php`

**Retirés en 1.14.0 (5 décembre 2026)**, décision de l'utilisateur : plus aucun code lié à une extension pour le consentement. La base générique (`src/Consent.php`) reprend tout ce que faisait le module Complianz : scripts jamais retardés (vocabulaire, réglages `-js-extra`), feuilles de la bannière entières (préfixe `cmplz-` du nom du script), script placé en tête des scripts différés (`Consent::prioritize()`, filtre `celeris_consent_priority` à la place de `celeris_complianz_priority`). Vérifié sur `agence-web` (Complianz 7.5.7) : page identique avec et sans le module.

- **Ce qui est perdu** : la protection automatique de tarteaucitron.js, Real Cookie Banner et Axeptio (version réduite du module de 1.13.0) ; la précaution propre à Complianz qui laissait l'ordre tel quel quand ses scripts TCF ou postscribe étaient présents (remplacée par la lecture des dépendances déclarées à WordPress).
- **Pour réactiver** : accord explicite, revérification sur la version installée, tests, retour dans `src/Compat/` et dans `Compat\Registry::MODULES`.

## `Compat/ConsentBanners.php` (version complète)

**Réduit en 1.13.0 (5 décembre 2026)** par la base générique « consentement » (`src/Consent.php`) : vocabulaire du consentement dans les chemins et les identifiants, normes (IAB TCF, GPP, mode consentement de Google) dans le code, réglages en ligne des scripts reconnus.

- **Repris par la base générique** (entrées retirées du module, vérifié sur le site de test : bannières affichées sans geste) : CookieYes, Cookie Notice.
- **Restent dans le module** (aucun signe du consentement dans leurs fichiers ; décision à prendre) : tarteaucitron.js (`cdntag.tarteaucitron.io/load.js`), Real Cookie Banner (fichiers dans `uploads/<clé>/dist/`, liste fournie par l'extension), Axeptio (`axeptio/sdk-script`, `static.axept.io`).
- **Pour revenir à la version complète** : remettre ce fichier dans `src/Compat/` à la place de la version réduite.

## `Compat/UpSolution.php`

**Remplacé en 1.12.0 (3 décembre 2026)** par la base générique « contenus globaux » (`Purger::isSharedContentEdit()`, `Hooks::isThemeOptionsSave()`). Décision du 2026-12-01 : aucun code propre à un thème dans Celeris.

- **Ce que la base générique reprend** : vidage complet quand un en-tête, un modèle de contenu, un bloc réutilisable ou une grille est modifié dans l'administration (types sans page à eux) ; vidage complet quand les options du thème (`usof_options_<thème>`) sont enregistrées.
- **Ce qui est perdu** : cache refusé (`DONOTCACHEPAGE`) quand un élément à affichage conditionnel n'est pas affiché pour la requête (filtre `us_conditional_param_result`) ; UpSolution Core ne le fait lui-même que si WP Rocket est actif, aucun signal générique n'existe.
- **Pour le réactiver** : accord explicite, revérification sur la version installée d'UpSolution Core, tests, retour dans `src/Compat/` et dans `Compat\Registry::MODULES`.

## `Compat/Polylang.php`, `Compat/Wpml.php`, `Compat/TranslatePress.php`, `Compat/Sublanguage.php` (version complète)

**Remplacés en 1.9.0 (3 décembre 2026)** par la base générique « traductions » (`src/Alternates.php`) : les traductions d'une page sont lues dans ses liens `hreflang` au lieu d'être calculées par l'API de chaque extension. Décision du 2026-12-01 : aucun code propre à une extension dans Celeris.

- **Ce que la base générique reprend** : vidage des traductions d'un contenu et de l'accueil de chaque langue ; préchargement de toutes les langues (archives de termes WPML comprises, découvertes page après page).
- **Ce qui est perdu** : vidage du dossier d'une langue quand une traduction de texte est enregistrée dans l'éditeur de TranslatePress (`onTranslationsSaved`, 1.7.8) ; sites de traduction sans liens `hreflang`.
- **Repris autrement** : script du cookie de langue de Polylang (`pll_cookie_script`) par la recette `plugin-polylang` ; protection de Sublanguage (pas de cache des adresses sans préfixe de langue avec la détection automatique) gardée en 1.9.0 dans un module réduit, puis remplacée en 1.9.1 par une règle générique du moteur (pas de cache d'une page dont la langue contredit celle que ses liens `hreflang` déclarent pour son adresse, ni d'une réponse `Vary: Accept-Language`) ; module réduit supprimé.
- **Pour réactiver un module** : accord explicite, revérification sur la version installée de l'extension, tests, retour dans `src/Compat/` et dans `Compat\Registry::MODULES`.

## `Compat/Impreza.php`

**Remplacé en 1.6.1 (25 novembre 2026)**, après vérification sur Impreza 9.5.1 et UpSolution Core 8.40.1 fournis par l'utilisateur : module `src/Compat/UpSolution.php` (contenus globaux, options du thème, affichage conditionnel) et recettes `theme-impreza` et `theme-impreza-animations`. Ce fichier reste pour mémoire (images de fond du premier écran lues dans `us-design-options-css`, liste de classes gardées), sans être chargé.

Module de compatibilité du thème Impreza / UpSolution Core, retiré en 1.6.0 (2026-11-25).

- **Pourquoi** : Celeris ne contient pas de réglages de confort propres à un thème. Ce module améliorait surtout la vitesse et l'affichage (images de fond du premier écran, scripts du thème non retardés sur les pages animées, classes gardées lors du retrait du CSS inutilisé) ; les réglages manuels de Celeris le compensent. Ses vérifications avaient été faites sur un code du thème lu sans accord.
- **Pour le réactiver** : accord explicite, code du thème fourni (chemin donné), revérification de chaque règle sur la version fournie, tests, puis retour dans `src/Compat/` et dans `Compat\Registry::MODULES`, en respectant les règles des modules (README, « Modules de compatibilité »).
- Les filtres génériques qu'il utilisait restent dans le moteur : `celeris_lcp_backgrounds`, `celeris_delay_js_exclusions` (second argument : HTML de la page), `celeris_delay_js_required_exclusions`, `celeris_lazy_render_skip_markers`, `celeris_rucss_safelist`, `celeris_cache_global_post_types`, `celeris_cache_global_option_prefixes`.

## `recipes/` : recettes de thèmes et d'extensions (14 fichiers)

**Retirées en 1.10.0 (3 décembre 2026)**, décision de l'utilisateur : aucune recette livrée pour un thème ou une extension, l'assistant de compatibilité (recette du site) s'en charge sur chaque site ; seules les recettes de services externes restent dans `recipes/`. Copie complète du catalogue d'avant (21 recettes, services compris) dans `recipes-sauvegarde-2026-12-03/`.

- **Sur les sites qui les appliquaient** : ajouts conservés tels quels (option `celeris_recipes_kept`), affichés dans la section Compatibilité et supprimables par l'utilisateur après passage de l'assistant.
- **Recette Impreza « en-tête »** : vérifiée avec la 9.5.1 ; la 9.6.1 ajoute deux scripts intégrés (`us_responsive_state_class`, `us_header_state_class`) qu'elle ne connaissait pas. L'assistant les trouve sur le site lui-même.
- **Pour en reprendre une** : seulement comme recette fournie par le site ou une extension (filtre `celeris_recipes`), jamais livrée avec Celeris.

## `recipes/plugin-complianz-banner.json`

**Retirée en 1.7.4 (27 novembre 2026).** Recette ajoutée en 1.7.1 : feuille de la bannière Complianz chargée sans bloquer l'affichage (`css_async: cmplz-banner-`). Complianz 7.5.7 affiche sa bannière dès que `link.sheet` existe ; une feuille en `media="print"` est téléchargée (donc `sheet` existe) avant que son `onload` lui rende son média. Dans cet intervalle, la bannière, placée en tête de page, s'affichait sans styles et poussait toute la page (constaté en production, environ 1 chargement sur 4 sur ordinateur, CLS 0,82). Le dossier `archive/` n'étant pas lu par le catalogue, la recette n'est plus proposée ; une recette activée absente du catalogue est ignorée.

- **Pour la reprendre** : seulement avec une méthode de chargement où la feuille n'est visible des scripts qu'une fois appliquée, vérifiée dans le code de la version de Complianz installée et mesurée sur de nombreux chargements (le défaut n'apparaît pas à chaque fois).
