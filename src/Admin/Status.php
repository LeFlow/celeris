<?php
/**
 * État de l'installation, pour le tableau de bord.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\BrowserCache;
use Celeris\Compat\Conflicts;
use Celeris\Compat\Registry;
use Celeris\Config;
use Celeris\DropIn;
use Celeris\Filesystem;
use Celeris\Preload\Preloader;
use Celeris\Purger;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Rassemble l'état du cache sous une forme utilisable par PHP et par JavaScript.
 */
final class Status
{
	/**
	 * @return array{
	 *     healthy: bool,
	 *     enabled: bool,
	 *     checks: list<array{key: string, label: string, ok: bool, help: string}>,
	 *     pages: int,
	 *     size: string,
	 *     last_purge: string,
	 *     conflicts: list<string>,
	 *     integrations: list<string>
	 * }
	 */
	public static function collect(bool $remote = true): array
	{
		$pending = false;
		$settings  = Settings::get();
		$dropIn    = DropIn::status();
		$stats     = Filesystem::stats(Config::hostCacheDir());
		$conflicts = Conflicts::detected();
		$lastPurge = (int) get_option(Purger::LAST_PURGE_OPTION, 0);

		$checks = [
			[
				'key'   => 'dropin',
				'label' => __('Drop-in advanced-cache.php installed', 'celeris-cache'),
				'ok'    => $dropIn['dropin'] && $dropIn['up_to_date'],
				'help'  => __('Click “Repair installation” in Tools.', 'celeris-cache'),
			],
			[
				'key'   => 'wp_cache',
				'label' => __('WP_CACHE enabled in wp-config.php', 'celeris-cache'),
				'ok'    => $dropIn['wp_cache'],
				'help'  => $dropIn['wp_config_writable']
					? __('Click “Repair installation” in Tools.', 'celeris-cache')
					: __('wp-config.php is read-only: add define( \'WP_CACHE\', true ); at the top of the file.', 'celeris-cache'),
			],
			[
				'key'   => 'writable',
				'label' => __('Cache folder writable', 'celeris-cache'),
				// Le dossier du cache s'il existe, sinon le dossier qui le contiendra.
				'ok'    => is_dir(Config::cacheDir()) ? wp_is_writable(Config::cacheDir()) : wp_is_writable(dirname(untrailingslashit(Config::cacheDir()))) || wp_is_writable(trailingslashit(WP_CONTENT_DIR)),
				'help'  => __('Give the web server write access to wp-content/cache.', 'celeris-cache'),
			],
			[
				'key'   => 'conflicts',
				'label' => __('No other caching plugin', 'celeris-cache'),
				'ok'    => $conflicts === [] && !$dropIn['conflict'],
				'help'  => __('Deactivate the other caching plugins, then repair the installation.', 'celeris-cache'),
			],
		];

		$healthy = array_reduce($checks, static fn(bool $carry, array $check): bool => $carry && $check['ok'], true);

		// Cache navigateur : affiché dans la liste, sans compter dans l'état du cache de pages.
		if (BrowserCache::isEnabled()) {
			$browser  = BrowserCache::check();
			$checks[] = [
				'key'   => 'browser_cache',
				'label' => $browser['ok']
					? __('Browser cache headers served for static files', 'celeris-cache')
					: __('Browser cache headers missing for static files (see the Cache section)', 'celeris-cache'),
				'ok'    => $browser['ok'],
				'help'  => __('See the Cache section.', 'celeris-cache'),
			];
		}

		// OPcache qui ne relit jamais les fichiers et réserve son invalidation à d'autres dossiers :
		// la configuration réécrite à l'enregistrement des réglages n'est pas prise en compte.
		$restrict = (string) ini_get('opcache.restrict_api');
		if (function_exists('opcache_invalidate') && (bool) ini_get('opcache.enable') && !(bool) ini_get('opcache.validate_timestamps') && $restrict !== '' && !str_starts_with(wp_normalize_path(__FILE__), wp_normalize_path($restrict))) {
			$checks[] = [
				'key'   => 'opcache',
				'label' => __('OPcache does not reread modified files', 'celeris-cache'),
				'ok'    => false,
				'help'  => __('With opcache.validate_timestamps=0 and opcache.restrict_api, Celeris cannot refresh its configuration: saved settings only apply after PHP is restarted. Allow this folder in opcache.restrict_api, or restart PHP after each change of settings.', 'celeris-cache'),
			];
		}

		// Certificat HTTPS accepté autrefois, refusé au dernier essai : les demandes du site à
		// lui-même (préchargement, diagnostics) échouent plutôt que de partir sans vérification.
		if (\Celeris\Urls::localSslBroken()) {
			$checks[] = [
				'key'   => 'local_ssl',
				'label' => __('The HTTPS certificate of the site is refused by the server', 'celeris-cache'),
				'ok'    => false,
				'help'  => __('Preloading and diagnostics stop while the certificate is refused: check that it is valid and not expired. If the site now deliberately uses a local or self-signed certificate, return false with the celeris_local_ssl_verify filter.', 'celeris-cache'),
			];
		}

		/**
		 * Contrôles ajoutés à l'état de l'installation (modules de compatibilité, extensions).
		 * Chaque contrôle : key, label, ok, help. Ils ne changent pas l'état du cache de pages.
		 *
		 * @param list<array{key: string, label: string, ok: bool, help: string}> $checks
		 */
		$extra = apply_filters('celeris_status_checks', []);
		foreach (is_array($extra) ? $extra : [] as $check) {
			if (is_array($check) && isset($check['key'], $check['label'], $check['ok'])) {
				$checks[] = [
					'key'   => (string) $check['key'],
					'label' => (string) $check['label'],
					'ok'    => (bool) $check['ok'],
					'help'  => (string) ($check['help'] ?? ''),
				];
			}
		}

		// Service direct sans le réglage qui garde les en-têtes de sécurité, alors que des pages en envoient.
		$direct  = \Celeris\ApacheServe::isEnabled() || \Celeris\NginxServe::isEnabled();
		if ($direct && empty($settings['cache_security_headers_php'])) {
			$check = self::securityHeadersCheck(Config::hostCacheDir() . \Celeris\Engine\PageCache::UNPROTECTED_WITNESS, $remote);
			if ($check === false) {
				// Contrôle à faire par l'appel de l'API qui suit l'affichage de la page de réglages :
				// jamais pendant l'affichage, qui attendrait les demandes au site.
				$pending = true;
			} elseif ($check !== null) {
				$checks[] = $check;
			}
		}

		$preload = Preloader::status();

		return [
			'pending'      => $pending,
			'preload'      => [
				'enabled'  => $preload['enabled'],
				'running'  => $preload['running'],
				'percent'  => $preload['percent'],
				'finished' => $preload['finished'] > 0
					/* translators: %s: human-readable duration. */
					? sprintf(__('%s ago', 'celeris-cache'), human_time_diff($preload['finished']))
					: '',
			],
			'healthy'      => $healthy,
			'enabled'      => $settings['enabled'],
			'checks'       => $checks,
			'pages'        => $stats['files'],
			'size'         => size_format($stats['bytes']) ?: '0 B',
			'last_purge'   => $lastPurge > 0
				/* translators: %s: human-readable duration. */
				? sprintf(__('%s ago', 'celeris-cache'), human_time_diff($lastPurge))
				: __('Never', 'celeris-cache'),
			'conflicts'    => $conflicts,
			'integrations' => Registry::activeLabels(),
		];
	}

