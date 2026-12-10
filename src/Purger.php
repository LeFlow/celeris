<?php
/**
 * Vidage du cache.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

use Celeris\Engine\Request;

defined('ABSPATH') || exit;

/**
 * Vide le cache, en entier ou URL par URL.
 *
 * Les demandes sont regroupées et exécutées une seule fois, en fin de
 * requête : une mise à jour de stock en masse ne déclenche pas des centaines
 * de suppressions identiques.
 */
final class Purger
{
	/** Celeris désactivé pendant cette requête : plus aucun vidage ni écriture. */
	public static bool $halted = false;

	/** Option mémorisant la date du dernier vidage complet. */
	public const LAST_PURGE_OPTION = 'celeris_cache_last_purge';

	/** Tâche planifiée d'un vidage complet reporté (voir flush()). */
	public const DEFERRED_HOOK = 'celeris_cache_deferred_purge';

	/** Écart minimal entre deux vidages complets déclenchés automatiquement (secondes). */
	public const MIN_PURGE_INTERVAL = 30;

	/** Écart porté à cette durée quand les vidages automatiques se répètent (secondes). */
	public const REPEATED_PURGE_INTERVAL = 300;

	/**
	 * Écart des vidages complets répétés déclenchés par un utilisateur qui ne peut modifier que
	 * ses propres contenus (Auteur, Contributeur) : 30 minutes. Un Auteur qui réenregistre un bloc
	 * réutilisable en boucle ne peut plus garder tout le cache vide.
	 */
	public const LIMITED_PURGE_INTERVAL = 1800;

	/** Date du dernier vidage complet déclenché automatiquement (pas par un administrateur). */
	private const LAST_AUTO_PURGE_OPTION = 'celeris_cache_last_auto_purge';

	private static bool $pendingAll = false;

	private static bool $pendingConfig = false;

	/** @var array<string, true> */
	private static array $pendingUrls = [];

	/** @var array<string, true> */
	private static array $pendingTrees = [];

	private static bool $shutdownHooked = false;

	/**
	 * Programme le vidage complet du cache.
	 *
	 * @param bool $rebuildConfig Réécrire aussi la configuration du drop-in
	 *                            (pages exclues, permaliens… ont pu changer).
	 */
	public static function queueAll(bool $rebuildConfig = false): void
	{
		self::$pendingAll    = true;
		self::$pendingConfig = self::$pendingConfig || $rebuildConfig;
		self::hookShutdown();
	}

	/**
	 * Programme le vidage d'une liste d'URL.
	 *
	 * @param list<string> $urls
	 */
	public static function queueUrls(array $urls): void
	{
		foreach ($urls as $url) {
			if (is_string($url) && $url !== '') {
				self::$pendingUrls[$url] = true;
			}
		}

		self::hookShutdown();
	}

	/**
	 * Programme le vidage d'une adresse et de toutes les pages placées sous elle
	 * (ex. toutes les pages d'une langue servie sous /en/).
	 */
	public static function queueTree(string $url): void
	{
		if ($url !== '') {
			self::$pendingTrees[$url] = true;
		}

		self::hookShutdown();
	}

	/**
	 * Programme le vidage des pages liées à un contenu.
	 */
	public static function queuePost(int $postId): void
	{
		$post = get_post($postId);
		if (!$post instanceof \WP_Post) {
			return;
		}

		if (in_array($post->post_type, self::globalPostTypes(), true)) {
			self::queueAll();
			return;
		}

		$type = get_post_type_object($post->post_type);
		if ($type === null) {
			return;
		}

		if (self::isSharedContentEdit($post, $type)) {
			self::queueAll();
			return;
		}

		// Type consultable par les visiteurs (is_post_type_viewable), même sans « public » : ses pages sont en cache.
		if (!$type->public && !is_post_type_viewable($type)) {
			return;
		}

		self::queueUrls(Urls::forPost($post));
	}

