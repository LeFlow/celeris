<?php
/**
 * API REST de l'interface d'administration.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\Lifecycle;
use Celeris\Maintenance\DatabaseCleaner;
use Celeris\Optimizer\GoogleFonts;
use Celeris\Optimizer\Styles;
use Celeris\Preload\Preloader;
use Celeris\Preload\Queue;
use Celeris\Purger;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Routes celeris/v1, réservées aux administrateurs.
 */
final class RestController
{
	public const NAMESPACE = 'celeris/v1';

	public static function register(): void
	{
		add_action('rest_api_init', [self::class, 'routes']);
	}

	public static function routes(): void
	{
		$routes = [
			'/status'         => ['GET', 'status'],
			'/settings'       => ['POST', 'saveSettings'],
			'/settings/reset' => ['POST', 'resetSettings'],
			'/settings/export' => ['GET', 'exportSettings'],
			'/settings/import' => ['POST', 'importSettings'],
			'/settings/import-rocket' => ['POST', 'importRocket'],
			'/browser-cache'  => ['GET', 'browserCache'],
			'/browser-cache/check' => ['POST', 'browserCacheCheck'],
			'/nginx/check'    => ['POST', 'nginxCheck'],
			'/vitals'         => ['GET', 'vitals'],
			'/vitals/clear'   => ['POST', 'clearVitals'],
			'/purge'          => ['POST', 'purge'],
			'/pages'          => ['GET', 'pages'],
			'/diagnose'       => ['POST', 'diagnose'],
			'/environment'    => ['GET', 'environment'],
			'/repair'         => ['POST', 'repair'],
			'/fonts'          => ['GET', 'fonts'],
			'/fonts/clear'    => ['POST', 'clearFonts'],
			'/database'       => ['GET', 'database'],
			'/database/clean' => ['POST', 'cleanDatabase'],
			'/assets'         => ['GET', 'assets'],
			'/assets/clear'   => ['POST', 'clearAssets'],
			'/preload'        => ['GET', 'preloadStatus'],
			'/preload/start'  => ['POST', 'preloadStart'],
			'/preload/stop'   => ['POST', 'preloadStop'],
			'/preload/retry'  => ['POST', 'preloadRetry'],
			'/preload/tick'   => ['POST', 'preloadTick'],
			'/assistant/start'  => ['POST', 'assistantStart'],
			'/assistant/save'   => ['POST', 'assistantSave'],
			'/assistant/delete' => ['POST', 'assistantDelete'],
			'/assistant/checked' => ['POST', 'assistantChecked'],
			'/assistant/end'    => ['POST', 'assistantEnd'],
			'/recipes/kept/delete' => ['POST', 'keptDelete'],
			'/webp'             => ['GET', 'webpStatus'],
			'/webp/run'         => ['POST', 'webpRun'],
			'/webp/delete'      => ['POST', 'webpDelete'],
		];

		foreach ($routes as $route => [$method, $callback]) {
			register_rest_route(
				self::NAMESPACE,
				$route,
				[
					'methods'             => $method,
					'callback'            => [self::class, $callback],
					'permission_callback' => static fn(): bool => Admin::allowed(),
					// Routes de l'administration : absentes de l'index public /wp-json/.
					'show_in_index'       => false,
				]
			);
		}
	}

	/**
	 * Paramètre texte : une valeur non scalaire (tableau…) donne une chaîne vide, jamais « Array ».
	 */
	private static function text(\WP_REST_Request $request, string $name): string
	{
		$value = $request->get_param($name);

		return is_scalar($value) ? (string) $value : '';
	}

	public static function status(): \WP_REST_Response
	{
		Lifecycle::maybeUpgrade();

		return new \WP_REST_Response(Status::collect());
	}

