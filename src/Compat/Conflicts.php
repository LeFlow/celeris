<?php
/**
 * Détection des autres plugins de cache.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * Deux plugins de cache de pages actifs en même temps se disputent
 * advanced-cache.php et WP_CACHE : on signale ceux qui sont connus.
 */
final class Conflicts
{
	/** Fichier principal => nom affiché. */
	private const PLUGINS = [
		'wp-rocket/wp-rocket.php'                     => 'WP Rocket',
		'w3-total-cache/w3-total-cache.php'           => 'W3 Total Cache',
		'wp-super-cache/wp-cache.php'                 => 'WP Super Cache',
		'wp-fastest-cache/wpFastestCache.php'         => 'WP Fastest Cache',
		'litespeed-cache/litespeed-cache.php'         => 'LiteSpeed Cache',
		'cache-enabler/cache-enabler.php'             => 'Cache Enabler',
		'comet-cache/comet-cache.php'                 => 'Comet Cache',
		'hummingbird-performance/wp-hummingbird.php'  => 'Hummingbird',
		'sg-cachepress/sg-cachepress.php'             => 'Speed Optimizer (SiteGround)',
		'breeze/breeze.php'                           => 'Breeze',
		'swift-performance-lite/performance.php'      => 'Swift Performance',
		'wp-optimize/wp-optimize.php'                 => 'WP-Optimize',
		'nitropack/main.php'                          => 'NitroPack',
	];

	/**
	 * Noms des plugins de cache concurrents actifs.
	 *
	 * @return list<string>
	 */
	public static function activePlugins(): array
	{
		$active = (array) get_option('active_plugins', []);
		$found  = [];

		foreach (self::PLUGINS as $file => $name) {
			if (in_array($file, $active, true)) {
				$found[] = $name;
			}
		}

		return $found;
	}
}
