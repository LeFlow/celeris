<?php
/**
 * Préchargement du cache.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Preload;

use Celeris\Alternates;
use Celeris\Config;
use Celeris\Engine\PageCache;
use Celeris\Engine\Request;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Régénère le cache en visitant les pages comme un visiteur anonyme, pour
 * que les vrais visiteurs ne tombent jamais sur une page à générer.
 *
 * Déclenchement : à la demande (bouton « Précharger maintenant ») et, si le
 * réglage « Relancer automatiquement » est actif, après chaque vidage :
 * tout le site après un vidage complet ou la suppression des pages expirées,
 * seulement les pages vidées après la modification d'un contenu.
 *
 * Exécution : les lots s'enchaînent seuls. À la fin d'un lot, s'il reste des
 * pages, le site s'appelle lui-même (requête non bloquante, protégée par une
 * clé) pour lancer le suivant : le préchargement ne dépend ni des visites
 * (une page servie depuis le cache ne charge pas WordPress, donc pas WP-Cron)
 * ni de l'écran d'administration. WP-Cron (chaque minute) et l'écran ouvert
 * servent de relais si ces appels sont bloqués par le serveur.
 *
 * Vitesse : le réglage « pages par minute » est un plafond. Celeris mesure
 * le temps de génération des pages (moyenne glissante) et ralentit quand le
 * serveur peine : 55 - 5 × durée moyenne en secondes, entre 5 et le plafond
 * (même règle que WP Rocket). Pour tenir la vitesse quand une page met plus
 * longtemps que l'intervalle entre deux pages, jusqu'à 3 pages sont générées
 * en même temps (requêtes parallèles, chacune attendue jusqu'à sa fin).
 */
final class Preloader
{
	public const CRON_HOOK = 'celeris_preload_batch';

	private const CRON_SCHEDULE = 'celeris_minute';

	/** Option : la liste complète des URL doit être reconstruite au prochain lot. */
	private const SYNC_OPTION = 'celeris_preload_sync';

	/** Option : date de fin du dernier préchargement complet. */
	private const FINISHED_OPTION = 'celeris_preload_finished';

	/** Option : un préchargement complet est en cours (sa fin met à jour la date ci-dessus). */
	private const FULL_OPTION = 'celeris_preload_full';

	/** Option servant de verrou (atomique, contrairement à un transient). */
	private const LOCK = 'celeris_preload_lock';

	/** Option : clé secrète de la route qui lance un lot (appel du site à lui-même). */
	private const KEY_OPTION = 'celeris_preload_key';

	/** Option : date du dernier appel du site à lui-même. */
	private const KICK_OPTION = 'celeris_preload_kick';

	/** Option : date du dernier signe de vie d'un lot (début ou fin). */
	private const BEAT_OPTION = 'celeris_preload_beat';

	/** Option : date à laquelle l'écran a dû faire avancer le préchargement lui-même. */
	private const STALLED_OPTION = 'celeris_preload_stalled';

	/** Délai maximal d'une requête de préchargement (secondes). */
	private const REQUEST_TIMEOUT = 30;

	/** Durée maximale d'un lot, avant de passer la main au suivant (secondes). */
	private const BATCH_BUDGET = 50.0;

	/** Sans signe de vie depuis ce délai, les lots ne s'enchaînent plus (secondes). */
	private const STALL_DELAY = 90;

	/** Après un blocage constaté, l'écran fait avancer le préchargement pendant ce délai (secondes). */
	private const STALLED_MEMORY = 600;

	/**
	 * Raisons de non-enregistrement voulues par le site (et non des anomalies) :
	 * la page est comptée parmi les exclues, avec sa raison.
	 */
	private const DELIBERATE_REASONS = ['donotcachepage', 'no-store', 'form-cookie', 'redirect', 'content-type', 'noindex', 'vary-language', 'language-mismatch', 'is_search', 'is_feed', 'is_preview', 'feed', 'excluded-uri', 'query-string', 'excluded-area', 'excluded-file'];

	/** Pause minimale entre deux pages, pour ménager le serveur (secondes). */
	private const MIN_PAUSE = 0.25;

	/** Option : durée moyenne de génération d'une page (secondes, moyenne glissante). */
	private const DURATION_OPTION = 'celeris_preload_duration';

	/** Nombre maximal de pages générées en même temps. */
	private const MAX_PARALLEL = 3;

