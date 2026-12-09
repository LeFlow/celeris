<?php
/**
 * Nettoyage de la base de données.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Maintenance;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Supprime les données devenues inutiles (révisions anciennes, corbeille,
 * transients expirés…) et récupère l'espace libéré.
 *
 * Règles de sécurité :
 * - seuls les contenus d'un type déclaré par WordPress ou une extension
 *   active sont touchés (ceux d'une extension désactivée, jamais) ; les types
 *   protégés par un module de compatibilité (commandes…) ne le sont jamais ;
 * - rien de récent n'est supprimé : brouillons automatiques de plus de
 *   7 jours, corbeille de plus de 7 jours, indésirables de plus de 15 jours,
 *   et les sauvegardes automatiques (autosaves) sont toujours gardées ;
 * - les suppressions passent par les fonctions de WordPress quand c'est
 *   raisonnable (wp_delete_post, wp_delete_comment…), pour que les plugins
 *   soient prévenus et que les données liées partent aussi ;
 * - chaque nettoyage est limité en nombre et en durée : sur un gros site,
 *   il suffit de relancer.
 */
final class DatabaseCleaner
{
	public const CRON_HOOK = 'celeris_db_cleanup';

	/** Éléments nettoyables, dans l'ordre d'affichage. */
	public const ITEMS = [
		'revisions',
		'auto_drafts',
		'trashed_posts',
		'spam_comments',
		'trashed_comments',
		'expired_transients',
		'orphan_meta',
		'optimize_tables',
	];

	/**
	 * Éléments autorisés dans le nettoyage automatique : l'optimisation des
	 * tables peut bloquer une table, elle reste manuelle.
	 */
	public const AUTO_ITEMS = [
		'revisions',
		'auto_drafts',
		'trashed_posts',
		'spam_comments',
		'trashed_comments',
		'expired_transients',
		'orphan_meta',
	];

	/** Éléments du nettoyage automatique par défaut. */
	public const DEFAULT_AUTO_ITEMS = ['revisions', 'auto_drafts', 'trashed_posts', 'spam_comments', 'trashed_comments', 'expired_transients'];

	/** Fréquences du nettoyage automatique. */
	public const SCHEDULES = ['off', 'daily', 'weekly'];

	/** Option : date et résultat du dernier nettoyage. */
	private const LAST_RUN_OPTION = 'celeris_db_last_cleanup';

	/** Nombre maximal d'éléments supprimés par nettoyage et par élément. */
	private const BATCH = 2000;

	/** Durée maximale d'un nettoyage (secondes). */
	private const TIME_BUDGET = 20.0;

	/** Réserve d'espace libre normale d'une table InnoDB (octets) : non récupérable. */
	private const RESERVED_FREE_SPACE = 4 * 1024 * 1024;

	/** Au-delà de cette taille, OPTIMIZE TABLE est trop long et trop risqué pour un clic. */
	private const MAX_OPTIMIZE_SIZE = 200 * 1024 * 1024;

	/** Âges minimaux avant suppression. */
	private const AUTO_DRAFT_AGE = 7 * DAY_IN_SECONDS;

	private const TRASH_AGE = 7 * DAY_IN_SECONDS;

	private const SPAM_AGE = 15 * DAY_IN_SECONDS;

	public static function register(): void
	{
		add_action(self::CRON_HOOK, [self::class, 'runScheduled']);
	}

	/**
	 * (Re)programme le nettoyage automatique selon les réglages.
	 */
	public static function reschedule(): void
	{
		$frequency = Settings::get()['db_auto'];
		$current   = wp_get_schedule(self::CRON_HOOK);

		if ($frequency === 'off') {
			wp_clear_scheduled_hook(self::CRON_HOOK);
			return;
		}

		if ($current !== $frequency) {
			wp_clear_scheduled_hook(self::CRON_HOOK);
			// Première exécution la nuit suivante (3 h, heure du site) : moins de visiteurs.
			$next = (new \DateTimeImmutable('tomorrow 03:00', wp_timezone()))->getTimestamp();
			wp_schedule_event($next, $frequency, self::CRON_HOOK);
		}
	}

