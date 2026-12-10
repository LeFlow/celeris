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
		// Multisite non pris en charge : un seul cache, un seul drop-in, un seul wp-config.php et
		// un seul .htaccess pour tout le réseau, réglables par l'administrateur de n'importe quel site.
		if (is_multisite()) {
			deactivate_plugins(plugin_basename(PLUGIN_FILE), true, is_network_admin());
			wp_die(
				esc_html__('Celeris Cache does not support WordPress multisite networks: the cache, the drop-in, wp-config.php and the .htaccess file are shared by all the sites of the network, so the administrator of one site would act on all the others. The extension has not been activated.', 'celeris-cache'),
				esc_html__('Celeris Cache', 'celeris-cache'),
				['back_link' => true, 'response' => 200]
			);
		}

		// Le plugin n'a pas encore été démarré pendant la requête d'activation :
		// les compatibilités doivent être chargées avant d'écrire la configuration.
		Plugin::boot();

		if (get_option(Settings::OPTION) === false) {
			add_option(Settings::OPTION, Settings::defaults());
		}

		self::setup();

		// Copies laissées par une installation précédente (suppression qui avait échoué, requête en cours
		// pendant la désactivation) : jamais servies, elles n'ont pas été vidées depuis.
		Purger::purgeAll();

		if (!wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK);
		}

		Maintenance\DatabaseCleaner::reschedule();

		// Cache vide : préchargement complet si le réglage le prévoit.
		if (Preload\Preloader::isAutomatic()) {
			Preload\Preloader::start();
		}
	}

	/**
	 * Désactivation : retrait du drop-in et suppression du cache, pour que
	 * nginx ne serve pas des pages figées.
	 */
	public static function deactivate(): void
	{
		Purger::$halted = true;
		DropIn::remove();
		DropIn::setWpCache(false);
		Filesystem::deleteTree(Config::cacheDir());
		Config::delete();
		wp_clear_scheduled_hook(self::CRON_HOOK);
		wp_clear_scheduled_hook(Purger::DEFERRED_HOOK);
		BrowserCache::remove();
		wp_clear_scheduled_hook(Optimizer\WebpCopies::CRON_HOOK);
		Preload\Preloader::deactivate();
		Maintenance\DatabaseCleaner::deactivate();
		Recipes\UpdateWatch::deactivate();
		delete_option(self::VERSION_OPTION);
		delete_option(Hooks::REFRESH_OPTION);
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
		Vitals\Store::install();

		// Cache navigateur des fichiers statiques (.htaccess sur Apache).
		BrowserCache::sync();
		// Fichier témoin des règles nginx (réglage nginx_direct).
		NginxServe::sync();

		// Dossier du cache non listable par le serveur.
		if (wp_mkdir_p(Config::cacheDir())) {
			Filesystem::protectDir(Config::cacheDir());
		}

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
	/**
	 * Ajustements des réglages enregistrés lors d'une mise à jour.
	 *
	 * 1.3.0 : la vitesse du préchargement devient un plafond adapté au serveur ;
	 * l'ancienne valeur par défaut (20 pages par minute) passe à la nouvelle (45).
	 * Une valeur choisie à la main n'est pas modifiée.
	 */
	private static function migrateSettings(string $previous): void
	{
		if ($previous === '' || version_compare($previous, '1.3.0', '>=')) {
			return;
		}

		$settings = get_option(Settings::OPTION);
		if (is_array($settings) && (int) ($settings['preload_rate'] ?? 0) === 20) {
			$settings['preload_rate'] = 45;
			update_option(Settings::OPTION, $settings);
		}
	}

	/**
	 * Restes du cache mémoire (APCu) des versions 1.19.0 à 1.20.0, retiré en
	 * 1.21.0 : secret de signature et copies encore en mémoire (clés
	 * « celeris: », visibles des seuls processus PHP de cette requête).
	 */
	private static function removeRamCache(): void
	{
		delete_option('celeris_ram_secret');

		if (function_exists('apcu_enabled') && apcu_enabled() && class_exists('APCUIterator')) {
			// Préfixe de cette installation seulement (dossier du cache) : jamais celles d'autres sites.
			$prefix = 'celeris:' . substr(md5(rtrim(str_replace('\\', '/', Config::cacheDir()), '/')), 0, 12) . ':';
			apcu_delete(new \APCUIterator('/^' . preg_quote($prefix, '/') . '/', APC_ITER_KEY));
		}
	}

	public static function maybeUpgrade(): void
	{
		// admin_init est aussi déclenché par admin-ajax.php, y compris pour des visiteurs anonymes :
		// la réécriture de wp-config.php et du drop-in reste réservée aux administrateurs.
		if (wp_doing_ajax() || !Admin\Admin::allowed()) {
			return;
		}

		// Table du préchargement (no-op si elle est à jour).
		Preload\Queue::install();
		Vitals\Store::install();

		// Configuration du domaine disparue (supprimée à la main, ou par une version précédente sur
		// une requête mal reconnue) : réécrite, sinon plus aucune page ne serait servie depuis le cache.
		$host = Config::host();
		// Même chose pour le .htaccess qui interdit l'accès HTTP au dossier (ajouté en 1.70.10).
		if ($host !== '' && (!is_file(Config::configDir() . $host . '.php') || !is_file(Config::configDir() . '.htaccess'))) {
			Config::write();
		}

		// Cache navigateur : règles absentes alors que le réglage est actif (activation par WP-CLI,
		// où Apache n'est pas détecté ; .htaccess remplacé par un déploiement) : elles sont réécrites.
		// Pas de nouvel essai pendant un jour après un retour arrière du garde-fou (site en erreur 403
		// ou 5xx) : sinon les règles seraient écrites puis retirées à chaque page de l'administration.
		if ((BrowserCache::isEnabled() || ApacheServe::isEnabled()) && BrowserCache::isApache() && !BrowserCache::isWritten() && !get_transient(BrowserCache::REVERTED_TRANSIENT) && !get_transient(BrowserCache::UNREACHABLE_TRANSIENT)) {
			BrowserCache::sync();
		}

		// Fichier témoin des règles nginx disparu (dossier du cache supprimé à la main) : recréé.
		if (NginxServe::isEnabled() && !is_file(NginxServe::flagFile())) {
			NginxServe::sync();
		}

		$previous       = (string) get_option(self::VERSION_OPTION);
		$versionChanged = $previous !== VERSION;

		if ($versionChanged) {
			self::removeRamCache();
		}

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
			self::migrateSettings($previous);
			// Bloc nginx des images WebP des versions 1.58.0 à 1.65.x : à recopier (message).
			if ($previous !== '' && version_compare($previous, '1.58.0', '>=') && version_compare($previous, '1.66.0', '<') && Optimizer\WebpCopies::rulesWanted()) {
				update_option(NginxServe::LEGACY_WEBP_OPTION, 1, false);
			}
			// Bloc nginx du cache navigateur d'avant la 1.70.7 : à recopier (message).
			if ($previous !== '' && version_compare($previous, '1.70.7', '<') && BrowserCache::isEnabled() && !empty($GLOBALS['is_nginx'])) {
				update_option(NginxServe::LEGACY_BROWSER_OPTION, 1, false);
			}
			// Extraits nginx des pages d'avant la 1.70.8 (« expires » dans server { }) : à recopier.
			if ($previous !== '' && version_compare($previous, '1.70.8', '<') && NginxServe::isEnabled() && !empty($GLOBALS['is_nginx'])) {
				update_option(NginxServe::LEGACY_PAGES_OPTION, 1, false);
			}
			// Compteurs par adresse et par page de la 1.70.10 (tranche d'un jour, noms plus grands que
			// ceux des tranches de 28 jours : jamais retirés par le nettoyage horaire) : supprimés.
			if ($previous !== '' && version_compare($previous, '1.70.11', '<')) {
				global $wpdb;
				$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like(Vitals\Beacon::PATH_PREFIX) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			// Vidage complet : le préchargement repart si le réglage « Relancer automatiquement » est actif.
			Purger::queueAll();
		}
	}
}