	/** Vitesse minimale quand le serveur est lent (pages par minute). */
	private const MIN_RATE = 5;

	/**
	 * Au-delà de cette durée de génération (secondes), le serveur est jugé lent :
	 * une seule page à la fois, pour laisser ses ressources aux visiteurs.
	 */
	private const SLOW_DURATION = 2.0;

	/**
	 * Repos après chaque groupe de pages, en part de sa durée : le préchargement
	 * n'occupe le serveur qu'une partie du temps, et ralentit de lui-même quand
	 * les pages mettent plus de temps à être générées.
	 */
	private const REST_RATIO = 0.5;

	/**
	 * Groupe bien plus lent que d'habitude (ce multiple de la durée moyenne) :
	 * le serveur est occupé, par des visiteurs ou une autre tâche ; le repos est
	 * alors égal à la durée du groupe.
	 */
	private const BUSY_FACTOR = 2.0;

	public static function register(): void
	{
		add_filter('cron_schedules', [self::class, 'addSchedule']);
		add_action(self::CRON_HOOK, [self::class, 'runCron']);
		add_action('rest_api_init', [self::class, 'registerRoute']);

		add_action('celeris_cache_purged_all', [self::class, 'onPurgedAll']);
		add_action('celeris_cache_purged_expired', [self::class, 'onPurgedExpired'], 10, 2);
		add_action('celeris_cache_purged_url', [self::class, 'onPurgedUrl']);
		add_action('celeris_cache_purged_tree', [self::class, 'onPurgedTree']);
	}

	/**
	 * Intervalle d'une minute pour WP-Cron.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function addSchedule(mixed $schedules): array
	{
		$schedules = is_array($schedules) ? $schedules : [];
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
	 * Préchargement relancé automatiquement après les vidages.
	 */
	public static function isAutomatic(): bool
	{
		return self::isEnabled() && (bool) Settings::get()['preload_auto'];
	}

	/**
	 * Lance un préchargement complet (bouton de l'administration, vidage complet).
	 * La liste est construite au premier lot : toutes les pages sont redemandées,
	 * mais celles déjà en cache et encore valables sont passées sans requête.
	 */
	public static function start(): void
	{
		update_option(self::SYNC_OPTION, 1, false);
		update_option(self::FULL_OPTION, 1, false);
		self::schedule();
		self::kickAtShutdown();
	}

	/**
	 * Vidage complet ou pages expirées supprimées : tout le site est préchargé.
	 */
	public static function onPurgedAll(): void
	{
		if (self::isAutomatic()) {
			self::start();
		}
	}

	/**
	 * Pages expirées : supprimées, tout le site est repris ; seulement gardées
	 * (servies en attendant leur régénération), le préchargement n'est lancé
	 * que s'il ne tourne pas déjà (il les régénérera en passant).
	 */
	public static function onPurgedExpired(int $deleted = 0, int $stale = 0): void
	{
		if ($deleted > 0 || !self::hasWork()) {
			self::onPurgedAll();
		}
	}

	/**
	 * Page vidée (contenu modifié) : seule cette page est régénérée.
	 * L'accueil passe en premier.
	 */
	public static function onPurgedUrl(string $url): void
	{
		if (!self::isAutomatic()) {
			return;
		}

		$scheme = (string) wp_parse_url(home_url(), PHP_URL_SCHEME);
		$url    = set_url_scheme($url, $scheme);
		$home   = set_url_scheme(home_url('/'), $scheme);

		Queue::add([$url], untrailingslashit($url) === untrailingslashit($home) ? 1 : 2);
		self::schedule();
		self::kickAtShutdown();
	}

	/**
	 * Adresse vidée avec toutes les pages placées sous elle (ex. une langue) :
	 * ces pages, déjà connues de la file, sont régénérées, l'adresse elle-même en premier.
	 */
	public static function onPurgedTree(string $url): void
	{
		if (!self::isAutomatic()) {
			return;
		}

		$url = set_url_scheme($url, (string) wp_parse_url(home_url(), PHP_URL_SCHEME));

		Queue::requeuePrefix(trailingslashit($url), 5);
		Queue::add([$url], 2);
		self::schedule();
		self::kickAtShutdown();
	}

