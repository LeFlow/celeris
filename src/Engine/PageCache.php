<?php
/**
 * Moteur du cache de pages : sert les pages en cache et enregistre les
 * nouvelles.
 *
 * Chargé par le drop-in advanced-cache.php, AVANT WordPress. Les fonctions
 * WordPress ne sont utilisées que dans capture(), appelée en fin de requête,
 * et toujours derrière function_exists().
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Engine;

/**
 * Cache de pages HTML sur disque.
 */
final class PageCache
{
	/** En-tête de diagnostic envoyé avec chaque réponse. */
	public const HEADER = 'X-Celeris-Cache';

	/** En-tête de diagnostic : raison d'un contournement ou d'un refus. */
	public const REASON_HEADER = 'X-Celeris-Reason';

	/** Fonctions conditionnelles WordPress qui interdisent la mise en cache. */
	private const EXCLUDED_CONDITIONALS = [
		'is_404',
		'is_search',
		'is_feed',
		'is_preview',
		'is_customize_preview',
		'is_trackback',
		'is_robots',
		'is_embed',
		'is_favicon',
	];

	/** Fichier dans lequel la page en cours sera enregistrée. */
	private ?string $targetFile = null;

	/**
	 * @param array<string, mixed> $config Configuration générée par le plugin.
	 */
	public function __construct(
		private readonly array $config,
		private readonly Request $request,
	) {
	}

	/**
	 * Point d'entrée appelé par le drop-in.
	 *
	 * Sert la page en cache si elle existe et n'a pas expiré (et termine
	 * alors la requête), sinon démarre la capture de la page générée.
	 */
	public function run(): void
	{
		if (empty($this->config['enabled'])) {
			return;
		}

		$bypass = $this->request->bypassReason();
		if ($bypass !== null) {
			$this->sendStateHeader('BYPASS');
			$this->sendReasonHeader($bypass);
			return;
		}

		$file = $this->request->cacheFile((string) ($this->config['cache_dir'] ?? ''));
		if ($file === null) {
			return;
		}

		if ($this->isFresh($file)) {
			$this->serve($file);
		}

		$this->sendStateHeader('MISS');
		$this->targetFile = $file;

		// La page enregistrée sera servie pour toutes les variantes de suivi
		// (utm_*, gclid…) : WordPress ne doit pas les voir, sinon elles se
		// retrouveraient dans les liens de la page (ex. « Ajouter au panier »).
		$this->stripIgnoredParams();

		ob_start([$this, 'capture']);
	}

	/**
	 * Retire les paramètres d'URL ignorés de la requête avant le chargement de WordPress.
	 */
	private function stripIgnoredParams(): void
	{
		$query   = $this->request->serverString('QUERY_STRING');
		$ignored = $this->config['ignored_query_params'] ?? [];

		if ($query === '' || !is_array($ignored) || $ignored === []) {
			return;
		}

		$kept = [];
		foreach (explode('&', $query) as $pair) {
			$name = rawurldecode(explode('=', $pair, 2)[0]);

			if ($pair === '') {
				continue;
			}

			if (in_array($name, $ignored, true)) {
				unset($_GET[$name], $_REQUEST[$name]);
				continue;
			}

			$kept[] = $pair;
		}

		$newQuery                = implode('&', $kept);
		$path                    = explode('?', $this->request->serverString('REQUEST_URI'), 2)[0];
		$_SERVER['QUERY_STRING'] = $newQuery;
		$_SERVER['REQUEST_URI']  = $path . ($newQuery !== '' ? '?' . $newQuery : '');
	}

