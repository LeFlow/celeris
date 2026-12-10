<?php
/**
 * Analyse de la requête HTTP courante.
 *
 * Ce fichier est chargé par le drop-in advanced-cache.php, AVANT WordPress :
 * il ne doit utiliser aucune fonction WordPress.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Engine;

// Le drop-in est chargé par wp-settings.php, après la définition d'ABSPATH.
defined('ABSPATH') || exit;

/**
 * Détermine si la requête peut être servie ou mise en cache, et où se trouve
 * le fichier de cache correspondant.
 */
final class Request
{
	/**
	 * Agents du préchargement : ceux d'un navigateur ordinaire (une extension qui reconnaît les
	 * robots ne produit pas une page différente de celle des visiteurs), suivis du marqueur
	 * PRELOAD_AGENT, reconnu par Celeris, Apache et nginx.
	 */
	public const DESKTOP_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 Celeris preload';

	/**
	 * Navigateur mobile utilisé par le préchargement pour générer la version
	 * mobile des pages (reconnu comme mobile par WordPress et par isMobile()).
	 */
	public const MOBILE_USER_AGENT = 'Mozilla/5.0 (Linux; Android 14; Mobile) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36 Celeris preload';

	/** Repères d'un navigateur mobile dans User-Agent, comme wp_is_mobile() de WordPress. */
	private const MOBILE_MARKERS = ['Mobile', 'Android', 'Silk/', 'Kindle', 'BlackBerry', 'Opera Mini', 'Opera Mobi'];

	/**
	 * @param array<string, mixed> $server  Équivalent de $_SERVER.
	 * @param array<string, mixed> $cookies Équivalent de $_COOKIE.
	 * @param array<string, mixed> $config  Configuration générée par le plugin.
	 */
	public function __construct(
		private readonly array $server,
		private readonly array $cookies,
		private readonly array $config,
	) {
	}

	/**
	 * La requête porte au moins un cookie.
	 */
	public function hasCookies(): bool
	{
		return $this->cookies !== [];
	}

	/**
	 * Construit l'objet à partir des superglobales.
	 *
	 * @param array<string, mixed> $config Configuration générée par le plugin.
	 */
	public static function fromGlobals(array $config): self
	{
		return new self($_SERVER, $_COOKIE, $config);
	}

	/**
	 * Requête GET d'un visiteur anonyme (sans cookie) vers une URL.
	 *
	 * Sert à appliquer les règles du cache à une URL quelconque (diagnostic,
	 * préchargement). Renvoie null si l'URL n'a pas d'hôte.
	 *
	 * @param array<string, mixed> $config Configuration générée par le plugin.
	 */
	public static function forUrl(string $url, array $config, bool $mobile = false): ?self
	{
		$parts = parse_url($url);
		if (!is_array($parts) || empty($parts['host'])) {
			return null;
		}

		$path  = (string) ($parts['path'] ?? '/');
		$query = (string) ($parts['query'] ?? '');

		return new self(
			[
				'REQUEST_METHOD' => 'GET',
				'HTTP_HOST'      => (string) $parts['host'],
				'REQUEST_URI'    => $path . ($query !== '' ? '?' . $query : ''),
				'QUERY_STRING'   => $query,
				'HTTPS'          => ($parts['scheme'] ?? 'http') === 'https' ? 'on' : '',
			] + ($mobile ? ['HTTP_USER_AGENT' => self::MOBILE_USER_AGENT] : []),
			[],
			$config
		);
	}

	/**
	 * Normalise un nom d'hôte : minuscules, sans port.
	 *
	 * Renvoie une chaîne vide si l'hôte est invalide. Le résultat sert de nom
	 * de fichier et de dossier : seuls lettres, chiffres, points et tirets
	 * sont acceptés.
	 */
	public static function normalizeHost(string $host): string
	{
		$host = strtolower(trim($host));
		$host = (string) preg_replace('/:\d+$/', '', $host);

		if (preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/', $host) !== 1 || str_contains($host, '..')) {
			return '';
		}

		return $host;
	}

	/**
	 * Normalise le chemin d'une URL de la même façon que nginx ($uri) :
	 * décodé, barres obliques multiples fusionnées.
	 *
	 * Renvoie null si le chemin est invalide ou dangereux (remontée de
	 * dossier, octet nul, antislash).
	 */
	public static function normalizePath(string $path): ?string
	{
		$path = rawurldecode($path);

		if ($path === '' || $path[0] !== '/' || strlen($path) > 1024) {
			return null;
		}

		if (str_contains($path, "\0") || str_contains($path, '\\')) {
			return null;
		}

		// Caractères de contrôle et caractères interdits dans les noms de fichiers Windows.
		if (preg_match('/[\x00-\x1f\x7f<>:"|?*]/', $path) === 1) {
			return null;
		}

		$path = (string) preg_replace('#/{2,}#', '/', $path);

		foreach (explode('/', $path) as $segment) {
			if ($segment === '.' || $segment === '..') {
				return null;
			}
		}

		return $path;
	}

