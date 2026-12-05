<?php
/**
 * Compatibilité Sublanguage (multilingue par préfixe d'URL).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * Relance le calcul des URL dans chaque langue, pour vider aussi les
 * traductions d'une page.
 *
 * Sublanguage ne branche ses filtres de traduction de liens que sur le site
 * public (et partiellement dans l'administration) : ils sont ajoutés le
 * temps du calcul, puis retirés.
 */
final class Sublanguage implements Integration
{
	/** Filtres de liens de Sublanguage : hook => [méthode, nombre d'arguments]. */
	private const LINK_FILTERS = [
		'home_url'               => ['translate_home_url', 4],
		'pre_post_link'          => ['pre_translate_permalink', 3],
		'post_link'              => ['translate_permalink', 3],
		'page_link'              => ['translate_page_link', 3],
		'post_type_link'         => ['translate_custom_post_link', 3],
		'post_type_archive_link' => ['translate_post_type_archive_link', 2],
		'term_link'              => ['translate_term_link', 3],
	];

	public static function isAvailable(): bool
	{
		return class_exists('Sublanguage_core');
	}

	public static function label(): string
	{
		return 'Sublanguage';
	}

	public static function register(): void
	{
		add_filter('celeris_cache_localized_urls', [self::class, 'localize'], 10, 2);
		add_filter('celeris_cache_store_page', [self::class, 'allowStorage']);
	}

	/**
	 * Avec la détection automatique de la langue, une adresse sans préfixe de
	 * langue s'affiche dans la langue du navigateur du visiteur : elle ne
	 * doit pas être mise en cache (elle serait servie à tous dans cette langue).
	 */
	public static function allowStorage(bool $store): bool
	{
		global $sublanguage;

		if (!$store) {
			return false;
		}

		$options = get_option('sublanguage');
		if (!is_array($options) || empty($options['autodetect'])) {
			return true;
		}

		if (!is_object($sublanguage) || !method_exists($sublanguage, 'get_languages')) {
			return false;
		}

		// Préfixes des langues présents dans l'adresse demandée.
		$path = (string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
		$base = untrailingslashit((string) wp_parse_url((string) get_option('home'), PHP_URL_PATH));
		$path = substr($path, strlen($base));

		foreach ((array) $sublanguage->get_languages() as $language) {
			$slug = is_object($language) ? (string) ($language->post_name ?? '') : '';
			if ($slug !== '' && ($path === '/' . $slug || str_starts_with($path, '/' . $slug . '/'))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $urls     URL dans la langue courante.
	 * @param callable     $producer Calcul des URL, à relancer par langue.
	 * @return list<string>
	 */
	public static function localize(array $urls, callable $producer): array
	{
		global $sublanguage;

		if (!is_object($sublanguage)
			|| !method_exists($sublanguage, 'get_languages')
			|| !method_exists($sublanguage, 'get_language')
			|| !method_exists($sublanguage, 'set_language')
		) {
			return $urls;
		}

		$languages = $sublanguage->get_languages();
		if (!is_array($languages) || count($languages) < 2) {
			return $urls;
		}

		$current = $sublanguage->get_language();
		$added   = self::addLinkFilters($sublanguage);

		$homeDisabled = property_exists($sublanguage, 'disable_translate_home_url') ? $sublanguage->disable_translate_home_url : null;
		if ($homeDisabled !== null) {
			$sublanguage->disable_translate_home_url = false;
		}

		try {
			foreach ($languages as $language) {
				$sublanguage->set_language($language);
				$urls = array_merge($urls, (array) $producer());
			}
		} finally {
			$sublanguage->set_language($current);

			if ($homeDisabled !== null) {
				$sublanguage->disable_translate_home_url = $homeDisabled;
			}

			foreach ($added as $hook => [$method, $args]) {
				remove_filter($hook, [$sublanguage, $method], 10);
			}
		}

		return $urls;
	}

	/**
	 * Ajoute les filtres de liens absents.
	 *
	 * @return array<string, array{0: string, 1: int}> Filtres ajoutés (à retirer ensuite).
	 */
	private static function addLinkFilters(object $sublanguage): array
	{
		$added = [];

		foreach (self::LINK_FILTERS as $hook => [$method, $args]) {
			if (!method_exists($sublanguage, $method) || has_filter($hook, [$sublanguage, $method]) !== false) {
				continue;
			}

			add_filter($hook, [$sublanguage, $method], 10, $args);
			$added[$hook] = [$method, $args];
		}

		return $added;
	}
}
