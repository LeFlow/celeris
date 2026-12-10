<?php
/**
 * Stockage des mesures Core Web Vitals des visiteurs.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Vitals;

defined('ABSPATH') || exit;

/**
 * Table des mesures (une ligne par visite mesurée) et calcul du 75e centile,
 * la valeur retenue par Google pour juger une page.
 *
 * Aucune donnée personnelle : ni adresse IP, ni cookie, ni navigateur ; seulement
 * le chemin de la page, la catégorie d'appareil (mobile / ordinateur) et les valeurs.
 */
final class Store
{
	/** Période analysée et conservée (jours), comme le rapport d'expérience utilisateur de Chrome. */
	public const DAYS = 28;

	/** Nombre maximal de mesures enregistrées par jour (protection contre les abus). */
	public const DAILY_LIMIT = 5000;

	/** Mesures enregistrées par jour pour une même page : une page ne prend pas tout le quota. */
	public const PATH_DAILY_LIMIT = 500;

	/** Nombre minimal de mesures pour retenir l'image LCP d'une page. */
	public const LCP_MIN_SAMPLES = 5;

	private const SCHEMA_OPTION = 'celeris_vitals_schema';

	private const SCHEMA_VERSION = '3';

	/** Ancien compteur quotidien (jusqu'à 1.21.1), seulement supprimé. */
	private const QUOTA_OPTION = 'celeris_vitals_quota';

	/** Largeur des tranches de l'histogramme servant au calcul du centile. */
	private const BUCKETS = ['lcp' => 10, 'inp' => 1, 'cls' => 1];

	/** Seuils de Google : [bon jusqu'à, mauvais au-delà]. CLS en millièmes. */
	public const THRESHOLDS = ['lcp' => [2500, 4000], 'inp' => [200, 500], 'cls' => [100, 250]];

	public static function table(): string
	{
		global $wpdb;

		return $wpdb->prefix . 'celeris_vitals';
	}

	public static function exists(): bool
	{
		global $wpdb;

		return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', self::table())) === self::table();
	}

