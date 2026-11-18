<?php
/**
 * Activation, désactivation et mises à jour du plugin.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Installe et retire les éléments posés hors du dossier du plugin.
 */
final class Lifecycle
{
	public const CRON_HOOK = 'celeris_cache_purge_expired';

	/** Option mémorisant la version installée. */
	public const VERSION_OPTION = 'celeris_cache_version';

	/** Transient signalant un problème d'installation à afficher. */
	public const NOTICE_TRANSIENT = 'celeris_cache_setup_notice';

	/**
	 * Activation du plugin.
	 */
	public static function activate(): void
	{
		// Le plugin n'a pas encore été démarré pendant la requête d'activation :
		// les compatibilités doivent être chargées avant d'écrire la configuration.
		Plugin::boot();

		if (get_option(Settings::OPTION) === false) {
			add_option(Settings::OPTION, Settings::defaults());
		}

		self::setup();

		if (!wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK);
		}

		Maintenance\DatabaseCleaner::reschedule();

		// Cache vide après activation : préchargement complet.
		Preload\Preloader::requestFullSync();
	}

	/**
	 * Désactivation : retrait du drop-in et suppression du cache, pour que
	 * nginx ne serve pas des pages figées.
	 */
	public static function deactivate(): void
	{
		DropIn::remove();
		DropIn::setWpCache(false);
		Filesystem::deleteTree(Config::cacheDir());
		Config::delete();
		wp_clear_scheduled_hook(self::CRON_HOOK);
		Preload\Preloader::deactivate();
		Maintenance\DatabaseCleaner::deactivate();
		delete_option(self::VERSION_OPTION);
	}

	/**
	 * Écrit la configuration, installe le drop-in et active WP_CACHE.
	 *
	 * @return bool true si tout est en place.
	 */
	public static function setup(): bool
	{
		$ok = Config::write();

		// File d'attente du préchargement.
		Preload\Queue::install();

		if (DropIn::hasConflict()) {
			set_transient(self::NOTICE_TRANSIENT, 'conflict', DAY_IN_SECONDS);
			return false;
		}

		$ok = DropIn::install() && $ok;

		if (!DropIn::setWpCache(true)) {
			set_transient(self::NOTICE_TRANSIENT, 'wp_config', DAY_IN_SECONDS);
			return false;
		}

		update_option(self::VERSION_OPTION, VERSION, false);
		delete_transient(self::NOTICE_TRANSIENT);

		return $ok;
	}

	/**
	 * Après une mise à jour du plugin (fichiers remplacés par FTP), le
	 * drop-in et la configuration sont régénérés au premier passage en admin.
	 */
	public static function maybeUpgrade(): void
	{
		// admin_init est aussi déclenché par admin-ajax.php, y compris pour des visiteurs anonymes :
		// la réécriture de wp-config.php et du drop-in reste réservée aux administrateurs.
		if (wp_doing_ajax() || !current_user_can('manage_options')) {
			return;
		}

		// Table du préchargement (no-op si elle est à jour).
		Preload\Queue::install();

		$versionChanged = get_option(self::VERSION_OPTION) !== VERSION;

		if (!$versionChanged) {
			$problem = get_transient(self::NOTICE_TRANSIENT);

			// Installation complète : on efface un éventuel ancien signalement.
			if (DropIn::isUpToDate() && DropIn::wpCacheInFile() === true) {
				if ($problem !== false) {
					delete_transient(self::NOTICE_TRANSIENT);
				}
				return;
			}

			// Un autre plugin occupe encore la place, ou wp-config.php n'est pas
			// modifiable : déjà signalé, on ne retente pas à chaque page.
			// Un ancien conflit résolu (autre plugin désactivé) est réparé automatiquement.
			if (DropIn::hasConflict() || $problem === 'wp_config') {
				return;
			}
		}

		self::setup();

		if ($versionChanged) {
			// Mémorisée même en cas d'échec, pour ne pas vider le cache à chaque page.
			update_option(self::VERSION_OPTION, VERSION, false);
			Purger::queueAll();
		}
	}
}
