<?php
/**
 * Pages en cache servies directement par Apache, sans démarrer PHP.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Règles mod_rewrite écrites dans le bloc Celeris du .htaccess
 * (BrowserCache), en tête du fichier, avant celles de WordPress : quand la
 * copie en cache d'une page existe, Apache l'envoie lui-même, sans démarrer
 * PHP ni le drop-in. Sinon, la requête continue comme avant (drop-in, puis
 * WordPress). Même principe que l'extrait nginx (Nginx::serverSnippet()).
 *
 * Mêmes conditions que le drop-in (Engine\Request::bypassReason()), pour ne
 * jamais servir une page qu'il aurait refusée : GET ou HEAD, aucune chaîne
 * de requête (une adresse avec des paramètres ignorés passe par le drop-in),
 * aucun cookie refusé, chemin terminé par « / » sans remontée de dossier,
 * hôte en minuscules sans port, préchargement de Celeris exclu (il doit
 * régénérer une copie expirée, pas la recevoir). Fichiers :
 * <cache>/<hôte><chemin>index[-https][-mobile].html, version .gz envoyée aux
 * navigateurs qui l'acceptent (Content-Encoding: gzip, sans recompression).
 *
 * Différence avec le drop-in : Apache ne connaît pas l'âge des fichiers. Une
 * copie expirée reste servie jusqu'au nettoyage horaire des pages expirées
 * (Purger::purgeExpired()), au plus une heure de plus ; les pages qui
 * contiennent des jetons de sécurité gardent une marge de deux heures
 * (Nonces::safeLifespan()). Les pages enregistrées avec un en-tête
 * X-Robots-Tag ont un autre nom de fichier et restent servies par PHP.
 *
 * Facultatif (réglage apache_direct, désactivé par défaut) et seulement sur
 * un serveur qui lit les .htaccess ; sans mod_rewrite, les blocs <IfModule>
 * sont ignorés et le drop-in sert les pages comme avant ; sans mod_headers,
 * seule la version non compressée est servie par Apache.
 */
final class ApacheServe
{
	/** Cookies refusés : motif sur l'en-tête Cookie complet (nom au début d'un cookie). */
	private const COOKIE_PREFIX = '(^|;\s*)';

	public static function isEnabled(): bool
	{
		$settings = Settings::get();

		return !empty($settings['apache_direct']) && !empty($settings['enabled']);
	}

