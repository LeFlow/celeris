# Proposition : recettes de compatibilité

Statut : **adoptée le 25 novembre 2026** et développée en 1.6.1 (étapes 1, 2, 3 et 5 de la section 9). Écarts avec la proposition : le champ `defer_js_exclusions` s'appelle `js_exclusions` (nom du réglage) ; la condition `pages_containing` a finalement été développée (recettes Elementor et WooCommerce). Étape 4 commencée (Elementor, Astra, WooCommerce ; Contact Form 7 vérifié sans recette nécessaire ; CookieYes traité par un module). Restent : les autres plugins et thèmes et le diagnostic d'une page indiquant les recettes qui ont agi.

## 1. Le besoin

Un réglage de vitesse (retarder les scripts, retirer le CSS inutilisé…) peut gêner un plugin ou un thème précis : un menu qui ne s'ouvre qu'au premier geste, une animation invisible, un style manquant. Aujourd'hui, l'utilisateur doit trouver lui-même le bon mot-clé et l'ajouter dans « Scripts jamais retardés » ou « Classes toujours gardées ».

WP Rocket règle ce problème avec des listes téléchargées chaque semaine depuis son serveur (267 plugins, 157 thèmes), dont les « exclusions en un clic ».

**Proposition** : des **recettes**, c'est-à-dire des listes de mots-clés **livrées dans le plugin**, que l'administration **propose** quand le plugin ou le thème concerné est présent, et que l'utilisateur **active d'un clic**.

## 2. Principes

1. **Données, pas code.** Une recette ne contient que des mots-clés pour des réglages qui existent déjà. Le moteur reste générique : il ne sait pas ce qu'est un thème ou un plugin.
2. **Jamais appliquée d'office.** Détectée, elle est proposée ; c'est l'utilisateur qui l'active. Un site vierge n'en voit aucune.
3. **Vitesse et confort seulement.** Tout ce qui touche à la sécurité ou au droit (pages de panier non mises en cache, bannière de consentement, cookies de session) reste dans un **module** en code, appliqué automatiquement. Une recette ne peut jamais exclure une page du cache ni ajouter un cookie.
4. **Locale.** Pas de serveur distant : aucune requête sortante, aucune dépendance, aucune information sur le site envoyée. Les recettes sont mises à jour avec les versions du plugin.
5. **Vérifiée.** Chaque recette est écrite à partir du code réel du plugin ou du thème, fourni à cet effet, version notée. Jamais d'entrée propre à un site (adresse, nom de fichier généré pour un site).
6. **Réversible.** Désactiver une recette retire exactement ce qu'elle avait ajouté, sans toucher aux réglages saisis à la main.

## 3. Modules ou recettes : comment choisir

| Question | Module (code, automatique) | Recette (données, au choix) |
|---|---|---|
| Sans rien faire, le site affiche-t-il des données d'un autre visiteur, perd-il des commandes ou enfreint-il la loi ? | Oui | |
| Un contenu reste-t-il périmé (traductions, stock) ? | Oui | |
| Le site reste juste, mais un élément n'apparaît qu'au premier geste ou un style manque ? | | Oui |
| Faut-il exécuter du PHP (lire une option, réagir à un évènement) ? | Oui | |
| Suffit-il d'ajouter des mots-clés à des réglages existants ? | | Oui |

Le module Impreza mis de côté dans `archive/` relèverait aujourd'hui d'une recette, avec le code du thème fourni.

## 4. Ce qu'une recette peut contenir

Uniquement des ajouts aux listes de réglages existantes :

| Champ de la recette | Réglage de Celeris complété |
|---|---|
| `delay_js_exclusions` | Scripts jamais retardés |
| `defer_js_exclusions` | Scripts à ne pas différer |
| `rucss_safelist` | Classes toujours gardées (CSS inutilisé) |
| `css_exclusions` | Feuilles de style à ne pas minifier ni réduire |
| `lazyload_exclusions` | Exclusions du chargement différé |
| `lazy_render_markers` | Textes qui gardent une section hors du rendu différé |

Exclus volontairement : chemins exclus du cache, cookies, paramètres d'URL, vidage du cache (sécurité : modules).

**Évolution possible, plus tard** : une condition `pages_containing` pour n'appliquer la recette que sur les pages qui contiennent un texte (par exemple seulement sur les pages avec des animations). C'était le comportement du module Impreza ; à ne faire que si un cas réel le demande.

## 5. Format

Un fichier JSON par recette, dans `recipes/` (lisible, facile à relire et à vérifier automatiquement).

```json
{
  "id": "plugin-contact-form-7",
  "type": "plugin",
  "name": "Contact Form 7",
  "detect": { "plugin": "contact-form-7/wp-contact-form-7.php" },
  "verified": { "version": "6.1", "date": "2026-12-01", "source": "includes/js/index.js" },
  "summary": "Le formulaire fonctionne avant le premier geste du visiteur (envoi, messages d'erreur).",
  "adds": {
    "delay_js_exclusions": ["/contact-form-7/includes/js/", "wpcf7"],
    "rucss_safelist": ["wpcf7-*", "sent", "invalid", "failed", "spam"]
  }
}
```

L'exemple est illustratif : les valeurs réelles seront relevées dans le code de Contact Form 7.

Champs :

