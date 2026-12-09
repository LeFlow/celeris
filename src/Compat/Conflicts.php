<?php
/**
 * Détection des autres outils de cache ou d'optimisation.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * Deux outils de cache de pages (ou d'optimisation des fichiers) actifs en
 * même temps se disputent advanced-cache.php, WP_CACHE et le HTML des pages.
 * Ils sont repérés à ce qu'ils font sur le disque, sans liste de noms :
 *
 * - dossier de wp-content/cache/ (autre que celui de Celeris) encore
 *   alimenté : modifié depuis moins de deux jours et après que Celeris l'a
 *   vu une première fois (les fichiers d'une extension désactivée ou
 *   supprimée, qui ne changent plus, ne sont jamais signalés) ;
 * - règles de cache dans le .htaccess du site : redirection vers des
 *   fichiers de wp-content/cache/ autres que ceux de Celeris, ou directives
 *   de cache du serveur (CacheLookup, CacheEnable).
 *
 * advanced-cache.php écrit par un autre outil est signalé à part
 * (DropIn::status(), « conflict »).
 */
final class Conflicts
{
	/** Durée pendant laquelle des fichiers de cache sont jugés « récents ». */
	private const RECENT = 2 * DAY_IN_SECONDS;

	/** Référence : date de dernière modification de chaque dossier de cache vu. */
	public const SEEN_OPTION = 'celeris_cache_conflict_seen';

	/** Nombre maximal d'éléments examinés par dossier. */
	private const MAX_ENTRIES = 200;

	/** Éléments lus au plus par détection, tous dossiers confondus (un cache de millions de fichiers reste rapide). */
	private const MAX_READS = 20000;

	/**
	 * Signes d'un autre outil de cache ou d'optimisation actif.
	 *
	 * @return list<string> Descriptions courtes (dossier ou fichier concerné).
	 */
	public static function detected(): array
	{
		// Parcours de dossiers coûteux : résultat gardé 10 minutes (écrans d'administration, état).
		$cached = get_transient(self::DETECTED_TRANSIENT);
		if (is_array($cached)) {
			return array_values(array_filter($cached, 'is_string'));
		}

		$found = self::detect();
		set_transient(self::DETECTED_TRANSIENT, $found, 10 * MINUTE_IN_SECONDS);

		return $found;
	}

	/** Résultat de la détection, gardé quelques minutes. */
	public const DETECTED_TRANSIENT = 'celeris_conflicts_detected';

	/**
	 * Détection proprement dite (voir detected()).
	 *
	 * @return list<string>
	 */
	private static function detect(): array
	{
		$found = [];

		foreach (self::recentCacheFolders() as $folder) {
			/* translators: %s: folder path, e.g. wp-content/cache/xyz. */
			$found[] = sprintf(__('recent cache files in %s', 'celeris-cache'), $folder);
		}

		if (self::htaccessHasCacheRules()) {
			$found[] = __('cache rules in .htaccess', 'celeris-cache');
		}

		/**
		 * Signes d'un autre outil de cache ou d'optimisation actif.
		 *
		 * @param list<string> $found
		 */
		return array_values(array_map('strval', (array) apply_filters('celeris_cache_conflicts', $found)));
	}

	/**
	 * Dossiers de wp-content/cache/ (autres que celui de Celeris) encore
	 * alimentés par un autre outil.
	 *
	 * Un dossier n'est signalé que s'il a été modifié après que Celeris l'a
	 * vu une première fois (référence enregistrée dans SEEN_OPTION), et
	 * récemment : les fichiers laissés par une extension désactivée, même
	 * écrits juste avant sa désactivation, ne le sont jamais. « Réparer
	 * l'installation » prend une nouvelle référence (resetSeen()).
	 *
	 * @return list<string>
	 */
	private static function recentCacheFolders(): array
	{
		$current = self::folderTimes();
		$seen    = get_option(self::SEEN_OPTION, null);
		$seen    = is_array($seen) ? $seen : [];
		$limit   = time() - self::RECENT;
		$folders = [];
		$update  = [];

		foreach ($current as $name => $time) {
			if (!isset($seen[$name])) {
				$update[$name] = $time; // Première fois : référence, pas de signal.
				continue;
			}

			$update[$name] = (int) $seen[$name];
			if ($time > (int) $seen[$name] && $time >= $limit) {
				$folders[] = 'wp-content/cache/' . $name;
			}
		}

		// Dossiers apparus ou disparus : référence mise à jour.
		if ($update !== $seen) {
			update_option(self::SEEN_OPTION, $update, false);
		}

		return $folders;
	}

