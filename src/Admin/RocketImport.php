<?php
/**
 * Import des réglages exportés par WP Rocket.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Convertit un fichier d'export de WP Rocket (Réglages › Outils › Exporter)
 * en réglages Celeris, et dresse la liste de ce qui n'a pas pu être repris.
 *
 * Seules les options ayant un équivalent sont reprises ; les autres sont
 * listées avec leur raison (fonction absente, service externe, comportement
 * différent). Les clés de licence et d'API contenues dans le fichier ne sont
 * jamais enregistrées. Les réglages absents du fichier restent inchangés.
 */
final class RocketImport
{
	/** Options caractéristiques d'un export WP Rocket (au moins trois doivent être présentes). */
	private const SIGNATURE = ['cache_reject_uri', 'purge_cron_interval', 'minify_css', 'lazyload', 'manual_preload', 'exclude_css', 'defer_all_js', 'control_heartbeat'];

	/** Clés de licence, d'API et identifiants : jamais enregistrés. */
	private const SECRETS = ['secret_cache_key', 'minify_css_key', 'minify_js_key', 'consumer_key', 'consumer_email', 'secret_key', 'license', 'cloudflare_email', 'cloudflare_api_key', 'cloudflare_zone_id', 'sucury_waf_api_key'];

	/** Données internes de WP Rocket ou traitées avec une autre option : ignorées sans mention. */
	private const INTERNAL = [
		'version', 'previous_version', 'wpr-js-tips', 'cache_ssl', 'cache_mobile', 'purge_cron_unit', 'async_css_mobile',
		'delay_js_exclusions_selected_exclusions', 'cdn_state', 'cdn_type', 'cdn_cnames', 'cdn_zone', 'cdn_reject_files', 'cdn_reject_pages',
		'cloudflare_devmode', 'cloudflare_protocol_rewrite', 'cloudflare_auto_settings', 'cloudflare_old_settings',
		'performance_monitoring_schedule_frequency', 'automatic_cleanup_frequency', 'heartbeat_site_behavior', 'heartbeat_admin_behavior',
		'heartbeat_editor_behavior', 'database_revisions', 'database_auto_drafts', 'database_trashed_posts', 'database_spam_comments',
		'database_trashed_comments', 'database_all_transients', 'database_optimize_tables', 'remove_unused_css_safelist', 'critical_css',
		'exclude_inline_js', 'mobile_cache', 'do_beta',
	];