	/**
	 * Arrête le préchargement en cours.
	 */
	public static function stop(): void
	{
		delete_option(self::SYNC_OPTION);
		delete_option(self::FULL_OPTION);
		Queue::clear();
		wp_clear_scheduled_hook(self::CRON_HOOK);
		// Verrou gardé : un lot en cours s'arrête de lui-même (file vide) et le libère ; effacé ici,
		// un nouveau lot pourrait démarrer pendant qu'il tourne encore. Un verrou expiré est repris.
	}

	/**
	 * Lot lancé par WP-Cron (relais si les appels du site à lui-même sont bloqués).
	 */
	public static function runCron(): void
	{
		self::runBatch(self::budget());
	}

	/**
	 * Fait avancer le préchargement pendant que l'écran est ouvert : relance la
	 * chaîne de lots si elle s'est arrêtée, ou traite les pages directement
	 * quand le serveur bloque les appels du site à lui-même.
	 *
	 * @param int $limit Nombre maximal de pages traitées directement.
	 */
	public static function tick(int $limit): void
	{
		if (!self::isEnabled() || !self::hasWork()) {
			return;
		}

		if (self::isStalled() || (int) get_option(self::STALLED_OPTION, 0) > time() - self::STALLED_MEMORY) {
			update_option(self::STALLED_OPTION, time(), false);
			self::runBatch(8.0, $limit);
			return;
		}

		self::kick();
	}

