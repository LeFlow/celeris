<?php
/**
 * Cache navigateur des fichiers statiques.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Demande aux navigateurs de garder longtemps les fichiers statiques (CSS,
 * JS, polices, images, vidéos) : une visite suivante ne les télécharge plus.
 *
 * - Apache / LiteSpeed : règles écrites dans le .htaccess du site, entre
 *   « # BEGIN Celeris » et « # END Celeris ». Rien n'est modifié en dehors de
 *   ces marqueurs ; le bloc est retiré à la désactivation et à la suppression.
 * - nginx : bloc à copier dans la configuration du serveur (écran Outils).
 *
 * Seuls les fichiers réels sont concernés (règles par extension) : une
 * réponse générée par PHP (feuille de style dynamique, page HTML) ne l'est
 * jamais. Les pages servies depuis le cache portent « Cache-Control: no-cache ».
 *
 * Durées : un an pour CSS, JS et polices (WordPress ajoute un numéro de
 * version à leur adresse, ?ver=, qui change à chaque mise à jour), six mois
 * pour les images et les médias (un fichier remplacé sous le même nom
 * resterait affiché jusqu'à expiration ; la médiathèque crée toujours un
 * nouveau nom).
 */
final class BrowserCache
{
	/** Marqueur du bloc dans .htaccess. */
	private const MARKER = 'Celeris';

	/** Résultat du dernier contrôle des en-têtes réellement servis. */
	private const CHECK_TRANSIENT = 'celeris_browser_cache_check';

	private const YEAR = 31536000;

	private const HALF_YEAR = 15552000;

	/** Durée en dessous de laquelle un en-tête est jugé trop court (7 jours). */
	private const MIN_AGE = 604800;

	/**
	 * Familles de fichiers : extensions, durée (secondes).
	 *
	 * @var array<string, array{0: list<string>, 1: int}>
	 */
	private const TYPES = [
		'code'   => [['css', 'js', 'mjs'], self::YEAR],
		'fonts'  => [['woff2', 'woff', 'ttf', 'otf', 'eot'], self::YEAR],
		'images' => [['avif', 'webp', 'jpg', 'jpeg', 'png', 'gif', 'svg', 'ico', 'bmp'], self::HALF_YEAR],
		'media'  => [['mp4', 'webm', 'ogv', 'mp3', 'ogg', 'wav', 'm4a'], self::HALF_YEAR],
	];

	public static function isEnabled(): bool
	{
		return (bool) Settings::get()['browser_cache'];
	}

	/**
	 * Serveur qui lit les fichiers .htaccess (Apache, LiteSpeed).
	 */
	public static function isApache(): bool
	{
		global $is_apache;

		return !empty($is_apache);
	}

	/**
	 * Écrit ou retire les règles selon le réglage (enregistrement des réglages,
	 * activation, mise à jour).
	 *
	 * @return string written, removed, unchanged, not-writable ou not-apache.
	 */
	public static function sync(): string
	{
		delete_transient(self::CHECK_TRANSIENT);

		// Bloc commun : cache navigateur et livraison des copies WebP (Optimizer\WebpCopies).
		if (!self::isEnabled() && !Optimizer\WebpCopies::rulesWanted() && !ApacheServe::isEnabled()) {
			return self::remove();
		}

		if (!self::isApache()) {
			return 'not-apache';
		}

		return self::update(self::apacheRules());
	}

	/**
	 * Retire le bloc de .htaccess (désactivation, suppression).
	 */
	public static function remove(): string
	{
		return self::update('');
	}

	/**
	 * Les règles attendues sont présentes dans .htaccess.
	 */
	public static function isWritten(): bool
	{
		$file = self::htaccessPath();

		return is_file($file) && str_contains((string) file_get_contents($file), self::apacheRules());
	}