	/** Durées de WP Rocket, en secondes. */
	private const UNITS = ['MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400];

	/** @var array<string, mixed> */
	private array $rocket;

	/** @var array<string, mixed> Réglages Celeris modifiés par l'import. */
	private array $changes = [];

	/** @var list<array{option: string, label: string, setting: string, value: string, note: string}> */
	private array $imported = [];

	/** @var list<array{option: string, label: string, reason: string}> */
	private array $skipped = [];

	/** @var array<string, true> Options WP Rocket déjà traitées. */
	private array $handled = [];

	/**
	 * Le contenu ressemble à un export de WP Rocket.
	 */
	public static function isRocketExport(mixed $data): bool
	{
		if (!is_array($data) || isset($data['format'])) {
			return false;
		}

		return count(array_intersect(self::SIGNATURE, array_keys($data))) >= 3;
	}

	/**
	 * Convertit l'export et l'enregistre si demandé.
	 *
	 * @param array<string, mixed> $rocket Contenu du fichier.
	 * @param bool                 $apply  false : aperçu seulement.
	 * @return array{applied: bool, imported: list<array{option: string, label: string, setting: string, value: string, note: string}>, skipped: list<array{option: string, label: string, reason: string}>, secrets: int, version: string}
	 */
	public static function run(array $rocket, bool $apply): array
	{
		$import = new self($rocket);
		$import->convert();

		$current = Settings::get();
		$merged  = array_merge($current, $import->changes);
		unset($merged[Settings::SECTION_FIELD]);
		$clean = Settings::sanitize($merged);

		// Nettoyage automatique de la base (suppressions définitives) : jamais repris d'un fichier
		// importé, comme pour l'import Celeris ; il se règle dans la section Base de données.
		foreach (SettingsTransfer::KEPT_ON_IMPORT as $key) {
			if (array_key_exists($key, $current)) {
				$clean[$key] = $current[$key];
			}
		}

		// Valeurs refusées par la validation de Celeris (motif invalide, adresse hors du site…).
		foreach (Settings::errors() as $field => $messages) {
			foreach ($messages as $message) {
				$import->skipped[] = ['option' => $field, 'label' => __('Value refused by Celeris', 'celeris-cache'), 'reason' => $message];
			}
		}

		if ($apply) {
			update_option(Settings::OPTION, $clean);
		}

		$secrets = count(array_filter(self::SECRETS, static fn(string $key): bool => !empty($rocket[$key])));

		return [
			'applied'  => $apply,
			'imported' => $import->imported,
			'skipped'  => $import->skipped,
			'secrets'  => $secrets,
			'version'  => is_scalar($rocket['version'] ?? null) ? (string) $rocket['version'] : '',
		];
	}

	/**
	 * @param array<string, mixed> $rocket
	 */
	private function __construct(array $rocket)
	{
		$this->rocket = $rocket;
	}

	private function convert(): void
	{
		$this->cache();
		$this->files();
		$this->media();
		$this->fonts();
		$this->preload();
		$this->database();
		$this->heartbeat();
		$this->externalServices();
		$this->unknown();
	}

	/* ------------------------------------------------------------------ */
	/* Cache                                                               */
	/* ------------------------------------------------------------------ */

	private function cache(): void
	{
		// WP Rocket ajoute toujours les règles de cache navigateur (sans réglage) : même comportement.
		$this->changes['browser_cache'] = true;
		$this->imported[]               = [
			'option'  => '',
			'label'   => __('Browser caching (always applied by WP Rocket)', 'celeris-cache'),
			'setting' => __('Browser cache of static files', 'celeris-cache'),
			'value'   => __('enabled', 'celeris-cache'),
			'note'    => '',
		];

		if ($this->has('purge_cron_interval')) {
			$interval = (int) $this->rocket['purge_cron_interval'];
			$unit     = self::UNITS[(string) ($this->rocket['purge_cron_unit'] ?? 'HOUR_IN_SECONDS')] ?? 3600;
			$hours    = $interval <= 0 ? 0 : min(8760, (int) ceil($interval * $unit / 3600));
			$note     = $unit === 60 && $interval > 0 ? __('Celeris counts in hours: rounded up to the next hour.', 'celeris-cache') : '';
			$this->set('purge_cron_interval', 'lifespan_hours', $hours, __('Cache lifespan', 'celeris-cache'), $hours === 0 ? __('never expires', 'celeris-cache') : sprintf(_n('%d hour', '%d hours', $hours, 'celeris-cache'), $hours), $note);
		}

		if ($this->has('cache_reject_uri')) {
			$paths = [];
			foreach ($this->lines('cache_reject_uri') as $line) {
				$path = preg_match('#^https?://#i', $line) === 1 ? (string) wp_parse_url($line, PHP_URL_PATH) : $line;
				if ($path !== '') {
					$paths[] = $path;
				}
			}
			$this->setList('cache_reject_uri', 'excluded_paths', $paths, __('Never cache these URLs', 'celeris-cache'));
		}

		if ($this->has('cache_reject_cookies')) {
			$cookies = [];
			foreach ($this->lines('cache_reject_cookies') as $line) {
				$cookie = $this->keyword($line);
				if ($cookie !== null && preg_match('/^[A-Za-z0-9_\-.\[\]]+$/', $cookie) === 1) {
					$cookies[] = $cookie;
				} else {
					$this->skip('cache_reject_cookies', sprintf(__('Cookie pattern not supported (Celeris expects the beginning of a cookie name): %s', 'celeris-cache'), $line));
				}
			}
			$this->setList('cache_reject_cookies', 'rejected_cookies', $cookies, __('Cookies that prevent caching', 'celeris-cache'));
		}

		if ($this->has('cache_purge_pages')) {
			$urls = [];
			foreach ($this->lines('cache_purge_pages') as $line) {
				if (strpbrk($line, '()*?[]|^$\\') !== false) {
					$this->skip('cache_purge_pages', sprintf(__('Pattern not supported (Celeris expects exact addresses): %s', 'celeris-cache'), $line));
				} else {
					$urls[] = $line;
				}
			}
			$this->setList('cache_purge_pages', 'always_purge_urls', $urls, __('Always clear these addresses', 'celeris-cache'));
		}

		$this->skipIfActive('cache_reject_ua', __('Celeris does not exclude pages according to the browser (user agent).', 'celeris-cache'));
		$this->skipIfActive('cache_query_strings', __('Celeris does not cache addresses with query parameters, except the “ignored parameters” (Advanced rules), which serve the same page.', 'celeris-cache'));
		$this->skipIfActive('cache_logged_user', __('Celeris never caches pages for logged-in users (security).', 'celeris-cache'));
		if ($this->has('do_caching_mobile_files')) {
			// Sans « cache_mobile », WP Rocket ne met pas du tout les mobiles en cache : pas de version séparée.
			$separate = $this->on('do_caching_mobile_files') && (!$this->has('cache_mobile') || $this->on('cache_mobile'));
			$this->set('do_caching_mobile_files', 'cache_mobile_separate', $separate, __('Separate cache for mobile devices', 'celeris-cache'), $separate ? __('enabled', 'celeris-cache') : __('disabled', 'celeris-cache'), '');
		}
		$this->skipIfActive('cache_webp', __('Obsolete WP Rocket option: WebP images are served by WordPress or by an image plugin.', 'celeris-cache'));
	}

	/* ------------------------------------------------------------------ */
	/* CSS et JavaScript                                                   */
	/* ------------------------------------------------------------------ */

	private function files(): void
	{
		$this->setBool('minify_css', 'minify_css', __('Minify CSS', 'celeris-cache'));
		$this->setKeywords('exclude_css', 'css_exclusions', __('CSS files not minified', 'celeris-cache'));

		$this->setBool('defer_all_js', 'defer_js', __('Defer scripts', 'celeris-cache'));
		$this->setKeywords('exclude_defer_js', 'js_exclusions', __('Scripts never deferred', 'celeris-cache'));

		$this->setBool('delay_js', 'delay_js', __('Delay scripts until the first interaction', 'celeris-cache'));
		$this->setKeywords('delay_js_exclusions', 'delay_js_exclusions', __('Scripts never delayed', 'celeris-cache'));

		// L'option « emoji » de WP Rocket signifie « désactiver les emojis de WordPress ».
		$this->setBool('emoji', 'disable_emojis', __('Disable WordPress emojis', 'celeris-cache'));

		// Retrait du CSS inutilisé : calculé sur le serveur par Celeris (WP Rocket passe par ses serveurs).
		$this->setBool('remove_unused_css', 'remove_unused_css', __('Remove unused CSS (experimental)', 'celeris-cache'), $this->has('remove_unused_css') && $this->on('remove_unused_css') ? __('Calculated on your server. Check your pages after the import.', 'celeris-cache') : '');
		if ($this->has('remove_unused_css') && $this->on('remove_unused_css')) {
			$this->setSafelist();
		}
		$this->skipIfActive('async_css', __('Critical CSS requires the servers of WP Rocket. Celeris offers instead « Remove unused CSS (experimental) », calculated on your server: enable it in CSS and JavaScript, then check your pages.', 'celeris-cache'));
		// Interrupteur général de WP Rocket pour les deux options précédentes.
		$this->handled['optimize_css_delivery'] = true;

		$this->skipIfActive('minify_js', __('JavaScript minification does not exist in Celeris.', 'celeris-cache'));
		$this->skipIfActive('minify_concatenate_js', __('Combining JavaScript files does not exist in Celeris (no gain with HTTP/2).', 'celeris-cache'));
		$this->skipIfActive('exclude_js', __('Exclusions of the JavaScript minification, which does not exist in Celeris.', 'celeris-cache'));
		$this->oneClickDelayExclusions();
		$this->skipIfActive('delay_js_execution_safe_mode', __('Safe mode of the delayed scripts does not exist in Celeris: use “Scripts never delayed”.', 'celeris-cache'));
	}

	/* ------------------------------------------------------------------ */
	/* Médias                                                              */
	/* ------------------------------------------------------------------ */

	private function media(): void
	{
		$this->setBool('lazyload', 'lazyload_images', __('Lazy load images', 'celeris-cache'));
		$this->setBool('lazyload_iframes', 'lazyload_iframes', __('Lazy load iframes and videos', 'celeris-cache'));
		$this->setBool('lazyload_youtube', 'youtube_facade', __('YouTube preview image', 'celeris-cache'));
		$this->setKeywords('exclude_lazyload', 'lazyload_exclusions', __('Images never lazy loaded', 'celeris-cache'));
		$this->setBool('image_dimensions', 'image_dimensions', __('Add missing image dimensions', 'celeris-cache'));

		$this->setBool('lazyload_css_bg_img', 'lazyload_backgrounds', __('Lazy-load background images', 'celeris-cache'), $this->has('lazyload_css_bg_img') && $this->on('lazyload_css_bg_img') ? __('Celeris only lazy-loads the background images written in the style attribute of the elements, not those of the stylesheets.', 'celeris-cache') : '');
	}

	/* ------------------------------------------------------------------ */
	/* Polices                                                             */
	/* ------------------------------------------------------------------ */

	private function fonts(): void
	{
		$this->setBool('host_fonts_locally', 'google_fonts_local', __('Host Google Fonts locally', 'celeris-cache'));

		// WP Rocket regroupe les Google Fonts et ajoute font-display: swap.
		if ($this->has('minify_google_fonts') && $this->on('minify_google_fonts')) {
			$this->set('minify_google_fonts', 'google_fonts_swap', true, __('Google Fonts: text visible during loading (swap)', 'celeris-cache'), __('enabled', 'celeris-cache'), __('Celeris does not combine Google Fonts requests; it keeps the text visible during loading.', 'celeris-cache'));
		} else {
			$this->handled['minify_google_fonts'] = true;
		}

		if ($this->has('preload_fonts')) {
			$fonts = array_map(static fn(string $font): string => str_starts_with($font, '//') ? 'https:' . $font : $font, $this->lines('preload_fonts'));
			$this->setList('preload_fonts', 'preload_fonts', $fonts, __('Preload fonts', 'celeris-cache'));
		}

		if ($this->has('dns_prefetch')) {
			$domains = [];
			foreach ($this->lines('dns_prefetch') as $domain) {
				$domains[] = str_starts_with($domain, '//') ? 'https:' . $domain : (preg_match('#^https?://#i', $domain) === 1 ? $domain : 'https://' . $domain);
			}
			$this->setList('dns_prefetch', 'preconnect_domains', $domains, __('Connect early to these domains', 'celeris-cache'), __('WP Rocket only resolved the domain name (DNS prefetch); Celeris opens the connection (preconnect), which is faster.', 'celeris-cache'));
		}

		$this->skipIfActive('auto_preload_fonts', __('Celeris does not detect fonts automatically: list the fonts used at the top of the page in “Preload fonts”.', 'celeris-cache'));
	}

	/* ------------------------------------------------------------------ */
	/* Préchargement                                                       */
	/* ------------------------------------------------------------------ */

	private function preload(): void
	{
		$this->setBool('manual_preload', 'preload_enabled', __('Preload the cache', 'celeris-cache'));
		// WP Rocket relance le préchargement après chaque vidage : même comportement.
		$this->setBool('manual_preload', 'preload_auto', __('Restart preloading automatically', 'celeris-cache'));

		if ($this->has('preload_links')) {
			$mode = $this->on('preload_links') ? 'prefetch' : 'wp';
			$this->set('preload_links', 'link_preload', $mode, __('Links preloading', 'celeris-cache'), $mode === 'prefetch' ? __('on hover', 'celeris-cache') : __('WordPress default', 'celeris-cache'), '');
		}

		if ($this->has('sitemaps')) {
			$this->setList('sitemaps', 'preload_sitemaps', $this->lines('sitemaps'), __('Additional sitemaps', 'celeris-cache'));
		}

		$this->skipIfActive('preload_excluded_uri', __('Celeris preloads the published content: to keep a page out of the cache, exclude it in Advanced rules.', 'celeris-cache'));
	}

	/* ------------------------------------------------------------------ */
	/* Base de données                                                     */
	/* ------------------------------------------------------------------ */

	private function database(): void
	{
		if (!$this->has('schedule_automatic_cleanup')) {
			return;
		}

		if (!$this->on('schedule_automatic_cleanup')) {
			$this->set('schedule_automatic_cleanup', 'db_auto', 'off', __('Automatic database cleanup', 'celeris-cache'), __('disabled', 'celeris-cache'), '');
			return;
		}

		$frequency = strtolower((string) ($this->rocket['automatic_cleanup_frequency'] ?? 'weekly'));
		$schedule  = in_array($frequency, ['daily', (string) DAY_IN_SECONDS], true) ? 'daily' : 'weekly';
		$note      = in_array($frequency, ['monthly', (string) MONTH_IN_SECONDS], true) ? __('Monthly does not exist in Celeris: weekly instead.', 'celeris-cache') : '';

		$items = [];
		foreach (['database_revisions' => 'revisions', 'database_auto_drafts' => 'auto_drafts', 'database_trashed_posts' => 'trashed_posts', 'database_spam_comments' => 'spam_comments', 'database_trashed_comments' => 'trashed_comments', 'database_all_transients' => 'expired_transients'] as $option => $item) {
			if ($this->on($option)) {
				$items[] = $item;
			}
		}
		if ($this->on('database_all_transients')) {
			$note = trim($note . ' ' . __('Celeris only deletes expired transients (deleting all of them can slow down the site).', 'celeris-cache'));
		}

		$this->set('schedule_automatic_cleanup', 'db_auto', $schedule, __('Automatic database cleanup', 'celeris-cache'), $schedule === 'daily' ? __('daily', 'celeris-cache') : __('weekly', 'celeris-cache'), $note);
		$this->set('schedule_automatic_cleanup', 'db_auto_items', $items, __('Items cleaned automatically', 'celeris-cache'), $items === [] ? '—' : implode(', ', $items), '');

		if ($this->on('database_optimize_tables')) {
			$this->skip('database_optimize_tables', __('In Celeris, optimizing the tables stays manual (Maintenance section): it can lock a table for a while.', 'celeris-cache'));
		}
	}

	/* ------------------------------------------------------------------ */
	/* Heartbeat                                                           */
	/* ------------------------------------------------------------------ */

	private function heartbeat(): void
	{
		if (!$this->has('control_heartbeat')) {
			return;
		}

		$modes = ['' => 'default', 'reduce_periodicity' => 'reduce', 'disable' => 'disable'];
		$names = ['default' => __('normal', 'celeris-cache'), 'reduce' => __('reduced', 'celeris-cache'), 'disable' => __('disabled', 'celeris-cache')];
		$map   = ['heartbeat_site_behavior' => ['heartbeat_front', __('Heartbeat on the site', 'celeris-cache')], 'heartbeat_admin_behavior' => ['heartbeat_admin', __('Heartbeat in the administration', 'celeris-cache')], 'heartbeat_editor_behavior' => ['heartbeat_editor', __('Heartbeat in the editor', 'celeris-cache')]];

		foreach ($map as $option => [$setting, $label]) {
			$mode = $this->on('control_heartbeat') ? ($modes[(string) ($this->rocket[$option] ?? '')] ?? 'default') : 'default';
			$note = '';

			// Dans l'éditeur, Heartbeat protège contre les pertes de contenu : jamais désactivé.
			if ($setting === 'heartbeat_editor' && $mode === 'disable') {
				$mode = 'reduce';
				$note = __('Celeris never disables Heartbeat in the editor (autosave, editing lock): reduced instead.', 'celeris-cache');
			}

			$this->set('control_heartbeat', $setting, $mode, $label, $names[$mode], $note);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Services externes et options inconnues                              */
	/* ------------------------------------------------------------------ */

	private function externalServices(): void
	{
		$external = __('External service: Celeris uses no CDN and no external service, by design.', 'celeris-cache');
		$this->skipIfActive('cdn', $external);
		$this->skipIfActive('do_cloudflare', $external);
		$this->skipIfActive('sucury_waf_cache_sync', $external);
		$this->skipIfActive('performance_monitoring', __('Performance monitoring of WP Rocket (external service): not available in Celeris.', 'celeris-cache'));
		$this->skipIfActive('varnish_auto_purge', __('Celeris does not clear a Varnish server cache.', 'celeris-cache'));
		$this->skipIfActive('analytics_enabled', __('Anonymous statistics sent to WP Rocket: not applicable.', 'celeris-cache'));
	}

	private function unknown(): void
	{
		foreach ($this->rocket as $key => $value) {
			$key = (string) $key;
			if (isset($this->handled[$key]) || in_array($key, self::SECRETS, true) || in_array($key, self::INTERNAL, true)) {
				continue;
			}

			if ($this->isActive($value)) {
				$this->skip($key, __('Option not known by the import (more recent version of WP Rocket?): check whether Celeris has an equivalent.', 'celeris-cache'));
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Outils                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Nom de l'option tel qu'il apparaît dans WP Rocket (à défaut, sa clé).
	 */
	private static function label(string $option): string
	{
		$labels = [
			'purge_cron_interval'          => __('Cache lifespan', 'celeris-cache'),
			'cache_reject_uri'             => __('Never cache URL(s)', 'celeris-cache'),
			'cache_reject_cookies'         => __('Never cache cookies', 'celeris-cache'),
			'cache_reject_ua'              => __('Never cache user agent(s)', 'celeris-cache'),
			'cache_query_strings'          => __('Cache query string(s)', 'celeris-cache'),
			'cache_purge_pages'            => __('Always purge URL(s)', 'celeris-cache'),
			'cache_logged_user'            => __('Cache for logged-in WordPress users', 'celeris-cache'),
			'do_caching_mobile_files'      => __('Separate cache files for mobile devices', 'celeris-cache'),
			'cache_webp'                   => __('WebP compatibility', 'celeris-cache'),
			'minify_css'                   => __('Minify CSS files', 'celeris-cache'),
			'exclude_css'                  => __('Excluded CSS files', 'celeris-cache'),
			'async_css'                    => __('Load CSS asynchronously', 'celeris-cache'),
			'remove_unused_css'            => __('Remove unused CSS', 'celeris-cache'),
			'optimize_css_delivery'        => __('Optimize CSS delivery', 'celeris-cache'),
			'minify_js'                    => __('Minify JavaScript files', 'celeris-cache'),
			'minify_concatenate_js'        => __('Combine JavaScript files', 'celeris-cache'),
			'exclude_js'                   => __('Excluded JavaScript files (minification)', 'celeris-cache'),
			'defer_all_js'                 => __('Load JavaScript deferred', 'celeris-cache'),
			'exclude_defer_js'             => __('Excluded JavaScript files (deferred)', 'celeris-cache'),
			'delay_js'                     => __('Delay JavaScript execution', 'celeris-cache'),
			'delay_js_exclusions'          => __('Excluded JavaScript files (delayed)', 'celeris-cache'),
			'delay_js_exclusions_selected' => __('One-click exclusions (delayed JavaScript)', 'celeris-cache'),
			'delay_js_execution_safe_mode' => __('Safe mode (delayed JavaScript)', 'celeris-cache'),
			'emoji'                        => __('Disable emoji', 'celeris-cache'),
			'lazyload'                     => __('LazyLoad for images', 'celeris-cache'),
			'lazyload_iframes'             => __('LazyLoad for iframes and videos', 'celeris-cache'),
			'lazyload_youtube'             => __('Replace YouTube iframe with preview image', 'celeris-cache'),
			'lazyload_css_bg_img'          => __('LazyLoad for CSS background images', 'celeris-cache'),
			'exclude_lazyload'             => __('Excluded images or iframes', 'celeris-cache'),
			'image_dimensions'             => __('Add missing image dimensions', 'celeris-cache'),
			'host_fonts_locally'           => __('Self-host Google Fonts', 'celeris-cache'),
			'minify_google_fonts'          => __('Optimize Google Fonts', 'celeris-cache'),
			'preload_fonts'                => __('Preload fonts', 'celeris-cache'),
			'auto_preload_fonts'           => __('Automatic font preloading', 'celeris-cache'),
			'dns_prefetch'                 => __('Prefetch DNS requests', 'celeris-cache'),
			'manual_preload'               => __('Activate preloading', 'celeris-cache'),
			'preload_links'                => __('Enable link preloading', 'celeris-cache'),
			'preload_excluded_uri'         => __('Exclude URLs from preloading', 'celeris-cache'),
			'sitemaps'                     => __('Sitemaps for preloading', 'celeris-cache'),
			'schedule_automatic_cleanup'   => __('Automatic database cleanup', 'celeris-cache'),
			'database_optimize_tables'     => __('Optimize tables', 'celeris-cache'),
			'control_heartbeat'            => __('Control Heartbeat', 'celeris-cache'),
			'cdn'                          => __('CDN', 'celeris-cache'),
			'do_cloudflare'                => __('Cloudflare', 'celeris-cache'),
			'sucury_waf_cache_sync'        => __('Sucuri', 'celeris-cache'),
			'performance_monitoring'       => __('Performance monitoring (Rocket Insights)', 'celeris-cache'),
			'varnish_auto_purge'           => __('Varnish auto-purge', 'celeris-cache'),
			'analytics_enabled'            => __('Anonymous usage statistics', 'celeris-cache'),
		];

		return $labels[$option] ?? $option;
	}

	private function has(string $key): bool
	{
		return array_key_exists($key, $this->rocket);
	}

	private function on(string $key): bool
	{
		return !empty($this->rocket[$key]) && (string) $this->rocket[$key] !== '0';
	}

	private function isActive(mixed $value): bool
	{
		if (is_array($value)) {
			return array_filter($value, static fn($item): bool => is_scalar($item) && trim((string) $item) !== '') !== [];
		}

		return !empty($value) && (string) $value !== '0';
	}

	/**
	 * Lignes d'une option liste (tableau, ou texte avec une valeur par ligne).
	 *
	 * @return list<string>
	 */
	private function lines(string $key): array
	{
		$value = $this->rocket[$key] ?? [];
		$lines = is_array($value) ? $value : preg_split('/\R/', (string) $value);

		return array_values(array_filter(array_map(static fn($line): string => is_scalar($line) ? trim((string) $line) : '', (array) $lines), static fn(string $line): bool => $line !== ''));
	}

	/**
	 * Motif de WP Rocket ramené à un mot-clé (Celeris cherche le texte dans l'adresse) :
	 * « (.*) » et « .* » sont retirés. null si le motif reste une expression régulière.
	 */
	/**
	 * Exclusions « en un clic » du retard des scripts : l'export contient, à côté
	 * des identifiants des listes choisies, leurs motifs concrets
	 * (delay_js_exclusions_selected_exclusions). Ils sont ramenés à des mots-clés
	 * et ajoutés aux « Scripts jamais retardés ».
	 */
	private function oneClickDelayExclusions(): void
	{
		// Listes « en un clic » couvertes par une recette de Celeris : la recette est activée
		// (désactivable d'un clic, mise à jour avec Celeris) au lieu de mots-clés recopiés.
		$selected = $this->lines('delay_js_exclusions_selected');
		$recipes  = \Celeris\Recipes\Recipes::fromWpRocket($selected);

		if ($recipes['ids'] !== []) {
			$catalog = \Celeris\Recipes\Catalog::all();
			$current = (array) ($this->changes['recipes_enabled'] ?? \Celeris\Settings::get()['recipes_enabled']);
			$this->set(
				'delay_js_exclusions_selected',
				'recipes_enabled',
				array_values(array_unique(array_merge($current, $recipes['ids']))),
				__('Compatibility recipes', 'celeris-cache'),
				implode(', ', array_map(static fn(string $id): string => __((string) $catalog[$id]['name'], 'celeris-cache'), $recipes['ids'])),
				__('One-click exclusions of WP Rocket, replaced by the matching recipes of Celeris (Compatibility).', 'celeris-cache')
			);

			// Toutes les listes choisies ont leur recette : rien d'autre à reprendre.
			if (array_diff($selected, $recipes['covered']) === []) {
				return;
			}
		}

		$keywords = [];
		foreach ($this->lines('delay_js_exclusions_selected_exclusions') as $pattern) {
			// Caractères échappés (\( \. \/) : littéraux ; un autre caractère spécial non échappé : motif non repris.
			$bare = (string) preg_replace('/\\\\./', '', $pattern);
			if (strpbrk($bare, '()[]{}|?+*^$') !== false) {
				continue;
			}
			$keyword = trim((string) preg_replace('/\\\\(.)/', '$1', $pattern));
			if ($keyword !== '') {
				$keywords[] = $keyword;
			}
		}

		if ($keywords === []) {
			$this->skipIfActive('delay_js_exclusions_selected', __('Predefined exclusions of WP Rocket for some plugins: if a script must run immediately, add it to “Scripts never delayed”.', 'celeris-cache'));
			return;
		}

		$current = (array) ($this->changes['delay_js_exclusions'] ?? []);
		$this->set(
			'delay_js_exclusions_selected',
			'delay_js_exclusions',
			array_values(array_unique(array_merge($current, $keywords))),
			__('Scripts never delayed', 'celeris-cache'),
			implode(', ', $keywords),
			__('One-click exclusions of WP Rocket, converted into keywords.', 'celeris-cache')
		);
	}

	private function keyword(string $pattern): ?string
	{
		$keyword = str_replace(['(.*)', '.*'], '', $pattern);
		$keyword = trim($keyword, '^$');

		if ($keyword === '' || strpbrk($keyword, '()[]{}|?+\\*') !== false) {
			return null;
		}

		return $keyword;
	}

	/**
	 * @param mixed $value
	 */
	private function set(string $option, string $setting, $value, string $label, string $display, string $note): void
	{
		$this->handled[$option] = true;
		$this->changes[$setting] = $value;
		$this->imported[]        = ['option' => $option, 'label' => self::label($option), 'setting' => $label, 'value' => $display, 'note' => $note];
	}

	private function setBool(string $option, string $setting, string $label, string $note = ''): void
	{
		if (!$this->has($option)) {
			return;
		}

		$on = $this->on($option);
		$this->set($option, $setting, $on, $label, $on ? __('enabled', 'celeris-cache') : __('disabled', 'celeris-cache'), $note);
	}

	/**
	 * @param list<string> $values
	 */
	private function setList(string $option, string $setting, array $values, string $label, string $note = ''): void
	{
		$values = array_values(array_unique($values));

		// Liste vide dans WP Rocket : la liste de Celeris est conservée.
		if ($values === []) {
			$this->handled[$option] = true;
			return;
		}

		$this->set($option, $setting, $values, $label, $values === [] ? '—' : implode(', ', $values), $note);
	}

	/**
	 * Liste de motifs WP Rocket convertie en mots-clés ; les expressions
	 * régulières impossibles à convertir sont listées comme non reprises.
	 */
	private function setKeywords(string $option, string $setting, string $label): void
	{
		if (!$this->has($option)) {
			return;
		}

		$keywords = [];
		foreach ($this->lines($option) as $line) {
			$keyword = $this->keyword($line);
			if ($keyword === null) {
				$this->skip($option, sprintf(__('Regular expression not supported (Celeris looks for a text in the address of the file): %s', 'celeris-cache'), $line));
			} else {
				$keywords[] = $keyword;
			}
		}

		$this->setList($option, $setting, $keywords, $label);
	}

	/**
	 * Liste de sécurité du retrait du CSS inutilisé : classes et identifiants
	 * simples repris (« (.*) » final devient « * ») ; sélecteurs complexes et
	 * adresses de feuilles signalés comme non repris.
	 */
	private function setSafelist(): void
	{
		$option = 'remove_unused_css_safelist';
		if (!$this->has($option)) {
			return;
		}

		$entries = [];
		foreach ($this->lines($option) as $line) {
			$entry = (string) preg_replace('/\(\.\*\)$/', '*', trim($line));
			if (preg_match('/^[.#]?[A-Za-z0-9_-]{1,100}\*?$/', $entry) === 1) {
				$entries[] = $entry;
			} else {
				/* translators: %s: value from WP Rocket. */
				$this->skip($option, sprintf(__('Only simple classes and identifiers are kept (.name, #name, name*): %s', 'celeris-cache'), $line));
			}
		}

		$this->setList($option, 'rucss_safelist', $entries, __('Classes always kept', 'celeris-cache'));
		$this->handled[$option] = true;
	}

	private function skip(string $option, string $reason): void
	{
		$this->handled[$option] = true;
		$this->skipped[]        = ['option' => $option, 'label' => self::label($option), 'reason' => $reason];
	}

	/**
	 * Option sans équivalent : signalée seulement si elle était activée ou remplie.
	 */
	private function skipIfActive(string $option, string $reason): void
	{
		$this->handled[$option] = true;

		if ($this->has($option) && $this->isActive($this->rocket[$option])) {
			$this->skip($option, $reason);
		}
	}
}
