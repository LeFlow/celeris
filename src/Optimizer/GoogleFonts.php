<?php
/**
 * Google Fonts hébergées sur le site.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Config;
use Celeris\Engine\PageCache;
use Celeris\Filesystem;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Télécharge les feuilles de style Google Fonts et leurs fichiers de
 * polices, puis remplace les liens vers fonts.googleapis.com par la copie
 * locale. Les visiteurs ne contactent plus Google (RGPD) et les polices
 * arrivent par la même connexion que la page.
 *
 * Le téléchargement a lieu en fin de requête, après l'envoi de la page :
 * la première visite utilise encore Google et n'est pas mise en cache.
 */
final class GoogleFonts
{
	/** Sous-dossier du cache, hors des dossiers d'hôte (donc conservé lors d'un vidage complet). */
	private const DIR = '_fonts';

	/** Navigateur récent : Google ne sert le format woff2 et les sous-ensembles qu'à ceux-ci. */
	private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

	/** Durée pendant laquelle un téléchargement échoué n'est pas retenté. */
	private const RETRY_DELAY = HOUR_IN_SECONDS;

	/** @var array<string, string> Feuilles à télécharger : clé => URL. */
	private static array $queue = [];

	public static function register(): void
	{
		add_filter('wp_resource_hints', [self::class, 'removeGoogleHints'], 20, 2);
		add_filter('celeris_cache_store_page', [self::class, 'allowStorage']);
	}

	/**
	 * Remplace les feuilles Google Fonts par leur copie locale.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function process(string $html, array $settings): string
	{
		$local = (bool) $settings['google_fonts_local'];
		$swap  = (bool) $settings['google_fonts_swap'];

		if ((!$local && !$swap) || stripos($html, 'fonts.googleapis.com') === false) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor($html);

		while ($processor->next_tag('link')) {
			$href = $processor->get_attribute('href');
			$rel  = strtolower((string) $processor->get_attribute('rel'));

			if (!is_string($href) || !str_contains($rel, 'stylesheet') || !self::isGoogleStylesheet($href)) {
				continue;
			}

			$href = self::absolute($href);

			if ($local) {
				$key = self::key($href);

				if (is_file(self::cssPath($key))) {
					$processor->set_attribute('href', self::cssUrl($key));
					continue;
				}

				// Échec récent (Google injoignable, feuille invalide) : on garde le lien Google
				// sans bloquer la mise en cache de la page.
				if (get_transient('celeris_gf_' . $key) !== 'failed') {
					self::queue($key, $href);
				}
			}

			if ($swap) {
				$processor->set_attribute('href', self::withSwap($href));
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Pas de mise en cache tant qu'une police est en cours de téléchargement :
	 * la page enregistrée garderait le lien vers Google.
	 */
	public static function allowStorage(bool $store): bool
	{
		return $store && self::$queue === [];
	}

	/**
	 * Supprime les dns-prefetch / preconnect vers Google, devenus inutiles.
	 *
	 * @param array<int, string|array<string, string>> $urls
	 * @return array<int, string|array<string, string>>
	 */
	public static function removeGoogleHints(array $urls, string $relation): array
	{
		if (!in_array($relation, ['dns-prefetch', 'preconnect'], true) || is_admin() || !Settings::get()['google_fonts_local']) {
			return $urls;
		}

		return array_values(array_filter(
			$urls,
			static function ($url): bool {
				$href = is_array($url) ? (string) ($url['href'] ?? '') : (string) $url;
				return !str_contains($href, 'fonts.googleapis.com') && !str_contains($href, 'fonts.gstatic.com');
			}
		));
	}

	/**
	 * Télécharge les feuilles en attente (action shutdown, après l'envoi de la page).
	 */
	public static function downloadQueue(): void
	{
		if (self::$queue === []) {
			return;
		}

		// Libère le visiteur avant les téléchargements (PHP-FPM).
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
		}

		foreach (self::$queue as $key => $href) {
			self::download($key, $href);
		}

