<?php
/**
 * Compatibilité Polylang (multilingue).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

use Celeris\Urls;

defined('ABSPATH') || exit;

/**
 * Vide et précharge aussi les traductions et l'accueil de chaque langue
 * (le préchargement de l'accueil passe par le même calcul : Urls::localize).
 *
 * Polylang 3.9.2 : chaque traduction est un contenu distinct, dont les
 * adresses portent déjà sa langue (/en/…). Sans ce module, modifier un
 * contenu ne vidait ni ses traductions (Polylang synchronise entre elles
 * catégories, étiquettes et champs) ni l'accueil de sa langue : seul
 * l'accueil de la langue par défaut l'était (constaté sur le site de test).
 *
 * Utilise uniquement l'API publique de Polylang (fonctions pll_*).
 * Langue en paramètre (?lang=en) : une adresse avec un paramètre inconnu
 * n'est jamais mise en cache ; langues sur des domaines distincts : seul le
 * domaine du site est mis en cache.
 */
final class Polylang implements Integration
{
	/** Évite qu'un calcul lancé pour une traduction ne relance à son tour les traductions. */
	private static bool $running = false;

	public static function isAvailable(): bool
	{
		return function_exists('pll_languages_list') && function_exists('pll_get_post_translations');
	}

	public static function label(): string
	{
		return 'Polylang';
	}

	public static function register(): void
	{
		add_filter('celeris_cache_localized_urls', [self::class, 'localize'], 10, 3);
		add_filter('celeris_delay_js_exclusions', [self::class, 'delayExclusions']);
	}

	/**
	 * Cookie de langue (src/integrations/cache/cache-compat.php, add_cookie_script) :
	 * écrit par un petit script en ligne, prévu pour les pages en cache. Retardé, il
	 * n'est posé qu'au premier geste du visiteur. L'accueil racine avec détection de
	 * la langue du navigateur est déjà signalé par Polylang comme non cacheable
	 * (DONOTCACHEPAGE, même fichier), ce que Celeris respecte.
	 *
	 * @param list<string> $exclusions
	 * @return list<string>
	 */
	public static function delayExclusions(array $exclusions): array
	{
		return array_merge($exclusions, ['pll_cookie_script']);
	}

	/**
	 * Langues actives (au moins deux, sinon rien à faire).
	 *
	 * @return list<string>
	 */
	private static function languages(): array
	{
		$slugs = array_values(array_filter(array_map('strval', (array) pll_languages_list(['fields' => 'slug']))));

		return count($slugs) >= 2 ? $slugs : [];
	}

	/**
	 * Ajoute les traductions du contenu concerné (calcul complet : leurs
	 * termes, leur archive) et l'accueil de chaque langue concernée.
	 *
	 * @param list<string>         $urls     URL dans la langue courante.
	 * @param callable             $producer Calcul des URL (non relancé : Polylang donne déjà la bonne langue).
	 * @param array<string, mixed> $context  Contexte (post, page_id…).
	 * @return list<string>
	 */
	public static function localize(array $urls, callable $producer, array $context = []): array
	{
		if (self::$running || self::languages() === []) {
			return $urls;
		}

		self::$running = true;

		try {
			$ids = [];
			if (isset($context['post']) && $context['post'] instanceof \WP_Post) {
				$ids = array_map('intval', (array) pll_get_post_translations($context['post']->ID));
				unset($ids[array_search($context['post']->ID, $ids, true)]);
			} elseif (isset($context['page_id']) && is_numeric($context['page_id'])) {
				$ids = array_map('intval', (array) pll_get_post_translations((int) $context['page_id']));
			}

			$languages = [];
			if (isset($context['post']) && $context['post'] instanceof \WP_Post) {
				$languages[] = (string) pll_get_post_language($context['post']->ID);
			}

			foreach ($ids as $language => $id) {
				$translation = get_post($id);
				if (!$translation instanceof \WP_Post || $translation->post_status !== 'publish') {
					continue;
				}

				$languages[] = (string) $language;
				$urls        = array_merge($urls, isset($context['post']) ? Urls::forPost($translation) : [(string) get_permalink($translation)]);
			}

			// L'accueil de chaque langue concernée (la liste des articles y est propre à la langue) ;
			// sans contenu (préchargement de l'accueil, vidage complet) : toutes les langues.
			if (in_array(home_url('/'), $urls, true)) {
				foreach (array_unique(array_filter($context === [] ? self::languages() : $languages)) as $language) {
					$urls[] = (string) pll_home_url($language);
				}
			}
		} finally {
			self::$running = false;
		}

		return $urls;
	}
}