	/**
	 * Nouvelle référence : les dossiers actuels ne sont plus signalés tant
	 * qu'ils ne changent pas.
	 */
	public static function resetSeen(): void
	{
		delete_transient(self::DETECTED_TRANSIENT);
		update_option(self::SEEN_OPTION, self::folderTimes(), false);
	}

	/**
	 * Dossiers de wp-content/cache/ (autres que celui de Celeris) et date de
	 * leur dernière modification (élément le plus récent sur trois niveaux).
	 *
	 * @return array<string, int>
	 */
	private static function folderTimes(): array
	{
		$root = trailingslashit(WP_CONTENT_DIR) . 'cache';
		if (!is_dir($root)) {
			return [];
		}

		$own    = basename(untrailingslashit(\Celeris\Config::cacheDir()));
		$times  = [];
		$budget = self::MAX_READS;

		foreach (array_slice((array) scandir($root), 0, self::MAX_ENTRIES) as $name) {
			$name = (string) $name;
			if ($name === '' || $name[0] === '.' || $name === $own || !is_dir($root . '/' . $name)) {
				continue;
			}

			$times[$name] = self::latestTime($root . '/' . $name, 2, $budget);
		}

		ksort($times);

		return $times;
	}

	/**
	 * Date de modification la plus récente du dossier et de ses éléments, sur quelques niveaux.
	 */
	private static function latestTime(string $dir, int $depth, int &$budget): int
	{
		--$budget;
		$latest  = (int) @filemtime($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dossier supprimé entre-temps.
		$entries = @scandir($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dossier illisible : ignoré.
		if (!is_array($entries)) {
			return $latest;
		}

		foreach (array_slice($entries, 0, self::MAX_ENTRIES) as $name) {
			if ($name === '.' || $name === '..') {
				continue;
			}
			// Lectures épuisées : la date connue suffit (même ordre de lecture à chaque détection).
			if ($budget <= 0) {
				break;
			}
			--$budget;

			$path   = $dir . '/' . $name;
			$latest = max($latest, $depth > 0 && is_dir($path) ? self::latestTime($path, $depth - 1, $budget) : (int) @filemtime($path)); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- élément supprimé entre-temps.
		}

		return $latest;
	}

	/**
	 * Le .htaccess du site contient des règles de cache d'un autre outil.
	 */
	private static function htaccessHasCacheRules(): bool
	{
		$file = trailingslashit(ABSPATH) . '.htaccess';
		if (!is_readable($file)) {
			return false;
		}

		$own = basename(untrailingslashit(\Celeris\Config::cacheDir()));

		foreach ((array) file($file, FILE_IGNORE_NEW_LINES) as $line) {
			$line = trim((string) $line);
			if ($line === '' || $line[0] === '#') {
				continue;
			}

			// Cache de pages du serveur web.
			if (preg_match('/^(CacheLookup|CacheEnable)\b/i', $line) === 1) {
				return true;
			}

			// Pages ou fichiers servis depuis le dossier de cache d'un autre outil.
			if (preg_match('/^Rewrite(Rule|Cond)\b/i', $line) === 1 && preg_match('#wp-content/cache/([^/\s"\']+)#i', $line, $match) === 1 && $match[1] !== $own) {
				return true;
			}
		}

		return false;
	}
}