	/**
	 * Nettoyage automatique (WP-Cron).
	 */
	public static function runScheduled(): void
	{
		$settings = Settings::get();

		if ($settings['db_auto'] === 'off') {
			return;
		}

		self::clean(array_values(array_intersect($settings['db_auto_items'], self::AUTO_ITEMS)), 'auto');
	}

	/**
	 * Désactivation du plugin.
	 */
	public static function deactivate(): void
	{
		wp_clear_scheduled_hook(self::CRON_HOOK);
	}

	/**
	 * Nombre d'éléments à nettoyer, par élément.
	 *
	 * @return array<string, int> Pour optimize_tables : octets récupérables.
	 */
	public static function counts(): array
	{
		$counts = [];

		foreach (self::ITEMS as $item) {
			$counts[$item] = self::count($item);
		}

		return $counts;
	}

	/**
	 * Nettoie les éléments demandés.
	 *
	 * @param list<string> $items
	 * @param string       $origin « manual » ou « auto ».
	 * @return array<string, int> Nombre d'éléments supprimés (nombre de tables pour optimize_tables).
	 */
	public static function clean(array $items, string $origin = 'manual'): array
	{
		$start   = microtime(true);
		$results = [];

		foreach (self::ITEMS as $item) {
			if (!in_array($item, $items, true)) {
				continue;
			}

			$remaining      = self::TIME_BUDGET - (microtime(true) - $start);
			$results[$item] = $remaining > 0 ? self::cleanItem($item, $remaining) : 0;
		}

		update_option(self::LAST_RUN_OPTION, ['time' => time(), 'origin' => $origin, 'results' => $results], false);

		return $results;
	}

	/**
	 * Dernier nettoyage.
	 *
	 * @return array{time: int, origin: string, results: array<string, int>}|null
	 */
	public static function lastRun(): ?array
	{
		$last = get_option(self::LAST_RUN_OPTION);

		return is_array($last) && isset($last['time']) ? $last : null;
	}

	/**
	 * Prochain nettoyage automatique (timestamp, 0 si aucun).
	 */
	public static function nextRun(): int
	{
		return (int) wp_next_scheduled(self::CRON_HOOK);
	}

	/**
	 * Options chargées à chaque page : taille totale et plus lourdes.
	 *
	 * @return array{total: int, count: int, largest: list<array{name: string, size: int}>}
	 */
	public static function autoload(): array
	{
		global $wpdb;

		$autoload = "('yes', 'on', 'auto-on', 'auto')";

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- valeurs constantes.
		$totals  = $wpdb->get_row("SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS size FROM {$wpdb->options} WHERE autoload IN {$autoload}");
		$largest = $wpdb->get_results("SELECT option_name AS name, LENGTH(option_value) AS size FROM {$wpdb->options} WHERE autoload IN {$autoload} ORDER BY size DESC LIMIT 10", ARRAY_A);
		// phpcs:enable

		return [
			'total'   => (int) ($totals->size ?? 0),
			'count'   => (int) ($totals->n ?? 0),
			'largest' => array_map(
				static fn(array $row): array => ['name' => (string) $row['name'], 'size' => (int) $row['size']],
				is_array($largest) ? $largest : []
			),
		];
	}

	/* ------------------------------------------------------------------ */
	/* Comptage                                                            */
	/* ------------------------------------------------------------------ */

	private static function count(string $item): int
	{
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- noms de tables et listes internes échappées.
		switch ($item) {
			case 'revisions':
				$keep = (int) Settings::get()['db_revisions_keep'];
				return (int) $wpdb->get_var($wpdb->prepare(
					"SELECT COALESCE(SUM(GREATEST(n - %d, 0)), 0) FROM (
						SELECT COUNT(*) AS n FROM {$wpdb->posts} WHERE " . self::revisionsWhere() . ' GROUP BY post_parent
					) AS counts',
					$keep
				));

			case 'auto_drafts':
				return (int) $wpdb->get_var($wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE " . self::autoDraftsWhere(),
					self::localCutoff(self::AUTO_DRAFT_AGE)
				));

