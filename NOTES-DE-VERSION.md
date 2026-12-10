# Celeris : notes de version

Ce fichier s'adresse à la personne qui installe Celeris et fait les essais. Pour chaque version : ce qui change, les **nouveaux réglages** et la **valeur conseillée pour les essais**, et ce qui peut changer dans les mesures. Le détail technique reste dans le README (« Historique »).

Version installée : menu Extensions de WordPress, ou en-tête de la page de réglages de Celeris. Un changement de version vide tout le cache : attendre la fin du préchargement avant de mesurer.

Légende des conseils pour les essais :

- **Activer** : utile et sans risque connu ;
- **Laisser désactivé** : à n'activer que pour un besoin précis ;
- **À tester** : peut améliorer les mesures, mais vérifier les pages (affichage, menus, formulaires) après activation ;
- **Défaut** : garder la valeur par défaut.

---

## Règles pour des mesures comparables

Reprises du compte rendu de la réunion du 25 novembre 2026.

1. **Un seul plugin de cache actif** à la fois (Celeris ou WP Rocket, jamais les deux).
2. **Sans CDN** dans les deux cas.
3. **Attendre la fin du préchargement** (écran Préchargement de Celeris) avant de mesurer : une page générée pendant la mesure, ou un serveur occupé à précharger, fausse le résultat.
4. **Noter pour chaque mesure** : version de Celeris, heure, export des réglages (Outils › Exporter les réglages), rapport GTmetrix complet.
5. **Changer un seul réglage à la fois** entre deux mesures, pour savoir d'où vient une différence.
6. Ne pas recopier les réglages de WP Rocket tels quels : ils servent à l'analyse (Outils › Importer des réglages affiche d'abord un aperçu, sans rien changer).

---

## Réglages de référence

Valeur par défaut d'une installation neuve, et conseil pour les comparaisons avec WP Rocket. « Prod 25/11 » : valeur relevée sur le site de production le 25 novembre 2026 (version 1.6.0 du 24 novembre).

### Cache et préchargement

| Réglage (écran de Celeris) | Défaut | Prod 25/11 | Conseil pour les essais |
|---|---|---|---|
| Activer le cache de pages | oui | oui | Activer |
| Durée de vie du cache | 10 h | 10 h | **À tester : 7 jours ou plus** (WP Rocket : 20 jours). À 10 h, tout le site expire plusieurs fois par jour et le préchargement tourne sans cesse. Les pages qui contiennent un jeton de sécurité restent régénérées toutes les 10 h, quelle que soit la durée choisie. |
| Servir l'ancienne copie pendant sa régénération (1.7.0) | non | — | **Activer** (avec le préchargement automatique) : à l'expiration des pages, les visiteurs et les outils de mesure reçoivent l'ancienne copie aussitôt au lieu d'attendre sa génération |
| Cache séparé pour les mobiles (1.6.1) | non | — (WP Rocket : actif) | **Activer si une extension ou le thème affiche un contenu différent sur mobile** (fonction PHP `wp_is_mobile()`) ; inutile pour un thème adaptatif. Le préchargement génère alors deux versions de chaque page (deux fois plus de travail) |
| En-têtes de diagnostic | oui | oui | Défaut (sans effet sur les mesures) |
| Cache navigateur des fichiers statiques | oui | oui | Activer |
| Précharger le cache / Relancer automatiquement | oui / oui | oui / oui | Activer |
| Vitesse du préchargement | 45 pages/min | 45 | Défaut ; baisser si le serveur ralentit pendant le préchargement |
| Préchargement des liens | WordPress | WordPress | Défaut |

### CSS et JavaScript

