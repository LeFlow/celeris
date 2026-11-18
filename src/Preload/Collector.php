<?php
/**
 * Liste des URL à précharger.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Preload;

use Celeris\Config;
use Celeris\Engine\Request;
use Celeris\Settings;
use Celeris\Urls;

defined('ABSPATH') || exit;

/**
 * Rassemble les URL publiques du site, dans l'ordre où il vaut mieux les
 * générer : accueil, pages, autres contenus, archives.
 *
 * Les URL viennent de la base de données (aucun plan de site requis),
 * complétées au besoin par les plans de site indiqués dans les réglages.
 */
final class Collector
{
	/** Nombre maximal d'URL préchargées. */
	private const MAX_URLS = 5000;

	/** Nombre maximal de plans de site lus (index compris). */
	private const MAX_SITEMAPS = 50;

	/** Taille maximale d'un plan de site téléchargé (octets). */
	private const SITEMAP_MAX_SIZE = 10 * 1024 * 1024;

	/** Durée maximale de lecture des plans de site (secondes). */
	private const SITEMAP_BUDGET = 30.0;

	/**
	 * @return list<array{url: string, priority: int}>
	 */
	public static function collect(): array
	{
		/**
		 * Nombre maximal d'URL préchargées.
		 *
		 * @param int $max
		 */
		$max   = (int) apply_filters('celeris_preload_max_urls', self::MAX_URLS);
		$items = [];

		$add = static function (array $urls, int $priority) use (&$items): void {
			foreach ($urls as $url) {
				if (is_string($url) && $url !== '' && !isset($items[$url])) {
					$items[$url] = $priority;
				}
			}
		};

		// Accueil, dans toutes les langues.
		$add(Urls::localize(static fn(): array => [home_url('/')]), 1);

		// Contenus publiés : pages d'abord.
		// Types réellement consultables (pas les blocs ou modèles internes d'un thème).
		$types = array_values(array_filter(array_diff(get_post_types(['public' => true]), ['attachment']), 'is_post_type_viewable'));
		usort($types, static fn(string $a, string $b): int => ($a === 'page' ? 0 : 1) <=> ($b === 'page' ? 0 : 1));

		foreach ($types as $type) {
			$ids = get_posts([
				'post_type'        => $type,
				'post_status'      => 'publish',
				'has_password'     => false,
				'posts_per_page'   => $max,
				'fields'           => 'ids',
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			]);

			if ($ids !== []) {
				// Une seule requête pour charger les contenus, au lieu d'une par permalien.
				_prime_post_caches(array_map('intval', $ids), false, false);
				$add(Urls::localize(static fn(): array => array_map(static fn(int $id): string => (string) get_permalink($id), $ids)), $type === 'page' ? 2 : 5);
			}

			$archive = get_post_type_archive_link($type);
			if (is_string($archive)) {
				$add(Urls::localize(static fn(): array => [(string) get_post_type_archive_link($type)]), 3);
			}
		}

		// Archives des termes non vides.
		$taxonomies = array_filter(get_taxonomies(['public' => true]), 'is_taxonomy_viewable');
		if ($taxonomies !== []) {
			$terms = get_terms(['taxonomy' => array_values($taxonomies), 'hide_empty' => true, 'number' => $max]);

			if (is_array($terms) && $terms !== []) {
				$add(Urls::localize(static function () use ($terms): array {
					$links = [];
					foreach ($terms as $term) {
						$link = get_term_link($term);
						if (is_string($link)) {
							$links[] = $link;
						}
					}
					return $links;
				}), 6);
			}
		}

		// Plans de site indiqués dans les réglages (URL que la base ne connaît pas).
		$add(self::sitemapUrls(Settings::get()['preload_sitemaps']), 8);

		/**
		 * URL à précharger : URL => priorité (plus petit = plus tôt).
		 *
		 * @param array<string, int> $items
		 */
		$items = (array) apply_filters('celeris_preload_urls', $items);

		return self::filter($items, $max);
	}

	/**
	 * Ne garde que les URL du site que le cache accepte, dans la limite fixée.
	 *
	 * @param array<string, int> $items
	 * @return list<array{url: string, priority: int}>
	 */
	private static function filter(array $items, int $max): array
	{
		$config = Config::build();
		$host   = Config::host();
		$scheme = (string) wp_parse_url(home_url(), PHP_URL_SCHEME);
		$result = [];

		asort($items, SORT_NUMERIC);

		foreach ($items as $url => $priority) {
			$url = set_url_scheme((string) $url, $scheme);

			if (!self::isSiteUrl($url, $host)) {
				continue;
			}

			$request = Request::forUrl($url, $config);
			if ($request === null || $request->bypassReason() !== null) {
				continue;
			}

			$result[$url] = ['url' => $url, 'priority' => (int) $priority];

			if (count($result) >= $max) {
				break;
			}
		}

		return array_values($result);
	}

	/**
	 * URL listées dans des plans de site (index de plans de site compris).
	 *
	 * @param list<string> $sitemaps
	 * @return list<string>
	 */
	private static function sitemapUrls(array $sitemaps): array
	{
		$host  = Config::host();
		$urls  = [];
		$queue = [];
		$read  = 0;
		$start = microtime(true);

		foreach ($sitemaps as $sitemap) {
			// Chemin relatif (« /sitemap.xml ») : adresse de ce site.
			$queue[] = str_starts_with($sitemap, '/') ? home_url($sitemap) : $sitemap;
		}

		while ($queue !== [] && $read < self::MAX_SITEMAPS && microtime(true) - $start < self::SITEMAP_BUDGET) {
			$sitemap = (string) array_shift($queue);
			++$read;

			// Uniquement les plans de site de ce site : aucune requête vers un autre serveur.
			if (!self::isSiteUrl($sitemap, $host)) {
				continue;
			}

			$response = wp_safe_remote_get(
				$sitemap,
				[
					'timeout'             => 10,
					'redirection'         => 0,
					'limit_response_size' => self::SITEMAP_MAX_SIZE,
				]
			);
			if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
				continue;
			}

			$xml = wp_remote_retrieve_body($response);
			preg_match_all('#<loc>\s*(.*?)\s*</loc>#is', $xml, $matches);

			$locations = array_map(static fn(string $loc): string => html_entity_decode($loc, ENT_QUOTES | ENT_XML1), $matches[1]);

			// Index : chaque <loc> est un autre plan de site.
			if (stripos($xml, '<sitemapindex') !== false) {
				array_push($queue, ...$locations);
			} else {
				array_push($urls, ...$locations);
			}
		}

		return $urls;
	}

	/**
	 * L'adresse appartient à ce site : http(s), même hôte, même port, sans identifiants.
	 */
	private static function isSiteUrl(string $url, string $host): bool
	{
		$parts = wp_parse_url($url);
		$home  = wp_parse_url(home_url());

		if (!is_array($parts) || !is_array($home) || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}

		if (!in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
			return false;
		}

		return Request::normalizeHost((string) ($parts['host'] ?? '')) === $host
			&& ($parts['port'] ?? null) === ($home['port'] ?? null);
	}
}
