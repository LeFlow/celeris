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

/**
 * Détermine si la requête peut être servie ou mise en cache, et où se trouve
 * le fichier de cache correspondant.
 */
final class Request
{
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
	public static function forUrl(string $url, array $config): ?self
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
			],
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

		$relative = $this->relativePath($path);
		if ($relative === null) {
			return 'outside-site';
		}

		// Zones et types de fichiers jamais mis en cache.
		if (preg_match('#^/(wp-admin|wp-includes|wp-content|wp-json)(/|$)#i', $relative) === 1) {
			return 'excluded-area';
		}
		if (preg_match('#\.(php|xml|xsl|txt|json)$#i', $relative) === 1) {
			return 'excluded-file';
		}
		if (preg_match('#/feed/?$#i', $relative) === 1) {
			return 'feed';
		}

		$excluded = (string) ($this->config['excluded_regex'] ?? '');
		// En cas d'erreur de l'expression (false), on considère l'URL comme exclue : prudence.
		if ($excluded !== '' && preg_match($excluded, $relative) !== 0) {
			return 'excluded-uri';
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

		return self::fileFor($cacheDir, $host, $path, $this->isHttps());
	}

	/**
	 * Fichier de cache pour un hôte, un chemin et un protocole donnés.
	 *
	 * Le format doit rester identique à celui de l'extrait nginx :
	 * <cache>/<hôte><chemin>/index[-https].html
	 */
	public static function fileFor(string $cacheDir, string $host, string $path, bool $https): string
	{
		return rtrim($cacheDir, '/') . '/' . $host . rtrim($path, '/') . '/index' . ($https ? '-https' : '') . '.html';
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
