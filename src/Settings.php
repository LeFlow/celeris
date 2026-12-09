<?php
/**
 * Réglages du plugin.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Lecture, valeurs par défaut et validation des réglages.
 *
 * Les réglages sont répartis en sections, une par écran d'administration.
 * Un formulaire n'envoie que les champs de sa section : les autres sont
 * conservés tels quels.
 */
final class Settings
{
	public const OPTION = 'celeris_cache_settings';

	/** Champ caché indiquant la section envoyée par le formulaire. */
	public const SECTION_FIELD = '_section';

	/** Champs de chaque section. */
	public const SECTIONS = [
		'cache' => ['enabled', 'lifespan_hours', 'cache_serve_stale', 'cache_mobile_separate', 'cache_cookieless_only', 'cache_security_headers_php', 'debug_header', 'browser_cache', 'apache_direct', 'nginx_direct'],
		'rules' => ['excluded_paths', 'optimize_excluded_paths', 'rejected_cookies', 'ignored_query_params', 'always_purge_urls', 'purge_all_post_types', 'ignore_session_nocache'],
		'media' => ['lazyload_images', 'lazyload_iframes', 'lazyload_skip', 'lazyload_exclusions', 'youtube_facade', 'image_dimensions', 'lazy_render', 'lazyload_backgrounds', 'image_format', 'image_webp_existing'],
		'fonts' => ['google_fonts_local', 'google_fonts_preload', 'google_fonts_swap', 'icon_fonts_block', 'preload_fonts', 'preconnect_domains'],
		'files' => ['minify_css', 'css_inline_max', 'remove_unused_css', 'rucss_defer_full', 'rucss_safelist', 'css_exclusions', 'css_async', 'defer_js', 'defer_jquery', 'js_exclusions', 'delay_js', 'delay_js_timeout', 'delay_js_exclusions', 'delay_js_module_exclusions', 'disable_emojis'],
		'maintenance' => ['heartbeat_admin', 'heartbeat_editor', 'heartbeat_front', 'db_revisions_keep', 'db_auto', 'db_auto_items'],
		'preload' => ['preload_enabled', 'preload_auto', 'preload_rate', 'preload_sitemaps', 'link_preload', 'link_preload_logged_in', 'link_preload_exclusions'],
		'vitals' => ['vitals_enabled', 'vitals_sample', 'lcp_priority'],
		'compat' => ['recipes_enabled', 'compat_disabled'],
	];

	/** Champs booléens. */
	private const BOOLEANS = [
		'enabled',
		'cache_mobile_separate',
		'cache_cookieless_only',
		'cache_security_headers_php',
		'cache_serve_stale',
		'image_webp_existing',
		'debug_header',
		'browser_cache',
		'apache_direct',
		'nginx_direct',
		'ignore_session_nocache',
		'lazyload_images',
		'lazyload_iframes',
		'youtube_facade',
		'image_dimensions',
		'lazy_render',
		'lazyload_backgrounds',
		'google_fonts_local',
		'google_fonts_swap',
		'google_fonts_preload',
		'icon_fonts_block',
		'preload_enabled',
		'preload_auto',
		'link_preload_logged_in',
		'minify_css',
		'remove_unused_css',
		'rucss_defer_full',
		'defer_js',
		'defer_jquery',
		'delay_js',
		'delay_js_module_exclusions',
		'disable_emojis',
		'vitals_enabled',
		'lcp_priority',
	];

	/** Nombre maximal de lignes et longueur maximale d'une ligne dans les listes. */
	private const MAX_LINES = 200;

	private const MAX_LINE_LENGTH = 500;

	/** Champs entiers : champ => [minimum, maximum]. */
	private const INTEGERS = [
		'lifespan_hours' => [0, 8760],
		'lazyload_skip'  => [0, 20],
		'css_inline_max' => [0, 50],
		'preload_rate'   => [5, 120],
		'delay_js_timeout' => [0, 30],
		'db_revisions_keep' => [0, 100],
		'vitals_sample'  => [1, 100],
	];

	/**
	 * Erreurs de validation de la dernière sauvegarde : champ => messages.
	 *
	 * @var array<string, list<string>>
	 */
	private static array $errors = [];

	/**
	 * Erreurs de validation de la dernière sauvegarde.
	 *
	 * @return array<string, list<string>>
	 */
	public static function errors(): array
	{
		return self::$errors;
	}

	/**
	 * Mémorise une erreur de validation (et la signale au Settings API s'il est chargé).
	 */
	private static function addError(string $field, string $message): void
	{
		self::$errors[$field][] = $message;

		if (function_exists('add_settings_error')) {
			add_settings_error(self::OPTION, 'celeris-' . $field, $message);
		}
	}

