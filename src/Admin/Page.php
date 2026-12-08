<?php
/**
 * Page d'administration Celeris.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\BrowserCache;
use Celeris\Config;
use Celeris\Nginx;
use Celeris\Purger;
use Celeris\Settings;

use const Celeris\VERSION;

defined('ABSPATH') || exit;

/**
 * Rendu de l'interface : en-tête, navigation latérale et sections.
 */
final class Page
{
	/**
	 * Sections de l'interface, dans l'ordre de la navigation.
	 *
	 * @return array<string, array{title: string, description: string, icon: string}>
	 */
	public static function sections(): array
	{
		return [
			'dashboard'  => [
				'title'       => __('Dashboard', 'celeris-cache'),
				'description' => __('Overview and quick actions', 'celeris-cache'),
				'icon'        => 'dashicons-dashboard',
			],
			'cache'      => [
				'title'       => __('Cache', 'celeris-cache'),
				'description' => __('Activation and lifespan', 'celeris-cache'),
				'icon'        => 'dashicons-backup',
			],
			'pages'      => [
				'title'       => __('Cached pages', 'celeris-cache'),
				'description' => __('Browse and clear page by page', 'celeris-cache'),
				'icon'        => 'dashicons-media-document',
			],
			'preload'    => [
				'title'       => __('Preloading', 'celeris-cache'),
				'description' => __('Cache warm-up, links preloading', 'celeris-cache'),
				'icon'        => 'dashicons-controls-forward',
			],
			'files'      => [
				'title'       => __('CSS & JavaScript', 'celeris-cache'),
				'description' => __('Minification, deferred and delayed scripts', 'celeris-cache'),
				'icon'        => 'dashicons-editor-code',
			],
			'media'      => [
				'title'       => __('Media', 'celeris-cache'),
				'description' => __('Lazy loading, dimensions, videos', 'celeris-cache'),
				'icon'        => 'dashicons-format-image',
			],
			'fonts'      => [
				'title'       => __('Fonts', 'celeris-cache'),
				'description' => __('Google Fonts, preloading', 'celeris-cache'),
				'icon'        => 'dashicons-editor-textcolor',
			],
			'compat'     => [
				'title'       => __('Compatibility', 'celeris-cache'),
				'description' => __('Assistant and exceptions for services', 'celeris-cache'),
				'icon'        => 'dashicons-admin-plugins',
			],
			'vitals'     => [
				'title'       => __('Core Web Vitals', 'celeris-cache'),
				'description' => __('Speed measured at real visitors', 'celeris-cache'),
				'icon'        => 'dashicons-chart-line',
			],
			'maintenance' => [
				'title'       => __('Maintenance', 'celeris-cache'),
				'description' => __('Database, Heartbeat', 'celeris-cache'),
				'icon'        => 'dashicons-database',
			],
			'rules'      => [
				'title'       => __('Advanced rules', 'celeris-cache'),
				'description' => __('Exclusions and automatic clearing', 'celeris-cache'),
				'icon'        => 'dashicons-filter',
			],
			'diagnostic' => [
				'title'       => __('Diagnostic', 'celeris-cache'),
				'description' => __('Why is a page cached or not?', 'celeris-cache'),
				'icon'        => 'dashicons-search',
			],
			'tools'      => [
				'title'       => __('Tools', 'celeris-cache'),
				'description' => __('nginx, import / export, repair', 'celeris-cache'),
				'icon'        => 'dashicons-admin-tools',
			],
		];
	}

	public static function render(): void
	{
		if (!current_user_can(Admin::CAPABILITY)) {
			return;
		}

		$settings = Settings::get();
		$status   = Status::collect();
		?>
		<div class="wrap celeris-app" id="celeris-app">
			<h1 class="screen-reader-text">Celeris</h1>

			<header class="cel-header">
				<div class="cel-brand">
					<?php self::logo(); ?>
					<span class="cel-brand-name">Celeris</span>
					<span class="cel-version"><?php echo esc_html(VERSION); ?></span>
				</div>
				<div class="cel-search" role="search">
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<input type="search" id="cel-search" class="cel-search-input" data-search autocomplete="off" spellcheck="false"
						role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="cel-search-results"
						placeholder="<?php esc_attr_e('Search a setting (e.g. WebP, jQuery, fonts)…', 'celeris-cache'); ?>"
						aria-label="<?php esc_attr_e('Search the settings and information of Celeris', 'celeris-cache'); ?>">
					<kbd class="cel-search-key" aria-hidden="true">/</kbd>
					<ul id="cel-search-results" class="cel-search-results" role="listbox" data-search-results hidden></ul>
				</div>
				<div class="cel-header-actions">
					<span class="cel-pill" data-status-pill></span>
					<button type="button" class="button button-primary" data-action="purge-all">
						<span class="dashicons dashicons-trash"></span> <?php esc_html_e('Clear all cache', 'celeris-cache'); ?>
					</button>
				</div>
			</header>

			<div class="cel-layout">
				<nav class="cel-nav" aria-label="<?php esc_attr_e('Celeris sections', 'celeris-cache'); ?>">
					<?php foreach (self::sections() as $id => $section) : ?>
						<a href="#<?php echo esc_attr($id); ?>" class="cel-nav-item" data-nav="<?php echo esc_attr($id); ?>">
							<span class="dashicons <?php echo esc_attr($section['icon']); ?>"></span>
							<span class="cel-nav-text">
								<strong><?php echo esc_html($section['title']); ?></strong>
								<small><?php echo esc_html($section['description']); ?></small>
							</span>
						</a>
					<?php endforeach; ?>
				</nav>

				<main class="cel-main">
					<?php
					self::dashboard($status);
					self::cache($settings);
					self::pages();
					self::preload();
					self::files();
					self::media();
					self::fonts();
					self::compat();
					self::vitals();
					self::maintenance();
					self::rules($settings);
					self::diagnostic();
					self::tools();
					?>
				</main>
			</div>

			<div class="cel-savebar" data-savebar hidden>
				<span><span class="dashicons dashicons-warning"></span> <?php esc_html_e('You have unsaved changes.', 'celeris-cache'); ?></span>
				<span>
					<button type="button" class="button" data-action="revert"><?php esc_html_e('Cancel', 'celeris-cache'); ?></button>
					<button type="button" class="button button-primary" data-action="save"><?php esc_html_e('Save changes', 'celeris-cache'); ?></button>
				</span>
			</div>

			<div class="cel-toasts" aria-live="polite"></div>

			<dialog class="cel-dialog" aria-describedby="cel-dialog-message">
				<p id="cel-dialog-message" data-dialog-message></p>
				<div class="cel-dialog-buttons">
					<button type="button" class="button" data-dialog="cancel"><?php esc_html_e('Cancel', 'celeris-cache'); ?></button>
					<button type="button" class="button button-primary" data-dialog="confirm"><?php esc_html_e('Confirm', 'celeris-cache'); ?></button>
				</div>
			</dialog>

			<script type="application/json" id="celeris-status"><?php echo wp_json_encode($status); ?></script>
		</div>
		<?php
	}

	/**
	 * Tableau de bord.
	 *
	 * @param array<string, mixed> $status
	 */
	private static function dashboard(array $status): void
	{
		self::sectionStart('dashboard');
		?>
		<div class="cel-banner" data-banner>
			<span class="dashicons" data-banner-icon></span>
			<div>
				<strong data-banner-title></strong>
				<p data-banner-text></p>
				<ul class="cel-banner-list" data-banner-list></ul>
			</div>
			<div class="cel-banner-actions">
				<button type="button" class="button" data-action="repair" data-banner-repair hidden><?php esc_html_e('Repair installation', 'celeris-cache'); ?></button>
				<a href="#cache" class="button" data-banner-enable hidden><?php esc_html_e('Enable the cache', 'celeris-cache'); ?></a>
			</div>
		</div>

		<div class="cel-stats">
			<div class="cel-stat">
				<span class="dashicons dashicons-media-document"></span>
				<strong data-stat="pages"></strong>
				<small><?php esc_html_e('Cached pages', 'celeris-cache'); ?></small>
			</div>
			<div class="cel-stat">
				<span class="dashicons dashicons-database"></span>
				<strong data-stat="size"></strong>
				<small><?php esc_html_e('Disk space used', 'celeris-cache'); ?></small>
			</div>
			<div class="cel-stat">
				<span class="dashicons dashicons-clock"></span>
				<strong data-stat="last_purge"></strong>
				<small><?php esc_html_e('Last full clearing', 'celeris-cache'); ?></small>
			</div>
			<a class="cel-stat cel-stat-link" href="#preload">
				<span class="dashicons dashicons-controls-forward"></span>
				<strong data-stat="preload"></strong>
				<small><?php esc_html_e('Preloading', 'celeris-cache'); ?></small>
			</a>
		</div>

		<div class="cel-grid">
			<div class="cel-card">
				<h3><?php esc_html_e('Quick actions', 'celeris-cache'); ?></h3>
				<label class="cel-label" for="cel-quick-url"><?php esc_html_e('Page address', 'celeris-cache'); ?></label>
				<div class="cel-inline">
					<input type="text" id="cel-quick-url" class="regular-text" placeholder="<?php echo esc_attr(home_url('/')); ?>" data-quick-url>
				</div>
				<div class="cel-buttons">
					<button type="button" class="button" data-action="purge-url"><span class="dashicons dashicons-trash"></span> <?php esc_html_e('Clear this page', 'celeris-cache'); ?></button>
					<button type="button" class="button" data-action="diagnose-quick"><span class="dashicons dashicons-search"></span> <?php esc_html_e('Diagnose', 'celeris-cache'); ?></button>
				</div>
				<p class="description"><?php esc_html_e('A full address or a path, e.g. /contact/.', 'celeris-cache'); ?></p>
			</div>

			<div class="cel-card">
				<h3><?php esc_html_e('Installation', 'celeris-cache'); ?></h3>
				<ul class="cel-checks" data-checks></ul>
			</div>

			<div class="cel-card">
				<h3><?php esc_html_e('Active integrations', 'celeris-cache'); ?></h3>
				<ul class="cel-checks" data-integrations></ul>
				<p class="description" data-integrations-empty hidden><?php esc_html_e('No theme or plugin requiring a specific integration was detected.', 'celeris-cache'); ?></p>
				<p class="description"><?php esc_html_e('Integrations are enabled automatically when the corresponding theme or plugin is active.', 'celeris-cache'); ?></p>
			</div>
		</div>

		<template id="cel-i18n-banner">
			<span data-key="ok-title"><?php esc_html_e('The cache is active', 'celeris-cache'); ?></span>
			<span data-key="ok-text"><?php esc_html_e('Pages are served from the cache to visitors who are not logged in.', 'celeris-cache'); ?></span>
			<span data-key="off-title"><?php esc_html_e('The cache is disabled', 'celeris-cache'); ?></span>
			<span data-key="off-text"><?php esc_html_e('Every page is generated by WordPress on each visit.', 'celeris-cache'); ?></span>
			<span data-key="ko-title"><?php esc_html_e('Action required', 'celeris-cache'); ?></span>
			<span data-key="ko-text"><?php esc_html_e('The cache cannot work correctly:', 'celeris-cache'); ?></span>
			<span data-key="pill-ok"><?php esc_html_e('Cache active', 'celeris-cache'); ?></span>
			<span data-key="pill-off"><?php esc_html_e('Cache disabled', 'celeris-cache'); ?></span>
			<span data-key="pill-ko"><?php esc_html_e('Action required', 'celeris-cache'); ?></span>
		</template>
		<?php
		self::sectionEnd();
	}

