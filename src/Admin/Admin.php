<?php
/**
 * Administration : menu, ressources, notifications, barre d'outils.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\Compat\Conflicts;
use Celeris\Engine\Request;
use Celeris\Lifecycle;
use Celeris\Purger;
use Celeris\Settings;

use const Celeris\PLUGIN_FILE;
use const Celeris\VERSION;

defined('ABSPATH') || exit;

/**
 * Point d'entrée de l'administration.
 *
 * L'interface est une page unique (admin.php?page=celeris) dont les sections
 * sont affichées par JavaScript ; les sous-menus pointent vers ses ancres.
 */
final class Admin
{
	public const CAPABILITY = 'manage_options';

	public const SLUG = 'celeris';

	/** Action admin-post.php des liens de la barre d'outils. */
	public const ACTION = 'celeris_cache_action';

	private static string $hookSuffix = '';

	public static function register(): void
	{
		RestController::register();

		add_action('admin_menu', [self::class, 'addMenu']);
		add_action('admin_enqueue_scripts', [self::class, 'enqueueAssets']);
		add_action('admin_notices', [self::class, 'notices']);
		add_action('admin_bar_menu', [self::class, 'adminBar'], 100);
		add_action('admin_post_' . self::ACTION, [self::class, 'handleAction']);

		// Réglages enregistrés : configuration réécrite et cache vidé.
		add_action('update_option_' . Settings::OPTION, [self::class, 'onSettingsSaved']);
		add_action('add_option_' . Settings::OPTION, [self::class, 'onSettingsSaved']);

		add_filter('plugin_action_links_' . plugin_basename(PLUGIN_FILE), [self::class, 'actionLinks']);

		// Paramètre de notification retiré de l'adresse : un rechargement ne la réaffiche pas.
		add_filter('removable_query_args', static fn(array $args): array => array_merge($args, ['celeris-done']));
	}

	/**
	 * Menu « Celeris » dans le menu principal ; chaque sous-menu ouvre une section.
	 */
	public static function addMenu(): void
	{
		self::$hookSuffix = (string) add_menu_page(
			'Celeris',
			'Celeris',
			self::CAPABILITY,
			self::SLUG,
			[Page::class, 'render'],
			'dashicons-performance',
			81
		);

		foreach (Page::sections() as $id => $section) {
			add_submenu_page(
				self::SLUG,
				$section['title'] . ' ‹ Celeris',
				$section['title'],
				self::CAPABILITY,
				$id === 'dashboard' ? self::SLUG : self::SLUG . '#' . $id,
				$id === 'dashboard' ? [Page::class, 'render'] : '__return_null'
			);
		}
	}