	/**
	 * Valeurs par défaut.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array
	{
		return [
			'enabled'                => true,
			'lifespan_hours'         => 10,
			'cache_mobile_separate'  => false,
			// Pages enregistrées seulement pour une requête sans cookie (désactivé par défaut).
			'cache_cookieless_only'  => false,
			// Pages avec en-têtes de sécurité servies par PHP même avec Apache ou nginx (désactivé par défaut).
			'cache_security_headers_php' => false,
			'cache_serve_stale'      => false,
			// Désactivés par défaut (1.36.0) : la section Diagnostic les obtient avec la clé du site.
			'debug_header'           => false,
			'browser_cache'          => true,
			'apache_direct'          => false,
			'nginx_direct'           => false,
			'excluded_paths'         => [],
			'optimize_excluded_paths' => [],
			'rejected_cookies'       => [],
			'ignored_query_params'   => [
				'utm_source',
				'utm_medium',
				'utm_campaign',
				'utm_term',
				'utm_content',
				'utm_id',
				'gclid',
				'gbraid',
				'wbraid',
				'fbclid',
				'msclkid',
				'mc_cid',
				'mc_eid',
				'_ga',
				'_gl',
			],
			'always_purge_urls'      => [],
			'purge_all_post_types'   => [],
			'ignore_session_nocache' => true,
			'lazyload_images'        => true,
			'lazyload_iframes'       => true,
			'lazyload_skip'          => 2,
			'lazyload_exclusions'    => [],
			'youtube_facade'         => false,
			'image_dimensions'       => true,
			'lazy_render'            => false,
			'lazyload_backgrounds'   => false,
			'image_format'           => 'original',
			'image_webp_existing'    => false,
			'google_fonts_local'     => false,
			'google_fonts_swap'      => true,
			'google_fonts_preload'   => true,
			'icon_fonts_block'       => false,
			'preload_fonts'          => [],
			'preconnect_domains'     => [],
			'preload_enabled'        => true,
			'preload_auto'           => true,
			'preload_rate'           => 45,
			'preload_sitemaps'       => [],
			'link_preload'           => 'wp',
			'link_preload_logged_in' => false,
			'link_preload_exclusions' => [],
			'minify_css'             => false,
			'css_inline_max'         => 10,
			'remove_unused_css'      => false,
			'rucss_defer_full'       => false,
			'rucss_safelist'         => [],
			'css_exclusions'         => [],
			'css_async'              => [],
			'defer_js'               => false,
			'defer_jquery'           => false,
			'js_exclusions'          => [],
			'delay_js'               => false,
			'delay_js_timeout'       => 0,
			'delay_js_exclusions'    => [],
			'delay_js_module_exclusions' => true,
			'disable_emojis'         => true,
			'heartbeat_admin'        => 'reduce',
			'heartbeat_editor'       => 'reduce',
			'heartbeat_front'        => 'disable',
			'db_revisions_keep'      => 5,
			'db_auto'                => 'off',
			'db_auto_items'          => \Celeris\Maintenance\DatabaseCleaner::DEFAULT_AUTO_ITEMS,
			'vitals_enabled'         => false,
			'vitals_sample'          => 100,
			'lcp_priority'           => true,
			'recipes_enabled'        => [],
			'compat_disabled'        => [],
		];
	}

	/**
	 * Réglages enregistrés, complétés par les valeurs par défaut.
	 *
	 * Mémorisés pour la requête : ils sont lus à chaque page par l'optimiseur.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array
	{
		static $cache = null;
		static $raw   = null;

		$stored = get_option(self::OPTION, []);

		// L'option a pu changer pendant la requête (enregistrement, import).
		if ($cache === null || $raw !== $stored) {
			$raw   = $stored;
			$cache = self::normalize(is_array($stored) ? $stored : []);
		}

		return $cache;
	}

	/**
	 * Validation des données envoyées (callback de register_setting).
	 *
	 * Seuls les champs de la section indiquée sont modifiés. Sans section
	 * (import d'un fichier de réglages), tous les champs sont repris.
	 *
	 * @param mixed $input Données brutes.
	 * @return array<string, mixed>
	 */
	public static function sanitize(mixed $input): array
	{
		$input        = is_array($input) ? $input : [];
		$current      = self::get();
		self::$errors = [];
		$section = isset($input[self::SECTION_FIELD]) ? (string) $input[self::SECTION_FIELD] : '';

		if (isset(self::SECTIONS[$section])) {
			// Formulaire d'une section : une case décochée n'est pas envoyée, elle vaut donc « non ».
			foreach (self::SECTIONS[$section] as $field) {
				$current[$field] = self::sanitizeField($field, $input[$field] ?? null);
			}

			return $current;
		}

		// Interface, import : seuls les champs fournis sont modifiés, les autres
		// (ex. options ajoutées depuis un ancien export) gardent leur valeur.
		foreach (array_merge(...array_values(self::SECTIONS)) as $field) {
			if (array_key_exists($field, $input)) {
				$current[$field] = self::sanitizeField($field, $input[$field]);
			}
		}

		return $current;
	}