- `id` : unique, stable (sert à mémoriser l'activation) ;
- `type` : `plugin`, `theme` ou `service` (Google Analytics, Tag Manager, reCAPTCHA… sans plugin à détecter) ;
- `detect` : `plugin` (fichier principal, plugin actif), `theme` (dossier du thème parent ou enfant), ou absent pour un `service` (toujours proposé, dans une liste à part) ;
- `verified` : version vérifiée, date, fichier du code qui justifie la recette ;
- `summary` : une phrase pour l'administration, ce que l'utilisateur gagne ;
- `adds` : les ajouts, uniquement parmi les champs du tableau de la section 4.

Textes traduits comme le reste du plugin (`summary` passé par les traductions).

## 6. Fonctionnement

1. **Catalogue** : les fichiers de `recipes/` sont lus et validés (champs autorisés, pas d'adresse de site, mots-clés non vides). Une recette invalide est ignorée et signalée dans l'administration. Filtre `celeris_recipes` pour qu'un développeur ajoute ses propres recettes.
2. **Détection** : dans l'administration seulement, Celeris compare le catalogue aux plugins actifs et au thème.
3. **Activation** : le réglage `recipes_enabled` mémorise la liste des `id` activés.
4. **Compilation** : à l'enregistrement des réglages, à l'activation d'un plugin et à la mise à jour de Celeris, les ajouts des recettes actives **et détectées** sont calculés une fois et enregistrés. Le site public ne lit jamais les fichiers JSON : coût nul pour les visiteurs.
5. **Application** : chaque réglage concerné = valeurs saisies à la main + ajouts compilés. Les valeurs à la main ne sont jamais modifiées.
6. **Plugin désactivé ou thème changé** : la recette reste activée mais n'agit plus ; elle reprend si le plugin revient.
7. **Version non vérifiée** : si la version installée est plus récente que `verified.version`, la recette fonctionne mais l'administration indique « vérifiée jusqu'à la version X ».

## 7. Administration

Nouvelle section **« Compatibilité »** :

```
Compatibilité
─────────────────────────────────────────────────────────────
Modules automatiques (sécurité, toujours actifs)
  ✓ WooCommerce — panier, commandes, mode « Bientôt disponible »

Recettes proposées pour ce site
  [ Activer ]  Contact Form 7        vérifiée jusqu'à 6.1
               Le formulaire fonctionne avant le premier geste.
               Ajoute : 2 scripts jamais retardés, 5 classes gardées  ▸ détail

  [Désactiver] Elementor             vérifiée jusqu'à 3.30
               ...

Services courants (sans détection)
  [ Activer ]  Google Analytics / Tag Manager — mesures dès l'arrivée
  [ Activer ]  Google reCAPTCHA — formulaires protégés utilisables tout de suite
─────────────────────────────────────────────────────────────
```

Sous chaque réglage concerné (« Scripts jamais retardés »…), une ligne en lecture seule : « Ajouté par les recettes : … », comme aujourd'hui pour les modules.

Autres points :

- **Export / import des réglages** : la liste des recettes activées est incluse.
- **Import WP Rocket** : ses « exclusions en un clic » (Google Analytics, Tag Manager, reCAPTCHA…) activent la recette Celeris correspondante quand elle existe ; sinon, conversion en mots-clés comme aujourd'hui.
- **Diagnostic d'une page** : indique quelles recettes ont agi.
- **Notes de version** : chaque recette ajoutée ou modifiée y figure.

## 8. Rédaction et contrôle d'une recette

1. Code du plugin ou du thème **fourni par l'équipe** (chemin donné), version notée.
2. Relevé des scripts et classes concernés **dans ce code**, fichier cité dans `verified.source`.
3. Test sur le site de développement, avec et sans la recette : l'élément concerné fonctionne avant le premier geste ; le reste de la page reste retardé.
4. Mots-clés les plus courts possible sans être trop larges (pas `jquery` seul, qui exclurait tout).
5. Contrôle automatique (`tools/check-recipes.php`) : format, champs autorisés, aucune adresse de site, aucun fichier propre à un site (par exemple un nom de domaine dans un chemin `uploads/`).
6. Ajout aux notes de version.

## 9. Développement proposé

| Étape | Contenu | Taille |
|---|---|---|
| 1 | Catalogue, validation, détection, compilation, application aux réglages ; tests | Moyenne |
| 2 | Section « Compatibilité » de l'administration, lignes « Ajouté par les recettes », export / import | Moyenne |
| 3 | Premières recettes de type `service` : Google Analytics / Tag Manager, reCAPTCHA (cas réel de la comparaison du 25/11) | Petite |
| 4 | Recettes de plugins et de thèmes, une par une, avec leur code fourni | Au fil des besoins |
| 5 | Import WP Rocket relié aux recettes | Petite |

Aucune étape ne modifie le comportement d'un site qui n'active pas de recette.

## 10. Décisions attendues

1. Valider le principe : **modules pour la sécurité, recettes pour la vitesse**.
2. Valider **pas de serveur distant** (mise à jour avec les versions du plugin).
3. Valider la liste des champs autorisés (section 4), et le report de la condition `pages_containing`.
4. Choisir les **premières recettes** de plugins et thèmes, et fournir leur code.
5. Décider si le module Impreza mis de côté devient une recette.