	/**
	 * Traite un lot de pages, puis lance le suivant s'il en reste.
	 *
	 * @param float $budget Durée maximale en secondes.
	 * @param int   $limit  Nombre maximal de pages demandées (0 : seulement la durée et la vitesse).
	 * @return int Nombre de pages traitées.
	 */
	public static function runBatch(float $budget, int $limit = 0): int
	{
		if (!self::isEnabled()) {
			self::stop();
			return 0;
		}

		// Un seul lot à la fois (chaîne de lots, WP-Cron et l'administration peuvent se croiser).
		// Durée du verrou : budget + délai maximal d'une requête + marge pour la collecte des URL.
		if (!self::acquireLock((int) ceil($budget) + self::REQUEST_TIMEOUT + 120)) {
			return 0;
		}

		update_option(self::BEAT_OPTION, time(), false);

		if (function_exists('set_time_limit')) {
			@set_time_limit((int) ceil($budget) + self::REQUEST_TIMEOUT + 30); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$start     = microtime(true);
		$processed = 0;
		$requested = 0;

		try {
			if (get_option(self::SYNC_OPTION)) {
				delete_option(self::SYNC_OPTION);
				Queue::replace(Collector::collect());
			}

			$config   = Config::build();
			$variants = empty($config['mobile_separate']) ? [false] : [false, true];
			self::waitAfterPurge();

			while ($limit === 0 || $requested < $limit) {
				// Petits paquets : un arrêt ou un nouveau vidage est pris en compte rapidement.
				$rows = Queue::next(10);
				if ($rows === []) {
					break;
				}

				while ($rows !== []) {
					if (microtime(true) - $start >= $budget || ($limit > 0 && $requested >= $limit)) {
						break 2;
					}

					$interval = MINUTE_IN_SECONDS / self::currentRate();
					$size     = self::parallel($interval);
					if ($limit > 0) {
						$size = min($size, $limit - $requested);
					}

					// Pages déjà en cache ou exclues : traitées sans requête, elles ne comptent pas.
					// Avec la version mobile séparée, chaque adresse est générée pour un ordinateur et pour un mobile.
					$group   = [];
					$known   = [];
					$pending = [];
					$cached  = [];
					while ($rows !== [] && count($group) < $size) {
						$row     = array_shift($rows);
						$id      = (int) $row->id;
						$entries = [];

						foreach ($variants as $mobile) {
							$prepared = self::prepare((string) $row->url, $config, $mobile);
							if (isset($prepared['result'])) {
								$known[$id][] = $prepared['result'];
							} else {
								$entries[] = ['row' => $row, 'mobile' => $mobile] + $prepared;
							}
						}

						if ($entries === []) {
							$result = self::combine($known[$id]);
							Queue::mark($id, ...$result);
							++$processed;
							if ($result[0] === Queue::DONE) {
								$cached[] = (string) $row->url;
							}
							continue;
						}

						$pending[$id] = $row;
						array_push($group, ...$entries);
					}

					if ($group === []) {
						self::discoverAlternates($cached);
						continue;
					}

					// Délai complet pour chaque page, même en fin de lot (le verrou couvre ce dépassement) :
					// une page lente ne doit pas être comptée en échec parce que le lot se termine.
					$average = (float) get_option(self::DURATION_OPTION, 0);
					$began   = microtime(true);
					$results = self::send($group, $config);
					$elapsed = microtime(true) - $began;

					foreach ($group as $index => $item) {
						$known[(int) $item['row']->id][] = $results[$index];
						++$requested;
					}

					foreach ($pending as $id => $row) {
						$result = self::combine($known[$id]);
						Queue::mark($id, ...$result);
						++$processed;
						if ($result[0] === Queue::DONE) {
							$cached[] = (string) $row->url;
						}
					}

					self::discoverAlternates($cached);

					self::recordDuration($elapsed);

					// Pause jusqu'au créneau suivant, même en fin de lot : le lot suivant
					// démarre aussitôt, la vitesse reste donc respectée d'un lot à l'autre.
					// Au moins un temps de repos proportionnel à la durée du groupe.
					usleep((int) round(self::pause(count($group), $interval, $elapsed, $average) * 1000000));
				}
			}
		} finally {
			delete_option(self::LOCK);
		}

		update_option(self::BEAT_OPTION, time(), false);

		if (!self::hasWork()) {
			wp_clear_scheduled_hook(self::CRON_HOOK);

			wp_cache_delete(self::FULL_OPTION, 'options');
			if (get_option(self::FULL_OPTION)) {
				delete_option(self::FULL_OPTION);
				update_option(self::FINISHED_OPTION, time(), false);
			}
		} else {
			self::kick(true);
		}

		return $processed;
	}

	/**
	 * Traductions des pages en cache traitées par le lot (générées ou déjà
	 * présentes ; liens hreflang de leur copie) : ajoutées à la file si elles
	 * n'y sont pas encore. Une adresse déjà connue n'est jamais remise en
	 * attente : pas de boucle entre les langues.
	 *
	 * @param list<string> $urls
	 */
	private static function discoverAlternates(array $urls): void
	{
		$found = [];

		foreach ($urls as $url) {
			array_push($found, ...Alternates::ofCachedUrl($url));
		}

		if ($found !== []) {
			Queue::addMissing($found, 5);
		}
	}

	/**
	 * Des pages attendent, ou la liste complète doit être reconstruite.
	 */
	public static function hasWork(): bool
	{
		// Lecture fraîche : un vidage complet a pu être demandé par une autre requête pendant le lot
		// (cette requête n'a pas relancé de lot, puisque celui-ci tenait le verrou).
		wp_cache_delete(self::SYNC_OPTION, 'options');

		return (bool) get_option(self::SYNC_OPTION) || Queue::hasPending();
	}

	/**
	 * Lance un lot dans une requête séparée, sans attendre sa fin.
	 *
	 * @param bool $force Ignorer l'intervalle minimal entre deux appels (fin d'un lot).
	 */
	public static function kick(bool $force = false): void
	{
		if (!self::isEnabled() || self::isLocked() || !self::hasWork()) {
			return;
		}

		$now = time();
		if (!$force && (int) get_option(self::KICK_OPTION, 0) > $now - 20) {
			return;
		}
		update_option(self::KICK_OPTION, $now, false);

		// Clé envoyée seulement au site lui-même (adresse de l'API filtrable) : sinon, la tâche planifiée suffit.
		$url = rest_url('celeris/v1/preload/run');
		if (!\Celeris\Urls::isOwnUrl($url, true)) {
			return;
		}

		// Certificat du site non vérifiable depuis le serveur (autosigné, chaîne incomplète) : la clé
		// partirait sans contrôle du destinataire (interception possible sur le chemin réseau du site
		// vers lui-même). Jamais envoyée dans ce cas : la tâche planifiée et l'écran prennent le relais.
		if (!\Celeris\Urls::verifyLocalSsl()) {
			return;
		}

		wp_remote_post(
			$url,
			[
				'blocking'    => false,
				'timeout'     => 0.01,
				// Jamais suivie : la clé ne part que vers l'adresse contrôlée ci-dessus.
				'redirection' => 0,
				/** Filtre de WordPress : vérification du certificat pour les requêtes vers le site lui-même. */
				'sslverify'  => \Celeris\Urls::verifyLocalSsl(),
				'cookies'    => [],
				'user-agent' => Request::DESKTOP_USER_AGENT,
				'body'       => ['key' => self::key()],
			]
		);
	}

	/**
	 * Lance un lot en fin de requête (après les vidages, une seule fois).
	 */
	private static function kickAtShutdown(): void
	{
		if (!has_action('shutdown', [self::class, 'kickNow'])) {
			add_action('shutdown', [self::class, 'kickNow'], PHP_INT_MAX);
		}
	}

	public static function kickNow(): void
	{
		self::kick(true);
	}

	/**
	 * Route appelée par le site lui-même pour lancer un lot.
	 */
	public static function registerRoute(): void
	{
		register_rest_route(
			'celeris/v1',
			'/preload/run',
			[
				'methods'             => 'POST',
				'callback'            => [self::class, 'runFromRequest'],
				'permission_callback' => [self::class, 'checkKey'],
				// Absente de la liste publique /wp-json/ : ne révèle pas l'extension.
				'show_in_index'       => false,
			]
		);
	}

	public static function checkKey(\WP_REST_Request $request): bool
	{
		// Corps de la demande seulement : jamais dans l'adresse, qui finit dans les journaux du serveur.
		$key = $request->get_body_params()['key'] ?? null;

		return is_string($key) && $key !== '' && hash_equals(self::key(), $key);
	}

	public static function runFromRequest(): \WP_REST_Response
	{
		// L'appelant n'attend pas la réponse : le lot continue après sa déconnexion.
		ignore_user_abort(true);

		// Les appels du site à lui-même fonctionnent : l'écran n'a plus à prendre le relais.
		delete_option(self::STALLED_OPTION);

		self::runBatch(self::budget());

		return new \WP_REST_Response(null, 204);
	}

	/**
	 * Nouvelle clé au prochain usage, sauf pendant un lot (sa requête porte l'ancienne clé). Un
	 * verrou échu (lot interrompu par une erreur fatale) ne bloque pas la rotation.
	 */
	public static function rotateKey(): bool
	{
		if (self::isLocked()) {
			return false;
		}

		delete_option(self::KEY_OPTION);

		return true;
	}

	/**
	 * Clé de la route de lancement, créée au premier besoin.
	 */
	private static function key(): string
	{
		$key = (string) get_option(self::KEY_OPTION, '');

		if ($key === '') {
			$key = wp_generate_password(32, false);
			update_option(self::KEY_OPTION, $key, false);
		}

		return $key;
	}

	/**
	 * Durée d'un lot, réduite si le serveur limite la durée d'exécution.
	 */
	private static function budget(): float
	{
		$max = (int) ini_get('max_execution_time');

		return $max > 0 ? max(10.0, min(self::BATCH_BUDGET, $max - 10.0)) : self::BATCH_BUDGET;
	}

	/**
	 * Un vidage vient d'avoir lieu (même seconde) : une page générée tout de
	 * suite serait écartée par précaution. Courte attente avant le premier lot.
	 */
	private static function waitAfterPurge(): void
	{
		$marker = PageCache::purgeMarker(Config::cacheDir(), Config::host());
		clearstatcache(true, $marker);

		if (is_file($marker)) {
			$wait = (int) filemtime($marker) + 2 - time();
			if ($wait > 0) {
				sleep(min($wait, 2));
			}
		}
	}

	/**
	 * Un lot est en cours (verrou valable).
	 */
	private static function isLocked(): bool
	{
		global $wpdb;

		$expires = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK));