	/**
	 * Crée ou met à jour la table.
	 */
	public static function install(): void
	{
		global $wpdb;

		if (get_option(self::SCHEMA_OPTION) === self::SCHEMA_VERSION && self::exists()) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				day date NOT NULL,
				path_hash char(32) NOT NULL,
				path varchar(191) NOT NULL,
				device tinyint(1) unsigned NOT NULL DEFAULT 0,
				lcp mediumint(8) unsigned DEFAULT NULL,
				inp mediumint(8) unsigned DEFAULT NULL,
				cls mediumint(8) unsigned DEFAULT NULL,
				lcp_src varchar(191) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY day (day),
				KEY path_day (path_hash, day)
			) {$charset};"
		);

		// Version 1 : marque de page calculée sur le chemin brut (« /page/ » et « /page » comptées à part).
		// Recalcul par chemin distinct, en PHP : même marque que les nouvelles mesures (chemins encodés
		// et barres doublées compris), ce qu'une expression SQL ne donnerait pas.
		// Versions 1 et 2 : marques sur le chemin brut, puis recalculées en SQL (1.70.3, incomplet).
		if (in_array(get_option(self::SCHEMA_OPTION), ['1', '2'], true)) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
			foreach ((array) $wpdb->get_col("SELECT DISTINCT path FROM {$table}") as $path) {
				$wpdb->update($table, ['path_hash' => self::pathHash((string) $path)], ['path' => (string) $path], ['%s'], ['%s']);
			}
		}

		update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
	}

	/**
	 * Marque d'une page : chemin normalisé (barres doublées, caractères encodés), sans barre
	 * finale. Toutes les formes d'une même adresse comptent ensemble, quota du jour compris :
	 * « /page », « /page/ » ou « //page// » ne permettent plus d'envoyer 500 mesures chacune.
	 */
	public static function pathHash(string $path): string
	{
		$normalized = \Celeris\Engine\Request::normalizePath($path);

		return md5(rtrim($normalized ?? $path, '/'));
	}

	/**
	 * Enregistre une mesure, dans la limite quotidienne.
	 *
	 * @param array{path: string, device: int, lcp: ?int, inp: ?int, cls: ?int, lcp_src: string} $sample
	 */
	public static function add(array $sample): bool
	{
		global $wpdb;

		$today = gmdate('Y-m-d');
		$hash  = self::pathHash($sample['path']);

		/**
		 * Nombre maximal de mesures enregistrées par jour.
		 *
		 * @param int $limit
		 */
		$dayLimit = (int) apply_filters('celeris_vitals_daily_limit', self::DAILY_LIMIT);

		/**
		 * Nombre maximal de mesures enregistrées par jour pour une même page.
		 *
		 * @param int $limit
		 */
		$pathLimit = (int) apply_filters('celeris_vitals_path_daily_limit', self::PATH_DAILY_LIMIT);

		// Lecture rapide : quota déjà atteint, aucune écriture tentée.
		if (self::countDay($today) >= $dayLimit || self::countPathDay($hash, $today) >= $pathLimit) {
			return false;
		}

		// Comptage et ajout sous un verrou nommé de MySQL : des envois simultanés ne dépassent plus
		// les quotas (compter puis insérer laissait passer tous ceux qui avaient lu le même nombre).
		// Verrou non obtenu en 2 secondes : mesure abandonnée. Base sans verrou nommé : sans verrou.
		$lock   = 'celeris_vitals_' . md5(DB_NAME . '|' . $wpdb->prefix);
		$locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock));
		if ($locked === '0') {
			return false;
		}

		$ok = false;
		if (self::countDay($today) < $dayLimit && self::countPathDay($hash, $today) < $pathLimit) {
			$ok = $wpdb->insert(
				self::table(),
				[
					'day'       => $today,
					'path_hash' => $hash,
					'path'      => $sample['path'],
					'device'    => $sample['device'],
					'lcp'       => $sample['lcp'],
					'inp'       => $sample['inp'],
					'cls'       => $sample['cls'],
					'lcp_src'   => $sample['lcp_src'],
				],
				['%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s']
			) !== false;
		}

		if ($locked === '1') {
			$wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}

		return $ok;
	}

	/**
	 * Quota du jour déjà atteint (tout le site, ou cette page) : simple lecture, sans verrou.
	 * Contrôlé avant tout compteur par adresse, pour qu'un envoi refusé n'écrive rien en base.
	 */
	public static function quotaReached(string $path): bool
	{
		$today = gmdate('Y-m-d');

		return self::countDay($today) >= (int) apply_filters('celeris_vitals_daily_limit', self::DAILY_LIMIT)
			|| self::countPathDay(self::pathHash($path), $today) >= (int) apply_filters('celeris_vitals_path_daily_limit', self::PATH_DAILY_LIMIT);
	}

	/**
	 * Mesures enregistrées un jour donné pour une page (index sur la page et le jour).
	 */
	private static function countPathDay(string $pathHash, string $day): int
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
		return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . self::table() . ' WHERE path_hash = %s AND day = %s', $pathHash, $day));
	}

	/**
	 * Mesures enregistrées un jour donné, comptées dans la table (index sur le jour) :
	 * contrairement à un compteur lu puis réécrit, aucun envoi simultané n'est perdu.
	 */
	private static function countDay(string $day): int
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
		return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . self::table() . ' WHERE day = %s', $day));
	}

	/**
	 * Supprime les mesures plus anciennes que la période analysée.
	 */
	public static function cleanup(): void
	{
		global $wpdb;

		if (!self::exists()) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
		$wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE day < %s', self::since()));
	}

	/**
	 * Efface toutes les mesures.
	 */
	public static function clear(): void
	{
		global $wpdb;

		if (self::exists()) {
			$wpdb->query('TRUNCATE TABLE ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nom de table interne.
		}
		delete_option(self::QUOTA_OPTION);
	}

	/**
	 * Premier jour de la période analysée.
	 */
	private static function since(): string
	{
		return gmdate('Y-m-d', time() - (self::DAYS - 1) * DAY_IN_SECONDS);
	}

	/**
	 * Rapport pour l'administration : 75e centile par appareil (tout le site)
	 * et pour les pages les plus mesurées.
	 *
	 * @return array{days: int, total: int, today: int, limit: int, site: array<string, array<string, mixed>>, pages: list<array<string, mixed>>}
	 */
	public static function report(int $maxPages = 50): array
	{
		global $wpdb;

		$report = [
			'days'  => self::DAYS,
			'total' => 0,
			'today' => 0,
			'limit' => (int) apply_filters('celeris_vitals_daily_limit', self::DAILY_LIMIT),
			'site'  => [],
			'pages' => [],
		];

		if (!self::exists()) {
			return $report;
		}

		$report['today'] = self::countDay(gmdate('Y-m-d'));

		$table = self::table();
		$since = self::since();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne, valeurs préparées.

		// Tout le site, par appareil.
		$counts = $wpdb->get_results($wpdb->prepare("SELECT device, COUNT(*) AS n FROM {$table} WHERE day >= %s GROUP BY device", $since), ARRAY_A);
		foreach ((array) $counts as $row) {
			$report['site'][self::deviceName((int) $row['device'])] = ['samples' => (int) $row['n']];
			$report['total'] += (int) $row['n'];
		}

		foreach (self::BUCKETS as $metric => $width) {
			$rows = $wpdb->get_results($wpdb->prepare("SELECT device, FLOOR({$metric} / %d) AS b, COUNT(*) AS n FROM {$table} WHERE day >= %s AND {$metric} IS NOT NULL GROUP BY device, b", $width, $since), ARRAY_A);
			$histograms = [];
			foreach ((array) $rows as $row) {
				$histograms[self::deviceName((int) $row['device'])][(int) $row['b']] = (int) $row['n'];
			}
			foreach ($histograms as $device => $histogram) {
				$report['site'][$device][$metric] = self::percentile($histogram, $width);
			}
		}

		// Pages les plus mesurées.
		$pages = $wpdb->get_results($wpdb->prepare("SELECT path_hash, MAX(path) AS path, COUNT(*) AS n FROM {$table} WHERE day >= %s GROUP BY path_hash ORDER BY n DESC LIMIT %d", $since, $maxPages), ARRAY_A);
		if (!is_array($pages) || $pages === []) {
			return $report;
		}

		$hashes       = array_column($pages, 'path_hash');
		$placeholders = implode(',', array_fill(0, count($hashes), '%s'));
		$byPage       = [];

		$rows = $wpdb->get_results($wpdb->prepare("SELECT path_hash, device, COUNT(*) AS n FROM {$table} WHERE day >= %s AND path_hash IN ({$placeholders}) GROUP BY path_hash, device", array_merge([$since], $hashes)), ARRAY_A);
		foreach ((array) $rows as $row) {
			$byPage[$row['path_hash']][self::deviceName((int) $row['device'])]['samples'] = (int) $row['n'];
		}

		foreach (self::BUCKETS as $metric => $width) {
			$rows = $wpdb->get_results($wpdb->prepare("SELECT path_hash, device, FLOOR({$metric} / %d) AS b, COUNT(*) AS n FROM {$table} WHERE day >= %s AND path_hash IN ({$placeholders}) AND {$metric} IS NOT NULL GROUP BY path_hash, device, b", array_merge([$width, $since], $hashes)), ARRAY_A);
			$histograms = [];
			foreach ((array) $rows as $row) {
				$histograms[$row['path_hash']][self::deviceName((int) $row['device'])][(int) $row['b']] = (int) $row['n'];
			}
			foreach ($histograms as $hash => $devices) {
				foreach ($devices as $device => $histogram) {
					$byPage[$hash][$device][$metric] = self::percentile($histogram, $width);
				}
			}
		}

		$sources = self::lcpSourcesFor($hashes);
		// phpcs:enable

		foreach ($pages as $page) {
			$report['pages'][] = [
				'path'    => (string) $page['path'],
				'samples' => (int) $page['n'],
				'devices' => $byPage[$page['path_hash']] ?? [],
				'lcp_src' => $sources[$page['path_hash']] ?? [],
			];
		}

		return $report;
	}

	/**
	 * Images LCP retenues pour une page : celles observées dans au moins la moitié
	 * des mesures d'un appareil (5 mesures minimum), deux au plus.
	 *
	 * @return list<string>
	 */
	public static function lcpSources(string $path): array
	{
		if (!self::exists()) {
			return [];
		}

		$hash = self::pathHash($path);

		return self::lcpSourcesFor([$hash])[$hash] ?? [];
	}

	/**
	 * @param list<string> $hashes
	 * @return array<string, list<string>>
	 */
	private static function lcpSourcesFor(array $hashes): array
	{
		global $wpdb;

		if ($hashes === []) {
			return [];
		}

		$table        = self::table();
		$placeholders = implode(',', array_fill(0, count($hashes), '%s'));

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne, valeurs préparées.
		$totals = $wpdb->get_results($wpdb->prepare("SELECT path_hash, device, COUNT(*) AS n FROM {$table} WHERE day >= %s AND path_hash IN ({$placeholders}) AND lcp IS NOT NULL GROUP BY path_hash, device", array_merge([self::since()], $hashes)), ARRAY_A);
		$rows   = $wpdb->get_results($wpdb->prepare("SELECT path_hash, device, lcp_src, COUNT(*) AS n FROM {$table} WHERE day >= %s AND path_hash IN ({$placeholders}) AND lcp_src <> '' GROUP BY path_hash, device, lcp_src ORDER BY n DESC", array_merge([self::since()], $hashes)), ARRAY_A);
		// phpcs:enable

		$total = [];
		foreach ((array) $totals as $row) {
			$total[$row['path_hash']][(int) $row['device']] = (int) $row['n'];
		}

		$sources = [];
		foreach ((array) $rows as $row) {
			$n      = (int) $row['n'];
			$hash   = (string) $row['path_hash'];
			$device = (int) $row['device'];
			$all    = $total[$hash][$device] ?? 0;

			if ($n >= self::LCP_MIN_SAMPLES && $all > 0 && $n * 2 >= $all && count($sources[$hash] ?? []) < 2 && !in_array($row['lcp_src'], $sources[$hash] ?? [], true)) {
				$sources[$hash][] = (string) $row['lcp_src'];
			}
		}

		return $sources;
	}

	/**
	 * 75e centile d'un histogramme (début de la tranche : précision de 10 ms pour le LCP, valeur exacte pour l'INP et le CLS).
	 *
	 * @param array<int, int> $histogram Tranche => nombre de mesures.
	 */
	private static function percentile(array $histogram, int $width): ?int
	{
		ksort($histogram);
		$total = array_sum($histogram);
		if ($total === 0) {
			return null;
		}

		$target = 0.75 * $total;
		$cumul  = 0;
		foreach ($histogram as $bucket => $count) {
			$cumul += $count;
			if ($cumul >= $target) {
				return $bucket * $width;
			}
		}

		return null;
	}

	private static function deviceName(int $device): string
	{
		return $device === 1 ? 'mobile' : 'desktop';
	}
}