	/**
	 * Enregistre les réglages envoyés par l'interface.
	 */
	public static function saveSettings(\WP_REST_Request $request): \WP_REST_Response
	{
		$input = $request->get_json_params();
		if (!is_array($input)) {
			$input = [];
		}
		unset($input[Settings::SECTION_FIELD]);

		$clean  = Settings::sanitize($input);
		$errors = Settings::errors();

		// Serveur qui ne lit pas les .htaccess (nginx…) : service par Apache sans effet, toujours désactivé.
		// Seulement ici (requête de l'administration) : en ligne de commande, le serveur n'est pas connu.
		if (!\Celeris\BrowserCache::isApache()) {
			$clean['apache_direct'] = false;
		}
		// De même, service par nginx seulement sous nginx (réglage affiché seulement là).
		if (empty($GLOBALS['is_nginx'])) {
			$clean['nginx_direct'] = false;
		}

		update_option(Settings::OPTION, $clean);

		return new \WP_REST_Response([
			'settings' => Settings::get(),
			'errors'   => $errors,
			'message'  => $errors === []
				? __('Settings saved.', 'celeris-cache')
				: __('Settings saved, except the invalid values shown below.', 'celeris-cache'),
		]);
	}

	public static function resetSettings(): \WP_REST_Response
	{
		update_option(Settings::OPTION, Settings::defaults());

		return new \WP_REST_Response([
			'settings' => Settings::get(),
			'message'  => __('Default settings restored.', 'celeris-cache'),
		]);
	}

	public static function exportSettings(): \WP_REST_Response
	{
		return new \WP_REST_Response([
			'filename' => SettingsTransfer::fileName(),
			'data'     => SettingsTransfer::exportData(),
		]);
	}

	public static function importSettings(\WP_REST_Request $request): \WP_REST_Response
	{
		$settings = SettingsTransfer::import($request->get_json_params());

		if ($settings === null) {
			return new \WP_REST_Response(['message' => __('The file is not a valid Celeris settings export.', 'celeris-cache')], 400);
		}

		$errors = Settings::errors();

		return new \WP_REST_Response([
			'settings' => Settings::get(),
			'errors'   => $errors,
			'message'  => $errors === []
				? __('The settings have been imported.', 'celeris-cache')
				/* translators: %s: names of the settings with an invalid value. */
				: sprintf(__('The settings have been imported, except these invalid values, which were not applied: %s', 'celeris-cache'), implode(', ', array_keys($errors))),
		]);
	}

	/**
	 * Import d'un export WP Rocket : aperçu (apply = false), puis application.
	 * Corps : { settings: contenu du fichier, apply: bool }.
	 */
	public static function importRocket(\WP_REST_Request $request): \WP_REST_Response
	{
		$body     = $request->get_json_params();
		$contents = is_array($body) ? ($body['settings'] ?? null) : null;

		if (!RocketImport::isRocketExport($contents)) {
			return new \WP_REST_Response(['message' => __('The file is neither a Celeris nor a WP Rocket settings export.', 'celeris-cache')], 400);
		}

		$apply  = !empty($body['apply']);
		$report = RocketImport::run($contents, $apply);

		return new \WP_REST_Response([
			'report'   => $report,
			'settings' => Settings::get(),
			'message'  => $apply
				? __('The WP Rocket settings have been imported.', 'celeris-cache')
				: __('Preview of the import: nothing has been changed yet.', 'celeris-cache'),
		]);
	}

	/**
	 * Cache navigateur : en-têtes réellement servis (dernier contrôle, une heure au plus).
	 */
	public static function browserCache(): \WP_REST_Response
	{
		return new \WP_REST_Response(\Celeris\BrowserCache::check());
	}

	/**
	 * Cache navigateur : nouveau contrôle immédiat.
	 */
	public static function browserCacheCheck(): \WP_REST_Response
	{
		Lifecycle::maybeUpgrade();

		return new \WP_REST_Response(\Celeris\BrowserCache::check(true));
	}

