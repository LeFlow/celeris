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
 *
 * Les polices fonts.gstatic.com déclarées directement dans une feuille de
 * style (un thème qui recopie les règles de Google Fonts dans son propre
 * fichier CSS) ou dans un bloc <style> de la page sont aussi hébergées sur
 * le site : fichiers CSS traités par Celeris (minification, intégration,
 * CSS utilisé) et blocs <style> (voir localizeFontUrls()).
 */
final class GoogleFonts
{
	/** Sous-dossier du cache, hors des dossiers d'hôte (donc conservé lors d'un vidage complet). */
	private const DIR = '_fonts';

	/** Navigateur récent : Google ne sert le format woff2 et les sous-ensembles qu'à ceux-ci. */
	private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

	/** Durée pendant laquelle un téléchargement échoué n'est pas retenté. */
	private const RETRY_DELAY = HOUR_IN_SECONDS;

	/** Taille maximale d'un fichier de police téléchargé (octets). */
	private const MAX_FONT_SIZE = 5242880;

	/** Taille maximale d'une feuille Google Fonts téléchargée (octets). */
	private const MAX_CSS_SIZE = 1048576;

	/** Signatures des formats de police acceptés : woff2, woff, TrueType, OpenType, TrueType (Apple). */
	private const FONT_SIGNATURES = ['wOF2', 'wOFF', "\x00\x01\x00\x00", 'OTTO', 'true'];

	/** Extensions des fichiers de polices enregistrés (toute autre est remplacée par woff2). */
	private const FONT_EXTENSIONS = ['woff2', 'woff', 'ttf', 'otf', 'eot'];

	/** Nombre maximal de feuilles et de fichiers de polices téléchargés par requête. */
	private const MAX_DOWNLOADS = 40;

	/** Nombre maximal de fichiers de polices préchargés automatiquement. */
	private const MAX_PRELOADS = 4;

	/** Graisses préchargées : texte courant et gras (titres). */
	private const PRELOAD_WEIGHTS = ['400', '700'];

	/** @var array<string, string> Feuilles à télécharger : clé => URL. */
	private static array $queue = [];

	/** @var array<string, string> Polices fonts.gstatic.com à télécharger : URL => fichier local relatif. */
	private static array $fontQueue = [];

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

		// Polices déclarées directement dans les blocs <style> de la page.
		if ($local && stripos($html, 'fonts.gstatic.com') !== false) {
			$html = self::localizeStyleBlocks($html);
		}

		if ((!$local && !$swap) || stripos($html, 'fonts.googleapis.com') === false) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor($html);
		$preloads  = [];