		self::$queue = [];
	}

	/**
	 * Polices hébergées localement, pour l'administration.
	 *
	 * @return array{stylesheets: list<array{families: list<string>, files: int, size: int}>, size: int}
	 */
	public static function status(): array
	{
		$sheets = [];
		$total  = 0;

		foreach (glob(self::dir() . '*.css') ?: [] as $css) {
			$content = (string) file_get_contents($css);

			preg_match_all('/font-family:\s*[\'"]?([^;\'"]+)/i', $content, $families);
			preg_match_all('/url\(([^)]+)\)/i', $content, $files);

			$size = (int) filesize($css);
			foreach (array_unique($files[1]) as $file) {
				$path = self::dir() . trim($file, '\'" ');
				if (is_file($path)) {
					$size += (int) filesize($path);
				}
			}

			$sheets[] = [
				'families' => array_values(array_unique(array_map('trim', $families[1]))),
				'files'    => count(array_unique($files[1])),
				'size'     => $size,
			];
			$total += $size;
		}

		return ['stylesheets' => $sheets, 'size' => $total];
	}

	/**
	 * Supprime toutes les polices locales (elles seront re-téléchargées).
	 */
	public static function clear(): void
	{
		Filesystem::deleteTree(self::dir());
	}

	/**
	 * Télécharge une feuille Google Fonts et ses fichiers.
	 */
	private static function download(string $key, string $href): void
	{
		$lock = 'celeris_gf_' . $key;
		if (get_transient($lock) !== false) {
			return; // Déjà en cours, ou échec récent.
		}
		set_transient($lock, 'running', 5 * MINUTE_IN_SECONDS);

		$css = self::fetch(self::withSwap($href));
		if ($css === null || stripos($css, '@font-face') === false) {
			set_transient($lock, 'failed', self::RETRY_DELAY);
			return;
		}

		$dir = self::dir();
		if (!wp_mkdir_p($dir . 'files')) {
			set_transient($lock, 'failed', self::RETRY_DELAY);
			return;
		}

		preg_match_all('#url\(\s*([\'"]?)(https://fonts\.gstatic\.com/[^)\'"\s]+)\1\s*\)#i', $css, $matches, PREG_SET_ORDER);

		foreach ($matches as $match) {
			$relative = self::fontFileName($match[2]);
			if ($relative === null) {
				set_transient($lock, 'failed', self::RETRY_DELAY);
				return;
			}

			$target = $dir . $relative;
			if (!is_file($target)) {
				$font = self::fetch($match[2]);
				if ($font === null || !wp_mkdir_p(dirname($target)) || !PageCache::writeAtomic($target, $font)) {
					set_transient($lock, 'failed', self::RETRY_DELAY);
					return;
				}
			}

			$css = str_replace($match[0], 'url(' . $relative . ')', $css);
		}

		// Toujours font-display: swap, le texte reste lisible pendant le chargement.
		if (stripos($css, 'font-display') === false) {
			$css = (string) preg_replace('/@font-face\s*{/i', '@font-face{font-display:swap;', $css);
		}

		$css = '/* ' . $href . " — hébergé localement par Celeris */\n" . $css;

		// La feuille est écrite en dernier : sa présence signifie que tout est prêt.
		if (PageCache::writeAtomic(self::cssPath($key), $css)) {
			delete_transient($lock);
		} else {
			set_transient($lock, 'failed', self::RETRY_DELAY);
		}
	}

	/**
	 * Contenu d'une URL Google, ou null.
	 */
	private static function fetch(string $url): ?string
	{
		$response = wp_remote_get($url, ['timeout' => 15, 'user-agent' => self::USER_AGENT]);

		if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
			return null;
		}

		$body = wp_remote_retrieve_body($response);

		return $body !== '' ? $body : null;
	}

	/**
	 * Nom local d'un fichier de police : chemin Google conservé, caractères filtrés.
	 */
	private static function fontFileName(string $url): ?string
	{
		$path     = (string) wp_parse_url($url, PHP_URL_PATH);
		$segments = array_filter(explode('/', $path), static fn(string $segment): bool => $segment !== '');

		foreach ($segments as $segment) {
			if (preg_match('/^[A-Za-z0-9._-]+$/', $segment) !== 1 || $segment === '..' || $segment === '.') {
				return null;
			}
		}

		if ($segments === []) {
			return null;
		}

		// Adresses avec paramètres (ex. /l/font?kit=…) : le nom seul ne suffit pas à les distinguer.
		$query = (string) wp_parse_url($url, PHP_URL_QUERY);
		if ($query !== '') {
			$last                         = array_key_last($segments);
			$segments[$last]             = $segments[$last] . '-' . substr(md5($query), 0, 12);
		}

		return 'files/' . implode('/', $segments);
	}

	private static function queue(string $key, string $href): void
	{
		if (self::$queue === []) {
			add_action('shutdown', [self::class, 'downloadQueue'], PHP_INT_MAX);
		}

		self::$queue[$key] = $href;
	}

	private static function isGoogleStylesheet(string $href): bool
	{
		return preg_match('#^(https?:)?//fonts\.googleapis\.com/css2?\?#i', $href) === 1;
	}

	private static function absolute(string $href): string
	{
		return str_starts_with($href, '//') ? 'https:' . $href : (string) preg_replace('#^http:#i', 'https:', $href);
	}

	/**
	 * Ajoute display=swap à une URL Google Fonts qui n'a pas de paramètre display.
	 *
	 * Traitement en texte brut : add_query_arg() ne garderait qu'un seul des
	 * paramètres « family » répétés de l'API css2 (une par police).
	 */
	private static function withSwap(string $href): string
	{
		if (preg_match('/[?&]display=/', $href) === 1) {
			return $href;
		}

		return $href . (str_contains($href, '?') ? '&' : '?') . 'display=swap';
	}

	/**
	 * Clé d'une feuille : son URL sans le paramètre de version ajouté par WordPress.
	 */
	private static function key(string $href): string
	{
		$href = (string) preg_replace('/([?&])ver=[^&]*(&|$)/', '$1', $href);

		return md5(rtrim($href, '?&'));
	}

	private static function dir(): string
	{
		return Config::cacheDir() . self::DIR . '/';
	}

	private static function cssPath(string $key): string
	{
		return self::dir() . $key . '.css';
	}

	private static function cssUrl(string $key): string
	{
		$url = content_url('cache/celeris/' . self::DIR . '/' . $key . '.css');

		return add_query_arg('ver', (string) filemtime(self::cssPath($key)), $url);
	}
}
