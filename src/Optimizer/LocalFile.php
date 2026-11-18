<?php
/**
 * Correspondance entre URL et fichiers locaux.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

defined('ABSPATH') || exit;

/**
 * Retrouve le fichier local d'une URL du site, sans jamais sortir de
 * l'installation WordPress.
 */
final class LocalFile
{
	/**
	 * Chemin du fichier correspondant à une URL du site, ou null.
	 */
	public static function pathFromUrl(string $url): ?string
	{
		// Sans requête ni ancre.
		$url = (string) preg_replace('/[?#].*$/', '', html_entity_decode($url, ENT_QUOTES));

		if (str_starts_with($url, '//')) {
			$url = (is_ssl() ? 'https:' : 'http:') . $url;
		}

		$bases = [
			[set_url_scheme(content_url()), WP_CONTENT_DIR],
			[set_url_scheme(site_url()), ABSPATH],
		];

		foreach ($bases as [$baseUrl, $baseDir]) {
			$candidates = [$baseUrl, set_url_scheme($baseUrl, 'http'), set_url_scheme($baseUrl, 'https')];

			// URL relative à la racine du domaine : /wp-content/…
			$basePath = (string) wp_parse_url($baseUrl, PHP_URL_PATH);
			if ($basePath !== '' && str_starts_with($url, '/') && !str_starts_with($url, '//')) {
				$candidates[] = $basePath;
			}

			foreach ($candidates as $candidate) {
				$candidate = untrailingslashit($candidate);
				if ($candidate === '' || !str_starts_with($url, $candidate . '/')) {
					continue;
				}

				$relative = rawurldecode(substr($url, strlen($candidate)));
				if (str_contains($relative, "\0")) {
					return null; // realpath() lèverait une ValueError.
				}
				$path     = realpath(untrailingslashit($baseDir) . $relative);
				$root     = realpath($baseDir);

				if ($path === false || $root === false || !is_file($path)) {
					return null;
				}

				// Garde-fou contre les remontées de dossier.
				if (!str_starts_with(wp_normalize_path($path), trailingslashit(wp_normalize_path($root)))) {
					return null;
				}

				return $path;
			}
		}

		return null;
	}
}