	/**
	 * Élément commun à plusieurs pages, modifié dans l'administration.
	 *
	 * Un contenu sans page à lui (is_post_type_viewable() faux) mais
	 * modifiable dans l'administration (show_ui) n'existe que pour être
	 * inséré dans d'autres pages : en-tête, pied de page, bloc, modèle,
	 * formulaire, bannière… On ne sait pas lesquelles : tout le cache est vidé.
	 *
	 * Seulement quand la modification vient d'un utilisateur qui a le droit de
	 * modifier ce contenu, hors tâche planifiée : une commande passée, un
	 * formulaire envoyé par un visiteur ou un traitement automatique ne vident
	 * rien.
	 */
	/**
	 * Types de contenus sans page à eux, modifiables dans l'administration
	 * (affichage dans les réglages).
	 *
	 * @return list<string>
	 */
	public static function sharedContentTypes(): array
	{
		$types = [];

		foreach (get_post_types([], 'objects') as $type) {
			if ($type->show_ui && !is_post_type_viewable($type)) {
				$types[] = $type->name;
			}
		}

		return $types;
	}

	private static function isSharedContentEdit(\WP_Post $post, \WP_Post_Type $type): bool
	{
		$shared = $type->show_ui
			&& !is_post_type_viewable($type)
			&& !wp_doing_cron()
			&& current_user_can('edit_post', $post->ID);

		/**
		 * Modification d'un élément commun qui vide tout le cache.
		 *
		 * @param bool     $shared Vrai si tout le cache est vidé.
		 * @param \WP_Post $post   Contenu modifié.
		 */
		return (bool) apply_filters('celeris_cache_shared_content_edit', $shared, $post);
	}

	/**
	 * Exécute les vidages programmés (action shutdown).
	 */
	public static function flush(): void
	{
		// Celeris désactivé dans cette requête (désactivation groupée de plusieurs extensions) : un
		// vidage programmé par une autre extension recréerait configuration, cache et bloc .htaccess.
		if (self::$halted) {
			return;
		}

		if (self::$pendingConfig) {
			Config::write();
			// Bloc .htaccess : cookies refusés et version mobile des pages servies par Apache,
			// protection des fichiers du cache selon les permaliens.
			if (ApacheServe::isEnabled() || BrowserCache::isEnabled()) {
				BrowserCache::sync();
			}
		}

		// Vidage complet reporté (écart minimal) : les vidages ciblés de la même requête (page
		// dépubliée, mise à la corbeille…) sont faits tout de suite, sans attendre le report.
		$targeted = !self::$pendingAll;
		if (self::$pendingAll) {
			if (self::shouldDefer()) {
				self::deferAll();
				$targeted = true;
			} else {
				self::purgeAll();
			}
		}

		if ($targeted) {
			foreach (array_keys(self::$pendingTrees) as $url) {
				self::purgeTree($url);
			}
		}

		if ($targeted && self::$pendingUrls !== []) {
			// Traductions : versions des pages dans les autres langues, lues dans leurs copies
			// en cache (liens hreflang) avant de les supprimer. Un seul niveau : chaque page
			// liste toutes ses langues.
			foreach (array_keys(self::$pendingUrls) as $url) {
				foreach (Alternates::ofCachedUrl((string) $url) as $alternate) {
					self::$pendingUrls[$alternate] = true;
				}
			}

			// URL à vider à chaque modification (réglage « Toujours vider ces URL »).
			foreach (Settings::get()['always_purge_urls'] as $url) {
				self::$pendingUrls[Settings::resolveUrl($url)] = true;
			}

			foreach (array_keys(self::$pendingUrls) as $url) {
				self::purgeUrl($url);
			}
		}

		self::$pendingAll    = false;
		self::$pendingConfig = false;
		self::$pendingUrls   = [];
		self::$pendingTrees  = [];
	}

