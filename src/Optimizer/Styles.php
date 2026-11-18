<?php
/**
 * Feuilles de style minifiées.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Config;
use Celeris\Engine\PageCache;
use Celeris\Filesystem;

defined('ABSPATH') || exit;

/**
 * Remplace chaque feuille de style locale par sa copie minifiée, stockée
 * dans le cache (cache/celeris/_assets/). La copie est recréée dès que le
 * fichier d'origine change.
 */
final class Styles
{
	private const DIR = '_assets';

	/** À incrémenter à chaque changement du minifieur. */
	private const MINIFIER_VERSION = '2';

	/** Une copie inutilisée depuis ce délai est supprimée (secondes). */
	private const UNUSED_LIFETIME = 30 * DAY_IN_SECONDS;

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function process(string $html, array $settings): string
	{
		if (empty($settings['minify_css']) || stripos($html, 'stylesheet') === false) {
			return $html;
		}

		$exclusions = (array) $settings['css_exclusions'];
		$processor  = new \WP_HTML_Tag_Processor($html);

		while ($processor->next_tag('link')) {
			$rel  = strtolower((string) $processor->get_attribute('rel'));
			$href = $processor->get_attribute('href');

			if (!str_contains($rel, 'stylesheet') || !is_string($href) || $href === '') {
				continue;
			}

			if (self::isExcluded($href, (string) $processor->get_attribute('id'), $exclusions)) {
				continue;
			}

			// Empreinte d'intégrité (SRI) : une copie modifiée serait bloquée par le navigateur.
			if ($processor->get_attribute('integrity') !== null) {
				continue;
			}

			// Fichiers déjà produits par Celeris (polices locales, copies minifiées).
			if (str_contains($href, '/cache/celeris/')) {
				continue;
			}

			$minified = self::minifiedUrl($href);
			if ($minified !== null) {
				$processor->set_attribute('href', $minified);
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Supprime toutes les copies minifiées.
	 */
	public static function clear(): void
	{
		Filesystem::deleteTree(self::dir());
	}

	/**
	 * Supprime les copies inutilisées depuis longtemps (tâche horaire).
	 */
	public static function cleanup(): void
	{
		// Une copie n'est « rajeunie » que lorsqu'une page qui l'utilise est régénérée :
		// le délai doit dépasser la durée de vie des pages en cache (0 = jamais de nettoyage).
		$lifespan = (int) \Celeris\Settings::get()['lifespan_hours'] * HOUR_IN_SECONDS;
		if ($lifespan <= 0) {
			return;
		}

		Filesystem::deleteOlderThan(self::dir(), max(self::UNUSED_LIFETIME, $lifespan + 7 * DAY_IN_SECONDS));
	}

	/**
	 * Nombre et taille des copies, pour l'administration.
	 *
	 * @return array{files: int, bytes: int}
	 */
	public static function stats(): array
	{
		$stats = ['files' => 0, 'bytes' => 0];

		foreach (glob(self::dir() . '*.css') ?: [] as $file) {
			++$stats['files'];
			$stats['bytes'] += (int) filesize($file);
		}

		return $stats;
	}

	/**
	 * URL de la copie minifiée d'une feuille locale, ou null (feuille externe,
	 * déjà minifiée, illisible…).
	 */
	private static function minifiedUrl(string $href): ?string
	{
		$path = LocalFile::pathFromUrl($href);
		if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'css') {
			return null;
		}

		// Fichier déjà minifié par son auteur : rien à gagner.
		if (str_ends_with(strtolower($path), '.min.css')) {
			return null;
		}

		$mtime = (int) filemtime($path);
		// La version du minifieur fait partie de la clé : une correction régénère toutes les copies.
		$key   = md5($path . '|' . $mtime . '|' . filesize($path) . '|' . self::MINIFIER_VERSION);
		$file  = self::dir() . $key . '.css';

		if (!is_file($file)) {
			if (!self::build($path, $href, $file)) {
				return null;
			}
		} elseif ((int) filemtime($file) < time() - DAY_IN_SECONDS) {
			// Copie toujours utilisée : on la rajeunit pour que le nettoyage ne la supprime pas.
			touch($file);
		}

		return content_url('cache/celeris/' . self::DIR . '/' . $key . '.css');
	}

	/**
	 * Crée la copie minifiée.
	 */
	private static function build(string $path, string $href, string $target): bool
	{
		$css = file_get_contents($path);
		if ($css === false || trim($css) === '') {
			return false;
		}

		// Dossier d'origine de la feuille (seul son chemin compte pour réécrire les chemins relatifs).
		$basePath = (string) wp_parse_url((string) preg_replace('#[?\#].*$#', '', $href), PHP_URL_PATH);
		$base     = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);

		$minified = CssMinifier::minify($css, $base);
		if ($minified === null) {
			return false;
		}

		// Garde-fou : un résultat vide ou aux accolades déséquilibrées n'est pas utilisé.
		if ($minified === '' && trim((string) preg_replace('#/\*.*?\*/#s', '', $css)) !== '') {
			return false;
		}
		if (substr_count($minified, '{') !== substr_count($minified, '}')) {
			return false;
		}

		// Autant de blocs qu'à l'origine (hors commentaires), sinon la copie n'est pas utilisée.
		$originalBlocks = substr_count((string) preg_replace('#/\*.*?\*/#s', '', $css), '{');
		if (substr_count($minified, '{') < $originalBlocks) {
			return false;
		}

		// Mention en fin de fichier : un éventuel @charset doit rester en tête.
		return wp_mkdir_p(dirname($target))
			&& PageCache::writeAtomic($target, $minified . "\n/* Celeris : " . basename($path) . " */\n");
	}

	/**
	 * @param list<string> $exclusions
	 */
	private static function isExcluded(string $href, string $id, array $exclusions): bool
	{
		foreach ($exclusions as $keyword) {
			if ($keyword !== '' && (stripos($href, $keyword) !== false || stripos($id, $keyword) !== false)) {
				return true;
			}
		}

		return false;
	}

	private static function dir(): string
	{
		return Config::cacheDir() . self::DIR . '/';
	}
}