	/**
	 * Remplace le bloc Celeris de .htaccess (ou l'ajoute en tête, ou le retire si $block est vide).
	 */
	private static function update(string $block): string
	{
		$file = self::htaccessPath();

		if (is_file($file)) {
			$content = file_get_contents($file);
			if ($content === false) {
				return 'not-writable';
			}
			$current = $content;
		} else {
			if ($block === '') {
				return 'unchanged';
			}
			$current = '';
		}

		// Retrait de l'ancien bloc, avec la ligne vide qui le suit.
		$begin   = preg_quote('# BEGIN ' . self::MARKER, '/');
		$end     = preg_quote('# END ' . self::MARKER, '/');
		$without = (string) preg_replace('/^' . $begin . '\R.*?^' . $end . '[ \t]*(?:\R[ \t]*(?=\R))?\R?/ms', '', $current);

		$newline = str_contains($current, "\r\n") ? "\r\n" : "\n";
		$updated = $block === ''
			? $without
			: str_replace("\n", $newline, $block) . $newline . $newline . ltrim($without, "\r\n");

		if ($updated === $current) {
			return 'unchanged';
		}

		$writable = is_file($file) ? wp_is_writable($file) : wp_is_writable(dirname($file));
		if (!$writable || file_put_contents($file, $updated, LOCK_EX) !== strlen($updated)) {
			return 'not-writable';
		}

		// Garde-fou : une règle que ce serveur refuse rend tout le site inaccessible (erreur 500).
		// Avec les pages servies par Apache (règles de réécriture), l'accueil est demandé tout de
		// suite ; en cas d'erreur, l'ancien .htaccess est remis et le réglage désactivé.
		if ($block !== '' && str_contains($block, 'RewriteCond') && self::breaksSite()) {
			file_put_contents($file, $current, LOCK_EX);
			$settings                  = Settings::get();
			$settings['apache_direct'] = false;
			update_option(Settings::OPTION, $settings);
			set_transient(self::REVERTED_TRANSIENT, 1, DAY_IN_SECONDS);

			return 'reverted';
		}

		return $block === '' ? 'removed' : 'written';
	}

	/** Règles retirées par le garde-fou (message d'administration). */
	public const REVERTED_TRANSIENT = 'celeris_htaccess_reverted';

	/**
	 * L'accueil du site répond par une erreur 500 après l'écriture des règles.
	 */
	private static function breaksSite(): bool
	{
		$response = wp_remote_get(
			add_query_arg('celeris-htaccess-check', (string) time(), home_url('/')),
			['timeout' => 15, 'redirection' => 0, 'sslverify' => false, 'headers' => ['Cache-Control' => 'no-cache']]
		);

		return !is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 500;
	}

	public static function htaccessPath(): string
	{
		if (!function_exists('get_home_path')) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		return get_home_path() . '.htaccess';
	}

	/**
	 * Règles Apache (mod_headers ; sans ce module, elles sont ignorées sans erreur).
	 */
	public static function apacheRules(): string
	{
		$lines = [
			'# BEGIN ' . self::MARKER,
			"# Celeris Cache : pages en cache, cache navigateur des fichiers statiques et images WebP. Bloc géré par l'extension :",
			'# il est réécrit à chaque enregistrement des réglages et retiré à la désactivation.',
		];

		// Pages en cache servies par Apache : en premier, avant les règles de WordPress.
		$lines = array_merge($lines, ApacheServe::apacheLines());

		if (Optimizer\WebpCopies::rulesWanted()) {
			$lines = array_merge($lines, Optimizer\WebpCopies::apacheRules());
		}

		if (self::isEnabled()) {
			$lines[] = '<IfModule mod_headers.c>';
			foreach (self::TYPES as [$extensions, $age]) {
				$lines[] = "\t<FilesMatch \"\\.(" . implode('|', $extensions) . ')$">';
				$lines[] = "\t\tHeader set Cache-Control \"public, max-age=" . $age . '"';
				$lines[] = "\t</FilesMatch>";
			}
			$lines[] = '</IfModule>';
		}

		$lines[] = '# END ' . self::MARKER;

		return implode("\n", $lines);
	}