	/**
	 * Réglages du cache.
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function cache(array $settings): void
	{
		self::sectionStart('cache');
		?>
		<div class="cel-card">
			<?php
			self::toggle(
				'enabled',
				__('Enable the page cache', 'celeris-cache'),
				__('Pages are stored as static HTML files and served instantly to visitors who are not logged in. Logged-in users, carts and checkout always get a fresh page.', 'celeris-cache'),
				__('Every page is generated by WordPress at each visit, as without cache: slower display, more load on the server. The optimizations of the other sections are still applied.', 'celeris-cache')
			);
			?>
			<div class="cel-field">
				<div class="cel-field-text">
					<label class="cel-field-title" for="cel-lifespan_hours"><?php esc_html_e('Cache lifespan', 'celeris-cache'); ?></label>
					<p><?php esc_html_e('Cached pages older than this are regenerated, so that content updated outside of WordPress (stock, prices, external data) is refreshed. 0 = never expire.', 'celeris-cache'); ?>
						<?php
						/* translators: %d: number of hours. */
						echo esc_html(sprintf(__('Pages that contain security tokens (forms, REST API) are regenerated at least every %d hours whatever this value, so that they keep working.', 'celeris-cache'), intdiv(\Celeris\Nonces::safeLifespan(), HOUR_IN_SECONDS)));
						?>
					</p>
				</div>
				<div class="cel-field-control">
					<input type="number" id="cel-lifespan_hours" class="small-text" min="0" max="8760" data-setting="lifespan_hours">
					<span><?php esc_html_e('hours', 'celeris-cache'); ?></span>
				</div>
			</div>
			<?php
			self::toggle(
				'cache_serve_stale',
				__('Serve the expired copy while it is regenerated', 'celeris-cache'),
				__('When a page reaches the end of its lifespan, its old copy keeps being served to visitors until preloading regenerates it (2 hours at most, never longer than the lifespan), instead of being generated during their visit. Avoids slowing the site down when many pages expire at the same time. Only with automatic preloading. Pages that contain security tokens are never served expired. Content updated outside of WordPress may thus be shown up to 2 hours later.', 'celeris-cache'),
				__('An expired page is generated again during the visit of the first visitor who asks for it, who waits a little longer.', 'celeris-cache')
			);
			self::toggle(
				'cache_mobile_separate',
				__('Separate cache for mobile devices', 'celeris-cache'),
				__('Keeps a mobile version of each page, served to phones and tablets. Only useful if the theme or a plugin produces different HTML on mobile (PHP function wp_is_mobile()): otherwise, the version generated for the first visitor is served to everyone. Not needed for a responsive theme, which adapts the same HTML with CSS. Mobiles are recognized like WordPress does; preloading also generates the mobile versions, which doubles its work. On nginx, copy the rules of the Tools section again after changing this option.', 'celeris-cache'),
				__('One single version of each page is served to all devices: the right choice for a responsive theme.', 'celeris-cache')
			);
			self::toggle(
				'debug_header',
				__('Diagnostic headers', 'celeris-cache'),
				__('Adds the X-Celeris-Cache (HIT, STALE, MISS, BYPASS), X-Celeris-Server (php or apache: program that sent the cached copy) and X-Celeris-Reason headers to responses. Required by the Diagnostic section; harmless for visitors.', 'celeris-cache'),
				__('No diagnostic header: the Diagnostic section cannot tell whether a page comes from the cache.', 'celeris-cache')
			);
			if (BrowserCache::isApache()) {
				self::toggle(
					'apache_direct',
					__('Serve cached pages with Apache, without PHP', 'celeris-cache'),
					__('Apache sends the cached copy of a page by itself, without starting PHP: faster server response, less load. The rules are written at the top of the .htaccess file of the site, between # BEGIN Celeris and # END Celeris, with the same conditions as the cache (logged-in users, carts, parameters and excluded cookies always go through WordPress). Apache does not know the age of the files: an expired copy may be served up to one hour longer, until the hourly cleanup. Apache (or LiteSpeed) only; on nginx, use the rules of the Tools section.', 'celeris-cache'),
					__('Cached pages are served by PHP (file advanced-cache.php), as usual: slightly slower server response.', 'celeris-cache')
				);
			} else {
				self::serveWithoutApache();
			}
			self::toggle(
				'browser_cache',
				__('Browser cache of static files', 'celeris-cache'),
				__('Asks browsers to keep CSS, JavaScript and fonts for one year, images and videos for six months: they are not downloaded again on the next pages and visits. WordPress adds a version number to the address of CSS and JavaScript files, so their updates are taken into account at once; an image replaced under the same file name may stay displayed until it expires. On Apache, the rules are written in the .htaccess file of the site, between # BEGIN Celeris and # END Celeris; on nginx, copy them from the Tools section.', 'celeris-cache'),
				__('Browsers keep these files according to the server’s own rules, often for a shorter time: they may be downloaded again on the next pages and visits.', 'celeris-cache')
			);
			?>
			<div class="cel-browser-cache" data-browser-cache hidden>
				<p class="cel-browser-cache-state">
					<span data-browser-cache-state></span>
					<button type="button" class="button-link" data-action="browser-cache-check"><?php esc_html_e('Check again', 'celeris-cache'); ?></button>
				</p>
				<details data-browser-cache-rules hidden>
					<summary><?php echo esc_html(BrowserCache::isApache() ? __('Rules to copy at the top of the .htaccess file', 'celeris-cache') : __('Block to add in the server { } block of the nginx configuration', 'celeris-cache')); ?></summary>
					<div class="cel-code">
						<pre data-copy-source="browser-cache"><?php echo esc_html(BrowserCache::isApache() ? BrowserCache::apacheRules() : BrowserCache::nginxRules()); ?></pre>
						<button type="button" class="button button-small" data-action="copy" data-copy="browser-cache"><span class="dashicons dashicons-clipboard"></span> <?php esc_html_e('Copy', 'celeris-cache'); ?></button>
					</div>
				</details>
			</div>
		</div>
		<?php
		self::ramCache();
		self::sectionEnd();
	}

	/**
	 * Cache mémoire facultatif (Engine\RamCache) : carte à part, sous les
	 * réglages du cache. Désactivé par défaut ; sans lui, rien ne change.
	 */
	private static function ramCache(): void
	{
		$available = \Celeris\Engine\RamCache::available();
		?>
		<div class="cel-card">
			<h3><?php esc_html_e('Memory cache (RAM)', 'celeris-cache'); ?></h3>
			<p class="cel-intro"><?php esc_html_e('Optional. Keeps in memory a copy of the most visited cached pages, for the pages served by PHP. The files on the disk remain the reference: a copy in memory is only served while its file is unchanged, so clearing the cache, expiry and regeneration apply to it at once. The operating system already keeps recently read files in memory: on most servers the gain is small; serving cached pages directly by the web server (above) saves far more. Check the effect with the statistics below and the Diagnostic section.', 'celeris-cache'); ?></p>
			<?php if (!$available) : ?>
				<p class="description"><?php esc_html_e('Not available on this server: the PHP extension APCu is not active. The switch stays disabled.', 'celeris-cache'); ?></p>
			<?php endif; ?>
			<?php
			self::toggle(
				'ram_cache',
				__('Keep the most visited pages in memory', 'celeris-cache'),
				/* translators: %d: number of visits. */
				sprintf(__('A cached page served by PHP at least %d times is copied into the shared memory of PHP (APCu), within the budget below, and then sent from there without reading the disk. The least recently stored pages leave first when the budget is reached. Pages sent directly by Apache or nginx do not go through PHP and are not concerned.', 'celeris-cache'), \Celeris\Engine\RamCache::MIN_HITS),
				__('Cached pages served by PHP are read from the disk at each visit, as usual (the operating system usually keeps them in memory by itself).', 'celeris-cache'),
				false,
				!$available // Sans APCu : interrupteur grisé (le réglage serait de toute façon forcé à « non »).
			);
			?>
			<div class="cel-field<?php echo $available ? '' : ' cel-field-locked'; ?>">
				<div class="cel-field-text">
					<label class="cel-field-title" for="cel-ram_cache_mb"><?php esc_html_e('Memory budget', 'celeris-cache'); ?></label>
					<p><?php esc_html_e('Maximum memory used by the copies of the pages of this site. It is limited to half of the APCu memory (apc.shm_size): this memory is shared with other extensions (object cache…) and is emptied entirely when it is full.', 'celeris-cache'); ?></p>
				</div>
				<div class="cel-field-control">
					<input type="number" id="cel-ram_cache_mb" class="small-text" min="<?php echo (int) \Celeris\Engine\RamCache::MIN_MB; ?>" max="<?php echo (int) \Celeris\Engine\RamCache::MAX_MB; ?>" data-setting="ram_cache_mb"<?php echo $available ? '' : ' disabled'; ?>>
					<span><?php esc_html_e('MB', 'celeris-cache'); ?></span>
				</div>
			</div>
			<div class="cel-field">
				<div class="cel-field-text">
					<ul class="cel-checks cel-checks-detailed" data-ram-checks hidden></ul>
					<p class="description" data-ram-date hidden></p>
					<p>
						<button type="button" class="button" data-action="ram-status"><span class="dashicons dashicons-chart-bar"></span> <?php esc_html_e('Show the statistics', 'celeris-cache'); ?></button>
						<?php if ($available) : ?>
							<button type="button" class="button" data-action="ram-clear"><?php esc_html_e('Empty the memory', 'celeris-cache'); ?></button>
						<?php endif; ?>
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Liste des pages en cache.
	 */
	private static function pages(): void
	{
		self::sectionStart('pages');
		?>
		<div class="cel-card">
			<div class="cel-toolbar">
				<input type="search" class="regular-text" placeholder="<?php esc_attr_e('Filter by address…', 'celeris-cache'); ?>" data-pages-search>
				<button type="button" class="button" data-action="pages-refresh"><span class="dashicons dashicons-update"></span> <?php esc_html_e('Refresh', 'celeris-cache'); ?></button>
				<span class="cel-muted" data-pages-count></span>
			</div>
			<table class="widefat striped cel-table">
				<thead>
					<tr>
						<th><?php esc_html_e('Address', 'celeris-cache'); ?></th>
						<th><?php esc_html_e('Generated', 'celeris-cache'); ?></th>
						<th><?php esc_html_e('Size', 'celeris-cache'); ?></th>
						<th><span class="screen-reader-text"><?php esc_html_e('Actions', 'celeris-cache'); ?></span></th>
					</tr>
				</thead>
				<tbody data-pages-body></tbody>
			</table>
			<p class="cel-muted" data-pages-note hidden></p>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Préchargement : progression, réglages, préchargement des liens.
	 */
	private static function preload(): void
	{
		self::sectionStart('preload');
		?>
		<div class="cel-card">
			<div class="cel-card-header">
				<h3><?php esc_html_e('Progress', 'celeris-cache'); ?></h3>
				<span class="cel-buttons cel-buttons-inline">
					<button type="button" class="button button-primary" data-action="preload-start"><span class="dashicons dashicons-controls-play"></span> <?php esc_html_e('Preload now', 'celeris-cache'); ?></button>
					<button type="button" class="button" data-action="preload-stop" hidden><span class="dashicons dashicons-controls-pause"></span> <?php esc_html_e('Stop', 'celeris-cache'); ?></button>
				</span>
			</div>
			<p class="cel-preload-state" data-preload-state></p>
			<p class="cel-notice-inline" data-preload-private hidden>
				<span class="dashicons dashicons-lock"></span>
				<?php esc_html_e('The home page redirects anonymous visitors (site reserved to logged-in users): such pages cannot be cached, so preloading is of no use here.', 'celeris-cache'); ?>
			</p>
			<div class="cel-notice-inline" data-preload-stalled hidden>
				<span class="dashicons dashicons-warning"></span>
				<div>
					<p><?php esc_html_e('The server blocks the requests of the site to itself: preloading only progresses while this screen is open or when a visit loads WordPress.', 'celeris-cache'); ?></p>
					<p><?php esc_html_e('To make it progress on its own, add a scheduled task (cron job) at your host that calls this address every minute:', 'celeris-cache'); ?> <code><?php echo esc_html(site_url('wp-cron.php')); ?></code></p>
				</div>
			</div>
			<div class="cel-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" data-preload-bar><span></span></div>
			<ul class="cel-counters">
				<li><strong data-preload-count="done">0</strong> <?php esc_html_e('cached', 'celeris-cache'); ?></li>
				<li><strong data-preload-count="pending">0</strong> <?php esc_html_e('waiting', 'celeris-cache'); ?></li>
				<li><strong data-preload-count="skipped">0</strong> <?php esc_html_e('excluded', 'celeris-cache'); ?></li>
				<li class="is-ko"><strong data-preload-count="failed">0</strong> <?php esc_html_e('failed', 'celeris-cache'); ?></li>
			</ul>
			<details class="cel-failures" data-preload-failures hidden>
				<summary><?php esc_html_e('Pages that could not be preloaded', 'celeris-cache'); ?></summary>
				<table class="widefat striped cel-table-failures">
					<tbody data-preload-failures-body></tbody>
				</table>
				<p><button type="button" class="button" data-action="preload-retry"><span class="dashicons dashicons-update"></span> <?php esc_html_e('Retry failed pages', 'celeris-cache'); ?></button></p>
			</details>
			<details class="cel-failures cel-excluded" data-preload-excluded hidden>
				<summary><?php esc_html_e('Pages excluded from the cache (redirections, pages that must not be cached…)', 'celeris-cache'); ?></summary>
				<p class="description"><?php esc_html_e('These pages are not errors: the site, a plugin or a rule asks not to cache them. The reason is given for each one.', 'celeris-cache'); ?></p>
				<table class="widefat striped cel-table-failures">
					<tbody data-preload-excluded-body></tbody>
				</table>
			</details>
		</div>

		<div class="cel-card">
			<?php
			self::toggle(
				'preload_enabled',
				__('Preload the cache', 'celeris-cache'),
				__('Generates the pages in the background, by visiting them as an anonymous visitor, so that visitors never wait for a page to be generated. Without preloading, each page is cached on its first visit.', 'celeris-cache'),
				__('Each page is cached on its first visit: that visitor waits for the page to be generated.', 'celeris-cache')
			);
			self::toggle(
				'preload_auto',
				__('Restart preloading automatically', 'celeris-cache'),
				__('After the whole cache is cleared (button, settings saved, plugin update) or expired pages are deleted, the whole site is preloaded, starting with the home page. After a content is modified, only the cleared pages are generated again. Preloading runs on its own on the server: no need to keep this screen open.', 'celeris-cache'),
				__('Preloading only starts with the “Preload now” button.', 'celeris-cache')
			);
			self::number(
				'preload_rate',
				__('Preloading speed', 'celeris-cache'),
				__('Maximum number of pages generated per minute. Celeris measures the time the server takes to generate a page and slows down by itself when it struggles; when needed to keep the pace, up to 3 pages are generated at the same time. Lower this value on a modest server.', 'celeris-cache'),
				5,
				120,
				__('pages / minute', 'celeris-cache')
			);
			self::listField(
				'preload_sitemaps',
				__('Additional sitemaps', 'celeris-cache'),
				__('Optional. Published content, archives and translations are found automatically. Add here the sitemaps listing other pages (generated by an SEO plugin, for example).', 'celeris-cache'),
				'/sitemap_index.xml'
			);
			?>
		</div>

		<h3 class="cel-subtitle"><?php esc_html_e('Links preloading', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<p class="cel-intro"><?php esc_html_e('The browser starts loading a page as soon as the visitor shows the intention to open it (mouse hover, finger press): it then appears almost instantly. This uses the speculative loading built into WordPress.', 'celeris-cache'); ?></p>
			<div class="cel-choices" role="radiogroup" aria-label="<?php esc_attr_e('Links preloading', 'celeris-cache'); ?>">
				<?php
				$choices = [
					'wp'        => [__('WordPress default', 'celeris-cache'), __('Conservative preloading, when the visitor clicks. Recommended if unsure.', 'celeris-cache')],
					'prefetch'  => [__('On hover', 'celeris-cache'), __('Downloads the page when the link is hovered for a moment. Good balance between speed and server load.', 'celeris-cache')],
					'prerender' => [__('Instant display', 'celeris-cache'), __('Downloads and renders the page on hover: almost instant display, but more server and browser load.', 'celeris-cache')],
					'off'       => [__('Disabled', 'celeris-cache'), __('No links preloading.', 'celeris-cache')],
				];
				foreach ($choices as $value => [$label, $help]) :
					?>
					<label class="cel-choice">
						<input type="radio" name="cel-link_preload" value="<?php echo esc_attr($value); ?>" data-setting="link_preload">
						<span>
							<strong><?php echo esc_html($label); ?></strong>
							<small><?php echo esc_html($help); ?></small>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
			<?php
			self::toggle(
				'link_preload_logged_in',
				__('Also for logged-in users', 'celeris-cache'),
				__('WordPress only preloads links for visitors who are not logged in. Enable this only if no page performs an action simply by being displayed (logout, sending a cart…), or exclude those pages below.', 'celeris-cache'),
				__('Links are not preloaded for logged-in users (WordPress behavior).', 'celeris-cache')
			);
			self::listField(
				'link_preload_exclusions',
				__('Never preload these links', 'celeris-cache'),
				__('One path per line, relative to the site root; * matches anything. Cache exclusions (cart, checkout, account…), administration and URLs with parameters are always excluded.', 'celeris-cache'),
				"/my-action/*\n/logout/"
			);
			?>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Fichiers CSS et JavaScript.
	 */
	private static function files(): void
	{
		self::sectionStart('files');
		?>
		<div class="cel-card">
			<p class="cel-intro"><?php esc_html_e('These options change how the browser loads the site’s files. Enable them one at a time and check your pages (menus, sliders, forms, cart) after each change: a script that no longer works can be excluded below.', 'celeris-cache'); ?></p>
		</div>

		<h3 class="cel-subtitle"><?php esc_html_e('CSS files', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<?php
			self::toggle(
				'minify_css',
				__('Minify CSS files', 'celeris-cache'),
				__('Removes comments and unnecessary spaces from the site’s stylesheets. Minified copies are stored in the cache and recreated as soon as the original file changes. Files already minified (.min.css) are left as they are.', 'celeris-cache'),
				__('Stylesheets are served as they are, with their comments and spaces: slightly heavier.', 'celeris-cache')
			);
			self::listField(
				'css_exclusions',
				__('Stylesheets not to minify', 'celeris-cache'),
				__('One keyword per line, searched in the address and identifier of the stylesheet.', 'celeris-cache'),
				"my-plugin/css/\nstyle-id"
			);
			self::recipeChips('css_exclusions');
			self::listField(
				'css_async',
				__('Stylesheets loaded without blocking the display', 'celeris-cache'),
				__('One keyword per line, searched in the address and identifier of the stylesheet. The page is displayed without waiting for these stylesheets. Only for stylesheets of elements that stay hidden until the visitor acts (popup or menu opened by a click). Never for an element that a script shows by itself while the page loads (cookie banner, notice): the script may find the stylesheet loaded before it is applied, and show the element without its styles for an instant, pushing the whole page.', 'celeris-cache'),
				"popup-plugin/css/\nbanner-style-id"
			);
			self::recipeChips('css_async');
			self::number(
				'css_inline_max',
				__('Embed small stylesheets', 'celeris-cache'),
				__('Stylesheets of the site lighter than this size (once minified) are written directly into the page instead of being downloaded separately: fewer requests block the first display. Works even when minification is off. Stylesheets listed above are never embedded. 0 disables the feature.', 'celeris-cache'),
				0,
				50,
				__('KB at most', 'celeris-cache')
			);
			self::toggle(
				'remove_unused_css',
				__('Remove unused CSS (experimental)', 'celeris-cache'),
				__('For each page, only the rules of the site’s stylesheets that can apply to it are written into the page; the full stylesheets are still loaded, but without blocking the display. Calculated on your server, without any external service. Check your pages after enabling it (menus, sliders, animations, forms): a style missing for a moment can be kept with the list below.', 'celeris-cache'),
				__('The page waits for the full stylesheets of the site before being displayed.', 'celeris-cache')
			);
			self::listField(
				'rucss_safelist',
				__('Classes always kept', 'celeris-cache'),
				__('One class or identifier per line (for example .menu-open or #header). End with * to keep everything that starts this way (for example slider-*). Useful for elements whose style is added by a script.', 'celeris-cache'),
				".menu-open\nslider-*",
				\Celeris\Optimizer\UnusedCss::automaticSafelist(),
				__('Always kept:', 'celeris-cache')
			);
			self::recipeChips('rucss_safelist');
			self::toggle(
				'rucss_defer_full',
				__('Load the full stylesheets at the first interaction', 'celeris-cache'),
				__('With unused CSS removed, the full stylesheets are normally downloaded once the page is displayed. With this option, they are only downloaded when the visitor scrolls, clicks, moves the mouse or presses a key (or before printing): less data and less work while loading. An element added by a script before any interaction (slider, cookie banner) may miss a style until then: check your pages, and keep its classes with the list above.', 'celeris-cache'),
				__('With unused CSS removed, the full stylesheets are downloaded right after the page is displayed, without waiting for an interaction.', 'celeris-cache')
			);
			?>
			<div class="cel-field">
				<div class="cel-field-text">
					<span class="cel-field-title"><?php esc_html_e('Minified copies', 'celeris-cache'); ?></span>
					<p data-assets-stats></p>
				</div>
				<div class="cel-field-control">
					<button type="button" class="button" data-action="assets-clear"><span class="dashicons dashicons-update"></span> <?php esc_html_e('Regenerate', 'celeris-cache'); ?></button>
				</div>
			</div>
		</div>

		<h3 class="cel-subtitle"><?php esc_html_e('JavaScript files', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<?php
			self::toggle(
				'defer_js',
				__('Defer scripts', 'celeris-cache'),
				__('Scripts are downloaded without blocking the display and run once the page is read. The order between scripts is preserved: a script is only deferred if all the scripts that depend on it can be too.', 'celeris-cache'),
				__('Scripts of the head of the page block the display while they are downloaded and run.', 'celeris-cache')
			);
			self::toggle(
				'defer_jquery',
				__('Also defer jQuery', 'celeris-cache'),
				__('jQuery is downloaded without blocking the display. Code written directly in the page that uses jQuery (by the theme, plugins or WordPress) is deferred with it, in the same order. Check your pages after enabling it.', 'celeris-cache'),
				__('jQuery and the code that uses it load normally, blocking the display a little: the most compatible choice.', 'celeris-cache')
			);
			self::listField(
				'js_exclusions',
				__('Scripts not to defer', 'celeris-cache'),
				__('One keyword per line, searched in the identifier (handle) and address of the script.', 'celeris-cache'),
				"slider\nmy-plugin/js/"
			);
			self::recipeChips('js_exclusions');
			?>
		</div>

		<div class="cel-card">
			<?php
			self::toggle(
				'delay_js',
				__('Delay scripts until the first interaction', 'celeris-cache'),
				__('Scripts only run when the visitor scrolls, clicks, moves the mouse or presses a key. This is the most effective setting for speed scores, but also the most sensitive: content displayed by a script (slider, map, cookie banner, chat) only appears at the first interaction.', 'celeris-cache'),
				__('Scripts run while the page loads (deferred or not according to the settings above): everything works at once, speed scores are lower.', 'celeris-cache')
			);
			self::number(
				'delay_js_timeout',
				__('Run anyway after', 'celeris-cache'),
				__('Delay after which the scripts run even without interaction. 0 = only on interaction.', 'celeris-cache'),
				0,
				30,
				__('seconds', 'celeris-cache')
			);
			self::listField(
				'delay_js_exclusions',
				__('Scripts never delayed', 'celeris-cache'),
				__('One keyword per line, searched in the address, identifier and code of the script. Exclude the scripts that must run immediately: cookie consent banner, statistics, elements visible at the top of the page.', 'celeris-cache'),
				"googletagmanager\nmy-chat-widget",
				array_merge(\Celeris\Optimizer\Scripts::NO_DELAY_ATTRIBUTES, \Celeris\Optimizer\Scripts::requiredDelayExclusions()),
				__('Always respected:', 'celeris-cache')
			);
			self::recipeChips('delay_js_exclusions');
			self::toggle(
				'delay_js_module_exclusions',
				__('Also delay the scripts kept by the compatibility modules', 'celeris-cache'),
				__('These scripts are delayed too: faster, but the elements they handle (header, animations) only work after the first interaction. Check your pages after enabling it. The cookie consent banner is never delayed.', 'celeris-cache'),
				__('Some compatibility modules keep scripts out of the delay so that the top of the page displays normally without interaction (for example the scripts of a theme that position the header or reveal animated elements).', 'celeris-cache'),
				true
			);
			$optional = \Celeris\Optimizer\Scripts::automaticDelayExclusions();
			if ($optional !== []) :
				?>
				<p class="cel-chips">
					<span><?php esc_html_e('Excluded by the compatibility modules (some only on the pages that need them):', 'celeris-cache'); ?></span>
					<?php foreach ($optional as $keyword) : ?>
						<code><?php echo esc_html($keyword); ?></code>
					<?php endforeach; ?>
				</p>
				<?php
			endif;
			?>
		</div>

		<h3 class="cel-subtitle"><?php esc_html_e('WordPress', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<?php
			self::toggle(
				'disable_emojis',
				__('Disable WordPress emojis', 'celeris-cache'),
				__('Removes the script and styles that WordPress adds to every page to display emojis on very old browsers. Current browsers display emojis themselves.', 'celeris-cache'),
				__('WordPress adds its emoji script and styles to every page.', 'celeris-cache')
			);
			?>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Médias : chargement différé, dimensions, vidéos.
	 */
	private static function media(): void
	{
		self::sectionStart('media');
		?>
		<div class="cel-card">
			<p class="cel-intro"><?php esc_html_e('These optimisations apply to every visitor, logged in or not, and to the pages stored in the cache. They rely on the browser’s native features; only the lazy loading of background images adds a small script.', 'celeris-cache'); ?></p>
			<?php
			self::toggle(
				'lazyload_images',
				__('Lazy-load images', 'celeris-cache'),
				__('Images further down the page are only downloaded when the visitor scrolls near them. The page displays faster and uses less data.', 'celeris-cache'),
				__('Images keep the loading set by WordPress and the theme (WordPress already lazy-loads some of them).', 'celeris-cache')
			);
			self::number(
				'lazyload_skip',
				__('Images loaded immediately', 'celeris-cache'),
				__('Number of images at the top of the page (logo, banner) never lazy-loaded, so that what is visible first appears immediately. SVG images, embedded images and icons smaller than 100 pixels are not counted. When the top of the content (up to its first subtitle) contains the main image or banner, the images placed after it are always lazy-loaded.', 'celeris-cache'),
				0,
				20,
				__('first images', 'celeris-cache')
			);
			self::toggle(
				'lazyload_backgrounds',
				__('Lazy-load background images', 'celeris-cache'),
				__('Background images written in the style attribute of an element below the top of the page (rows, banners of page builders) are only downloaded when the visitor scrolls near them. Uses a small script; without JavaScript, backgrounds display normally. Background images declared in stylesheets are not concerned.', 'celeris-cache'),
				__('Background images are downloaded while the page loads, even far down the page.', 'celeris-cache')
			);
			self::toggle(
				'lazyload_iframes',
				__('Lazy-load iframes', 'celeris-cache'),
				__('Embedded content (maps, videos, forms) is loaded when it approaches the screen.', 'celeris-cache'),
				__('Embedded content loads with the page, as set by WordPress and the theme.', 'celeris-cache')
			);
			self::toggle(
				'youtube_facade',
				__('Lightweight YouTube preview', 'celeris-cache'),
				__('Replaces each YouTube player with its thumbnail and a play button. The player (several hundred KB of scripts) is only loaded when the visitor clicks. Check the display of your videos after enabling it.', 'celeris-cache'),
				__('The full YouTube player is loaded with the page, even if the video is never played.', 'celeris-cache')
			);
			self::toggle(
				'image_dimensions',
				__('Add missing image dimensions', 'celeris-cache'),
				__('Adds width and height to local images that have none, so that the browser reserves their space and the page does not jump while loading.', 'celeris-cache'),
				__('Images without dimensions may make the page jump when they appear.', 'celeris-cache')
			);
			self::imageFormatChoice();
			self::toggle(
				'image_webp_existing',
				__('Existing images in WebP', 'celeris-cache'),
				__('A WebP copy of each JPEG photo already in the media library is created in the background, next to it (photo.jpg.webp), and kept only if it is lighter. The server sends it at the same address to the browsers that accept WebP, the JPEG to the others: pages, layout and background images are unchanged. On Apache and LiteSpeed, the rules are written in the Celeris block of .htaccess; on nginx, copy them from the Cache section. Not needed if an image plugin already serves WebP.', 'celeris-cache'),
				__('Photos are served in their original JPEG format.', 'celeris-cache')
			);
			?>
			<div class="cel-webp" data-webp hidden>
				<p class="cel-webp-state" data-webp-state role="status" aria-live="polite"></p>
				<p class="cel-webp-server" data-webp-server></p>
				<p>
					<button type="button" class="button" data-webp-run><?php esc_html_e('Convert now', 'celeris-cache'); ?></button>
					<button type="button" class="button-link button-link-delete" data-webp-delete><?php esc_html_e('Delete the WebP copies', 'celeris-cache'); ?></button>
				</p>
			</div>
			<?php
			self::toggle(
				'lazy_render',
				__('Render the lower sections on scroll', 'celeris-cache'),
				__('The sections of the content after the third one are laid out and drawn by the browser only when they come near the screen (content-visibility: auto). Less work while loading, especially on mobile and long pages; the content stays readable by screen readers and the search in the page. Sections with scroll animations or counters keep a normal rendering. Check the pages after enabling it: a script that measures the position of the lower sections (animations, anchors) may need them to be drawn.', 'celeris-cache'),
				__('All sections are laid out and drawn while the page loads.', 'celeris-cache')
			);
			self::listField(
				'lazyload_exclusions',
				__('Exclusions', 'celeris-cache'),
				__('One keyword per line, searched in the address, class and identifier of images and iframes. Matching elements are never lazy-loaded nor replaced by a preview.', 'celeris-cache'),
				"logo\nhero-banner",
				['data-no-lazy', 'no-lazy', 'skip-lazy'],
				__('Always respected:', 'celeris-cache')
			);
			self::recipeChips('lazyload_exclusions');
			?>
			<p class="description cel-tip">
				<span class="dashicons dashicons-lightbulb"></span>
				<?php
				printf(
					/* translators: %s: URL parameter. */
					esc_html__('To compare, add %s to the address of a page: it is then displayed without optimisation (administrators only).', 'celeris-cache'),
					'<code>?' . esc_html(\Celeris\Optimizer\Optimizer::BYPASS_PARAM) . '</code>'
				);
				?>
			</p>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Format des images créées par WordPress : les formats que le serveur ne sait
	 * pas produire sont affichés mais indisponibles.
	 */
	private static function imageFormatChoice(): void
	{
		$title   = __('Format of the image sizes created by WordPress', 'celeris-cache');
		$choices = [
			'original' => [__('Unchanged (JPEG)', 'celeris-cache'), true],
			'webp'     => [__('WebP', 'celeris-cache'), \Celeris\Optimizer\ImageFormats::isSupported('webp')],
			'avif'     => [__('AVIF', 'celeris-cache'), \Celeris\Optimizer\ImageFormats::isSupported('avif')],
		];
		?>
		<div class="cel-field cel-field-stacked">
			<div class="cel-field-text">
				<span class="cel-field-title"><?php echo esc_html($title); ?></span>
				<p><?php esc_html_e('The sizes WordPress creates when a JPEG photo is uploaded (thumbnails, medium and large sizes) are saved in a modern format, 25 to 50% lighter at equal quality. Done by the image library of the server, without external service; PNG images are not converted. Images already uploaded are unchanged until their thumbnails are regenerated. Formats the server cannot produce are unavailable.', 'celeris-cache'); ?></p>
			</div>
			<div class="cel-choices cel-choices-compact" role="radiogroup" aria-label="<?php echo esc_attr($title); ?>">
				<?php foreach ($choices as $value => [$label, $available]) : ?>
					<label class="cel-choice">
						<input type="radio" name="cel-image_format" value="<?php echo esc_attr($value); ?>" data-setting="image_format"<?php disabled(!$available); ?>>
						<span><strong><?php echo esc_html($label); ?></strong><?php if (!$available) : ?> <em><?php esc_html_e('(not supported by the server)', 'celeris-cache'); ?></em><?php endif; ?></span>
					</label>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Polices : Google Fonts locales, préchargement, préconnexion.
	 */
	private static function fonts(): void
	{
		self::sectionStart('fonts');
		?>
		<div class="cel-card">
			<?php
			self::toggle(
				'google_fonts_local',
				__('Host Google Fonts on this site', 'celeris-cache'),
				__('Google Fonts stylesheets and font files are downloaded once onto this site. Visitors no longer contact Google: faster display and no transfer of their IP address to Google (GDPR).', 'celeris-cache'),
				__('Fonts are loaded from Google’s servers: one more connection, and the IP address of visitors is sent to Google.', 'celeris-cache')
			);
			self::toggle(
				'google_fonts_preload',
				__('Preload the hosted Google Fonts', 'celeris-cache'),
				__('With local hosting: the Latin character files (those of a French or English text) of the regular and bold weights are preloaded, so that the font is there for the first display and the text does not shift when the font changes. Up to 4 files; beyond that, nothing is preloaded, so as not to delay the main image: list the essential fonts in “Preload fonts” instead.', 'celeris-cache'),
				__('Hosted fonts are downloaded when the page needs them: the text may change font a little later.', 'celeris-cache')
			);
			self::toggle(
				'google_fonts_swap',
				__('Display text immediately (font-display: swap)', 'celeris-cache'),
				__('Text is displayed at once with a system font, then with the Google font as soon as it is loaded, instead of staying invisible.', 'celeris-cache'),
				__('Google fonts keep the display set by the theme or the plugin: text may stay invisible until its font is loaded.', 'celeris-cache')
			);
			self::toggle(
				'icon_fonts_block',
				__('No icons shown as squares or letters while loading', 'celeris-cache'),
				__('Icon fonts (recognized in the stylesheets of the page: their characters are reserved for icons) switch from font-display: swap to block. While their font loads, icons stay invisible for an instant instead of appearing as squares or letters. Text fonts are never changed, and neither are the scores; Lighthouse and PageSpeed list these fonts in their “Font display” advice, which does not count in the score. Check the icons of your pages after enabling it (menu arrows, buttons, social networks).', 'celeris-cache'),
				__('Icon fonts keep their font-display: icons may appear for an instant as squares or letters while their font loads.', 'celeris-cache')
			);
			?>
		</div>

		<div class="cel-card">
			<div class="cel-card-header">
				<h3><?php esc_html_e('Locally hosted fonts', 'celeris-cache'); ?></h3>
				<button type="button" class="button" data-action="fonts-clear"><span class="dashicons dashicons-update"></span> <?php esc_html_e('Download again', 'celeris-cache'); ?></button>
			</div>
			<ul class="cel-checks" data-fonts-list></ul>
			<p class="description" data-fonts-empty hidden><?php esc_html_e('No font hosted yet. Once the option is enabled, the Google Fonts of each page are downloaded during the first visit.', 'celeris-cache'); ?></p>
		</div>

		<div class="cel-card">
			<?php
			self::listField(
				'preload_fonts',
				__('Preload fonts', 'celeris-cache'),
				__('One font file address per line (woff2 recommended). Preloading fonts used at the top of the page avoids a flash of unstyled text. Preload only 1 to 3 fonts: each one delays the rest of the page.', 'celeris-cache'),
				'/wp-content/themes/my-theme/fonts/my-font.woff2'
			);
			self::listField(
				'preconnect_domains',
				__('Preconnect to external domains', 'celeris-cache'),
				__('One domain per line. The browser opens the connection early, saving a few hundred milliseconds on the first resource loaded from it (fonts, statistics, CDN).', 'celeris-cache'),
				'https://cdn.example.com'
			);
			?>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Éléments de la base de données : titre et explication.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function databaseItems(): array
	{
		return [
			'revisions'          => [__('Old revisions', 'celeris-cache'), __('Copies of each content saved at every update. The most recent ones are kept (see below), as well as automatic saves in progress.', 'celeris-cache')],
			'auto_drafts'        => [__('Automatic drafts', 'celeris-cache'), __('Created when “Add new” is opened without saving. Only those older than 7 days; orders are never deleted.', 'celeris-cache')],
			'trashed_posts'      => [__('Content in the trash', 'celeris-cache'), __('Pages, posts and other contents in the trash for more than 7 days. Orders, and contents of disabled plugins, are never deleted.', 'celeris-cache')],
			'spam_comments'      => [__('Spam comments', 'celeris-cache'), __('Comments marked as spam for more than 15 days.', 'celeris-cache')],
			'trashed_comments'   => [__('Comments in the trash', 'celeris-cache'), __('Comments in the trash for more than 7 days.', 'celeris-cache')],
			'expired_transients' => [__('Expired transients', 'celeris-cache'), __('Temporary data stored by plugins, left in the database after expiry.', 'celeris-cache')],
			'orphan_meta'        => [__('Orphaned metadata', 'celeris-cache'), __('Data attached to contents or comments that no longer exist.', 'celeris-cache')],
			'optimize_tables'    => [__('Optimise the tables', 'celeris-cache'), __('Recovers the space left by deletions, on tables under 200 MB. May briefly lock a table: run it manually, at quiet hours.', 'celeris-cache')],
		];
	}

	/**
	 * Maintenance : base de données et Heartbeat.
	 */
	private static function maintenance(): void
	{
		self::sectionStart('maintenance');
		$items = self::databaseItems();
		?>
		<h3 class="cel-subtitle"><?php esc_html_e('Database cleanup', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<p class="cel-notice-inline">
				<span class="dashicons dashicons-warning"></span>
				<?php esc_html_e('Deletions are permanent. Make a backup of the database before a first cleanup.', 'celeris-cache'); ?>
			</p>

			<table class="cel-db-table">
				<tbody>
					<?php foreach ($items as $key => [$title, $help]) : ?>
						<tr>
							<td class="cel-db-check"><input type="checkbox" id="cel-db-<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($key); ?>" data-db-select <?php checked(in_array($key, \Celeris\Maintenance\DatabaseCleaner::DEFAULT_AUTO_ITEMS, true)); ?>></td>
							<td>
								<label for="cel-db-<?php echo esc_attr($key); ?>"><strong><?php echo esc_html($title); ?></strong></label>
								<small><?php echo esc_html($help); ?></small>
							</td>
							<td class="cel-db-count"><span class="cel-count" data-db-count="<?php echo esc_attr($key); ?>">…</span></td>
							<td class="cel-cell-actions"><button type="button" class="button button-small" data-action="db-clean-one" data-item="<?php echo esc_attr($key); ?>"><?php esc_html_e('Clean', 'celeris-cache'); ?></button></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<div class="cel-buttons">
				<button type="button" class="button button-primary" data-action="db-clean"><span class="dashicons dashicons-trash"></span> <?php esc_html_e('Clean the selection', 'celeris-cache'); ?></button>
				<button type="button" class="button" data-action="db-refresh"><span class="dashicons dashicons-update"></span> <?php esc_html_e('Refresh', 'celeris-cache'); ?></button>
				<span class="cel-muted" data-db-last></span>
			</div>
		</div>

		<div class="cel-card">
			<?php
			self::number(
				'db_revisions_keep',
				__('Revisions to keep', 'celeris-cache'),
				__('Number of most recent revisions kept for each content when cleaning, so that you can still go back. 0 = delete all revisions.', 'celeris-cache'),
				0,
				100,
				__('per content', 'celeris-cache')
			);
			?>
			<div class="cel-field cel-field-stacked">
				<div class="cel-field-text">
					<span class="cel-field-title"><?php esc_html_e('Automatic cleanup', 'celeris-cache'); ?></span>
					<p><?php esc_html_e('Runs at night (around 3 a.m., site time) with the items ticked below.', 'celeris-cache'); ?></p>
				</div>
				<div class="cel-choices cel-choices-compact" role="radiogroup" aria-label="<?php esc_attr_e('Automatic cleanup', 'celeris-cache'); ?>">
					<?php
					$frequencies = [
						'off'    => __('Disabled', 'celeris-cache'),
						'daily'  => __('Every day', 'celeris-cache'),
						'weekly' => __('Every week', 'celeris-cache'),
					];
					foreach ($frequencies as $value => $label) :
						?>
						<label class="cel-choice">
							<input type="radio" name="cel-db_auto" value="<?php echo esc_attr($value); ?>" data-setting="db_auto">
							<span><strong><?php echo esc_html($label); ?></strong></span>
						</label>
					<?php endforeach; ?>
				</div>
				<div class="cel-checkbox-list">
					<?php foreach (array_intersect_key($items, array_flip(\Celeris\Maintenance\DatabaseCleaner::AUTO_ITEMS)) as $key => [$title]) : ?>
						<label><input type="checkbox" value="<?php echo esc_attr($key); ?>" data-setting="db_auto_items" data-multi> <?php echo esc_html($title); ?></label>
					<?php endforeach; ?>
				</div>
				<p class="description" data-db-next></p>
			</div>
		</div>

		<div class="cel-card">
			<h3><?php esc_html_e('Options loaded on every page', 'celeris-cache'); ?></h3>
			<p><?php esc_html_e('WordPress loads these options on every request that is not served from the cache. Above about 800 KB, the site slows down: the largest options often come from plugins that are no longer used.', 'celeris-cache'); ?></p>
			<p class="cel-autoload-total" data-autoload-total></p>
			<table class="widefat striped cel-table-failures">
				<tbody data-autoload-body></tbody>
			</table>
		</div>

		<h3 class="cel-subtitle"><?php esc_html_e('Heartbeat', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<p class="cel-intro"><?php esc_html_e('As long as a page is open, WordPress contacts the server at regular intervals (every 15 seconds in the editor, 60 seconds elsewhere), each time loading the whole site. Slowing it down noticeably reduces the server load when several people work in the administration.', 'celeris-cache'); ?></p>
			<?php
			self::heartbeatChoice(
				'heartbeat_admin',
				__('Administration', 'celeris-cache'),
				__('Notifications, session expiry warning, some plugins (orders, security).', 'celeris-cache'),
				true
			);
			self::heartbeatChoice(
				'heartbeat_editor',
				__('Content editor', 'celeris-cache'),
				__('Automatic saving and the warning when two people edit the same content: Heartbeat can only be slowed down here, never disabled.', 'celeris-cache'),
				false
			);
			self::heartbeatChoice(
				'heartbeat_front',
				__('Public site', 'celeris-cache'),
				__('Rarely useful: only a few plugins (live chat, notifications) use it on the public site.', 'celeris-cache'),
				true
			);
			?>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Choix du comportement de Heartbeat pour un contexte.
	 */
	private static function heartbeatChoice(string $field, string $title, string $description, bool $allowDisable): void
	{
		$choices = [
			'default' => __('Unchanged', 'celeris-cache'),
			'reduce'  => __('Slowed down (every 2 minutes)', 'celeris-cache'),
		];
		if ($allowDisable) {
			$choices['disable'] = __('Disabled', 'celeris-cache');
		}
		?>
		<div class="cel-field cel-field-stacked">
			<div class="cel-field-text">
				<span class="cel-field-title"><?php echo esc_html($title); ?></span>
				<p><?php echo esc_html($description); ?></p>
			</div>
			<div class="cel-choices cel-choices-compact" role="radiogroup" aria-label="<?php echo esc_attr($title); ?>">
				<?php foreach ($choices as $value => $label) : ?>
					<label class="cel-choice">
						<input type="radio" name="cel-<?php echo esc_attr($field); ?>" value="<?php echo esc_attr($value); ?>" data-setting="<?php echo esc_attr($field); ?>">
						<span><strong><?php echo esc_html($label); ?></strong></span>
					</label>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Règles avancées.
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function rules(array $settings): void
	{
		self::sectionStart('rules');

		$automaticPaths = Config::automaticExcludedPaths();
		$automaticTypes = array_values(array_diff(
			array_unique(array_merge(Purger::globalPostTypes(), Purger::sharedContentTypes())),
			$settings['purge_all_post_types']
		));
		$customTypes    = get_post_types(['_builtin' => false, 'public' => true], 'names');
		sort($customTypes);
		?>
		<h3 class="cel-subtitle"><?php esc_html_e('Exclusions', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<?php
			self::listField(
				'excluded_paths',
				__('Never cache these URLs', 'celeris-cache'),
				__('One path per line, relative to the site root. Regular expressions are allowed: /my-page/(.*) excludes the page and its sub-pages.', 'celeris-cache'),
				"/my-page/\n/members/(.*)",
				$automaticPaths,
				__('Excluded automatically:', 'celeris-cache')
			);
			self::listField(
				'optimize_excluded_paths',
				__('Never optimise these URLs', 'celeris-cache'),
				__('Same format. On these pages, no optimisation is applied (scripts, CSS, media, fonts), for logged-in users too. Use it for pages that submit a form or redirect automatically with JavaScript (payment, punchout, external connection).', 'celeris-cache'),
				"/my-auto-submit-page/\n/connect/(.*)"
			);
			self::listField(
				'rejected_cookies',
				__('Never cache when these cookies are present', 'celeris-cache'),
				__('One cookie name (or beginning of a name) per line. Visitors with one of these cookies always get a fresh page.', 'celeris-cache'),
				'my_plugin_session_',
				Config::defaultRejectedCookies(),
				__('Always included:', 'celeris-cache')
			);
			self::listField(
				'ignored_query_params',
				__('Ignored query parameters', 'celeris-cache'),
				__('URLs containing only these parameters (marketing tracking) are served from the cache. Any other parameter bypasses the cache.', 'celeris-cache'),
				'utm_source'
			);
			self::toggle(
				'ignore_session_nocache',
				__('Cache pages when a plugin starts an empty PHP session', 'celeris-cache'),
				__('PHP sends a “no-store” header as soon as a session is started, even when it is empty. When the session contains no data, the page is the same for everyone and can be cached. Pages whose session contains data are never cached.', 'celeris-cache'),
				__('Pages for which PHP sends this header are never cached, even if the session is empty.', 'celeris-cache')
			);
			?>
		</div>

		<h3 class="cel-subtitle"><?php esc_html_e('Automatic clearing', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<p class="cel-intro"><?php esc_html_e('When content is published or updated, its page, the home page, its archives and its translations are cleared automatically. Menus, widgets, theme and plugin changes clear the whole cache, as do the elements shared by several pages (headers, blocks, templates, forms of the theme or of a builder, i.e. content without a page of its own) and the theme options saved in the administration.', 'celeris-cache'); ?></p>
			<?php
			self::listField(
				'always_purge_urls',
				__('Always clear these URLs', 'celeris-cache'),
				__('One address or path per line. These pages are cleared whenever any content is updated, e.g. a page listing the latest products.', 'celeris-cache'),
				'/news/'
			);
			self::listField(
				'purge_all_post_types',
				__('Content types that clear the whole cache', 'celeris-cache'),
				__('One content type identifier per line, for content displayed on many pages that has a page of its own (content without a page of its own is already handled).', 'celeris-cache'),
				'my_footer',
				$automaticTypes,
				__('Already handled:', 'celeris-cache'),
				$customTypes === [] ? '' : sprintf(
					/* translators: %s: list of content type identifiers. */
					__('Content types on this site: %s', 'celeris-cache'),
					implode(', ', $customTypes)
				)
			);
			?>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Diagnostic d'une URL.
	 */
	private static function diagnostic(): void
	{
		self::sectionStart('diagnostic');
		?>
		<div class="cel-card">
			<p class="cel-intro"><?php esc_html_e('Checks the cache rules for a page, whether a cached copy exists, then requests the page twice as an anonymous visitor to see if it is really served from the cache.', 'celeris-cache'); ?></p>
			<div class="cel-inline">
				<input type="text" class="large-text" placeholder="<?php echo esc_attr(home_url('/')); ?>" data-diagnose-url>
				<button type="button" class="button button-primary" data-action="diagnose"><?php esc_html_e('Analyse', 'celeris-cache'); ?></button>
			</div>
			<div class="cel-diagnostic" data-diagnose-result hidden>
				<div class="cel-verdict" data-diagnose-verdict></div>
				<ul class="cel-checks cel-checks-detailed" data-diagnose-checks></ul>
				<div class="cel-legend">
					<p class="cel-legend-title"><?php esc_html_e('Legend', 'celeris-cache'); ?></p>
					<ul>
						<li class="is-ok"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <span><strong><?php esc_html_e('OK', 'celeris-cache'); ?></strong> &mdash; <?php esc_html_e('works as expected.', 'celeris-cache'); ?></span></li>
						<li class="is-warn"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <span><strong><?php esc_html_e('To check', 'celeris-cache'); ?></strong> &mdash; <?php esc_html_e('works only partly, or the result is uncertain: expired copy (regenerated on the next visit or by preloading), site unable to request itself, diagnostic header disabled.', 'celeris-cache'); ?></span></li>
						<li class="is-ko"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span> <span><strong><?php esc_html_e('Not cached', 'celeris-cache'); ?></strong> &mdash; <?php esc_html_e('the page is not served from the cache, for the reason given. This may be intended: exclusion rule, redirection, page reserved to logged-in users.', 'celeris-cache'); ?></span></li>
						<li class="is-info"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> <span><strong><?php esc_html_e('Information', 'celeris-cache'); ?></strong> &mdash; <?php esc_html_e('neither good nor bad: for example a copy not generated yet (it will be created on the next visit or by preloading), or a page containing security tokens.', 'celeris-cache'); ?></span></li>
					</ul>
				</div>
			</div>
		</div>

		<div class="cel-card">
			<h3><?php esc_html_e('Server environment', 'celeris-cache'); ?></h3>
			<p class="cel-intro"><?php esc_html_e('Hosting type, memory, limits of the account and memory storage, as the server itself reports them. Nothing is modified and no external service is contacted; information the host does not give access to is shown as not measurable.', 'celeris-cache'); ?></p>
			<button type="button" class="button" data-action="environment"><span class="dashicons dashicons-performance"></span> <?php esc_html_e('Analyse the server', 'celeris-cache'); ?></button>
			<div class="cel-diagnostic" data-environment-result hidden>
				<ul class="cel-checks cel-checks-detailed" data-environment-checks></ul>
				<p class="description" data-environment-date></p>
				<div class="cel-legend">
					<p class="cel-legend-title"><?php esc_html_e('Legend', 'celeris-cache'); ?></p>
					<ul>
						<li class="is-ok"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <span><strong><?php esc_html_e('OK', 'celeris-cache'); ?></strong> &mdash; <?php esc_html_e('favourable to the speed of the site.', 'celeris-cache'); ?></span></li>
						<li class="is-warn"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <span><strong><?php esc_html_e('To check', 'celeris-cache'); ?></strong> &mdash; <?php esc_html_e('may slow the site down or limit what Celeris can do; the text says what to do (often a request to the host).', 'celeris-cache'); ?></span></li>
						<li class="is-info"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> <span><strong><?php esc_html_e('Information', 'celeris-cache'); ?></strong> &mdash; <?php esc_html_e('what the server reports, neither good nor bad; “not measurable” means the host does not give access to it, which is common on shared hosting.', 'celeris-cache'); ?></span></li>
					</ul>
				</div>
			</div>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Outils.
	 */
	private static function tools(): void
	{
		self::sectionStart('tools');
		?>
		<div class="cel-card">
			<h3><?php esc_html_e('nginx configuration (optional)', 'celeris-cache'); ?></h3>
			<p><?php esc_html_e('Without these rules, cached pages are served by PHP, which is already fast. With them, nginx serves cached pages directly without starting PHP. On Apache, nothing to do.', 'celeris-cache'); ?></p>
			<ol class="cel-steps">
				<li>
					<?php esc_html_e('Add this block inside the server { } block of the site:', 'celeris-cache'); ?>
					<div class="cel-code">
						<pre data-copy-source="nginx-server"><?php echo esc_html(Nginx::serverSnippet()); ?></pre>
						<button type="button" class="button button-small" data-action="copy" data-copy="nginx-server"><span class="dashicons dashicons-clipboard"></span> <?php esc_html_e('Copy', 'celeris-cache'); ?></button>
					</div>
				</li>
				<li>
					<?php esc_html_e('In location / { }, replace the try_files directive with:', 'celeris-cache'); ?>
					<div class="cel-code">
						<pre data-copy-source="nginx-location"><?php echo esc_html(Nginx::locationSnippet()); ?></pre>
						<button type="button" class="button button-small" data-action="copy" data-copy="nginx-location"><span class="dashicons dashicons-clipboard"></span> <?php esc_html_e('Copy', 'celeris-cache'); ?></button>
					</div>
				</li>
				<li>
					<?php esc_html_e('Browser cache of static files (if enabled in the Cache section): add this block inside the server { } block too.', 'celeris-cache'); ?>
					<div class="cel-code">
						<pre data-copy-source="nginx-browser-cache"><?php echo esc_html(BrowserCache::nginxRules()); ?></pre>
						<button type="button" class="button button-small" data-action="copy" data-copy="nginx-browser-cache"><span class="dashicons dashicons-clipboard"></span> <?php esc_html_e('Copy', 'celeris-cache'); ?></button>
					</div>
				</li>
				<li><?php esc_html_e('Test the configuration (nginx -t), reload nginx, then check a page in the Diagnostic section.', 'celeris-cache'); ?></li>
				<li><?php esc_html_e('Enable “Serve cached pages with nginx, without PHP” in the Cache section: the rules stay inactive while it is disabled, and it turns them on and off without reloading nginx.', 'celeris-cache'); ?></li>
			</ol>
			<p class="description"><?php esc_html_e('The rules depend on the cookie exclusions: update them on the server after changing those settings.', 'celeris-cache'); ?></p>
		</div>

		<div class="cel-grid">
			<div class="cel-card">
				<h3><?php esc_html_e('Export settings', 'celeris-cache'); ?></h3>
				<p><?php esc_html_e('Download the settings of this site as a JSON file, to apply them to another site.', 'celeris-cache'); ?></p>
				<button type="button" class="button" data-action="export"><span class="dashicons dashicons-download"></span> <?php esc_html_e('Download settings', 'celeris-cache'); ?></button>
			</div>

			<div class="cel-card">
				<h3><?php esc_html_e('Import settings', 'celeris-cache'); ?></h3>
				<p><?php esc_html_e('Apply settings exported from another site (Celeris file), or from WP Rocket (Settings › Tools › Export settings). For a WP Rocket file, a preview lists what will be imported and what cannot be, before any change.', 'celeris-cache'); ?></p>
				<input type="file" accept=".json,application/json" data-import-file hidden>
				<button type="button" class="button" data-action="import"><span class="dashicons dashicons-upload"></span> <?php esc_html_e('Choose a file…', 'celeris-cache'); ?></button>
			</div>

			<div class="cel-card">
				<h3><?php esc_html_e('Repair installation', 'celeris-cache'); ?></h3>
				<p><?php esc_html_e('Reinstalls the advanced-cache.php drop-in, the WP_CACHE constant and the cache configuration, then clears the cache. Useful after deactivating another caching plugin.', 'celeris-cache'); ?></p>
				<button type="button" class="button" data-action="repair"><span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e('Repair installation', 'celeris-cache'); ?></button>
			</div>

			<div class="cel-card">
				<h3><?php esc_html_e('Reset settings', 'celeris-cache'); ?></h3>
				<p><?php esc_html_e('Restores the default settings. Exclusions and rules you added are lost.', 'celeris-cache'); ?></p>
				<button type="button" class="button cel-button-danger" data-action="reset"><span class="dashicons dashicons-image-rotate"></span> <?php esc_html_e('Reset', 'celeris-cache'); ?></button>
			</div>
		</div>

		<div class="cel-card cel-import-report" data-import-report hidden>
			<div class="cel-card-header">
				<h3><?php esc_html_e('Import of WP Rocket settings', 'celeris-cache'); ?></h3>
				<span class="cel-buttons cel-buttons-inline">
					<button type="button" class="button button-primary" data-action="import-rocket-apply"><span class="dashicons dashicons-yes"></span> <?php esc_html_e('Apply these settings', 'celeris-cache'); ?></button>
					<button type="button" class="button" data-action="import-rocket-cancel"><?php esc_html_e('Close', 'celeris-cache'); ?></button>
				</span>
			</div>
			<p class="cel-notice-inline" data-import-summary></p>

			<h4 data-import-imported-title></h4>
			<table class="widefat striped cel-table-import">
				<thead><tr><th><?php esc_html_e('WP Rocket option', 'celeris-cache'); ?></th><th><?php esc_html_e('Celeris setting', 'celeris-cache'); ?></th><th><?php esc_html_e('Value', 'celeris-cache'); ?></th></tr></thead>
				<tbody data-import-imported></tbody>
			</table>

			<h4 class="cel-import-skipped-title" data-import-skipped-title></h4>
			<table class="widefat striped cel-table-import" data-import-skipped-table>
				<thead><tr><th><?php esc_html_e('WP Rocket option', 'celeris-cache'); ?></th><th><?php esc_html_e('Why it was not imported', 'celeris-cache'); ?></th></tr></thead>
				<tbody data-import-skipped></tbody>
			</table>

			<p class="description" data-import-secrets hidden></p>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Core Web Vitals : mesures des visiteurs et priorité à l'image principale.
	 */
	private static function vitals(): void
	{
		self::sectionStart('vitals');
		?>
		<div class="cel-card">
			<?php
			self::toggle(
				'vitals_enabled',
				__('Measure the Core Web Vitals of visitors', 'celeris-cache'),
				__('A small script, never delayed, measures the loading (LCP), the responsiveness (INP) and the visual stability (CLS) of each visit, as Google does, and sends them to this site only when the visitor leaves the page. No cookie, no IP address, no identifier, no external service; measurements are deleted after 28 days. Logged-in users are not measured. Add the text proposed in Settings › Privacy to the privacy policy.', 'celeris-cache'),
				__('Nothing is measured and no script is added to the pages.', 'celeris-cache')
			);
			self::number(
				'vitals_sample',
				__('Visits measured', 'celeris-cache'),
				__('Share of the visits that are measured. Lower it on a site with a lot of traffic: at most 5,000 measurements are saved per day.', 'celeris-cache'),
				1,
				100,
				'%'
			);
			self::toggle(
				'lcp_priority',
				__('Load the main image first', 'celeris-cache'),
				__('The main image of each page (largest element displayed, LCP) is loaded first. Without measurements, it is guessed in the first screen (from the start of the content to the first subtitle): first large image, or background image of a section. With the measurement enabled, the image observed at visitors replaces this guess once known (largest element in at least half of the visits, 5 minimum). An image tag receives fetchpriority="high" and is never lazy loaded; a background image is preloaded from the head of the page. Nothing changes if the theme or WordPress already gives priority to an image. A measured image is used only if the page already contains it and it is hosted on the site or on a domain listed in “Connect early to these domains”. Applied when the page is regenerated.', 'celeris-cache'),
				__('The main image is loaded with the priority set by the browser, the theme and WordPress: it may appear later.', 'celeris-cache')
			);
			?>
		</div>

		<div class="cel-card">
			<div class="cel-card-header">
				<h3><?php esc_html_e('Results of the last 28 days', 'celeris-cache'); ?></h3>
				<span class="cel-buttons cel-buttons-inline">
					<button type="button" class="button" data-action="vitals-refresh"><span class="dashicons dashicons-update"></span> <?php esc_html_e('Refresh', 'celeris-cache'); ?></button>
					<button type="button" class="button" data-action="vitals-clear"><span class="dashicons dashicons-trash"></span> <?php esc_html_e('Delete the measurements', 'celeris-cache'); ?></button>
				</span>
			</div>
			<p data-vitals-state></p>
			<div class="cel-vitals-site" data-vitals-site></div>
			<table class="widefat striped cel-table-vitals" data-vitals-table hidden>
				<thead>
					<tr>
						<th><?php esc_html_e('Page', 'celeris-cache'); ?></th>
						<th><?php esc_html_e('Device', 'celeris-cache'); ?></th>
						<th><?php esc_html_e('Visits', 'celeris-cache'); ?></th>
						<th>LCP</th>
						<th>INP</th>
						<th>CLS</th>
					</tr>
				</thead>
				<tbody data-vitals-pages></tbody>
			</table>
			<p class="description"><?php esc_html_e('Values: 75th percentile of the visits, as in the Google reports (3 visits out of 4 do at least as well). Good: LCP ≤ 2.5 s, INP ≤ 200 ms, CLS ≤ 0.1. Poor: LCP > 4 s, INP > 500 ms, CLS > 0.25. Safari does not provide these measurements: its visits are not counted.', 'celeris-cache'); ?></p>
		</div>
		<?php
		self::sectionEnd();
	}

	/**
	 * Compatibilité : modules automatiques et recettes proposées.
	 */
	private static function compat(): void
	{
		self::sectionStart('compat');

		$catalog  = \Celeris\Recipes\Catalog::all();
		$enabled  = (array) (Settings::get()['recipes_enabled'] ?? []);
		$detected = [];
		$services = [];
		$absent   = [];

		foreach ($catalog as $id => $recipe) {
			if ($recipe['type'] === 'service') {
				$services[$id] = $recipe;
			} elseif (\Celeris\Recipes\Recipes::isDetected($recipe)) {
				$detected[$id] = $recipe;
			} elseif (in_array($id, $enabled, true)) {
				$absent[$id] = $recipe;
			}
		}

		$modules  = \Celeris\Compat\Registry::detected();
		$optional = array_values(array_filter($modules, static fn(array $module): bool => $module['optional']));
		?>
		<div class="cel-card">
			<p class="cel-intro"><?php esc_html_e('For the theme and the plugins of this site, the assistant below finds on the site itself which scripts must run as soon as the page opens, whatever they are, and proposes the recipe of the site. For the external services listed further down, which cannot be detected, each switch optimizes the service: enabled (the default), it is optimized like the rest of the site; if the site uses the service and it does not work as expected, disable the switch: its recipe is then applied, an exception that keeps out of the optimization what the service needs. Save, then check your pages. Enabling a switch again removes exactly what its recipe added; the values you typed are never changed.', 'celeris-cache'); ?></p>
				<p class="description"><?php esc_html_e('Each switch says what happens when it is enabled and when it is disabled: the line that stands out is its current state. The label next to the name gives what disabling it costs in speed. A change applies once the settings are saved.', 'celeris-cache'); ?></p>
		</div>

		<?php self::assistant(); ?>

		<?php self::keptRecipes(); ?>

		<h3 class="cel-subtitle"><?php esc_html_e('Automatic modules', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<p class="description"><?php esc_html_e('Active as soon as their plugin is present: they protect what must never go wrong (personal pages, cart, forms).', 'celeris-cache'); ?></p>
			<?php if ($modules === []) : ?>
				<p class="cel-muted"><?php esc_html_e('None for this site.', 'celeris-cache'); ?></p>
			<?php else : ?>
				<p class="cel-chips">
					<?php foreach ($modules as $module) : ?>
						<code<?php echo $module['active'] ? '' : ' class="cel-module-off"'; ?>><?php echo esc_html($module['label']); ?><?php echo $module['active'] ? '' : ' — ' . esc_html__('disabled', 'celeris-cache'); ?></code>
					<?php endforeach; ?>
				</p>
				<?php foreach ($optional as $module) : ?>
					<div class="cel-field">
						<div class="cel-field-text">
							<label class="cel-field-title" for="cel-module-<?php echo esc_attr($module['id']); ?>">
								<?php
								/* translators: %s: module name. */
								printf(esc_html__('%s module (can be disabled for tests)', 'celeris-cache'), esc_html($module['label']));
								?>
							</label>
							<p class="description"><?php esc_html_e('Keep it enabled. Disable it only to compare the site with and without this module: its exclusions are then no longer applied; check that the consent banner still appears as soon as the page opens, without any interaction, and enable it again after the tests.', 'celeris-cache'); ?></p>
						</div>
						<div class="cel-field-control">
							<label class="cel-switch">
								<input type="checkbox" id="cel-module-<?php echo esc_attr($module['id']); ?>" value="<?php echo esc_attr($module['id']); ?>" data-setting="compat_disabled" data-multi data-invert>
								<span class="cel-switch-slider" aria-hidden="true"></span>
							</label>
						</div>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>

		<?php // Recettes de plugins ou de thèmes : plus livrées avec Celeris, seulement ajoutées par le filtre celeris_recipes. ?>
		<?php if ($detected !== []) : ?>
			<h3 class="cel-subtitle"><?php esc_html_e('Recipes for the plugins and theme of this site', 'celeris-cache'); ?></h3>
			<div class="cel-card">
				<?php foreach ($detected as $recipe) : ?>
					<?php self::recipeRow($recipe); ?>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<h3 class="cel-subtitle"><?php esc_html_e('Common services', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<p class="description"><?php esc_html_e('External services that cannot be detected: disable a switch only if the site uses the service and it does not work as expected once optimized.', 'celeris-cache'); ?></p>
			<?php foreach ($services as $recipe) : ?>
				<?php self::recipeRow($recipe); ?>
			<?php endforeach; ?>
		</div>

		<?php if ($absent !== []) : ?>
			<h3 class="cel-subtitle"><?php esc_html_e('Recipes applied without effect', 'celeris-cache'); ?></h3>
			<div class="cel-card">
				<p class="description"><?php esc_html_e('Their plugin or theme is not active on this site: they do nothing, and work again if it comes back.', 'celeris-cache'); ?></p>
				<?php foreach ($absent as $recipe) : ?>
					<?php self::recipeRow($recipe); ?>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php
		$errors = \Celeris\Recipes\Catalog::errors();
		if ($errors !== []) :
			?>
			<div class="cel-card">
				<p class="cel-notice-inline"><span class="dashicons dashicons-warning"></span> <?php esc_html_e('Invalid recipes, ignored:', 'celeris-cache'); ?></p>
				<?php foreach ($errors as $source => $messages) : ?>
					<p class="cel-chips"><strong><?php echo esc_html((string) $source); ?></strong>
						<?php foreach ($messages as $message) : ?>
							<code><?php echo esc_html($message); ?></code>
						<?php endforeach; ?>
					</p>
				<?php endforeach; ?>
			</div>
			<?php
		endif;

		self::sectionEnd();
	}

	/**
	 * Ajouts conservés des recettes de thèmes et de plugins retirées du
	 * catalogue (Recipes::KEPT_OPTION), avec le bouton pour les supprimer.
	 */
	private static function keptRecipes(): void
	{
		$kept = \Celeris\Recipes\Recipes::kept();
		if ($kept['adds'] === [] && $kept['conditional'] === []) {
			return;
		}

		$labels = self::recipeFieldLabels();
		?>
		<h3 class="cel-subtitle"><?php esc_html_e('Kept from the removed recipes', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<p><?php esc_html_e('Celeris no longer ships recipes for themes and plugins: the assistant above finds on the site itself what must run as soon as the page opens. What the recipes applied on this site added is kept as is, so that nothing changes on the site.', 'celeris-cache'); ?></p>
			<p class="description"><?php esc_html_e('To do once: run the assistant with “Start from scratch” ticked, save its result as the recipe of the site and apply it (switch disabled), save, check your pages, then delete what is kept below.', 'celeris-cache'); ?></p>
			<p class="cel-chips"><span><?php esc_html_e('Removed recipes:', 'celeris-cache'); ?></span>
				<?php foreach ($kept['recipes'] as $id) : ?>
					<code><?php echo esc_html((string) $id); ?></code>
				<?php endforeach; ?>
			</p>
			<?php foreach ($kept['adds'] as $field => $values) : ?>
				<p class="cel-chips"><span><?php echo esc_html($labels[$field] ?? (string) $field); ?></span>
					<?php foreach ((array) $values as $value) : ?>
						<code><?php echo esc_html((string) $value); ?></code>
					<?php endforeach; ?>
				</p>
			<?php endforeach; ?>
			<?php foreach ($kept['conditional'] as $entry) : ?>
				<p class="cel-chips"><span><?php esc_html_e('Only on the pages that contain:', 'celeris-cache'); ?></span>
					<?php foreach ((array) ($entry['markers'] ?? []) as $marker) : ?>
						<code><?php echo esc_html((string) $marker); ?></code>
					<?php endforeach; ?>
				</p>
				<?php foreach ((array) ($entry['adds'] ?? []) as $field => $values) : ?>
					<p class="cel-chips cel-chips-nested"><span><?php echo esc_html($labels[$field] ?? (string) $field); ?></span>
						<?php foreach ((array) $values as $value) : ?>
							<code><?php echo esc_html((string) $value); ?></code>
						<?php endforeach; ?>
					</p>
				<?php endforeach; ?>
			<?php endforeach; ?>
			<p><button type="button" class="button-link button-link-delete" data-kept-delete><?php esc_html_e('Delete what is kept from the removed recipes', 'celeris-cache'); ?></button></p>
		</div>
		<?php
	}

	/**
	 * Assistant de compatibilité : analyse des pages et recette du site.
	 */
	private static function assistant(): void
	{
		$recipe = \Celeris\Recipes\Assistant::recipe();
		?>
		<h3 class="cel-subtitle"><?php esc_html_e('Assistant: scripts not to delay', 'celeris-cache'); ?></h3>
		<div class="cel-card cel-assistant" data-assistant>
			<?php if (empty(Settings::get()['delay_js'])) : ?>
				<p class="cel-notice-inline"><span class="dashicons dashicons-info"></span> <?php esc_html_e('“Delay scripts until the first interaction” is disabled (CSS and JavaScript section): no script is delayed, so this assistant has nothing to find. Enable it first.', 'celeris-cache'); ?></p>
			<?php endif; ?>

			<div class="cel-assistant-intro">
				<p><strong><?php esc_html_e('What is it for?', 'celeris-cache'); ?></strong>
					<?php esc_html_e('When scripts are delayed until the first interaction, the site gets faster, but some elements may stay invisible or frozen until the visitor moves the mouse: slideshow, animations, carousel, map, form… The assistant finds by itself which scripts must run as soon as the page opens.', 'celeris-cache'); ?></p>
				<ol class="cel-assistant-steps">
					<li><?php esc_html_e('Tick the pages to check: one per kind of page of the site is proposed (home page, article, product, page with a form or a slideshow…). Add others if needed.', 'celeris-cache'); ?></li>
					<li><?php esc_html_e('Click “Analyze”. Each page is opened in a frame below, twice, without any interaction: without, then with delayed scripts. Elements that disappear or move, and JavaScript errors, are compared.', 'celeris-cache'); ?></li>
					<li><?php esc_html_e('If differences are found, the assistant tries again, keeping some scripts, until it finds those responsible. Save the result as the recipe of the site, apply it (switch disabled), save the settings and check your pages.', 'celeris-cache'); ?></li>
				</ol>
				<p class="description"><?php esc_html_e('Nothing changes on the site before you apply the recipe. About one minute per page: keep this tab open. Only the display without interaction is compared: also check menus and forms.', 'celeris-cache'); ?></p>
			</div>

			<fieldset class="cel-assistant-pages">
				<legend class="cel-field-title"><?php esc_html_e('Pages to analyze', 'celeris-cache'); ?></legend>
				<?php foreach (\Celeris\Recipes\Assistant::suggestedPages() as $index => $page) : ?>
					<label class="cel-assistant-page-choice">
						<input type="checkbox" value="<?php echo esc_url($page['url']); ?>" data-assistant-page data-label="<?php echo esc_attr($page['label']); ?>" checked>
						<span><strong><?php echo esc_html($page['label']); ?></strong> <code><?php echo esc_html((string) wp_parse_url($page['url'], PHP_URL_PATH) ?: '/'); ?></code></span>
					</label>
				<?php endforeach; ?>
				<label class="cel-field-title cel-assistant-other" for="cel-assistant-urls"><?php esc_html_e('Other pages (one address per line)', 'celeris-cache'); ?></label>
				<textarea id="cel-assistant-urls" class="large-text code" rows="3" data-assistant-urls placeholder="<?php echo esc_attr(home_url('/contact/')); ?>"></textarea>
				<p class="description" data-assistant-estimate></p>
			</fieldset>

			<p>
				<label><input type="checkbox" data-assistant-bare> <?php esc_html_e('Start from scratch: ignore the recipes already applied', 'celeris-cache'); ?></label>
				<span class="description cel-assistant-bare-help"><?php esc_html_e('To check which scripts are really needed, for example to replace broad recipes with a shorter list. Then enable the switches of those recipes again.', 'celeris-cache'); ?></span>
			</p>
			<p>
				<button type="button" class="button button-primary" data-assistant-run><?php esc_html_e('Analyze', 'celeris-cache'); ?></button>
				<button type="button" class="button" data-assistant-stop hidden><?php esc_html_e('Stop', 'celeris-cache'); ?></button>
			</p>
			<div class="cel-assistant-progress" data-assistant-progress hidden><span data-assistant-bar></span></div>
			<p class="cel-assistant-status" data-assistant-status role="status" aria-live="polite"></p>
			<div class="cel-assistant-stage" data-assistant-stage hidden></div>
			<div class="cel-assistant-result" data-assistant-result hidden></div>
			<?php
			$watch = \Celeris\Recipes\UpdateWatch::state();
			$date  = static fn(int $time): string => wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $time);
			?>
			<p class="description cel-update-watch">
				<?php if ($watch['baseline'] === []) : ?>
					<?php esc_html_e('After each update of the theme or of a plugin, Celeris reads the pages again (without a browser) and warns you if new scripts appeared. The next completed analysis is used as the reference.', 'celeris-cache'); ?>
				<?php else : ?>
					<?php
					/* translators: 1: date, 2: number of scripts. */
					printf(esc_html__('Watching updates: reference taken on %1$s (%2$d scripts in the analyzed pages).', 'celeris-cache'), esc_html($date($watch['baseline_date'])), count($watch['baseline']));
					if ($watch['checked'] > 0) {
						echo ' ';
						if ($watch['new_scripts'] === []) {
							/* translators: %s: date. */
							printf(esc_html__('Last check after an update: %s, no new script.', 'celeris-cache'), esc_html($date($watch['checked'])));
						} else {
							/* translators: 1: date, 2: number of scripts. */
							printf(esc_html__('Last check after an update: %1$s, %2$d new scripts: run the analysis again.', 'celeris-cache'), esc_html($date($watch['checked'])), count($watch['new_scripts']));
						}
					}
					?>
				<?php endif; ?>
			</p>
		</div>

		<?php if ($recipe !== null) : ?>
			<div class="cel-card">
				<div class="cel-field cel-recipe">
					<div class="cel-field-text">
						<label class="cel-field-title" for="cel-recipe-site"><?php esc_html_e('Recipe of the site', 'celeris-cache'); ?><?php if ($recipe['keywords'] !== []) : ?> <?php self::speedBadge('slower'); ?><?php endif; ?></label>
						<p>
							<?php
							/* translators: %s: date. */
							printf(esc_html__('Proposed by the assistant on %s, from the pages listed below. To apply it, disable its switch, save, then check your pages (menus, forms, sliders).', 'celeris-cache'), esc_html(wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $recipe['date'])));
							?>
						</p>
						<?php if ($recipe['keywords'] === []) : ?>
							<p class="cel-muted"><?php esc_html_e('No script needs to be kept out of the delay on the analyzed pages.', 'celeris-cache'); ?></p>
						<?php else : ?>
							<?php self::recipeStates(__('These scripts wait for the visitor’s first gesture, like the others: the differences found by the assistant come back (elements invisible or frozen until the first gesture).', 'celeris-cache'), __('The scripts below run as soon as the page opens: the elements found by the assistant (slideshow, animations, map…) display without waiting. They run on every page.', 'celeris-cache')); ?>
							<p class="cel-chips">
								<span><?php esc_html_e('Scripts never delayed:', 'celeris-cache'); ?></span>
								<?php foreach ($recipe['keywords'] as $keyword) : ?>
									<code><?php echo esc_html($keyword); ?></code>
								<?php endforeach; ?>
							</p>
						<?php endif; ?>
						<?php foreach ((array) ($recipe['report']['pages'] ?? []) as $page) : ?>
							<details class="cel-assistant-page">
								<summary><?php echo esc_html((string) $page['url']); ?></summary>
								<?php foreach ((array) $page['details'] as $line) : ?>
									<p class="description"><?php echo esc_html((string) $line); ?></p>
								<?php endforeach; ?>
							</details>
						<?php endforeach; ?>
						<p><button type="button" class="button-link button-link-delete" data-assistant-delete><?php esc_html_e('Delete the recipe of the site', 'celeris-cache'); ?></button></p>
					</div>
					<?php if ($recipe['keywords'] !== []) : ?>
						<div class="cel-field-control">
							<label class="cel-switch">
								<input type="checkbox" id="cel-recipe-site" value="<?php echo esc_attr(\Celeris\Recipes\Assistant::RECIPE_ID); ?>" data-setting="recipes_enabled" data-multi data-invert>
								<span class="cel-switch-slider" aria-hidden="true"></span>
							</label>
						</div>
					<?php endif; ?>
				</div>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Une recette : interrupteur, description, ajouts et vérification.
	 *
	 * @param array<string, mixed> $recipe
	 */
	private static function recipeRow(array $recipe): void
	{
		$id     = 'cel-recipe-' . $recipe['id'];
		$labels = self::recipeFieldLabels();
		// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralText -- textes des recettes, traduits dans le fichier .po.
		$summary = __((string) $recipe['summary'], 'celeris-cache');
		$without = $recipe['without'] !== '' ? __((string) $recipe['without'], 'celeris-cache') : '';
		$name    = __((string) $recipe['name'], 'celeris-cache');
		// phpcs:enable
		$unchecked = $recipe['type'] !== 'service' && \Celeris\Recipes\Recipes::isNewerThanVerified($recipe);
		// Version plus récente, mais déjà contrôlée sur ce site par l'assistant de compatibilité.
		$checkedOnSite = $unchecked ? \Celeris\Recipes\Recipes::checkedOnSite($recipe) : null;
		?>
		<div class="cel-field cel-recipe">
			<div class="cel-field-text">
				<label class="cel-field-title" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($name); ?> <?php self::speedBadge((string) $recipe['speed']); ?></label>
				<?php self::recipeStates($without, $summary); ?>
				<?php if ($unchecked && $checkedOnSite !== null) : ?>
					<p class="cel-recipe-checked"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
						<?php
						/* translators: 1: date, 2: installed version. */
						printf(esc_html__('Checked on this site by the compatibility assistant on %1$s, with version %2$s.', 'celeris-cache'), esc_html(wp_date((string) get_option('date_format'), $checkedOnSite)), esc_html(\Celeris\Recipes\Recipes::installedVersion($recipe)));
						?>
					</p>
				<?php elseif ($unchecked) : ?>
					<p class="cel-recipe-warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<?php
						/* translators: 1: installed version, 2: checked version. */
						printf(esc_html__('Version %1$s is installed, the recipe was checked with %2$s: if you apply it (switch disabled), check your pages, for example with the compatibility assistant above (the analysis must be run with the recipe applied).', 'celeris-cache'), esc_html(\Celeris\Recipes\Recipes::installedVersion($recipe)), esc_html((string) $recipe['verified']['version']));
						?>
					</p>
				<?php endif; ?>
				<details class="cel-recipe-details">
					<summary><?php esc_html_e('Technical details', 'celeris-cache'); ?></summary>
					<?php foreach ($recipe['adds'] as $field => $values) : ?>
						<p class="cel-chips">
							<span><?php echo esc_html($labels[$field] ?? $field); ?></span>
							<?php foreach ($values as $value) : ?>
								<code><?php echo esc_html((string) $value); ?></code>
							<?php endforeach; ?>
						</p>
					<?php endforeach; ?>
					<?php if ($recipe['pages_containing'] !== []) : ?>
						<p class="cel-chips">
							<span><?php esc_html_e('Only on the pages that contain:', 'celeris-cache'); ?></span>
							<?php foreach ($recipe['pages_containing'] as $marker) : ?>
								<code><?php echo esc_html((string) $marker); ?></code>
							<?php endforeach; ?>
						</p>
					<?php endif; ?>
					<p class="description">
						<?php
						if ($recipe['type'] === 'service') {
							/* translators: %s: date. */
							printf(esc_html__('Checked on %s.', 'celeris-cache'), esc_html(mysql2date((string) get_option('date_format'), (string) $recipe['verified']['date'])));
						} else {
							/* translators: %s: version number. */
							printf(esc_html__('Checked with version %s.', 'celeris-cache'), esc_html((string) $recipe['verified']['version']));
						}
						?>
					</p>
				</details>
			</div>
			<div class="cel-field-control">
				<label class="cel-switch">
					<input type="checkbox" id="<?php echo esc_attr($id); ?>" value="<?php echo esc_attr((string) $recipe['id']); ?>" data-setting="recipes_enabled" data-multi data-invert>
					<span class="cel-switch-slider" aria-hidden="true"></span>
				</label>
			</div>
		</div>
		<?php
	}

	/**
	 * Ce qui se passe interrupteur activé (optimisé, recette non appliquée),
	 * puis désactivé (recette appliquée). La ligne de l'état actuel de
	 * l'interrupteur est mise en avant (feuille de style, :has).
	 */
	private static function recipeStates(string $enabled, string $disabled): void
	{
		?>
		<?php if ($enabled !== '') : ?>
			<p class="cel-recipe-state cel-recipe-on"><strong><?php esc_html_e('Enabled (optimized):', 'celeris-cache'); ?></strong> <?php echo esc_html($enabled); ?></p>
		<?php endif; ?>
		<?php if ($disabled !== '') : ?>
			<p class="cel-recipe-state cel-recipe-off"><strong><?php esc_html_e('Disabled (recipe applied):', 'celeris-cache'); ?></strong> <?php echo esc_html($disabled); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Effet d'une recette sur la vitesse.
	 */
	private static function speedBadge(string $speed): void
	{
		$badges = [
			'faster' => ['cel-speed-faster', __('If disabled: faster display', 'celeris-cache'), __('Disabling it (applying the recipe) makes the page appear earlier.', 'celeris-cache')],
			'light'  => ['cel-speed-light', __('If disabled: no noticeable cost', 'celeris-cache'), __('Disabling it (applying the recipe) does not noticeably slow the page down.', 'celeris-cache')],
			'slower' => ['cel-speed-slower', __('If disabled: slightly less fast', 'celeris-cache'), __('Disabling it (applying the recipe) runs scripts while the page loads: a little less speed gain, in exchange for a page that works without waiting.', 'celeris-cache')],
		];
		if (!isset($badges[$speed])) {
			return;
		}
		[$class, $label, $title] = $badges[$speed];
		?>
		<span class="cel-speed <?php echo esc_attr($class); ?>" title="<?php echo esc_attr($title); ?>"><?php echo esc_html($label); ?></span>
		<?php
	}

	/**
	 * Noms des réglages qu'une recette peut compléter.
	 *
	 * @return array<string, string>
	 */
	private static function recipeFieldLabels(): array
	{
		return [
			'delay_js_exclusions' => __('Scripts never delayed:', 'celeris-cache'),
			'js_exclusions'       => __('Scripts not to defer:', 'celeris-cache'),
			'css_exclusions'      => __('Stylesheets not to minify:', 'celeris-cache'),
			'css_async'           => __('Stylesheets loaded without blocking:', 'celeris-cache'),
			'lazyload_exclusions' => __('Never lazy-loaded:', 'celeris-cache'),
			'rucss_safelist'      => __('Classes always kept:', 'celeris-cache'),
			'lazy_render_markers' => __('Sections always drawn:', 'celeris-cache'),
		];
	}

	/**
	 * Valeurs ajoutées à un réglage par les recettes activées, sous ce réglage.
	 */
	private static function recipeChips(string $field): void
	{
		$groups = [
			[\Celeris\Recipes\Recipes::added($field), __('Added by the recipes applied (Compatibility):', 'celeris-cache')],
			[\Celeris\Recipes\Recipes::added($field, true), __('Added by the recipes applied, only on some pages (Compatibility):', 'celeris-cache')],
		];

		foreach ($groups as [$values, $label]) {
			if ($values === []) {
				continue;
			}
			?>
			<p class="cel-chips">
				<span><?php echo esc_html($label); ?></span>
				<?php foreach ($values as $value) : ?>
					<code><?php echo esc_html($value); ?></code>
				<?php endforeach; ?>
			</p>
			<?php
		}
	}

	/**
	 * Début d'une section : titre et description.
	 */
	private static function sectionStart(string $id): void
	{
		$section = self::sections()[$id];
		printf(
			'<section class="cel-section" id="cel-section-%1$s" data-section="%1$s" hidden><h2 class="cel-section-title"><span class="dashicons %2$s"></span> %3$s</h2><p class="cel-section-description">%4$s</p>',
			esc_attr($id),
			esc_attr($section['icon']),
			esc_html($section['title']),
			esc_html($section['description'])
		);
	}

	private static function sectionEnd(): void
	{
		echo '</section>';
	}

	/**
	 * Option booléenne affichée comme un interrupteur. Avec $disabled : ce que
	 * fait le réglage activé, puis désactivé ; la ligne de l'état actuel de
	 * l'interrupteur est mise en avant (feuille de style, :has). Avec $invert :
	 * interrupteur activé = réglage à false (titre écrit dans le sens « activé
	 * optimise », pour un réglage enregistré dans l'autre sens).
	 */
	private static function toggle(string $field, string $title, string $description, string $disabled = '', bool $invert = false, bool $locked = false): void
	{
		$id = 'cel-' . $field;
		?>
		<div class="cel-field<?php echo $disabled !== '' ? ' cel-states' : ''; ?><?php echo $locked ? ' cel-field-locked' : ''; ?>">
			<div class="cel-field-text">
				<label class="cel-field-title" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($title); ?></label>
				<?php if ($disabled === '') : ?>
					<p><?php echo esc_html($description); ?></p>
				<?php else : ?>
					<p class="cel-recipe-state cel-recipe-on"><strong><?php esc_html_e('When enabled:', 'celeris-cache'); ?></strong> <?php echo esc_html($description); ?></p>
					<p class="cel-recipe-state cel-recipe-off"><strong><?php esc_html_e('When disabled:', 'celeris-cache'); ?></strong> <?php echo esc_html($disabled); ?></p>
				<?php endif; ?>
			</div>
			<div class="cel-field-control">
				<label class="cel-switch">
					<input type="checkbox" id="<?php echo esc_attr($id); ?>" data-setting="<?php echo esc_attr($field); ?>"<?php echo $invert ? ' data-invert' : ''; ?><?php echo $locked ? ' disabled' : ''; ?>>
					<span class="cel-switch-slider" aria-hidden="true"></span>
				</label>
			</div>
		</div>
		<?php
	}

	/**
	 * Serveur qui ne lit pas les .htaccess : le service par Apache n'est pas
	 * affiché (forcé à « non » à l'enregistrement). Sous nginx, son équivalent :
	 * interrupteur (NginxServe), contrôle des règles et extraits de Nginx à
	 * ajouter une fois à sa configuration. Autre serveur : rien.
	 */
	private static function serveWithoutApache(): void
	{
		$nginx = !empty($GLOBALS['is_nginx']);
		?>
		<?php if ($nginx) : ?>
			<?php
			self::toggle(
				'nginx_direct',
				__('Serve cached pages with nginx, without PHP', 'celeris-cache'),
				__('nginx sends the cached copy of a page by itself, without starting PHP: faster server response, less load. Same conditions as the cache (logged-in users, carts, parameters and excluded cookies always go through WordPress). Celeris cannot change the nginx configuration: the two extracts below are added once to the configuration of the site (or by your host), then nginx is reloaded; this switch then turns them on and off without reloading nginx. nginx does not know the age of the files: an expired copy may be served up to one hour longer, until the hourly cleanup. Copy the extracts again after changing the excluded cookies or the separate mobile cache.', 'celeris-cache'),
				__('Cached pages are served by PHP (file advanced-cache.php): slightly slower server response. The nginx rules, if installed, stay inactive.', 'celeris-cache')
			);
			?>
			<div class="cel-field">
				<div class="cel-field-text">
					<ul class="cel-checks cel-checks-detailed" data-nginx-check hidden></ul>
					<p><button type="button" class="button" data-action="nginx-check"><?php esc_html_e('Check the nginx rules', 'celeris-cache'); ?></button></p>
					<details class="cel-nginx-rules">
						<summary><?php esc_html_e('nginx rules', 'celeris-cache'); ?></summary>
						<p><?php esc_html_e('Add this block inside the server { } block of the site:', 'celeris-cache'); ?></p>
						<div class="cel-code">
							<pre data-copy-source="cache-nginx-server"><?php echo esc_html(Nginx::serverSnippet()); ?></pre>
							<button type="button" class="button button-small" data-action="copy" data-copy="cache-nginx-server"><span class="dashicons dashicons-clipboard"></span> <?php esc_html_e('Copy', 'celeris-cache'); ?></button>
						</div>
						<p><?php esc_html_e('In location / { }, replace the try_files directive with:', 'celeris-cache'); ?></p>
						<div class="cel-code">
							<pre data-copy-source="cache-nginx-location"><?php echo esc_html(Nginx::locationSnippet()); ?></pre>
							<button type="button" class="button button-small" data-action="copy" data-copy="cache-nginx-location"><span class="dashicons dashicons-clipboard"></span> <?php esc_html_e('Copy', 'celeris-cache'); ?></button>
						</div>
					</details>
				</div>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Option numérique.
	 */
	private static function number(string $field, string $title, string $description, int $min, int $max, string $unit): void
	{
		$id = 'cel-' . $field;
		?>
		<div class="cel-field">
			<div class="cel-field-text">
				<label class="cel-field-title" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($title); ?></label>
				<p><?php echo esc_html($description); ?></p>
			</div>
			<div class="cel-field-control">
				<input type="number" id="<?php echo esc_attr($id); ?>" class="small-text" min="<?php echo esc_attr((string) $min); ?>" max="<?php echo esc_attr((string) $max); ?>" data-setting="<?php echo esc_attr($field); ?>">
				<span><?php echo esc_html($unit); ?></span>
			</div>
		</div>
		<?php
	}

	/**
	 * Liste de valeurs (une par ligne), avec les valeurs automatiques en rappel.
	 *
	 * @param list<string> $automatic
	 */
	private static function listField(
		string $field,
		string $title,
		string $description,
		string $placeholder,
		array $automatic = [],
		string $automaticLabel = '',
		string $hint = ''
	): void {
		$id = 'cel-' . $field;
		?>
		<div class="cel-field cel-field-stacked">
			<div class="cel-field-text">
				<label class="cel-field-title" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($title); ?></label>
				<p><?php echo esc_html($description); ?></p>
			</div>
			<textarea id="<?php echo esc_attr($id); ?>" class="large-text code" rows="4" placeholder="<?php echo esc_attr($placeholder); ?>" data-setting="<?php echo esc_attr($field); ?>" data-list spellcheck="false" autocomplete="off" autocapitalize="off"></textarea>
			<p class="cel-field-error" data-error="<?php echo esc_attr($field); ?>" hidden></p>
			<?php if ($automatic !== []) : ?>
				<p class="cel-chips">
					<span><?php echo esc_html($automaticLabel); ?></span>
					<?php foreach ($automatic as $value) : ?>
						<code><?php echo esc_html($value); ?></code>
					<?php endforeach; ?>
				</p>
			<?php endif; ?>
			<?php if ($hint !== '') : ?>
				<p class="description"><?php echo esc_html($hint); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Logo neutre : un compteur de vitesse.
	 */
	private static function logo(): void
	{
		?>
		<svg class="cel-logo" viewBox="0 0 32 32" width="32" height="32" aria-hidden="true" focusable="false">
			<circle cx="16" cy="16" r="15" fill="currentColor"/>
			<path d="M7 20a9 9 0 1 1 18 0" fill="none" stroke="#fff" stroke-width="2.5" stroke-linecap="round"/>
			<path d="M16 20l6-7" stroke="#fff" stroke-width="2.5" stroke-linecap="round"/>
			<circle cx="16" cy="20" r="2.2" fill="#fff"/>
		</svg>
		<?php
	}
}
