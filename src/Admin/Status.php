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
	public static function collect(): array
	{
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
		$witness = Config::hostCacheDir() . \Celeris\Engine\PageCache::UNPROTECTED_WITNESS;
		if ($direct && empty($settings['cache_security_headers_php']) && is_file($witness)) {
			$check = self::securityHeadersCheck($witness);
			if ($check !== null) {
				$checks[] = $check;
			}
		}

		$preload = Preloader::status();

		return [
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
	 * Ligne « en-têtes de sécurité » : noms des en-têtes envoyés par PHP que la copie servie par le
	 * serveur ne porte pas. Une page concernée est demandée deux fois sans cookie (la seconde est
	 * servie par Apache ou nginx) : un en-tête déjà déclaré dans la configuration du serveur
	 * (.htaccess, bloc server) n'est pas signalé. Résultat gardé une heure, refait si le témoin change.
	 *
	 * @return array{key: string, label: string, ok: bool, help: string}|null
	 */
	private static function securityHeadersCheck(string $witness): ?array
	{
		$noted   = \Celeris\Engine\PageCache::readUnprotected($witness);
		$names   = $noted['headers'];
		$pages   = $noted['pages'];
		$cacheId = 'celeris_sec_headers_' . md5((string) @file_get_contents($witness, false, null, 0, 8192)); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$missing = get_transient($cacheId);

		if (!is_array($missing)) {
			$missing = $names;
			$home    = wp_parse_url(home_url('/'));
			if ($names !== [] && $pages !== [] && is_array($home) && !empty($home['host'])) {
				$url = ($home['scheme'] ?? 'https') . '://' . $home['host'] . (isset($home['port']) ? ':' . (int) $home['port'] : '') . $pages[0];
				$response = null;
				for ($i = 0; $i < 2; $i++) {
					$response = wp_remote_get($url, ['timeout' => 10, 'redirection' => 0, 'sslverify' => \Celeris\Urls::verifyLocalSsl(), 'cookies' => []]);
				}
				if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
					$missing = array_values(array_filter($names, static fn (string $name): bool => wp_remote_retrieve_header($response, $name) === ''));
				}
			}
			set_transient($cacheId, $missing, HOUR_IN_SECONDS);
		}

		$pagesText = $pages === [] ? '' : ' ' . sprintf(
			/* translators: %s: list of page paths. */
			__('Pages concerned: %s.', 'celeris-cache'),
			implode(', ', $pages)
		);

		if ($names !== [] && $missing === []) {
			return [
				'key'   => 'security_headers',
				'label' => __('Security headers also sent by the server for pages served without PHP', 'celeris-cache'),
				'ok'    => true,
				'help'  => sprintf(
					/* translators: %s: header names. */
					__('Headers sent by PHP and found in the copy served by the server: %s.', 'celeris-cache'),
					implode(', ', $names)
				) . $pagesText,
			];
		}

		$label = $missing === []
			? __('Security headers missing from pages served by Apache or nginx', 'celeris-cache')
			: sprintf(
				/* translators: %s: header names. */
				__('Security headers missing from pages served by Apache or nginx: %s', 'celeris-cache'),
				implode(', ', $missing)
			);

		return [
			'key'   => 'security_headers',
			'label' => $label,
			'ok'    => false,
			'help'  => __('Some pages send security headers from PHP (Content-Security-Policy, X-Frame-Options, Strict-Transport-Security…), which Apache or nginx cannot send. Enable “Keep security headers with Apache or nginx” (Cache section), or declare these headers in the server configuration.', 'celeris-cache') . $pagesText,
		];
	}
}