	/**
	 * Ligne « en-têtes de sécurité » : une page (la première notée par le moteur, sinon l'accueil)
	 * est demandée générée par PHP (paramètre inconnu : jamais servie depuis le cache) pour relever
	 * les en-têtes de sécurité que le site envoie, puis deux fois sans paramètre ni cookie (la seconde
	 * est la copie servie par Apache ou nginx). Seuls les en-têtes absents de cette copie sont signalés,
	 * avec la façon de les déclarer : un vidage du cache ne masque donc rien, et un en-tête déjà
	 * déclaré dans la configuration du serveur ne l'est pas. Résultat gardé 10 minutes.
	 *
	 * @return array{key: string, label: string, ok: bool, help: string}|null|false false : contrôle à faire (demandes au site non permises ici).
	 */
	private static function securityHeadersCheck(string $witness, bool $remote): array|null|false
	{
		// Site injoignable depuis lui-même (constaté par le garde-fou du .htaccess) : pas d'attente.
		if (get_transient(\Celeris\BrowserCache::UNREACHABLE_TRANSIENT)) {
			return null;
		}

		$pages = \Celeris\Engine\PageCache::readUnprotected($witness)['pages'];
		$home  = wp_parse_url(home_url('/'));
		if (!is_array($home) || empty($home['host'])) {
			return null;
		}
		$origin = ($home['scheme'] ?? 'https') . '://' . $home['host'] . (isset($home['port']) ? ':' . (int) $home['port'] : '');
		$path   = $pages[0] ?? (string) ($home['path'] ?? '/');
		// Chemin noté décodé par le moteur : réencodé segment par segment (caractères accentués, « # »).
		$url    = $origin . implode('/', array_map('rawurlencode', explode('/', $path)));

		$cacheId = 'celeris_sec_headers_' . md5($url);
		$result  = get_transient($cacheId);
		if (!is_array($result)) {
			if (!$remote) {
				return false;
			}
			$result = self::compareSecurityHeaders($url);
			set_transient($cacheId, $result, 10 * MINUTE_IN_SECONDS);
		}
		if ($result === [] || ($result['sent'] ?? []) === []) {
			return null;
		}

		$sent    = $result['sent'];
		$missing = array_values(array_intersect_key($sent, array_flip($result['missing'])));
		$names   = array_keys($sent);

		if ($missing === []) {
			return [
				'key'   => 'security_headers',
				'label' => __('Security headers also sent by the server for pages served without PHP', 'celeris-cache'),
				'ok'    => true,
				'help'  => sprintf(
					/* translators: %s: header names. */
					__('Headers sent by PHP and found in the copy served by the server: %s.', 'celeris-cache'),
					implode(', ', $names)
				),
			];
		}

		$apache = \Celeris\ApacheServe::isEnabled();
		$lines  = [];
		foreach ($result['missing'] as $name) {
			$value = (string) $sent[$name];
			$label = implode('-', array_map('ucfirst', explode('-', $name)));
			// « $ » (variable de nginx) dans la valeur : la ligne recopiée n'enverrait pas la même valeur ;
			// nom seul, valeur à écrire à la main. Apache : « % » doublé (caractère littéral de mod_headers),
			// seul le guillemet s'échappe.
			if (!$apache && str_contains($value, '$')) {
				$lines[] = $label . ': ' . __('value to write by hand (it contains a character the server would interpret)', 'celeris-cache');
				continue;
			}
			$value   = $apache
				? str_replace(['%', '"'], ['%%', '\\"'], $value)
				: str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
			$lines[] = $apache
				? 'Header always set ' . $label . ' "' . $value . '"'
				: 'add_header ' . $label . ' "' . $value . '" always;';
		}

		$help = sprintf(
			/* translators: %s: page address. */
			$apache
				? __('The page %s sends these headers when PHP generates it, but not when Apache sends its cached copy. Celeris writes them in a .htaccess file next to each cached copy: clear the cache so that the copies are saved again. If this line stays red, the server does not read these files (AllowOverride). Then, either:', 'celeris-cache')
				: __('The page %s sends these headers when PHP generates it, but not when the server sends its cached copy. To fix it, either:', 'celeris-cache'),
			$path
		)
			. "\n" . __('1. enable “Keep security headers with Apache or nginx” (Cache section): the pages that have these headers are served by PHP, which can add 100 ms or more to each of them depending on the host;', 'celeris-cache')
			. "\n" . ($apache
				? __('2. or add these lines to the .htaccess file, outside the Celeris block (check the values: a value that changes on every page, such as a nonce, cannot be copied):', 'celeris-cache')
				: __('2. or add these lines to the server { } block of nginx, then reload nginx (check the values: a value that changes on every page, such as a nonce, cannot be copied):', 'celeris-cache'))
			. "\n" . implode("\n", $lines)
			. "\n" . __('This line is checked again at most every 10 minutes.', 'celeris-cache');

		return [
			'key'   => 'security_headers',
			'label' => sprintf(
				/* translators: %s: header names. */
				__('Security headers missing from pages served by Apache or nginx: %s', 'celeris-cache'),
				implode(', ', $result['missing'])
			),
			'ok'    => false,
			'help'  => $help,
		];
	}