	/**
	 * Lignes à insérer dans le bloc Celeris du .htaccess (vide si désactivé).
	 *
	 * @return list<string>
	 */
	public static function apacheLines(): array
	{
		if (!self::isEnabled()) {
			return [];
		}

		$config    = Config::build();
		$cacheDir  = untrailingslashit(str_replace('\\', '/', Config::cacheDir()));
		$cacheUrl  = Nginx::cacheUrlPath();
		$file      = '%{HTTP_HOST}%{REQUEST_URI}index%{ENV:CELERIS_HTTPS}%{ENV:CELERIS_MOBILE}.html';
		// « % » ou « $ » dans un chemin (dossier « mon%20site », « $1 ») : mod_rewrite les lirait
		// comme des références (%1, $1) et réécrirait vers un autre fichier, toutes les pages en
		// cache répondant 404. Pas de règles de service : les pages restent servies par PHP.
		if (strpbrk($cacheDir . $cacheUrl, '%$') !== false) {
			return [];
		}
		$cookies   = self::cookiePattern((string) ($config['rejected_cookies_regex'] ?? ''));
		$conditions = [
			"\tRewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$",
			"\tRewriteCond %{QUERY_STRING} =\"\"",
			"\tRewriteCond %{HTTP:Authorization} =\"\"",
			"\tRewriteCond %{REQUEST_URI} /$",
			"\tRewriteCond %{REQUEST_URI} !\\.\\.",
			"\tRewriteCond %{HTTP_HOST} ^[a-z0-9][a-z0-9.-]*$",
			"\tRewriteCond %{HTTP_HOST} !\\.\\.",
			// « ! » à l'intérieur des guillemets : sinon Apache coupe le motif à l'espace (erreur 500).
			"\tRewriteCond %{HTTP_USER_AGENT} \"!" . preg_quote(Engine\Request::PRELOAD_AGENT, '"') . '"',
			// Extension encore installée : un dossier supprimé sans désactivation (FTP, déploiement)
			// ne laisse pas Apache servir indéfiniment des pages qui ne seraient plus jamais vidées.
			"\tRewriteCond \"" . untrailingslashit(str_replace('\\', '/', CELERIS_CACHE_PATH)) . '/src/Engine/PageCache.php" -f',
			// Domaine dont la configuration existe : jamais l'ancien domaine d'un site qui en a changé.
			"\tRewriteCond \"" . untrailingslashit(str_replace('\\', '/', Config::configDir())) . '/%{HTTP_HOST}.php" -f',
		];

		if ($cookies !== '') {
			$conditions[] = "\tRewriteCond %{HTTP_COOKIE} " . $cookies;
		}

		$lines = [
			'# Pages en cache servies par Apache, sans démarrer PHP (réglage « Servir les pages par Apache »).',
			'<IfModule mod_rewrite.c>',
			"\tRewriteEngine On",
			"\tRewriteRule .* - [E=CELERIS_HTTPS:,E=CELERIS_MOBILE:]",
			"\tRewriteCond %{HTTPS} =on [OR]",
			"\tRewriteCond %{SERVER_PORT} =443 [OR]",
			"\tRewriteCond %{HTTP:X-Forwarded-Proto} =https [NC]",
			"\tRewriteRule .* - [E=CELERIS_HTTPS:-https]",
		];

		if (!empty($config['mobile_separate'])) {
			// Même règle que Engine\Request::isMobile() : l'en-tête Sec-CH-UA-Mobile, s'il est présent, décide.
			$lines[] = "\tRewriteCond %{HTTP:Sec-CH-UA-Mobile} =\"\"";
			$lines[] = "\tRewriteCond %{HTTP_USER_AGENT} (Mobile|Android|Silk/|Kindle|BlackBerry|Opera\\ Mini|Opera\\ Mobi)";
			$lines[] = "\tRewriteRule .* - [E=CELERIS_MOBILE:-mobile]";
			$lines[] = "\tRewriteCond %{HTTP:Sec-CH-UA-Mobile} =?1";
			$lines[] = "\tRewriteRule .* - [E=CELERIS_MOBILE:-mobile]";
		}

		// Version compressée, pour les navigateurs qui l'acceptent, seulement avec mod_headers : sans lui,
		// l'en-tête Content-Encoding ne serait pas envoyé et la page arriverait illisible.
		$lines[] = "\t<IfModule mod_headers.c>";
		foreach ($conditions as $condition) {
			$lines[] = "\t" . $condition;
		}
		$lines[] = "\t\tRewriteCond %{HTTP:Accept-Encoding} gzip";
		$lines[] = "\t\tRewriteCond \"" . $cacheDir . '/' . $file . '.gz" -f';
		$lines[] = "\t\tRewriteRule .* \"" . $cacheUrl . '/' . $file . '.gz" [L,E=no-gzip:1,E=CELERIS_SERVED:1]';
		$lines[] = "\t</IfModule>";

		// Version non compressée.
		$lines   = array_merge($lines, $conditions);
		$lines[] = "\tRewriteCond \"" . $cacheDir . '/' . $file . '" -f';
		$lines[] = "\tRewriteRule .* \"" . $cacheUrl . '/' . $file . '" [L,E=CELERIS_SERVED:1]';
		$lines[] = '</IfModule>';

		// En-têtes des copies servies : type, compression, jamais gardées par le navigateur sans vérification.
		// Type et compression seulement pour une copie atteinte par les règles ci-dessus (variable
		// CELERIS_SERVED, renommée REDIRECT_CELERIS_SERVED après la réécriture) : un fichier du même
		// nom déposé ailleurs dans le site n'est jamais servi comme page HTML (1.70.11).
		$lines[] = '<FilesMatch "^index(-https)?(-mobile)?\.html\.gz$">';
		// Par défaut, un fichier compressé à télécharger (sinon mod_mime le donnerait en text/html,
		// octets compressés compris) ; type HTML remis par les en-têtes ci-dessous pour les copies.
		$lines[] = "\tForceType application/gzip";
		// Jamais recompressé par mod_deflate (la variable posée par la règle est renommée après la réécriture).
		$lines[] = "\t<IfModule mod_env.c>";
		$lines[] = "\t\tSetEnv no-gzip 1";
		$lines[] = "\t</IfModule>";
		$lines[] = "\t<IfModule mod_headers.c>";
		foreach (['REDIRECT_CELERIS_SERVED', 'CELERIS_SERVED'] as $variable) {
			$lines[] = "\t\tHeader set Content-Encoding gzip env=" . $variable;
			$lines[] = "\t\tHeader set Content-Type \"text/html; charset=UTF-8\" env=" . $variable;
		}
		$lines[] = "\t</IfModule>";
		$lines[] = '</FilesMatch>';
		$lines[] = '<FilesMatch "^index(-https)?(-mobile)?\.html(\.gz)?$">';
		$lines[] = "\t<IfModule mod_headers.c>";
		$lines[] = "\t\tHeader set Cache-Control \"no-cache\"";
		$lines[] = "\t\tHeader merge Vary Accept-Encoding";
		if (!empty($config['mobile_separate'])) {
			// Même liste que PHP (PageCache::serve()) : un proxy ou un CDN garde une copie par appareil.
			$lines[] = "\t\tHeader merge Vary User-Agent";
			$lines[] = "\t\tHeader merge Vary Sec-CH-UA-Mobile";
		}
		if (!empty(Settings::get()['debug_header'])) {
			$lines[] = "\t\tHeader set X-Celeris-Cache HIT";
			$lines[] = "\t\tHeader set X-Celeris-Server apache";
		}
		$lines[] = "\t</IfModule>";
		$lines[] = '</FilesMatch>';

		return $lines;
	}

	/**
	 * Motif Apache des cookies refusés, à partir du motif PHP « #^(?:a|b)# ».
	 */
	private static function cookiePattern(string $regex): string
	{
		if (preg_match('/^#\^\(\?:(.*)\)#$/', $regex, $match) !== 1 || $match[1] === '') {
			return '';
		}

		// Les noms sont échappés par preg_quote() : la syntaxe est compatible avec PCRE d'Apache.
		// Condition inversée (« ! ») à l'intérieur des guillemets.
		return '"!' . self::COOKIE_PREFIX . '(' . str_replace(['"', ' '], '', $match[1]) . ')"';
	}
}
