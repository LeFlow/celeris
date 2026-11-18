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
			'/purge'          => ['POST', 'purge'],
			'/pages'          => ['GET', 'pages'],
			'/diagnose'       => ['POST', 'diagnose'],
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
		];

		foreach ($routes as $route => [$method, $callback]) {
			register_rest_route(
				self::NAMESPACE,
				$route,
				[
					'methods'             => $method,
					'callback'            => [self::class, $callback],
					'permission_callback' => static fn(): bool => current_user_can(Admin::CAPABILITY),
				]
			);
		}
	}

	public static function status(): \WP_REST_Response
	{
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

		return new \WP_REST_Response([
			'settings' => Settings::get(),
			'message'  => __('The settings have been imported.', 'celeris-cache'),
		]);
	}

	/**
	 * Vide tout le cache ou une URL.
	 */
	public static function purge(\WP_REST_Request $request): \WP_REST_Response
	{
		$url = trim((string) $request->get_param('url'));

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
		return new \WP_REST_Response(Inspector::pages(trim((string) $request->get_param('search'))));
	}

	public static function diagnose(\WP_REST_Request $request): \WP_REST_Response
	{
		return new \WP_REST_Response(Inspector::diagnose((string) $request->get_param('url')));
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
		$items = array_values(array_intersect(DatabaseCleaner::ITEMS, array_map('strval', (array) $request->get_param('items'))));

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
	 * Fait avancer le préchargement pendant que l'écran est ouvert, sans
	 * attendre WP-Cron (désactivé sur certains serveurs).
	 */
	public static function preloadTick(): \WP_REST_Response
	{
		// Respecte la vitesse réglée : l'écran appelle cette route toutes les 3 s (20 fois par minute).
		$perTick = max(1, (int) ceil(Settings::get()['preload_rate'] / 20));
		Preloader::runBatch(8.0, $perTick);

		return new \WP_REST_Response(self::preloadData());
	}

	/**
	 * État du préchargement, avec les raisons d'échec en clair.
	 *
	 * @return array<string, mixed>
	 */
	private static function preloadData(): array
	{
		$data = Preloader::status();

		$data['failures'] = array_map(
			static function (array $failure): array {
				$message = $failure['message'];

				// Codes techniques (redirect, no-store…) : explication en clair.
				if (preg_match('/^[a-z_-]+$/', $message) === 1) {
					$message = $message === 'not-stored'
						? __('The page was not stored in the cache, for an unknown reason.', 'celeris-cache')
						: Inspector::reasonText($message);
				} elseif (str_starts_with($message, 'HTTP 3')) {
					/* translators: %s: HTTP status and redirection target. */
					$message = sprintf(__('Redirected for anonymous visitors (%s): pages reserved to logged-in users cannot be cached.', 'celeris-cache'), $message);
				}

				return ['url' => $failure['url'], 'message' => $message];
			},
			$data['failures']
		);

		return $data;
	}

	public static function repair(): \WP_REST_Response
	{
		delete_transient(Lifecycle::NOTICE_TRANSIENT);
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
