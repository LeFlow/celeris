<?php
/**
 * Préchargement des liens (Speculation Rules API de WordPress).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Preload;

use Celeris\Config;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Pilote le chargement spéculatif intégré à WordPress (6.8+) : le
 * navigateur charge une page dès que le visiteur montre l'intention de
 * cliquer (survol, appui), et elle s'affiche alors presque instantanément.
 */
final class LinkPreload
{
	/** Modes proposés : valeur du réglage => configuration WordPress (null = désactivé). */
	public const MODES = ['wp', 'off', 'prefetch', 'prerender'];

	public static function register(): void
	{
		if (!function_exists('wp_get_speculation_rules_configuration')) {
			return; // WordPress antérieur à 6.8.
		}

		add_filter('wp_speculation_rules_configuration', [self::class, 'configuration'], 20);
		add_filter('wp_speculation_rules_href_exclude_paths', [self::class, 'excludedPaths'], 20);
	}

	/**
	 * @param array<string, string>|null $config
	 * @return array<string, string>|null
	 */
	public static function configuration(mixed $config): ?array
	{
		// Un autre filtre peut avoir renvoyé une valeur inattendue (false…) : traitée comme « désactivé ».
		if (!is_array($config)) {
			$config = null;
		}

		$settings = Settings::get();
		$mode     = $settings['link_preload'];

		if ($mode === 'off') {
			return null;
		}

		// WordPress désactive le préchargement pour les utilisateurs connectés.
		if (is_user_logged_in()) {
			if (!$settings['link_preload_logged_in'] || !get_option('permalink_structure')) {
				return $config;
			}
			$config ??= ['mode' => 'auto', 'eagerness' => 'auto'];
		}

		if ($config === null) {
			return null;
		}

		return match ($mode) {
			'prefetch'  => ['mode' => 'prefetch', 'eagerness' => 'moderate'],
			'prerender' => ['mode' => 'prerender', 'eagerness' => 'moderate'],
			default     => $config,
		};
	}

	/**
	 * Chemins jamais préchargés : exclusions du cache (panier, compte…)
	 * et exclusions propres au préchargement des liens.
	 *
	 * @param list<string> $paths
	 * @return list<string>
	 */
	public static function excludedPaths(mixed $paths): array
	{
		$paths = is_array($paths) ? $paths : [];
		$settings = Settings::get();

		foreach (array_merge(Config::automaticExcludedPaths(), $settings['excluded_paths']) as $pattern) {
			foreach (self::toUrlPatterns((string) $pattern) ?? [] as $path) {
				$paths[] = $path;
			}
		}

		foreach ($settings['link_preload_exclusions'] as $path) {
			$paths[] = $path;
		}

		return array_values(array_unique($paths));
	}

	/**
	 * Exclusions du cache qui ne peuvent pas être converties en motifs d'URL : leurs pages
	 * peuvent être préchargées (signalé dans l'administration).
	 *
	 * @return list<string>
	 */
	public static function unconvertedPatterns(): array
	{
		$ignored = [];
		foreach (array_merge(Config::automaticExcludedPaths(), Settings::get()['excluded_paths']) as $pattern) {
			if (self::toUrlPatterns((string) $pattern) === null) {
				$ignored[] = (string) $pattern;
			}
		}

		return array_values(array_unique($ignored));
	}

	/**
	 * Motifs d'URL d'une exclusion du cache, ou null si elle ne peut pas être convertie.
	 * Ancres ^ et $ retirées (les exclusions s'appliquent au chemin entier) ; groupes
	 * d'alternatives sans imbrication développés : « /(panier|cart)/.* » donne « /panier/* »
	 * et « /cart/* » (64 motifs au plus).
	 *
	 * @return list<string>|null
	 */
	private static function toUrlPatterns(string $regex): ?array
	{
		$regex   = (string) preg_replace(['#^\^#', '#(?<!\\\\)\$$#'], '', $regex);
		$pending = [$regex];
		$done    = [];

		while ($pending !== []) {
			$current = array_pop($pending);
			if (preg_match('#\((?:\?:)?([^()]*\|[^()]*)\)(?![?*+{])#', $current, $group, PREG_OFFSET_CAPTURE) === 1) {
				foreach (explode('|', $group[1][0]) as $alternative) {
					$pending[] = substr($current, 0, $group[0][1]) . $alternative . substr($current, $group[0][1] + strlen($group[0][0]));
				}
				if (count($pending) + count($done) > 64) {
					return null;
				}
				continue;
			}

			$path = self::toUrlPattern($current);
			if ($path === null) {
				return null;
			}
			$done[] = $path;
		}

		return array_values(array_unique($done));
	}

	/**
	 * Convertit un motif d'exclusion du cache (expression régulière simple)
	 * en motif d'URL : « /panier(/.*)? » devient « /panier* ».
	 *
	 * Les motifs plus complexes sont ignorés (null).
	 */
	private static function toUrlPattern(string $regex): ?string
	{
		$pattern = str_replace(['(/.*)?', '(.*)', '.*', '\\-', '\\.'], ['*', '*', '*', '-', '.'], $regex);

		if (preg_match('#^/[A-Za-z0-9_\-./*%]*$#', $pattern) !== 1) {
			return null;
		}

		return (string) preg_replace('#\*+#', '*', $pattern);
	}
}
