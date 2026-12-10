<?php
/**
 * Chemins du plugin et fichier de configuration lu par le drop-in.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

use Celeris\Engine\Request;

defined('ABSPATH') || exit;

/**
 * Le drop-in tourne avant WordPress : il ne peut pas lire les options en
 * base. Le plugin écrit donc un fichier PHP qui renvoie un tableau, un par
 * hôte, dans wp-content/celeris-cache-config/.
 */
final class Config
{
	/** Cookies qui interdisent toujours le cache (préfixes). */
	private const DEFAULT_REJECTED_COOKIES = [
		'wordpress_logged_in_',
		'wp-postpass_',
		'comment_author_',
	];

	/**
	 * Cookies toujours exclus, quels que soient les réglages.
	 *
	 * @return list<string>
	 */
	public static function defaultRejectedCookies(): array
	{
		return self::DEFAULT_REJECTED_COOKIES;
	}

	/**
	 * Chemins exclus automatiquement par les modules de compatibilité.
	 *
	 * @return list<string>
	 */
	public static function automaticExcludedPaths(): array
	{
		return array_values(array_map('strval', (array) apply_filters('celeris_cache_excluded_paths', [])));
	}

	/**
	 * Dossier racine du cache de pages.
	 */
	public static function cacheDir(): string
	{
		return trailingslashit(WP_CONTENT_DIR) . 'cache/celeris/';
	}

	/**
	 * Dossier des fichiers de configuration du drop-in.
	 */
	public static function configDir(): string
	{
		return trailingslashit(WP_CONTENT_DIR) . 'celeris-cache-config/';
	}

	/**
	 * Dossier des classes du moteur, chargées par le drop-in.
	 */
	public static function engineDir(): string
	{
		return CELERIS_CACHE_PATH . 'src/Engine/';
	}

	/**
	 * Hôte du site, tel qu'enregistré dans l'option « home ».
	 *
	 * L'option brute est lue volontairement : home_url() est filtrée par les
	 * plugins multilingues.
	 */
	public static function host(): string
	{
		return Request::normalizeHost((string) wp_parse_url((string) get_option('home'), PHP_URL_HOST));
	}

	/**
	 * Chemin de la racine du site (« / » ou « /sous-dossier/ »).
	 */
	public static function homePath(): string
	{
		$path = (string) wp_parse_url((string) get_option('home'), PHP_URL_PATH);

		return '/' . trim($path, '/') . ($path !== '' && trim($path, '/') !== '' ? '/' : '');
	}

	/**
	 * Dossier de cache propre à l'hôte du site.
	 */
	public static function hostCacheDir(): string
	{
		return self::cacheDir() . self::host() . '/';
	}

	/**
	 * Vérifie qu'un motif d'URL (expression régulière partielle) est valide.
	 */
	public static function isValidPattern(string $pattern): bool
	{
		if (str_contains($pattern, '#')) {
			return false;
		}

		// Le motif doit être valide seul (parenthèses équilibrées : « /a)|(.* » est refusé),
		// et dans son groupe, y compris sur une longue adresse (retours arrière explosifs).
		set_error_handler(static fn(): bool => true);
		$alone = preg_match('#' . $pattern . '#', '');
		restore_error_handler();

		return $alone !== false && self::regexWorks('#^(?:' . $pattern . ')$#i');
	}