	public static function enqueueAssets(string $hookSuffix): void
	{
		if ($hookSuffix !== self::$hookSuffix) {
			return;
		}

		wp_enqueue_style('celeris-admin', plugins_url('assets/admin.css', PLUGIN_FILE), [], VERSION);
		wp_enqueue_script('celeris-admin', plugins_url('assets/admin.js', PLUGIN_FILE), [], VERSION, true);

		wp_localize_script(
			'celeris-admin',
			'celerisAdmin',
			[
				'restUrl'  => esc_url_raw(rest_url(RestController::NAMESPACE)),
				'nonce'    => wp_create_nonce('wp_rest'),
				// Renouvellement du jeton après une longue session (action fournie par WordPress).
				'nonceUrl' => admin_url('admin-ajax.php?action=rest-nonce'),
				'settings' => Settings::get(),
				'i18n'     => [
					'error'           => __('An error occurred. Please try again.', 'celeris-cache'),
					'confirmPurgeAll' => __('Clear the whole cache? Pages will be regenerated on the next visits.', 'celeris-cache'),
					'confirmReset'    => __('Restore the default settings? Your exclusions and rules will be lost.', 'celeris-cache'),
					'confirmLeave'    => __('You have unsaved changes.', 'celeris-cache'),
					'confirm'         => __('Confirm', 'celeris-cache'),
					'cancel'          => __('Cancel', 'celeris-cache'),
					'copied'          => __('Copied to the clipboard.', 'celeris-cache'),
					'noPages'         => __('No page in the cache.', 'celeris-cache'),
					'truncated'       => __('Only the 2,000 most recent pages are listed.', 'celeris-cache'),
					'clear'           => __('Clear', 'celeris-cache'),
					'expired'         => __('Expired', 'celeris-cache'),
					// Formes pour 0, 1 et plusieurs : la règle du pluriel dépend de la langue.
					'pagesCount'      => self::pluralForms('%d page', '%d pages'),
					'confirmFontsClear' => __('Delete the local fonts and clear the cache? Fonts will be downloaded again from Google on the next visit.', 'celeris-cache'),
					/* translators: %d: number of files. */
					'fontFiles'       => self::pluralForms('%d file', '%d files'),
					'networkError'         => __('The server could not be reached. Check your connection and try again.', 'celeris-cache'),
					'sessionExpired'       => __('Your session has expired. Copy your unsaved changes, then reload the page and log in again.', 'celeris-cache'),
					'confirmImport'        => __('Import settings from a file? The settings it contains will replace the current ones, and unsaved changes will be lost.', 'celeris-cache'),
					'confirmDbClean'       => __('Permanently delete the selected items? This cannot be undone: make sure you have a recent backup.', 'celeris-cache'),
					'dbNothingSelected'    => __('Select at least one item to clean.', 'celeris-cache'),
					/* translators: %s: date and time. */
					'dbLastRun'            => __('Last cleanup: %s.', 'celeris-cache'),
					/* translators: %s: date and time. */
					'dbNextRun'            => __('Next automatic cleanup: %s.', 'celeris-cache'),
					/* translators: 1: total size, 2: number of options. Use %s then %d. */
					'autoloadTotal'        => __('Total: %s for %d options.', 'celeris-cache'),
					/* translators: %d: number of files. */
					'assetsStats'          => self::pluralForms('%d minified stylesheet', '%d minified stylesheets'),
					'assetsNone'           => __('No minified copy yet: they are created during the next visits.', 'celeris-cache'),
					'confirmAssetsClear'   => __('Delete the minified copies and clear the cache? They will be recreated on the next visits.', 'celeris-cache'),
					'preloadDisabled'      => __('Disabled', 'celeris-cache'),
					/* translators: %d: percentage. */
					'preloadPercent'       => __('%d %', 'celeris-cache'),
					'preloadNever'         => __('Not run yet', 'celeris-cache'),
					'preloadStateDisabled' => __('Preloading is disabled. Enable it below (the page cache must also be enabled).', 'celeris-cache'),
					'preloadStateSyncing'  => __('Building the list of pages to preload…', 'celeris-cache'),
					/* translators: %d: percentage. */
					'preloadStateRunning'  => __('Preloading in progress: %d % done.', 'celeris-cache'),
					/* translators: %s: date and time. */
					'preloadStateDone'     => __('Last preloading completed on %s.', 'celeris-cache'),
					'preloadStateIdle'     => __('No preloading in progress. It starts automatically after each cache clearing.', 'celeris-cache'),
					'invalidFile'     => __('The file is not a valid Celeris settings export.', 'celeris-cache'),
					'verdicts'        => [
						'cached'   => __('This page is served from the cache.', 'celeris-cache'),
						'excluded' => __('This page is not served from the cache.', 'celeris-cache'),
						'unknown'  => __('The result could not be fully checked.', 'celeris-cache'),
						'error'    => __('The diagnostic could not be run.', 'celeris-cache'),
					],
				],
			]
		);
	}

	/**
	 * Formes traduites d'une chaîne au pluriel pour 0, 1 et 2 éléments.
	 *
	 * @return array{zero: string, one: string, many: string}
	 */
	private static function pluralForms(string $single, string $plural): array
	{
		// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralSingular, WordPress.WP.I18n.NonSingularStringLiteralPlural -- chaînes fournies par l'appelant.
		return [
			'zero' => _n($single, $plural, 0, 'celeris-cache'),
			'one'  => _n($single, $plural, 1, 'celeris-cache'),
			'many' => _n($single, $plural, 2, 'celeris-cache'),
		];
		// phpcs:enable
	}

	public static function onSettingsSaved(): void
	{
		Purger::queueAll(true);
		\Celeris\Maintenance\DatabaseCleaner::reschedule();
	}

	/**
	 * Lien « Réglages » dans la liste des extensions.
	 *
	 * @param array<int|string, string> $links
	 * @return array<int|string, string>
	 */
	public static function actionLinks(array $links): array
	{
		array_unshift(
			$links,
			sprintf('<a href="%s">%s</a>', esc_url(self::pageUrl()), esc_html__('Settings', 'celeris-cache'))
		);

		return $links;
	}

