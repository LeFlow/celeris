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
	/** Option mémorisant la date du dernier vidage complet. */
	public const LAST_PURGE_OPTION = 'celeris_cache_last_purge';

	private static bool $pendingAll = false;

	private static bool $pendingConfig = false;

	/** @var array<string, true> */
	private static array $pendingUrls = [];

	private static bool $shutdownHooked = false;

	/**
	 * Programme le vidage complet du cache.
	 *
	 * @param bool $rebuildConfig Réécrire aussi la configuration du drop-in
	 *                            (pages WooCommerce, permaliens… ont pu changer).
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
		if ($type === null || !$type->public) {
			return;
		}

		self::queueUrls(Urls::forPost($post));
	}

	/**
	 * Exécute les vidages programmés (action shutdown).
	 */
	public static function flush(): void
	{
		if (self::$pendingConfig) {
			Config::write();
		}

		if (self::$pendingAll) {
			self::purgeAll();
		} elseif (self::$pendingUrls !== []) {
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
	}

	/**
	 * Vide immédiatement tout le cache du site.
	 */
	public static function purgeAll(): void
	{
		update_option(self::LAST_PURGE_OPTION, time(), false);
		self::touchMarker();

		$dir = Config::hostCacheDir();

		if (is_dir($dir)) {
			// Renommage d'abord : le cache disparaît d'un coup, puis on supprime tranquillement.
			$trash = Config::cacheDir() . '.trash-' . Config::host() . '-' . bin2hex(random_bytes(4));
			if (rename(rtrim($dir, '/'), $trash)) {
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
	 * Supprime les pages expirées (tâche planifiée horaire).
	 *
	 * Nécessaire quand nginx sert les fichiers directement : il ne connaît
	 * pas la durée de vie configurée.
	 */
	public static function purgeExpired(): void
	{
		$lifespan = Settings::get()['lifespan_hours'] * HOUR_IN_SECONDS;

		$deleted = Filesystem::deleteOlderThan(Config::hostCacheDir(), $lifespan);

		// Restes d'un vidage complet interrompu.
		foreach (glob(Config::cacheDir() . '.trash-*', GLOB_ONLYDIR) ?: [] as $trash) {
			Filesystem::deleteTree($trash);
		}

		if ($deleted > 0) {
			/**
			 * Après la suppression des pages expirées : déclenche le préchargement.
			 *
			 * @param int $deleted Nombre de fichiers supprimés.
			 */
			do_action('celeris_cache_purged_expired', $deleted);
		}
	}

	/**
	 * Types de contenus affichés sur tout le site (blocs réutilisables,
	 * modèles, menus) : leur modification vide tout le cache.
	 *
	 * Complétés par les modules de compatibilité (thèmes, constructeurs)
	 * et par le réglage « Types de contenus qui vident tout le cache ».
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
			// demandés par d'autres fonctions de shutdown (ex. synchronisation de stock WooCommerce).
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

		if (wp_mkdir_p(Config::cacheDir())) {
			@touch($marker); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
}