	/**
	 * Construit la configuration lue par le drop-in.
	 *
	 * @return array<string, mixed>
	 */
	public static function build(): array
	{
		$settings = Settings::get();

		/**
		 * Chemins exclus du cache, relatifs à la racine du site.
		 * Expressions régulières partielles, ex. « /panier/(.*) ».
		 *
		 * @param list<string> $paths
		 */
		$paths = (array) apply_filters('celeris_cache_excluded_paths', $settings['excluded_paths']);
		$paths = array_values(array_filter(array_unique(array_map('strval', $paths)), [self::class, 'isValidPattern']));

		/**
		 * Cookies (préfixes) dont la présence interdit le cache.
		 *
		 * @param list<string> $cookies
		 */
		// Nom de cookie de connexion personnalisé (constante LOGGED_IN_COOKIE de wp-config.php).
		$defaults = self::DEFAULT_REJECTED_COOKIES;
		if (defined('LOGGED_IN_COOKIE') && is_string(LOGGED_IN_COOKIE) && LOGGED_IN_COOKIE !== '' && !str_starts_with(LOGGED_IN_COOKIE, 'wordpress_logged_in_')) {
			$defaults[] = LOGGED_IN_COOKIE;
		}
		// Même chose pour le cookie des contenus protégés par mot de passe (constante PASS_COOKIE).
		if (defined('PASS_COOKIE') && is_string(PASS_COOKIE) && PASS_COOKIE !== '' && !str_starts_with(PASS_COOKIE, 'wp-postpass_')) {
			$defaults[] = PASS_COOKIE;
		}
		$cookies = (array) apply_filters(
			'celeris_cache_rejected_cookies',
			array_merge($defaults, $settings['rejected_cookies'])
		);
		$cookies = array_values(array_filter(array_map('strval', $cookies), static fn(string $cookie): bool => preg_match('/^[A-Za-z0-9_\-.\[\]]{1,200}$/', $cookie) === 1));
		// PHP remplace « . » et les espaces par « _ » dans les noms de $_COOKIE : on accepte les deux formes.
		foreach ($cookies as $cookie) {
			$cookies[] = strtr($cookie, ['.' => '_', ' ' => '_']);
			// « panier[id] » : PHP range ce cookie sous $_COOKIE['panier'] ; le nom avant « [ » est refusé aussi.
			if (str_contains($cookie, '[') && ($base = (string) strstr($cookie, '[', true)) !== '') {
				$cookies[] = strtr($base, ['.' => '_', ' ' => '_']);
			}
		}
		$cookies = array_values(array_filter(array_unique($cookies)));

		return [
			'version'                => VERSION,
			'enabled'                => $settings['enabled'],
			'lifespan'               => $settings['lifespan_hours'] * HOUR_IN_SECONDS,
			// Version mobile séparée de chaque page (Request::usesMobileCopy()).
			'mobile_separate'        => $settings['cache_mobile_separate'],
			// Enregistrement seulement pour une requête sans cookie (PageCache::refusalReason()).
			'cookieless_only'        => $settings['cache_cookieless_only'],
			// Page avec en-têtes de sécurité : servie par PHP seulement (PageCache::store()).
			'security_headers_php'   => $settings['cache_security_headers_php'],
			// Pages servies par Apache : adresse publique du dossier du cache, pour les en-têtes de
			// sécurité envoyés par Apache lui-même (PageCache::writeApacheHeaders()). Vide sinon.
			'apache_cache_url'       => ApacheServe::isEnabled() ? Nginx::cacheUrlPath() : '',
			'nonce_lifespan'         => Nonces::safeLifespan(),
			// Délai pendant lequel une page expirée reste servie en attendant sa régénération (PageCache::isServableStale()).
			'stale_grace'            => self::staleGrace($settings),
			'cache_dir'              => self::cacheDir(),
			'home_path'              => self::homePath(),
			'charset'                => (string) get_option('blog_charset', 'UTF-8'),
			'excluded_regex'         => self::combinePatterns($paths),
			'rejected_cookies_regex' => $cookies === [] ? '' : '#^(?:' . implode('|', array_map(static fn(string $c): string => preg_quote($c, '#'), $cookies)) . ')#',
			'ignored_query_params'   => $settings['ignored_query_params'],
			'debug_header'           => $settings['debug_header'],
			// Clé connue du seul site : en-têtes de diagnostic à la demande, sonde nginx, préchargement.
			'internal_key'           => self::internalKey(),
			'ignore_session_nocache' => $settings['ignore_session_nocache'],
		];
	}

	/** Option de la clé interne (voir internalKey()). */
	public const INTERNAL_KEY_OPTION = 'celeris_internal_key';

	/**
	 * Clé aléatoire connue du seul site (64 caractères hexadécimaux, option non chargée
	 * d'office), écrite dans la configuration du domaine. Elle accompagne les requêtes que
	 * le site s'envoie à lui-même (diagnostic, contrôle des règles nginx, préchargement) :
	 * un visiteur ne peut ni obtenir les en-têtes de diagnostic, ni se faire passer pour
	 * le préchargement.
	 */
	public static function internalKey(): string
	{
		$key = get_option(self::INTERNAL_KEY_OPTION, '');

		if (!is_string($key) || preg_match('/^[0-9a-f]{64}$/', $key) !== 1) {
			$key = bin2hex(random_bytes(32));
			delete_option(self::INTERNAL_KEY_OPTION);
			add_option(self::INTERNAL_KEY_OPTION, $key, '', false);
		}

		return $key;
	}

	/** Date du dernier renouvellement des clés. */
	public const KEYS_ROTATED_OPTION = 'celeris_keys_rotated';

