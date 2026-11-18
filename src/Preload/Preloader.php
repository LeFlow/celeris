<?php
/**
 * Préchargement du cache.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Preload;

use Celeris\Config;
use Celeris\Engine\PageCache;
use Celeris\Engine\Request;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Régénère le cache en visitant les pages comme un visiteur anonyme, pour
 * que les vrais visiteurs ne tombent jamais sur une page à générer.
 *
 * Déclenchement : après un vidage complet ou partiel du cache, après la
 * suppression des pages expirées, ou à la demande. Les pages sont traitées
 * par lots, chaque minute (WP-Cron), au rythme choisi dans les réglages.
 */
final class Preloader
{
	public const CRON_HOOK = 'celeris_preload_batch';

	private const CRON_SCHEDULE = 'celeris_minute';

	/** Option : la liste complète des URL doit être reconstruite au prochain lot. */
	private const SYNC_OPTION = 'celeris_preload_sync';

	/** Option : date de fin du dernier préchargement complet. */
	private const FINISHED_OPTION = 'celeris_preload_finished';

	/** Option servant de verrou (atomique, contrairement à un transient). */
	private const LOCK = 'celeris_preload_lock';

	/** Délai maximal d'une requête de préchargement (secondes). */
	private const REQUEST_TIMEOUT = 30;

	/** Durée maximale d'un lot lancé par WP-Cron (secondes). */
	private const CRON_BUDGET = 45.0;

	/** Pause entre deux pages, pour ménager le serveur (microsecondes). */
	private const PAUSE = 250000;

	public static function register(): void
	{
		add_filter('cron_schedules', [self::class, 'addSchedule']);
		add_action(self::CRON_HOOK, [self::class, 'runCron']);

		add_action('celeris_cache_purged_all', [self::class, 'requestFullSync']);
		add_action('celeris_cache_purged_url', [self::class, 'requeueUrl']);
		add_action('celeris_cache_purged_expired', [self::class, 'requestFullSync']);
	}

	/**
	 * Intervalle d'une minute pour WP-Cron.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function addSchedule(array $schedules): array
	{
		$schedules[self::CRON_SCHEDULE] = [
			'interval' => MINUTE_IN_SECONDS,
			'display'  => 'Celeris – every minute',
		];

		return $schedules;
	}

	public static function isEnabled(): bool
	{
		$settings = Settings::get();

		return $settings['enabled'] && $settings['preload_enabled'];
	}

	/**
	 * Demande la reconstruction complète de la file (vidage complet, expiration).
	 *
	 * La liste est construite au prochain lot, pas ici : le vidage peut
	 * avoir lieu pendant l'enregistrement d'un contenu.
	 */
	public static function requestFullSync(): void
	{
		if (!self::isEnabled()) {
			return;
		}

		update_option(self::SYNC_OPTION, 1, false);
		self::schedule();
	}

	/**
	 * Remet en file une URL dont le cache vient d'être vidé.
	 */
	public static function requeueUrl(string $url): void
	{
		if (!self::isEnabled()) {
			return;
		}

		$url = set_url_scheme($url, (string) wp_parse_url(home_url(), PHP_URL_SCHEME));

		Queue::add([$url], 1);
		self::schedule();
	}

	/**
	 * Lance un préchargement complet (bouton de l'administration).
	 */
	public static function start(): void
	{
		update_option(self::SYNC_OPTION, 1, false);
		self::schedule();
	}

	/**
	 * Arrête le préchargement en cours.
	 */
	public static function stop(): void
	{
		delete_option(self::SYNC_OPTION);
		Queue::clear();
		wp_clear_scheduled_hook(self::CRON_HOOK);
		delete_option(self::LOCK);
	}

	/**
	 * Lot lancé par WP-Cron.
	 */
	public static function runCron(): void
	{
		self::runBatch(self::CRON_BUDGET, Settings::get()['preload_rate']);
	}

	/**
	 * Traite un lot de pages.
	 *
	 * @param float $budget Durée maximale en secondes.
	 * @param int   $limit  Nombre maximal de pages.
	 * @return int Nombre de pages traitées.
	 */
	public static function runBatch(float $budget, int $limit): int
	{
		if (!self::isEnabled()) {
			self::stop();
			return 0;
		}

		// Un seul lot à la fois (WP-Cron et l'administration peuvent se croiser).
		// Durée du verrou : budget + délai maximal d'une requête + marge pour la collecte des URL.
		if (!self::acquireLock((int) ceil($budget) + self::REQUEST_TIMEOUT + 120)) {
			return 0;
		}

		$start     = microtime(true);
		$processed = 0;

		try {
			if (get_option(self::SYNC_OPTION)) {
				delete_option(self::SYNC_OPTION);
				Queue::replace(Collector::collect());
			}

			$config = Config::build();

			foreach (Queue::next($limit) as $row) {
				$remaining = $budget - (microtime(true) - $start);
				if ($remaining <= 0) {
					break;
				}

				[$status, $message, $requested] = self::warm((string) $row->url, $config, $remaining);
				Queue::mark((int) $row->id, $status, $message);
				++$processed;

				if ($requested) {
					usleep(self::PAUSE);
				}
			}
		} finally {
			delete_option(self::LOCK);
		}

		if (Queue::counts()['pending'] === 0 && !get_option(self::SYNC_OPTION)) {
			wp_clear_scheduled_hook(self::CRON_HOOK);
			update_option(self::FINISHED_OPTION, time(), false);
		}

		return $processed;
	}