		while ($processor->next_tag('link')) {
			$href = $processor->get_attribute('href');
			$rel  = strtolower((string) $processor->get_attribute('rel'));

			if (!is_string($href) || !str_contains($rel, 'stylesheet') || !self::isGoogleStylesheet($href)) {
				continue;
			}
			// Empreinte d'intégrité (SRI) : une autre adresse ou un autre contenu serait bloqué par le navigateur.
			if ($processor->get_attribute('integrity') !== null) {
				continue;
			}

			$href = self::absolute($href);

			if ($local) {
				$key = self::key($href);

				if (is_file(self::cssPath($key))) {
					$processor->set_attribute('href', self::cssUrl($key));
					if (!empty($settings['google_fonts_preload'])) {
						$preloads = array_merge($preloads, self::latinFiles($key));
					}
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

		return self::addPreloads($processor->get_updated_html(), $preloads);
	}

	/**
	 * Précharge les polices Google hébergées sur le site par Celeris et déclarées
	 * dans les feuilles du site (thème qui recopie Google Fonts dans son CSS, voir
	 * localizeFontUrls()) : mêmes règles que pour les feuilles Google Fonts
	 * (caractères latins, graisses normale et grasse, 4 fichiers au plus).
	 *
	 * Le navigateur ne découvre ces polices qu'en lisant le CSS, tard sur mobile :
	 * le texte s'affiche d'abord dans une police de secours puis change, ce qui
	 * décale la mise en page. Préchargées, elles arrivent pour le premier affichage.
	 *
	 * Après l'étape CSS : sont lus les blocs <style> de la page (CSS utilisé,
	 * feuilles intégrées) et les feuilles locales liées.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function preloadStylesheetFonts(string $html, array $settings): string
	{
		if (empty($settings['google_fonts_local']) || empty($settings['google_fonts_preload'])) {
			return $html;
		}

		$marker = '/' . self::DIR . '/files/';
		$css    = '';

		if (preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $html, $blocks) > 0) {
			foreach ($blocks[1] as $block) {
				if (str_contains($block, $marker)) {
					$css .= $block . "\n";
				}
			}
		}

		$processor = new \WP_HTML_Tag_Processor($html);
		while ($processor->next_tag('link')) {
			$href = $processor->get_attribute('href');
			if (!is_string($href) || !str_contains(strtolower((string) $processor->get_attribute('rel')), 'stylesheet')) {
				continue;
			}
			$path = LocalFile::pathFromUrl($href);
			if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'css' || (int) filesize($path) > 2097152) {
				continue;
			}
			$content = (string) file_get_contents($path);
			if (str_contains($content, $marker)) {
				$css .= $content . "\n";
			}
		}

		if ($css === '') {
			return $html;
		}

		return self::addPreloads($html, self::latinFilesIn($css, $marker));
	}

	/**
	 * Fichiers latins, graisses normale et grasse, des polices hébergées par Celeris
	 * déclarées dans un CSS (URL complètes, sans doublon).
	 *
	 * @return list<string>
	 */
	private static function latinFilesIn(string $css, string $marker): array
	{
		$files = [];

		if (preg_match_all('/@font-face\s*\{([^}]*)\}/i', $css, $blocks) > 0) {
			foreach ($blocks[1] as $block) {
				if (preg_match('/unicode-range\s*:/i', $block) === 1 && preg_match('/U\+0000-00FF/i', $block) !== 1) {
					continue;
				}
				$weight = preg_match('/font-weight\s*:\s*(\d+|normal|bold)/i', $block, $w) === 1 ? strtolower($w[1]) : '400';
				$weight = ['normal' => '400', 'bold' => '700'][$weight] ?? $weight;
				if (!in_array($weight, self::PRELOAD_WEIGHTS, true) || preg_match('/font-style\s*:\s*italic/i', $block) === 1) {
					continue;
				}
				if (preg_match('/url\(\s*[\'"]?([^)\'"\s]*' . preg_quote($marker, '/') . '[^)\'"\s]+\.woff2)[\'"]?\s*\)/i', $block, $url) === 1) {
					$files[] = $url[1];
				}
			}
		}

		return array_values(array_unique($files));
	}

	/**
	 * Fichiers du sous-ensemble latin d'une feuille hébergée localement (URL complètes).
	 *
	 * Le texte d'une page en français n'utilise que ce sous-ensemble : le précharger
	 * fait arriver la police avant le premier affichage, ce qui évite le changement
	 * de police visible (et le décalage du texte) de font-display: swap.
	 *
	 * @return list<string>
	 */
	private static function latinFiles(string $key): array
	{
		$css = (string) file_get_contents(self::cssPath($key));
		$base = trailingslashit(dirname(content_url('cache/celeris/' . self::DIR . '/' . $key . '.css')));
		$files = [];

		if (preg_match_all('/@font-face\s*\{([^}]*)\}/i', $css, $blocks) > 0) {
			foreach ($blocks[1] as $block) {
				// Sous-ensemble latin de base (U+0000-00FF), ou police sans découpage.
				if (preg_match('/unicode-range\s*:/i', $block) === 1 && preg_match('/U\+0000-00FF/i', $block) !== 1) {
					continue;
				}
				// Graisses normale et grasse seulement, sans italique.
				$weight = preg_match('/font-weight\s*:\s*(\d+)/i', $block, $w) === 1 ? $w[1] : '400';
				if (!in_array($weight, self::PRELOAD_WEIGHTS, true) || preg_match('/font-style\s*:\s*italic/i', $block) === 1) {
					continue;
				}
				if (preg_match('/url\(\s*[\'"]?(files\/[^)\'"\s]+\.woff2)[\'"]?\s*\)/i', $block, $url) === 1) {
					$files[] = $base . $url[1];
				}
			}
		}

		return $files;
	}

	/**
	 * Ajoute les préchargements des polices en tête du <head>, sauf celles déjà préchargées.
	 * Au-delà de MAX_PRELOADS fichiers, rien n'est ajouté : trop de préchargements
	 * retarderaient l'image principale.
	 *
	 * @param list<string> $files
	 */
	private static function addPreloads(string $html, array $files): string
	{
		// Polices hébergées par Celeris seulement : jamais un préchargement vers un autre domaine.
		$own   = (string) wp_parse_url(content_url('cache/celeris/' . self::DIR . '/files/'), PHP_URL_PATH);
		$files = array_values(array_unique(array_filter(
			$files,
			static function (string $file) use ($own): bool {
				$host = wp_parse_url($file, PHP_URL_HOST);
				return str_starts_with((string) wp_parse_url($file, PHP_URL_PATH), $own)
					&& (!is_string($host) || strcasecmp($host, (string) wp_parse_url(home_url(), PHP_URL_HOST)) === 0);
			}
		)));
		if ($files === [] || count($files) > self::MAX_PRELOADS) {
			return $html;
		}

		$head = stripos($html, '<head');
		$end  = $head === false ? false : strpos($html, '>', $head);
		if ($end === false) {
			return $html;
		}

		$links = '';
		foreach ($files as $file) {
			$path = (string) wp_parse_url($file, PHP_URL_PATH);
			if ($path !== '' && preg_match('#<link\b[^>]*\brel=["\']?preload\b[^>]*' . preg_quote($path, '#') . '#i', $html) === 1) {
				continue;
			}
			$links .= sprintf('<link rel="preload" href="%s" as="font" type="font/woff2" crossorigin data-celeris="font">', esc_url($file)) . "\n";
		}

		return $links === '' ? $html : substr_replace($html, "\n" . $links, $end + 1, 0);
	}

	/**
	 * Pas de mise en cache tant qu'une police est en cours de téléchargement :
	 * la page enregistrée garderait le lien vers Google.
	 */
	public static function allowStorage(bool $store): bool
	{
		return $store && self::$queue === [] && self::$fontQueue === [];
	}

	/**
	 * Remplace les polices fonts.gstatic.com d'un CSS par leur copie locale.
	 *
	 * Une police pas encore téléchargée garde son adresse Google et part en file
	 * d'attente (téléchargement en fin de requête, page non mise en cache) :
	 * $complete passe alors à false, le CSS ne doit pas être enregistré tel quel.
	 * Sans le réglage « Héberger les polices Google sur le site », rien ne change.
	 */
	public static function localizeFontUrls(string $css, bool &$complete = true): string
	{
		if (stripos($css, 'fonts.gstatic.com') === false || empty(Settings::get()['google_fonts_local'])) {
			return $css;
		}

		return (string) preg_replace_callback(
			'#url\(\s*([\'"]?)((?:https?:)?//fonts\.gstatic\.com/[^)\'"\s]+)\1\s*\)#i',
			static function (array $match) use (&$complete): string {
				$url      = str_starts_with($match[2], '//') ? 'https:' . $match[2] : (string) preg_replace('#^http:#i', 'https:', $match[2]);
				$relative = self::fontFileName($url);
				if ($relative === null) {
					return $match[0];
				}

				if (is_file(self::dir() . $relative)) {
					return 'url(' . content_url('cache/celeris/' . self::DIR . '/' . $relative) . ')';
				}

				// Échec récent : adresse Google gardée, sans bloquer la mise en cache.
				if (get_transient('celeris_gff_' . md5($url)) !== 'failed') {
					self::queueFont($url, $relative);
					$complete = false;
				}

				return $match[0];
			},
			$css
		);
	}

	/**
	 * Polices fonts.gstatic.com des blocs <style> de la page.
	 */
	private static function localizeStyleBlocks(string $html): string
	{
		return (string) preg_replace_callback(
			'#(<style\b[^>]*>)(.*?)(</style>)#is',
			static fn(array $match): string => stripos($match[2], 'fonts.gstatic.com') === false ? $match[0] : $match[1] . self::localizeFontUrls($match[2]) . $match[3],
			$html
		);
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
		if (self::$queue === [] && self::$fontQueue === []) {
			return;
		}

		// Libère le visiteur avant les téléchargements (PHP-FPM).
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
		}

		foreach (self::$queue as $key => $href) {
			self::download($key, $href);
		}

		foreach (self::$fontQueue as $url => $relative) {
			self::downloadFont($url, $relative);
		}

		self::$queue     = [];
		self::$fontQueue = [];
	}

	/**
	 * Télécharge une police fonts.gstatic.com déclarée dans une feuille du site.
	 */
	private static function downloadFont(string $url, string $relative): void
	{
		$lock = 'celeris_gff_' . md5($url);
		if (get_transient($lock) !== false) {
			return; // Déjà en cours, ou échec récent.
		}
		set_transient($lock, 'running', 5 * MINUTE_IN_SECONDS);

		$target = self::dir() . $relative;
		$font   = self::fetch($url);
		if ($font === null || !self::isFont($font) || !PageCache::makeDir(dirname($target)) || !PageCache::writeAtomic($target, $font)) {
			set_transient($lock, 'failed', self::RETRY_DELAY);
			return;
		}

		delete_transient($lock);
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

		$css = self::fetch(self::withSwap($href), self::MAX_CSS_SIZE);
		if ($css === null || !self::isFontCss($css)) {
			set_transient($lock, 'failed', self::RETRY_DELAY);
			return;
		}

		$dir = self::dir();
		if (!PageCache::makeDir($dir . 'files')) {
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
				if ($font === null || !self::isFont($font) || !PageCache::makeDir(dirname($target)) || !PageCache::writeAtomic($target, $font)) {
					set_transient($lock, 'failed', self::RETRY_DELAY);
					return;
				}
			}

			$css = str_replace($match[0], 'url(' . $relative . ')', $css);
		}

		// Toute police doit maintenant être servie par le site : une adresse restée externe est refusée.
		if (preg_match('#url\(\s*[\'"]?(?!files/)#i', $css) === 1) {
			set_transient($lock, 'failed', self::RETRY_DELAY);
			return;
		}

		// Toujours font-display: swap, le texte reste lisible pendant le chargement.
		if (stripos($css, 'font-display') === false) {
			$css = (string) preg_replace('/@font-face\s*{/i', '@font-face{font-display:swap;', $css);
		}

		// Adresse d'origine en commentaire, sans fin de commentaire possible.
		$css = '/* ' . str_replace('*/', '* /', $href) . " — hébergé localement par Celeris */\n" . $css;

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
	private static function fetch(string $url, int $max = self::MAX_FONT_SIZE): ?string
	{
		// Sans redirection (domaines Google fixés) et taille bornée pendant le téléchargement.
		$response = wp_remote_get($url, ['timeout' => 15, 'redirection' => 0, 'limit_response_size' => $max + 1, 'user-agent' => self::USER_AGENT]);

		if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
			return null;
		}

		$body = wp_remote_retrieve_body($response);

		return $body !== '' ? $body : null;
	}