	/**
	 * Renouvelle chaque semaine la clé interne et la clé du préchargement (tâche horaire) : une
	 * clé interceptée (requêtes du site vers lui-même derrière un proxy ou un CDN) ne sert pas
	 * longtemps. Jamais pendant un lot de préchargement.
	 */
	public static function rotateKeys(): void
	{
		$last = (int) get_option(self::KEYS_ROTATED_OPTION, 0);
		if ($last > time() - WEEK_IN_SECONDS) {
			return;
		}

		// Premier passage : date notée, clés gardées.
		if ($last === 0) {
			update_option(self::KEYS_ROTATED_OPTION, time(), false);
			return;
		}

		if (!Preload\Preloader::rotateKey()) {
			return;
		}

		delete_option(self::INTERNAL_KEY_OPTION);
		update_option(self::KEYS_ROTATED_OPTION, time(), false);
		self::write();
	}

	/** Délai maximal pendant lequel une page expirée reste servie (secondes). */
	public const MAX_STALE_GRACE = 2 * HOUR_IN_SECONDS;

	/**
	 * Délai pendant lequel une page expirée reste servie, le temps que le
	 * préchargement la régénère : la durée de vie, 2 heures au plus.
	 * 0 sans le réglage, sans durée de vie, ou sans préchargement automatique
	 * (personne ne régénérerait la page avant la fin du délai).
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function staleGrace(array $settings): int
	{
		$lifespan = (int) $settings['lifespan_hours'] * HOUR_IN_SECONDS;

		if (empty($settings['cache_serve_stale']) || $lifespan <= 0 || empty($settings['preload_enabled']) || empty($settings['preload_auto'])) {
			return 0;
		}

		return min($lifespan, self::MAX_STALE_GRACE);
	}

	/**
	 * Écrit le fichier de configuration de l'hôte du site.
	 */
	public static function write(): bool
	{
		$host = self::host();
		if ($host === '') {
			return false;
		}

		$dir = self::configDir();
		if (!wp_mkdir_p($dir)) {
			return false;
		}

		// Empêche le listage du dossier sur les serveurs qui l'autorisent.
		if (!is_file($dir . 'index.php')) {
			Engine\PageCache::writeSilence($dir . 'index.php');
		}

		// Aucun accès HTTP aux fichiers de configuration (ils contiennent la clé interne) : seul PHP les
		// lit, par include. Protection en plus de la garde ABSPATH, si PHP n'était pas exécuté ici.
		// Sans effet sous nginx : PHP y exécute ces fichiers, arrêtés aussitôt par la garde ABSPATH.
		$htaccess = $dir . '.htaccess';
		$deny     = "# Celeris : fichiers lus par PHP seulement.\n"
			. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
		if (!is_file($htaccess) || @file_get_contents($htaccess) !== $deny) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			Engine\PageCache::writeAtomic($htaccess, $deny);
		}

		$content = "<?php\n"
			. "// Fichier généré par Celeris Cache, ne pas modifier : il est réécrit à chaque enregistrement des réglages.\n"
			. "defined('ABSPATH') || exit;\n\n"
			. 'return ' . var_export(self::build(), true) . ";\n";

		$file = $dir . $host . '.php';
		$ok   = Engine\PageCache::writeAtomic($file, $content);

		// Avec opcache.validate_timestamps=0 (fréquent en production), PHP garderait l'ancienne version.
		self::invalidateOpcache($file);

		return $ok;
	}

	/**
	 * Expression régulière unique regroupant les motifs d'exclusion.
	 *
	 * Chaque motif est encadré par son propre groupe, et l'ensemble est
	 * vérifié : un motif mal formé ne peut pas absorber les autres. En cas
	 * de problème, les motifs fautifs sont écartés un par un.
	 *
	 * @param list<string> $paths
	 */
	public static function combinePatterns(array $paths): string
	{
		$paths = array_values(array_filter($paths, [self::class, 'isValidPattern']));

		while ($paths !== []) {
			$regex = '#^(?:' . implode('|', array_map(static fn(string $p): string => '(?:' . $p . ')', $paths)) . ')$#i';

			if (self::regexWorks($regex)) {
				return $regex;
			}

			// Combinaison invalide (ex. groupes nommés en double) : on retire le dernier motif.
			array_pop($paths);
		}

		return '';
	}

	/**
	 * Invalide le cache OPcache d'un fichier PHP généré.
	 */
	public static function invalidateOpcache(string $file): void
	{
		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($file, true); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- OPcache peut être restreint.
		}
	}

	/**
	 * L'expression se compile et s'exécute sans erreur, y compris sur une
	 * longue adresse (protection contre les retours arrière explosifs).
	 */
	private static function regexWorks(string $regex): bool
	{
		set_error_handler(static fn(): bool => true);
		$short = preg_match($regex, '/exemple/de/page/');
		$long  = preg_match($regex, '/' . str_repeat('a', 2000) . '!');
		restore_error_handler();

		return $short !== false && $long !== false;
	}

	/**
	 * Supprime le dossier de configuration.
	 */
	public static function delete(): void
	{
		Filesystem::deleteTree(self::configDir());
	}
}