| Réglage | Défaut | Prod 25/11 | Conseil pour les essais |
|---|---|---|---|
| Minifier les fichiers CSS | non | oui | Activer |
| Intégrer les petites feuilles de style | 10 Ko | 10 Ko | Défaut |
| Retirer le CSS inutilisé (expérimental) | non | oui | À tester (meilleur résultat que WP Rocket sur le CSS inutilisé le 25/11 : 10,8 Ko contre 55 Ko) |
| Charger les feuilles complètes à la première interaction | non | **oui** | **Laisser désactivé pour l'instant** : suspecté de la bande blanche en haut de page dans les captures GTmetrix (GTmetrix ne fait aucun geste, les feuilles complètes ne sont jamais chargées pendant sa mesure). À confirmer par une mesure. |
| Différer les scripts / aussi jQuery | non / non | oui / oui | À tester (WP Rocket : tous les scripts différés) |
| Retarder les scripts jusqu'à la première interaction | non | oui | À tester (WP Rocket : activé) ; vérifier menus, carrousels, formulaires, bannière de cookies |
| Scripts jamais retardés | vide | vide | Selon le site ; WP Rocket excluait Google Analytics, Tag Manager et reCAPTCHA |
| Exclusions automatiques des modules de compatibilité | oui | oui | **À tester désactivé** : suspecté du JavaScript exécuté au chargement le 25/11 (temps d'exécution doublé, 47 Ko de JS inutilisé, animations). Depuis la 1.6.1, aucun module n'en ajoute plus ; la bannière de consentement n'est jamais retardée, quel que soit ce réglage. |
| Feuilles chargées sans bloquer l'affichage (1.7.1) | vide | — | **Défaut (vide)**. Jamais pour la bannière de cookies (recette Complianz retirée en 1.7.4 : la page sautait) |
| Désactiver les emojis de WordPress | oui | oui | Activer |

### Médias et polices

| Réglage | Défaut | Prod 25/11 | Conseil pour les essais |
|---|---|---|---|
| Chargement différé des images / iframes | oui / oui | oui / oui | Activer |
| Images chargées immédiatement | 2 | 2 | Défaut |
| Chargement différé des images de fond | non | oui | À tester (WP Rocket : activé) |
| Aperçu léger des vidéos YouTube | non | oui | Activer si le site a des vidéos |
| Ajouter les dimensions manquantes des images | oui | oui | Activer |
| Dessiner les sections du bas au défilement | non | **oui** | **À tester désactivé** : WP Rocket ne l'avait pas ; une hauteur d'attente mal estimée peut déplacer la page (CLS 0,08 contre 0,03 le 25/11, cause non établie). |
| Format des tailles d'image créées par WordPress | original | original | Défaut ; WebP ou AVIF à tester sur un site de développement (ne concerne que les nouvelles images) |
| Images existantes en WebP (1.7.0) | non | — | **Activer si aucune extension d'images ne sert déjà le WebP** (audit « Serve images in next-gen formats ») ; vérifier le message « Vérifié » sous le réglage |
| Héberger les Google Fonts sur ce site / précharger / swap | non / oui / oui | oui / oui / oui | Activer si le site utilise Google Fonts. **Préchargement à comparer activé / désactivé sur mobile** : il supprime le changement de police au premier affichage (moins de CLS), mais peut retarder un peu le premier affichage (FCP) sur une connexion lente |
| Charger l'image principale en premier | oui | oui | Activer |

### Maintenance et mesures

| Réglage | Défaut | Prod 25/11 | Conseil pour les essais |
|---|---|---|---|
| Heartbeat : administration / éditeur / site public | ralenti / ralenti / coupé | idem | Défaut |
| Nettoyage automatique de la base | non | non | Défaut |
| Mesurer les Core Web Vitals des visiteurs | non | oui | Défaut ; petit script jamais retardé, à noter lors des comparaisons |

---

## 1.70.11

10 décembre 2026. Le changement de numéro vide tout le cache à l'installation.

Corrections d'un audit de sécurité de la 1.70.10 (aucun point de gravité moyenne ou plus).

### Ce qui change

- **Page des articles :** quand une page est choisie pour afficher les articles, les variantes de son adresse (`/blog-/`, `/blog~/`…) ne sont plus mises en cache. Un visiteur ne peut plus remplir le disque avec elles.
- **Mesures Core Web Vitals (si activées) :**
  - une même adresse IP ne fournit plus que 2 images principales par page sur 28 jours : il faut plusieurs visiteurs pour choisir l'image préchargée (en 1.70.10, une seule adresse y arrivait en deux jours) ;
  - sur un serveur qui présente les adresses IPv4 sous forme IPv6, chaque visiteur a de nouveau ses propres limites.
  - Le texte proposé pour la politique de confidentialité change encore : **le mettre à jour** s'il est repris.
- **Certificat HTTPS :** un certificat accepté une fois reste toujours vérifié. S'il est refusé ensuite (expiré, remplacé), le préchargement et les diagnostics s'arrêtent et l'état de l'installation le signale, au lieu de continuer sans vérification.
- **Apache :** les règles qui servent les pages compressées ne s'appliquent plus qu'aux copies de Celeris. Un fichier du même nom ailleurs dans le site est proposé au téléchargement, jamais affiché comme une page. Les règles sont réécrites automatiquement à la mise à jour.
- **Divers :** vidages sans effet si l'adresse du site n'est pas reconnue (au lieu de vider tout le dossier du cache) ; import WP Rocket plus robuste face à un fichier modifié.

### Nouveaux réglages

Aucun. Filtre `celeris_vitals_address_path_limit` : 2 par tranche de 28 jours (3 par jour en 1.70.10).

### Effet attendu sur les mesures

Aucun. Derrière un proxy qui ne transmet pas l'adresse des visiteurs, l'image préchargée n'est plus choisie à partir des mesures (une seule adresse vue) : régler le proxy, ou le filtre `celeris_vitals_address_path_limit` à 0.

---

## 1.70.10

10 décembre 2026. Le changement de numéro vide tout le cache à l'installation.

Corrections d'un audit de sécurité de la 1.70.9 (aucun point de gravité moyenne ou plus).

### Ce qui change

- **Mesures Core Web Vitals (si activées) :**
  - un envoi refusé parce que le quota du jour est atteint n'écrit plus rien en base ;
  - 30 mesures au plus par adresse IP et par tranche de 10 minutes (60 avant) : un seul poste ne peut plus remplir le quota du jour ;
  - au-delà de 3 mesures d'une même adresse pour une même page dans la journée, la mesure est gardée sans son image principale : un seul poste ne choisit plus l'image préchargée pour tous.
  - Le texte proposé pour la politique de confidentialité change : **le mettre à jour** dans la politique du site s'il est repris.
- **Préchargement :** sur un site dont le certificat HTTPS n'est pas vérifiable depuis le serveur (autosigné), la demande de lancement immédiat n'est plus envoyée. Le préchargement se poursuit par la tâche planifiée et l'écran d'administration.
- **Fichiers du cache et de la configuration :** le dossier `wp-content/celeris-cache-config/` reçoit un `.htaccess` qui en interdit l'accès sous Apache. Le témoin des en-têtes de sécurité est renommé et protégé comme les autres fichiers de travail.

### Nouveaux réglages

Aucun. Nouveau filtre : `celeris_vitals_address_path_limit` (3 par défaut, 0 : sans limite). Filtre `celeris_vitals_address_limit` : 30 par défaut.

### Effet attendu sur les mesures

Aucun. Derrière un proxy qui ne transmet pas l'adresse des visiteurs, toutes les visites semblent venir d'une même adresse : au plus 4 320 mesures par jour, et 3 images principales par page et par jour. L'image préchargée met alors plus de jours à être choisie.

---

## 1.70.9

10 décembre 2026. Le changement de numéro vide tout le cache à l'installation.

Dernier point retenu de l'audit de sécurité externe de la 1.70.4, et relecture des parcours cités par sa veille publique.

### Ce qui change

- **Certificat HTTPS vérifié pour les demandes du site à lui-même.** Le préchargement et les diagnostics demandent les pages du site, parfois avec une clé interne. Le certificat n'était pas vérifié, comme WordPress le fait par défaut. Celeris fait maintenant un essai, gardé un jour : si le certificat du site est accepté, il est vérifié à chaque demande. S'il est refusé (certificat local ou autosigné), rien ne change. Nouveau filtre `celeris_local_ssl_verify` pour imposer l'un ou l'autre. Au passage, le préchargement en parallèle échouait sur tout site en HTTPS quand le filtre de WordPress `https_local_ssl_verify` demandait la vérification : corrigé.
- **Vidage sous Windows :** une jonction placée dans le dossier du cache empêchait la suppression de son dossier. Elle est maintenant retirée, sans jamais toucher à ce vers quoi elle pointe.

### Nouveaux réglages

Aucun. Nouveau filtre : `celeris_local_ssl_verify`.

### Effet attendu sur les mesures

Aucun.

---

## 1.70.8

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Suite et fin des corrections de l'audit de sécurité externe de la 1.70.4 (points restants), plus une correction de la 1.70.7 sous nginx.

### Ce qui change

- **nginx : les extraits des pages et le bloc du cache navigateur fonctionnent de nouveau ensemble.** Depuis la 1.70.7, les deux plaçaient une directive `expires` dans `server { }` : avec les deux installés, nginx refusait la configuration (`"expires" directive is duplicate`). L'extrait des pages met désormais sa durée dans `location / { }`, sur la ligne qui suit `try_files`, avec les mêmes durées que le cache navigateur pour les fichiers statiques servis par cette location. **Sous nginx, avec « Servir les pages par nginx », recopier les deux extraits des pages** (le bloc `server` et les deux lignes de `location /`) : Celeris l'indique par un message jusqu'au prochain contrôle des règles nginx. Apache n'est pas concerné.
- **nginx, version mobile séparée : même choix que PHP et Apache.** Avec un en-tête `Sec-CH-UA-Mobile` de valeur inhabituelle, nginx se fiait au navigateur annoncé, alors que PHP et Apache servaient la version ordinateur. Les trois suivent maintenant la même règle. L'extrait propose aussi, en commentaire, la ligne qui envoie `Vary: User-Agent, Sec-CH-UA-Mobile` pour un proxy ou un CDN placé devant le site. Elle n'est pas active : sous nginx, elle ferait perdre les en-têtes du bloc `http` (HSTS…) si le bloc `server` n'a pas les siens.
- **nginx, images WebP : les en-têtes de sécurité sont gardés.** Le bloc WebP ajoute `Vary: Accept`, ce qui retirait à ces images les en-têtes posés ailleurs (HSTS…). Le contrôle des règles nginx relève maintenant sur l'accueil `Strict-Transport-Security`, `X-Content-Type-Options` et `Cross-Origin-Resource-Policy`, et le bloc les reprend. Si les images ne les reçoivent pas, le contrôle le signale : recopier alors le bloc.
- **Mesures Core Web Vitals : plafonds respectés même avec des envois simultanés.** Les limites (par adresse, par page et par jour) se lisaient puis s'écrivaient : plusieurs envois au même instant pouvaient les dépasser. Elles sont maintenant comptées en une seule opération. Essai avec 12 envois simultanés de 3 mesures pour une limite de 5 : avant, 12 mesures enregistrées et 36 acceptées par adresse ; après, 5 et 5.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun. Sous Apache (cas du site de production), seule la limite des mesures Core Web Vitals change.

---

## 1.70.7

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Suite des corrections de l'audit de sécurité externe de la 1.70.4.

### Ce qui change

- **nginx, cache navigateur : les règles d'accès du site sont de nouveau respectées.** Le bloc fourni par Celeris utilisait des `location ~* \.(css|js|jpg…)$`. nginx les fait passer avant une règle par préfixe comme `location /dossier-privé/ { deny all; }`, quel que soit l'ordre : les fichiers de ces dossiers étaient servis. Le nouveau bloc n'a plus de `location` : la durée est choisie par une variable (`set` / `if` / `expires $celeris_expires`). **Sous nginx, recopier le bloc du cache navigateur** (section Cache) : Celeris l'indique par un message jusqu'au prochain contrôle des règles nginx. Une directive `expires` déjà présente directement dans le bloc `server` du site est à retirer (nginx refuse deux `expires` au même niveau).
- **Page qui varie selon un en-tête inconnu : plus mise en cache.** Une page envoyée avec `Vary` sur un en-tête que Celeris ne prend pas en compte (pays, en-tête propre au site…) était enregistrée en une seule version, servie à tous. Elle n'est plus mise en cache (raison `vary-unknown` dans le diagnostic). Restent acceptés : `Accept-Encoding`, `Accept`, `Origin`, `Host`, `X-Forwarded-Proto`, ainsi que `User-Agent`, `Sec-CH-UA-Mobile` et `Cookie` (déjà traités à part). Nouveau filtre `celeris_cache_vary_allowed` pour autoriser un en-tête qui ne change pas la page.

### Nouveaux réglages

Aucun. Nouveau filtre : `celeris_cache_vary_allowed`.

### Effet attendu sur les mesures

Aucun sur la vitesse des fichiers statiques (mêmes durées). Une page qui envoie un `Vary` sur un en-tête inconnu n'est plus servie depuis le cache : à repérer dans le diagnostic (raison `vary-unknown`).

---

## 1.70.6

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Corrections tirées d'un audit de sécurité externe de la 1.70.4, après vérification de chaque constat dans le code.

### Ce qui change

- **Plusieurs politiques de sécurité du même nom sont toutes renvoyées.** Une page servie depuis le cache par PHP ne renvoyait que la dernière ligne quand le site en envoie plusieurs du même nom (deux `Content-Security-Policy`, par exemple) : une protection était perdue. Toutes sont renvoyées.
- **Une page dont un en-tête de sécurité ne peut pas être gardé n'est plus mise en cache** (en-tête de plus de 8 Ko, plus de 10 lignes, fichier impossible à écrire) : elle était enregistrée et servie ensuite sans cette protection. Nouvelle raison affichée par le diagnostic.
- **Vidage pendant l'enregistrement d'une page** : la version compressée est écrite avant la page et retirée avec elle. Une version compressée restée seule pouvait être servie par Apache quelques instants après un vidage.
- **Feuilles de style avec empreinte d'intégrité (SRI)** : plus chargées en différé ni réécrites (Google Fonts). La copie de secours pour les navigateurs sans JavaScript perdait l'empreinte ; une police Google réécrite aurait été bloquée.
- **Lancement du préchargement** : la clé n'est plus acceptée dans l'adresse (seulement dans le corps de la demande, comme l'envoie Celeris), et la demande ne suit jamais de redirection.
- **Pages servies par Apache, version mobile séparée** : en-tête `Vary` complété (`Sec-CH-UA-Mobile`), comme pour les pages servies par PHP, pour les proxys et CDN.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur la vitesse. Une page qui envoie un en-tête de sécurité très long ou plus de 10 en-têtes de sécurité n'est plus mise en cache (cas rare, visible dans le diagnostic).

---

## 1.70.5

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Avec « Servir les pages par Apache », les en-têtes de sécurité restent envoyés, sans passer par PHP.** Les en-têtes de sécurité qu'envoie le site (Content-Security-Policy, X-Frame-Options, Permissions-Policy…) étaient perdus quand Apache servait la copie en cache, d'où la ligne rouge de la section Installation. La seule solution intégrée était « Garder les en-têtes de sécurité avec Apache ou nginx », qui fait servir ces pages par PHP : mesuré sur un site en production, environ 150 ms de plus sur l'accueil. Celeris écrit maintenant, à côté de chaque copie en cache, un petit fichier `.htaccess` qui fait envoyer par Apache les mêmes en-têtes, page par page (une page enfant ne reçoit pas ceux de son parent).
- Un vidage complet du cache relance le contrôle des en-têtes de la section Installation (il était gardé 10 minutes).
- Textes : le réglage « Garder les en-têtes de sécurité avec Apache ou nginx » sert maintenant à nginx, ou à Apache s'il ne lit pas les fichiers `.htaccess` du dossier du cache ; son coût est indiqué (100 ms ou plus par page selon l'hébergeur). Les lignes `Header always set` proposées recopient aussi les valeurs qui contiennent `%`.

### Nouveaux réglages

Aucun. Conseillé pour les essais : « Garder les en-têtes de sécurité avec Apache ou nginx » **désactivé** sous Apache.

### Effet attendu sur les mesures

Aucun sur la vitesse par rapport à un site où ce réglage est désactivé (les pages restent servies par Apache). Par rapport à un site où il était activé : le temps de réponse de l'accueil revient à celui d'Apache. La ligne rouge des en-têtes de sécurité passe au vert après le vidage du cache et l'enregistrement des pages, si le serveur lit les fichiers `.htaccess` du dossier du cache.

---

## 1.70.4

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Corrections d'un audit de non-régression des versions 1.69.0 à 1.70.3 : aucune faille trouvée, mais des régressions introduites par ces versions.

### Ce qui change

- **Une balise mal écrite ne fait plus perdre toutes les optimisations de la page.** Un guillemet en trop dans une balise (`title="a" b"`), sur une page de quelques centaines de Ko, faisait échouer l'analyse depuis la 1.69.0 : la page était servie sans aucune optimisation (ni scripts retardés, ni CSS réduit). Corrigé, et une étape qui échoue garde maintenant la page telle qu'elle était avant elle, au lieu de tout annuler.
- **Le script de retardement n'est plus jamais placé avant le `<!DOCTYPE>`** (page en mode de compatibilité, mise en page modifiée), quand la fin de l'en-tête ne pouvait pas être trouvée (très gros style, script mal fermé).
- **Plus de requêtes du site vers lui-même quand le `.htaccess` ne change pas** (régression de la 1.70.1 avec « Servir les pages par Apache » : jusqu'à 2 requêtes, et parfois l'attente d'un visiteur, à chaque activation d'extension ou modification d'une option). Une seule requête lente ne coupe plus le service par Apache pour la journée.
- **Page de réglages plus rapide** : le contrôle des en-têtes de sécurité est fait juste après l'affichage, pas pendant ; délai plus court ; sauté si le site ne peut pas se joindre lui-même. Les lignes proposées ne recopient plus une valeur que le serveur interpréterait (`$` sous nginx, `%` sous Apache).
- Mesures des visiteurs : une adresse IPv6 compte pour tout son bloc /64 ; regroupement des formes d'une même adresse de page complété (adresses accentuées).
- Désinstallation : un dossier d'images illisible n'interrompt plus la fin du nettoyage.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur un site dont les balises sont bien écrites. Sur une page qui contient une balise mal écrite : retour des optimisations perdues depuis la 1.69.0.

---

## 1.70.3

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Suite de l'audit de sécurité de la 1.68.0 (constat F-04). Ne concerne que la mesure des Core Web Vitals chez les visiteurs (désactivée par défaut).

### Ce qui change

- **Une même page compte une seule fois**, quelle que soit la forme de son adresse (`/page/`, `/page`, `//page/`) : le quota de 500 mesures par page et par jour ne se contourne plus, et le rapport ne sépare plus ces formes. Les mesures déjà enregistrées sont regroupées à la mise à jour.
- **60 mesures au plus par adresse IP et par tranche de 10 minutes** : un seul poste ne peut plus remplir le quota du jour (5 000 mesures), ni imposer à une page son image principale. L'adresse IP n'est pas enregistrée : seule une empreinte irréversible sert de compteur, effacée au bout de 10 minutes. Le texte proposé pour la politique de confidentialité le mentionne : **le mettre à jour** dans la politique du site si elle reprend ce texte.
- Derrière un proxy qui ne transmet pas l'adresse des visiteurs, toutes les visites semblent venir d'une même adresse : 60 mesures par 10 minutes font environ 8 600 par jour, plus que le quota du jour, la limite ne coupe donc qu'un pic. Réglable par le filtre `celeris_vitals_address_limit` (0 : sans limite).

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur GTmetrix ou Lighthouse. Rapport des Core Web Vitals : pages regroupées sous une seule ligne quand des formes différentes de leur adresse avaient été mesurées.

---

## 1.70.2

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Suite de l'audit de sécurité de la 1.68.0 (constat F-10).

### Ce qui change

- **Assistant de compatibilité** : la mise en garde au-dessus du bouton « Analyser » précise que les scripts des pages analysées s'exécutent avec la session de l'administrateur, comme lors d'une visite du site en étant connecté, et qu'un script malveillant pourrait agir sur le site en son nom. Ne lancer l'assistant que sur un site dont on connaît et juge fiables les scripts et les services tiers. Rien ne change dans l'analyse.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.70.1

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Suite de l'audit de sécurité de la 1.68.0 (constat F-06).

### Ce qui change

- **Site qui ne peut pas s'appeler lui-même** (pare-feu, DNS interne, conteneur) : le garde-fou du `.htaccess`, qui vérifie l'accueil après l'écriture des règles, ne pouvait rien voir et laissait le site en erreur si l'hébergeur refusait une règle. Désormais :
  - les règles de « Servir les pages par Apache » ne sont **pas écrites** : les pages restent servies par PHP, et un message dans l'administration explique quoi faire ;
  - les règles du cache navigateur et des images WebP sont écrites comme avant, avec un message demandant de vérifier que le site s'affiche ;
  - nouvel essai à l'enregistrement des réglages, ou après un jour.
- Aucun changement sur un site qui se joint normalement, ce qui est le cas courant.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun, sauf sur un site injoignable depuis lui-même avec « Servir les pages par Apache » activé : temps de réponse un peu plus long (pages servies par PHP), jusqu'à ce que le serveur puisse joindre le site.

---

## 1.70.0

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Suite de l'audit de sécurité de la 1.68.0 (constats F-03, F-05, F-11).

### Ce qui change

- **Paramètres de suivi** (`utm_source`, `gclid`… : liste « Paramètres ignorés ») : une visite qui arrive avec l'un d'eux et une valeur reçoit toujours la copie en cache si elle existe ; si la page n'est pas encore en cache, elle est générée mais **plus enregistrée**. Avant, elle l'était sauf si la valeur se retrouvait telle quelle dans la page : un thème ou une extension qui la recopiait transformée pouvait la faire servir à tous. Le préchargement et les visites sans paramètre remplissent le cache comme avant.
- **Scripts retardés** : chaque page générée porte un jeton tiré au hasard, et seuls les scripts retardés qui le portent sont exécutés au premier geste. Un texte injecté dans une page par une faille d'une autre extension, en imitant un script retardé, reste inerte.
- **Assistant de compatibilité** : l'adresse d'analyse ne suffit plus, un cookie posé dans le navigateur de l'administrateur au début de l'analyse est aussi exigé. Une analyse abandonnée cesse d'être valable après 15 minutes sans page analysée (2 heures au plus pour une analyse).

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun : les mesures se font sans paramètre de suivi, après le préchargement.

---

## 1.69.2

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Vider le cache ne fait plus disparaître la ligne « En-têtes de sécurité absents »** sans que rien soit réglé. Avant, la croix rouge partait au vidage et revenait plus tard. Celeris contrôle maintenant directement une page du site (celle notée par le moteur, sinon l'accueil) : générée par PHP, puis servie par Apache ou nginx.
- **La marche à suivre est affichée sous la ligne** : activer « Garder les en-têtes de sécurité avec Apache ou nginx » (section Cache), ou ajouter au `.htaccess` (hors du bloc Celeris) les lignes `Header always set …` affichées, avec les valeurs relevées sur le site (sous nginx : lignes `add_header … always;` du bloc `server`). Vérifier les valeurs avant de les recopier : une valeur qui change à chaque page (nonce d'une politique de sécurité du contenu) ne peut pas l'être.
- Contrôle refait au plus toutes les 10 minutes : après l'ajout des lignes, la ligne passe au vert dans ce délai.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.69.1

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Ligne « En-têtes de sécurité absents des pages servies par Apache ou nginx »** (tableau de bord, Installation) : elle **nomme les en-têtes concernés** (`x-frame-options`, `content-security-policy`…) et, au survol, jusqu'à 5 pages concernées.
- Celeris **vérifie** sur une de ces pages, servie par Apache ou nginx, si les en-têtes sont présents : s'ils sont déjà déclarés dans le `.htaccess` ou la configuration du serveur, la ligne passe au vert (« En-têtes de sécurité envoyés aussi par le serveur »). Contrôle refait au plus une fois par heure.
- Après la mise à jour (cache vidé), la ligne réapparaît quand une page qui envoie ces en-têtes est de nouveau enregistrée.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.69.0

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Corrections d'un audit de sécurité indépendant : aucun réglage à changer.

### Ce qui change

- **Variantes d'adresse des archives** (`/category/nom-/`, `/category/nom~~/`…) : WordPress affiche la même archive, mais Celeris n'en garde plus de copie, comme pour les articles et les pages. Un visiteur ne peut plus remplir le disque, ni lire sur une variante un article déjà retiré.
- **nginx, blocs « cache navigateur » et « images WebP »** : consigne de placement après les règles qui interdisent l'accès à un dossier, et règle WebP limitée aux dossiers que Celeris convertit. Sous nginx, **recopier les deux blocs** (écran Outils) : Celeris signale que les règles en place sont anciennes.
- **Apache, « Servir les pages par Apache »** : refusé si le chemin du site contient `%` ou `$` (pages servies par PHP, comme avant), et le garde-fou revient aussi en arrière si l'accueil passe de « trouvé » à « introuvable ».
- **Garde-fou du `.htaccess`** : si l'hébergeur refuse les règles, il désactive le réglage en cause (service par Apache, puis images WebP, puis cache navigateur) au lieu de toujours viser le service par Apache.
- **Désinstallation** : les copies WebP des images sont supprimées.
- Petites protections du HTML : les scripts et styles ajoutés par Celeris vont avant la vraie fin de l'en-tête de la page, et une valeur d'attribut contenant `>` ne coupe plus une balise remplacée.
- Fichiers `index.php` des dossiers et `.htaccess` créés avec des droits fixés ; un `.htaccess` en lien symbolique reste un lien.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.68.0

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Interrupteurs des recettes dans le bon sens** (section Compatibilité, recette du site et services) : **activé = recette appliquée**. Après l'assistant de compatibilité, on enregistre la recette du site, puis on **active** son interrupteur pour l'appliquer.
- **Attention à la lecture de l'écran après la mise à jour** : les interrupteurs des recettes s'affichent à l'inverse d'avant. Rien n'a changé sur le site : une recette qui n'était pas appliquée apparaît maintenant **désactivée**, une recette appliquée apparaît **activée**.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun : aucune recette n'est appliquée ou retirée par la mise à jour.

---

## 1.67.1

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Contrôle juste après une mise à jour de Celeris** : si la page des réglages était restée ouverte pendant la mise à jour, « Vérifier les règles nginx » affichait à tort « Le cache est désactivé ou pas installé ». La mise à jour est maintenant terminée avant le contrôle, qui donne le bon résultat.
- **Réglages pas encore enregistrés** : les boutons de vérification (règles nginx, cache navigateur) demandent d'enregistrer d'abord, au lieu de contrôler l'ancien état (par exemple « Interrupteur désactivé » alors qu'il apparaît activé à l'écran).

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.67.0

10 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Fichiers internes du cache protégés sans règle du serveur.** Les fichiers que Celeris range à côté des pages en cache, pour son seul usage (en-têtes de sécurité, jetons des formulaires, pages « à ne pas indexer »), ont maintenant un nom en `.php`. Demandés par leur adresse, ils ne renvoient plus rien, même sous nginx sans les règles de Celeris. Avant, seules les règles du serveur les protégeaient : sans elles, une page « à ne pas indexer » pouvait être ouverte directement, sans son en-tête `noindex`.
- Les règles nginx ne changent pas : rien à recopier, rien à recharger. Le bloc du `.htaccess` (Apache) est mis à jour automatiquement.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun : les pages servies aux visiteurs sont les mêmes.

---

## 1.66.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

Corrections issues d'un audit de sécurité indépendant de la 1.65.0.

### Ce qui change

- **Sites sous nginx : recopier les règles nginx** (section Cache), puis recharger nginx. Celles des versions 1.58.0 à 1.65.0 pouvaient masquer les en-têtes de sécurité posés plus haut dans la configuration de nginx (HSTS, CSP…). Un message de l'administration le rappelle ; il disparaît après « Vérifier les règles nginx ».
- `wp-config.php` : la ligne `WP_CACHE` est toujours placée après `declare(strict_types=1)`, même précédé d'une ligne vide ou d'un commentaire. Avant, le site pouvait tomber en erreur fatale à l'activation.
- Les variantes de l'adresse d'un article (`/article!/`, `/article-/`, `/article~/`), affichées par WordPress comme l'article lui-même, ne sont plus mises en cache.
- Apache : le cache navigateur n'est plus désactivé à tort quand l'accueil répond déjà en erreur (site en maintenance, accès filtré par adresse IP).
- Bannière de consentement : elle n'est plus déplacée dans un commentaire HTML ou une chaîne JavaScript de la page.
- Retarder les scripts : seuls les scripts du site sont préchargés au premier geste. Les scripts d'autres domaines (statistiques, publicité) ne sont plus contactés avant leur exécution, donc pas avant le choix de consentement du visiteur.
- Mesures des visiteurs : les archives (catégories, boutique) non mises en cache sont maintenant mesurées.
- Corrections plus discrètes : vidage complet d'un Éditeur plus rapide, désactivation groupée d'extensions, nettoyage des métadonnées orphelines, attributs « ne pas optimiser » respectés partout.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur un site ordinaire. Avec « Retarder les scripts » et des scripts d'autres domaines, ceux-ci se chargent un par un au premier geste au lieu d'être demandés tous ensemble : effet possible, à vérifier, sur le délai de ces scripts seulement (pas sur le premier affichage).

---

## 1.65.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Sans cache séparé pour les mobiles : une page que le thème adapte aux mobiles (`wp_is_mobile()`) n'est plus enregistrée depuis une visite mobile, pour ne pas montrer la version mobile aux ordinateurs.
- Le préchargement se présente comme un navigateur ordinaire, avec son marqueur. Les pages préchargées sont celles que voient les visiteurs.
- Avec « Servir les pages par Apache / nginx » : l'état de l'installation signale les pages dont les en-têtes de sécurité envoyés par WordPress seraient perdus.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun en général. Sur un site dont le thème interroge `wp_is_mobile()` sans cache mobile séparé, moins de pages sont enregistrées par les visites mobiles : gardez le préchargement actif.

---

## 1.64.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Documentation seulement : une note du README explique quels traitements ne sont pas compatibles avec une politique de sécurité du contenu (CSP) stricte, et comment faire.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.63.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Sur les serveurs où PHP accepte `;` comme séparateur de paramètres, les adresses qui en contiennent ne sont plus mises en cache.
- Les pages qui déclarent une politique de sécurité à jeton unique dans une balise `<meta>` ne sont plus mises en cache.
- Le diagnostic d'une adresse ne dépasse plus 40 secondes.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.62.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Nettoyage de la base : les révisions des contenus d'une extension désactivée ou d'un type protégé (commandes…) ne sont plus supprimées.
- La recherche d'autres outils de cache reste rapide même avec un très gros dossier `wp-content/cache/`.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.61.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- « Arrêter » le préchargement laisse finir proprement le lot en cours ; aucun second lot ne démarre en parallèle.
- L'aperçu de l'import WP Rocket indique que son nettoyage automatique de la base n'est pas repris.
- Petites corrections de robustesse dans l'administration.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.60.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change (serveurs nginx seulement)

- Un message s'affiche dans l'administration quand les règles nginx des pages en cache ou des images WebP manquent ou datent d'avant la 1.58.0. Il indique quoi recopier et disparaît quand les règles sont à jour.
- Le bouton « Vérifier les règles nginx » vérifie aussi les images WebP et met le message à jour aussitôt. Un contrôle automatique passe aussi toutes les 6 heures.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.59.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Mesure des visiteurs : les envois pour des pages qui n'existent pas sont ignorés, et une page seule ne peut plus remplir le quota du jour.
- Préchargement des liens :
  - plus d'exclusions du cache s'appliquent aussi au préchargement ;
  - celles qui ne peuvent pas s'y appliquer sont nommées dans la section, pour les ajouter à la main.

### Nouveaux réglages

Aucun. Nouveau filtre `celeris_vitals_path_daily_limit` (500 par défaut).

### Effet attendu sur les mesures

Aucun.

---

## 1.58.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change (serveurs nginx seulement)

- Les règles nginx affichées par Celeris changent. Sur un site déjà configuré, il faut les remplacer dans la configuration du serveur, puis recharger nginx.
- Avec les copies WebP, nginx envoyait toujours le JPEG. Il envoie maintenant le WebP aux navigateurs qui l'acceptent.
- Les en-têtes de sécurité du serveur (HSTS…) sont gardés sur les images.
- Les pages servies directement par nginx reçoivent les mêmes en-têtes de cache que celles servies par PHP.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Sur nginx avec « Images existantes en WebP » actif : images plus légères. Non mesuré.

---

## 1.57.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Si le serveur refuse les règles du cache navigateur écrites dans `.htaccess` (erreur 500), Celeris remet aussitôt l'ancien fichier, désactive « Cache navigateur » et l'explique dans l'administration. Jusqu'ici, seul le service des pages par Apache était protégé ainsi.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.56.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Après un changement de domaine fait hors du réglage de WordPress (constante, migration, copie), les pages de l'ancien domaine sont supprimées par le nettoyage horaire.
- Les clés internes de Celeris sont renouvelées automatiquement chaque semaine.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.55.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

Trois traitements de l'optimiseur sont rendus plus sûrs face à du code HTML inhabituel du thème ou d'une extension :

- « Images de fond différées » ;
- « Différer les scripts » pour le code jQuery écrit dans la page ;
- « Polices d'icônes ».

Le résultat est inchangé sur les pages ordinaires.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.54.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Tableau de bord : deux nouveaux signalements, seulement quand ils s'appliquent :
  - serveur dont OPcache empêche Celeris de prendre en compte les réglages enregistrés avant un redémarrage de PHP ;
  - boutique WooCommerce en « Géolocaliser » sans prise en charge du cache, qui montrerait à tous les prix du premier visiteur.
- Bannière de consentement non reconnue : ajouter ses scripts dans « Scripts jamais retardés » et aussi dans « Scripts à ne pas différer » si « Différer les scripts » est actif.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.53.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Assistant de compatibilité : les protections de sécurité du site restent toutes actives pendant l'analyse, et une adresse tapée en `http://` est analysée en `https://` sur un site en HTTPS.
- Import d'un fichier de réglages : les valeurs refusées sont nommées dans le message, et un fichier venu d'un autre serveur n'active plus « Servir les pages par Apache / nginx » s'il ne convient pas au serveur.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.52.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

Pour les sites qui mesurent les performances chez les visiteurs (réglage désactivé par défaut) :

- de fausses mesures ne peuvent plus faire précharger par tous une image citée seulement dans un texte de la page ;
- les recherches et les pages introuvables ne sont plus mesurées (leur adresse peut contenir ce que le visiteur a tapé).

Pour tous les sites : la présence de Celeris n'apparaît plus dans la liste publique de l'API de WordPress.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.51.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Apache : le bloc de Celeris est toujours placé juste avant celui de WordPress dans le `.htaccess`, y compris dans un fichier enregistré avec des fins de ligne Windows.
- Après un problème détecté par le garde-fou du `.htaccess`, Celeris ne réessaie plus à chaque page de l'administration.
- `wp-config.php` : l'activation de Celeris ne peut plus casser un fichier qui commence par `declare(strict_types=1);`.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.50.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Une page retirée (brouillon, privée, corbeille) disparaît du cache tout de suite, même juste après un autre vidage.
- La désactivation de Celeris ne laisse plus de fichiers ni de règles derrière elle.
- Un Auteur qui modifie sans cesse un élément commun (bloc réutilisable) ne vide plus tout le cache qu'une fois toutes les 30 minutes au plus.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.49.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Les fichiers techniques du cache (en-têtes enregistrés, pages réservées à PHP) ne sont plus lisibles directement par une adresse du site.
- **nginx :** recopier le bloc à placer dans `server { }` (écran Cache, « Servir les pages par nginx ») dans la configuration du serveur, puis recharger nginx. Sans cela, rien ne change sur nginx. Rien à faire avec Apache : le `.htaccess` est mis à jour à l'enregistrement des réglages.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.48.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Une adresse modifiée à la main (points ou espaces à la fin, majuscules) n'est plus enregistrée comme une page à part : seule l'adresse réelle est mise en cache. Empêche de remplir le disque du serveur avec des adresses inventées.
- Contrôle renforcé des paramètres de suivi (`utm_source`…) recopiés dans la page, des jetons de sécurité propres à un visiteur et du cookie des contenus protégés par mot de passe : dans ces cas, la page n'est pas mise en cache.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun pour les adresses réelles des pages.

---

## 1.47.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- « Servir les images en WebP » : un utilisateur qui peut envoyer des fichiers (Auteur) ne peut plus, par un nom de fichier particulier, faire passer son image pour la copie WebP de l'image d'un autre. Aucun changement pour les noms de fichiers ordinaires.
- La désinstallation retire aussi la tâche planifiée des copies WebP.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.46.1

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Correction : une seule visite d'une adresse particulière (`/wp-activate.php/`, avec Apache) pouvait désactiver tout le cache du site jusqu'au prochain enregistrement des réglages. Ce n'est plus possible.
- Si le cache avait été coupé de cette façon, il se rétablit tout seul à la prochaine visite d'un administrateur dans l'administration.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun en temps normal. Sur un site touché par ce défaut, les pages sont de nouveau servies depuis le cache.

---

## 1.46.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

Deux réglages facultatifs dans la section Cache, pour les sites qui en ont besoin.

### Nouveaux réglages

- **Mettre en cache seulement les pages générées sans cookie** (désactivé) : **Défaut** ; à activer si le site affiche un contenu différent selon un cookie que Celeris ne connaît pas (bannière de consentement affichée par le serveur, choix de devise ou de langue mémorisé par cookie). Garder le préchargement actif.
- **Garder les en-têtes de sécurité avec Apache ou nginx** (désactivé) : **Défaut** ; à activer si « Servir les pages par Apache / nginx » est actif et qu'une extension de sécurité pose des en-têtes (CSP, interdiction des cadres) qui ne sont pas déclarés dans la configuration du serveur.

### Effet attendu sur les mesures

Aucun avec les réglages par défaut. Activé, le second rend la réponse du serveur un peu plus lente pour les pages concernées (servies par PHP au lieu d'Apache ou nginx) ; le premier peut réduire la part des pages servies depuis le cache si le préchargement est coupé.

---

## 1.45.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- « Différer les scripts » : l'outil de consentement aux cookies n'est plus jamais différé ; aucune mesure d'audience ne peut partir avant lui.
- Retardement des scripts : un clic sur la bannière de consentement est pris en compte immédiatement, sans attendre le chargement des autres scripts.
- Assistant de compatibilité : la politique de sécurité du site reste active pendant l'analyse.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.44.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Intégration des petites feuilles de style : un texte de la page ne peut plus jamais être pris pour une feuille à remplacer. Durcissement, sans effet visible.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.43.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Apache : le bloc de Celeris est placé juste avant celui de WordPress dans le fichier .htaccess. Les restrictions d'accès du site (par adresse, par IP, maintenance) placées avant s'appliquent désormais aussi aux pages en cache. Le fichier est réécrit automatiquement à la mise à jour.
- Une extension Celeris désactivée sans passer par l'écran des extensions (dossier renommé puis remis) ne sert plus de pages figées.
- Les images JPEG en majuscules servies en WebP indiquent aux CDN qu'elles varient selon le navigateur.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.42.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Les clés de Celeris ne sont plus jamais envoyées ailleurs qu'au site lui-même, ni en clair vers un site en https.
- Les dossiers du cache ne peuvent plus être listés depuis le navigateur, quel que soit le serveur.
- Une extension qui provoque une erreur pendant la mise en cache ne fait plus afficher une page blanche : la page s'affiche, simplement sans être mise en cache.
- Le nettoyage horaire ne s'arrête plus quand il croise un vidage du cache.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.41.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Quand des modifications d'éléments communs (blocs réutilisables, modèles…) faites par des rédacteurs s'enchaînent, le cache n'est plus vidé qu'une fois toutes les 5 minutes, au lieu de toutes les 30 secondes. Un vidage isolé reste immédiat, et ceux demandés par un administrateur aussi.
- Une étiquette créée depuis un formulaire public ne vide plus le cache.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun ; sur un site très actif, plus de pages servies depuis le cache.

---

## 1.40.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- L'administration de Celeris reste réservée aux administrateurs, même si une extension tente d'élargir son accès.
- Import d'un export WP Rocket : le nettoyage automatique de la base n'est plus repris.
- `wp-config.php` n'est jamais modifié s'il est protégé en écriture, ni sur un site qui interdit les modifications de fichiers (`DISALLOW_FILE_MODS`) : la ligne à ajouter est alors indiquée.
- Recette du site : les mots-clés trop larges sont refusés.
- Les contenus de certains types d'extension (consultables sans être « publics ») sont vidés à leur modification.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.39.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- « Charger en priorité l'image principale » : seule une image réellement affichée par la page (image, fond, galerie) et présente sur le serveur peut être préchargée. Une adresse seulement citée (lien, partage sur les réseaux, commentaire) ne compte plus, ce qui retire tout effet à de fausses mesures envoyées par un tiers.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur un site ordinaire.

---

## 1.38.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Plusieurs cas où la page d'un visiteur pouvait être servie à tous sont refusés :
  - page qui reprend un paramètre de suivi de l'adresse (utm_source…) ;
  - page qui contient un jeton de sécurité propre à un visiteur (session d'une boutique) ;
  - page qui varie selon les cookies, générée pour un visiteur qui en porte, ou selon l'appareil pour un mobile (sans version mobile séparée) ;
  - page marquée « no-cache » à l'ancienne (`Pragma`).
- Ces pages restent mises en cache lors d'une visite ordinaire ; le Diagnostic explique chaque refus.
- Non traité : une page personnalisée par un cookie qu'elle n'annonce pas (`Vary`) reste enregistrée ; n'enregistrer que les pages générées sans cookie demanderait un réglage, à décider.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur un site ordinaire.

---

## 1.37.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- « Envoyer en WebP les images JPEG existantes » : un rédacteur ne peut plus remplacer l'image d'un autre en envoyant un fichier nommé comme une copie WebP (« photo.jpg.webp ») ; un tel fichier est renommé à l'envoi.
- Une image remplacée sous le même nom voit sa copie WebP refaite (au plus tard le lendemain), au lieu de garder l'ancienne.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.36.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- « Afficher les en-têtes de diagnostic » est désactivé par défaut pour les nouvelles installations. La section Diagnostic fonctionne sans lui : elle obtient ces en-têtes avec une clé propre au site. **Conseil pour les sites existants : désactiver ce réglage**, qui montre à tous les visiteurs certains réglages du cache.
- Le préchargement ne peut plus être imité par un visiteur (qui pouvait faire supprimer des copies expirées), et la vérification des règles nginx ne permet plus de reconnaître Celeris de l'extérieur.
- Cache navigateur Apache : les fichiers d'un site protégé par un mot de passe du serveur ne sont plus gardés par les caches partagés.
- La désinstallation supprime toutes les données temporaires de Celeris.

### Nouveaux réglages

- **Afficher les en-têtes de diagnostic** : désactivé par défaut (avant : activé). **Défaut**, l'activer seulement pendant une vérification depuis le navigateur.

### Effet attendu sur les mesures

Aucun.

---

## 1.35.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

Série de durcissements sans effet visible pour les visiteurs :

- l'API de Celeris n'apparaît plus dans la liste publique des routes du site ;
- « Réparer l'installation » ne modifie aucun fichier sur un site qui interdit les modifications de fichiers ;
- la détection des autres outils de cache ne ralentit plus chaque écran d'administration ;
- les pages panier, commande et compte de WooCommerce restent exclues même quand leur adresse contient des accents ;
- une extension défaillante ne peut plus provoquer d'erreur fatale à travers les réglages de Heartbeat ou des tâches planifiées ;
- la liste des pages en cache vide toujours la bonne page, même avec des caractères spéciaux dans l'adresse.

### Nouveaux réglages

Aucun. Pour les développeurs : filtre `celeris_capability` (capacité exigée pour administrer Celeris).

### Effet attendu sur les mesures

Aucun.

---

## 1.34.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Une mise à jour de Celeris interrompue (copie par FTP coupée, fichier abîmé) ne rend plus le site inaccessible : WordPress affiche les pages normalement, sans le cache.
- Réécriture de `wp-config.php` encore plus prudente : jamais d'écriture partielle, un fichier en lien symbolique reste un lien, le fichier temporaire n'est jamais lisible depuis le navigateur.
- Plusieurs cas rares où une page propre à un visiteur pouvait être mise en cache sont refusés (session PHP fermée tôt, nom de cookie de connexion personnalisé, page qui redirige après quelques secondes, fichier à télécharger).
- Le vidage d'une adresse contenant des crochets ne vide plus d'autres pages.
- Assistant de compatibilité : un avertissement rappelle que les scripts des services tiers du site s'exécutent dans l'écran d'administration pendant l'analyse.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.33.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Site protégé par un mot de passe du serveur (préproduction, espace réservé) : les pages ne sont plus mises en cache ni servies depuis le cache, même par Apache ou nginx.
- Pages qui demandent à ne pas être gardées (`nocache_headers()` sur les WordPress antérieurs à la 6.8, en-tête `Vary: *`) : plus jamais mises en cache ; le Diagnostic l'explique.
- « Paramètres ignorés » et « Cookies refusés » : les noms avec un point ou des crochets sont maintenant pris en compte comme PHP les lit.
- **À faire sous nginx** : recopier les extraits de la section Cache (nouvelle ligne pour l'authentification), puis recharger nginx.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur un site ordinaire.

---

## 1.32.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Pages servies par Apache ou nginx sans PHP :
  - plus jamais servies si le dossier de l'extension a été supprimé sans la désactiver ;
  - plus jamais servies pour l'ancien domaine d'un site qui a changé d'adresse ;
  - Apache sans le module mod_headers : seule la version non compressée est servie (la version compressée arrivait illisible) ;
  - nginx : le préchargement régénère les pages expirées au lieu de les recevoir.
- Une page exclue du cache l'est sous ses deux formes, avec et sans « / » final.
- Images WebP : une copie n'est plus envoyée quand l'image JPEG d'origine a été supprimée.
- Changement d'adresse du site : les copies de l'ancien domaine sont supprimées.
- **À faire sous nginx** : recopier les extraits de la section Cache dans la configuration du serveur, puis recharger nginx. Les extraits déjà en place continuent de fonctionner, sans ces nouvelles protections. Sous Apache, le fichier .htaccess est mis à jour automatiquement.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.31.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Nettoyage de la base :
  - un commentaire marqué comme indésirable n'est supprimé que 15 jours après son marquage, même s'il est ancien ;
  - un contenu ou un commentaire placé dans la corbeille sans date (import, autre outil) n'est plus supprimé tout de suite ;
  - l'optimisation des tables ne touche plus les tables d'un autre site WordPress installé dans la même base.
- Import d'un fichier de réglages Celeris : le nettoyage automatique de la base n'est plus repris du fichier (il se règle dans la section Base de données, avec sa confirmation). Les autres réglages sont importés comme avant.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.30.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- « Remplacer les vidéos YouTube par un aperçu » : une page au code HTML abîmé (zones de texte non fermées) n'occupe plus le serveur pendant de longues secondes.
- « Retirer le CSS inutilisé » : sur une page trop lourde pour être analysée, les feuilles de style sont gardées entières au lieu d'être presque vidées.
- Une réponse de plus de 8 Mo (fichier téléchargé par PHP, page démesurée) n'est plus gardée en entier en mémoire, et n'est pas mise en cache.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur une page normale.

---

## 1.29.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Polices Google hébergées sur le site : les fichiers enregistrés portent toujours une extension de police ; aucun nom ne peut ressembler à un script ou à un fichier de configuration du serveur. Téléchargements limités en taille et en nombre, sans redirection. Les polices déjà hébergées sous un nom inhabituel sont téléchargées une nouvelle fois.
- Seules les polices hébergées par Celeris sur le site sont préchargées.
- Polices d'icônes : seules les feuilles de style sont lues, et une règle douteuse n'est jamais recopiée dans la page.
- Minification CSS : les adresses écrites avec des échappements CSS sont décodées correctement.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.28.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Les vidages complets du cache déclenchés automatiquement (étiquettes, blocs réutilisables, commentaires, imports…) sont espacés d'au moins 30 secondes : plusieurs demandes rapprochées n'en font plus qu'un. Avant, un rédacteur pouvait vider tout le cache autant de fois qu'il le voulait, et relancer chaque fois le préchargement de tout le site.
- Une étiquette ajoutée par un Contributeur à son brouillon ne vide plus le cache ; une catégorie ou une étiquette modifiée par un éditeur ou un administrateur le vide toujours.
- Les vidages demandés par un administrateur (bouton « Vider le cache », enregistrement des réglages) restent immédiats.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun. Sur un site très actif, moins de vidages complets, donc plus de pages servies depuis le cache.

---

## 1.27.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Fichier `.htaccess` (serveurs Apache et LiteSpeed) :
  - un bloc Celeris abîmé (début sans fin) n'entraîne plus jamais l'effacement du reste du fichier : il est laissé tel quel ;
  - le fichier est remplacé d'un coup, jamais lu à moitié écrit par le serveur ;
  - un fichier qui commence par une marque UTF-8 (BOM) n'est plus rendu invalide ;
  - après l'activation de « Servir les pages en cache par Apache », le contrôle détecte aussi une interdiction d'accès (403), et pas seulement une erreur 500 ; il passe par les règles comme un visiteur.
- Le dossier du cache ne peut plus être listé par le navigateur sur les serveurs qui affichent le contenu des dossiers.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.26.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Les protections envoyées par WordPress, le thème ou une extension de sécurité (interdiction d'afficher le site dans un cadre, politique de sécurité du contenu, HTTPS obligatoire…) sont maintenant renvoyées avec les pages en cache servies par PHP. Avant, seule la première visite d'une page les recevait.
- Une page qui utilise une politique de sécurité à jeton unique n'est plus mise en cache (le même jeton aurait été donné à tous les visiteurs) ; le Diagnostic l'explique.
- Avec « Servir les pages en cache par Apache / nginx, sans PHP », ces protections ne peuvent pas être renvoyées par Celeris : la description du réglage invite à les déclarer dans la configuration du serveur.
- Version mobile séparée : les pages servies par PHP indiquent aux CDN et aux proxys qu'elles varient selon l'appareil.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun : un petit fichier de plus est lu pour les pages qui ont de tels en-têtes.

---

## 1.25.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Assistant de compatibilité : l'autorisation temporaire qui permet d'analyser les pages est retirée dès la fin de l'analyse (terminée, arrêtée ou en erreur), et une seule est valable à la fois. Avant, elle restait utilisable deux heures.
- Les pages analysées ne peuvent être affichées que dans l'écran de Celeris, jamais dans un autre site ; elles ne transmettent plus leur adresse (qui contient l'autorisation) aux services appelés par la page, et ne sont jamais gardées par un CDN.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.24.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Le préchargement, la surveillance des mises à jour et l'assistant ne visitent plus que des adresses de ce site, sur le même port. Une adresse comme `https://site:6379/` (même domaine, autre port), saisie dans « Toujours vider ces URL », importée ou lue dans un lien de traduction, est ignorée. Avant, elle faisait interroger un autre service du serveur à chaque modification de contenu.
- « Toujours vider ces URL » et « Plans du site à précharger » refusent une adresse avec un autre port ou un identifiant, avec le message habituel « Adresse hors de ce site ignorée ».
- Pour les hébergements qui le souhaitent, la vérification du certificat HTTPS des requêtes du site vers lui-même peut être activée par le filtre standard de WordPress `https_local_ssl_verify` ; elle reste désactivée par défaut, comme dans WordPress.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.23.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Celeris refuse de s'activer sur un réseau multisite WordPress, avec un message qui explique pourquoi : le cache et les fichiers du serveur sont communs à tous les sites du réseau, et l'administrateur d'un seul site pouvait agir sur tous les autres.
- Sur un réseau où Celeris était déjà actif, un avis demande de le désactiver ; rien n'est changé automatiquement.
- Aucun effet sur un site WordPress simple.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.22.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Image principale préchargée (« Charger en priorité l'image principale ») : seule une vraie image peut l'être, du site ou d'un domaine déclaré dans « Se connecter en avance à ces domaines ». Avant, avec la mesure des visiteurs activée, quelques fausses mesures suffisaient à faire télécharger en priorité par tous les visiteurs une vidéo, une archive ou une adresse de WordPress jamais mise en cache, ce qui relançait WordPress à chaque visite, même quand Apache ou nginx servent les pages.
- Image principale devinée : une image écrite dans une zone de texte ou un commentaire d'un article n'est plus prise pour l'image principale.
- Mesure des visiteurs :
  - une mesure envoyée depuis un autre site est ignorée ;
  - le nombre de mesures du jour est compté de façon exacte (la limite quotidienne de 5 000 ne peut plus être dépassée par des envois simultanés) ;
  - le script de mesure n'est plus ajouté aux pages personnelles (panier, commande, compte client), ni pendant une analyse de l'assistant de compatibilité.
- Limite connue : une image servie sans extension de fichier (certains services d'images) n'est plus préchargée d'après les mesures ; la balise <img> correspondante reste chargée en priorité si elle est la première image du premier écran.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur un site sans fausses mesures. Sur un site où la mesure des visiteurs est activée, les préchargements d'autres fichiers que des images disparaissent.

---

## 1.21.1

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Assistant de compatibilité réparé. Depuis la 1.15.0, pendant son analyse, aucun script n'était retardé : il comparait deux affichages identiques, concluait toujours « rien à garder » et notait à tort les recettes activées comme vérifiées sur le site (ce qui masquait l'avertissement « version plus récente que celle vérifiée »). L'analyse retarde de nouveau les scripts comme pour un visiteur.
- Les pages analysées ne sont toujours jamais mises en cache.
- À faire après la mise à jour : relancer l'assistant si des recettes ont été marquées comme vérifiées depuis la 1.15.0.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun pour les visiteurs : seul le mode analyse de l'assistant change.

---

## 1.21.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Le cache en mémoire vive (APCu), ajouté en 1.19.0, est retiré : il n'a apporté aucun gain mesurable. Ce qui coûte quand PHP sert une page en cache, c'est le démarrage de PHP, pas la lecture du fichier, que le système garde déjà en mémoire. Le gain réel vient du service des pages par Apache ou nginx, sans PHP.
- La carte « Cache en mémoire vive (RAM) » de la section Cache disparaît. À la mise à jour, les copies encore en mémoire et la clé de signature de la 1.20.0 sont supprimées.
- Les messages du diagnostic nginx ajoutés en 1.19.0 sont conservés.
- Étudié et écarté : garder les pages en cache dans un dossier en mémoire (tmpfs) servi par Apache ou nginx. Gain attendu négligeable face au cache de fichiers du système, et risques pour la stabilité du serveur (mémoire partagée par tous les comptes, sans quota).

En dehors du diagnostic nginx, Celeris se comporte de nouveau comme en 1.18.5.

### Nouveaux réglages

Aucun. Réglages retirés : « Garder en mémoire les pages les plus visitées » et « Budget mémoire ».

### Effet attendu sur les mesures

Aucun : le cache mémoire était désactivé par défaut et sans gain mesuré.

---

## 1.20.0

9 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Cache en mémoire vive (APCu), sécurité : sur un serveur où la mémoire APCu est partagée avec d'autres sites, un de ces sites pouvait remplacer une page gardée en mémoire (contenu et en-têtes), et elle était ensuite servie à tous les visiteurs. Chaque copie en mémoire est maintenant signée avec une clé secrète propre au site, qui n'est jamais placée dans cette mémoire : une copie modifiée ou fabriquée ailleurs est refusée, et la page est servie depuis le disque.
- Les en-têtes renvoyés avec une page gardée en mémoire sont limités, comme pour les fichiers, à l'en-tête d'indexation (`X-Robots-Tag`).
- Les copies déjà en mémoire avant la mise à jour ne sont plus servies : elles sont remplacées au fil des visites.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun tant que le cache mémoire est désactivé (réglage par défaut). Activé, la vérification de la signature ajoute un calcul à chaque page servie depuis la mémoire (voir la mesure ci-dessous) ; le cache mémoire n'avait déjà montré aucun gain mesurable en 1.19.0.

Mesuré sur le site de test (Windows, nginx, PHP 8.5 en FastCGI, APCu), page d'accueil en cache servie par PHP, 150 visites par série : temps PHP médian **1,0 ms** pour une page servie depuis la mémoire avec vérification de la signature, **0,9 ms** depuis le disque. L'écart reste dans le bruit de mesure : toujours aucun gain mesurable du cache mémoire.

---

## 1.19.1

8 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Section Cache, « Cache en mémoire vive (RAM) » : sur un serveur sans l'extension APCu, l'interrupteur et le budget mémoire sont grisés et ne peuvent plus être modifiés. Avant, l'interrupteur semblait utilisable mais revenait à « désactivé » à l'enregistrement.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.19.0

8 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Nouveau cache mémoire facultatif, section Cache, carte « Cache en mémoire vive (RAM) ». Il garde en mémoire (extension PHP APCu) une copie des pages en cache les plus visitées, pour les pages servies par PHP. Les fichiers du cache restent la référence : une copie n'est servie que tant que son fichier n'a pas changé.
- Il ne sert à rien quand les pages sont envoyées directement par Apache ou nginx (réglages « Servir les pages en cache par Apache / nginx, sans PHP ») : ces pages ne passent pas par PHP.
- Sans l'extension APCu sur le serveur, le réglage est indisponible.
- Boutons « Afficher les statistiques » (part des pages servies depuis la mémoire) et « Vider la mémoire » (le cache sur le disque est conservé).
- Diagnostic sous nginx : si le service par nginx est activé mais que les pages passent encore par PHP, la ligne « Chemin de réponse » le signale et renvoie vers « Vérifier les règles nginx ».

### Nouveaux réglages

- **Garder en mémoire les pages les plus visitées** (désactivé par défaut) : **Laisser désactivé**, sauf sur un serveur où les pages en cache passent par PHP et où APCu est actif ; dans ce cas **À tester**, en comparant le temps de réponse du serveur avec et sans.
- **Budget mémoire** (32 Mo) : **Défaut**. Il est limité à la moitié de la mémoire APCu du serveur, partagée avec d'autres extensions.

### Effet attendu sur les mesures

Aucun tant que le réglage est désactivé. Aucun effet quand Apache ou nginx servent les pages sans PHP.

Mesuré sur le site de test (Windows, nginx, PHP 8.5 en FastCGI, APCu 5.1.28), page d'accueil en cache servie par PHP, 150 visites par série : **aucun gain mesurable**.

| Série | Temps PHP (médiane) | Temps total (médiane) |
|---|---|---|
| Mémoire activée | 1,1 ms | 4,3 ms |
| Mémoire désactivée | 1,0 ms | 4,9 ms |
| Mémoire réactivée | 1,1 ms | 4,6 ms |

Les écarts restent dans le bruit de mesure : le système garde déjà en mémoire les fichiers lus récemment. Sur ce serveur, chaque processus PHP a sa propre mémoire APCu (PHP en CGI sous Windows) : chacun garde sa copie des pages. Pas encore mesuré sur un serveur Linux avec PHP-FPM.

---

## 1.18.5

8 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Section Cache : seul le réglage qui correspond au serveur est affiché. Sous Apache, « Servir les pages en cache par Apache, sans PHP » ; sous nginx, « Servir les pages en cache par nginx, sans PHP ». La ligne grisée « Indisponible » a disparu. Un hébergement où nginx est placé devant Apache affiche le réglage Apache.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.18.4

8 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Correction : sur un serveur qui ne transmet pas les adresses /wp-json/ à WordPress (nginx mal configuré, réécriture d'adresses absente), l'enregistrement des réglages de Celeris échouait (« Une erreur s'est produite », erreur 404). Celeris passe alors automatiquement par une adresse qui fonctionne partout (index.php?rest_route=). Les autres adresses du site restent à corriger dans la configuration du serveur.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.18.3

8 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Sous nginx, « Servir les pages en cache par nginx, sans PHP » devient un interrupteur, comme le réglage Apache. Les règles nginx sont ajoutées une seule fois à la configuration du serveur (par vous ou par l'hébergeur) ; ensuite l'interrupteur les active ou les désactive sans recharger nginx.
- Bouton « Vérifier les règles nginx » : dit si la page d'accueil est bien envoyée sans PHP.
- **Règles nginx déjà copiées avant cette version** : elles ignorent l'interrupteur et restent actives. Les remplacer par les nouvelles (section Cache ou Outils), puis recharger nginx ; le bouton de vérification signale ce cas.

### Nouveaux réglages

- **Servir les pages en cache par nginx, sans PHP** (section Cache, visible seulement sous nginx), désactivé par défaut. Pour les essais : activé, une fois les règles ajoutées et nginx rechargé.

### Effet attendu sur les mesures

Avec les règles en place et l'interrupteur activé : réponse du serveur plus rapide pour les pages en cache (PHP n'est plus démarré).

---

## 1.18.2

8 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Sur un serveur nginx (ou tout serveur qui ne lit pas le fichier .htaccess), le réglage « Servir les pages en cache par Apache, sans PHP » est grisé avec la mention « Indisponible », et il est toujours enregistré désactivé.
- Sous nginx, l'équivalent s'affiche juste en dessous : « Servir les pages en cache par nginx, sans PHP », avec les deux extraits de configuration à copier. Celeris ne peut pas modifier la configuration de nginx lui-même.
- Un hébergement où nginx est placé devant Apache (cas courant en mutualisé) garde le réglage Apache : c'est Apache qui lit le .htaccess.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun par lui-même. Sous nginx, une fois les extraits ajoutés, même effet que le réglage Apache : réponse du serveur plus rapide pour les pages en cache.

---

## 1.18.1

8 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- Les ronds de couleur des résultats (Diagnostic, Environnement serveur) affichent leur sens au survol : OK, À vérifier, Problème, Information.
- Une légende explique ces ronds sous « Environnement serveur », comme sous le diagnostic d'une page.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.18.0

7 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Diagnostic d'une page : « Chemin de réponse ».** Pour une page servie depuis le cache, Celeris indique qui l'envoie (Apache sans PHP, ou PHP), son temps de réponse mesuré depuis le serveur, et ce que coûterait le même fichier envoyé directement par le serveur web. Il conseille ensuite le réglage utile (service par Apache, règles nginx) avec le gain estimé, ou dit que l'écart est négligeable.
- **Outils : « Environnement serveur ».** Un bouton « Analyser le serveur » affiche le type d'hébergement estimé, la mémoire, les limites du compte, le stockage en mémoire, PHP, OPcache, etc. Rien n'est modifié, aucun service externe n'est contacté ; ce que l'hébergeur ne laisse pas voir est indiqué « non mesurable ».
- En-têtes de diagnostic : en plus de `X-Celeris-Cache`, une page servie depuis le cache par PHP porte `X-Celeris-Server: php` et `Server-Timing` (durée passée dans PHP). Visibles seulement si le réglage « En-têtes de diagnostic » est activé.
- Correction : un vidage complet pouvait écrire un avertissement PHP dans le journal quand le dossier du cache était verrouillé ; le vidage se faisait quand même.
- Pas de cache en mémoire vive (RAM) : étudié, non retenu. Les pages en cache lues souvent sont déjà en mémoire grâce au système ; le vrai gain vient de l'envoi sans PHP (environ 125 ms de moins mesurés sur un hébergement réel, depuis Londres).

### Nouveaux réglages

Aucun. **À tester** : Diagnostic › tester l'accueil, puis lire la ligne « Chemin de réponse » ; Outils › Environnement serveur › « Analyser le serveur ».

### Effet attendu sur les mesures

Aucun par lui-même. Il indique si le réglage « Servir les pages en cache par Apache, sans PHP » (ou les règles nginx) ferait baisser le temps de réponse du serveur.

---

## 1.17.1

6 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- L'auteur de l'extension (DSI - Florent PRIEUR) est indiqué dans la liste des extensions de WordPress.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.17.0

6 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Nouveau : pages en cache servies par Apache, sans démarrer PHP.** Quand la copie en cache d'une page existe, Apache l'envoie lui-même. La réponse du serveur est plus rapide et le serveur moins chargé. Les visiteurs connectés, les paniers, les adresses avec paramètres passent toujours par WordPress, exactement comme avant.
- **Sécurité** : si le serveur refuse ces règles (erreur sur tout le site), Celeris s'en aperçoit tout de suite, remet l'ancien fichier .htaccess et désactive l'option, avec un message.
- Limite : une page expirée peut être servie jusqu'à une heure de plus qu'avec PHP (jusqu'au nettoyage horaire).

### Nouveaux réglages

- **Servir les pages en cache par Apache, sans PHP** (section Cache) : désactivé par défaut. **À tester** : l'activer, puis vérifier dans les outils de développement du navigateur (onglet Réseau, première ligne) que la page porte `x-celeris-server: apache`, et que le site s'affiche normalement (connecté et déconnecté, panier). Apache ou LiteSpeed seulement.

### Effet attendu sur les mesures

Temps de réponse du serveur (« TTFB », « Reduce initial server response time ») un peu plus court sur les pages en cache. Sur le poste de test : de 1,5 ms à 0,9-1,2 ms. Le gain sur l'hébergement dépend du serveur : à mesurer avant et après.

---

## 1.16.1

5 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Correction** : le message « Action requise » signalait à tort les dossiers de cache de WP Rocket alors qu'il était désactivé. Celeris ne signale plus un dossier de cache d'un autre outil que s'il continue d'être modifié après que Celeris l'a vu. Après la mise à jour, le message disparaît de lui-même.
- Si un autre outil a vraiment été actif puis désactivé, « Réparer l'installation » efface le message tout de suite.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.16.0

5 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Formulaires protégés reconnus sans connaître l'extension** : une page avec un formulaire n'est plus mise en cache quand le serveur pose, en même temps, un cookie dont le formulaire aura besoin à l'envoi (protections contre le spam, jetons de session). Sinon, le formulaire échouerait pour les visiteurs servis depuis le cache. Les autres pages restent en cache.
- **Plus de module pour Spam protection without captcha** : la règle générale le remplace (vérifié : commentaire accepté).
- **Alerte « autre outil de cache » sans liste de noms** : Celeris repère tout outil de cache ou d'optimisation actif à ce qu'il fait (fichiers de cache récents dans un autre dossier, règles de cache dans le fichier .htaccess), y compris des outils absents de l'ancienne liste. Le message indique ce qui a été trouvé.
- Il ne reste qu'un module propre à une extension : WooCommerce.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun en général. Sur un site qui pose un tel cookie sur toutes ses pages, les pages avec un formulaire (commentaires, contact) ne sont plus en cache : c'est nécessaire pour que leurs formulaires fonctionnent.

---

## 1.15.0

5 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Pages personnelles reconnues pour toutes les boutiques et espaces membres** : une page qui demande à ne pas être mise en cache (panier, commande, compte client, espace membre, réservation…) n'est jamais en cache et ses scripts ne sont plus optimisés, quelle que soit l'extension. Avant, cela n'existait que pour WooCommerce.
- **Module WooCommerce allégé** : il n'utilise plus que ce que WooCommerce rend public et stable. Le comportement de la boutique est le même (vérifié : panier, commande, compte, ajout au panier, changement de stock).
- Le diagnostic du préchargement reconnaît les redirections vers un compte client de n'importe quelle extension.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun : les pages concernées ne sont jamais mesurées par les outils de vitesse.

---

## 1.14.0

5 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Plus de module pour Complianz ni pour les autres bannières** : la reconnaissance générique des bannières de consentement (1.13.0) fait maintenant tout ce que faisait le module Complianz : scripts jamais retardés, feuille de style de la bannière laissée entière, script de la bannière placé en tête pour un affichage rapide. Vérifié : page identique avec et sans le module.
- L'interrupteur « Module Complianz (désactivable pour des essais) » disparaît de la section Compatibilité.
- **À savoir** : tarteaucitron.js, Real Cookie Banner et Axeptio ne sont plus protégés automatiquement (leurs fichiers ne portent aucun signe reconnaissable). Un site qui les utilise doit ajouter leurs scripts dans « Scripts jamais retardés », ou passer l'assistant de compatibilité, puis vérifier que la bannière s'affiche sans geste.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur un site avec Complianz.

---

## 1.13.0

5 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Les bannières de consentement sont reconnues sans connaître l'extension** : Celeris repère leurs scripts au vocabulaire du consentement (cookie, consent, gdpr, rgpd…) et aux normes du domaine (cadre IAB TCF, mode consentement de Google). Ces scripts, leurs réglages et leurs feuilles de style ne sont jamais retardés ni modifiés : la bannière s'affiche dès l'arrivée, quelle que soit l'extension (Complianz, CookieYes, Cookie Notice, Cookiebot, OneTrust, Borlabs…).
- Trois extensions dont les fichiers ne portent aucun de ces signes (tarteaucitron.js, Real Cookie Banner, Axeptio) restent protégées par leur module, comme avant.
- Le module Complianz ne change pas.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun en général. Sur un site qui charge un petit script contenant « cookie » dans son nom (par exemple la bibliothèque de cookies de WooCommerce), ce script n'est plus retardé : effet négligeable.

---

## 1.12.0

3 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Plus de module propre à Impreza (UpSolution Core)** : il est remplacé par des règles valables pour tous les thèmes et constructeurs.
- **Éléments communs à plusieurs pages** : modifier un en-tête, un pied de page, un bloc, un modèle ou une grille (d'Impreza, de Kadence, d'un constructeur…) vide tout le cache, comme avant pour Impreza. Celeris les reconnaît parce qu'ils n'ont pas de page à eux. Une commande passée, un formulaire envoyé ou une tâche automatique ne vident rien.
- **Options du thème** : les enregistrer vide tout le cache, pour tout thème qui range ses réglages dans une option à son nom (Impreza, Astra, Divi…).
- **Ce qui ne se fait plus** : avec Impreza, un élément affiché seulement à certaines dates ou heures n'empêche plus la mise en cache de la page. La page garde la version du moment où elle a été enregistrée, jusqu'à la fin de la durée de vie du cache. Si un site en a besoin : exclure ces pages dans Règles avancées.
- La liste « Déjà traités » du réglage « Types de contenus qui vident tout le cache » montre les éléments reconnus sur le site.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.11.0

3 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Celeris surveille les mises à jour du thème et des extensions.** Après une mise à jour (ou l'activation d'une extension, un changement de thème), il relit les pages du site, sans navigateur, et les compare à celles de la dernière analyse de compatibilité.
- **Prévenu seulement si c'est utile** : si de nouveaux scripts sont apparus (par exemple ceux de l'en-tête d'Impreza 9.6.1), un message s'affiche dans l'administration (tableau de bord, Extensions, Thèmes, Mises à jour) avec les mises à jour concernées, les nouveaux scripts et un bouton vers l'assistant. Sinon, aucun message.
- **L'analyse reste lancée par vous** (elle a besoin d'un navigateur) ; rien n'est appliqué automatiquement.
- La surveillance démarre après la prochaine analyse terminée (elle sert de référence). Son état est indiqué sous l'assistant.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun. Après une mise à jour, le site fait une douzaine de requêtes vers lui-même en tâche de fond (pages non mises en cache, une fois).

---

## 1.10.0

3 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation : attendre la fin du préchargement avant de mesurer.

### Ce qui change

Plus aucune recette de thème ou d'extension n'est livrée avec Celeris : chaque site trouve lui-même ce dont il a besoin avec l'**assistant de compatibilité** (recette du site). Les recettes des **services externes** (Google Analytics, Tag Manager, reCAPTCHA, Turnstile, Adobe Fonts, AdSense, Google Maps) restent.

- **Rien ne change à la mise à jour** : sur un site où des recettes de thème ou d'extension étaient appliquées (par exemple Impreza, Slider Revolution), ce qu'elles ajoutaient est conservé tel quel et affiché dans la section Compatibilité, encadré « **Conservé des recettes retirées** ».
- **À faire une fois sur chaque site concerné** : lancer l'assistant avec « Partir de zéro » coché, enregistrer son résultat comme recette du site, l'appliquer (interrupteur désactivé), enregistrer, vérifier les pages (sans bouger la souris, puis menus et formulaires), puis cliquer sur « Supprimer ce qui est conservé des recettes retirées ».
- Après une grosse mise à jour du thème ou d'une extension, relancer l'assistant.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun à la mise à jour (mêmes ajouts qu'avant). Après le passage à la recette du site : en général moins de scripts gardés hors du retardement qu'avec les recettes larges (jQuery et tout le script du thème), donc un peu plus rapide ; à mesurer.

---

## 1.9.1

3 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

- **Plus aucune page servie dans la mauvaise langue**, quelle que soit l'extension de traduction : une page affichée dans une autre langue que celle annoncée pour son adresse (langue choisie d'après le navigateur du visiteur) n'est jamais mise en cache. Même chose pour une page qui signale elle-même qu'elle change selon la langue du navigateur.
- **Module Sublanguage retiré**, remplacé par cette règle. Avant, avec la détection automatique de la langue, aucune page de la langue par défaut n'était mise en cache ; elles le sont maintenant, dans la langue annoncée par leur adresse.
- Conseil pour un site Sublanguage qui veut garder la détection pour chaque visiteur : cocher dans Sublanguage l'affichage du préfixe de la langue par défaut. Les adresses sans langue redirigent alors vers la langue du visiteur, et toutes les pages restent en cache.
- Diagnostic : deux nouvelles raisons expliquées quand une page n'est pas en cache pour ce motif.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun sur un site sans détection de langue par le navigateur. Site Sublanguage avec détection : pages de la langue par défaut désormais en cache (beaucoup plus rapides).

---

## 1.9.0

3 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation : attendre la fin du préchargement avant de mesurer.

### Ce qui change

Deuxième étape vers un Celeris sans code propre à une extension : les sites multilingues sont gérés par une **base générique « traductions »**, sans module par extension.

- **Vidage des traductions** : quand une page est modifiée, Celeris lit dans sa copie en cache les liens vers ses versions dans les autres langues (liens `hreflang`, produits par Polylang, WPML, TranslatePress, Weglot, la plupart des extensions SEO…) et vide aussi ces pages. L'accueil entraîne l'accueil de chaque langue.
- **Préchargement de toutes les langues** : chaque page traitée fait découvrir ses traductions, ajoutées à la file.
- Fonctionne avec n'importe quelle extension de traduction qui produit ces liens, y compris celles que Celeris ne connaissait pas.
- **Retiré** : les modules Polylang, WPML et TranslatePress. Le module Sublanguage ne garde que sa protection (pas de cache des adresses sans préfixe de langue quand la langue du navigateur est détectée).
- **Perdu** : enregistrer une traduction de texte dans l'éditeur de TranslatePress (sans modifier la page) ne vide plus le cache de la langue. Après une série de traductions : **Vider tout le cache**.
- **Nouvelle recette « Polylang : langue du visiteur »** (section Compatibilité) : le petit script qui mémorise la langue du visiteur n'est plus retardé d'office ; désactiver l'interrupteur pour le faire tourner dès l'ouverture, comme avant.

### Nouveaux réglages

| Réglage | Où | Valeur conseillée pour les essais |
|---|---|---|
| Polylang : langue du visiteur (recette) | Compatibilité | **Activé** (optimisé) ; le désactiver seulement si la langue des visiteurs qui repartent sans geste doit être mémorisée. |

### Effet attendu sur les mesures

Aucun sur un site sans extension de traduction. Site multilingue : mêmes pages vidées et préchargées qu'avant ; avec Polylang, un petit script de plus retardé (aucun effet mesurable attendu).

---

## 1.8.2

2 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

Écran seulement, aucun changement de fonctionnement ni de réglage enregistré : **un interrupteur activé optimise, partout**.

- **Recettes (section Compatibilité)** : chaque plugin, thème ou service a un interrupteur **activé par défaut = optimisé**. Si une page ne fonctionne pas comme prévu, **désactiver** l'interrupteur applique la recette (l'exception qui garde hors de l'optimisation ce dont il a besoin). Les recettes déjà appliquées apparaissent maintenant avec leur interrupteur **désactivé** : c'est normal, rien n'a changé sur le site.
- **Recette du site** (assistant) : même logique, la désactiver pour l'appliquer.
- **CSS et JavaScript** : « Exceptions des modules de compatibilité » devient « **Retarder aussi les scripts gardés par les modules de compatibilité** », désactivé par défaut (même réglage qu'avant, affiché dans l'autre sens).
- Le module Complianz garde son interrupteur « Module Complianz », activé = module actif.
- **Polices** : « Icônes invisibles jusqu'à l'arrivée de leur police » devient « **Pas d'icônes en carrés ou en lettres pendant le chargement** » (même réglage, même effet).

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.8.1

2 décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation.

### Ce qui change

Textes seulement, aucun changement de fonctionnement ni de réglage enregistré : lever l'ambiguïté des interrupteurs qu'il faut **désactiver** pour mieux optimiser.

- **Recettes (section Compatibilité)** : présentées comme des exceptions à l'optimisation. Toutes désactivées, l'optimisation est complète ; une recette ne s'active que si une page ne fonctionne pas comme prévu sans elle. Les lignes d'état deviennent « Activée (exception) » et « Désactivée (optimisation complète) », et l'étiquette à côté du nom indique le coût de l'activation (« Si activée : un peu moins rapide »).
- **Module Complianz** : l'interrupteur s'appelle « Module Complianz (désactivable pour des essais) » et il est **activé quand le module est actif** (avant : « Désactiver le module… », à activer pour désactiver). Le réglage enregistré est le même : rien à refaire.
- **« Exceptions des modules de compatibilité (scripts gardés hors du retardement) »** : nouveau nom de « Exclusions automatiques des modules de compatibilité » (CSS et JavaScript), même réglage.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun.

---

## 1.8.0

1er décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation : attendre la fin du préchargement avant de mesurer.

### Ce qui change

Première étape vers un Celeris sans code propre à un thème ou à une extension : le moteur ne contient plus aucun nom d'extension, de thème ou d'outil.

- **Scripts qu'un auteur demande de ne pas retarder** : reconnus à la forme du nom de l'attribut (`data-no-delay`, `data-no-optimize`, `data-noptimize`, `data-no-defer`, `data-…-nooptimize`) et non plus à une liste d'outils. Trois attributs propres à des outils ne sont plus reconnus (`data-nowprocket`, `nitro-exclude`, `data-jetpack-boost="ignore"`) : un script qui ne portait que l'un d'eux est désormais retardé, sauf exclusion (réglage, recette, recette du site).
- **Copies WebP des images existantes** : seules les photos de la médiathèque sont converties (dossiers année/mois et racine du dossier `uploads`). Les dossiers créés par les extensions et les thèmes ne sont plus parcourus, quel que soit leur nom.
- **Rendu différé des sections** : les sections qui contiennent des animations au défilement ou des compteurs sont reconnues à des mots courants (animation, compteur, apparition, parallaxe, effets « fade », « zoom-in »…) et non plus au nom de deux bibliothèques. Plus de sections sont reconnues : elles restent dessinées normalement.
- **Complianz : module désactivable pour des essais.** Section Compatibilité, sous « Modules automatiques » : « Désactiver le module Complianz (essais uniquement) ». Pour comparer le site avec et sans le module avant de décider de le garder.

### Nouveaux réglages

| Réglage | Où | Valeur conseillée pour les essais |
|---|---|---|
| Désactiver le module Complianz (essais uniquement) | Compatibilité › Modules automatiques | **Défaut** (module actif). Pour l'essai : désactiver, enregistrer, vider le cache, ouvrir une page en navigation privée sans bouger la souris : la bannière doit s'afficher tout de suite. Réactiver ensuite. |

### Effet attendu sur les mesures

- Rendu différé (si activé) : un peu moins de sections différées sur les pages qui ont des effets animés ; aucun effet ailleurs.
- Retardement des scripts : aucun effet attendu, sauf sur un site dont un script portait seulement `data-nowprocket`, `nitro-exclude` ou `data-jetpack-boost="ignore"` (il est maintenant retardé : vérifier la page, au besoin avec l'assistant de compatibilité).
- Module Complianz désactivé : la bannière risque d'attendre le premier geste du visiteur ; les mesures peuvent changer (bannière absente de l'affichage initial). À ne garder désactivé que le temps de l'essai.

---

## 1.7.9

1er décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation : attendre la fin du préchargement avant de mesurer.

### Ce qui change

- **Recettes contrôlées sur le site par l'assistant.** Après la mise à jour d'un thème ou d'un plugin, sa recette affichait un avertissement (« la recette a été vérifiée avec la version … ») qui ne disparaissait qu'avec une nouvelle version de Celeris. Désormais, une analyse de l'assistant de compatibilité faite **avec la recette activée** la note comme contrôlée sur ce site, si les pages s'affichent de la même façon avec et sans retardement des scripts, ou si les écarts trouvés sont enregistrés comme recette du site. L'avertissement laisse alors la place à « Contrôlée sur ce site par l'assistant de compatibilité le …, avec la version … », jusqu'à la prochaine mise à jour du thème ou du plugin.
- Une analyse « en repartant de zéro » (recettes ignorées) ne contrôle aucune recette.

### Nouveaux réglages

Aucun.

### Pour les essais

Si une recette affiche encore l'avertissement après une mise à jour du thème ou d'un plugin : activer la recette, enregistrer, puis relancer l'analyse de l'assistant (case « Repartir de zéro » décochée) ; enregistrer la recette du site si des écarts sont proposés.

### Effet attendu sur les mesures

Aucun : seul l'écran Compatibilité change.

---

## 1.7.8

1er décembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation : attendre la fin du préchargement avant de mesurer.

### Ce qui change

Deux corrections reprises de WP Rocket 3.24.2 (19 novembre 2026), adaptées à Celeris :

- **TranslatePress : enregistrer une traduction ne vide plus tout le site.** Chaque traduction enregistrée dans l'éditeur de TranslatePress vidait tout le cache, puis relançait le préchargement de tout le site. Désormais, seules les pages de la langue traduite sont vidées (par exemple toutes les pages sous `/en/`) puis préchargées ; les pages de la langue principale restent en cache. Tout le cache n'est encore vidé que si la traduction concerne une langue sans dossier propre (la langue principale servie sans `/fr/`, par exemple pour les textes de WordPress ou du thème).
- **Polices Google hébergées sur le site : fichiers contrôlés.** Avant d'enregistrer une police téléchargée chez Google, Celeris vérifie que c'est bien un fichier de police (format reconnu, 5 Mo au plus). La feuille de style de Google n'est enregistrée que si elle ne contient que des déclarations de polices. Un fichier inattendu (page d'erreur, autre contenu) n'est donc jamais servi par le site : la page garde l'adresse de Google et un nouvel essai a lieu une heure plus tard.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

- Aucun sur les mesures d'une page.
- Sites traduits avec TranslatePress : beaucoup moins de pages régénérées après un travail de traduction, donc moins de charge sur le serveur et des pages de la langue principale toujours servies depuis le cache pendant ce temps.

---

## 1.7.7

29 novembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation : attendre la fin du préchargement avant de mesurer.

### Ce qui change

- **Diagnostic : ligne « Copie mobile ».** Elle affichait toujours le symbole d'information bleu, même quand la copie mobile était en cache. Elle suit maintenant les mêmes états que « Copie en cache » : coche verte si la copie est présente, avertissement si elle a expiré (non signalé jusqu'ici), information si elle n'existe pas encore.
- **Diagnostic : légende.** Sous le résultat, une légende explique les quatre symboles (conforme, à vérifier, pas en cache, information).

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

Aucun : seul l'écran Diagnostic de l'administration change.

---

## 1.7.6

27 novembre 2026. Pas encore en production. Le changement de numéro vide tout le cache à l'installation : attendre la fin du préchargement avant de mesurer.

### Ce qui change

- **Correction de sécurité (mesure des visiteurs).** Les mesures des visiteurs arrivent par une adresse publique : n'importe qui pouvait envoyer de fausses mesures et faire précharger, sur une page en cache, une image hébergée sur **son propre serveur**. Chaque visiteur contactait alors ce serveur (adresse IP, navigateur, heure de visite transmis à un tiers, sans consentement). Désormais :
  - une image mesurée n'est utilisée que si **la page la contient déjà** (balise image, image de fond, données d'un diaporama) ; une adresse présente seulement dans les mesures n'est jamais ajoutée à la page ;
  - seules les images du site, ou d'un domaine déclaré dans « Se connecter en avance à ces domaines » (section Polices), sont acceptées ; les autres sont enregistrées sans image ;
  - l'adresse doit correspondre **exactement** : une fausse mesure « / » ou « /wp-content/ » ne désigne plus n'importe quelle image de la page ;
  - les mesures déjà enregistrées passent par les mêmes contrôles.
- Seuls les sites qui ont activé « Mesurer les Core Web Vitals des visiteurs » (désactivé par défaut) étaient concernés.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

- Aucun sur un site sain : l'image principale réelle figure toujours dans la page et reste chargée en priorité.
- Image principale hébergée sur un autre domaine (service d'images, CDN) : elle n'est plus reprise des mesures tant que ce domaine n'est pas déclaré dans « Se connecter en avance à ces domaines » ; l'estimation dans le premier écran s'applique à la place.

Vérifié sur le site de test : avant la correction, 12 fausses mesures envoyées sans connexion faisaient précharger `https://attaquant.example/t.gif` sur la page d'accueil en cache ; après, ces mesures sont enregistrées sans image et les anciennes sont ignorées (aucun préchargement externe). Cas normaux conservés : sur une fiche produit, la 3e image de la galerie mesurée comme image principale reçoit `fetchpriority="high"` et perd son chargement différé ; sur une page à bandeau, l'image de fond mesurée est préchargée. Fausse mesure « /wp-content/uploads/ » : rien n'est retenu. 29 cas construits vérifiés (domaines, dossiers, adresse exacte, `srcset`, `data-src`, entités et accents encodés, image de fond en style, en bloc `<style>`, en attribut, en données de script échappées, même chemin sur un autre domaine, adresse plus longue). Journal PHP vide après la correction.

---

## 1.7.5

27 novembre 2026. Installée en production le 27 novembre.

### Ce qui change

- **Nouveau réglage « Icônes invisibles jusqu'à l'arrivée de leur police »** (section Polices, désactivé par défaut). Au chargement, tant que la police d'icônes n'est pas arrivée, les icônes (flèches du menu, téléphone, réseaux sociaux…) s'affichaient un instant **en petits carrés** : le thème ou l'extension déclare sa police d'icônes en « font-display: swap », qui convient au texte mais pas aux icônes. Activé, Celeris repère les polices d'icônes de la page et les passe en « font-display: block » : les icônes restent invisibles le temps que leur police arrive (3 s au plus), puis s'affichent directement. Le texte n'est pas concerné : il reste affiché tout de suite.
- Reconnaissance sans dépendre d'un thème ni d'une extension : une police est traitée seulement si les feuilles de style de la page l'associent à des caractères réservés aux icônes (zone à usage privé d'Unicode), sur un élément vide (`<i class="…"></i>`) ou dans la même règle ; jamais si elle s'applique au texte d'une balise (titre, paragraphe, champ…). Polices déclarées dans la page : modifiées sur place ; dans une feuille du site non intégrée : redéclarées en fin d'en-tête avec les mêmes fichiers.

- **Interrupteurs des réglages plus clairs** (toutes les sections, comme les recettes de l'onglet Compatibilité) : sous chaque interrupteur, une ligne « Activé : » et une ligne « Désactivé : » disent ce qui se passe dans chaque cas ; la ligne de l'état actuel est mise en avant, l'autre est grisée, et elles s'échangent dès qu'on bascule l'interrupteur.

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Icônes invisibles jusqu'à l'arrivée de leur police | Polices | désactivé | **Activer**, puis vérifier les icônes des pages (flèches du menu, boutons, réseaux sociaux) |

### Effet attendu sur les mesures

- Aucun sur les scores (ni décalage de mise en page ni temps de blocage : seul l'affichage des icônes pendant le chargement change).
- Lighthouse, PageSpeed et AnalysePerf signalent alors les polices d'icônes dans la piste « Affichage de la police » (police qui masque son texte pendant le chargement). Cette piste ne compte pas dans le score : c'est le prix visible du choix « icônes invisibles plutôt qu'en carrés ». Pour une liste de pistes vide, laisser le réglage désactivé.

### Mesuré en production (27 novembre)

Page d'accueil, réglage « Icônes invisibles » activé : seules les polices d'icônes (Font Awesome, Material Icons) sont en `block` dans la page servie, les polices de texte restent en `swap`.

| Accueil | 1.7.4 | 1.7.5, réglage activé |
|---|---|---|
| Ordinateur : score / LCP / CLS | 100 / 525 ms / 0,036 | 100 / 523 ms / 0,036 |
| Mobile : score (3 passages) | 88 (87 à 89) | 82 (80 à 88) |
| Mobile : TBT Lighthouse | 432 ms (421 à 459) | 674 ms (428 à 782) |
| Mobile : TBT et tâches longues mesurés par AnalysePerf | 599 ms, 899 ms | 601 ms, 901 ms |
| Piste « Affichage de la police » | absente | mobile 2,9 s, ordinateur 50 ms |

- Le recul du score mobile vient du TBT de Lighthouse, très variable d'un passage à l'autre (le meilleur passage, 428 ms, est au niveau de la 1.7.4) ; les mesures d'AnalysePerf sur le même chargement (scripts, tâches longues) sont identiques à la 1.7.4. Le réglage des icônes ne touche ni aux scripts ni à la mise en page. Refaire une mesure pour confirmer.
- GTmetrix (version gratuite, serveur de test à Seattle) : note A, performance 95 %, LCP 1,1 s, TBT 18 ms, CLS 0,03. Le premier octet à 746 ms vient de la distance (connexion 314 ms) et du trajet aller-retour ; servie depuis la France, la page en cache répond en moins de 30 ms.
- Visuellement : plus de carrés à la place des icônes au chargement.

Vérifié sur le site de test (Impreza 9.5.1), polices retenues 2,5 s pour rendre l'attente visible : réglage désactivé, flèches, téléphone, LinkedIn et icône du bouton en carrés ; activé, icônes invisibles pendant l'attente puis affichées, texte lisible tout du long. 9 cas construits vérifiés (police d'icônes reconnue ; police de texte, bouton avec texte et icône, police aussi appliquée à un titre, guillemets et flèches ordinaires, police sans font-display : jamais modifiés). Sur une copie de la page d'accueil d'un site en production : seules les polices d'icônes (Font Awesome, Material Icons) passent en block, les trois polices de texte restent en swap ; analyse en 16 ms. Pages du site de test (Elementor, Slider Revolution, formulaires, blocs, carte, boutique, produit) affichées normalement, journal PHP vide.

---

## 1.7.4

27 novembre 2026. Installée en production le 27 novembre.

### Ce qui change

- **Recette « Complianz : bannière de cookies sans bloquer l'affichage » retirée** (ajoutée en 1.7.1). Elle provoquait, à certains chargements, une page qui saute : la bannière de cookies s'affichait un instant **sans ses styles, en haut de la page** (531 px de haut sur ordinateur), poussant tout le contenu vers le bas, puis reprenait sa place (CLS sur ordinateur 0,82 au lieu de 0,04, environ 1 chargement sur 4 ; sur mobile, aucun décalage mesuré). Cause, vérifiée dans le code de Complianz 7.5.7 et constatée image par image sur un site : Complianz affiche sa bannière dès que sa feuille de style est téléchargée, avant qu'elle soit appliquée ; avec le chargement sans blocage, il existe un court moment où la feuille est téléchargée mais pas encore appliquée. La vérification faite en 1.7.1 avait manqué ce cas. Une recette activée qui n'existe plus est simplement ignorée : rien à faire après la mise à jour.
- Réglage « Feuilles chargées sans bloquer l'affichage » : description corrigée. Seulement pour les feuilles d'éléments cachés jusqu'à une action du visiteur (fenêtre, menu) ; jamais pour un élément qu'un script affiche de lui-même au chargement (bannière de cookies, avis).

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

- Ordinateur : plus de chargement où la page saute (CLS stable vers 0,04).
- Mobile et ordinateur : premier affichage un peu plus tard, comme avant la 1.7.1 (la feuille de la bannière bloque de nouveau l'affichage). Sur le site mesuré, le premier affichage mobile était passé de 1,67 s à 1,04 s avec la recette ; s'attendre à revenir vers 1,6 s.

### Mesuré en production (27 novembre)

Page d'accueil, AnalysePerf, 3 passages par mesure, et 20 chargements de contrôle sur ordinateur (Chrome, 1350 × 940, sans cache du navigateur).

- **Page qui ne saute plus** : CLS sur ordinateur de 0,036 sur les 20 chargements de contrôle (avant : 0,82 environ 1 chargement sur 5) ; score ordinateur 100 sur les 3 passages.
- Premier affichage mobile revenu à 1,67 s (1,04 s avec la recette retirée), comme prévu.
- **Recette du site régénérée avec l'assistant** (« Repartir de zéro ») : elle garde jQuery, le script du thème et ses réglages, et les petits scripts de l'en-tête. La recette « Impreza : animations et compteurs » faisait alors double emploi et ajoutait d'autres scripts du thème au chargement (fenêtres, carrousel, diaporama) : **désactivée**, sans perte d'affichage relevée par l'assistant.

| Accueil | Recette du site + « animations et compteurs » | Recette du site seule |
|---|---|---|
| Mobile : score | 85 (85 à 89) | **88 (87 à 89)** |
| Mobile : TBT | 533 ms (405 à 536) | **432 ms (421 à 459)** |
| Scripts au chargement | 8 (130 Ko) | **5 (104 Ko)** |
| Ordinateur : score / CLS | 100 / 0,036 | 100 / 0,034 à 0,036 |
| Erreurs dans la console | 0 | 0 |

Conseils qui en découlent, valables sur tout site :

- Après avoir généré une recette du site, **désactiver les recettes de thème « larges »** (celles qui gardent jQuery et tout le script du thème, marquées « Un peu moins rapide ») si la recette du site garde déjà les mêmes scripts ; garder les recettes très légères (« Sans coût notable »).
- **Désactiver les recettes de services absents du site** (exemple constaté : recette « Google AdSense » activée sur un site sans publicité) : sans effet, elles brouillent la lecture.
- Reste visible un instant au chargement : le texte dans une police de remplacement et les icônes en petits carrés, le temps que les polices arrivent (environ 0,1 s sur ordinateur). Ce n'est pas un décalage de mise en page compté, et cela ne change pas les scores.

---

## 1.7.3

26 novembre 2026. Installée en production le 26 novembre.

### Ce qui change

- **Recalcul des positions jamais pendant le chargement** (réglage « Dessiner les sections du bas au défilement ») : le recalcul ajouté en 1.7.2 pouvait se produire dès le chargement, sans aucun défilement. Il n'a plus lieu qu'une fois que le visiteur a fait défiler la page d'au moins un écran (le haut de page n'est plus visible). **Correction du 27 novembre** : le saut de page constaté sur ordinateur (CLS 0,81) avait d'abord été attribué à ce recalcul ; la cause réelle était la recette Complianz de la 1.7.1 (voir 1.7.4). Ce changement reste utile par précaution. Vérifié sur le site de test : aucun recalcul au chargement ; compteurs et blocs animés des sections du bas toujours déclenchés à l'arrivée, sur ordinateur (défilement lent et rapide) et sur mobile.

### Nouveaux réglages

Aucun.

### Effet attendu sur les mesures

- Ordinateur : CLS revenu au niveau de la 1.7.1 (environ 0,04) avec « Dessiner les sections du bas au défilement » activé. À vérifier avec AnalysePerf (plusieurs passages : le décalage de la 1.7.2 n'apparaissait pas à chaque passage).
- Mobile : aucun changement.

---

## 1.7.2

26 novembre 2026. Installée en production le 26 novembre. **Recul sur ordinateur** (bannière qui bouge au chargement, CLS 0,81) quand « Dessiner les sections du bas au défilement » est activé : corrigé en 1.7.3.

### Ce qui change

- **Recettes plus faciles à comprendre** (section Compatibilité) : chaque recette indique maintenant, en deux lignes, ce qui se passe quand elle est **activée** et quand elle est **désactivée** ; la ligne qui correspond à l'état actuel de l'interrupteur est mise en avant et change dès qu'on clique. Une étiquette à côté du nom donne son effet sur la vitesse : « Affichage plus rapide », « Sans coût notable » ou « Un peu moins rapide » (des scripts s'exécutent pendant le chargement, en échange d'une page qui fonctionne sans attendre). Les mots-clés ajoutés, les pages concernées et la version vérifiée sont rangés dans « Détails techniques », replié. La recette du site (assistant) suit la même présentation.
- Une recette dont le plugin ou le thème installé est plus récent que la version vérifiée l'indique maintenant par un avertissement visible, avec les deux versions.
- **Compteurs et animations des sections du bas qui ne se déclenchaient pas** (réglage « Dessiner les sections du bas au défilement ») : les sections du bas ont une hauteur d'attente (600 px) tant qu'elles ne sont pas dessinées. Beaucoup de scripts d'animation au défilement (compteurs, apparitions de blocs, d'articles) mémorisent au chargement la position des éléments, faussée par ces hauteurs d'attente : le déclenchement arrivait trop tard, et un compteur restait à 0 ou un bloc animé restait vide tant que le visiteur ne l'avait pas dépassé puis n'était pas remonté. Constaté sur un site, reproduit sur le site de test (page avec 14 sections avant le compteur : position mémorisée 3 676 px au lieu de 2 588 px). Correction : quand une section du bas est dessinée et change de hauteur, Celeris prévient la page comme lors d'un redimensionnement de la fenêtre, et ces scripts recalculent leurs positions. Vérifié sur le site de test (thème Impreza), sur ordinateur et sur mobile, avec et sans recettes, défilement lent et rapide : compteur et blocs animés déclenchés à l'arrivée, aucune erreur JavaScript, 2 à 8 recalculs par visite. Les recettes n'y changeaient rien : la cause était dans les sections au-dessus.
- Recette Impreza renommée « **Impreza : en-tête, écrans tactiles et sections animées** » (auparavant « en-tête et écrans tactiles ») : son nom ne disait pas qu'elle laisse aussi dessinées les sections avec des compteurs ou des animations Impreza.

### Nouveaux réglages

Aucun.

### Conseil pour les essais

Si « Dessiner les sections du bas au défilement » a été désactivé à cause de compteurs ou d'animations qui ne se déclenchaient pas : le **réactiver** après installation, puis faire défiler la page d'accueil d'un trait jusqu'en bas, sans remonter, sur ordinateur et sur mobile.

### Effet attendu sur les mesures

Aucun sur les scores : le recalcul n'a lieu qu'au défilement, après le chargement. Réactiver le réglage retrouve son gain (moins de travail de mise en page au chargement, surtout sur mobile).

---

## 1.7.1

26 novembre 2026. Installée en production le 26 novembre.

### Ce qui change

- **Image principale mieux trouvée** (réglage existant « Charger l'image principale en premier ») : une bannière dont l'image de fond est déclarée dans une feuille du site que Celeris a lui-même placée dans la page (petite feuille intégrée, CSS réduit) n'était pas reconnue. Conséquences corrigées : l'image de fond de la bannière n'était pas préchargée en priorité, et les images situées après le premier sous-titre pouvaient être chargées tout de suite au lieu d'être différées (audit « Defer offscreen images »). Constaté sur un site local sous Impreza : image d'un article du portfolio (75 Ko) chargée immédiatement, fond de la bannière non préchargé ; les deux sont corrigés.
- **Nouveau réglage « Feuilles chargées sans bloquer l'affichage »** (section CSS et JavaScript, vide par défaut) : la page s'affiche sans attendre les feuilles de style listées (mots-clés de leur adresse ou identifiant). Réservé aux feuilles d'éléments cachés à l'ouverture de la page (bannière de cookies, fenêtre, menu), sinon un élément pourrait apparaître un instant sans ses styles. En général rempli par une recette.
- **Nouvelle recette « Complianz : bannière de cookies sans bloquer l'affichage »** (vérifiée sur Complianz 7.5.7 ; **retirée en 1.7.4** : elle faisait parfois sauter la page) : la feuille de la bannière de cookies était la seule qui bloquait encore l'affichage. Complianz garde sa bannière cachée jusqu'à ce que cette feuille soit appliquée : la charger sans blocage ne montre jamais une bannière sans styles.

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Feuilles chargées sans bloquer l'affichage | CSS et JavaScript | vide | **Défaut** : laisser les recettes le remplir |
| Recette « Complianz : bannière de cookies sans bloquer l'affichage » | Compatibilité | désactivée | **Activer** si le site utilise Complianz, puis vérifier que la bannière s'affiche normalement (sans styles manquants) |

### Effet attendu sur les mesures

- Recette Complianz activée : audit « Eliminate render-blocking resources » résolu quand la bannière était la dernière feuille bloquante ; premier affichage plus tôt sur mobile. Mesuré sur la page d'accueil d'un site local (Chrome, mobile ralenti avec le profil d'AnalysePerf : latence 562 ms, 1,47 Mbit/s, processeur 4 fois plus lent, 5 passages) : **FCP médian 2,09 s → 1,63 s**, bannière jamais affichée sans ses styles. Sur une page dont l'élément principal est un titre (et non la bannière), le LCP devrait gagner autant : à mesurer.
- Image principale mieux trouvée : LCP plus tôt quand il s'agit d'une image de fond de bannière ; moins d'images hors écran chargées au départ.
- Ailleurs : aucun.

---

## 1.7.0

26 novembre 2026. Installée en production le 26 novembre.

### Ce qui change

- **Barre de recherche** en haut de l'écran de Celeris : taper un mot (ex. « WebP », « jQuery », « polices ») liste les réglages et informations correspondants, toutes sections confondues ; un clic (ou Entrée) ouvre la section et met le réglage en évidence. Sans accents ni majuscules, quelques équivalences anglaises (lazyload, preload, defer…). Raccourcis : « / » ou Ctrl+K.
- **Diagnostic corrigé** : quand la page était déjà en cache, les temps « sans cache » et « avec cache » étaient identiques (la même requête servait aux deux). Le temps sans cache est maintenant mesuré par une requête qui contourne le cache (page générée, jamais enregistrée).
- **Images existantes en WebP** (nouveau réglage, section Médias, désactivé par défaut) : une copie WebP de chaque photo JPEG déjà présente dans la médiathèque est créée en arrière-plan à côté d'elle (`photo.jpg.webp`), et gardée seulement si elle est au moins 5 % plus légère. Le serveur l'envoie **à la même adresse** aux navigateurs qui acceptent le WebP, le JPEG aux autres (anciens Safari) : aucune modification des pages, de la mise en page ni du cache, et les images de fond déclarées en CSS (bannières) sont aussi concernées. Apache et LiteSpeed : règles écrites dans le bloc Celeris du `.htaccess` ; nginx : règles à copier depuis la section Cache. Un contrôle sous le réglage vérifie que le serveur envoie bien les copies. Bouton « Supprimer les copies WebP » pour revenir en arrière. Inutile si une extension d'images (ShortPixel, Imagify, EWWW…) sert déjà le WebP.
- **Assistant de compatibilité** (section Compatibilité) : trouve sur le site lui-même les scripts à ne pas retarder, **quels que soient le thème et les extensions**, y compris ceux sans recette livrée (extensions maison, thème enfant). Celeris propose une page par type de page du site (accueil, dernier contenu de chaque type, listes, puis des pages qui couvrent les éléments différents utilisés dans les contenus : codes courts, blocs, formulaires, contenus intégrés), avec la raison de chaque proposition ; on coche celles à vérifier (20 au plus, durée estimée affichée), on peut en ajouter, puis on clique sur « Analyser » ; chaque page est affichée dans le navigateur, sans aucun geste, en largeur ordinateur puis mobile, sans puis avec les scripts retardés. Si des éléments manquent ou bougent, ou si des erreurs JavaScript apparaissent, l'assistant cherche les scripts responsables par élimination et propose une **recette du site**, que l'on active comme une recette livrée. Rien n'est modifié sur le site sans cette activation. Une à deux minutes par page, onglet ouvert. Seul l'affichage sans geste est comparé : vérifier ensuite les menus et les formulaires. Option « Repartir de zéro : ignorer les recettes déjà activées » : pour remplacer des recettes larges par le strict nécessaire (désactiver ensuite ces recettes). Essai sur un site local sous Impreza avec Slider Revolution (3 pages, 3 min) : avec les recettes livrées actives, rien à ajouter (aucune fausse alerte) ; sans elles, l'assistant garde 8 scripts au lieu de tout le dossier du thème (le carrousel, le script regroupé du thème et ses réglages, jQuery, et les 3 scripts du diaporama). **Attention** : la recette du site s'applique à toutes les pages, alors que certaines recettes livrées ne s'appliquent qu'aux pages qui en ont besoin ; sur les pages sans animation ni diaporama, elle peut donc garder un peu plus de JavaScript au chargement.
- **Écran de l'assistant plus clair** : explication en tête (« À quoi sert-il ? », trois étapes, ce qu'il faut savoir), avertissement si « Retarder les scripts » est désactivé (l'assistant n'a alors rien à trouver), pages proposées cochables avec la raison de chaque proposition, nombre de pages et durée estimée, barre de progression, verdict par page avec une icône (« rien à changer », « N scripts à ne pas retarder », « analyse impossible ») et différences en liste, étape suivante expliquée. Pas de bouton « Enregistrer » quand il n'y a rien à garder ; une analyse arrêtée garde le résultat des pages déjà analysées.
- **Écran de Celeris toujours à jour** : ses fichiers (styles et scripts) portent aussi leur date de modification ; une mise à jour de l'écran est prise en compte aussitôt, sans vider le cache du navigateur (auparavant, l'ancien écran pouvait rester affiché jusqu'à un changement de numéro de version).
- **Servir l'ancienne copie pendant sa régénération** (nouveau réglage, section Cache, désactivé par défaut) : une page arrivée au bout de sa durée de vie reste servie aux visiteurs, aussitôt, jusqu'à ce que le préchargement la régénère (2 heures au plus, jamais plus que la durée de vie). Auparavant, elle était supprimée, puis générée pendant la visite du premier visiteur. Comme les pages sont souvent mises en cache en même temps (après un vidage), elles expirent ensemble : le serveur devait alors générer beaucoup de pages pour les visiteurs en même temps que le préchargement, et toutes les réponses ralentissaient, même celles des pages encore en cache. Seulement avec le préchargement automatique ; une page qui contient des jetons de sécurité n'est jamais servie expirée. En-tête de diagnostic `X-Celeris-Cache: STALE` pour une copie expirée servie.
- **Préchargement plus doux pour le serveur** : après chaque page, un temps de repos égal à la moitié de sa durée de génération, et égal à toute sa durée quand elle a été deux fois plus lente que d'habitude (serveur occupé par des visiteurs ou une autre tâche). Sur un serveur lent (pages de plus de 2 s), une seule page à la fois : auparavant, plus les pages étaient lentes, plus le préchargement en demandait en parallèle (jusqu'à 3), ce qui chargeait encore le serveur. Sur un serveur rapide, vitesse inchangée.

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Images existantes en WebP | Médias | désactivé | **Activer si aucune extension d'images ne sert déjà le WebP**, puis attendre la fin de la conversion (écran Médias) avant de mesurer |
| Assistant de compatibilité (recette du site) | Compatibilité | aucune recette | **Avec « Retarder les scripts » : lancer l'analyse sur les pages proposées** (une par type de page : accueil, article, produit, page avec diaporama, formulaire, carte…), en ajoutant les pages importantes qui manquent, puis activer la recette proposée, enregistrer et vérifier les pages. À refaire après l'ajout d'une extension ou un changement de thème |
| Servir l'ancienne copie pendant sa régénération | Cache | désactivé | **Activer**, avec le préchargement automatique. Effet : plus de réponse lente quand les pages expirent ; en contrepartie, un contenu modifié en dehors de WordPress (stock, données externes) peut apparaître jusqu'à 2 heures plus tard. Les modifications faites dans WordPress vident toujours les pages concernées aussitôt |

### Effet attendu sur les mesures

- Images existantes en WebP : audit « Serve images in next-gen formats » résolu pour les images de la médiathèque ; poids des photos réduit d'environ 25 à 50 % (bannière d'accueil comprise, même en image de fond) ; LCP plus tôt sur mobile quand l'élément principal est une image.
- Recette du site activée : affichage juste sans geste sur les pages analysées (moins de décalages, éléments visibles dès l'arrivée), avec un peu plus de JavaScript au chargement (les scripts gardés).
- « Servir l'ancienne copie pendant sa régénération » et préchargement plus doux : moins de passages isolés très lents (réponse du serveur de plusieurs secondes, score effondré sur un seul passage) quand la mesure tombe pendant l'expiration des pages ou un préchargement. Les mesures habituelles ne changent pas. Le préchargement complet d'un site lent prend plus de temps.
- Barre de recherche, Diagnostic, écran de l'assistant : aucun effet sur les mesures (administration seulement).
- Ailleurs : aucun.

---

## 1.6.1

25 novembre 2026. Installée en production le 25 novembre au soir.

### Ce qui change

- **Nouvelle section « Compatibilité »** :
  - liste des modules automatiques actifs (sécurité : panier, consentement…) ;
  - **recettes** : listes de mots-clés toutes prêtes pour un plugin, un thème ou un service, livrées avec Celeris. Elles sont **proposées** (plugins et thème présents sur le site, services courants), jamais appliquées d'office : on les active d'un clic, on enregistre, on vérifie les pages. Les mots-clés ajoutés s'affichent sous chaque réglage concerné ; désactiver une recette les retire, sans toucher à ce qui a été saisi à la main ;
  - recettes livrées, chacune testée sans geste du visiteur, avec et sans elle :
    - **Elementor : images de fond** (très légère) ;
    - **Elementor : animations et widgets** (éléments animés invisibles, compteurs à 0 sans elle), seulement sur les pages construites avec Elementor ;
    - **Astra : en-tête sur mobile** (sinon les mobiles reçoivent l'en-tête « ordinateur » depuis le cache) ;
    - **WooCommerce : galerie des produits** (sinon l'image produit reste invisible), seulement sur les pages produit ;
    - **Google Analytics**, **Google Tag Manager / gtag.js**, **Google reCAPTCHA** (mêmes exclusions que les « exclusions en un clic » de WP Rocket) ;
    - **Forminator** (formulaire masqué sans elle), **WPForms Lite** (champ anti-spam visible sans elle), **Spectra** (blocs animés invisibles sans elle), **MetaSlider**, **WP Go Maps** (carte en haut de page) ;
    - services : **Cloudflare Turnstile**, **Adobe Fonts**, **Google AdSense**, **Google Maps** ;
    - **Post Views Counter** (1.8.3) : visites sans geste comptées avec les modes « JavaScript » ou « REST API » de l'extension. **Attention, indépendamment de Celeris** : dans son mode « PHP », par défaut, les visites servies depuis le cache ne sont jamais comptées (même chose avec WP Rocket) : choisir le mode « JavaScript » dans les réglages de Post Views Counter ;
    - **Slider Revolution** (6.8.1, diaporamas du moteur 6) : sans elle, avec les scripts retardés, le diaporama est masqué et sans hauteur jusqu'au premier geste (premier écran vide, puis contenu repoussé : décalage de mise en page) ; seulement sur les pages avec un diaporama ;
    - **Impreza** (9.5.1) : « en-tête et écrans tactiles » (très légère) et « animations et compteurs » (éléments animés invisibles et compteurs figés sans elle), seulement sur les pages qui en contiennent ;
    - **Astra** allégée : seulement le minuscule script prévu par le thème pour les pages en cache ;
    - vérifiés sans recette nécessaire : Wordfence, ShortPixel Image Optimizer (réglages par défaut), AltText.ai, FluentSMTP, UpdraftPlus, Duplicate Page, All in One SEO, Contact Form 7, Fluent Forms, Kadence Blocks (gratuit), thèmes Hello Elementor, Kadence, GeneratePress, OceanWP, Smart Slider 3 ;
  - une recette peut ne s'appliquer qu'aux pages qui en ont besoin (indiqué sous la recette) : ailleurs, les scripts restent retardés ;
  - import des réglages de WP Rocket : ses « exclusions en un clic » activent ces recettes au lieu de recopier des mots-clés.
- **Plugin indépendant des thèmes** :
  - le module du thème Impreza est retiré : Celeris ne contient plus de réglage propre à un thème. Sur un site qui utilisait ce thème avec le retardement des scripts, **activer les recettes Impreza** (section Compatibilité), sinon les animations et compteurs n'apparaissent qu'au premier geste ;
  - le code WooCommerce est regroupé dans son module (aucun changement visible).
- **WooCommerce** :
  - mode « Bientôt disponible » : à l'ouverture de la boutique, tout le cache est vidé (des pages restaient « Bientôt disponible ») ;
  - un visiteur muni du lien de prévisualisation privé n'est plus jamais servi depuis le cache, et sa page (le vrai site) n'est plus enregistrée puis montrée à tous avant l'ouverture.
- **Bannières de cookies** (module automatique) : CookieYes, Cookie Notice, tarteaucitron.js, Real Cookie Banner et Axeptio ne sont jamais retardées. Avec les scripts retardés, les bannières de CookieYes et de Cookie Notice n'apparaissaient pas tant que le visiteur ne bougeait pas.
- **Scripts marqués « ne pas optimiser »** par leur plugin (attributs `data-nowprocket`, `data-no-optimize`, `nitro-exclude`…) : désormais jamais retardés ni modifiés, comme le demandent leurs auteurs (souvent des bannières de cookies ou des scripts indispensables au premier affichage).
- **Impreza / UpSolution Core** (module automatique) : modifier un en-tête, un bloc réutilisable, un modèle ou les options du thème vide tout le cache ; une page avec un élément à affichage conditionnel non affiché n'est pas mise en cache (sinon la version d'un visiteur serait servie à tous).
- **Sites multilingues** : avec **Polylang** ou **TranslatePress**, modifier une page vide aussi ses traductions et l'accueil de chaque langue (auparavant, les versions traduites restaient anciennes).
- **« Différer aussi jQuery » et scripts « async »** : un script qui dépend de jQuery et que son plugin charge en `async` s'exécute désormais après jQuery. Auparavant, selon l'ordre d'arrivée des fichiers, il pouvait s'exécuter avant et échouer (« jQuery is not defined ») : constaté avec **Slider Revolution**, diaporama non démarré, même sans retarder les scripts. Ce réglage était actif en production le 25/11.
- **« Différer aussi jQuery » plus tolérant** : un script du thème ou d'une extension qui utilise jQuery sans le déclarer (oubli fréquent dans les thèmes enfants) est désormais placé après jQuery. Auparavant, il s'exécutait avant lui et échouait (« jQuery is not defined », note « Bonnes pratiques » diminuée) ; constaté sur un thème enfant en production le 25/11.
- **Scripts retardés et jQuery différé** : un script en ligne qui utilise jQuery s'exécute désormais après jQuery au premier geste (erreur « jQuery is not defined » corrigée, constatée avec Forminator).
- **« Différer aussi jQuery »** corrigé : le code écrit dans la page qui utilise jQuery s'exécute désormais après jQuery, dans le même ordre. Auparavant, il pouvait échouer (erreur « jQuery is not defined » dans la console), par exemple sur les pages Elementor. Ce réglage était actif en production le 25/11.
- **Polices Google hébergées sur le site, aussi quand le thème les recopie dans son propre CSS** (réglage existant « Héberger les polices Google sur le site ») : un thème comme Impreza, avec son option « Merge Google Fonts styles into single CSS file », écrit les polices Google directement dans son fichier CSS regroupé ; elles étaient encore téléchargées chez Google (environ 100 Ko et une connexion de plus vers un autre serveur, coûteuse sur mobile). Elles sont maintenant copiées sur le site. La première visite après le changement utilise encore Google et n'est pas mise en cache ; dès la suivante, tout vient du site.
- **Polices du thème préchargées** (réglage existant « Précharger les polices Google hébergées ») : les polices Google recopiées dans le CSS d'un thème, désormais hébergées sur le site, sont aussi préchargées (caractères latins, graisses normale et grasse, 4 fichiers au plus). Sur un mobile ralenti (site de test, Impreza) : police reçue vers 0,7 s au lieu de 1,4 à 1,6 s, avant le premier affichage, donc plus de changement de police qui décale le texte ; en contrepartie, premier affichage retardé d'environ 0,2 s (1,0 s au lieu de 0,8 s). **À mesurer en production en comparant le réglage activé et désactivé.**
- **Cache séparé pour les mobiles** (nouveau réglage, section Cache, désactivé par défaut) : chaque page a une version mobile, servie aux téléphones et tablettes, et une version ordinateur. Utile quand une extension ou le thème affiche un contenu différent selon l'appareil (fonction PHP `wp_is_mobile()`), sinon la version du premier visiteur était servie à tous. Les mobiles sont reconnus comme le fait WordPress ; le préchargement, le vidage, la liste des pages en cache, le diagnostic et les règles nginx en tiennent compte. L'import des réglages de WP Rocket reprend son option « Fichiers de cache séparés pour mobiles ».
- **Image principale en image de fond** (réglage « Charger l'image principale en premier ») : la bannière du haut de page est désormais aussi trouvée quand son image de fond est déclarée dans une feuille de style écrite dans la page, pour une classe ou un identifiant de la bannière (cas des constructeurs de pages qui écrivent les réglages de chaque section dans la page). Elle est alors préchargée en priorité, et les images situées après le premier sous-titre restent différées. Auparavant, seul un fond écrit dans l'attribut `style` de l'élément était reconnu. Ce mécanisme est générique : il remplace notamment ce que faisait l'ancien module Impreza.
- **Activation d'un plugin ou changement de thème** : la configuration du cache est réécrite une seconde fois à la visite suivante, pour tenir compte du plugin qui vient d'être activé.
- **Nettoyage de la base** : les contenus d'un plugin désactivé (commandes d'une boutique, par exemple) ne sont jamais supprimés.

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Cache séparé pour les mobiles | Cache | désactivé | Activer si une extension ou le thème produit un HTML différent sur mobile (`wp_is_mobile()`) : sinon la version du premier visiteur (mobile ou ordinateur) est servie à tous. WP Rocket avait l'équivalent actif en production le 25/11. Sur nginx, recopier les règles de l'écran Outils après l'avoir changé |
| Recettes de services (Google Analytics, Tag Manager / gtag.js, reCAPTCHA) | Compatibilité | aucune activée | **Pour comparer avec WP Rocket : activer celles des services qu'il excluait** (le 25/11 : Google Analytics, Tag Manager et reCAPTCHA), seulement si le site les utilise |
| Recettes de plugins et de thèmes (Elementor, Astra, WooCommerce…) | Compatibilité | aucune activée | Activer celles proposées pour le site **si l'élément concerné est visible en haut des pages** (animations, carrousel, galerie produit) ; vérifier l'affichage sans bouger la souris |

Le réglage « Exclusions automatiques des modules de compatibilité » n'a plus d'effet pour l'instant : aucun module n'en ajoute (la bannière de consentement reste toujours exclue du retardement).

### Effet attendu sur les mesures

- Sur un site qui utilisait le module Impreza : sans recette, moins de JavaScript exécuté au chargement (temps d'exécution, JS inutilisé), comme avec WP Rocket, mais animations au premier geste ; avec les recettes Impreza, affichage juste sans geste, jQuery au chargement seulement sur les pages animées.
- Polices Google recopiées dans le CSS d'un thème : plus de connexion vers Google pour les polices ; polices arrivées plus tôt sur mobile, donc moins de texte qui change de police (CLS) et premier affichage potentiellement plus rapide. À vérifier par une mesure **après la fin du préchargement**.
- Bannière en image de fond déclarée dans une feuille de style de la page : LCP plus tôt (image préchargée en priorité dès le `<head>`), images hors écran différées (audit « Defer offscreen images »).
- Recettes Google activées : les statistiques et la protection des formulaires s'exécutent au chargement, comme avec WP Rocket ; un peu plus de JavaScript au chargement que sans recette, mais des mesures comparables.
- Recettes de plugins et de thèmes : affichage juste sans interaction (moins de décalages de mise en page, image principale visible) ; un peu plus de JavaScript au chargement, seulement sur les pages concernées.
- « Différer aussi jQuery » : plus d'erreur JavaScript dans la console sur les pages concernées.
- Ailleurs : aucun.

### Mesures sur un site de test local (25/11)

Site de test sous Impreza 9.5.1 (UpSolution Core, WPBakery, Slider Revolution 6.8.1, Complianz, Contact Form 7, All in One SEO), sur un PC sous Laragon, sans CDN. Mesures Lighthouse 12.8.2 (outil interne AnalysePerf et Lighthouse lancé à la main), ralentissement « réel » appliqué par Chrome (mobile : réseau et processeur ralentis 4 fois), 3 ou 4 passages, page d'accueil. Ce sont des mesures de laboratoire sur un poste local : elles donnent le sens et l'ordre de grandeur de l'écart, pas les valeurs de GTmetrix en production.

Configurations comparées :
- **origine** : cache, scripts différés, jQuery différé, CSS minifié, sans retardement des scripts ni CSS réduit ;
- **C** (conseillée) : origine + « Retarder les scripts jusqu'à la première interaction » + recettes « Impreza : en-tête et écrans tactiles », « Impreza : animations et compteurs » et « Slider Revolution : diaporamas » + « Retirer le CSS inutilisé », avec « Charger les feuilles complètes à la première interaction » **désactivé**.

| Accueil, mobile | Origine | Configuration C |
|---|---|---|
| Score Performance | 78 à 82 | **87 à 92** |
| LCP | 2,85 à 3,13 s | **2,65 à 2,70 s** |
| TBT | 454 à 533 ms | **205 à 339 ms** |
| Speed Index | 2,31 à 2,77 s | **2,14 à 2,32 s** |
| FCP | 1,70 à 2,12 s | 1,73 à 1,96 s |

Sur ordinateur : score 98 à 100 dans les deux cas, LCP de 0,44 à 0,70 s (écart dans le bruit de mesure).

Affichage sans aucun geste (53 pages, mobile et ordinateur, comparées une à une à la configuration d'origine) : premier écran identique avec la configuration C, aucune erreur JavaScript ; menus, carrousel, diaporama et formulaire fonctionnent au premier geste. Sans les recettes, le retardement des scripts casse l'affichage (éléments animés invisibles, effets au survol inactifs, carrousel et diaporama non démarrés) : **les recettes proposées pour le site sont à activer en même temps que le retardement**. Avec « Charger les feuilles complètes à la première interaction », l'affichage local est le même qu'avec C : ce réglage n'apporte rien de visible ici et reste déconseillé (suspecté de la bande blanche de GTmetrix).

Sur mobile, l'élément principal (LCP) est le texte de la bannière de cookies Complianz dans les deux configurations : il dépend du moment où son script s'exécute (jamais retardé par Celeris).

### En production

Sur un site réel, la version 1.6.1 a nettement amélioré les mesures mobiles par rapport à la 1.6.0 (score, temps de blocage et décalages de mise en page), en même temps que des corrections propres à ce site.

**Décalages et erreurs qui ne viennent pas de Celeris** :
- **bannière Complianz avec l'animation « Glissement »** (Complianz → Bannière de cookies → Apparence → Animation) : la bannière remonte depuis le bas en changeant sa position à chaque image ; chaque image compte comme un décalage de mise en page (CLS d'environ 0,15 sur mobile à elle seule). Les animations « Fondu » ou « Aucune » ne provoquent aucun décalage ;
- **script d'un thème enfant qui utilise jQuery sans le déclarer comme dépendance** (`wp_enqueue_script(…, array(), …)` au lieu de `array('jquery')`) : avec « Différer aussi jQuery », il s'exécutait avant jQuery (erreur « jQuery is not defined » dans la console, note « Bonnes pratiques » diminuée, et son travail n'était pas fait). Celeris corrige désormais l'ordre lui-même ; mieux vaut aussi corriger la dépendance dans le thème.

**Piège de mesure constaté** : une mesure lancée pendant la reconstruction du cache après un changement de réglages (environ 6 minutes pour 53 pages sur ce poste, où le site et le navigateur de mesure partagent le même processeur) a donné sur mobile un score de 65 et un LCP de 11,8 s, avec des passages très dispersés (LCP de 2,7 à 13,1 s). Remesurée après la fin du préchargement : 88 à 92. **Toujours attendre la fin du préchargement** (en-tête `X-Celeris-Cache: HIT` sur les pages mesurées) et se méfier des passages dispersés.

---

## 1.6.0

24 novembre 2026. Version en production lors des relevés GTmetrix du 25 novembre (9 h 20 à 9 h 50).

### Ce qui change

- **Images** : quand la bannière ou l'image principale est en haut du contenu, les images situées après le premier sous-titre sont toujours chargées en différé. Auparavant, une bannière en image de fond laissait charger tout de suite les premières images du contenu, hors de l'écran (audit « Defer offscreen images »).
- **Scripts retardés** : au premier geste du visiteur, les scripts s'exécutent par petites tranches au lieu d'un seul bloc ; la page ne se fige plus (audit « Avoid long main-thread tasks », INP).
- **Formats WebP / AVIF** : les tailles d'image créées par WordPress pour les **nouvelles** photos peuvent être enregistrées en WebP ou AVIF.
- **Module Impreza revu** : le JavaScript du thème n'est plus gardé au chargement que sur les pages qui contiennent des éléments animés ou des compteurs (module retiré en 1.6.1).

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Format des tailles d'image créées par WordPress (original, WebP, AVIF) | Médias | original | Défaut ; à tester sur un site de développement |

### Effet attendu sur les mesures

- « Defer offscreen images » : moins d'images signalées sur les pages à bannière en image de fond.
- INP et réactivité au premier geste : meilleurs quand beaucoup de scripts sont retardés.

---

## 1.5.0

### Ce qui change

- Images de fond chargées à l'approche de l'écran.
- Retrait du CSS inutilisé : possibilité de ne charger les feuilles complètes qu'au premier geste du visiteur.
- Scripts retardés : au premier geste, tous les fichiers sont téléchargés en parallèle (exécution toujours dans l'ordre).
- Les exclusions automatiques des modules peuvent être désactivées (la bannière de consentement reste toujours exclue).

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Chargement différé des images de fond | Médias | non | À tester |
| Charger les feuilles complètes à la première interaction | CSS et JavaScript | non | **Laisser désactivé** (voir « Réglages de référence ») |
| Exclusions automatiques des modules de compatibilité | CSS et JavaScript | oui | À tester désactivé |

### Effet attendu sur les mesures

- Poids de la page et requêtes au chargement en baisse (images de fond, feuilles complètes).
- Avec les feuilles complètes à la première interaction : un outil de mesure qui ne fait aucun geste (GTmetrix, Lighthouse) n'applique jamais les feuilles complètes ; un style manquant peut apparaître sur ses captures.

---

## 1.4.0

### Ce qui change

- Retrait du CSS inutilisé, calculé sur le serveur, sans service externe : chaque page ne reçoit que les règles CSS qui peuvent la concerner ; les feuilles complètes restent chargées sans bloquer l'affichage.

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Retirer le CSS inutilisé (expérimental) | CSS et JavaScript | non | À tester ; vérifier menus, fenêtres, curseurs, animations |
| Classes toujours gardées | CSS et JavaScript | vide | Ajouter une classe si un style manque (élément ajouté par un script) |

### Effet attendu sur les mesures

- Premier affichage plus rapide, audit « Reduce unused CSS » en forte baisse.

---

## 1.3.0 à 1.3.4

### Ce qui change

- **1.3.0** :
  - préchargement automatique et autonome (ne dépend plus des visites), vitesse adaptée à la charge du serveur ;
  - cache navigateur des fichiers statiques (audit « Serve static assets with an efficient cache policy ») ;
  - image principale devinée sans mesures des visiteurs (`fetchpriority="high"` ou préchargement de l'image de fond) ;
  - préchargement des polices Google hébergées localement ;
  - rendu différé des sections du bas de page ;
  - en-tête `Server-Timing` (temps de génération par étape).
- **1.3.1** : optimisations appliquées aussi aux pages d'attente et de maintenance.
- **1.3.2** : petites feuilles de style intégrées dans la page ; bannière Complianz chargée plus tôt.
- **1.3.3** : gros fichiers envoyés par un plugin transmis sans saturer la mémoire ; ordre du script Complianz corrigé.
- **1.3.4** : placement du script Complianz fiabilisé ; règles du cache navigateur réécrites si elles manquent.

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Relancer le préchargement automatiquement | Préchargement | oui | Activer |
| Vitesse du préchargement (plafond) | Préchargement | 45 pages/min | Défaut |
| Cache navigateur des fichiers statiques | Cache | oui | Activer |
| Dessiner les sections du bas au défilement | Médias | non | À tester désactivé (voir « Réglages de référence ») |
| Intégrer les petites feuilles de style | CSS et JavaScript | 10 Ko | Défaut |

### Effet attendu sur les mesures

- LCP et premier affichage meilleurs (image principale prioritaire, polices préchargées, petites feuilles intégrées).
- Audit du cache navigateur résolu.

---

## 1.2.0

### Ce qui change

- Pages contenant un jeton de sécurité (formulaires, panier…) régénérées au plus tard toutes les 10 h ; les autres gardent la durée de vie choisie, qui peut donc être allongée sans risque.
- Mesure des Core Web Vitals des visiteurs (LCP, INP, CLS), sans service externe.
- L'image principale observée chez les visiteurs est chargée en premier.

### Nouveaux réglages

| Réglage | Section | Défaut | Conseil pour les essais |
|---|---|---|---|
| Mesurer les Core Web Vitals des visiteurs | Core Web Vitals | non | Défaut |
| Charger l'image principale en premier | Médias | oui | Activer |

---

## 1.0.0 à 1.1.0

- **1.0.0** : première version (cache de pages, préchargement, minification CSS, scripts différés et retardés, chargement différé des médias, aperçu YouTube, Google Fonts locales, nettoyage de la base, Heartbeat, diagnostic, export et import des réglages).
- **1.0.1 à 1.0.3** : pages « noindex », PHP 8.1, droits des fichiers, pages de panier en double, module WPML.
- **1.1.0** : import des réglages de WP Rocket avec aperçu ; diagnostic du préchargement plus clair.
