<?php
/**
 * Page d'administration Celeris.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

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
				__('Pages are stored as static HTML files and served instantly to visitors who are not logged in. Logged-in users, carts and checkout always get a fresh page.', 'celeris-cache')
			);
			?>
			<div class="cel-field">
				<div class="cel-field-text">
					<label class="cel-field-title" for="cel-lifespan_hours"><?php esc_html_e('Cache lifespan', 'celeris-cache'); ?></label>
					<p><?php esc_html_e('Cached pages older than this are regenerated, so that content updated outside of WordPress (stock, prices, external data) is refreshed. 0 = never expire.', 'celeris-cache'); ?></p>
				</div>
				<div class="cel-field-control">
					<input type="number" id="cel-lifespan_hours" class="small-text" min="0" max="8760" data-setting="lifespan_hours">
					<span><?php esc_html_e('hours', 'celeris-cache'); ?></span>
				</div>
			</div>
			<?php
			self::toggle(
				'debug_header',
				__('Diagnostic headers', 'celeris-cache'),
				__('Adds the X-Celeris-Cache (HIT, MISS, BYPASS) and X-Celeris-Reason headers to responses. Required by the Diagnostic section; harmless for visitors.', 'celeris-cache')
			);
			?>
		</div>
		<?php
		self::sectionEnd();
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
				<?php esc_html_e('The home page redirects anonymous visitors (site reserved to logged-in users): such pages cannot be cached, so preloading is of no use here. Pages in failure are not requested again for 24 hours.', 'celeris-cache'); ?>
			</p>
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
		</div>

		<div class="cel-card">
			<?php
			self::toggle(
				'preload_enabled',
				__('Preload the cache', 'celeris-cache'),
				__('After each clearing, pages are regenerated in the background by visiting them as an anonymous visitor, so that real visitors always get a cached page. Updated content is regenerated within a minute.', 'celeris-cache')
			);
			self::number(
				'preload_rate',
				__('Preloading speed', 'celeris-cache'),
				__('Maximum number of pages generated per minute. Lower it on a modest server, raise it on a large site.', 'celeris-cache'),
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
				__('WordPress only preloads links for visitors who are not logged in. Enable this only if no page performs an action simply by being displayed (logout, sending a cart…), or exclude those pages below.', 'celeris-cache')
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
				__('Removes comments and unnecessary spaces from the site’s stylesheets. Minified copies are stored in the cache and recreated as soon as the original file changes. Files already minified (.min.css) are left as they are.', 'celeris-cache')
			);
			self::listField(
				'css_exclusions',
				__('Stylesheets not to minify', 'celeris-cache'),
				__('One keyword per line, searched in the address and identifier of the stylesheet.', 'celeris-cache'),
				"my-plugin/css/\nstyle-id"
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
				__('Scripts are downloaded without blocking the display and run once the page is read. The order between scripts is preserved: a script is only deferred if all the scripts that depend on it can be too.', 'celeris-cache')
			);
			self::toggle(
				'defer_jquery',
				__('Also defer jQuery', 'celeris-cache'),
				__('Many themes and plugins write code directly in the page that uses jQuery immediately: deferring jQuery would break it. Only enable this if your pages work correctly afterwards.', 'celeris-cache')
			);
			self::listField(
				'js_exclusions',
				__('Scripts not to defer', 'celeris-cache'),
				__('One keyword per line, searched in the identifier (handle) and address of the script.', 'celeris-cache'),
				"slider\nmy-plugin/js/"
			);
			?>
		</div>

		<div class="cel-card">
			<?php
			self::toggle(
				'delay_js',
				__('Delay scripts until the first interaction', 'celeris-cache'),
				__('Scripts only run when the visitor scrolls, clicks, moves the mouse or presses a key. This is the most effective setting for speed scores, but also the most sensitive: content displayed by a script (slider, map, cookie banner, chat) only appears at the first interaction.', 'celeris-cache')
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
				array_merge(['data-celeris-nodelay', 'data-no-delay'], \Celeris\Optimizer\Scripts::automaticDelayExclusions()),
				__('Always respected:', 'celeris-cache')
			);
			?>
		</div>

		<h3 class="cel-subtitle"><?php esc_html_e('WordPress', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<?php
			self::toggle(
				'disable_emojis',
				__('Disable WordPress emojis', 'celeris-cache'),
				__('Removes the script and styles that WordPress adds to every page to display emojis on very old browsers. Current browsers display emojis themselves.', 'celeris-cache')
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
			<p class="cel-intro"><?php esc_html_e('These optimisations apply to every visitor, logged in or not, and to the pages stored in the cache. They rely on the browser’s native features: no extra script.', 'celeris-cache'); ?></p>
			<?php
			self::toggle(
				'lazyload_images',
				__('Lazy-load images', 'celeris-cache'),
				__('Images further down the page are only downloaded when the visitor scrolls near them. The page displays faster and uses less data.', 'celeris-cache')
			);
			self::number(
				'lazyload_skip',
				__('Images loaded immediately', 'celeris-cache'),
				__('Number of images at the top of the page (logo, banner) never lazy-loaded, so that what is visible first appears immediately.', 'celeris-cache'),
				0,
				20,
				__('first images', 'celeris-cache')
			);
			self::toggle(
				'lazyload_iframes',
				__('Lazy-load iframes', 'celeris-cache'),
				__('Embedded content (maps, videos, forms) is loaded when it approaches the screen.', 'celeris-cache')
			);
			self::toggle(
				'youtube_facade',
				__('Lightweight YouTube preview', 'celeris-cache'),
				__('Replaces each YouTube player with its thumbnail and a play button. The player (several hundred KB of scripts) is only loaded when the visitor clicks. Check the display of your videos after enabling it.', 'celeris-cache')
			);
			self::toggle(
				'image_dimensions',
				__('Add missing image dimensions', 'celeris-cache'),
				__('Adds width and height to local images that have none, so that the browser reserves their space and the page does not jump while loading.', 'celeris-cache')
			);
			self::listField(
				'lazyload_exclusions',
				__('Exclusions', 'celeris-cache'),
				__('One keyword per line, searched in the address, class and identifier of images and iframes. Matching elements are never lazy-loaded nor replaced by a preview.', 'celeris-cache'),
				"logo\nhero-banner",
				['data-no-lazy', 'no-lazy', 'skip-lazy'],
				__('Always respected:', 'celeris-cache')
			);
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
				__('Google Fonts stylesheets and font files are downloaded once onto this site. Visitors no longer contact Google: faster display and no transfer of their IP address to Google (GDPR).', 'celeris-cache')
			);
			self::toggle(
				'google_fonts_swap',
				__('Display text immediately (font-display: swap)', 'celeris-cache'),
				__('Text is displayed at once with a system font, then with the Google font as soon as it is loaded, instead of staying invisible.', 'celeris-cache')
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
			'trashed_posts'      => [__('Content in the trash', 'celeris-cache'), __('Pages, posts and products in the trash for more than 7 days. WooCommerce orders are never deleted.', 'celeris-cache')],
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
				<?php if (class_exists('WooCommerce')) : ?>
					<?php esc_html_e('WooCommerce orders are never touched.', 'celeris-cache'); ?>
				<?php endif; ?>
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
		$automaticTypes = array_values(array_diff(Purger::globalPostTypes(), $settings['purge_all_post_types']));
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
				__('PHP sends a “no-store” header as soon as a session is started, even when it is empty. When the session contains no data, the page is the same for everyone and can be cached. Pages whose session contains data are never cached.', 'celeris-cache')
			);
			?>
		</div>

		<h3 class="cel-subtitle"><?php esc_html_e('Automatic clearing', 'celeris-cache'); ?></h3>
		<div class="cel-card">
			<p class="cel-intro"><?php esc_html_e('When content is published or updated, its page, the home page, its archives and its translations are cleared automatically. Menus, widgets, theme and plugin changes clear the whole cache.', 'celeris-cache'); ?></p>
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
				__('One content type identifier per line, for content displayed on many pages (headers, footers, reusable sections).', 'celeris-cache'),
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
				<li><?php esc_html_e('Test the configuration (nginx -t), reload nginx, then check a page in the Diagnostic section.', 'celeris-cache'); ?></li>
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
				<p><?php esc_html_e('Apply settings exported from another site. The settings contained in the file replace the current ones.', 'celeris-cache'); ?></p>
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
		<?php
		self::sectionEnd();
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
	 * Option booléenne affichée comme un interrupteur.
	 */
	private static function toggle(string $field, string $title, string $description): void
	{
		$id = 'cel-' . $field;
		?>
		<div class="cel-field">
			<div class="cel-field-text">
				<label class="cel-field-title" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($title); ?></label>
				<p><?php echo esc_html($description); ?></p>
			</div>
			<div class="cel-field-control">
				<label class="cel-switch">
					<input type="checkbox" id="<?php echo esc_attr($id); ?>" data-setting="<?php echo esc_attr($field); ?>">
					<span class="cel-switch-slider" aria-hidden="true"></span>
				</label>
			</div>
		</div>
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