	/**
	 * Hôte de la requête, normalisé.
	 */
	public function host(): string
	{
		return self::normalizeHost($this->serverString('HTTP_HOST'));
	}

	/**
	 * Chemin de la requête (sans la chaîne de requête), normalisé.
	 */
	public function path(): ?string
	{
		$uri = $this->serverString('REQUEST_URI');

		return self::normalizePath(explode('?', $uri, 2)[0]);
	}

	/**
	 * Indique si la requête est servie en HTTPS (y compris derrière un proxy).
	 */
	public function isHttps(): bool
	{
		$https = strtolower($this->serverString('HTTPS'));

		if ($https === 'on' || $https === '1') {
			return true;
		}

		if ($this->serverString('SERVER_PORT') === '443') {
			return true;
		}

		return strtolower($this->serverString('HTTP_X_FORWARDED_PROTO')) === 'https';
	}

	/**
	 * Visiteur sur un appareil mobile, selon la même règle que wp_is_mobile()
	 * de WordPress (sans son filtre, indisponible avant le chargement de
	 * WordPress) : en-tête Sec-CH-UA-Mobile s'il est présent, sinon repères
	 * dans User-Agent. La version mobile d'une page est ainsi celle que
	 * WordPress a produite pour un mobile.
	 */
	public function isMobile(): bool
	{
		if (array_key_exists('HTTP_SEC_CH_UA_MOBILE', $this->server)) {
			return $this->serverString('HTTP_SEC_CH_UA_MOBILE') === '?1';
		}

		$agent = $this->serverString('HTTP_USER_AGENT');
		if ($agent === '') {
			return false;
		}

		foreach (self::MOBILE_MARKERS as $marker) {
			if (str_contains($agent, $marker)) {
				return true;
			}
		}

		return false;
	}

	/** Repère de l'agent du préchargement de Celeris (versions ordinateur et mobile). */
	public const PRELOAD_AGENT = 'Celeris preload';

	/**
	 * Requête du préchargement de Celeris : elle doit régénérer une page
	 * expirée, pas recevoir l'ancienne copie.
	 */
	public function isPreload(): bool
	{
		// L'agent seul s'imite facilement : la clé interne, envoyée par le préchargement, est exigée.
		$key = (string) ($this->config['internal_key'] ?? '');

		return str_contains($this->serverString('HTTP_USER_AGENT'), self::PRELOAD_AGENT)
			&& $key !== '' && hash_equals($key, $this->serverString('HTTP_X_CELERIS_PRELOAD'));
	}

	/**
	 * Version mobile séparée pour cette requête (réglage actif et visiteur mobile).
	 */
	public function usesMobileCopy(): bool
	{
		return !empty($this->config['mobile_separate']) && $this->isMobile();
	}

	/**
	 * Méthode HTTP en majuscules.
	 */
	public function method(): string
	{
		$method = strtoupper($this->serverString('REQUEST_METHOD'));

		return $method === '' ? 'GET' : $method;
	}

	/**
	 * Valeur texte d'une entrée de $_SERVER.
	 */
	public function serverString(string $key): string
	{
		$value = $this->server[$key] ?? '';

		return is_scalar($value) ? (string) $value : '';
	}