	/**
	 * Bloc nginx, à placer dans server { }.
	 *
	 * « expires » plutôt que « add_header » : un add_header dans une location
	 * ferait perdre les en-têtes définis au niveau du serveur (HSTS…).
	 */
	public static function nginxRules(): string
	{
		$lines = ['# BEGIN Celeris : cache navigateur des fichiers statiques et images WebP'];

		// Avant les autres règles des images : nginx retient la première expression qui correspond.
		if (Optimizer\WebpCopies::rulesWanted()) {
			$lines = array_merge($lines, Optimizer\WebpCopies::nginxRules(self::isEnabled() ? self::HALF_YEAR : 0));
		}

		foreach (self::isEnabled() ? self::TYPES : [] as [$extensions, $age]) {
			$lines[] = 'location ~* \.(' . implode('|', $extensions) . ')$ {';
			$lines[] = "\texpires " . $age . 's;';
			$lines[] = '}';
		}

		$lines[] = '# END Celeris';

		return implode("\n", $lines);
	}

	/**
	 * Contrôle des en-têtes réellement servis : une feuille de style de
	 * l'extension et une image de WordPress sont demandées au site.
	 *
	 * @return array{enabled: bool, server: string, written: bool, ok: bool, checked: int, files: list<array{url: string, max_age: int, ok: bool, error: string}>}
	 */
	public static function check(bool $fresh = false): array
	{
		$cached = $fresh ? false : get_transient(self::CHECK_TRANSIENT);
		if (is_array($cached)) {
			return $cached;
		}

		$files = [];
		foreach ([plugins_url('assets/admin.css', PLUGIN_FILE), includes_url('images/w-logo-blue.png')] as $url) {
			$files[] = self::probe($url);
		}

		$result = [
			'enabled' => self::isEnabled(),
			'server'  => self::isApache() ? 'apache' : 'other',
			'written' => self::isApache() && self::isWritten(),
			'ok'      => array_reduce($files, static fn(bool $carry, array $file): bool => $carry && $file['ok'], true),
			'checked' => time(),
			'files'   => $files,
		];

		set_transient(self::CHECK_TRANSIENT, $result, HOUR_IN_SECONDS);

		return $result;
	}

	/**
	 * @return array{url: string, max_age: int, ok: bool, error: string}
	 */
	private static function probe(string $url): array
	{
		$response = wp_remote_head(
			$url,
			[
				'timeout'     => 5,
				'redirection' => 2,
				/** Filtre de WordPress : vérification du certificat pour les requêtes vers le site lui-même. */
				'sslverify'   => (bool) apply_filters('https_local_ssl_verify', false),
			]
		);

		$path = (string) wp_parse_url($url, PHP_URL_PATH);

		if (is_wp_error($response)) {
			return ['url' => $path, 'max_age' => 0, 'ok' => false, 'error' => $response->get_error_message()];
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code !== 200) {
			return ['url' => $path, 'max_age' => 0, 'ok' => false, 'error' => 'HTTP ' . $code];
		}

		$maxAge = self::maxAge(
			(string) wp_remote_retrieve_header($response, 'cache-control'),
			(string) wp_remote_retrieve_header($response, 'expires'),
			(string) wp_remote_retrieve_header($response, 'date')
		);

		return ['url' => $path, 'max_age' => $maxAge, 'ok' => $maxAge >= self::MIN_AGE, 'error' => ''];
	}

	/**
	 * Durée de cache annoncée (secondes) : max-age, sinon Expires - Date.
	 */
	public static function maxAge(string $cacheControl, string $expires, string $date): int
	{
		if (preg_match('/(?:^|,)\s*(?:no-store|no-cache)\b/i', $cacheControl) === 1) {
			return 0;
		}

		if (preg_match('/(?:^|,)\s*max-age\s*=\s*(\d+)/i', $cacheControl, $match) === 1) {
			return (int) $match[1];
		}

		$expiresAt = $expires !== '' ? strtotime($expires) : false;
		if ($expiresAt === false) {
			return 0;
		}

		$now = $date !== '' ? strtotime($date) : false;

		return max(0, $expiresAt - ($now === false ? time() : $now));
	}
}
