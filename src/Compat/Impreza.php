<?php
/**
 * Compatibilité thème Impreza / Zephyr (UpSolution Core).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * En-têtes, blocs réutilisables, modèles de contenu et grilles du thème
 * s'affichent sur de nombreuses pages : leur modification vide tout le
 * cache, comme celle des options du thème.
 */
final class Impreza implements Integration
{
	/** Types de contenus du thème affichés sur tout le site. */
	private const POST_TYPES = [
		'us_header',
		'us_page_block',
		'us_content_template',
		'us_grid_layout',
	];

	public static function isAvailable(): bool
	{
		return defined('US_CORE_VERSION') || function_exists('us_get_option');
	}

	public static function label(): string
	{
		return 'Impreza / UpSolution Core';
	}

	public static function register(): void
	{
		add_filter('celeris_cache_global_post_types', [self::class, 'globalPostTypes']);
		add_filter('celeris_cache_global_option_prefixes', [self::class, 'globalOptionPrefixes']);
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
	 * Options du thème (usof_options_<thème>) et palette de couleurs.
	 *
	 * @param list<string> $prefixes
	 * @return list<string>
	 */
	public static function globalOptionPrefixes(array $prefixes): array
	{
		return array_merge($prefixes, ['usof_options_', 'usof_color_palette_']);
	}
}
