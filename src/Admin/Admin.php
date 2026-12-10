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

	/**
	 * Capacité exigée pour l'écran et les routes de Celeris (filtre celeris_capability,
	 * pour la réserver à un rôle plus restreint ; jamais plus faible que manage_options).
	 */
	public static function capability(): string
	{
		/**
		 * Capacité exigée pour administrer Celeris.
		 *
		 * @param string $capability
		 */
		$capability = (string) apply_filters('celeris_capability', self::CAPABILITY);

		return $capability !== '' ? $capability : self::CAPABILITY;
	}

	/**
	 * L'utilisateur courant peut administrer Celeris : manage_options (plancher), et la
	 * capacité choisie par le filtre celeris_capability si elle est plus restreinte. Sur un réseau
	 * (extension activée avant le refus de la 1.23.0), seul le super-administrateur : wp-config.php,
	 * le drop-in, le .htaccess et le cache sont communs à tous les sites.
	 */
	public static function allowed(): bool
	{
		if (is_multisite() && !is_super_admin()) {
			return false;
		}

		return current_user_can(self::CAPABILITY) && current_user_can(self::capability());
	}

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
		// Capacité du filtre plus large que manage_options (usage déconseillé) : pas de menu ni
		// d'écran pour qui ne peut pas administrer Celeris.
		if (!self::allowed()) {
			return;
		}

		self::$hookSuffix = (string) add_menu_page(
			'Celeris',
			'Celeris',
			self::capability(),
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
				self::capability(),
				$id === 'dashboard' ? self::SLUG : self::SLUG . '#' . $id,
				$id === 'dashboard' ? [Page::class, 'render'] : '__return_null'
			);
		}
	}

	/**
	 * Textes de l'assistant de compatibilité (assets/assistant.js).
	 *
	 * @return array<string, string>
	 */
	private static function assistantStrings(): array
	{
		return [
			'noUrl'        => __('Tick at least one page, or enter an address of this site.', 'celeris-cache'),
			/* translators: 1: number of pages, 2: number of minutes. */
			'estimate'     => __('%1$s pages selected: about %2$s min.', 'celeris-cache'),
			/* translators: %s: maximum number of pages. */
			'tooMany'      => __('Only the first %s pages are analyzed.', 'celeris-cache'),
			'verdictOk'    => __('same display with delayed scripts, nothing to change', 'celeris-cache'),
			/* translators: %s: number of scripts. */
			'verdictFound' => __('%s scripts to keep out of the delay', 'celeris-cache'),
			'verdictError' => __('analysis impossible', 'celeris-cache'),
			'nextSteps'    => __('Next: save it as the recipe of the site, then apply it (enable its switch below), save the settings and check your pages without moving the mouse.', 'celeris-cache'),
			/* translators: %s: address. */
			'foreign'      => __('Address of another site, ignored: %s', 'celeris-cache'),
			/* translators: 1: page number, 2: number of pages, 3: device, 4: step. */
			'progress'     => __('Page %1$s of %2$s · %3$s · %4$s', 'celeris-cache'),
			'desktop'      => __('Computer', 'celeris-cache'),
			'mobile'       => __('Mobile', 'celeris-cache'),
			'stepRef'      => __('reference without delayed scripts', 'celeris-cache'),
			'stepDelay'    => __('with delayed scripts', 'celeris-cache'),
			/* translators: %s: number of tests. */
			'stepSearch'   => __('looking for the scripts responsible (test %s)', 'celeris-cache'),
			'timeout'      => __('the page took too long to load', 'celeris-cache'),
			'noFrame'      => __('the page cannot be displayed in a frame of this screen (other domain, or security header of the server)', 'celeris-cache'),
			'noProbe'      => __('the page was not displayed in analysis mode (served by another cache or a proxy?)', 'celeris-cache'),
			/* translators: %s: reason. */
			'pageError'    => __('Analysis impossible: %s.', 'celeris-cache'),
			'pageOk'       => __('Same display with delayed scripts: nothing to change.', 'celeris-cache'),
			'pageNoScript' => __('No delayed script on this page.', 'celeris-cache'),
			'pageFound'    => __('Scripts to keep out of the delay:', 'celeris-cache'),
			'pageUnsolved' => __('Differences remain even without delayed scripts: they do not come from the delay (changing content, animation).', 'celeris-cache'),
			/* translators: %s: number of differences. */
			'differences'  => __('Differences without interaction when the scripts are delayed (%s):', 'celeris-cache'),
			/* translators: %s: element. */
			'hidden'       => __('missing or invisible: %s', 'celeris-cache'),
			/* translators: %s: element. */
			'shown'        => __('displayed only with delayed scripts: %s', 'celeris-cache'),
			/* translators: %s: element. */
			'moved'        => __('moved or resized: %s', 'celeris-cache'),
			/* translators: %s: error message. */
			'jsError'      => __('JavaScript error: %s', 'celeris-cache'),
			'done'         => __('Analysis finished.', 'celeris-cache'),
			'stopped'      => __('Analysis stopped.', 'celeris-cache'),
			'nothing'      => __('No script needs to be kept out of the delay on the analyzed pages.', 'celeris-cache'),
			'proposal'     => __('Proposed recipe of the site: scripts never delayed', 'celeris-cache'),
			'save'         => __('Save as the recipe of the site', 'celeris-cache'),
			'confirmDelete' => __('Delete the recipe of the site? If it is applied (switch enabled), the scripts it keeps out of the delay will be delayed again.', 'celeris-cache'),
			'confirmDeleteKept' => __('Delete what is kept from the removed recipes? Do it only once the recipe of the site is applied and your pages are checked: the scripts listed will be delayed again.', 'celeris-cache'),
			'error'        => __('An error occurred. Please try again.', 'celeris-cache'),
		];
	}

	/**
	 * Version d'un fichier de l'écran : celle de Celeris et la date du fichier.
	 * Le cache navigateur garde ces fichiers longtemps : un fichier modifié
	 * sans changement de version serait sinon servi dans son ancienne forme.
	 */
	private static function assetVersion(string $file): string
	{
		$mtime = @filemtime(dirname(PLUGIN_FILE) . '/assets/' . $file); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		return VERSION . ($mtime !== false ? '.' . $mtime : '');
	}

	public static function enqueueAssets(string $hookSuffix): void
	{
		if ($hookSuffix !== self::$hookSuffix || !self::allowed()) {
			return;
		}

		wp_enqueue_style('celeris-admin', plugins_url('assets/admin.css', PLUGIN_FILE), [], self::assetVersion('admin.css'));
		wp_enqueue_script('celeris-admin', plugins_url('assets/admin.js', PLUGIN_FILE), [], self::assetVersion('admin.js'), true);
		wp_enqueue_script('celeris-assistant', plugins_url('assets/assistant.js', PLUGIN_FILE), ['celeris-admin'], self::assetVersion('assistant.js'), true);
		wp_localize_script('celeris-assistant', 'celerisAssistant', ['i18n' => self::assistantStrings()]);
		wp_enqueue_script('celeris-search', plugins_url('assets/search.js', PLUGIN_FILE), ['celeris-admin'], self::assetVersion('search.js'), true);
		wp_localize_script('celeris-search', 'celerisSearch', ['i18n' => [
			/* translators: %s: searched text. */
			'noResult' => __('No setting found for “%s”.', 'celeris-cache'),
			/* translators: %s: number of results. */
			'results'  => __('%s results', 'celeris-cache'),
		]]);
		wp_enqueue_script('celeris-images', plugins_url('assets/images.js', PLUGIN_FILE), ['celeris-admin'], self::assetVersion('images.js'), true);
		wp_localize_script('celeris-images', 'celerisImages', ['i18n' => [
			/* translators: 1: converted images, 2: JPEG images, 3: size saved. */
			'state'      => __('%1$s of %2$s JPEG images have a WebP copy (%3$s saved on these images).', 'celeris-cache'),
			/* translators: %s: number of images. */
			'skipped'    => __('%s images kept in JPEG (copy not lighter, or image too large).', 'celeris-cache'),
			'running'    => __('Conversion in progress…', 'celeris-cache'),
			'finished'   => __('Conversion finished.', 'celeris-cache'),
			'noImage'    => __('No JPEG image in the media library.', 'celeris-cache'),
			'serverOk'   => __('Checked: the server sends the WebP copy to browsers that accept it, and the JPEG to the others.', 'celeris-cache'),
			/* translators: 1: content type received with WebP accepted, 2: content type received without. */
			'serverKo'   => __('The server does not send the WebP copies yet (received %1$s, and %2$s without WebP). Apache: check that the .htaccess file is writable and that mod_rewrite and mod_headers are enabled. nginx: copy the rules of the Cache section.', 'celeris-cache'),
			'notChecked' => __('The delivery will be checked once a first image has been converted.', 'celeris-cache'),
			'unsupported' => __('The image library of the server cannot produce WebP.', 'celeris-cache'),
			'confirmDelete' => __('Delete all the WebP copies? Browsers will receive the JPEG images again.', 'celeris-cache'),
			'error'      => __('An error occurred. Please try again.', 'celeris-cache'),
		]]);

		wp_localize_script(
			'celeris-admin',
			'celerisAdmin',
			[
				'restUrl'  => esc_url_raw(rest_url(RestController::NAMESPACE)),
				// Repli si le serveur n'envoie pas /wp-json/ à WordPress (assets/admin.js, api()).
				'restFallback' => esc_url_raw(add_query_arg('rest_route', '/' . RestController::NAMESPACE, home_url('/index.php'))),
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
					'mobileCopy'      => __('Mobile', 'celeris-cache'),
					// Formes pour 0, 1 et plusieurs : la règle du pluriel dépend de la langue.
					'pagesCount'      => self::pluralForms('%d page', '%d pages'),
					'confirmFontsClear' => __('Delete the local fonts and clear the cache? Fonts will be downloaded again from Google on the next visit.', 'celeris-cache'),
					/* translators: %d: number of files. */
					'fontFiles'       => self::pluralForms('%d file', '%d files'),
					'networkError'         => __('The server could not be reached. Check your connection and try again.', 'celeris-cache'),
					'sessionExpired'       => __('Your session has expired. Copy your unsaved changes, then reload the page and log in again.', 'celeris-cache'),
					'confirmImport'        => __('Import settings from a file? A Celeris file replaces the current settings at once, and unsaved changes are lost. A WP Rocket file is first shown as a preview.', 'celeris-cache'),
					'vitalsDisabled'       => __('The measurement is disabled: enable it above, then come back in a few days.', 'celeris-cache'),
					'vitalsEmpty'          => __('No measurement yet. Measurements arrive as visitors browse the site (logged-out visitors only, except Safari).', 'celeris-cache'),
					'vitalsSummary'        => __('%s visits measured over 28 days.', 'celeris-cache'),
					'vitalsToday'          => __('Today: %s measurements saved (limit: 5,000 per day).', 'celeris-cache'),
					'vitalsMobile'         => __('Mobile', 'celeris-cache'),
					'vitalsDesktop'        => __('Computer', 'celeris-cache'),
					'vitalsVisits'         => __('%s visits', 'celeris-cache'),
					'vitalsLcpImage'       => __('Main image (LCP): %s', 'celeris-cache'),
					'confirmVitalsClear'   => __('Delete all the Core Web Vitals measurements? The main images already prioritized are kept until the pages are regenerated.', 'celeris-cache'),
					'rocketPreview'        => __('Preview: nothing has been changed yet. Check the lists below, then click “Apply these settings”. Settings that are not in the file stay as they are.', 'celeris-cache'),
					'rocketApplied'        => __('The settings below have been applied. Those that were not imported can be set by hand if needed.', 'celeris-cache'),
					'rocketImportedTitle'  => __('Imported settings (%d)', 'celeris-cache'),
					'rocketSkippedTitle'   => __('Settings not imported (%d)', 'celeris-cache'),
					'rocketNothingSkipped' => __('Every setting of the file has an equivalent in Celeris.', 'celeris-cache'),
					'rocketSecrets'        => __('Licence and API keys found in the file were ignored: they are never saved (%d).', 'celeris-cache'),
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
					/* translators: %d: number of pages per minute. */
					'preloadSpeed'         => __('Current speed: up to %d pages per minute, adjusted to the server.', 'celeris-cache'),
					/* translators: %s: date and time. */
					'preloadStateDone'     => __('Last preloading completed on %s.', 'celeris-cache'),
					'preloadStateIdle'     => __('No preloading in progress. Click “Preload now” to generate all the pages.', 'celeris-cache'),
					/* translators: %s: list of files with their cache duration. */
					'browserCacheOk'       => __('Checked: browsers keep the static files (%s).', 'celeris-cache'),
					'browserCacheNotWritable' => __('The .htaccess file of the site cannot be modified: copy the rules below at the top of this file.', 'celeris-cache'),
					'browserCacheIgnored'  => __('The rules are in the .htaccess file, but the headers are not served: the Apache module mod_headers may be missing, or a server placed in front of Apache (nginx, proxy) serves the static files itself. Ask your host, giving it the block for nginx from the Tools section.', 'celeris-cache'),
					'checkUnsaved'         => __('Some settings have been changed but not saved: save them first, the check uses the saved settings.', 'celeris-cache'),
					'browserCacheNginx'    => __('This server does not read the .htaccess files (nginx): add the block below to the configuration of the site, then reload nginx.', 'celeris-cache'),
					/* translators: %s: error message. */
					'browserCacheError'    => __('The check could not be done (%s).', 'celeris-cache'),
					/* translators: %d: number of days. */
					'browserCacheDays'     => __('%d days', 'celeris-cache'),
					'preloadStateIdleManual' => __('No preloading in progress. Automatic restart is disabled: click “Preload now” to generate all the pages.', 'celeris-cache'),
					'invalidFile'     => __('The file is neither a Celeris nor a WP Rocket settings export.', 'celeris-cache'),
					/* translators: %s: date and time. */
					'environmentDate' => __('Analysed on %s.', 'celeris-cache'),
					// Infobulle des ronds de résultat (diagnostic, environnement serveur).
					'states'          => [
						'ok'   => __('OK', 'celeris-cache'),
						'warn' => __('To check', 'celeris-cache'),
						'ko'   => __('Problem', 'celeris-cache'),
						'info' => __('Information', 'celeris-cache'),
					],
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
		\Celeris\Recipes\Recipes::compile();
		Purger::queueAll(true);
		// Nouvel essai du service par Apache après un site injoignable (message de l'administration).
		delete_transient(\Celeris\BrowserCache::UNREACHABLE_TRANSIENT);
		\Celeris\BrowserCache::sync();
		\Celeris\NginxServe::sync();
		\Celeris\Optimizer\WebpCopies::schedule(5);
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
		if (!self::allowed()) {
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
		if (!self::allowed()) {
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
		if (!self::allowed()) {
			return;
		}

		// Installé sur un réseau avant le refus à l'activation (1.23.0) : signalé sur tous les écrans.
		if (is_multisite()) {
			self::notice('error', __('Celeris Cache does not support WordPress multisite networks: the cache, the drop-in, wp-config.php and the .htaccess file are shared by all the sites of the network, so the administrator of one site acts on all the others. Deactivate the extension on this network.', 'celeris-cache'));
		}

		// Règles nginx à recopier (contrôle des en-têtes réellement servis) : aussi sur l'écran de Celeris.
		$nginx = \Celeris\NginxServe::outdated();
		if ($nginx !== []) {
			$parts = ['pages' => __('cached pages', 'celeris-cache'), 'webp' => __('WebP images', 'celeris-cache'), 'browser' => __('browser cache', 'celeris-cache')];
			self::notice(
				'warning',
				sprintf(
					/* translators: %s: parts concerned (cached pages, WebP images, browser cache). */
					__('Celeris: the nginx rules of the site are missing or out of date (%s). Copy the nginx extracts of the Cache section again into the nginx configuration of the site, reload nginx (or ask your host), then click “Check the nginx rules” in the Cache section: this message disappears once the rules are found.', 'celeris-cache'),
					implode(', ', array_map(static fn(string $part): string => $parts[$part], $nginx))
				)
			);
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

		$others = Conflicts::detected();
		if ($others !== []) {
			self::notice(
				'error',
				sprintf(
					/* translators: %s: signs found on the disk (folders, .htaccess). */
					__('Celeris: another caching or optimisation tool seems to be active (%s). Deactivate it, then click “Repair installation” in Celeris › Tools.', 'celeris-cache'),
					implode(', ', $others)
				)
			);
			return;
		}

		$reverted = get_transient(\Celeris\BrowserCache::REVERTED_TRANSIENT);
		$reverted = is_string($reverted) && $reverted !== '' ? explode(',', $reverted) : [];
		if (in_array('browser', $reverted, true)) {
			self::notice('error', __('Celeris: this server refused the browser cache rules (error 500). The previous .htaccess file has been restored at once and the option has been disabled.', 'celeris-cache'));
		}
		if (in_array('webp', $reverted, true)) {
			self::notice('error', __('Celeris: this server refused the rules that send the WebP copies of the images (error). The previous .htaccess file has been restored at once and the option “Existing images in WebP” has been disabled.', 'celeris-cache'));
		}
		if (in_array('apache', $reverted, true)) {
			self::notice(
				'error',
				__('Celeris: this server refused the rules that serve cached pages with Apache (error 500, or pages not found). The previous .htaccess file has been restored at once and the option has been disabled; cached pages are served by PHP as before.', 'celeris-cache')
			);
		}

		$unreachable = get_transient(\Celeris\BrowserCache::UNREACHABLE_TRANSIENT);
		if ($unreachable === 'apache' && \Celeris\ApacheServe::isEnabled()) {
			self::notice('warning', __('Celeris: the site could not be reached from its own server, so the .htaccess rules could not be checked. The rules that serve cached pages with Apache have not been written: cached pages are served by PHP. Allow the server to reach the site (firewall, internal DNS), then save the settings again.', 'celeris-cache'));
		} elseif ($unreachable === 'blind') {
			self::notice('warning', __('Celeris: the site could not be reached from its own server, so the .htaccess rules (browser cache, WebP images) were written without being checked. Make sure the site still displays normally.', 'celeris-cache'));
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
