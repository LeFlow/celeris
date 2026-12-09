<?php
/**
 * Pages en cache servies par nginx : interrupteur.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

use Celeris\Engine\PageCache;

defined('ABSPATH') || exit;

/**
 * nginx ne lit aucun fichier du site et PHP ne peut ni modifier sa
 * configuration ni la recharger : les règles (Nginx::serverSnippet()) sont
 * ajoutées une fois par l'administrateur du serveur. Elles ne servent les
 * pages que si le fichier témoin FLAG existe dans le dossier du cache
 * (test -f de nginx, à chaque requête, sans rechargement) : le réglage
 * nginx_direct crée ou supprime ce fichier. Le vidage du cache ne le touche
 * pas (il ne vide que le dossier de l'hôte) ; la désactivation de
 * l'extension le supprime avec tout le dossier du cache.
 */
final class NginxServe
{
	/** Fichier témoin, à la racine du dossier du cache. */
	public const FLAG = '.nginx-on';

	public static function isEnabled(): bool
	{
		$settings = Settings::get();

		return !empty($settings['nginx_direct']) && !empty($settings['enabled']);
	}

	public static function flagFile(): string
	{
		return Config::cacheDir() . self::FLAG;
	}

	/**
	 * Crée ou supprime le fichier témoin selon le réglage.
	 */
	public static function sync(): void
	{
		$file = self::flagFile();

		if (self::isEnabled()) {
			if (!is_file($file) && wp_mkdir_p(Config::cacheDir())) {
				file_put_contents($file, '', LOCK_EX);
			}
		} elseif (is_file($file)) {
			wp_delete_file($file);
		}
	}

	/**
	 * Contrôle : l'accueil (copie en cache créée au besoin) est demandé avec
	 * l'en-tête PageCache::PROBE_HEADER, auquel le drop-in répond toujours
	 * par X-Celeris-Server: php. Sans cet en-tête, PHP n'a pas été démarré.
	 *
	 * @return array{state: string, label: string, detail: string}
	 */
	public static function check(): array
	{
		$label = __('nginx rules', 'celeris-cache');

		if (!DropIn::isUpToDate() || empty(Settings::get()['enabled'])) {
			return ['state' => 'info', 'label' => $label, 'detail' => __('The cache is disabled or not installed: nothing to check.', 'celeris-cache')];
		}

		$url  = home_url('/');
		if (!Urls::isOwnUrl($url, true)) {
			/* translators: %s: error message or HTTP status. */
			return ['state' => 'info', 'label' => $label, 'detail' => sprintf(__('The site could not request its home page (%s): the rules cannot be checked from here. Use the Diagnostic section from your browser.', 'celeris-cache'), $url)];
		}
		$args = [
			'timeout'     => 10,
			'redirection' => 0,
			'sslverify'   => Urls::verifyLocalSsl(),
			'cookies'     => [],
			'user-agent'  => 'Celeris diagnostic',
		];

		// Première demande : crée la copie en cache si elle manque. Elle est écrite après l'envoi de
		// la réponse : on attend qu'elle existe, sinon nginx n'aurait rien à servir. Une page générée
		// dans la même seconde qu'un vidage n'est pas enregistrée : seconde demande si besoin.
		$dir   = Config::hostCacheDir() . ltrim(trailingslashit((string) wp_parse_url($url, PHP_URL_PATH)), '/');
		$files = [$dir . 'index.html', $dir . 'index-https.html'];
		for ($try = 0; $try < 2 && !self::anyFile($files); $try++) {
			wp_remote_get($url, $args);
			for ($wait = 0; $wait < 10 && !self::anyFile($files); $wait++) {
				usleep(200000);
			}
		}
		if (!self::anyFile($files)) {
			return ['state' => 'info', 'label' => $label, 'detail' => __('The home page has no cached copy (excluded, or not cacheable): the rules cannot be checked with it.', 'celeris-cache')];
		}

		$response = wp_remote_get($url, $args + ['headers' => [PageCache::PROBE_HEADER => Config::internalKey()]]);

		if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
			$error = is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code($response);

			/* translators: %s: error message or HTTP status. */
			return ['state' => 'warn', 'label' => $label, 'detail' => sprintf(__('The site could not request its home page (%s): the rules cannot be checked from here. Use the Diagnostic section from your browser.', 'celeris-cache'), $error)];
		}

		$php = (string) wp_remote_retrieve_header($response, PageCache::SERVER_HEADER) !== '';

		if (self::isEnabled()) {
			return $php
				? ['state' => 'warn', 'label' => $label, 'detail' => __('Not applied: the home page was sent by PHP. Add the two extracts below to the nginx configuration of the site, then reload nginx (or ask your host).', 'celeris-cache')]
				: ['state' => 'ok', 'label' => $label, 'detail' => __('Applied: the home page was sent without starting PHP.', 'celeris-cache')];
		}

		return $php
			? ['state' => 'info', 'label' => $label, 'detail' => __('Switch disabled: cached pages are served by PHP. The check cannot tell whether the rules are installed; enable the switch, save, then check again.', 'celeris-cache')]
			: ['state' => 'warn', 'label' => $label, 'detail' => __('The home page was sent without starting PHP although the switch is disabled: the nginx configuration probably contains rules from a version older than 1.18.3, which ignore the switch (or a cache placed in front of the site answered). Replace them with the extracts below.', 'celeris-cache')];
	}

	/**
	 * @param list<string> $files
	 */
	private static function anyFile(array $files): bool
	{
		clearstatcache();
		foreach ($files as $file) {
			if (is_file($file)) {
				return true;
			}
		}

		return false;
	}
}
