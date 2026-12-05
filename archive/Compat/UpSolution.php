<?php
/**
 * Compatibilité des thèmes UpSolution (Impreza, Zephyr) : UpSolution Core.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * Seulement ce qui évite des pages fausses ou périmées (règles des modules) ;
 * la vitesse et l'affichage sans geste relèvent des recettes Impreza.
 *
 * Vérifié sur Impreza 9.5.1 avec UpSolution Core 8.40.1 :
 * - en-têtes, modèles de contenu, blocs réutilisables et grilles
 *   (functions/post-types.php : us_header, us_content_template,
 *   us_page_block, us_grid_layout) s'affichent sur de nombreuses pages : leur
 *   modification vide tout le cache, comme celle des options du thème
 *   (usof_options_<thème>, usof/functions/ajax.php) ;
 * - affichage conditionnel d'un élément (filtre us_conditional_param_result) :
 *   quand une condition n'est pas remplie pour la requête, UpSolution Core
 *   interdit la mise en cache de la page (plugins-support/wp_rocket.php),
 *   mais seulement si WP Rocket est actif. La même règle est appliquée ici,
 *   sinon la version d'un visiteur serait servie à tous.
 */
final class UpSolution implements Integration
{
	/** Types de contenus d'UpSolution Core affichés sur tout le site. */
	private const POST_TYPES = ['us_header', 'us_content_template', 'us_page_block', 'us_grid_layout'];

	public static function isAvailable(): bool
	{
		return defined('US_CORE_VERSION');
	}

	public static function label(): string
	{
		return 'UpSolution Core (Impreza, Zephyr)';
	}

	public static function register(): void
	{
		add_filter('celeris_cache_global_post_types', [self::class, 'globalPostTypes']);
		add_filter('celeris_cache_global_option_prefixes', [self::class, 'globalOptionPrefixes']);
		// Même priorité que UpSolution Core pour WP Rocket.
		add_filter('us_conditional_param_result', [self::class, 'conditionalResult'], 501);
	}

	/**
	 * @param list<string> $types
	 * @return list<string>
	 */
	public static function globalPostTypes(array $types): array
	{
		return array_merge($types, self::POST_TYPES);
	}

	/**
	 * @param list<string> $prefixes
	 * @return list<string>
	 */
	public static function globalOptionPrefixes(array $prefixes): array
	{
		return array_merge($prefixes, ['usof_options_']);
	}

	/**
	 * Condition d'affichage non remplie : la page n'est pas mise en cache.
	 */
	public static function conditionalResult(mixed $conditionsAreMet): mixed
	{
		if (!$conditionsAreMet && !defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true);
		}

		return $conditionsAreMet;
	}
}
