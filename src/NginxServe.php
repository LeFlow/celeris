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
			if ($php) {
				self::markOutdated('pages', true);

				return ['state' => 'warn', 'label' => $label, 'detail' => __('Not applied: the home page was sent by PHP. Add the two extracts below to the nginx configuration of the site, then reload nginx (or ask your host).', 'celeris-cache')];
			}

			// Règles de la 1.66.0 : « expires epoch » (Cache-Control: no-cache et Expires) au lieu des
			// add_header des versions 1.58.0 à 1.65.0, qui masquaient les en-têtes du bloc http (HSTS…).
			$current = str_contains(strtolower((string) wp_remote_retrieve_header($response, 'cache-control')), 'no-cache')
				&& (string) wp_remote_retrieve_header($response, 'expires') !== '';
			self::markOutdated('pages', !$current);

			return $current
				? ['state' => 'ok', 'label' => $label, 'detail' => __('Applied: the home page was sent without starting PHP.', 'celeris-cache')]
				: ['state' => 'warn', 'label' => $label, 'detail' => __('Applied, but the rules date from before version 1.66.0 (older rules send no Cache-Control header, or hide the headers set in the http block of nginx, such as HSTS), or location / has its own expires directive: replace the extracts below, then reload nginx.', 'celeris-cache')];
		}

		// Interrupteur désactivé : les règles des pages ne servent pas, rien à signaler.
		self::markOutdated('pages', false);

		return $php
			? ['state' => 'info', 'label' => $label, 'detail' => __('Switch disabled: cached pages are served by PHP. The check cannot tell whether the rules are installed; enable the switch, save, then check again.', 'celeris-cache')]
			: ['state' => 'warn', 'label' => $label, 'detail' => __('The home page was sent without starting PHP although the switch is disabled: the nginx configuration probably contains rules from a version older than 1.18.3, which ignore the switch (or a cache placed in front of the site answered). Replace them with the extracts below.', 'celeris-cache')];
	}

	/** Règles nginx absentes ou d'avant la 1.58.0, constatées par le dernier contrôle : list<'pages'|'webp'>. */
	public const OUTDATED_OPTION = 'celeris_nginx_outdated';

	/**
	 * Mise à jour depuis une version 1.58.0 à 1.65.x : le bloc des images WebP de ces versions
	 * masquait les en-têtes du bloc http (HSTS…), ce qu'aucun contrôle ne voit de l'extérieur.
	 * Signalé jusqu'au prochain contrôle demandé par l'administrateur.
	 */
	public const LEGACY_WEBP_OPTION = 'celeris_nginx_legacy_webp';

	/**
	 * Mise à jour depuis une version antérieure à 1.70.7 : le bloc du cache navigateur de ces
	 * versions (locations par expression) l'emportait sur les règles d'accès du site par préfixe
	 * (deny), ce qu'aucun contrôle ne voit de l'extérieur. Signalé jusqu'au prochain contrôle demandé.
	 */
	public const LEGACY_BROWSER_OPTION = 'celeris_nginx_legacy_browser';

	/**
	 * Mise à jour depuis une version antérieure à 1.70.8 : l'extrait des pages plaçait son
	 * « expires » dans server { }, comme le bloc du cache navigateur de la 1.70.7 (nginx refuse
	 * les deux ensemble) ; sa règle mobile différait de PHP pour un en-tête Sec-CH-UA-Mobile
	 * atypique. Signalé jusqu'au prochain contrôle demandé.
	 */
	public const LEGACY_PAGES_OPTION = 'celeris_nginx_legacy_pages';

	/** Contrôle automatique fait il y a moins de 6 heures. */
	private const AUDIT_TRANSIENT = 'celeris_nginx_audit';

	/**
	 * Règles nginx à recopier (message de l'administration) : seulement sous nginx.
	 *
	 * @return list<string>
	 */
	public static function outdated(): array
	{
		if (empty($GLOBALS['is_nginx'])) {
			return [];
		}
		$outdated = get_option(self::OUTDATED_OPTION, []);

		// Réglage désactivé depuis le contrôle : ses règles ne servent plus, rien à signaler.
		$wanted = array_merge(self::isEnabled() ? ['pages'] : [], Optimizer\WebpCopies::rulesWanted() ? ['webp'] : [], BrowserCache::isEnabled() ? ['browser'] : []);

		$outdated = is_array($outdated) ? $outdated : [];
		if (get_option(self::LEGACY_WEBP_OPTION)) {
			$outdated[] = 'webp';
		}
		if (get_option(self::LEGACY_BROWSER_OPTION)) {
			$outdated[] = 'browser';
		}
		if (get_option(self::LEGACY_PAGES_OPTION)) {
			$outdated[] = 'pages';
		}

		return array_values(array_intersect($wanted, array_unique($outdated)));
	}

	private static function markOutdated(string $part, bool $outdated): void
	{
		$current = get_option(self::OUTDATED_OPTION, []);
		$current = is_array($current) ? $current : [];
		$updated = array_values(array_unique($outdated ? array_merge($current, [$part]) : array_diff($current, [$part])));
		sort($updated);

		if ($updated !== $current) {
			update_option(self::OUTDATED_OPTION, $updated, false);
		}
	}

	/**
	 * Contrôle automatique (tâche horaire, au plus toutes les 6 heures), seulement dans une
	 * requête servie par nginx (en ligne de commande, le serveur n'est pas connu).
	 */
	public static function audit(): void
	{
		if (empty($GLOBALS['is_nginx']) || get_transient(self::AUDIT_TRANSIENT)) {
			return;
		}
		set_transient(self::AUDIT_TRANSIENT, 1, 6 * HOUR_IN_SECONDS);

		self::check();
		self::checkWebp();
	}

	/**
	 * Images WebP : une image JPEG de la médiathèque qui a sa copie WebP est demandée comme
	 * un navigateur qui accepte le WebP. Envoyée en JPEG : règles absentes ou d'avant la 1.58.0
	 * (les « if » de leur location faisaient toujours servir le JPEG).
	 *
	 * @return array{state: string, label: string, detail: string}|null Null : rien à contrôler.
	 */
	public static function checkWebp(): ?array
	{
		$label = __('nginx rules of WebP images', 'celeris-cache');
		if (!Optimizer\WebpCopies::rulesWanted()) {
			self::markOutdated('webp', false);

			return null;
		}

		$uploads = wp_get_upload_dir();
		$base    = untrailingslashit((string) $uploads['basedir']);
		// Médiathèque sur un autre domaine (CDN, stockage déporté) : sa réponse ne dit rien des règles.
		if (!Urls::isOwnUrl((string) $uploads['baseurl'])) {
			return null;
		}

		// Premier dossier qui contient une copie : les dossiers mensuels sont lus un par un, du plus
		// récent au plus ancien, au lieu de toute la médiathèque.
		$copy = null;
		$dirs = array_merge(array_reverse(glob($base . '/*/*', GLOB_ONLYDIR) ?: []), [$base]);
		foreach ($dirs as $dir) {
			$found = array_merge(glob($dir . '/*.jpg.webp') ?: [], glob($dir . '/*.jpeg.webp') ?: []);
			if ($found !== []) {
				$copy = $found[0];
				break;
			}
		}
		$original = $copy !== null ? substr($copy, 0, -strlen(Optimizer\WebpCopies::SUFFIX)) : '';
		if ($original === '' || !is_file($original)) {
			return null;
		}

		$relative = ltrim(substr(wp_normalize_path($original), strlen(wp_normalize_path(untrailingslashit((string) $uploads['basedir'])))), '/');
		$url      = trailingslashit((string) $uploads['baseurl']) . implode('/', array_map('rawurlencode', explode('/', $relative)));
		$response = wp_remote_get($url, [
			'timeout'     => 10,
			'redirection' => 0,
			'sslverify'   => Urls::verifyLocalSsl(),
			'cookies'     => [],
			'headers'     => ['Accept' => 'image/avif,image/webp,*/*'],
		]);
		if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
			return null;
		}

		$webp = str_contains(strtolower((string) wp_remote_retrieve_header($response, 'content-type')), 'image/webp');
		if (!$webp) {
			self::markOutdated('webp', true);

			return ['state' => 'warn', 'label' => $label, 'detail' => __('Missing or older than version 1.58.0: a JPEG image with a WebP copy is still sent as JPEG to browsers that accept WebP. Replace the block of the browser cache and WebP images (Cache section) in the nginx configuration, then reload nginx.', 'celeris-cache')];
		}

		// En-têtes de sécurité de l'accueil que les images doivent garder : le add_header du bloc
		// WebP masque ceux des blocs server et http. Ils sont repris dans le bloc (option).
		$missing = self::recordImageHeaders($response);
		self::markOutdated('webp', $missing !== []);

		return $missing === []
			? ['state' => 'ok', 'label' => $label, 'detail' => __('Applied: a JPEG image with a WebP copy is sent in WebP to browsers that accept it.', 'celeris-cache')]
			/* translators: %s: header names. */
			: ['state' => 'warn', 'label' => $label, 'detail' => sprintf(__('Applied, but WebP images do not receive these security headers sent with the pages: %s. The block of the browser cache and WebP images (Cache section) now repeats them: replace it in the nginx configuration, then reload nginx.', 'celeris-cache'), implode(', ', $missing))];
	}

	/** En-têtes de sécurité utiles aux images, repris dans le bloc WebP de nginx (dernier contrôle). */
	public const IMAGE_HEADERS_OPTION = 'celeris_nginx_image_headers';

	/** En-têtes de sécurité qui concernent aussi une image. */
	public const IMAGE_HEADERS = ['strict-transport-security', 'x-content-type-options', 'cross-origin-resource-policy'];

	/**
	 * Valeur d'en-tête qu'on peut écrire entre guillemets dans la configuration nginx : ni
	 * guillemet, ni barre oblique inverse, ni « $ » (variable), ni accolade ou caractère de
	 * contrôle. Le point-virgule est permis entre guillemets (HSTS : « max-age=…; includeSubDomains »).
	 */
	public static function nginxSafeValue(string $value): bool
	{
		return $value !== '' && strlen($value) <= 1024 && strpbrk($value, "\"\\\${}") === false && !preg_match('/[\x00-\x1f\x7f]/', $value);
	}

	/**
	 * Relève, sur l'accueil, ceux des IMAGE_HEADERS qu'on peut écrire dans la configuration
	 * nginx, les enregistre pour le bloc WebP et renvoie ceux absents de l'image ou différents.
	 *
	 * @param array<string, mixed>|\WP_Error $image Réponse de l'image WebP.
	 * @return list<string>
	 */
	private static function recordImageHeaders($image): array
	{
		$home = wp_remote_get(home_url('/'), [
			'timeout'     => 10,
			'redirection' => 0,
			'sslverify'   => Urls::verifyLocalSsl(),
			'cookies'     => [],
		]);
		if (is_wp_error($home) || (int) wp_remote_retrieve_response_code($home) !== 200) {
			return [];
		}

		$wanted = [];
		foreach (self::IMAGE_HEADERS as $name) {
			$value = self::lastHeader($home, $name);
			if (self::nginxSafeValue($value)) {
				$wanted[$name] = $value;
			}
		}
		if ($wanted !== get_option(self::IMAGE_HEADERS_OPTION, [])) {
			update_option(self::IMAGE_HEADERS_OPTION, $wanted, false);
		}

		$missing = [];
		foreach ($wanted as $name => $value) {
			if (self::lastHeader($image, $name) !== $value) {
				$missing[] = $name;
			}
		}

		return $missing;
	}

	/**
	 * @param array<string, mixed>|\WP_Error $response
	 */
	private static function lastHeader($response, string $name): string
	{
		$value = wp_remote_retrieve_header($response, $name);

		return trim(is_array($value) ? (string) end($value) : (string) $value);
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