	/**
	 * Prend le verrou de façon atomique : add_option() échoue si l'option
	 * existe déjà, et un verrou expiré n'est repris que par une seule requête
	 * (mise à jour conditionnelle).
	 */
	private static function acquireLock(int $ttl): bool
	{
		global $wpdb;

		$now = time();

		if (add_option(self::LOCK, (string) ($now + $ttl), '', false)) {
			return true;
		}

		$expires = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK));
		if ((int) $expires > $now) {
			return false;
		}

		// Verrou expiré (lot interrompu) : repris seulement si personne ne l'a fait entre-temps.
		$taken = $wpdb->query($wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
			(string) ($now + $ttl),
			self::LOCK,
			$expires
		));
		wp_cache_delete(self::LOCK, 'options');

		return $taken === 1;
	}

	/**
	 * Génère le cache d'une URL.
	 *
	 * @param array<string, mixed> $config
	 * @return array{0: int, 1: string, 2: bool} État, message, requête effectuée.
	 */
	private static function warm(string $url, array $config, float $remaining = self::REQUEST_TIMEOUT): array
	{
		$request = Request::forUrl($url, $config);
		if ($request === null) {
			return [Queue::SKIPPED, 'invalid-url', false];
		}

		$reason = $request->bypassReason();
		if ($reason !== null) {
			return [Queue::SKIPPED, $reason, false];
		}

		$file = $request->cacheFile((string) $config['cache_dir']);
		if ($file !== null && self::isFresh($file, (int) $config['lifespan'])) {
			return [Queue::DONE, 'already-cached', false];
		}

		$response = wp_remote_get(
			$url,
			[
				// Jamais plus long que ce qu'il reste du budget du lot (5 s minimum).
				'timeout'     => max(5, min(self::REQUEST_TIMEOUT, (int) ceil($remaining) + 5)),
				'redirection' => 0,
				'sslverify'   => false,
				'cookies'     => [],
				'user-agent'  => 'Celeris preload',
				'headers'     => ['Accept' => 'text/html'],
			]
		);

		if (is_wp_error($response)) {
			return [Queue::FAILED, $response->get_error_message(), true];
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code >= 300 && $code < 400) {
			return [Queue::FAILED, 'HTTP ' . $code . ' → ' . (string) wp_remote_retrieve_header($response, 'location'), true];
		}
		if ($code !== 200) {
			return [Queue::FAILED, 'HTTP ' . $code, true];
		}

		if ($file !== null && is_file($file)) {
			return [Queue::DONE, '', true];
		}

		$reason = (string) wp_remote_retrieve_header($response, PageCache::REASON_HEADER);

		return [Queue::FAILED, $reason !== '' ? $reason : 'not-stored', true];
	}

	private static function isFresh(string $file, int $lifespan): bool
	{
		if (!is_file($file)) {
			return false;
		}

		return $lifespan <= 0 || (int) filemtime($file) + $lifespan > time();
	}

	/**
	 * Programme le traitement par lots s'il ne l'est pas déjà.
	 */
	private static function schedule(): void
	{
		if (!wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time(), self::CRON_SCHEDULE, self::CRON_HOOK);
		}
	}

	/**
	 * État du préchargement, pour l'administration.
	 *
	 * @return array{private: bool, enabled: bool, running: bool, syncing: bool, counts: array<string, int>, percent: int, finished: int, failures: list<array{url: string, message: string}>, next_run: int}
	 */
	public static function status(): array
	{
		$counts  = Queue::counts();
		$syncing = (bool) get_option(self::SYNC_OPTION);
		$running = $syncing || $counts['pending'] > 0;
		$treated = $counts['done'] + $counts['failed'] + $counts['skipped'];

		// Accueil redirigé pour les visiteurs anonymes : site réservé aux utilisateurs connectés.
		$homeFailure = Queue::failureOf(set_url_scheme(home_url('/'), (string) wp_parse_url(home_url(), PHP_URL_SCHEME)));

		return [
			'private'  => $homeFailure !== null && str_starts_with($homeFailure, 'HTTP 3'),
			'enabled'  => self::isEnabled(),
			'running'  => $running,
			'syncing'  => $syncing,
			'counts'   => $counts,
			'percent'  => $counts['total'] > 0 ? (int) floor($treated * 100 / $counts['total']) : 0,
			'finished' => (int) get_option(self::FINISHED_OPTION, 0),
			'failures' => Queue::failures(),
			'next_run' => (int) wp_next_scheduled(self::CRON_HOOK),
		];
	}

	/**
	 * Désactivation du plugin.
	 */
	public static function deactivate(): void
	{
		self::stop();
		delete_option(self::FINISHED_OPTION);
	}
}
