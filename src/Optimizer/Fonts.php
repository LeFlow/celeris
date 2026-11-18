<?php
/**
 * Préchargement des polices et préconnexion aux domaines externes.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Indices de ressources : le navigateur télécharge plus tôt les polices
 * utilisées en haut de page et ouvre à l'avance les connexions externes.
 */
final class Fonts
{
	/** Types MIME des fichiers de polices. */
	private const MIME = [
		'woff2' => 'font/woff2',
		'woff'  => 'font/woff',
		'ttf'   => 'font/ttf',
		'otf'   => 'font/otf',
	];

	public static function register(): void
	{
		add_action('wp_head', [self::class, 'printPreloads'], 1);
		add_filter('wp_resource_hints', [self::class, 'addPreconnects'], 10, 2);
	}

	/**
	 * Balises <link rel="preload"> des polices choisies.
	 */
	public static function printPreloads(): void
	{
		foreach (Settings::get()['preload_fonts'] as $url) {
			$url       = Settings::resolveUrl($url);
			$extension = strtolower(pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

			printf(
				"<link rel=\"preload\" href=\"%s\" as=\"font\" type=\"%s\" crossorigin>\n",
				esc_url($url),
				esc_attr(self::MIME[$extension] ?? 'font/woff2')
			);
		}
	}

	/**
	 * Ajoute les domaines choisis aux préconnexions de WordPress.
	 *
	 * @param array<int, string|array<string, string>> $urls
	 * @return array<int, string|array<string, string>>
	 */
	public static function addPreconnects(array $urls, string $relation): array
	{
		if ($relation !== 'preconnect' || is_admin()) {
			return $urls;
		}

		foreach (Settings::get()['preconnect_domains'] as $origin) {
			$urls[] = ['href' => $origin, 'crossorigin' => 'anonymous'];
		}

		return $urls;
	}
}
