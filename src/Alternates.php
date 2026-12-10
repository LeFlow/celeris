<?php
/**
 * Versions d'une page dans les autres langues (liens hreflang).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

use Celeris\Engine\Request;

defined('ABSPATH') || exit;

/**
 * Base générique « traductions » : les versions d'une page dans les autres
 * langues sont lues dans les liens <link rel="alternate" hreflang="…"> de
 * l'en-tête de la page (norme suivie par les extensions de traduction et de
 * référencement), sans connaître l'extension qui les produit.
 *
 * Servent au vidage (une page vidée entraîne ses traductions) et au
 * préchargement (une page préchargée fait découvrir ses traductions). Seules
 * les adresses du site lui-même sont retenues.
 */
final class Alternates
{
	/** Taille lue au plus dans une page en cache : l'en-tête suffit. */
	private const MAX_READ = 262144;

	/** Nombre maximal de versions retenues pour une page. */
	private const MAX_ALTERNATES = 100;

	/**
	 * Versions d'une page dans les autres langues, d'après sa copie en cache
	 * (vide si la page n'est pas en cache).
	 *
	 * @return list<string>
	 */
	public static function ofCachedUrl(string $url): array
	{
		$parts = wp_parse_url($url);
		if (!is_array($parts)) {
			return [];
		}

		$host = Request::normalizeHost((string) ($parts['host'] ?? ''));
		$path = Request::normalizePath((string) ($parts['path'] ?? '/'));

		if ($host !== Config::host() || $path === null) {
			return [];
		}

		$dir = dirname(Request::fileFor(Config::cacheDir(), $host, $path, false));

		// Une seule copie suffit (ordinateur ou mobile, http ou https, « noindex ») : mêmes liens de langue.
		$base = \Celeris\Filesystem::globEscape($dir);
		foreach (array_merge(glob($base . '/index*.html') ?: [], glob($base . '/index*.noindex.html.php') ?: []) as $file) {
			if (is_file($file)) {
				return self::ofFile($file, $url);
			}
		}

		return [];
	}

	/**
	 * Versions dans les autres langues lues dans un fichier HTML.
	 *
	 * @return list<string>
	 */
	public static function ofFile(string $file, string $url): array
	{
		$html = @file_get_contents($file, false, null, 0, self::MAX_READ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

		return is_string($html) ? self::fromHtml($html, $url) : [];
	}

	/**
	 * Versions dans les autres langues déclarées dans l'en-tête d'une page.
	 *
	 * @param string $url Adresse de la page (exclue du résultat, sert aussi aux adresses relatives).
	 * @return list<string>
	 */
	public static function fromHtml(string $html, string $url): array
	{
		$end = stripos($html, '</head>');
		if ($end !== false) {
			$html = substr($html, 0, $end);
		}

		if (stripos($html, 'hreflang') === false) {
			return [];
		}

		$self      = self::key($url);
		$processor = new \WP_HTML_Tag_Processor($html);
		$found     = [];

		while (count($found) < self::MAX_ALTERNATES && $processor->next_tag('link')) {
			$rel      = strtolower((string) $processor->get_attribute('rel'));
			$hreflang = $processor->get_attribute('hreflang');
			$href     = $processor->get_attribute('href');

			if (!is_string($hreflang) || !is_string($href) || !in_array('alternate', preg_split('/\s+/', $rel) ?: [], true)) {
				continue;
			}

			$alternate = self::absolute(trim($href), $url);
			$key       = $alternate === null ? null : self::key($alternate);

			if ($key !== null && $key !== $self) {
				$found[$key] = $alternate;
			}
		}

		/**
		 * Versions d'une page dans les autres langues, retenues pour le vidage
		 * et le préchargement.
		 *
		 * @param list<string> $alternates Adresses du site lui-même.
		 * @param string       $url        Adresse de la page.
		 */
		return array_values((array) apply_filters('celeris_cache_alternate_urls', array_values($found), $url));
	}

	/**
	 * Adresse absolue du site, ou null (autre domaine, adresse invalide).
	 */
	private static function absolute(string $href, string $base): ?string
	{
		if ($href === '' || str_starts_with($href, '#')) {
			return null;
		}

		if (str_starts_with($href, '//')) {
			$href = (string) wp_parse_url($base, PHP_URL_SCHEME) . ':' . $href;
		} elseif (str_starts_with($href, '/')) {
			$scheme = (string) wp_parse_url($base, PHP_URL_SCHEME);
			$host   = (string) wp_parse_url($base, PHP_URL_HOST);
			$port   = wp_parse_url($base, PHP_URL_PORT);
			$href   = $scheme . '://' . $host . ($port ? ':' . $port : '') . $href;
		} elseif (!preg_match('#^https?://#i', $href)) {
			return null;
		}

		// Langue en paramètre (?lang=en) : une adresse avec paramètre n'est jamais mise en cache.
		if (wp_parse_url($href, PHP_URL_QUERY) !== null) {
			return null;
		}

		// Même hôte, même port, sans identifiants : ces adresses sont ensuite visitées par le préchargement.
		return \Celeris\Urls::isOwnUrl($href) ? $href : null;
	}

	/**
	 * Clé de comparaison : hôte et chemin (la page elle-même n'est pas une traduction).
	 */
	private static function key(string $url): ?string
	{
		$parts = wp_parse_url($url);
		if (!is_array($parts)) {
			return null;
		}

		$path = Request::normalizePath((string) ($parts['path'] ?? '/'));

		return $path === null ? null : Request::normalizeHost((string) ($parts['host'] ?? '')) . rtrim($path, '/');
	}
}