	/**
	 * Gestionnaire du tampon de sortie : enregistre la page si elle est
	 * cacheable, puis la renvoie telle quelle.
	 */
	public function capture(string $buffer, int $phase): string
	{
		if (($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
			// ob_end_clean / ob_get_clean : le tampon est fermé sans être envoyé
			// (téléchargement de fichier, etc.) : rien à enregistrer.
			if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
				$this->targetFile = null;
			}

			// ob_clean seul : le contenu est jeté, la page continue d'être capturée.
			return $buffer;
		}

		// Vidage intermédiaire (flush) : une partie de la page est déjà partie,
		// on ne pourrait enregistrer que la fin. La page ne sera pas mise en cache.
		if (($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
			$this->targetFile = null;
			return $buffer;
		}

		if ($this->targetFile === null) {
			return $buffer;
		}

		$reason = $this->refusalReason($buffer);

		if ($reason === null) {
			$this->store($this->targetFile, $buffer);
		} else {
			// Les en-têtes ne sont pas encore partis : toute la page est dans le tampon.
			$this->sendReasonHeader($reason);

			// Une ancienne copie expirée ne doit pas continuer d'être servie (par nginx notamment).
			self::deletePage($this->targetFile);
		}

		return $buffer;
	}

	/**
	 * Supprime une page en cache et sa version gzip.
	 */
	private static function deletePage(string $file): void
	{
		foreach ([$file, $file . '.gz'] as $path) {
			if (is_file($path)) {
				@unlink($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- suppression concurrente possible.
			}
		}
	}

	/**
	 * Le fichier existe et n'a pas dépassé sa durée de vie.
	 */
	private function isFresh(string $file): bool
	{
		if (!is_file($file)) {
			return false;
		}

		$lifespan = (int) ($this->config['lifespan'] ?? 0);
		if ($lifespan <= 0) {
			return true;
		}

		$mtime = filemtime($file);

		return $mtime !== false && $mtime + $lifespan > time();
	}

	/**
	 * Envoie la page en cache et termine la requête.
	 */
	private function serve(string $file): void
	{
		// Ouverture d'abord : si le fichier vient d'être supprimé (vidage en cours),
		// on génère la page normalement au lieu d'envoyer une réponse vide.
		$handle = @fopen($file, 'rb'); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$stat   = $handle !== false ? fstat($handle) : false;

		if ($handle === false || $stat === false || (int) $stat['size'] === 0) {
			if ($handle !== false) {
				fclose($handle);
			}
			return;
		}

		$mtime   = (int) $stat['mtime'];
		$charset = (string) ($this->config['charset'] ?? 'UTF-8');

		header('Content-Type: text/html; charset=' . $charset);
		header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
		// Le navigateur doit revalider à chaque visite (réponse 304 si rien n'a changé),
		// sinon il garderait une ancienne version après un vidage du cache.
		header('Cache-Control: no-cache');
		$this->sendStateHeader('HIT');

		$since = $this->request->serverString('HTTP_IF_MODIFIED_SINCE');
		if ($since !== '') {
			$sinceTime = strtotime($since);
			if ($sinceTime !== false && $sinceTime >= $mtime) {
				fclose($handle);
				http_response_code(304);
				exit;
			}
		}

		if ($this->request->method() !== 'HEAD') {
			fpassthru($handle);
		}

		fclose($handle);
		exit;
	}

	/**
	 * Raison pour laquelle la page générée ne peut pas être enregistrée,
	 * ou null si elle peut l'être.
	 *
	 * Les codes renvoyés sont traduits par l'outil de diagnostic de l'administration.
	 */
	private function refusalReason(string $buffer): ?string
	{
		if (strlen($buffer) < 255 || stripos($buffer, '</html>') === false) {
			return 'not-html-document';
		}

		$status = http_response_code();
		if ($status !== 200) {
			return 'status-' . (string) $status;
		}

		// WordPress installé dans un sous-dossier : l'administration n'est pas sous le chemin du site.
		if (function_exists('is_admin') && is_admin()) {
			return 'excluded-area';
		}

		// En-tête X-Forwarded-Proto forgé : la page générée ne correspond pas au protocole du fichier.
		if (function_exists('is_ssl') && is_ssl() !== $this->request->isHttps()) {
			return 'protocol';
		}

		if (defined('DONOTCACHEPAGE') && constant('DONOTCACHEPAGE')) {
			return 'donotcachepage';
		}

		// Une session PHP remplie signifie un contenu propre au visiteur.
		if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION)) {
			return 'session-data';
		}

		// L'utilisateur peut s'être connecté pendant la requête (connexion automatique…).
		if (function_exists('is_user_logged_in') && is_user_logged_in()) {
			return 'logged-in';
		}

		foreach (self::EXCLUDED_CONDITIONALS as $conditional) {
			if (function_exists($conditional) && $conditional()) {
				return $conditional;
			}
		}

		$headerReason = $this->headersRefusalReason();
		if ($headerReason !== null) {
			return $headerReason;
		}

		if (function_exists('apply_filters')) {
			/**
			 * Permet d'interdire l'enregistrement d'une page dans le cache.
			 *
			 * @param bool   $store  true pour enregistrer la page.
			 * @param string $buffer Contenu HTML de la page.
			 */
			if (!apply_filters('celeris_cache_store_page', true, $buffer)) {
				return 'filter';
			}
		}

		return null;
	}