	/**
	 * Règles nginx : contrôle immédiat (NginxServe::check()).
	 */
	public static function nginxCheck(): \WP_REST_Response
	{
		// Celeris mis à jour pendant que la page de réglages restait ouverte : l'API ne passe pas par
		// admin_init, le drop-in serait encore celui de l'ancienne version et le contrôle conclurait
		// à tort « cache désactivé ou pas installé ». La mise à jour en attente est faite d'abord.
		Lifecycle::maybeUpgrade();

		// Contrôle demandé après la copie des règles : le signalement des règles WebP des versions
		// 1.58.0 à 1.65.x (invisible de l'extérieur) est levé.
		delete_option(\Celeris\NginxServe::LEGACY_WEBP_OPTION);
		delete_option(\Celeris\NginxServe::LEGACY_BROWSER_OPTION);
		delete_option(\Celeris\NginxServe::LEGACY_PAGES_OPTION);
		$checks = [\Celeris\NginxServe::check()];
		$webp   = \Celeris\NginxServe::checkWebp();
		if ($webp !== null) {
			$checks[] = $webp;
		}

		return new \WP_REST_Response($checks);
	}

	/**
	 * Mesures Core Web Vitals des visiteurs.
	 */
	public static function vitals(): \WP_REST_Response
	{
		return new \WP_REST_Response(\Celeris\Vitals\Store::report());
	}

	/**
	 * Assistant de compatibilité : jeton d'analyse et paramètres des pages sondées.
	 */
	public static function assistantStart(): \WP_REST_Response
	{
		return new \WP_REST_Response([
			'token'     => \Celeris\Recipes\Assistant::createToken(),
			'param'     => \Celeris\Recipes\Assistant::PARAM,
			'paramMode' => \Celeris\Recipes\Assistant::PARAM_MODE,
			'paramKeep' => \Celeris\Recipes\Assistant::PARAM_KEEP,
			'paramBare' => \Celeris\Recipes\Assistant::PARAM_BARE,
			'home'      => home_url('/'),
		]);
	}

	/**
	 * Assistant : enregistre la recette proposée (sans l'activer).
	 */
	public static function assistantSave(\WP_REST_Request $request): \WP_REST_Response
	{
		$recipe = \Celeris\Recipes\Assistant::save($request->get_param('keywords'), $request->get_param('report'));

		// Analyse terminée : son jeton ne sert plus.
		\Celeris\Recipes\Assistant::revokeToken();

		// Écarts restants couverts par la recette du site : les recettes appliquées pendant l'analyse sont contrôlées.
		if (empty($request->get_param('bare'))) {
			\Celeris\Recipes\Recipes::recordSiteCheck();
		}

		// Analyse faite : référence des scripts des pages pour la surveillance des mises à jour.
		\Celeris\Recipes\UpdateWatch::recordAnalysis();

		return new \WP_REST_Response([
			'message' => __('The recipe of the site has been saved. To apply it, enable its switch, save, then check your pages.', 'celeris-cache'),
			'recipe'  => $recipe,
		]);
	}

	/**
	 * Assistant : analyse sans aucun écart, faite avec les recettes activées.
	 * Les recettes appliquées sont notées comme contrôlées sur ce site, avec
	 * la version installée de leur plugin ou thème.
	 */
	public static function assistantChecked(\WP_REST_Request $request): \WP_REST_Response
	{
		// Analyse terminée : son jeton ne sert plus.
		\Celeris\Recipes\Assistant::revokeToken();

		// Analyse sans écart : référence des scripts des pages pour la surveillance des mises à jour.
		\Celeris\Recipes\UpdateWatch::recordAnalysis();

		if (!empty($request->get_param('bare'))) {
			return new \WP_REST_Response(['recorded' => false]);
		}

		\Celeris\Recipes\Recipes::recordSiteCheck();

		return new \WP_REST_Response(['recorded' => true]);
	}

	/**
	 * Assistant : fin d'une analyse (terminée, arrêtée ou en erreur) : son jeton est retiré.
	 */
	public static function assistantEnd(): \WP_REST_Response
	{
		\Celeris\Recipes\Assistant::revokeToken();

		return new \WP_REST_Response(['ended' => true]);
	}

	/**
	 * Assistant : supprime la recette du site.
	 */
	public static function assistantDelete(): \WP_REST_Response
	{
		\Celeris\Recipes\Assistant::delete();

		return new \WP_REST_Response(['message' => __('The recipe of the site has been deleted.', 'celeris-cache')]);
	}

	/**
	 * Supprime les ajouts conservés des recettes retirées du catalogue.
	 */
	public static function keptDelete(): \WP_REST_Response
	{
		\Celeris\Recipes\Recipes::deleteKept();

		return new \WP_REST_Response(['message' => __('What was kept from the removed recipes has been deleted.', 'celeris-cache')]);
	}