	/**
	 * Fichier reçu de Google réellement une police (signature du format) et de taille raisonnable.
	 */
	private static function isFont(string $content): bool
	{
		if (strlen($content) > self::MAX_FONT_SIZE) {
			return false;
		}

		foreach (self::FONT_SIGNATURES as $signature) {
			if (str_starts_with($content, $signature)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Feuille reçue de Google faite seulement de règles @font-face (et de commentaires),
	 * sans balise : rien d'autre ne doit être enregistré puis servi par le site.
	 */
	private static function isFontCss(string $css): bool
	{
		if (strlen($css) > self::MAX_CSS_SIZE || str_contains($css, '<') || stripos($css, '@font-face') === false) {
			return false;
		}

		$rest = preg_replace('#/\*.*?\*/#s', '', $css);
		$rest = is_string($rest) ? preg_replace('#@font-face\s*\{[^{}]*\}#i', '', $rest) : null;

		return is_string($rest) && trim($rest) === '';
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

		$segments = array_values($segments);
		$last     = count($segments) - 1;

		// Dossiers sans point : un nom comme « x.php » ne peut pas désigner un dossier exécuté.
		for ($i = 0; $i < $last; $i++) {
			$segments[$i] = str_replace('.', '-', $segments[$i]);
		}

		// Nom du fichier : extension de police seulement (woff2 par défaut), aucun autre point.
		// Le serveur ne peut alors ni l'exécuter (.php, .phtml, « x.php.woff2 » avec certains
		// réglages d'Apache), ni le prendre pour une configuration (.htaccess, .user.ini).
		$name = $segments[$last];
		$dot  = strrpos($name, '.');
		$ext  = $dot === false ? '' : strtolower(substr($name, $dot + 1));
		if (in_array($ext, self::FONT_EXTENSIONS, true)) {
			$base = substr($name, 0, (int) $dot);
		} else {
			$base = $name;
			$ext  = 'woff2';
		}
		$base = trim(str_replace('.', '-', $base), '-');
		if ($base === '') {
			return null;
		}

		// Adresses avec paramètres (ex. /l/font?kit=…) : le nom seul ne suffit pas à les distinguer.
		$query = (string) wp_parse_url($url, PHP_URL_QUERY);
		if ($query !== '') {
			$base .= '-' . substr(md5($query), 0, 12);
		}
		$segments[$last] = $base . '.' . $ext;

		return 'files/' . implode('/', $segments);
	}

	private static function queue(string $key, string $href): void
	{
		if (count(self::$queue) + count(self::$fontQueue) >= self::MAX_DOWNLOADS) {
			return;
		}

		if (self::$queue === [] && self::$fontQueue === []) {
			add_action('shutdown', [self::class, 'downloadQueue'], PHP_INT_MAX);
		}

		self::$queue[$key] = $href;
	}

	private static function queueFont(string $url, string $relative): void
	{
		if (count(self::$queue) + count(self::$fontQueue) >= self::MAX_DOWNLOADS) {
			return;
		}

		if (self::$queue === [] && self::$fontQueue === []) {
			add_action('shutdown', [self::class, 'downloadQueue'], PHP_INT_MAX);
		}

		self::$fontQueue[$url] = $relative;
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
