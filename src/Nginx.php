<?php
/**
 * Extrait de configuration nginx.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Génère les règles nginx qui servent les pages en cache sans démarrer PHP.
 *
 * Facultatif : sans ces règles, le drop-in sert le cache depuis PHP.
 * Inactives tant que le fichier témoin de NginxServe est absent (réglage
 * nginx_direct désactivé) : l'interrupteur agit sans recharger nginx.
 * Les règles ne vérifient que la méthode, la chaîne de requête et les
 * cookies ; les exclusions d'URL n'ont pas besoin d'y figurer puisque les
 * pages exclues ne sont jamais écrites sur le disque.
 */
final class Nginx
{
	/**
	 * Chemin public du dossier de cache (ex. /wp-content/cache/celeris).
	 */
	public static function cacheUrlPath(): string
	{
		$contentPath = (string) wp_parse_url(content_url(), PHP_URL_PATH);

		return untrailingslashit($contentPath) . '/cache/celeris';
	}

	/**
	 * Chemin public du dossier de l'extension (depuis la racine du site).
	 */
	private static function pluginUrlPath(): string
	{
		return untrailingslashit((string) wp_parse_url(plugins_url('', PLUGIN_FILE), PHP_URL_PATH));
	}

	/**
	 * Chemin public du dossier des configurations par domaine (depuis la racine du site).
	 */
	private static function configUrlPath(): string
	{
		return untrailingslashit((string) wp_parse_url(content_url(), PHP_URL_PATH)) . '/celeris-cache-config';
	}

	/**
	 * Bloc à insérer dans server { }.
	 */
	public static function serverSnippet(): string
	{
		$config  = Config::build();
		$cookies = (string) $config['rejected_cookies_regex'];

		// Conversion du motif PHP « #^(?:a|b)# » en motif nginx « (a|b) ».
		$cookiePattern = (string) preg_replace('/^#\^\(\?:(.*)\)#$/', '($1)', $cookies);
		$cookiePattern = str_replace('"', '', $cookiePattern);

		$lines = [
			'# BEGIN Celeris Cache',
			'# Fichiers de travail du cache, lus seulement par PHP : jamais servis directement.',
			'location ~ ^' . preg_quote(self::cacheUrlPath()) . '/.+(\.headers|\.nonces|\.noindex\.html)(\.php)?$ { deny all; }',
			'set $celeris_bypass "";',
			'if ($request_method !~ ^(GET|HEAD)$) { set $celeris_bypass 1; }',
			'if ($args != "") { set $celeris_bypass 1; }',
			'if ($http_authorization != "") { set $celeris_bypass 1; }',
			'# Interrupteur de Celeris (Cache › Servir les pages en cache par nginx) : fichier témoin.',
			'if (!-f $document_root' . self::cacheUrlPath() . '/' . NginxServe::FLAG . ') { set $celeris_bypass 1; }',
		];

		if ($cookiePattern !== '') {
			$lines[] = 'if ($http_cookie ~* "' . $cookiePattern . '") { set $celeris_bypass 1; }';
		}

		// Préchargement de Celeris : il doit régénérer une copie expirée, pas la recevoir.
		$lines[] = 'if ($http_user_agent ~ "' . Engine\Request::PRELOAD_AGENT . '") { set $celeris_bypass 1; }';
		// Extension encore installée (dossier supprimé sans désactivation) et domaine configuré.
		$lines[] = 'if (!-f $document_root' . self::pluginUrlPath() . '/src/Engine/PageCache.php) { set $celeris_bypass 1; }';
		$lines[] = 'if (!-f $document_root' . self::configUrlPath() . '/$host.php) { set $celeris_bypass 1; }';

		return implode(
			"\n",
			array_merge(
				$lines,
				[
					'set $celeris_https "";',
					'if ($https = "on") { set $celeris_https "-https"; }',
					'if ($http_x_forwarded_proto = "https") { set $celeris_https "-https"; }',
				],
				self::mobileLines($config),
				[
					'set $celeris_file "' . self::cacheUrlPath() . '/$host${uri}/index${celeris_https}${celeris_mobile}.html";',
					'if ($celeris_bypass) { set $celeris_file "/celeris-cache-bypass"; }',
					'# Pages servies par nginx, comme par PHP : jamais gardées sans revalidation',
					'# (« expires epoch » envoie Cache-Control: no-cache). Sans add_header : un add_header ici',
					'# masquerait ceux du bloc http (HSTS, CSP… posés par l\'hébergeur). Directive « expires »',
					'# dans location / (extrait suivant) : le bloc du cache navigateur a la sienne dans server { }.',
					'set $celeris_page_expires off;',
				],
				// Fichiers statiques servis par location / : sa directive « expires » remplace celle du
				// bloc du cache navigateur, elle reprend donc ses durées.
				BrowserCache::isEnabled() ? BrowserCache::nginxTypeLines('$celeris_page_expires') : [],
				[
					'if (-f $document_root$celeris_file) { set $celeris_page_expires epoch; }',
				],
				self::varyLines($config),
				[
					'# Facultatif : envoie la version .gz pré-compressée. À décommenter seulement si',
					'# « nginx -V » mentionne --with-http_gzip_static_module (sinon nginx refuse de démarrer).',
					'# gzip_static on;',
					'# END Celeris Cache',
				]
			)
		);
	}