	/**
	 * Vidage complet à reporter : déclenché automatiquement (contenu, terme, commentaire,
	 * tâche planifiée…) par un utilisateur qui n'administre pas le site, moins de
	 * MIN_PURGE_INTERVAL secondes après le précédent, sans changement de configuration.
	 * Sans cet écart, un Contributeur qui crée des étiquettes à la chaîne (ou des envois
	 * automatiques répétés) vidait tout le cache et relançait le préchargement à chaque fois.
	 */
	private static function shouldDefer(): bool
	{
		if (self::$pendingConfig || \Celeris\Admin\Admin::allowed()) {
			return false;
		}

		$last = (int) get_option(self::LAST_PURGE_OPTION, 0);
		if ($last > time() - self::interval()) {
			return true;
		}

		// Vidage automatique fait tout de suite : noté, pour espacer davantage les suivants.
		update_option(self::LAST_AUTO_PURGE_OPTION, time(), false);

		return false;
	}

	/**
	 * Écart minimal avant le prochain vidage complet automatique : 30 secondes, puis 5 minutes
	 * tant que ces vidages se répètent (un autre dans les 10 dernières minutes). Un rédacteur
	 * qui modifie un élément commun en boucle ne vide plus tout le cache qu'une fois toutes les
	 * 5 minutes, au lieu de toutes les 30 secondes, avec chaque fois un préchargement complet.
	 */
	private static function interval(): int
	{
		$lastAuto = (int) get_option(self::LAST_AUTO_PURGE_OPTION, 0);

		if ($lastAuto <= time() - 10 * MINUTE_IN_SECONDS) {
			return self::MIN_PURGE_INTERVAL;
		}

		return get_current_user_id() > 0 && !current_user_can('edit_others_posts') ? self::LIMITED_PURGE_INTERVAL : self::REPEATED_PURGE_INTERVAL;
	}

	/**
	 * Programme un seul vidage complet, juste après la fin de l'écart minimal.
	 */
	private static function deferAll(): void
	{
		$last = (int) get_option(self::LAST_PURGE_OPTION, 0);
		$when = max(time(), $last + self::interval()) + 1;
		$next = wp_next_scheduled(self::DEFERRED_HOOK);

		// Vidage déjà programmé plus tard (écart d'un Auteur, 30 minutes) : avancé à l'écart de
		// l'utilisateur courant (5 minutes pour un Éditeur).
		if ($next !== false && $next > $when) {
			wp_unschedule_event($next, self::DEFERRED_HOOK);
			$next = false;
		}

		if ($next === false) {
			wp_schedule_single_event($when, self::DEFERRED_HOOK);
			update_option(self::LAST_AUTO_PURGE_OPTION, time(), false);
		}
	}

	/**
	 * Vide immédiatement tout le cache du site.
	 */
	public static function purgeAll(): void
	{
		update_option(self::LAST_PURGE_OPTION, time(), false);
		self::touchMarker();

		// Contrôle des en-têtes de sécurité de l'état de l'installation : refait sur les nouvelles copies.
		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_celeris\\_sec\\_headers\\_%' OR option_name LIKE '\\_transient\\_timeout\\_celeris\\_sec\\_headers\\_%'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$dir = Config::hostCacheDir();

		// Hôte du site non reconnu (aucune page n'est alors mise en cache) : hostCacheDir() serait le
		// dossier du cache entier, polices et fichiers optimisés compris (1.70.11).
		if (Config::host() !== '' && is_dir($dir)) {
			// Renommage d'abord : le cache disparaît d'un coup, puis on supprime tranquillement.
			$trash = Config::cacheDir() . '.trash-' . Config::host() . '-' . bin2hex(random_bytes(4));
			if (@rename(rtrim($dir, '/'), $trash)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- dossier verrouillé (Windows) : suppression directe ci-dessous.
				Filesystem::deleteTree($trash);
			} else {
				Filesystem::deleteTree($dir);
			}
		}

		/**
		 * Après le vidage complet du cache (même s'il était déjà vide) :
		 * déclenche le préchargement.
		 */
		do_action('celeris_cache_purged_all');
	}

