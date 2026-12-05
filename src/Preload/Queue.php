<?php
/**
 * File d'attente du préchargement.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Preload;

defined('ABSPATH') || exit;

/**
 * Table {prefix}celeris_preload : une ligne par URL à (re)générer.
 *
 * Une table plutôt qu'une option : la file peut compter des milliers d'URL
 * et chaque lot n'en modifie que quelques-unes.
 */
final class Queue
{
	public const PENDING = 0;
	public const DONE    = 1;
	public const FAILED  = 2;
	public const SKIPPED = 3;

	/** Version du schéma de la table. */
	private const SCHEMA_VERSION = '1';

	private const SCHEMA_OPTION = 'celeris_preload_schema';

	/**
	 * Raison enregistrée pour une URL en échec ou exclue, ou null.
	 */
	public static function messageOf(string $url): ?string
	{
		global $wpdb;

		if (!self::exists()) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
		$message = $wpdb->get_var($wpdb->prepare('SELECT message FROM ' . self::table() . ' WHERE url_hash = %s AND status IN (%d, %d)', md5($url), self::FAILED, self::SKIPPED));

		return is_string($message) ? $message : null;
	}

	public static function table(): string
	{
		global $wpdb;

		return $wpdb->prefix . 'celeris_preload';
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
				url varchar(2000) NOT NULL,
				url_hash char(32) NOT NULL,
				priority smallint(5) unsigned NOT NULL DEFAULT 10,
				status tinyint(3) unsigned NOT NULL DEFAULT 0,
				message varchar(191) NOT NULL DEFAULT '',
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY url_hash (url_hash),
				KEY status_priority (status, priority, id)
			) {$charset};"
		);

		update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
	}

	/**
	 * Supprime la table (désinstallation).
	 */
	public static function uninstall(): void
	{
		global $wpdb;

		$wpdb->query('DROP TABLE IF EXISTS ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nom de table interne.
		delete_option(self::SCHEMA_OPTION);
	}

	public static function exists(): bool
	{
		global $wpdb;

		return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', self::table())) === self::table();
	}

	/**
	 * Remplace toute la file par une nouvelle liste d'URL.
	 *
	 * Toutes les pages sont redemandées, y compris celles qui avaient échoué
	 * la fois précédente.
	 *
	 * @param list<array{url: string, priority: int}> $items
	 */
	public static function replace(array $items): void
	{
		self::clear();

		$byPriority = [];
		foreach ($items as $item) {
			$byPriority[$item['priority']][] = $item['url'];
		}
		ksort($byPriority);

		foreach ($byPriority as $priority => $urls) {
			self::add($urls, (int) $priority);
		}
	}

	/**
	 * Ajoute des URL (ou les remet en attente si elles existent déjà).
	 *
	 * @param list<string> $urls
	 * @param int          $priority Plus petit = traité plus tôt.
	 */
	public static function add(array $urls, int $priority = 10): void
	{
		global $wpdb;

		$now = current_time('mysql', true);

		foreach (array_chunk(array_values(array_unique($urls)), 200) as $chunk) {
			$placeholders = [];
			$values       = [];

			foreach ($chunk as $url) {
				$placeholders[] = '(%s, %s, %d, %d, %s, %s)';
				array_push($values, $url, md5($url), $priority, self::PENDING, '', $now);
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne, valeurs préparées.
			$sql = 'INSERT INTO ' . self::table() . ' (url, url_hash, priority, status, message, updated_at) VALUES '
				. implode(', ', $placeholders)
				. ' ON DUPLICATE KEY UPDATE status = VALUES(status), message = \'\', priority = LEAST(priority, VALUES(priority)), updated_at = VALUES(updated_at)';

			$wpdb->query($wpdb->prepare($sql, $values)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * Ajoute des URL en attente, sans toucher à celles déjà présentes dans la
	 * file (quel que soit leur état).
	 *
	 * @param list<string> $urls
	 */
	public static function addMissing(array $urls, int $priority = 10): void
	{
		global $wpdb;

		$now = current_time('mysql', true);

		foreach (array_chunk(array_values(array_unique($urls)), 200) as $chunk) {
			$placeholders = [];
			$values       = [];

			foreach ($chunk as $url) {
				$placeholders[] = '(%s, %s, %d, %d, %s, %s)';
				array_push($values, $url, md5($url), $priority, self::PENDING, '', $now);
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne, valeurs préparées.
			$sql = 'INSERT IGNORE INTO ' . self::table() . ' (url, url_hash, priority, status, message, updated_at) VALUES ' . implode(', ', $placeholders);

			$wpdb->query($wpdb->prepare($sql, $values)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * Prochaines URL à traiter.
	 *
	 * @return list<object{id: string, url: string}>
	 */
	public static function next(int $limit): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
		$rows = $wpdb->get_results($wpdb->prepare('SELECT id, url FROM ' . self::table() . ' WHERE status = %d ORDER BY priority ASC, id ASC LIMIT %d', self::PENDING, $limit));

		return is_array($rows) ? $rows : [];
	}

	/**
	 * Au moins une URL en attente.
	 */
	public static function hasPending(): bool
	{
		global $wpdb;

		if (!self::exists()) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
		return $wpdb->get_var($wpdb->prepare('SELECT 1 FROM ' . self::table() . ' WHERE status = %d LIMIT 1', self::PENDING)) !== null;
	}

	public static function mark(int $id, int $status, string $message = ''): void
	{
		global $wpdb;

		$updated = $wpdb->update(
			self::table(),
			['status' => $status, 'message' => mb_substr($message, 0, 191), 'updated_at' => current_time('mysql', true)],
			['id' => $id],
			['%d', '%s', '%s'],
			['%d']
		);

		// Échec d'écriture (ex. message non stockable dans une ancienne table) : la ligne ne doit
		// pas rester en attente, sinon elle serait redemandée indéfiniment.
		if ($updated === false) {
			$wpdb->update(
				self::table(),
				['status' => $status === self::PENDING ? self::FAILED : $status, 'message' => 'error', 'updated_at' => current_time('mysql', true)],
				['id' => $id],
				['%d', '%s', '%s'],
				['%d']
			);
		}
	}

	/**
	 * Remet en attente les URL déjà traitées qui commencent par une adresse
	 * (pages placées sous une adresse vidée avec tout son contenu).
	 */
	public static function requeuePrefix(string $prefix, int $priority = 10): void
	{
		global $wpdb;

		if ($prefix === '') {
			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = %d, message = '', priority = LEAST(priority, %d), updated_at = %s WHERE status IN (%d, %d) AND url LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
				self::PENDING,
				$priority,
				current_time('mysql', true),
				self::DONE,
				self::FAILED,
				$wpdb->esc_like($prefix) . '%'
			)
		);
	}

	/**
	 * Remet en attente les URL en échec (bouton « Réessayer »).
	 */
	public static function retryFailed(): void
	{
		global $wpdb;

		$wpdb->update(self::table(), ['status' => self::PENDING, 'message' => ''], ['status' => self::FAILED], ['%d', '%s'], ['%d']);
	}

	/**
	 * Vide la file.
	 */
	public static function clear(): void
	{
		global $wpdb;

		if (self::exists()) {
			$wpdb->query('TRUNCATE TABLE ' . self::table()); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- nom de table interne.
		}
	}

	/**
	 * Nombre d'URL par état.
	 *
	 * @return array{pending: int, done: int, failed: int, skipped: int, total: int}
	 */
	public static function counts(): array
	{
		global $wpdb;

		$counts = ['pending' => 0, 'done' => 0, 'failed' => 0, 'skipped' => 0, 'total' => 0];
		if (!self::exists()) {
			return $counts;
		}

		$names = [self::PENDING => 'pending', self::DONE => 'done', self::FAILED => 'failed', self::SKIPPED => 'skipped'];
		$rows  = $wpdb->get_results('SELECT status, COUNT(*) AS n FROM ' . self::table() . ' GROUP BY status'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		foreach ((array) $rows as $row) {
			$name = $names[(int) $row->status] ?? null;
			if ($name !== null) {
				$counts[$name] = (int) $row->n;
				$counts['total'] += (int) $row->n;
			}
		}

		return $counts;
	}

	/**
	 * Dernières URL en échec, avec leur raison.
	 *
	 * @return list<array{url: string, message: string}>
	 */
	public static function failures(int $limit = 50): array
	{
		return self::listByStatus(self::FAILED, $limit);
	}

	/**
	 * Dernières URL d'un état (en échec, exclues), avec leur raison.
	 *
	 * @return list<array{url: string, message: string}>
	 */
	public static function listByStatus(int $status, int $limit = 50): array
	{
		global $wpdb;

		if (!self::exists()) {
			return [];
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nom de table interne.
		$rows = $wpdb->get_results($wpdb->prepare('SELECT url, message FROM ' . self::table() . ' WHERE status = %d ORDER BY updated_at DESC LIMIT %d', $status, $limit), ARRAY_A);

		return array_map(
			static fn(array $row): array => ['url' => (string) $row['url'], 'message' => (string) $row['message']],
			is_array($rows) ? $rows : []
		);
	}
}
