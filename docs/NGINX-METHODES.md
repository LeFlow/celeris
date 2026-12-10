# Distribuer les pages en cache avec nginx : méthodes des extensions équivalentes

Compte rendu du 10 décembre 2026 (Celeris 1.70.5).

**Sources.** Seul WP Rocket a été vérifié dans son code (version 3.24.1). Pour les autres extensions, il s'agit de leur fonctionnement public connu, sans lecture de leur code : à vérifier avant d'en tirer une décision pour Celeris.

## Pourquoi nginx pose problème

Sous Apache, une extension peut écrire ses règles dans `.htaccess`, qu'Apache lit à chaque requête : c'est ce que fait Celeris. nginx ne lit aucun fichier du site. Ses règles sont dans la configuration du serveur, que PHP ne peut ni modifier ni recharger. Chaque extension choisit donc l'une des quatre méthodes suivantes.

## 1. Tout par PHP (aucune règle nginx)

nginx passe toutes les requêtes à PHP. Le fichier `advanced-cache.php` (drop-in) envoie la copie en cache avant le chargement de WordPress.

- **WP Rocket** fonctionne ainsi sur nginx (vérifié). Son code n'écrit aucune règle nginx. Il se contente :
  - d'ajouter le paramètre `q` aux paramètres d'adresse acceptés, pour la configuration nginx courante `try_files … /index.php?q=$uri&$args` ;
  - de vider son cache quand l'extension Nginx Helper vide le sien.
- Cache Enabler, WP Fastest Cache et WP Super Cache (mode « simple ») font de même par défaut.
- **Avantages** : rien à configurer. Toutes les règles (cookies, exclusions, durée de vie, en-têtes de sécurité) restent dans PHP.
- **Inconvénient** : PHP démarre à chaque visite. Sur un site en production, sous Apache, nous avons mesuré environ 150 ms de plus qu'un envoi direct par le serveur.

## 2. Fichiers statiques servis par nginx (`try_files`)

L'administrateur ajoute à la configuration nginx un bloc qui cherche la copie HTML sur le disque et l'envoie directement, sinon passe à PHP. Les conditions sont recopiées en règles nginx : méthode GET, pas de paramètres, pas de cookie de connexion, https, mobile. La version compressée est envoyée avec `gzip_static`.

- **WP Rocket** : le projet séparé **Rocket-Nginx** (open source, maintenu par un tiers) fournit ces règles ; elles s'incluent dans la configuration du serveur.
- **W3 Total Cache** écrit un fichier `nginx.conf` à la racine du site, que l'administrateur inclut dans sa configuration puis recharge nginx.
- **WP Super Cache** (mode « expert ») et **Cache Enabler** donnent des règles à copier dans leur documentation.
- **Avantages** : très rapide (aucun PHP), aucun module nginx particulier.
- **Inconvénients** :
  - les règles sont à recopier à la main quand l'extension change (nouveau cookie exclu, mobile…) ;
  - nginx ne connaît pas l'âge des fichiers : une copie expirée reste servie jusqu'au nettoyage ;
  - **les en-têtes de sécurité envoyés par PHP sont perdus**. Il faut les déclarer avec `add_header` dans la configuration.

## 3. Cache de nginx lui-même (FastCGI cache)

C'est nginx qui met en cache la réponse complète de PHP (`fastcgi_cache`). L'extension WordPress ne fait que vider ce cache, soit par le module `ngx_cache_purge`, soit en effaçant les fichiers.

- Méthode utilisée par **Nginx Helper**, et par beaucoup d'hébergeurs et de panneaux de gestion de serveur, souvent avec leur propre extension de vidage.
- **Avantages** :
  - la réponse est gardée telle quelle, **en-têtes de sécurité compris** ;
  - durée de vie gérée par nginx ;
  - très rapide.
- **Inconvénients** :
  - entièrement configuré sur le serveur (clé de cache, exclusions par cookie et par adresse) : impossible sans accès root ;
  - l'extension ne contrôle plus ce qui est mis en cache ;
  - le vidage précis demande un module que nginx n'a pas toujours.

## 4. Un cache placé devant nginx

Varnish, un proxy ou un CDN garde les pages ; une extension (Varnish HTTP Purge, Proxy Cache Purge…) le vide. LiteSpeed Cache suit la même logique, mais avec son propre serveur (LiteSpeed) et non nginx. Ce n'est plus vraiment « distribuer par nginx » : le cache est hors de WordPress et hors de nginx.

## Ce que fait Celeris

Celeris suit la méthode 2, avec trois garde-fous qu'on ne trouve pas, à notre connaissance, dans les approches classiques :

- **Bloc généré par Celeris** (`Nginx::serverSnippet()`), à coller une seule fois, avec les mêmes conditions que le drop-in (cookies refusés, mobile, https, `gzip_static`, préchargement exclu).
- **Interrupteur sans rechargement de nginx** : les règles ne servent les pages que si le fichier `.nginx-on` existe dans le dossier du cache (test `-f` de nginx). Le réglage « Servir par nginx » crée ou supprime ce fichier. On peut donc couper le service direct depuis WordPress, sans toucher au serveur.
- **Contrôle** :
  - Celeris demande l'accueil pour vérifier que nginx sert bien la copie ;
  - il signale quand le bloc collé n'est plus à jour par rapport aux réglages ;
  - il signale les en-têtes de sécurité perdus, avec les lignes `add_header` à ajouter.

## Comparaison rapide

| Méthode | Vitesse | Configuration du serveur | En-têtes de sécurité | Copie expirée |
|---|---|---|---|---|
| 1. Tout par PHP | PHP à chaque visite (~150 ms mesurés sur un hébergeur) | aucune | gardés | gérée |
| 2. `try_files` (Celeris, Rocket-Nginx, W3TC…) | maximale | une fois (à refaire si les règles changent) | perdus, sauf `add_header` | servie jusqu'au nettoyage |
| 3. FastCGI cache | maximale | complète, accès root | gardés | gérée par nginx |
| 4. Cache devant le serveur | maximale | hors du site | selon l'outil | selon l'outil |

## En résumé

Sous nginx, le seul moyen de garder automatiquement les en-têtes de sécurité sans passer par PHP est le FastCGI cache (méthode 3). Il suppose un accès à la configuration du serveur que l'extension ne peut pas donner. L'équivalent de ce que fait Celeris sous Apache depuis la 1.70.5 (un fichier `.htaccess` par copie, lu par le serveur) n'existe pas sous nginx : c'est pourquoi Celeris y propose les lignes `add_header`.