		return $expires !== null && (int) $expires > time();
	}

	/**
	 * Des pages attendent mais plus aucun lot ne tourne ni n'a été lancé récemment.
	 */
	private static function isStalled(): bool
	{
		$last = max((int) get_option(self::BEAT_OPTION, 0), (int) get_option(self::KICK_OPTION, 0));

		return !self::isLocked() && $last < time() - self::STALL_DELAY;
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
	 * Prépare la génération d'une URL : résultat immédiat (page exclue ou déjà
	 * en cache), ou informations nécessaires à la requête.
	 *
	 * @param array<string, mixed> $config
	 * @return array{result: array{0: int, 1: string}}|array{url: string, file: ?string, host: string}
	 */
	private static function prepare(string $url, array $config, bool $mobile = false): array
	{
		// Contrôle unique avant toute visite, quelle que soit l'origine de l'adresse (plan du site,
		// vidage, « Toujours vider ces URL », liens de traduction, filtre) : jamais un autre port.
		if (!\Celeris\Urls::isOwnUrl($url)) {
			return ['result' => [Queue::SKIPPED, 'invalid-url']];
		}

		// Schéma de l'adresse du site : la clé interne n'est jamais envoyée en clair vers un site en https.
		$url = set_url_scheme($url, (string) wp_parse_url(home_url(), PHP_URL_SCHEME));

		$request = Request::forUrl($url, $config, $mobile);
		if ($request === null) {
			return ['result' => [Queue::SKIPPED, 'invalid-url']];
		}

		$reason = $request->bypassReason();
		if ($reason !== null) {
			return ['result' => [Queue::SKIPPED, $reason]];
		}

		$file = $request->cacheFile((string) $config['cache_dir']);
		if ($file !== null && self::isFresh($file, (int) $config['lifespan'])) {
			return ['result' => [Queue::DONE, 'already-cached']];
		}

		return ['url' => $url, 'file' => $file, 'host' => $request->host()];
	}

	/**
	 * Résultat d'une adresse à partir de ceux de ses versions (ordinateur, puis mobile) :
	 * à reprendre si l'une l'est, sinon celui de la version ordinateur si elle n'est pas
	 * en cache, sinon celui de la version mobile.
	 *
	 * @param list<array{0: int, 1: string}> $results
	 * @return array{0: int, 1: string}
	 */
	private static function combine(array $results): array
	{
		foreach ($results as $result) {
			if ($result[0] === Queue::PENDING) {
				return $result;
			}
		}

		foreach ($results as $result) {
			if ($result[0] !== Queue::DONE) {
				return $result;
			}
		}

		return $results[0];
	}

	/**
	 * Demande les pages d'un groupe (en parallèle s'il y en a plusieurs) et
	 * interprète les réponses, dans l'ordre du groupe.
	 *
	 * @param list<array{url: string, file: ?string, host: string}> $group
	 * @param array<string, mixed>                                  $config
	 * @return list<array{0: int, 1: string}>
	 */
	private static function send(array $group, array $config): array
	{
		$requestedAt = time();
		$responses   = count($group) > 1 ? self::fetchParallel($group) : null;

		$results = [];
		foreach ($group as $index => $item) {
			$response  = $responses[$index] ?? self::fetch($item['url'], !empty($item['mobile']));
			$results[] = self::interpret($response, $item, $config, $requestedAt);
		}

		return $results;
	}

	/**
	 * Une page : requête attendue jusqu'à sa fin.
	 *
	 * @return array{code: int, location: string, reason: string, error: string}
	 */
	private static function fetch(string $url, bool $mobile = false): array
	{
		$response = wp_remote_get(
			$url,
			[
				'timeout'     => self::REQUEST_TIMEOUT,
				'redirection' => 0,
				'sslverify'   => \Celeris\Urls::verifyLocalSsl(),
				'cookies'     => [],
				'user-agent'  => $mobile ? Request::MOBILE_USER_AGENT : Request::DESKTOP_USER_AGENT,
				'headers'     => ['Accept' => 'text/html', 'X-Celeris-Preload' => \Celeris\Config::internalKey()],
			]
		);

		if (is_wp_error($response)) {
			return ['code' => 0, 'location' => '', 'reason' => '', 'error' => $response->get_error_message()];
		}

		return [
			'code'     => (int) wp_remote_retrieve_response_code($response),
			'location' => (string) wp_remote_retrieve_header($response, 'location'),
			'reason'   => (string) wp_remote_retrieve_header($response, PageCache::REASON_HEADER),
			'error'    => '',
		];
	}

	/**
	 * Plusieurs pages en même temps (bibliothèque Requests de WordPress).
	 * null si elle n'est pas disponible : les pages sont alors demandées une à une.
	 *
	 * @param list<array{url: string, mobile?: bool}> $items
	 * @return list<array{code: int, location: string, reason: string, error: string}>|null
	 */
	private static function fetchParallel(array $items): ?array
	{
		$class = self::requestsClass();
		if ($class === null) {
			return null;
		}

		// Mêmes options que WordPress pour une requête vers le site lui-même ; certificat vérifié
		// comme pour une requête simple (Urls::verifyLocalSsl()), avec les autorités de WordPress.
		$verify  = \Celeris\Urls::verifyLocalSsl();
		$options = [
			'timeout'          => self::REQUEST_TIMEOUT,
			'connect_timeout'  => 10,
			'useragent'        => Request::DESKTOP_USER_AGENT,
			'follow_redirects' => false,
			'redirects'        => 0,
			'verify'           => $verify && is_file(ABSPATH . WPINC . '/certificates/ca-bundle.crt') ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : $verify,
			'verifyname'       => $verify,
		];

		// En mode multiple, cURL n'applique pas « verify » aux sous-requêtes (seulement à une requête
		// simple), ni le fichier des autorités : vérification réglée directement sur chaque sous-requête.
		$hooksClass = $class === 'Requests' ? 'Requests_Hooks' : 'WpOrg\Requests\Hooks';
		if (!class_exists($hooksClass)) {
			return null;
		}
		$bundle = is_string($options['verify']) ? $options['verify'] : '';
		$hooks  = new $hooksClass();
		$hooks->register(
			'curl.before_multi_add',
			static function (&$handle) use ($verify, $bundle): void {
				curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, $verify);
				curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0);
				if ($verify && $bundle !== '') {
					curl_setopt($handle, CURLOPT_CAINFO, $bundle);
				}
			}
		);
		$options['hooks'] = $hooks;

		$requests = [];
		foreach ($items as $item) {
			$requests[] = ['url' => $item['url'], 'type' => 'GET', 'headers' => ['Accept' => 'text/html', 'X-Celeris-Preload' => \Celeris\Config::internalKey()], 'data' => [], 'options' => ['useragent' => empty($item['mobile']) ? Request::DESKTOP_USER_AGENT : Request::MOBILE_USER_AGENT] + $options];
		}

		try {
			$responses = $class::request_multiple($requests, $options);
		} catch (\Throwable $error) {
			return null;
		}

		$results = [];
		foreach (array_keys($items) as $index) {
			$response = $responses[$index] ?? null;

			if (!is_object($response) || !isset($response->status_code)) {
				$results[] = ['code' => 0, 'location' => '', 'reason' => '', 'error' => $response instanceof \Throwable ? $response->getMessage() : 'error'];
				continue;
			}

			$headers   = $response->headers;
			$results[] = [
				'code'     => (int) $response->status_code,
				'location' => (string) ($headers['location'] ?? ''),
				'reason'   => (string) ($headers[PageCache::REASON_HEADER] ?? ''),
				'error'    => '',
			];
		}

		return $results;
	}

	/**
	 * Classe Requests de WordPress (6.2 et plus : espace de noms WpOrg), ou null.
	 */
	private static function requestsClass(): ?string
	{
		if (!class_exists('WpOrg\Requests\Requests') && !class_exists('Requests')) {
			require_once ABSPATH . WPINC . '/class-wp-http.php';
		}

		foreach (['WpOrg\Requests\Requests', 'Requests'] as $class) {
			if (class_exists($class) && method_exists($class, 'request_multiple')) {
				return $class;
			}
		}

		return null;
	}

	/**
	 * Résultat d'une page à partir de la réponse.
	 *
	 * @param array{code: int, location: string, reason: string, error: string} $response
	 * @param array{url: string, file: ?string, host: string}                   $item
	 * @param array<string, mixed>                                              $config
	 * @return array{0: int, 1: string}
	 */
	private static function interpret(array $response, array $item, array $config, int $requestedAt): array
	{
		if ($response['error'] !== '') {
			return [Queue::FAILED, $response['error']];
		}

		$code = $response['code'];
		// Une redirection n'est jamais mise en cache : page exclue, pas en échec (raison affichée).
		if ($code >= 300 && $code < 400) {
			return [Queue::SKIPPED, 'HTTP ' . $code . ' → ' . $response['location']];
		}
		if ($code !== 200) {
			return [Queue::FAILED, 'HTTP ' . $code];
		}

		// Page enregistrée sous sa forme normale ou « .noindex.html.php » (en-tête X-Robots-Tag).
		$file = $item['file'];
		if ($file !== null) {
			clearstatcache();
			if (PageCache::storedFile($file) !== null) {
				return [Queue::DONE, ''];
			}
		}

		// Cache vidé pendant la génération : la page a été écartée volontairement (peut-être déjà
		// périmée). Ce n'est pas un échec : elle reste en attente et sera reprise au lot suivant.
		$marker = PageCache::purgeMarker((string) $config['cache_dir'], $item['host']);
		clearstatcache(true, $marker);
		if (is_file($marker) && (int) filemtime($marker) >= $requestedAt) {
			return [Queue::PENDING, 'purged-during-generation'];
		}

		if ($response['reason'] === '') {
			return [Queue::FAILED, 'not-stored'];
		}

		// Exclusion voulue (par le site, une extension ou une règle) : page exclue, pas en échec.
		return [in_array($response['reason'], self::DELIBERATE_REASONS, true) ? Queue::SKIPPED : Queue::FAILED, $response['reason']];
	}

	/**
	 * Vitesse actuelle (pages par minute) : le plafond réglé, réduit quand
	 * les pages mettent du temps à être générées.
	 */
	public static function currentRate(): int
	{
		$max      = max(1, (int) Settings::get()['preload_rate']);
		$duration = (float) get_option(self::DURATION_OPTION, 0);

		if ($duration <= 0) {
			return $max;
		}

		return max(min(self::MIN_RATE, $max), min($max, (int) round(55 - 5 * $duration)));
	}

	/**
	 * Pause après un groupe de pages (secondes) : jusqu'au créneau suivant de la
	 * vitesse réglée, et au moins un repos proportionnel à la durée du groupe,
	 * plus long si le groupe a été bien plus lent que d'habitude (serveur occupé).
	 *
	 * @param float $average Durée moyenne d'un groupe avant celui-ci (0 : inconnue).
	 */
	public static function pause(int $count, float $interval, float $elapsed, float $average): float
	{
		$busy = $average > 0 && $elapsed > self::BUSY_FACTOR * $average;
		$rest = $elapsed * ($busy ? 1.0 : self::REST_RATIO);

		return max(self::MIN_PAUSE, $count * $interval - $elapsed, $rest);
	}

	/**
	 * Pages à générer en même temps pour tenir la vitesse : une seule si une page
	 * est générée plus vite que l'intervalle entre deux pages, ou si le serveur
	 * est lent (des pages en parallèle le chargeraient encore plus).
	 */
	public static function parallel(float $interval): int
	{
		$duration = (float) get_option(self::DURATION_OPTION, 0);

		if ($duration <= 0 || $interval <= 0 || $duration > self::SLOW_DURATION) {
			return 1;
		}

		return max(1, min(self::MAX_PARALLEL, (int) ceil($duration / $interval)));
	}

	/**
	 * Met à jour la durée moyenne de génération (moyenne glissante, 30 % de poids à la dernière mesure).
	 */
	private static function recordDuration(float $seconds): void
	{
		$average = (float) get_option(self::DURATION_OPTION, 0);
		$average = $average <= 0 ? $seconds : $average * 0.7 + $seconds * 0.3;

		update_option(self::DURATION_OPTION, (string) round($average, 3), false);
	}

	private static function isFresh(string $file, int $lifespan): bool
	{
		$file = PageCache::storedFile($file);
		if ($file === null) {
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
		$homeFailure = Queue::messageOf(set_url_scheme(home_url('/'), (string) wp_parse_url(home_url(), PHP_URL_SCHEME)));

		return [
			'speed'     => self::currentRate(),
			'private'   => $homeFailure !== null && str_starts_with($homeFailure, 'HTTP 3'),
			'enabled'   => self::isEnabled(),
			'automatic' => self::isAutomatic(),
			// Le serveur bloque les appels du site à lui-même : le préchargement n'avance qu'écran ouvert ou par WP-Cron.
			'stalled'   => $running && (int) get_option(self::STALLED_OPTION, 0) > time() - self::STALLED_MEMORY,
			'running'   => $running,
			'syncing'  => $syncing,
			'counts'   => $counts,
			'percent'  => $counts['total'] > 0 ? (int) floor($treated * 100 / $counts['total']) : 0,
			'finished' => (int) get_option(self::FINISHED_OPTION, 0),
			'failures' => Queue::failures(),
			'excluded' => Queue::listByStatus(Queue::SKIPPED),
			'next_run' => (int) wp_next_scheduled(self::CRON_HOOK),
		];
	}

	/**
	 * Désactivation du plugin.
	 */
	public static function deactivate(): void
	{
		self::stop();

		foreach ([self::FINISHED_OPTION, self::KEY_OPTION, self::KICK_OPTION, self::BEAT_OPTION, self::STALLED_OPTION, self::DURATION_OPTION] as $option) {
			delete_option($option);
		}
	}
}
