<?php
/**
 * Opérations sur les fichiers du cache.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Suppressions sécurisées, limitées aux dossiers du plugin.
 */
final class Filesystem
{
	/**
	 * Indique si un chemin se trouve dans un dossier géré par le plugin.
	 *
	 * Garde-fou contre toute suppression hors du cache ou de la configuration.
	 */
	public static function isManagedPath(string $path): bool
	{
		$path = wp_normalize_path($path);

		foreach ([Config::cacheDir(), Config::configDir()] as $root) {
			if (str_starts_with($path, wp_normalize_path($root))) {
				return !str_contains($path, '/../');
			}
		}

		return false;
	}

	/**
	 * Supprime un dossier et tout son contenu.
	 */
	public static function deleteTree(string $dir): void
	{
		$dir = rtrim($dir, '/\\');

		if (!is_dir($dir) || !self::isManagedPath($dir . '/')) {
			return;
		}

		// Le dossier lui-même est un lien : seul le lien est supprimé, jamais le contenu pointé.
		if (is_link($dir)) {
			@unlink($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return;
		}

		// Un autre processus peut supprimer une partie du dossier en même temps (vidage et tâche
		// horaire) : un élément disparu est ignoré, sans erreur fatale.
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ($iterator as $item) {
				/** @var \SplFileInfo $item */
				if ($item->isDir() && !$item->isLink()) {
					@rmdir($item->getPathname()); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				} elseif (!@unlink($item->getPathname())) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					// Jonction Windows (ni lien ni dossier pour PHP) : rmdir retire le lien seul,
					// jamais le contenu de sa cible.
					@rmdir($item->getPathname()); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				}
			}
		} catch (\UnexpectedValueException $error) {
			// Dossier déjà supprimé, ou disparu pendant le parcours.
		}

		@rmdir($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * Fichier index.php vide dans un dossier du cache : sans lui, un serveur qui affiche le
	 * contenu des dossiers listerait les hôtes, les marqueurs et les fichiers de travail.
	 */
	public static function protectDir(string $dir): void
	{
		$dir = rtrim($dir, '/\\');
		if (is_dir($dir) && !is_file($dir . '/index.php') && self::isManagedPath($dir . '/')) {
			Engine\PageCache::writeSilence($dir . '/index.php');
		}
	}

	/**
	 * Chemin utilisable dans glob() : « [ », « ] », « * » et « ? » d'un nom de dossier (adresse
	 * « /a[bc]/ ») ne sont pas pris pour des jokers, qui viseraient d'autres pages.
	 */
	public static function globEscape(string $path): string
	{
		return (string) preg_replace('/([\[\]*?])/', '[$1]', $path);
	}

	/**
	 * Supprime les fichiers de cache (index*.html, .gz, fichiers de travail) d'un dossier,
	 * sans toucher à ses sous-dossiers.
	 */
	public static function deletePageFiles(string $dir): void
	{
		$dir = rtrim($dir, '/\\');

		if (!is_dir($dir) || !self::isManagedPath($dir . '/')) {
			return;
		}

		foreach (glob(self::globEscape($dir) . '/index*.html*') ?: [] as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
	}

	/**
	 * Supprime les pages en cache plus anciennes que la durée indiquée.
	 *
	 * @return int Nombre de fichiers supprimés.
	 */
	public static function deleteOlderThan(string $dir, int $seconds): int
	{
		$dir = rtrim($dir, '/\\');

		if ($seconds <= 0 || !is_dir($dir) || !self::isManagedPath($dir . '/')) {
			return 0;
		}

		$limit   = time() - $seconds;
		$deleted = 0;

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ($iterator as $item) {
				/** @var \SplFileInfo $item */
				if ($item->isFile() && $item->getFilename() !== 'index.php' && $item->getMTime() < $limit) {
					@unlink($item->getPathname()); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- suppression concurrente possible.
					++$deleted;
				} elseif ($item->isDir() && !$item->isLink()) {
					// Supprime le dossier s'il est devenu vide (seul son index.php de protection reste).
					$children = @scandir($item->getPathname()); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					if ($children !== false && array_diff($children, ['.', '..', 'index.php']) === []) {
						@unlink($item->getPathname() . '/index.php'); // phpcs:ignore WordPress.PHP.NoSilencedErrors
						@rmdir($item->getPathname()); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					}
				}
			}
		} catch (\UnexpectedValueException $error) {
			// Dossier supprimé pendant le parcours (vidage simultané) : la suite attend le prochain passage.
		}

		return $deleted;
	}

	/**
	 * Nombre de pages (fichiers .html et .noindex.html.php) plus anciennes que la durée indiquée.
	 */
	public static function countPagesOlderThan(string $dir, int $seconds): int
	{
		$dir = rtrim($dir, '/\\');

		if ($seconds <= 0 || !is_dir($dir)) {
			return 0;
		}

		$limit = time() - $seconds;
		$count = 0;

		try {
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

			foreach ($iterator as $item) {
				/** @var \SplFileInfo $item */
				if ($item->isFile() && self::isPageName($item->getFilename()) && $item->getMTime() < $limit) {
					++$count;
				}
			}
		} catch (\UnexpectedValueException $error) {
			// Dossier supprimé pendant le parcours.
		}

		return $count;
	}

	/**
	 * Supprime les pages accompagnées d'un fichier « .nonces.php » (jetons de sécurité)
	 * plus anciennes que la durée indiquée, avec leur version gzip.
	 *
	 * @return int Nombre de pages supprimées.
	 */
	public static function deleteNoncePagesOlderThan(string $dir, int $seconds): int
	{
		$dir = rtrim($dir, '/\\');

		if ($seconds <= 0 || !is_dir($dir) || !self::isManagedPath($dir . '/')) {
			return 0;
		}

		$limit   = time() - $seconds;
		$deleted = 0;

		try {
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
			$items    = iterator_to_array($iterator, false);
		} catch (\UnexpectedValueException $error) {
			return 0;
		}

		foreach ($items as $item) {
			/** @var \SplFileInfo $item */
			$marker = $item->getPathname();
			if (!$item->isFile() || !str_ends_with($marker, '.nonces.php')) {
				continue;
			}

			$page = substr($marker, 0, -strlen('.nonces.php'));
			if (is_file($page) && (int) filemtime($page) >= $limit) {
				continue;
			}

			foreach ([$page, $page . '.gz', $page . '.headers.php', $marker] as $file) {
				if (is_file($file)) {
					@unlink($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- suppression concurrente possible.
				}
			}
			++$deleted;
		}

		return $deleted;
	}

	/**
	 * Nom d'une page en cache : version normale (.html) ou réservée à PHP (.noindex.html.php).
	 */
	private static function isPageName(string $name): bool
	{
		return str_ends_with($name, '.html') || str_ends_with($name, '.noindex.html.php');
	}

	/**
	 * Taille et nombre de pages du cache (pour l'écran d'administration).
	 *
	 * @return array{files: int, bytes: int}
	 */
	public static function stats(string $dir): array
	{
		$stats = ['files' => 0, 'bytes' => 0];

		if (!is_dir($dir)) {
			return $stats;
		}

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
			);

			foreach ($iterator as $item) {
				/** @var \SplFileInfo $item */
				if ($item->isFile()) {
					$stats['bytes'] += $item->getSize();
					if (self::isPageName($item->getFilename())) {
						++$stats['files'];
					}
				}
			}
		} catch (\UnexpectedValueException $error) {
			// Dossier supprimé pendant le parcours : chiffres partiels.
		}

		return $stats;
	}
}
