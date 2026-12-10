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

// Le drop-in est chargé par wp-settings.php, après la définition d'ABSPATH.
defined('ABSPATH') || exit;

/**
 * Cache de pages HTML sur disque.
 */
final class PageCache
{
	/** En-tête de diagnostic envoyé avec chaque réponse. */
	public const HEADER = 'X-Celeris-Cache';

	/** En-tête de diagnostic : raison d'un contournement ou d'un refus. */
	public const REASON_HEADER = 'X-Celeris-Reason';

	/**
	 * En-tête de diagnostic : programme qui a envoyé la copie en cache
	 * (php : ce moteur, apache : règles du .htaccess, voir ApacheServe).
	 */
	public const SERVER_HEADER = 'X-Celeris-Server';

	/**
	 * En-tête de requête du contrôle des règles nginx (NginxServe::check()) :
	 * le drop-in y répond toujours par SERVER_HEADER, même sans en-têtes de diagnostic.
	 */
	public const PROBE_HEADER = 'X-Celeris-Probe';

	/** En-tête qui demande les en-têtes de diagnostic (valeur : clé interne du site). */
	public const DEBUG_HEADER = 'X-Celeris-Debug';

	/** Nom de la durée PHP d'une page servie depuis le cache, dans l'en-tête Server-Timing. */
	public const HIT_TIMING = 'celeris-hit';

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

	/** En-têtes de la réponse conservés avec la page en cache et renvoyés à chaque visite. */
	private const STORED_HEADERS = ['x-robots-tag'];

	/**
	 * En-têtes de sécurité posés par WordPress, le thème ou une extension, conservés
	 * dans un fichier à côté de la page (« .headers ») et renvoyés à chaque visite servie
	 * par PHP. Sans eux, la première visite était protégée (cadres interdits, CSP…) et
	 * toutes les suivantes, servies depuis le cache, ne l'étaient plus.
	 */
	public const SECURITY_HEADERS = [
		'content-security-policy',
		'content-security-policy-report-only',
		'x-frame-options',
		'strict-transport-security',
		'referrer-policy',
		'permissions-policy',
		'x-content-type-options',
		'cross-origin-opener-policy',
		'cross-origin-embedder-policy',
		'cross-origin-resource-policy',
	];

	/** Longueur maximale d'une ligne d'en-tête de sécurité conservée (une CSP peut être longue). */
	private const MAX_SECURITY_LINE = 8192;

	/** Taille maximale d'une page mise en cache (octets) : au-delà, elle est envoyée sans être enregistrée. */
	private const MAX_PAGE_SIZE = 8388608;

	/** Nombre maximal de lignes d'en-tête lues en tête d'une page « .noindex.html.php ». */
	private const MAX_STORED_HEADERS = 10;

	/**
	 * Première ligne des fichiers de travail du cache (en-têtes de sécurité, jetons, pages
	 * « noindex ») : enregistrés sous un nom en « .php », ils ne renvoient rien quand on les
	 * demande par leur adresse, sur n'importe quel serveur et sans règle à ajouter.
	 * __halt_compiler() arrête PHP avant le reste du fichier, qui n'est même pas analysé :
	 * une page contenant « <?php » ou « <? » est sans effet.
	 */
	public const FILE_GUARD = "<?php __halt_compiler();\n";

	/** Fichier dans lequel la page en cours sera enregistrée. */
	private ?string $targetFile = null;

	/** Un paramètre ignoré (utm_source…) avec une valeur a été retiré de la requête (voir stripIgnoredParams()). */
	private bool $ignoredWithValue = false;

	/** En-têtes de diagnostic envoyés pour cette requête (réglage, ou clé interne reçue). */
	private bool $debug = false;

	/** Témoin, dans le dossier du domaine : une page avec des en-têtes de sécurité envoyés par PHP a été enregistrée pour Apache ou nginx. */
	public const UNPROTECTED_WITNESS = '.security-headers.php';

	/**
	 * Ancien nom du témoin (jusqu'à 1.70.9), écrit sans ligne de protection : lisible en texte
	 * par un serveur qui sert les fichiers cachés. Supprimé à la prochaine écriture du témoin.
	 */
	private const LEGACY_UNPROTECTED_WITNESS = '.security-headers-php';

	/** WordPress a répondu « mobile » à wp_is_mobile() pendant la génération de la page. */
	private bool $askedMobile = false;

	/**
	 * En-têtes X-Robots-Tag de la page générée (lignes complètes « Nom: valeur »).
	 *
	 * @var list<string>
	 */
	private array $storedHeaders = [];

	/** @var list<string> En-têtes de sécurité de la page générée, conservés à côté d'elle. */
	private array $securityHeaders = [];

	/** Un en-tête de sécurité de la page générée n'a pas pu être gardé (trop long, trop nombreux). */
	private bool $securityIncomplete = false;

	/** Cookie HttpOnly posé par la réponse (seul le serveur peut le poser), ou null. */
	private ?string $serverCookie = null;

	/**
	 * @param array<string, mixed> $config Configuration générée par le plugin.
	 */
	/**
	 * Durées de la génération d'une page (cache MISS, en-têtes de diagnostic
	 * actifs) : nom => [millisecondes, libellé]. null : mesure inactive.
	 *
	 * @var array<string, array{0: float, 1: string}>|null
	 */
	private static ?array $timings = null;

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
		// En-têtes de diagnostic : réglage actif, ou demandés par le site lui-même avec sa clé
		// (section Diagnostic), sans que les visiteurs les reçoivent.
		$this->debug = !empty($this->config['debug_header']) || $this->hasInternalKey(self::DEBUG_HEADER);

		// Contrôle des règles nginx : la réponse dit que PHP a été démarré. Seulement pour le site
		// lui-même (clé interne) : un visiteur ne peut pas s'en servir pour reconnaître Celeris.
		if ($this->hasInternalKey(self::PROBE_HEADER) && !headers_sent()) {
			header(self::SERVER_HEADER . ': php');
		}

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

		$stored = self::storedFile($file);
		if ($stored !== null && $this->isFresh($stored)) {
			$this->serve($stored);
		}

		// Page expirée : l'ancienne copie reste servie le temps que le préchargement la régénère.
		if ($stored !== null && !$this->request->isPreload() && $this->isServableStale($stored)) {
			$this->serve($stored, 'STALE');
		}

		$this->sendStateHeader('MISS');
		$this->targetFile = $file;

		// Temps de génération détaillé (en-tête Server-Timing), avec les en-têtes de diagnostic.
		if ($this->debug) {
			self::$timings = [];
		}

		// La page enregistrée sera servie pour toutes les variantes de suivi
		// (utm_*, gclid…) : WordPress ne doit pas les voir, sinon elles se
		// retrouveraient dans les liens de la page (ex. « Ajouter au panier »).
		$this->stripIgnoredParams();