	/**
	 * Raison pour laquelle la requête ne doit pas passer par le cache,
	 * ou null si elle le peut.
	 */
	public function bypassReason(): ?string
	{
		$method = $this->method();
		if ($method !== 'GET' && $method !== 'HEAD') {
			return 'method';
		}

		$path = $this->path();
		if ($path === null) {
			return 'invalid-path';
		}

		// Visiteur identifié par une authentification HTTP (site protégé par mot de passe, préproduction) :
		// la page peut lui être propre, et ne doit pas être servie aux autres.
		if ($this->serverString('HTTP_AUTHORIZATION') !== '' || $this->serverString('REDIRECT_HTTP_AUTHORIZATION') !== '' || $this->serverString('PHP_AUTH_USER') !== '') {
			return 'authorization';
		}

		$relative = $this->relativePath($path);
		if ($relative === null) {
			return 'outside-site';
		}

		// Zones et types de fichiers jamais mis en cache.
		if (preg_match('#^/(wp-admin|wp-includes|wp-content|wp-json)(/|$)#i', $relative) === 1) {
			return 'excluded-area';
		}
		// Fichier PHP suivi d'un chemin (/wp-activate.php/…) : le script est exécuté, ce n'est pas une page.
		if (preg_match('#\.(php|xml|xsl|txt|json)$#i', $relative) === 1 || preg_match('#\.php/#i', $relative) === 1) {
			return 'excluded-file';
		}
		// Segment terminé par un point ou une espace (« page..../ », « page%20/ ») : WordPress affiche
		// la même page, mais chaque variante créerait sa propre copie (disque rempli par des adresses
		// inventées). Seule l'adresse réelle est mise en cache.
		if (preg_match('#[. ](/|$)#', $relative) === 1) {
			return 'non-canonical';
		}
		if (preg_match('#/feed/?$#i', $relative) === 1) {
			return 'feed';
		}

		$excluded = (string) ($this->config['excluded_regex'] ?? '');
		// En cas d'erreur de l'expression (false), on considère l'URL comme exclue : prudence.
		// Les deux formes (avec et sans barre oblique finale) partagent le même fichier en cache,
		// servi aussi par Apache et nginx : exclure l'une exclut l'autre.
		if ($excluded !== '') {
			$alternate = str_ends_with($relative, '/') ? rtrim($relative, '/') : $relative . '/';
			foreach (array_unique([$relative, $alternate]) as $form) {
				if ($form !== '' && preg_match($excluded, $form) !== 0) {
					return 'excluded-uri';
				}
			}
		}

		if (!$this->queryIsCacheable()) {
			return 'query-string';
		}

		if ($this->hasRejectedCookie()) {
			return 'cookie';
		}

		return null;
	}

	/**
	 * Fichier de cache correspondant à la requête, ou null si on ne peut
	 * pas le déterminer.
	 */
	public function cacheFile(string $cacheDir): ?string
	{
		$host = $this->host();
		$path = $this->path();

		if ($host === '' || $path === null) {
			return null;
		}

		return self::fileFor($cacheDir, $host, $path, $this->isHttps(), $this->usesMobileCopy());
	}

	/**
	 * Fichier de cache pour un hôte, un chemin, un protocole et un type d'appareil donnés.
	 *
	 * Le format doit rester identique à celui de l'extrait nginx :
	 * <cache>/<hôte><chemin>/index[-https][-mobile].html
	 */
	public static function fileFor(string $cacheDir, string $host, string $path, bool $https, bool $mobile = false): string
	{
		return rtrim($cacheDir, '/') . '/' . $host . rtrim($path, '/') . '/index' . ($https ? '-https' : '') . ($mobile ? '-mobile' : '') . '.html';
	}

	/**
	 * Chemin relatif à la racine du site WordPress, ou null si la requête
	 * vise un chemin situé hors du site.
	 */
	private function relativePath(string $path): ?string
	{
		$base = rtrim((string) ($this->config['home_path'] ?? '/'), '/');

		if ($base === '') {
			return $path;
		}

		if ($path === $base) {
			return '/';
		}

		if (!str_starts_with($path, $base . '/')) {
			return null;
		}

		return substr($path, strlen($base));
	}

	/**
	 * La chaîne de requête est acceptable si elle est vide ou ne contient
	 * que des paramètres ignorés (suivi publicitaire, etc.).
	 */
	private function queryIsCacheable(): bool
	{
		$query = $this->serverString('QUERY_STRING');

		if ($query === '') {
			return true;
		}

		$ignored = $this->config['ignored_query_params'] ?? [];
		if (!is_array($ignored)) {
			$ignored = [];
		}

		// PHP réglé pour découper aussi sur d'autres caractères (arg_separator.input = « &; ») :
		// « utm_source=x;p=5 » serait lu ici comme un seul paramètre ignoré, mais WordPress verrait p=5.
		foreach (str_split((string) ini_get('arg_separator.input')) as $separator) {
			if ($separator !== '' && $separator !== '&' && str_contains($query, $separator)) {
				return false;
			}
		}

		foreach (explode('&', $query) as $pair) {
			if ($pair === '') {
				continue;
			}

			$name = rawurldecode(explode('=', $pair, 2)[0]);
			if (!in_array($name, $ignored, true)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Présence d'un cookie qui interdit le cache (connexion, panier, etc.).
	 */
	private function hasRejectedCookie(): bool
	{
		$regex = (string) ($this->config['rejected_cookies_regex'] ?? '');

		if ($regex === '') {
			return false;
		}

		foreach (array_keys($this->cookies) as $name) {
			if (preg_match($regex, (string) $name) === 1) {
				return true;
			}
		}

		return false;
	}
}