	/**
	 * Analyse les en-têtes de la réponse : seul du HTML public, sans
	 * redirection ni cookie sensible, est enregistré.
	 */
	private function headersRefusalReason(): ?string
	{
		$cookieRegex = (string) ($this->config['rejected_cookies_regex'] ?? '');

		foreach (headers_list() as $header) {
			$parts = explode(':', $header, 2);
			$name  = strtolower(trim($parts[0]));
			$value = trim($parts[1] ?? '');

			switch ($name) {
				case 'content-type':
					if (stripos($value, 'text/html') === false) {
						return 'content-type';
					}
					break;

				case 'cache-control':
					if (!empty($this->config['ignore_session_nocache']) && self::isEmptySessionHeader($value)) {
						break;
					}
					if (preg_match('/no-store|private/i', $value) === 1) {
						return 'no-store';
					}
					break;

				case 'location':
					return 'redirect';

				// L'en-tête ne serait pas renvoyé avec la page en cache : la page deviendrait indexable.
				case 'x-robots-tag':
					return 'noindex';

				case 'set-cookie':
					$cookieName = trim(explode('=', $value, 2)[0]);
					if ($cookieRegex !== '' && preg_match($cookieRegex, $cookieName) === 1) {
						return 'set-cookie';
					}
					break;
			}
		}

		return null;
	}

	/**
	 * En-tête Cache-Control envoyé automatiquement par session_start()
	 * (session.cache_limiter = nocache), alors que la session est vide.
	 *
	 * Ce n'est pas une demande volontaire de l'application : un plugin qui
	 * démarre une session sur toutes les pages rendrait sinon tout le site
	 * impossible à mettre en cache. Une session remplie est déjà refusée
	 * dans canStore(). Comportement désactivable dans les règles avancées.
	 */
	private static function isEmptySessionHeader(string $value): bool
	{
		return session_status() === PHP_SESSION_ACTIVE
			&& session_cache_limiter() === 'nocache'
			&& empty($_SESSION)
			&& strtolower($value) === 'no-store, no-cache, must-revalidate';
	}

	/**
	 * Enregistre la page (et sa version gzip pour nginx gzip_static).
	 */
	private function store(string $file, string $buffer): void
	{
		// Le cache a été vidé pendant la génération de cette page : elle est
		// peut-être déjà périmée (prix, stock…), on ne l'enregistre pas.
		$marker = self::purgeMarker((string) ($this->config['cache_dir'] ?? ''), $this->request->host());
		$start  = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
		clearstatcache(true, $marker);
		if (is_file($marker) && (float) filemtime($marker) >= floor($start)) {
			return;
		}

		$dir = dirname($file);

		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- création concurrente possible.
			return;
		}

		$html = $buffer . "\n<!-- Celeris Cache " . gmdate('Y-m-d H:i:s') . " UTC -->\n";

		if (!self::writeAtomic($file, $html)) {
			return;
		}

		$gzip = function_exists('gzencode') ? gzencode($html, 6) : false;

		// Sans version gzip à jour, nginx (gzip_static) servirait l'ancienne : on la supprime.
		if ($gzip === false || !self::writeAtomic($file . '.gz', $gzip)) {
			self::deletePage($file . '.gz');
		}
	}

	/**
	 * Fichier marqueur dont la date indique le dernier vidage du cache d'un hôte.
	 */
	public static function purgeMarker(string $cacheDir, string $host): string
	{
		return rtrim($cacheDir, '/\\') . '/.purged-' . $host;
	}

	/**
	 * Écriture atomique : fichier temporaire puis renommage, pour qu'un
	 * visiteur ne lise jamais une page à moitié écrite.
	 */
	public static function writeAtomic(string $file, string $data): bool
	{
		$tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';

		if (file_put_contents($tmp, $data, LOCK_EX) === false) {
			return false;
		}

		if (!rename($tmp, $file)) {
			if (is_file($tmp)) {
				unlink($tmp);
			}
			return false;
		}

		return true;
	}

	/**
	 * Envoie la raison d'un contournement ou d'un refus (diagnostic).
	 */
	private function sendReasonHeader(string $reason): void
	{
		if (!empty($this->config['debug_header']) && !headers_sent()) {
			header(self::REASON_HEADER . ': ' . $reason);
		}
	}

	/**
	 * Envoie l'en-tête de diagnostic si l'option est active.
	 */
	private function sendStateHeader(string $state): void
	{
		if (!empty($this->config['debug_header']) && !headers_sent()) {
			header(self::HEADER . ': ' . $state);
		}
	}
}