	/**
	 * Validation d'un champ.
	 */
	private static function sanitizeField(string $field, mixed $value): mixed
	{
		if (in_array($field, self::BOOLEANS, true)) {
			// « false », « 0 », « off » valent non (fichier d'import modifié à la main).
			return is_bool($value) ? $value : (filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false);
		}

		if (isset(self::INTEGERS[$field])) {
			[$min, $max] = self::INTEGERS[$field];

			// Borné avant conversion : « 1e400 » donne le maximum, pas 0.
			$number = is_numeric($value) ? (float) $value : (float) self::defaults()[$field];

			return (int) max($min, min($max, $number));
		}

		switch ($field) {
			case 'heartbeat_admin':
			case 'heartbeat_front':
				return in_array($value, \Celeris\Maintenance\Heartbeat::MODES, true) ? $value : 'default';

			case 'heartbeat_editor':
				// Jamais coupé dans l'éditeur (sauvegarde automatique, verrous de modification).
				return in_array($value, ['default', 'reduce'], true) ? $value : 'default';

			case 'db_auto':
				return in_array($value, \Celeris\Maintenance\DatabaseCleaner::SCHEDULES, true) ? $value : 'off';

			case 'db_auto_items':
				return array_values(array_intersect(\Celeris\Maintenance\DatabaseCleaner::AUTO_ITEMS, is_array($value) ? array_map('strval', $value) : self::lines($value)));

			case 'image_format':
				return in_array($value, \Celeris\Optimizer\ImageFormats::CHOICES, true) ? $value : 'original';

			case 'link_preload':
				return in_array($value, \Celeris\Preload\LinkPreload::MODES, true) ? $value : 'wp';

			case 'link_preload_exclusions':
				// Motifs d'URL relatifs à la racine du site, * comme joker.
				return self::matching($value, '#^/[A-Za-z0-9_\-./*%]{0,200}$#');

			case 'preload_sitemaps':
			case 'always_purge_urls':
				// Les chemins relatifs restent relatifs : un export reste valable sur un autre site.
				$urls = [];
				foreach (self::lines($value) as $line) {
					$url = self::urlOrPath($line);
					if ($url === '') {
						continue;
					}

					// Seules les adresses de ce site sont utiles (et sûres : aucune requête vers un autre serveur).
					$host = (string) wp_parse_url($url, PHP_URL_HOST);
					$full = str_starts_with($url, '//') ? (string) wp_parse_url(home_url(), PHP_URL_SCHEME) . ':' . $url : $url;
					if ($host !== '' && !Urls::isOwnUrl($full)) {
						/* translators: %s: address. */
						self::addError($field, sprintf(__('Address outside this site ignored: %s', 'celeris-cache'), $url));
						continue;
					}

					$urls[] = $url;
				}
				return array_values(array_unique($urls));

			case 'rucss_safelist':
				// Classes ou identifiants (« . » ou « # » facultatif), « * » final pour un préfixe.
				return self::matching($value, '/^[.#]?[A-Za-z0-9_\-:\/]{1,100}\*?$/');

			case 'lazyload_exclusions':
			case 'css_exclusions':
			case 'css_async':
			case 'js_exclusions':
			case 'delay_js_exclusions':
				// Mots-clés recherchés dans la balise (src, classe, id…) : pas de chevrons.
				return self::matching($value, '/^[^<>"]{1,200}$/');

			case 'preload_fonts':
				$urls = [];
				foreach (self::lines($value) as $url) {
					$url = self::urlOrPath($url);
					if ($url === '' || preg_match('/\.(woff2?|ttf|otf)(\?.*)?$/i', $url) !== 1) {
						/* translators: %s: invalid font address. */
						self::addError($field, sprintf(__('Not a font file (woff2, woff, ttf, otf), ignored: %s', 'celeris-cache'), $url !== '' ? $url : '…'));
						continue;
					}

					$urls[] = $url;
				}
				return array_values(array_unique($urls));

			case 'preconnect_domains':
				$origins = [];
				foreach (self::lines($value) as $domain) {
					if (!str_contains($domain, '//')) {
						$domain = 'https://' . $domain;
					}

					$parts = wp_parse_url($domain);
					if (
						!is_array($parts) || empty($parts['host'])
						|| !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
						|| preg_match('/^[a-z0-9.-]+$/i', (string) $parts['host']) !== 1
					) {
						/* translators: %s: invalid domain. */
						self::addError($field, sprintf(__('Invalid domain ignored: %s', 'celeris-cache'), $domain));
						continue;
					}

					$origins[] = ($parts['scheme'] ?? 'https') . '://' . strtolower((string) $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
				}
				return array_values(array_unique($origins));

			case 'excluded_paths':
			case 'optimize_excluded_paths':
				$paths = [];
				foreach (self::lines($value) as $path) {
					if (!str_starts_with($path, '/')) {
						$path = '/' . $path;
					}

					if (!Config::isValidPattern($path)) {
						/* translators: %s: invalid URL pattern. */
						self::addError($field, sprintf(__('Invalid excluded URL pattern ignored: %s', 'celeris-cache'), $path));
						continue;
					}

					$paths[] = $path;
				}
				return array_values(array_unique($paths));

			case 'rejected_cookies':
			case 'ignored_query_params':
				return self::matching($value, '/^[A-Za-z0-9_\-.\[\]]+$/');

			case 'purge_all_post_types':
				return self::matching($value, '/^[a-z0-9_\-]{1,20}$/');

			case 'compat_disabled':
				// Identifiants de modules de compatibilité facultatifs désactivés pour des essais (Registry::id()).
				return self::matching($value, '/^[a-z0-9_\-]{1,40}$/');

			case 'recipes_enabled':
				// Identifiants de recettes (dossier recipes/) ; une recette absente du catalogue est sans effet.
				$ids = is_array($value) ? array_map('strval', $value) : self::lines($value);
				return array_values(array_unique(array_filter($ids, static fn(string $id): bool => preg_match('/^[a-z0-9][a-z0-9-]{1,63}$/', $id) === 1)));

		}

		return null;
	}

	/**
	 * Chemin relatif au site (gardé tel quel) ou adresse http(s) complète.
	 */
	private static function urlOrPath(string $value): string
	{
		if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
			return (string) preg_replace('#[^A-Za-z0-9_\-./~%?=&+:@]#', '', $value);
		}

		return esc_url_raw($value, ['http', 'https']);
	}