	/**
	 * Copies WebP des images existantes : état.
	 */
	public static function webpStatus(): \WP_REST_Response
	{
		return new \WP_REST_Response(\Celeris\Optimizer\WebpCopies::status());
	}

	/**
	 * Copies WebP : un lot de conversion pendant que l'écran est ouvert.
	 */
	public static function webpRun(): \WP_REST_Response
	{
		$result = \Celeris\Optimizer\WebpCopies::batch(12.0);
		if (!$result['finished']) {
			\Celeris\Optimizer\WebpCopies::schedule(60);
		}

		// Livraison contrôlée seulement à la fin (deux requêtes au site).
		return new \WP_REST_Response(['batch' => $result] + \Celeris\Optimizer\WebpCopies::status($result['finished']));
	}

	/**
	 * Copies WebP : suppression de toutes les copies.
	 */
	public static function webpDelete(): \WP_REST_Response
	{
		$deleted = \Celeris\Optimizer\WebpCopies::deleteAll();

		return new \WP_REST_Response([
			/* translators: %d: number of files. */
			'message' => sprintf(_n('%d WebP copy deleted.', '%d WebP copies deleted.', $deleted, 'celeris-cache'), $deleted),
		] + \Celeris\Optimizer\WebpCopies::status());
	}

	public static function clearVitals(): \WP_REST_Response
	{
		\Celeris\Vitals\Store::clear();

		return new \WP_REST_Response([
			'message' => __('The measurements have been deleted.', 'celeris-cache'),
			'vitals'  => \Celeris\Vitals\Store::report(),
		]);
	}

	/**
	 * Vide tout le cache ou une URL.
	 */
	public static function purge(\WP_REST_Request $request): \WP_REST_Response
	{
		$url = trim(self::text($request, 'url'));

		if ($url === '') {
			Purger::purgeAll();
			$message = __('The cache has been cleared.', 'celeris-cache');
		} else {
			// Chemin sans « / » initial (« contact/ ») : relatif à la racine du site.
			if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
				$url = home_url('/' . ltrim($url, '/'));
			}
			if (!Purger::purgeUrl(esc_url_raw($url))) {
				return new \WP_REST_Response(['message' => __('This address does not belong to this site.', 'celeris-cache')], 400);
			}
			$message = __('The cache of this page has been cleared.', 'celeris-cache');
		}

