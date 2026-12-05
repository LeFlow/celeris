<?php
/**
 * Compatibilité WPML (multilingue).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

use Celeris\Urls;

defined('ABSPATH') || exit;

/**
 * Vide et précharge aussi les traductions.
 *
 * Utilise uniquement l'API publique de WPML (filtres et actions « wpml_* »).
 *
 * Sécurité du cache selon le mode de langue de WPML :
 * - répertoires (/en/) : chaque langue a ses propres adresses, donc ses propres pages en cache ;
 * - paramètre (?lang=en) : une adresse avec un paramètre inconnu n'est jamais mise en cache
 *   (« lang » ne doit pas être ajouté aux paramètres ignorés) ;
 * - domaines : seul le domaine du site a une configuration, les autres ne sont pas mis en cache.
 * La redirection selon la langue du navigateur de WPML se fait en JavaScript : sans effet sur le cache.
 */
final class Wpml implements Integration
{
	/** Évite qu'un calcul lancé pour une traduction ne relance à son tour les traductions. */
	private static bool $running = false;

	public static function isAvailable(): bool
	{
		return defined('ICL_SITEPRESS_VERSION');
	}

	public static function label(): string
	{
		return 'WPML';
	}

	public static function register(): void
	{
		add_filter('celeris_cache_localized_urls', [self::class, 'localize'], 10, 3);
		add_filter('celeris_preload_urls', [self::class, 'preloadTerms']);
	}

	/**
	 * Codes des langues actives (au moins deux, sinon rien à faire).
	 *
	 * @return list<string>
	 */
	private static function languages(): array
	{
		$languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
		if (!is_array($languages)) {
			return [];
		}

		$codes = [];
		foreach ($languages as $key => $language) {
			$code = is_array($language) && isset($language['code']) ? (string) $language['code'] : (string) $key;
			if ($code !== '') {
				$codes[] = $code;
			}
		}

		return count($codes) >= 2 ? $codes : [];
	}

	/**
	 * Relance le calcul des URL dans chaque langue et ajoute les traductions
	 * du contenu concerné.
	 *
	 * @param list<string>         $urls     URL dans la langue courante.
	 * @param callable             $producer Calcul des URL, à relancer par langue.
	 * @param array<string, mixed> $context  Contexte (post, page_id…).
	 * @return list<string>
	 */
	public static function localize(array $urls, callable $producer, array $context = []): array
	{
		if (self::$running) {
			return $urls;
		}

		$languages = self::languages();
		if ($languages === []) {
			return $urls;
		}

		$current = apply_filters('wpml_current_language', null);
		$home    = home_url('/');

		self::$running = true;

		try {
			foreach ($languages as $code) {
				do_action('wpml_switch_language', $code);

				$produced = (array) $producer();

				foreach ($produced as $url) {
					$urls[] = (string) $url;

					// L'accueil n'est pas toujours traduit hors du site public (administration, tâches planifiées).
					if ((string) $url === $home) {
						$urls[] = (string) apply_filters('wpml_permalink', $home, $code);
					}
				}

				$urls = array_merge($urls, self::translationUrls($context, $code));
			}
		} finally {
			do_action('wpml_switch_language', is_string($current) && $current !== '' ? $current : null);
			self::$running = false;
		}

		return $urls;
	}

	/**
	 * URL de la traduction, dans une langue, du contenu concerné.
	 *
	 * @param array<string, mixed> $context
	 * @return list<string>
	 */
	private static function translationUrls(array $context, string $code): array
	{
		if (isset($context['post']) && $context['post'] instanceof \WP_Post) {
			$post = $context['post'];
			$id   = (int) apply_filters('wpml_object_id', $post->ID, $post->post_type, false, $code);

			if ($id > 0 && $id !== $post->ID) {
				$translation = get_post($id);
				if ($translation instanceof \WP_Post && $translation->post_status === 'publish') {
					// Calcul complet pour la traduction (ses termes, son archive), sans relancer les langues.
					return Urls::forPost($translation);
				}
			}

			return [];
		}

		if (isset($context['page_id']) && is_numeric($context['page_id'])) {
			$pageId = (int) $context['page_id'];
			$id     = (int) apply_filters('wpml_object_id', $pageId, 'page', false, $code);

			if ($id > 0 && $id !== $pageId && get_post_status($id) === 'publish') {
				return [(string) get_permalink($id)];
			}
		}

		return [];
	}

	/**
	 * Préchargement : les archives des termes des autres langues
	 * (la liste des termes est filtrée par WPML sur la langue courante).
	 *
	 * @param array<string, int> $items URL => priorité.
	 * @return array<string, int>
	 */
	public static function preloadTerms(array $items): array
	{
		$languages = self::languages();
		if ($languages === []) {
			return $items;
		}

		$taxonomies = array_values(array_filter(get_taxonomies(['public' => true]), 'is_taxonomy_viewable'));
		if ($taxonomies === []) {
			return $items;
		}

		$current = apply_filters('wpml_current_language', null);

		try {
			foreach ($languages as $code) {
				do_action('wpml_switch_language', $code);

				$terms = get_terms(['taxonomy' => $taxonomies, 'hide_empty' => true, 'number' => 5000]);
				if (!is_array($terms)) {
					continue;
				}

				foreach ($terms as $term) {
					$link = get_term_link($term);
					if (is_string($link) && !isset($items[$link])) {
						// Même priorité que les archives de termes du collecteur.
						$items[$link] = 6;
					}
				}
			}
		} finally {
			do_action('wpml_switch_language', is_string($current) && $current !== '' ? $current : null);
		}

		return $items;
	}
}