			case 'trashed_posts':
				return (int) $wpdb->get_var($wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} p " . self::trashedPostsJoinWhere(),
					time() - self::TRASH_AGE
				));

			case 'spam_comments':
				return (int) $wpdb->get_var($wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->comments} c " . self::spamCommentsJoinWhere(),
					time() - self::SPAM_AGE
				));

			case 'trashed_comments':
				return (int) $wpdb->get_var($wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->comments} c " . self::trashedCommentsJoinWhere(),
					time() - self::TRASH_AGE
				));

			case 'expired_transients':
				return (int) $wpdb->get_var($wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->options} WHERE (option_name LIKE %s OR option_name LIKE %s) AND option_value < %d",
					$wpdb->esc_like('_transient_timeout_') . '%',
					$wpdb->esc_like('_site_transient_timeout_') . '%',
					time()
				));

			case 'orphan_meta':
				return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.post_id > 0 AND p.ID IS NULL")
					+ (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE cm.comment_id > 0 AND c.comment_ID IS NULL");

			case 'optimize_tables':
				return array_sum(array_column(self::fragmentedTables(), 'free'));
		}
		// phpcs:enable

		return 0;
	}

	/* ------------------------------------------------------------------ */
	/* Nettoyage                                                           */
	/* ------------------------------------------------------------------ */

	private static function cleanItem(string $item, float $budget): int
	{
		global $wpdb;

		$start  = microtime(true);
		$inTime = static fn(): bool => microtime(true) - $start < $budget;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- noms de tables, listes d'entiers et conditions internes.
		switch ($item) {
			case 'revisions':
				return self::deleteRevisions($inTime);

			case 'auto_drafts':
				$ids = $wpdb->get_col($wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE " . self::autoDraftsWhere() . ' LIMIT %d',
					self::localCutoff(self::AUTO_DRAFT_AGE),
					self::BATCH
				));
				return self::deletePosts($ids, $inTime);

			case 'trashed_posts':
				$ids = $wpdb->get_col($wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p " . self::trashedPostsJoinWhere() . ' LIMIT %d',
					time() - self::TRASH_AGE,
					self::BATCH
				));
				return self::deletePosts($ids, $inTime);

			case 'spam_comments':
				$ids = $wpdb->get_col($wpdb->prepare(
					"SELECT c.comment_ID FROM {$wpdb->comments} c " . self::spamCommentsJoinWhere() . ' LIMIT %d',
					time() - self::SPAM_AGE,
					self::BATCH
				));
				return self::deleteComments($ids, $inTime);

			case 'trashed_comments':
				$ids = $wpdb->get_col($wpdb->prepare(
					"SELECT c.comment_ID FROM {$wpdb->comments} c " . self::trashedCommentsJoinWhere() . ' LIMIT %d',
					time() - self::TRASH_AGE,
					self::BATCH
				));
				return self::deleteComments($ids, $inTime);

			case 'expired_transients':
				$before = self::count('expired_transients');
				delete_expired_transients(true);
				return max(0, $before - self::count('expired_transients'));

			case 'orphan_meta':
				// Par lots d'identifiants : un DELETE … JOIN sans limite pourrait durer très longtemps.
				$deleted = 0;
				$queries = [
					[$wpdb->postmeta, "SELECT pm.meta_id FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.post_id > 0 AND p.ID IS NULL LIMIT %d", 'meta_id'],
					[$wpdb->commentmeta, "SELECT cm.meta_id FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE cm.comment_id > 0 AND c.comment_ID IS NULL LIMIT %d", 'meta_id'],
				];
				foreach ($queries as [$table, $select, $key]) {
					while ($inTime() && $deleted < self::BATCH * 5) {
						$ids = $wpdb->get_col($wpdb->prepare($select, 1000));
						if ($ids === []) {
							break;
						}
						$deleted += (int) $wpdb->query("DELETE FROM {$table} WHERE {$key} IN (" . implode(',', array_map('intval', $ids)) . ')');
					}
				}
				return $deleted;

			case 'optimize_tables':
				// Renvoie le nombre de tables optimisées (l'espace réellement libéré n'est pas mesurable de façon fiable).
				$optimized = 0;
				foreach (self::fragmentedTables() as $table) {
					if (!$inTime()) {
						break;
					}
					$wpdb->query('OPTIMIZE TABLE `' . esc_sql($table['name']) . '`');
					++$optimized;
				}
				return $optimized;
		}
		// phpcs:enable

		return 0;
	}

	/**
	 * Supprime les révisions au-delà des N plus récentes de chaque contenu.
	 *
	 * Traitement contenu par contenu, sans charger toutes les révisions en mémoire.
	 */
	private static function deleteRevisions(callable $inTime): int
	{
		global $wpdb;

		$keep    = (int) Settings::get()['db_revisions_keep'];
		$deleted = 0;
		$where   = self::revisionsWhere();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- conditions internes, entiers.
		$parents = $wpdb->get_col($wpdb->prepare(
			"SELECT post_parent FROM {$wpdb->posts} WHERE {$where} GROUP BY post_parent HAVING COUNT(*) > %d",
			$keep
		));

		foreach ($parents as $parent) {
			if (!$inTime() || $deleted >= self::BATCH) {
				break;
			}

			$ids = $wpdb->get_col($wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE {$where} AND post_parent = %d ORDER BY post_date DESC, ID DESC LIMIT %d, %d",
				(int) $parent,
				$keep,
				self::BATCH
			));

			if ($ids === []) {
				continue;
			}

			// Suppression directe : wp_delete_post_revision() serait trop lent sur des milliers de révisions.
			$list = implode(',', array_map('intval', $ids));
			$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$list})");
			$wpdb->query("DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$list})");
			$deleted += (int) $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_type = 'revision' AND ID IN ({$list})");

			clean_post_cache((int) $parent);
		}
		// phpcs:enable

		if ($deleted > 0) {
			wp_cache_set_posts_last_changed();
		}

		return $deleted;
	}

	/**
	 * Supprime des contenus par l'API WordPress, en écartant toujours les commandes.
	 *
	 * @param array<int|string> $ids
	 */
	private static function deletePosts(array $ids, callable $inTime): int
	{
		$deleted   = 0;
		$protected = self::protectedTypes();

		foreach ($ids as $id) {
			if (!$inTime()) {
				break;
			}

			// Double contrôle : jamais un type protégé ou inconnu, même s'il a échappé à la requête.
			$type = get_post_type((int) $id);
			if (!is_string($type) || !post_type_exists($type) || in_array($type, $protected, true)) {
				continue;
			}

			$deleted += wp_delete_post((int) $id, true) ? 1 : 0;
		}

		return $deleted;
	}

	/**
	 * @param array<int|string> $ids
	 */
	private static function deleteComments(array $ids, callable $inTime): int
	{
		$deleted = 0;

		foreach ($ids as $id) {
			if (!$inTime()) {
				break;
			}

			$deleted += wp_delete_comment((int) $id, true) ? 1 : 0;
		}

		return $deleted;
	}

	/* ------------------------------------------------------------------ */
	/* Critères                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Révisions, hors sauvegardes automatiques (modifications non enregistrées en cours), des
	 * seuls contenus que le nettoyage peut toucher (type déclaré par WordPress ou une extension
	 * active, hors commandes), ou dont le contenu n'existe plus.
	 * Toujours utilisé dans $wpdb->prepare() : les % littéraux sont doublés. Lectures seulement
	 * (la suppression se fait ensuite par identifiants) : la sous-requête sur la même table est permise.
	 */
	private static function revisionsWhere(): string
	{
		global $wpdb;

		return "post_type = 'revision' AND post_name NOT LIKE '%%-autosave-v%%' AND (
			{$wpdb->posts}.post_parent IN (SELECT parent.ID FROM {$wpdb->posts} AS parent WHERE parent.post_type IN (" . self::cleanableTypesSql() . ') AND parent.post_type NOT IN (' . self::protectedTypesSql() . "))
			OR NOT EXISTS (SELECT 1 FROM {$wpdb->posts} AS gone WHERE gone.ID = {$wpdb->posts}.post_parent)
		)";
	}

	/**
	 * Brouillons automatiques anciens, hors commandes.
	 *
	 * Leur date GMT vaut 0000-00-00 : comme WordPress, on se fie à la date locale.
	 * Attend un paramètre %s (date locale limite).
	 */
	private static function autoDraftsWhere(): string
	{
		return "post_status = 'auto-draft' AND post_date < %s AND post_type IN (" . self::cleanableTypesSql() . ') AND post_type NOT IN (' . self::protectedTypesSql() . ')';
	}

	/**
	 * Contenus dans la corbeille depuis assez longtemps, hors commandes.
	 * Attend un paramètre %d (timestamp limite).
	 */
	private static function trashedPostsJoinWhere(): string
	{
		global $wpdb;

		return "LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_wp_trash_meta_time'
			WHERE p.post_status = 'trash' AND p.post_type IN (" . self::cleanableTypesSql() . ") AND p.post_type NOT IN (" . self::protectedTypesSql() . ")
				AND COALESCE(CAST(t.meta_value AS UNSIGNED), UNIX_TIMESTAMP(p.post_modified_gmt)) < %d";
	}

	/**
	 * Commentaires dans la corbeille depuis assez longtemps.
	 * Pas les commentaires « post-trashed » : ils reviennent si le contenu est restauré.
	 * Attend un paramètre %d (timestamp limite).
	 */
	private static function trashedCommentsJoinWhere(): string
	{
		global $wpdb;

		return "LEFT JOIN {$wpdb->commentmeta} t ON t.comment_id = c.comment_ID AND t.meta_key = '_wp_trash_meta_time'
			WHERE c.comment_approved = 'trash' AND COALESCE(CAST(t.meta_value AS UNSIGNED), UNIX_TIMESTAMP(c.comment_date_gmt)) < %d";
	}

	/**
	 * Commentaires indésirables depuis assez longtemps : date du marquage (enregistrée par
	 * WordPress quand un commentaire est marqué comme indésirable), ou, à défaut (classé
	 * indésirable dès son envoi), date du commentaire. Avant, seule la date du commentaire
	 * comptait : un ancien commentaire marqué par erreur était supprimé au passage suivant.
	 * Attend un paramètre %d (timestamp limite).
	 */
	private static function spamCommentsJoinWhere(): string
	{
		global $wpdb;

		return "LEFT JOIN {$wpdb->commentmeta} t ON t.comment_id = c.comment_ID AND t.meta_key = '_wp_trash_meta_time'
			WHERE c.comment_approved = 'spam' AND COALESCE(CAST(t.meta_value AS UNSIGNED), UNIX_TIMESTAMP(c.comment_date_gmt)) < %d";
	}

	/**
	 * Date locale (format MySQL) il y a $seconds secondes.
	 */
	private static function localCutoff(int $seconds): string
	{
		return wp_date('Y-m-d H:i:s', time() - $seconds) ?: gmdate('Y-m-d H:i:s', time() - $seconds);
	}

	/**
	 * Tables du site avec de l'espace réellement récupérable.
	 *
	 * InnoDB garde toujours quelques Mo libres dans chaque fichier de table
	 * (réserve d'extension) : cet espace n'est pas récupérable. Une table
	 * n'est retenue que si son espace libre dépasse nettement cette réserve,
	 * et si elle n'est pas trop grosse pour être reconstruite sans risque.
	 *
	 * @return list<array{name: string, free: int}>
	 */
	private static function fragmentedTables(): array
	{
		global $wpdb;

		$suppress = $wpdb->suppress_errors(true);

		// Tables InnoDB dans un espace partagé : DATA_FREE n'a pas de sens par table.
		$perTable = $wpdb->get_var('SELECT @@innodb_file_per_table');
		if ($perTable !== null && (string) $perTable === '0') {
			$wpdb->suppress_errors($suppress);
			return [];
		}

		// MySQL 8 met ces statistiques en cache jusqu'à 24 h : on demande des valeurs fraîches.
		$wpdb->query('SET SESSION information_schema_stats_expiry = 0');
		$wpdb->suppress_errors($suppress);

		// Uniquement les tables de cette installation : celles du préfixe, sauf celles d'une autre
		// installation WordPress de la même base dont le préfixe commence pareil (« wp_ » et
		// « wp_boutique_ » : ses tables wp_boutique_options et wp_boutique_posts la trahissent).
		$all     = array_map('strval', (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%')));
		$foreign = [];
		foreach ($all as $table) {
			if (str_ends_with($table, 'options') && $table !== $wpdb->prefix . 'options') {
				$other = substr($table, 0, -strlen('options'));
				if (str_starts_with($other, $wpdb->prefix) && in_array($other . 'posts', $all, true)) {
					$foreign[] = $other;
				}
			}
		}
		$known = array_values($wpdb->tables('all'));
		foreach ($all as $table) {
			$mine = true;
			foreach ($foreign as $other) {
				if (str_starts_with($table, $other)) {
					$mine = false;
					break;
				}
			}
			if ($mine) {
				$known[] = $table;
			}
		}

		$rows = $wpdb->get_results($wpdb->prepare(
			'SELECT TABLE_NAME AS name, DATA_FREE AS free FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s
				AND DATA_FREE > %d AND DATA_FREE > (DATA_LENGTH + INDEX_LENGTH) * 0.1
				AND (DATA_LENGTH + INDEX_LENGTH) < %d
			ORDER BY DATA_FREE DESC',
			$wpdb->esc_like($wpdb->prefix) . '%',
			self::RESERVED_FREE_SPACE,
			self::MAX_OPTIMIZE_SIZE
		), ARRAY_A);

		$tables = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			if (in_array((string) $row['name'], $known, true)) {
				$tables[] = ['name' => (string) $row['name'], 'free' => (int) $row['free']];
			}
		}

		return $tables;
	}

	/**
	 * Types de contenus que le nettoyage peut supprimer : ceux qu'une extension
	 * active ou WordPress déclare. Les contenus d'une extension désactivée
	 * (commandes d'une boutique, par exemple) ne sont jamais touchés : rien ne
	 * dit ce qu'ils représentent.
	 *
	 * @return list<string>
	 */
	private static function cleanableTypes(): array
	{
		$types = array_values(array_map('strval', get_post_types()));

		// Liste jamais vide : « IN () » serait une erreur SQL.
		return $types === [] ? ['post'] : $types;
	}

	/**
	 * Liste SQL échappée des types que le nettoyage peut supprimer.
	 */
	private static function cleanableTypesSql(): string
	{
		return implode(', ', array_map(static fn(string $type): string => "'" . esc_sql($type) . "'", self::cleanableTypes()));
	}

	/**
	 * Types de contenus jamais supprimés, même déclarés (commandes d'une
	 * boutique…), ajoutés par les modules de compatibilité.
	 *
	 * @return list<string>
	 */
	private static function protectedTypes(): array
	{
		$types = [];

		/**
		 * Types de contenus que le nettoyage ne supprime jamais.
		 *
		 * @param list<string> $types
		 */
		$types = array_values(array_unique(array_map('strval', (array) apply_filters('celeris_db_protected_post_types', $types))));

		// Liste jamais vide : « NOT IN () » serait une erreur SQL (valeur sans effet).
		return $types === [] ? [''] : $types;
	}

	/**
	 * Liste SQL échappée des types protégés.
	 */
	private static function protectedTypesSql(): string
	{
		return implode(', ', array_map(static fn(string $type): string => "'" . esc_sql($type) . "'", self::protectedTypes()));
	}
}