	/**
	 * Menu de la barre d'outils : vider tout le cache ou la page affichée.
	 */
	public static function adminBar(\WP_Admin_Bar $bar): void
	{
		if (!current_user_can(self::CAPABILITY)) {
			return;
		}

		$bar->add_node([
			'id'    => 'celeris',
			'title' => '<span class="ab-icon dashicons dashicons-performance" style="margin-top:2px"></span>Celeris',
			'href'  => self::pageUrl(),
		]);

		$bar->add_node([
			'parent' => 'celeris',
			'id'     => 'celeris-purge-all',
			'title'  => esc_html__('Clear all cache', 'celeris-cache'),
			'href'   => self::actionUrl('purge_all'),
		]);

		if (!is_admin()) {
			// URL absolue de la page affichée (REQUEST_URI contient déjà le sous-dossier éventuel).
			$requestUri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/';
			$host       = Request::normalizeHost((string) wp_parse_url(home_url(), PHP_URL_HOST));
			$current    = set_url_scheme('http://' . $host . $requestUri);

			$bar->add_node([
				'parent' => 'celeris',
				'id'     => 'celeris-purge-page',
				'title'  => esc_html__('Clear this page', 'celeris-cache'),
				'href'   => self::actionUrl('purge_url', ['url' => $current]),
			]);

			$bar->add_node([
				'parent' => 'celeris',
				'id'     => 'celeris-diagnose-page',
				'title'  => esc_html__('Diagnose this page', 'celeris-cache'),
				'href'   => add_query_arg('celeris-url', rawurlencode($current), self::pageUrl()) . '#diagnostic',
			]);
		}
	}

	/**
	 * Actions des liens de la barre d'outils.
	 */
	public static function handleAction(): void
	{
		if (!current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You are not allowed to do this.', 'celeris-cache'), 403);
		}

		check_admin_referer(self::ACTION);

		$task = isset($_GET['task']) ? sanitize_key(wp_unslash($_GET['task'])) : '';
		$done = '';

		if ($task === 'purge_all') {
			Purger::purgeAll();
			$done = 'purged_all';
		} elseif ($task === 'purge_url') {
			$url = isset($_GET['url']) ? esc_url_raw(wp_unslash($_GET['url'])) : '';
			if ($url !== '') {
				Purger::purgeUrl($url);
				$done = 'purged_url';
			}
		}

		$redirect = wp_get_referer();
		if ($redirect === false) {
			$redirect = self::pageUrl();
		}

		// Sur le site public, on revient à la page sans paramètre de notification
		// (la chaîne de requête empêcherait la mise en cache).
		if ($done !== '' && str_contains($redirect, '/wp-admin/')) {
			$redirect = add_query_arg('celeris-done', $done, $redirect);
		}

		wp_safe_redirect($redirect);
		exit;
	}

	/**
	 * Notifications hors de la page Celeris (qui affiche son propre état).
	 */
	public static function notices(): void
	{
		if (!current_user_can(self::CAPABILITY)) {
			return;
		}

		$screen = get_current_screen();
		if ($screen !== null && $screen->id === self::$hookSuffix) {
			return;
		}

		$done     = isset($_GET['celeris-done']) ? sanitize_key(wp_unslash($_GET['celeris-done'])) : '';
		$messages = [
			'purged_all' => __('The cache has been cleared.', 'celeris-cache'),
			'purged_url' => __('The cache of this page has been cleared.', 'celeris-cache'),
		];
		if (isset($messages[$done])) {
			self::notice('success', $messages[$done]);
		}

		$others = Conflicts::activePlugins();
		if ($others !== []) {
			self::notice(
				'error',
				sprintf(
					/* translators: %s: list of plugin names. */
					__('Celeris: other caching plugins are active (%s). Deactivate them, then click “Repair installation” in Celeris › Tools.', 'celeris-cache'),
					implode(', ', $others)
				)
			);
			return;
		}

		$problem = get_transient(Lifecycle::NOTICE_TRANSIENT);
		if ($problem === 'conflict') {
			self::notice(
				'error',
				__('Celeris: wp-content/advanced-cache.php belongs to another caching plugin. Deactivate it, then click “Repair installation” in Celeris › Tools.', 'celeris-cache')
			);
		} elseif ($problem === 'wp_config') {
			self::notice(
				'error',
				sprintf(
					/* translators: %s: PHP code line. */
					__('Celeris: wp-config.php could not be modified. Add this line at the top of the file, just after “<?php”: %s', 'celeris-cache'),
					"define( 'WP_CACHE', true );"
				)
			);
		}
	}

	/**
	 * URL de la page, éventuellement sur une section.
	 */
	public static function pageUrl(string $section = ''): string
	{
		return admin_url('admin.php?page=' . self::SLUG) . ($section !== '' ? '#' . $section : '');
	}

	/**
	 * URL signée d'une action de la barre d'outils.
	 *
	 * @param array<string, string> $args
	 */
	private static function actionUrl(string $task, array $args = []): string
	{
		$url = add_query_arg(
			array_merge(['action' => self::ACTION, 'task' => $task], array_map('rawurlencode', $args)),
			admin_url('admin-post.php')
		);

		return wp_nonce_url($url, self::ACTION);
	}

	private static function notice(string $type, string $message): void
	{
		printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($type), esc_html($message));
	}
}