	/**
	 * En-têtes de sécurité envoyés par PHP pour une page, et ceux absents de sa copie servie par le
	 * serveur. Tableau vide si la page ne répond pas.
	 *
	 * @return array{sent?: array<string, string>, missing?: list<string>}
	 */
	private static function compareSecurityHeaders(string $url): array
	{
		$args = ['timeout' => 5, 'redirection' => 0, 'sslverify' => \Celeris\Urls::verifyLocalSsl(), 'cookies' => []];

		$generated = wp_remote_get(add_query_arg('celeris-headers-check', (string) time(), $url), $args);
		if (is_wp_error($generated) || (int) wp_remote_retrieve_response_code($generated) !== 200) {
			return [];
		}
		$sent = [];
		foreach (\Celeris\Engine\PageCache::SECURITY_HEADERS as $name) {
			$value = wp_remote_retrieve_header($generated, $name);
			$value = is_array($value) ? implode(', ', $value) : (string) $value;
			if ($value !== '') {
				$sent[$name] = $value;
			}
		}
		if ($sent === []) {
			return ['sent' => [], 'missing' => []];
		}

		// Première demande : la page est enregistrée si elle ne l'était pas ; seconde : copie du serveur.
		$served = null;
		for ($i = 0; $i < 2; $i++) {
			$served = wp_remote_get($url, $args);
		}
		if (is_wp_error($served) || (int) wp_remote_retrieve_response_code($served) !== 200) {
			return [];
		}

		$missing = [];
		foreach (array_keys($sent) as $name) {
			if (wp_remote_retrieve_header($served, $name) === '') {
				$missing[] = $name;
			}
		}

		return ['sent' => $sent, 'missing' => $missing];
	}
}