	/**
	 * Vide immédiatement le cache d'une URL (et de sa pagination).
	 *
	 * @return bool false si l'adresse n'appartient pas au site.
	 */
	public static function purgeUrl(string $url): bool
	{
		$parts = wp_parse_url($url);
		if (!is_array($parts)) {
			return false;
		}

		$host = Request::normalizeHost((string) ($parts['host'] ?? ''));
		$path = Request::normalizePath((string) ($parts['path'] ?? '/'));

		if ($host !== Config::host() || $path === null) {
			return false;
		}

		self::touchMarker();

		$dir = dirname(Request::fileFor(Config::cacheDir(), $host, $path, false));

		Filesystem::deletePageFiles($dir);
		Filesystem::deleteTree($dir . '/page');

		/**
		 * Après le vidage du cache d'une URL.
		 *
		 * @param string $url URL vidée.
		 */
		do_action('celeris_cache_purged_url', $url);

		return true;
	}

	/**
	 * Vide immédiatement une adresse et toutes les pages placées sous elle.
	 * L'accueil du site (ou une adresse au-dessus) revient à un vidage complet.
	 *
	 * @return bool false si l'adresse n'appartient pas au site.
	 */
	public static function purgeTree(string $url): bool
	{
		$parts = wp_parse_url($url);
		if (!is_array($parts)) {
			return false;
		}

		$host = Request::normalizeHost((string) ($parts['host'] ?? ''));
		$path = Request::normalizePath((string) ($parts['path'] ?? '/'));

		if ($host === '' || $host !== Config::host() || $path === null) {
			return false;
		}

		$dir  = wp_normalize_path(rtrim(dirname(Request::fileFor(Config::cacheDir(), $host, $path, false)), '/\\'));
		$home = wp_normalize_path(rtrim(Config::hostCacheDir() . trim(Config::homePath(), '/'), '/\\'));

		// Pas plus bas que l'accueil : c'est alors tout le site.
		if ($dir === $home || !str_starts_with($dir . '/', $home . '/')) {
			self::purgeAll();
			return true;
		}

		self::touchMarker();

		if (is_dir($dir)) {
			// Renommage d'abord, comme pour le vidage complet : les pages disparaissent d'un coup.
			$trash = Config::cacheDir() . '.trash-' . $host . '-' . bin2hex(random_bytes(4));
			if (@rename($dir, $trash)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				Filesystem::deleteTree($trash);
			} else {
				Filesystem::deleteTree($dir);
			}
		}

		/**
		 * Après le vidage d'une adresse et de toutes les pages placées sous elle.
		 *
		 * @param string $url Adresse vidée.
		 */
		do_action('celeris_cache_purged_tree', $url);

		return true;
	}

	/**
	 * Configuration et copies d'un autre domaine (ancien domaine du site, changé par la constante
	 * WP_HOME, une recherche-remplacement en base ou une copie de wp-content) : Celeris ne sert qu'un
	 * domaine, celui de l'adresse du site. Sans ce retrait, Apache et nginx serviraient indéfiniment
	 * les pages figées de l'ancien domaine, jamais vidées ni expirées.
	 *
	 * Avec WP_HOME défini dans wp-config.php, l'adresse peut être calculée depuis le domaine demandé
	 * (site servi sous plusieurs domaines) : un domaine dont l'accueil a été mis en cache depuis
	 * moins de deux jours est encore en service et reste en place.
	 */
	public static function removeOtherHosts(): void
	{
		$host = Config::host();
		if ($host === '') {
			return;
		}

		$keep = static function (string $name): bool {
			if (!defined('WP_HOME')) {
				return false;
			}
			$home = Config::cacheDir() . $name . rtrim(Config::homePath(), '/') . '/';
			// Pages et fichiers écrits avec elles (gzip, version « noindex » réservée à PHP).
			foreach (glob($home . 'index*.html*') ?: [] as $page) {
				if ((int) @filemtime($page) > time() - 2 * DAY_IN_SECONDS) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					return true;
				}
			}

			return false;
		};