		return new \WP_REST_Response(['message' => $message, 'status' => Status::collect()]);
	}

	public static function pages(\WP_REST_Request $request): \WP_REST_Response
	{
		return new \WP_REST_Response(Inspector::pages(trim(self::text($request, 'search'))));
	}

	public static function diagnose(\WP_REST_Request $request): \WP_REST_Response
	{
		return new \WP_REST_Response(Inspector::diagnose(self::text($request, 'url')));
	}

	/**
	 * Environnement serveur (lecture seule, aucun service externe).
	 */
	public static function environment(): \WP_REST_Response
	{
		return new \WP_REST_Response(Environment::collect());
	}

	/**
	 * Polices Google hébergées localement.
	 */
	public static function fonts(): \WP_REST_Response
	{
		return new \WP_REST_Response(GoogleFonts::status());
	}

	/**
	 * Supprime les polices locales et vide le cache : elles seront
	 * re-téléchargées à la prochaine visite.
	 */
	public static function clearFonts(): \WP_REST_Response
	{
		GoogleFonts::clear();
		Purger::purgeAll();

		return new \WP_REST_Response([
			'message' => __('Local fonts deleted. They will be downloaded again on the next visit.', 'celeris-cache'),
			'fonts'   => GoogleFonts::status(),
		]);
	}

	/**
	 * État de la base : éléments à nettoyer, options chargées, derniers et prochains nettoyages.
	 */
	public static function database(): \WP_REST_Response
	{
		return new \WP_REST_Response(self::databaseData());
	}

	/**
	 * Nettoie les éléments demandés.
	 */
	public static function cleanDatabase(\WP_REST_Request $request): \WP_REST_Response
	{
		$items = array_values(array_intersect(DatabaseCleaner::ITEMS, array_map('strval', array_filter((array) $request->get_param('items'), 'is_scalar'))));

		if ($items === []) {
			return new \WP_REST_Response(['message' => __('Select at least one item to clean.', 'celeris-cache')], 400);
		}

		$results = DatabaseCleaner::clean($items);
		$data    = self::databaseData();

		$removed   = array_sum(array_diff_key($results, ['optimize_tables' => 0]));
		$remaining = array_sum(array_intersect_key(array_diff_key($data['counts'], ['optimize_tables' => 0]), array_flip($items)));

		$message = sprintf(
			/* translators: %s: number of deleted items. */
			_n('%s item deleted.', '%s items deleted.', $removed, 'celeris-cache'),
			number_format_i18n($removed)
		);
		if (isset($results['optimize_tables']) && $results['optimize_tables'] > 0) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of tables. */
				_n('%d table optimised.', '%d tables optimised.', $results['optimize_tables'], 'celeris-cache'),
				$results['optimize_tables']
			);
		}
		if ($remaining > 0) {
			$message .= ' ' . __('Some items remain (large site): click again to continue.', 'celeris-cache');
		}

		return new \WP_REST_Response(['message' => $message, 'database' => $data]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function databaseData(): array
	{
		$last = DatabaseCleaner::lastRun();
		$next = DatabaseCleaner::nextRun();

		return [
			'counts'   => DatabaseCleaner::counts(),
			'autoload' => DatabaseCleaner::autoload(),
			'last_run' => $last !== null
				? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $last['time'])
				: '',
			'next_run' => $next > 0 ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next) : '',
		];
	}

	/**
	 * Copies minifiées des feuilles de style.
	 */
	public static function assets(): \WP_REST_Response
	{
		return new \WP_REST_Response(Styles::stats());
	}

	/**
	 * Supprime les copies minifiées et vide le cache : elles seront recréées.
	 */
	public static function clearAssets(): \WP_REST_Response
	{
		Styles::clear();
		Purger::purgeAll();

		return new \WP_REST_Response([
			'message' => __('Minified files deleted. They will be recreated on the next visits.', 'celeris-cache'),
			'assets'  => Styles::stats(),
		]);
	}

	public static function preloadStatus(): \WP_REST_Response
	{
		return new \WP_REST_Response(self::preloadData());
	}

	public static function preloadStart(): \WP_REST_Response
	{
		if (!Preloader::isEnabled()) {
			return new \WP_REST_Response(['message' => __('Enable the page cache and the preloading first.', 'celeris-cache')], 400);
		}

		Preloader::start();

		return new \WP_REST_Response([
			'message' => __('Preloading started.', 'celeris-cache'),
			'preload' => self::preloadData(),
		]);
	}

	public static function preloadStop(): \WP_REST_Response
	{
		Preloader::stop();

		return new \WP_REST_Response([
			'message' => __('Preloading stopped.', 'celeris-cache'),
			'preload' => self::preloadData(),
		]);
	}

	public static function preloadRetry(): \WP_REST_Response
	{
		Queue::retryFailed();
		Preloader::start();

		return new \WP_REST_Response([
			'message' => __('Failed pages will be preloaded again.', 'celeris-cache'),
			'preload' => self::preloadData(),
		]);
	}

	/**
	 * Suivi de la progression : relance la chaîne de lots si elle s'est
	 * arrêtée, ou fait avancer le préchargement si le serveur bloque les
	 * appels du site à lui-même.
	 */
	public static function preloadTick(): \WP_REST_Response
	{
		// Respecte la vitesse réglée : l'écran appelle cette route toutes les 3 s (20 fois par minute).
		$perTick = max(1, (int) ceil(Settings::get()['preload_rate'] / 20));
		Preloader::tick($perTick);

		return new \WP_REST_Response(self::preloadData());
	}

	/**
	 * État du préchargement, avec les raisons d'échec et d'exclusion en clair.
	 *
	 * @return array<string, mixed>
	 */
	private static function preloadData(): array
	{
		$data = Preloader::status();

		foreach (['failures', 'excluded'] as $list) {
			$data[$list] = array_map(
				static fn(array $row): array => ['url' => $row['url'], 'message' => self::preloadReason($row['message'])],
				$data[$list]
			);
		}

		return $data;
	}

	/**
	 * Raison d'échec ou d'exclusion du préchargement, en clair.
	 */
	private static function preloadReason(string $message): string
	{
		// Codes techniques (redirect, no-store…).
		if (preg_match('/^[a-z_-]+$/', $message) === 1) {
			return $message === 'not-stored'
				? __('The page was not stored in the cache, for an unknown reason.', 'celeris-cache')
				: Inspector::reasonText($message);
		}

		if (!str_starts_with($message, 'HTTP 3')) {
			return $message;
		}

		// « HTTP 301 → https://… » : destination de la redirection.
		$target     = trim((string) (explode('→', $message, 2)[1] ?? ''));
		$targetHost = strtolower((string) wp_parse_url($target, PHP_URL_HOST));
		$siteHost   = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));

		if ($targetHost !== '' && $targetHost !== $siteHost) {
			/* translators: %s: HTTP status and redirection target. */
			return sprintf(__('Redirected to another site (%s). A redirection is never cached. If this is not expected, check the redirection rules of the site (redirection plugin, .htaccess, nginx).', 'celeris-cache'), $message);
		}

		if (self::isLoginUrl($target)) {
			/* translators: %s: HTTP status and redirection target. */
			return sprintf(__('Redirected for anonymous visitors (%s): pages reserved to logged-in users cannot be cached.', 'celeris-cache'), $message);
		}

		/* translators: %s: HTTP status and redirection target. */
		return sprintf(__('Redirected (%s). A redirection is never cached; if this address is no longer used, this is not a problem.', 'celeris-cache'), $message);
	}

	/**
	 * Destination de connexion : wp-login.php, adresse ajoutée par le filtre
	 * celeris_login_urls, ou adresse qui contient un mot de connexion ou
	 * d'espace client (mon-compte, login…).
	 */
	private static function isLoginUrl(string $url): bool
	{
		$path = (string) wp_parse_url($url, PHP_URL_PATH);
		if ($path === '') {
			return false;
		}

		/**
		 * Adresses des pages de connexion (en plus de wp-login.php).
		 *
		 * @param list<string> $urls
		 */
		$urls   = (array) apply_filters('celeris_login_urls', [wp_login_url()]);
		$logins = array_map(static fn($login): string => (string) wp_parse_url((string) $login, PHP_URL_PATH), $urls);

		// Jamais l'accueil (une page de connexion absente peut renvoyer l'accueil).
		foreach (array_filter(array_map('untrailingslashit', $logins)) as $login) {
			if (untrailingslashit($path) === $login) {
				return true;
			}
		}

		// Page de connexion d'une boutique ou d'un espace membre, reconnue à son adresse.
		$words = preg_split('/[^a-z0-9]+/', strtolower(remove_accents(rawurldecode($path))), -1, PREG_SPLIT_NO_EMPTY) ?: [];

		return array_intersect($words, self::LOGIN_WORDS) !== [];
	}

	/** Mots des adresses de connexion et d'espace client (mots entiers du chemin). */
	private const LOGIN_WORDS = ['login', 'signin', 'connexion', 'connect', 'account', 'compte', 'member', 'members', 'membre', 'membres', 'espace', 'client', 'customer', 'anmelden', 'konto'];

	public static function repair(): \WP_REST_Response
	{
		delete_transient(Lifecycle::NOTICE_TRANSIENT);
		// Dossiers de cache des autres outils vus à cet instant : plus signalés tant qu'ils ne changent pas.
		\Celeris\Compat\Conflicts::resetSeen();
		$ok = Lifecycle::setup();
		Purger::purgeAll();

		return new \WP_REST_Response(
			[
				'message' => $ok
					? __('The cache installation has been repaired.', 'celeris-cache')
					: __('The cache installation could not be repaired. See the status on the dashboard.', 'celeris-cache'),
				'status'  => Status::collect(),
			],
			$ok ? 200 : 500
		);
	}
}