		// Blocs de MAX_PAGE_SIZE : une réponse plus grande (téléchargement envoyé par PHP, page
		// démesurée) n'est pas gardée en entier en mémoire ; elle part au fil de l'eau et n'est pas
		// mise en cache (le premier envoi d'un bloc annule l'enregistrement, voir capture()).
		ob_start([$this, 'capture'], self::MAX_PAGE_SIZE);

		// Page générée pour un mobile qui a demandé l'appareil à WordPress (thème ou extension qui
		// affiche autre chose aux mobiles) : sans version mobile séparée, elle serait servie à tous.
		if (empty($this->config['mobile_separate']) && function_exists('add_filter')) {
			add_filter('wp_is_mobile', function (mixed $isMobile): mixed {
				if ($isMobile) {
					$this->askedMobile = true;
				}

				return $isMobile;
			}, PHP_INT_MAX);
		}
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
				if ((explode('=', $pair, 2)[1] ?? '') !== '') {
					$this->ignoredWithValue = true;
				}
				// PHP range « ref.id » sous ref_id et « a[b] » sous a : la clé réelle est retirée aussi,
				// sinon WordPress verrait encore le paramètre et la page enregistrée en dépendrait.
				$base = strtr(str_contains($name, '[') ? (string) strstr($name, '[', true) : $name, ['.' => '_', ' ' => '_']);
				unset($_GET[$name], $_REQUEST[$name], $_GET[$base], $_REQUEST[$base]);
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
		// Une erreur pendant l'analyse ou l'écriture (filtre d'une extension, disque) ne doit jamais
		// faire perdre la page au visiteur : elle est envoyée telle quelle, sans être enregistrée.
		try {
			return $this->captureBuffer($buffer, $phase);
		} catch (\Throwable $error) {
			$this->targetFile = null;

			return $buffer;
		}
	}

	/**
	 * Celeris absent de la liste enregistrée des extensions actives. Valeur brute de la base
	 * (sans les filtres d'une extension qui décharge des extensions page par page) ; en cas de
	 * doute (installation en cours, multisite, liste illisible), l'extension est tenue pour active.
	 */
	private function pluginInactive(): bool
	{
		if (!function_exists('wp_load_alloptions') || !function_exists('maybe_unserialize')) {
			return false;
		}
		if ((function_exists('wp_installing') && wp_installing()) || (function_exists('is_multisite') && is_multisite())) {
			return false;
		}

		$options = wp_load_alloptions();
		$active  = isset($options['active_plugins']) ? maybe_unserialize($options['active_plugins']) : null;
		if (!is_array($active)) {
			return false;
		}

		return !in_array(basename(dirname(__DIR__, 2)) . '/celeris-cache.php', $active, true);
	}

	private function captureBuffer(string $buffer, int $phase): string
	{
		// Extension désactivée sans passer par sa désactivation (dossier renommé puis remis, mise à
		// jour interrompue) : le drop-in reste, mais plus rien ne vide le cache. Rien n'est enregistré,
		// et la configuration du domaine est retirée : le drop-in, Apache et nginx cessent de servir.
		// Celeris non chargé alors que les extensions l'ont été : la page n'est jamais enregistrée.
		// La configuration n'est retirée que si l'extension est réellement inactive (liste enregistrée
		// des extensions actives) : une requête où WordPress ne charge aucune extension (wp-activate.php,
		// installation) ou qu'une autre extension termine avant Celeris ne coupe jamais le cache.
		if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0 && $this->targetFile !== null && function_exists('did_action') && did_action('plugins_loaded') && !class_exists('Celeris\\Plugin', false)) {
			$this->targetFile = null;
			if ($this->pluginInactive()) {
				$config = rtrim(str_replace('\\', '/', dirname((string) ($this->config['cache_dir'] ?? ''), 2)), '/') . '/celeris-cache-config/' . $this->request->host() . '.php';
				if (is_file($config)) {
					@unlink($config); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				}
			}

			return $buffer;
		}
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

		// Sans optimisation de la page, la durée de WordPress est mesurée ici.
		if (self::$timings !== null && !isset(self::$timings['wp'])) {
			self::timing('wp', self::elapsed(), 'WordPress');
		}

		$reason = $this->refusalReason($buffer);

		if ($reason === null) {
			$began = microtime(true);
			$this->store($this->targetFile, $buffer);
			self::timing('store', (microtime(true) - $began) * 1000, 'Cache write');
		} else {
			// Les en-têtes ne sont pas encore partis : toute la page est dans le tampon.
			$this->sendReasonHeader($reason);

			// Une ancienne copie expirée ne doit pas continuer d'être servie (par nginx notamment).
			// Une copie écrite depuis le début de cette requête (par une autre) est gardée : sinon des
			// requêtes refusées envoyées en boucle (paramètre ignoré recopié, HEAD) l'effaceraient à
			// chaque fois et la page ne serait jamais servie depuis le cache.
			clearstatcache();
			$copy  = is_file($this->targetFile) ? $this->targetFile : self::noindexFile($this->targetFile);
			$mtime = @filemtime($copy); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$began = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
			if ($mtime !== false && $mtime < (int) floor($began)) {
				self::deletePage($this->targetFile);
			}
		}

		self::sendTimings();

		return $buffer;
	}

	/**
	 * La requête porte la clé interne du site dans l'en-tête indiqué.
	 */
	private function hasInternalKey(string $header): bool
	{
		$key  = (string) ($this->config['internal_key'] ?? '');
		$sent = $this->request->serverString('HTTP_' . strtoupper(str_replace('-', '_', $header)));

		return $key !== '' && $sent !== '' && hash_equals($key, $sent);
	}

	/**
	 * Mesure du temps de génération active (cache MISS, en-têtes de diagnostic).
	 */
	public static function timingEnabled(): bool
	{
		return self::$timings !== null;
	}

	/**
	 * Ajoute une durée à l'en-tête Server-Timing (cumulée si l'étape revient).
	 */
	public static function timing(string $name, float $milliseconds, string $label): void
	{
		if (self::$timings !== null) {
			self::$timings[$name] = [(self::$timings[$name][0] ?? 0.0) + $milliseconds, $label];
		}
	}

	/**
	 * Millisecondes écoulées depuis le début de la requête.
	 */
	public static function elapsed(): float
	{
		$start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));

		return max(0.0, (microtime(true) - $start) * 1000);
	}

	/**
	 * Envoie l'en-tête Server-Timing (visible dans l'onglet Réseau du navigateur).
	 */
	private static function sendTimings(): void
	{
		if (self::$timings === null || headers_sent()) {
			return;
		}

		self::$timings['total'] = [self::elapsed(), 'Total'];

		$parts = [];
		foreach (self::$timings as $name => [$milliseconds, $label]) {
			$parts[] = sprintf('celeris-%s;dur=%.1F;desc="%s"', $name, $milliseconds, $label);
		}

		header('Server-Timing: ' . implode(', ', $parts), false);
		self::$timings = null;
	}

	/**
	 * Fichier d'une page dont la réponse porte un en-tête X-Robots-Tag
	 * (ex. index-https.html → index-https.noindex.html.php).
	 *
	 * Nom volontairement différent : Apache et nginx ne le servent jamais
	 * directement, la page passe donc toujours par PHP qui renvoie l'en-tête.
	 * Demandé par son adresse, le fichier ne renvoie rien (FILE_GUARD).
	 */
	public static function noindexFile(string $file): string
	{
		return (string) preg_replace('/\.html$/', '.noindex.html.php', $file);
	}

	/**
	 * Fichier listant les jetons de sécurité (nonces) présents dans une page en cache.
	 * Sa présence limite la durée de vie de la page (voir isFresh()).
	 */
	public static function nonceFile(string $storedFile): string
	{
		return $storedFile . '.nonces.php';
	}

	/**
	 * Contenu d'un fichier de travail du cache, sans sa première ligne de protection,
	 * ou null si elle manque (fichier qui n'a pas été écrit par Celeris).
	 */
	private static function unguard(string $content): ?string
	{
		return str_starts_with($content, self::FILE_GUARD) ? substr($content, strlen(self::FILE_GUARD)) : null;
	}

	/**
	 * Actions des jetons présents dans une page en cache (vide si aucun).
	 *
	 * @return list<string>
	 */
	public static function pageNonces(string $storedFile): array
	{
		$marker = self::nonceFile($storedFile);
		if (!is_file($marker)) {
			return [];
		}

		$content = self::unguard((string) @file_get_contents($marker)) ?? ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors

		return array_values(array_filter(array_map('trim', explode("\n", $content))));
	}

	/**
	 * Copie existante d'une page : version normale ou version « noindex », sinon null.
	 */
	public static function storedFile(string $file): ?string
	{
		if (is_file($file)) {
			return $file;
		}

		$noindex = self::noindexFile($file);

		return is_file($noindex) ? $noindex : null;
	}

	/**
	 * Le cache du domaine a été vidé depuis le début de la requête (témoin de vidage plus récent).
	 */
	private static function purgedSince(string $marker, float $start): bool
	{
		clearstatcache(true, $marker);

		return is_file($marker) && (float) filemtime($marker) >= floor($start);
	}

	/**
	 * Adresse réelle du contenu ou de l'archive affichés (null si elle est inconnue) :
	 * sert à reconnaître une variante de cette adresse.
	 */
	private function canonicalUrl(): ?string
	{
		if (function_exists('is_singular') && is_singular()) {
			$url = function_exists('wp_get_canonical_url') ? wp_get_canonical_url() : false;
		} elseif (function_exists('is_category') && (is_category() || is_tag() || is_tax())) {
			$term = get_queried_object();
			$url  = $term instanceof \WP_Term ? get_term_link($term) : false;
		} elseif (function_exists('is_author') && is_author()) {
			$url = get_author_posts_url((int) get_queried_object_id());
		} elseif (function_exists('is_home') && is_home() && get_queried_object() instanceof \WP_Post) {
			// Page choisie pour afficher les articles : WordPress l'affiche aussi pour des variantes
			// de son nom (« /blog-/ »), sans redirection (1.70.11).
			$url = get_permalink(get_queried_object());
		} else {
			$url = false;
		}

		return is_string($url) && $url !== '' ? $url : null;
	}

	/**
	 * Deux chemins désignent les mêmes noms une fois nettoyés comme WordPress nettoie un nom
	 * demandé (casse, ponctuation, tirets en trop) : segment par segment.
	 */
	private static function sameSlugs(string $a, string $b): bool
	{
		if (!function_exists('sanitize_title_for_query')) {
			return strcasecmp(rtrim($a, '/'), rtrim($b, '/')) === 0;
		}

		$clean = static fn (string $path): array => array_map(
			static fn (string $segment): string => sanitize_title_for_query($segment),
			explode('/', trim($path, '/'))
		);

		return $clean($a) === $clean($b);
	}

	/**
	 * Supprime une page en cache sous toutes ses formes (normale, gzip, « noindex »).
	 */
	private static function deletePage(string $file): void
	{
		self::unlinkFiles($file, $file . '.gz', self::noindexFile($file), self::nonceFile($file), self::nonceFile(self::noindexFile($file)), self::headersFile($file), self::headersFile(self::noindexFile($file)));
	}

	/**
	 * Supprime des fichiers s'ils existent.
	 */
	private static function unlinkFiles(string ...$paths): void
	{
		foreach ($paths as $path) {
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

		$mtime = filemtime($file);
		if ($mtime === false) {
			return false;
		}

		// Page contenant des jetons de sécurité : durée de vie limitée, quel que soit le réglage.
		// Le fichier des jetons n'est consulté que pour une page plus ancienne que cette limite.
		$nonceLifespan = (int) ($this->config['nonce_lifespan'] ?? 0);
		if ($nonceLifespan > 0 && $mtime + $nonceLifespan <= time() && is_file(self::nonceFile($file))) {
			return false;
		}

		$lifespan = (int) ($this->config['lifespan'] ?? 0);

		return $lifespan <= 0 || $mtime + $lifespan > time();
	}

	/**
	 * Page expirée encore servie en attendant sa régénération (réglage
	 * « Servir l'ancienne copie pendant sa régénération ») : sa durée de vie
	 * est dépassée de moins du délai prévu, et elle ne contient pas de jetons
	 * de sécurité (ceux-ci ont leur propre limite, jamais dépassée).
	 *
	 * Le visiteur reçoit la page aussitôt, au lieu d'attendre sa génération ;
	 * à l'expiration groupée des pages, le serveur n'a pas à toutes les
	 * générer pour les visiteurs en même temps que le préchargement.
	 */
	private function isServableStale(string $file): bool
	{
		$grace    = (int) ($this->config['stale_grace'] ?? 0);
		$lifespan = (int) ($this->config['lifespan'] ?? 0);

		if ($grace <= 0 || $lifespan <= 0 || is_file(self::nonceFile($file))) {
			return false;
		}

		$mtime = @filemtime($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- suppression concurrente possible.

		return $mtime !== false && $mtime + $lifespan + $grace > time();
	}

	/**
	 * Envoie la page en cache et termine la requête.
	 *
	 * @param string $state Valeur de l'en-tête de diagnostic (HIT, ou STALE pour une page expirée).
	 */
	private function serve(string $file, string $state = 'HIT'): void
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

		$headers = [];
		if (str_ends_with($file, '.noindex.html.php')) {
			// Ligne de protection d'abord, puis les en-têtes enregistrés.
			$headers = fgets($handle, 64) === self::FILE_GUARD ? self::readStoredHeaders($handle) : null;

			// Fichier illisible ou sans page après les en-têtes : la page est régénérée.
			$position = ftell($handle);
			if ($headers === null || $position === false || (int) $stat['size'] <= $position) {
				fclose($handle);
				return;
			}
		}

		$mtime   = (int) $stat['mtime'];
		$charset = (string) ($this->config['charset'] ?? 'UTF-8');

		header('Content-Type: text/html; charset=' . $charset);
		foreach ($headers as $line) {
			header($line, false);
		}
		// En-têtes de sécurité de la page générée (CSP, cadres, HSTS…).
		// Plusieurs lignes du même nom (deux Content-Security-Policy) : toutes renvoyées, chacune
		// impose ses propres restrictions. La première remplace, les suivantes s'ajoutent.
		$sent = [];
		foreach (self::securityHeadersOf($file) as $line) {
			$key = strtolower(trim(explode(':', $line, 2)[0]));
			header($line, !isset($sent[$key]));
			$sent[$key] = true;
		}
		header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
		// Le navigateur doit revalider à chaque visite (réponse 304 si rien n'a changé),
		// sinon il garderait une ancienne version après un vidage du cache.
		header('Cache-Control: no-cache');
		// Version mobile séparée : un cache partagé (proxy, CDN) doit garder une copie par appareil.
		if (!empty($this->config['mobile_separate'])) {
			header('Vary: User-Agent, Sec-CH-UA-Mobile', false);
		}
		$this->sendStateHeader($state);

		// Chemin de réponse (diagnostic) : copie envoyée par PHP, et temps passé
		// depuis le début de la requête (démarrage de PHP compris, réseau exclu).
		if ($this->debug && !headers_sent()) {
			header(self::SERVER_HEADER . ': php');
			header(sprintf('Server-Timing: %s;dur=%.1F;desc="Cache (PHP)"', self::HIT_TIMING, self::elapsed()), false);
		}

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
	 * Lit le bloc d'en-têtes placé en tête d'une page « .noindex.html.php »
	 * (une ligne par en-tête, puis une ligne vide), comme en HTTP.
	 *
	 * @param resource $handle Fichier ouvert, positionné au début.
	 * @return list<string>|null Lignes d'en-tête, ou null si le bloc est invalide.
	 */
	private static function readStoredHeaders($handle): ?array
	{
		$headers = [];

		for ($i = 0; $i <= self::MAX_STORED_HEADERS; $i++) {
			$line = fgets($handle, 2048);
			if ($line === false) {
				return null;
			}

			$line = rtrim($line, "\r\n");
			if ($line === '') {
				return $headers;
			}

			// Seuls les en-têtes prévus sont acceptés : le fichier ne peut pas injecter autre chose.
			$name = strtolower(trim(explode(':', $line, 2)[0]));
			if (!in_array($name, self::STORED_HEADERS, true) || !str_contains($line, ':')) {
				return null;
			}

			$headers[] = $line;
		}

		return null;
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

		if ($this->askedMobile) {
			return 'mobile-page';
		}

		// Politique de sécurité à jeton unique déclarée dans la page (<meta http-equiv>) : même règle
		// que pour l'en-tête, le jeton figé serait servi à tous les visiteurs.
		if (stripos($buffer, "'nonce-") !== false && preg_match('#<meta\b[^>]*\bhttp-equiv\s*=\s*["\']?content-security-policy\b[^>]*\'nonce-#i', $buffer) === 1) {
			return 'csp-nonce';
		}

		// Réglage « Mettre en cache seulement les pages générées sans cookie » : une page générée pour
		// un visiteur qui porte des cookies (consentement, devise, préférences) peut lui être propre.
		// Le préchargement, sans cookie, remplit le cache.
		if (!empty($this->config['cookieless_only']) && $this->request->hasCookies()) {
			return 'request-cookies';
		}

		// Paramètre ignoré (utm_source…) avec une valeur : la copie existante est servie, mais la page
		// générée n'est pas enregistrée. Un composant peut lire la valeur autrement que par $_GET
		// (filter_input(), getenv(), REQUEST_URI d'origine) et la recopier, même transformée : la page
		// enregistrée sous l'adresse sans paramètre la servirait à tous. Avant, seule une recopie telle
		// quelle d'une valeur de plus de 3 caractères était repérée. Le préchargement et les visites
		// sans paramètre remplissent le cache.
		if ($this->ignoredWithValue) {
			return 'ignored-param';
		}

		// Variante de l'adresse d'un contenu (« /Page/ », « /page!/ », « /page-/ », « /page~/ ») :
		// WordPress nettoie le nom demandé et affiche le même contenu, mais chaque variante créerait
		// sa propre copie, que le vidage de l'adresse réelle ne retirerait pas (contenu retiré encore
		// lisible, disque rempli par un visiteur). Une adresse réelle choisie par le site (autre page)
		// n'est pas une variante : la page reste mise en cache.
		// Même règle pour les archives (catégories, étiquettes, taxonomies, auteurs), comparées à
		// l'adresse du terme ou de l'auteur, numéro de page retiré (« /category/x-/page/2/ »).
		$canonical = $this->canonicalUrl();
		if ($canonical !== null) {
			$requested = $this->request->path();
			if ($requested !== null && !(function_exists('is_singular') && is_singular())) {
				$requested = (string) preg_replace('#/page/\d+/?$#', '/', $requested);
			}
			if ($requested !== null) {
				$canonicalPath = rawurldecode((string) wp_parse_url($canonical, PHP_URL_PATH));
				if (rtrim($canonicalPath, '/') !== rtrim($requested, '/') && self::sameSlugs($canonicalPath, $requested)) {
					return 'non-canonical';
				}
			}
		}

		// Jeton de sécurité créé pour un visiteur anonyme identifié (session d'une boutique, par exemple) :
		// propre à ce visiteur, il ne doit pas être servi à d'autres.
		if (class_exists(\Celeris\Nonces::class, false) && \Celeris\Nonces::hasPersonal()) {
			return 'personal-nonce';
		}

		// Une session PHP remplie signifie un contenu propre au visiteur.
		// Même fermée tôt (session_write_close()), une session remplie reste propre au visiteur.
		if (session_status() !== PHP_SESSION_DISABLED && !empty($_SESSION)) {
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

		// Formulaire envoyé en POST, et cookie que seul le serveur peut poser (HttpOnly) : le
		// formulaire en a besoin à l'envoi (protection contre le spam, jeton de session…). Une
		// copie en cache ne poserait jamais ce cookie, et l'envoi échouerait.
		if ($this->serverCookie !== null && preg_match('#<form\b[^>]*\bmethod\s*=\s*["\']?post\b#i', $buffer) === 1) {
			return 'form-cookie';
		}

		// Page affichée dans une autre langue que celle que ses liens hreflang déclarent pour
		// son adresse (langue choisie selon le navigateur) : servie à tous, elle le serait dans
		// la langue du premier visiteur.
		$path = (string) parse_url($this->request->serverString('REQUEST_URI'), PHP_URL_PATH);
		if (self::contradictsDeclaredLanguage($buffer, $this->request->host(), $path)) {
			return 'language-mismatch';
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
	 * La langue de la page (<html lang>) contredit la ou les langues que ses
	 * propres liens <link rel="alternate" hreflang> déclarent pour son adresse.
	 *
	 * Règle générique (aucune extension nommée) : une extension qui choisit la
	 * langue d'après le navigateur affiche une adresse déclarée « fr » en
	 * anglais pour un navigateur anglais. Comparaison sur la langue principale
	 * (fr-FR = fr). Sans lien hreflang pour l'adresse, ou sans langue de page :
	 * aucune contradiction possible.
	 */
	public static function contradictsDeclaredLanguage(string $html, string $host, string $path): bool
	{
		$end  = stripos($html, '</head>');
		$head = $end === false ? substr($html, 0, 262144) : substr($html, 0, $end);

		if (stripos($head, 'hreflang') === false || preg_match('/<html\b[^>]*?\slang\s*=\s*["\']?([a-z]{2,3})/i', $head, $match) !== 1) {
			return false;
		}

		$pageLanguage = strtolower($match[1]);
		$self         = self::comparablePath($path);
		$declared     = [];

		preg_match_all('/<link\b[^>]*>/i', $head, $links);
		foreach ($links[0] as $tag) {
			preg_match_all('/([a-z:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $tag, $pairs, PREG_SET_ORDER);
			$attributes = [];
			foreach ($pairs as $pair) {
				$attributes[strtolower($pair[1])] = html_entity_decode($pair[2] . ($pair[3] ?? '') . ($pair[4] ?? ''), ENT_QUOTES);
			}

			$rel      = ' ' . strtolower($attributes['rel'] ?? '') . ' ';
			$hreflang = strtolower(trim($attributes['hreflang'] ?? ''));
			$href     = trim($attributes['href'] ?? '');

			if (!str_contains(preg_replace('/\s+/', ' ', $rel) ?? '', ' alternate ') || $hreflang === '' || $hreflang === 'x-default' || $href === '') {
				continue;
			}

			$linkHost = parse_url($href, PHP_URL_HOST);
			if (is_string($linkHost) && Request::normalizeHost($linkHost) !== $host) {
				continue;
			}

			if (self::comparablePath((string) parse_url($href, PHP_URL_PATH)) === $self) {
				$declared[] = explode('-', $hreflang)[0];
			}
		}

		return $declared !== [] && !in_array($pageLanguage, $declared, true);
	}

	/**
	 * Chemin comparable : décodé, sans barre finale.
	 */
	private static function comparablePath(string $path): string
	{
		return rtrim(rawurldecode($path), '/');
	}

	/**
	 * Analyse les en-têtes de la réponse : seul du HTML public, sans
	 * redirection ni cookie sensible, est enregistré.
	 */
	private function headersRefusalReason(): ?string
	{
		$cookieRegex         = (string) ($this->config['rejected_cookies_regex'] ?? '');
		$this->storedHeaders   = [];
		$this->securityHeaders = [];
		$this->securityIncomplete = false;
		$this->serverCookie  = null;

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
					if (preg_match('/no-store|private/i', $value) === 1 || self::isNoCacheHeader($value)) {
						return 'no-store';
					}
					break;

				case 'location':
				case 'refresh':
					return 'redirect';

				// Fichier à télécharger : jamais servi comme page.
				case 'content-disposition':
					if (stripos($value, 'attachment') !== false) {
						return 'content-type';
					}
					break;

				// Contenu qui change selon la langue du navigateur : une seule copie ne convient pas à tous.
				case 'vary':
					if (stripos($value, 'accept-language') !== false) {
						return 'vary-language';
					}
					// Réponse propre à chaque demande (« * ») ou à l'identité HTTP du visiteur.
					if (preg_match('/(^|,)\s*(\*|authorization)\s*(,|$)/i', $value) === 1) {
						return 'vary-personal';
					}
					// Réponse qui varie selon les cookies, générée pour une requête qui en porte : elle peut
					// être propre à ce visiteur. Sans cookie, c'est la version de tous les visiteurs.
					if (preg_match('/(^|,)\s*cookie\s*(,|$)/i', $value) === 1 && $this->request->hasCookies()) {
						return 'vary-personal';
					}
					// Réponse qui varie selon l'appareil, sans version mobile séparée : seule la version
					// d'un ordinateur est enregistrée (celle servie à tous jusqu'ici).
					if (preg_match('/(^|,)\s*(user-agent|sec-ch-ua-mobile)\s*(,|$)/i', $value) === 1 && empty($this->config['mobile_separate']) && $this->request->isMobile()) {
						return 'vary-personal';
					}
					// Autre en-tête de la demande (pays, appareil, en-tête propre au site) : la copie
					// enregistrée serait servie à tous, alors que la page change selon lui.
					$allowed = self::VARY_ALLOWED;
					if (function_exists('apply_filters')) {
						/**
						 * En-têtes de la demande (en minuscules) qu'une page peut citer dans Vary tout en
						 * étant mise en cache : à n'ajouter que pour un en-tête qui ne change pas la page.
						 *
						 * @param list<string> $allowed
						 */
						$allowed = array_map('strtolower', array_filter((array) apply_filters('celeris_cache_vary_allowed', $allowed), 'is_string'));
					}
					foreach (explode(',', strtolower($value)) as $field) {
						$field = trim($field);
						if ($field !== '' && !in_array($field, $allowed, true)) {
							return 'vary-unknown';
						}
					}
					break;

				// Ancienne façon d'interdire la mise en cache, sans Cache-Control.
				case 'pragma':
					if (stripos($value, 'no-cache') !== false && !self::hasHeader('cache-control')) {
						return 'no-store';
					}
					break;

				// Conservé avec la page et renvoyé à chaque visite : la page reste non indexable
				// (site en préproduction, « Demander aux moteurs de ne pas indexer ce site »…).
				case 'x-robots-tag':
					$line = 'X-Robots-Tag: ' . str_replace(["\r", "\n"], '', $value);
					if ($value === '' || strlen($line) > 1000 || count($this->storedHeaders) >= self::MAX_STORED_HEADERS) {
						return 'noindex';
					}
					$this->storedHeaders[] = $line;
					break;

				// Politique de sécurité à jeton unique (nonce) : le même jeton, figé dans la page,
				// serait servi à tous les visiteurs et ne protégerait plus rien.
				case 'content-security-policy':
				case 'content-security-policy-report-only':
					if (stripos($value, "'nonce-") !== false) {
						return 'csp-nonce';
					}
					$this->keepSecurityHeader($name, $value);
					break;

				case 'x-frame-options':
				case 'strict-transport-security':
				case 'referrer-policy':
				case 'permissions-policy':
				case 'x-content-type-options':
				case 'cross-origin-opener-policy':
				case 'cross-origin-embedder-policy':
				case 'cross-origin-resource-policy':
					$this->keepSecurityHeader($name, $value);
					break;

				case 'set-cookie':
					$cookieName = trim(explode('=', $value, 2)[0]);
					if ($cookieRegex !== '' && preg_match($cookieRegex, $cookieName) === 1) {
						return 'set-cookie';
					}
					if ($this->serverCookie === null && self::isServerOnlyCookie($cookieName, $value)) {
						$this->serverCookie = $cookieName;
					}
					break;
			}
		}

		return $this->securityIncomplete ? 'security-headers' : null;
	}

	/**
	 * Cookie que seul le serveur peut poser (attribut HttpOnly : les scripts de
	 * la page ne peuvent ni le lire ni le créer). Ne comptent pas : la
	 * suppression d'un cookie (valeur vide, Max-Age=0, date passée) et le
	 * cookie de session PHP (session vide : règle des sessions ; remplie :
	 * déjà refusée). Les cookies lisibles par les scripts (langue, compteurs
	 * de vues…) ne sont pas concernés.
	 */
	private static function isServerOnlyCookie(string $name, string $value): bool
	{
		if ($name === '' || preg_match('/;\s*httponly\s*(;|$)/i', $value) !== 1) {
			return false;
		}

		if (function_exists('session_name') && $name === session_name()) {
			return false;
		}

		$content = trim(explode(';', explode('=', $value, 2)[1] ?? '', 2)[0]);
		if ($content === '' || $content === 'deleted' || preg_match('/;\s*max-age\s*=\s*(-?\d+)/i', $value, $age) === 1 && (int) $age[1] <= 0) {
			return false;
		}

		if (preg_match('/;\s*expires\s*=\s*([^;]+)/i', $value, $expires) === 1) {
			$time = strtotime(trim($expires[1]));
			if ($time !== false && $time < time()) {
				return false;
			}
		}

		return true;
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
	 * La réponse en cours contient cet en-tête (nom en minuscules).
	 */
	private static function hasHeader(string $name): bool
	{
		foreach (headers_list() as $header) {
			if (strtolower(trim(explode(':', $header, 2)[0])) === $name) {
				return true;
			}
		}

		return false;
	}

	/**
	 * En-tête Cache-Control de nocache_headers() de WordPress sans « no-store » ni « private »
	 * (envoyé ainsi aux visiteurs jusqu'à WordPress 6.7) : « no-cache » sans liste de champs,
	 * avec « max-age=0 » ou « must-revalidate ». Une page qui le demande ne doit pas être
	 * servie telle quelle à tous les visiteurs.
	 */
	public static function isNoCacheHeader(string $value): bool
	{
		return preg_match('/(^|,)\s*no-cache\s*(,|$)/i', $value) === 1
			&& preg_match('/(^|,)\s*(max-age\s*=\s*0|must-revalidate)\s*(,|$)/i', $value) === 1;
	}

	/**
	 * Garde un en-tête de sécurité de la page générée (nom d'origine en casse habituelle).
	 */
	private function keepSecurityHeader(string $name, string $value): void
	{
		$line = implode('-', array_map('ucfirst', explode('-', $name))) . ': ' . str_replace(["\r", "\n", "\0"], '', $value);
		if ($value === '') {
			return;
		}
		// En-tête qui ne peut pas être gardé (trop long, trop nombreux) : la page n'est pas mise en
		// cache plutôt que servie ensuite sans cette protection (headersRefusalReason()).
		if (strlen($line) > self::MAX_SECURITY_LINE || count($this->securityHeaders) >= self::MAX_STORED_HEADERS) {
			$this->securityIncomplete = true;
			return;
		}
		$this->securityHeaders[] = $line;
	}

	/**
	 * Fichier des en-têtes de sécurité d'une page en cache.
	 */
	public static function headersFile(string $storedFile): string
	{
		return $storedFile . '.headers.php';
	}

	/**
	 * En-têtes de sécurité conservés avec une page, relus avec la même liste qu'à l'écriture.
	 *
	 * @return list<string>
	 */
	private static function securityHeadersOf(string $storedFile): array
	{
		$file = self::headersFile($storedFile);
		if (!is_file($file)) {
			return [];
		}

		$content = self::unguard((string) @file_get_contents($file, false, null, 0, strlen(self::FILE_GUARD) + self::MAX_STORED_HEADERS * (self::MAX_SECURITY_LINE + 1))); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ($content === null) {
			return [];
		}

		$lines = explode("\n", $content);

		$headers = [];
		foreach ($lines as $line) {
			$name = strtolower(trim(explode(':', $line, 2)[0]));
			if ($line !== '' && str_contains($line, ':') && strpbrk($line, "\r\0") === false && in_array($name, self::SECURITY_HEADERS, true) && count($headers) < self::MAX_STORED_HEADERS) {
				$headers[] = $line;
			}
		}

		return $headers;
	}

	/**
	 * Écrit (ou supprime) les en-têtes de sécurité d'une page, avant la page elle-même.
	 */
	private function writeSecurityHeaders(string $storedFile): bool
	{
		if ($this->securityHeaders === []) {
			self::unlinkFiles(self::headersFile($storedFile));
			return true;
		}

		// false : la page ne doit pas être enregistrée, elle serait servie sans ses en-têtes.
		return self::writeAtomic(self::headersFile($storedFile), self::FILE_GUARD . implode("\n", $this->securityHeaders) . "\n");
	}

	/**
	 * En-têtes qu'une page peut citer dans Vary tout en étant mise en cache : compression, type
	 * accepté, origine (CORS), protocole et hôte (déjà dans la clé), appareil et cookies (traités
	 * à part dans headersRefusalReason()). Accept-Language, Authorization et « * » sont refusés avant.
	 */
	private const VARY_ALLOWED = ['accept-encoding', 'accept', 'origin', 'host', 'x-forwarded-proto', 'user-agent', 'sec-ch-ua-mobile', 'cookie'];

	/** Variantes d'une page enregistrées dans un même dossier (voir writeApacheHeaders()). */
	private const PAGE_VARIANTS = ['index', 'index-https', 'index-mobile', 'index-https-mobile'];

	/**
	 * Pages servies par Apache : écrit, dans le dossier de la page, un fichier .htaccess qui fait
	 * envoyer par Apache les en-têtes de sécurité que PHP a envoyés avec chaque copie de ce
	 * dossier (CSP, X-Frame-Options…). Ils étaient perdus quand Apache servait la copie sans PHP.
	 * Le fichier est recalculé à partir des fichiers « .headers.php » présents (toutes les
	 * variantes : https, mobile), et supprimé s'il n'y en a plus.
	 *
	 * Chaque groupe d'en-têtes ne vaut que pour l'adresse exacte de sa copie (condition <If>) :
	 * un .htaccess vaut aussi pour les sous-dossiers, donc pour les pages enfants, qui n'ont pas
	 * forcément les mêmes en-têtes. Une valeur qu'Apache lirait autrement (barre oblique inverse,
	 * « ${ », caractère de contrôle) n'est pas écrite : la page reste sans cet en-tête, comme
	 * avant, et l'état de l'installation le signale. « % » est doublé (caractère littéral de
	 * mod_headers). Sans mod_headers, le bloc <IfModule> est ignoré.
	 */
	private function writeApacheHeaders(string $file): void
	{
		$cacheUrl = (string) ($this->config['apache_cache_url'] ?? '');
		$cacheDir = rtrim(str_replace('\\', '/', (string) ($this->config['cache_dir'] ?? '')), '/');
		$dir      = str_replace('\\', '/', dirname($file));
		$target   = $dir . '/.htaccess';

		if ($cacheUrl === '' || $cacheDir === '' || !str_starts_with($dir . '/', $cacheDir . '/')) {
			return;
		}

		// Adresse publique du dossier, telle qu'Apache la voit après la réécriture vers la copie.
		$url = $cacheUrl . substr($dir, strlen($cacheDir)) . '/';
		if (preg_match('/[\x00-\x1f\x7f\'"\\\\%$}{]/', $url) === 1) {
			self::unlinkFiles($target);
			return;
		}

		$blocks = [];
		foreach (self::PAGE_VARIANTS as $variant) {
			$lines = [];
			$seen  = [];
			foreach (self::securityHeadersOf($dir . '/' . $variant . '.html') as $header) {
				[$name, $value] = array_map('trim', explode(':', $header, 2));
				if (preg_match('/^[A-Za-z][A-Za-z-]*$/', $name) !== 1 || $value === '' || preg_match('/[\x00-\x1f\x7f\\\\]|\$\{/', $value) === 1) {
					continue;
				}
				$key = strtolower($name);
				// Plusieurs lignes du même en-tête (deux CSP) : la première remplace, les suivantes s'ajoutent.
				$lines[]    = "\t\tHeader " . (isset($seen[$key]) ? 'add' : 'set') . ' ' . $name . ' "' . str_replace(['%', '"'], ['%%', '\\"'], $value) . '"';
				$seen[$key] = true;
			}
			if ($lines !== []) {
				$blocks[] = "\t<If \"%{REQUEST_URI} in { '" . $url . $variant . ".html', '" . $url . $variant . ".html.gz' }\">\n"
					. implode("\n", $lines) . "\n\t</If>";
			}
		}

		if ($blocks === []) {
			self::unlinkFiles($target);
			return;
		}

		$content = "# Celeris : en-têtes de sécurité des copies de ce dossier servies par Apache (recalculé à chaque enregistrement).\n"
			. "<IfModule mod_headers.c>\n" . implode("\n", $blocks) . "\n</IfModule>\n";
		if (!is_file($target) || @file_get_contents($target) !== $content) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			self::writeAtomic($target, $content);
		}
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
		if (self::purgedSince($marker, $start)) {
			return;
		}

		$dir = dirname($file);

		if (!self::makeDir($dir)) {
			return;
		}

		$html = $buffer . "\n<!-- Celeris Cache " . gmdate('Y-m-d H:i:s') . " UTC -->\n";

		/**
		 * Actions des jetons de sécurité (nonces) écrits dans la page : la page
		 * en contenant reçoit une durée de vie plus courte.
		 *
		 * @param list<string> $actions
		 * @param string       $buffer  Contenu HTML de la page.
		 */
		$nonces = function_exists('apply_filters') ? array_values(array_filter((array) apply_filters('celeris_cache_page_nonces', [], $buffer), 'is_string')) : [];

		// Page avec X-Robots-Tag : enregistrée sous un autre nom, précédée de ses en-têtes,
		// et servie uniquement par PHP. Pas de version gzip (réservée à nginx).
		// Réglage « Garder les en-têtes de sécurité » : une page qui en a est enregistrée sous le nom
		// réservé à PHP, jamais servi par Apache ni nginx, qui ne sauraient pas les renvoyer.
		if ($this->storedHeaders !== [] || ($this->securityHeaders !== [] && !empty($this->config['security_headers_php']))) {
			$noindex = self::noindexFile($file);
			// Fichiers des jetons et des en-têtes écrits avant la page : une page fraîche n'est jamais servie sans eux.
			$this->writeNonces($noindex, $nonces);
			if (!$this->writeSecurityHeaders($noindex)) {
				return;
			}
			if ($noindex !== $file && self::writeAtomic($noindex, self::FILE_GUARD . implode("\n", $this->storedHeaders) . "\n\n" . $html)) {
				// L'ancienne version normale ne doit plus être servie, ni par PHP ni par nginx.
				self::unlinkFiles($file, $file . '.gz', self::nonceFile($file), self::headersFile($file));
				// Vidage survenu pendant l'écriture : la copie, peut-être périmée, est retirée.
				if (self::purgedSince($marker, $start)) {
					self::unlinkFiles($noindex, self::nonceFile($noindex), self::headersFile($noindex));
				}
			}
			return;
		}

		// Jetons et en-têtes de sécurité écrits avant la page : une copie n'est jamais servie sans eux.
		$this->writeNonces($file, $nonces);
		if (!$this->writeSecurityHeaders($file)) {
			return;
		}
		$this->writeApacheHeaders($file);

		// Version gzip écrite avant la page et retirée avec elle en cas de vidage pendant l'écriture :
		// Apache la sert d'après sa seule existence, une version gzip restée seule serait servie.
		// Sans version gzip à jour, nginx (gzip_static) servirait l'ancienne : on la supprime.
		$gzip = function_exists('gzencode') ? gzencode($html, 6) : false;
		if ($gzip === false || !self::writeAtomic($file . '.gz', $gzip)) {
			self::unlinkFiles($file . '.gz');
		}

		if (!self::writeAtomic($file, $html)) {
			self::unlinkFiles($file . '.gz');
			return;
		}

		// Vidage survenu entre le contrôle ci-dessus et l'écriture (dossier recréé par makeDir) :
		// la copie, peut-être périmée, est retirée avec sa version gzip.
		if (self::purgedSince($marker, $start)) {
			self::unlinkFiles($file, $file . '.gz', self::nonceFile($file), self::headersFile($file));
			return;
		}

		// En-têtes de sécurité envoyés par PHP, sans le réglage qui les garde : Apache et nginx serviront
		// cette page sans eux. Témoin lu par l'état de l'installation (retiré avec le cache du domaine) :
		// noms des en-têtes et quelques pages concernées.
		if ($this->securityHeaders !== []) {
			$witness = rtrim((string) ($this->config['cache_dir'] ?? ''), '/\\') . '/' . $this->request->host() . '/' . self::UNPROTECTED_WITNESS;
			$names   = array_map(static fn (string $line): string => strtolower(trim(explode(':', $line, 2)[0])), $this->securityHeaders);
			self::noteUnprotected($witness, $names, (string) $this->request->path());
		}

		self::unlinkFiles(self::noindexFile($file), self::nonceFile(self::noindexFile($file)), self::headersFile(self::noindexFile($file)));
	}

	/**
	 * Écrit (ou supprime) la liste des jetons d'une page.
	 *
	 * @param list<string> $nonces
	 */
	private function writeNonces(string $storedFile, array $nonces): void
	{
		if ($nonces === []) {
			self::unlinkFiles(self::nonceFile($storedFile));
			return;
		}

		self::writeAtomic(self::nonceFile($storedFile), self::FILE_GUARD . implode("\n", $nonces) . "\n");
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
		// Fichier PHP (configuration, drop-in) : le temporaire se termine aussi par .php, pour être
		// exécuté (sortie vide) plutôt qu'affiché en texte s'il restait après un arrêt brutal.
		$isPhp = str_ends_with($file, '.php');
		$tmp   = $file . '.' . bin2hex(random_bytes(6)) . ($isPhp ? '.tmp.php' : '.tmp');

		// Créé sans droit d'écriture pour le groupe ni les autres, quel que soit le masque de PHP :
		// la configuration et le drop-in sont des fichiers PHP inclus à chaque requête.
		$mask    = umask(0022);
		$written = file_put_contents($tmp, $data, LOCK_EX);
		umask($mask);

		if ($written !== strlen($data)) {
			if (is_file($tmp)) {
				@unlink($tmp); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			return false;
		}

		// Lisible par le serveur web même si PHP crée ses fichiers avec un masque strict
		// (sinon nginx répond 403 sur les CSS minifiés et les polices locales).
		// Fichier PHP inclus à chaque requête : jamais modifiable par le groupe ni par les autres,
		// même si FS_CHMOD_FILE le permet.
		@chmod($tmp, $isPhp ? self::filePerms() & ~0022 : self::filePerms()); // phpcs:ignore WordPress.PHP.NoSilencedErrors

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
		if ($this->debug && !headers_sent()) {
			header(self::REASON_HEADER . ': ' . $reason);
		}
	}

	/**
	 * Envoie l'en-tête de diagnostic si l'option est active.
	 */
	private function sendStateHeader(string $state): void
	{
		if ($this->debug && !headers_sent()) {
			header(self::HEADER . ': ' . $state);
		}
	}

	/**
	 * Crée un dossier (et ses parents) avec des droits lisibles par le serveur web,
	 * quel que soit le masque de création de PHP. Utilisable sans WordPress (drop-in).
	 */
	public static function makeDir(string $dir): bool
	{
		$dir = rtrim($dir, '/\\');
		if ($dir === '' || is_dir($dir)) {
			return true;
		}

		// Dossiers manquants, en remontant jusqu'au premier parent existant
		// (jamais au-delà : compatible open_basedir).
		$missing = [];
		for ($current = $dir; !is_dir($current); $current = $parent) {
			$missing[] = $current;
			$parent    = dirname($current);
			if ($parent === $current) {
				break;
			}
		}

		// Création concurrente possible : un autre processus a pu le créer entre-temps.
		if (!@mkdir($dir, self::dirPerms(), true) && !is_dir($dir)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false;
		}

		foreach ($missing as $created) {
			@chmod($created, self::dirPerms()); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			// Dossier du cache : jamais listé par un serveur qui affiche le contenu des dossiers
			// (adresses en cache, fichiers de travail .headers.php, .nonces.php, .noindex.html.php).
			if (str_contains(str_replace('\\', '/', $created), '/cache/celeris/') && !is_file($created . '/index.php')) {
				self::writeSilence($created . '/index.php');
			}
		}

		return true;
	}

	/**
	 * Ajoute au témoin des en-têtes de sécurité les noms et la page (au plus 5 pages) : lignes
	 * « h:nom » et « p:/chemin/ ». Réécrit seulement s'il change.
	 *
	 * @param list<string> $names
	 */
	private static function noteUnprotected(string $witness, array $names, string $path): void
	{
		$current = self::readUnprotected($witness);
		$headers = array_values(array_unique(array_merge($current['headers'], array_intersect($names, self::SECURITY_HEADERS))));
		$pages   = $current['pages'];
		if ($path !== '' && $path[0] === '/' && strpbrk($path, "\r\n\0") === false && count($pages) < 5 && !in_array($path, $pages, true)) {
			$pages[] = $path;
		}
		if (is_file($witness) && $headers === $current['headers'] && $pages === $current['pages']) {
			return;
		}

		$lines = array_merge(array_map(static fn (string $name): string => 'h:' . $name, $headers), array_map(static fn (string $page): string => 'p:' . $page, $pages));
		// Ligne de protection en tête : demandé par son adresse, le fichier ne renvoie rien.
		self::writeAtomic($witness, self::FILE_GUARD . implode("\n", $lines) . "\n");

		// Ancien témoin sans protection (lisible en texte) : retiré.
		self::unlinkFiles(dirname($witness) . '/' . self::LEGACY_UNPROTECTED_WITNESS);
	}

	/**
	 * Contenu du témoin des en-têtes de sécurité (vide avant la 1.69.1 : noms inconnus).
	 *
	 * @return array{headers: list<string>, pages: list<string>}
	 */
	public static function readUnprotected(string $witness): array
	{
		$headers = [];
		$pages   = [];
		$content = is_file($witness) ? (string) @file_get_contents($witness, false, null, 0, 8192) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		// Témoin sans sa ligne de protection : pas écrit par cette version, ignoré.
		$content = self::unguard($content) ?? '';
		foreach (explode("\n", $content) as $line) {
			$line = trim($line);
			if (str_starts_with($line, 'h:') && in_array(substr($line, 2), self::SECURITY_HEADERS, true)) {
				$headers[] = substr($line, 2);
			} elseif (str_starts_with($line, 'p:/') && count($pages) < 5) {
				$pages[] = substr($line, 2);
			}
		}

		return ['headers' => array_values(array_unique($headers)), 'pages' => array_values(array_unique($pages))];
	}

	/**
	 * Fichier index.php vide (dossier non listable), droits fixés : avec un masque de PHP à 0000,
	 * il serait sinon modifiable par tous (code PHP exécuté par le serveur).
	 */
	public static function writeSilence(string $file): void
	{
		if (@file_put_contents($file, "<?php\n// Silence.\n") !== false) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@chmod($file, self::filePerms() & ~0022); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}

	/**
	 * Droits des fichiers créés : FS_CHMOD_FILE s'il est défini dans wp-config.php, sinon 0644.
	 */
	public static function filePerms(): int
	{
		return defined('FS_CHMOD_FILE') ? (int) FS_CHMOD_FILE : 0644;
	}

	/**
	 * Droits des dossiers créés : FS_CHMOD_DIR s'il est défini dans wp-config.php, sinon 0755.
	 */
	public static function dirPerms(): int
	{
		return defined('FS_CHMOD_DIR') ? (int) FS_CHMOD_DIR : 0755;
	}
}