		foreach (glob(Config::configDir() . '*.php') ?: [] as $file) {
			$name = basename($file, '.php');
			// index.php de protection, configuration du domaine, fichiers temporaires d'une écriture en cours.
			if ($name !== 'index' && $name !== $host && !str_contains($name, '.tmp') && is_file($file) && !$keep($name)) {
				@unlink($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}

		foreach (glob(Config::cacheDir() . '*', GLOB_ONLYDIR) ?: [] as $dir) {
			$name = basename($dir);
			// Feuilles de style et polices (_assets, _fonts), dossiers techniques (.trash-…) : gardés.
			if ($name !== $host && !str_starts_with($name, '_') && !str_starts_with($name, '.') && !$keep($name)) {
				Filesystem::deleteTree($dir);
			}
		}
	}

	/**
	 * Supprime les pages expirées (tâche planifiée horaire).
	 *
	 * Nécessaire quand nginx sert les fichiers directement : il ne connaît
	 * pas la durée de vie configurée.
	 */

	public static function purgeExpired(): void
	{
		// Hôte du site non reconnu : aucune page en cache, et hostCacheDir() serait le dossier entier.
		if (Config::host() === '') {
			return;
		}

		$settings = Settings::get();
		$lifespan = $settings['lifespan_hours'] * HOUR_IN_SECONDS;
		// Pages expirées encore servies le temps de leur régénération : supprimées seulement après ce délai.
		$grace = $lifespan > 0 ? Config::staleGrace($settings) : 0;

		$deleted = Filesystem::deleteOlderThan(Config::hostCacheDir(), $lifespan > 0 ? $lifespan + $grace : 0);

		// Pages contenant des jetons de sécurité : durée de vie plus courte (voir Nonces).
		$deleted += Filesystem::deleteNoncePagesOlderThan(Config::hostCacheDir(), Nonces::safeLifespan());

		// Restes d'un vidage complet interrompu.
		foreach (glob(Config::cacheDir() . '.trash-*', GLOB_ONLYDIR) ?: [] as $trash) {
			Filesystem::deleteTree($trash);
		}

		self::removeOtherHosts();

		// Pages expirées gardées (servies en attendant) : le préchargement doit les régénérer.
		$stale = $grace > 0 ? Filesystem::countPagesOlderThan(Config::hostCacheDir(), $lifespan) : 0;

		if ($deleted > 0 || $stale > 0) {
			/**
			 * Après la suppression des pages expirées : déclenche le préchargement.
			 *
			 * @param int $deleted Nombre de fichiers supprimés.
			 * @param int $stale   Nombre de pages expirées encore servies, à régénérer.
			 */
			do_action('celeris_cache_purged_expired', $deleted, $stale);
		}
	}

	/**
	 * Types de contenus affichés sur tout le site (blocs réutilisables,
	 * modèles, menus) : leur modification vide tout le cache.
	 *
	 * Complétés par le réglage « Types de contenus qui vident tout le cache »
	 * et le filtre celeris_cache_global_post_types. Les éléments sans page à
	 * eux (thèmes, constructeurs) sont traités par isSharedContentEdit().
	 *
	 * @return list<string>
	 */
	public static function globalPostTypes(): array
	{
		$types = array_merge(
			[
				'wp_block',
				'wp_template',
				'wp_template_part',
				'wp_navigation',
				'wp_global_styles',
				'nav_menu_item',
			],
			Settings::get()['purge_all_post_types']
		);

		/**
		 * Types de contenus dont la modification vide tout le cache.
		 *
		 * @param list<string> $types
		 */
		return array_values(array_unique((array) apply_filters('celeris_cache_global_post_types', $types)));
	}

	/**
	 * Accroche flush() à la fin de la requête, une seule fois.
	 */
	private static function hookShutdown(): void
	{
		if (!self::$shutdownHooked) {
			// Deux passages : tôt (avant l'envoi de la page) et tout à la fin, pour les vidages
			// demandés par d'autres fonctions de shutdown (ex. synchronisation de stock d'une boutique).
			add_action('shutdown', [self::class, 'flush'], 0);
			add_action('shutdown', [self::class, 'flush'], PHP_INT_MAX - 1);
			self::$shutdownHooked = true;
		}
	}

	/**
	 * Date le dernier vidage : une page dont la génération a commencé avant ne sera pas enregistrée.
	 */
	private static function touchMarker(): void
	{
		$marker = \Celeris\Engine\PageCache::purgeMarker(Config::cacheDir(), Config::host());

		if (\Celeris\Engine\PageCache::makeDir(Config::cacheDir())) {
			@touch($marker); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
}