	/**
	 * Adresse complète d'une valeur de réglage : un chemin relatif est complété
	 * avec l'adresse de ce site.
	 */
	public static function resolveUrl(string $value): string
	{
		return str_starts_with($value, '/') && !str_starts_with($value, '//') ? home_url($value) : $value;
	}

	/**
	 * Complète et type des réglages déjà enregistrés.
	 *
	 * Le type de chaque champ suit celui de sa valeur par défaut ; les clés
	 * inconnues (anciennes versions) sont ignorées.
	 *
	 * @param array<string, mixed> $stored
	 * @return array<string, mixed>
	 */
	private static function normalize(array $stored): array
	{
		$settings = [];

		foreach (self::defaults() as $field => $default) {
			$value = $stored[$field] ?? $default;

			$settings[$field] = match (true) {
				is_bool($default) => (bool) $value,
				is_int($default)  => is_numeric($value) ? (int) $value : $default,
				is_array($default) => self::stringList($value),
				default           => (string) $value,
			};
		}

		// Choix fermés : contrôlés aussi pour une écriture directe de l'option (WP-CLI, autre code).
		foreach (['link_preload', 'image_format', 'heartbeat_admin', 'heartbeat_editor', 'heartbeat_front', 'db_auto', 'db_auto_items'] as $field) {
			$settings[$field] = self::sanitizeField($field, $settings[$field]);
		}
		foreach (self::INTEGERS as $field => [$min, $max]) {
			$settings[$field] = max($min, min($max, (int) $settings[$field]));
		}

		return $settings;
	}

	/**
	 * Lignes d'un champ qui respectent un motif.
	 *
	 * @return list<string>
	 */
	private static function matching(mixed $value, string $regex): array
	{
		$lines = array_filter(self::lines($value), static fn(string $line): bool => preg_match($regex, $line) === 1);

		return array_values(array_unique($lines));
	}

	/**
	 * Découpe un champ texte multiligne (ou une liste) en lignes non vides.
	 *
	 * @return list<string>
	 */
	private static function lines(mixed $value): array
	{
		if (is_array($value)) {
			// Valeurs simples seulement : un tableau imbriqué (import piégé) est ignoré.
			$value = implode("\n", array_map('strval', array_filter($value, 'is_scalar')));
		} elseif (!is_scalar($value)) {
			return [];
		}

		$lines = preg_split('/\R/', (string) $value) ?: [];
		$lines = array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== '' && strlen($line) <= self::MAX_LINE_LENGTH);

		// Taille bornée : les listes sont relues à chaque requête.
		return array_slice(array_values($lines), 0, self::MAX_LINES);
	}

	/**
	 * @return list<string>
	 */
	private static function stringList(mixed $value): array
	{
		if (!is_array($value)) {
			return [];
		}

		return array_values(array_filter(array_map('strval', $value), static fn(string $item): bool => $item !== ''));
	}
}