	/**
	 * Version mobile séparée (réglage du même nom) : même règle que
	 * wp_is_mobile() de WordPress, en-tête Sec-CH-UA-Mobile prioritaire.
	 *
	 * @param array<string, mixed> $config
	 * @return list<string>
	 */
	private static function mobileLines(array $config): array
	{
		if (empty($config['mobile_separate'])) {
			return ['set $celeris_mobile "";'];
		}

		// Même règle que Engine\Request::isMobile() : l'en-tête Sec-CH-UA-Mobile, s'il a une valeur,
		// décide seul (« ?1 » mobile, toute autre valeur ordinateur), comme dans les règles Apache.
		return [
			'set $celeris_mobile "";',
			'if ($http_user_agent ~ "(Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi)") { set $celeris_mobile "-mobile"; }',
			'if ($http_sec_ch_ua_mobile != "") { set $celeris_mobile ""; }',
			'if ($http_sec_ch_ua_mobile = "?1") { set $celeris_mobile "-mobile"; }',
		];
	}

	/**
	 * Version mobile séparée : PHP et Apache annoncent « Vary: User-Agent, Sec-CH-UA-Mobile »
	 * pour qu'un proxy ou un CDN garde une copie par appareil. Sous nginx, seul add_header peut
	 * l'envoyer, et un add_header dans server { } masque ceux du bloc http (HSTS…) quand server { }
	 * n'en a aucun : la ligne reste à activer par l'administrateur. La variable n'est remplie que
	 * pour une page servie depuis le cache (valeur vide : aucun en-tête ajouté).
	 *
	 * @param array<string, mixed> $config
	 * @return list<string>
	 */
	private static function varyLines(array $config): array
	{
		if (empty($config['mobile_separate'])) {
			return [];
		}

		return [
			'# Version mobile séparée, avec un proxy ou un CDN devant le site : pour qu\'il garde une copie',
			'# par appareil, décommenter la ligne « add_header » ci-dessous. Si server { } ne contient aucun',
			'# autre add_header, y recopier aussi ceux du bloc http (HSTS, CSP…) : nginx ne les hérite plus.',
			'set $celeris_vary "";',
			'if (-f $document_root$celeris_file) { set $celeris_vary "User-Agent, Sec-CH-UA-Mobile"; }',
			'# add_header Vary $celeris_vary;',
		];
	}

	/**
	 * Directives à utiliser dans location / { } : try_files et durée de cache des pages servies.
	 */
	public static function locationSnippet(): string
	{
		return 'try_files $celeris_file $uri $uri/ ' . untrailingslashit(Config::homePath()) . '/index.php?$args;' . "\n"
			. 'expires $celeris_page_expires;';
	}
}
