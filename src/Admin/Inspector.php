<?php
/**
 * Inspection du cache : liste des pages et diagnostic d'une URL.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\Nonces;
use Celeris\Config;
use Celeris\Engine\PageCache;
use Celeris\Engine\Request;

defined('ABSPATH') || exit;

/**
 * Outils de consultation du cache pour l'administration.
 */
final class Inspector
{
	/** Nombre maximal de pages listées. */
	private const MAX_PAGES = 2000;

	/** Nombre de requêtes de chaque série de mesure du chemin de réponse. */
	private const PATH_SAMPLES = 5;

	/**
	 * Pages présentes dans le cache, de la plus récente à la plus ancienne.
	 *
	 * @return array{pages: list<array{url: string, size: int, modified: int, expired: bool}>, truncated: bool}
	 */
	public static function pages(string $search = ''): array
	{
		$root = Config::hostCacheDir();
		if (!is_dir($root)) {
			return ['pages' => [], 'truncated' => false];
		}

		$host     = Config::host();
		$lifespan = Config::build()['lifespan'];
		$pages    = [];

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
		);

		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			$name = $item->getFilename();
			// index.html, index-https.html, leurs versions mobiles (-mobile) et « .noindex.html.php » (en-tête X-Robots-Tag).
			if (!$item->isFile() || preg_match('/^index(-https)?(-mobile)?(?:\.html|\.noindex\.html\.php)$/', $name, $matches) !== 1) {
				continue;
			}

			// Chemin du dossier relatif à la racine de l'hôte = chemin de l'URL.
			$dir  = wp_normalize_path($item->getPath());
			$path = substr($dir, strlen(wp_normalize_path(untrailingslashit($root))));
			// Nom de dossier décodé : segments ré-encodés (« # », « % », « ? »), sinon le lien et le bouton
			// « Vider » viseraient une autre adresse.
			$path = implode('/', array_map('rawurlencode', explode('/', $path)));
			$url  = (($matches[1] ?? '') !== '' ? 'https://' : 'http://') . $host . rtrim($path, '/') . '/';

			if ($search !== '' && stripos($url, $search) === false) {
				continue;
			}

			$modified = $item->getMTime();
			$pages[]  = [
				'url'      => $url,
				'size'     => $item->getSize(),
				'modified' => $modified,
				'expired'  => $lifespan > 0 && $modified + $lifespan < time(),
				'mobile'   => ($matches[2] ?? '') !== '',
			];
		}

		usort($pages, static fn(array $a, array $b): int => $b['modified'] <=> $a['modified']);

		return [
			'pages'     => array_slice($pages, 0, self::MAX_PAGES),
			'truncated' => count($pages) > self::MAX_PAGES,
		];
	}

	/** Durée maximale d'un diagnostic (secondes) : au-delà, les requêtes restantes ne sont pas faites. */
	private const MAX_SECONDS = 40;

	/** Fin du diagnostic en cours (microtime), 0 hors diagnostic. */
	private static float $deadline = 0.0;

	/**
	 * Diagnostic d'une URL : règles appliquées, présence en cache et test réel.
	 *
	 * @return array{url: string, verdict: string, checks: list<array{state: string, label: string, detail: string}>}
	 */
	public static function diagnose(string $url): array
	{
		self::$deadline = microtime(true) + self::MAX_SECONDS;
		$checks         = [];
		$url    = trim($url);

		// Chemin seul : complété avec l'adresse du site.
		if (str_starts_with($url, '/')) {
			$url = home_url($url);
		}

		$parts = wp_parse_url($url);
		$home  = wp_parse_url(home_url());
		$host  = Request::normalizeHost(is_array($parts) ? (string) ($parts['host'] ?? '') : '');

		// Même hôte, mêmes port et protocole possibles que le site, sans identifiants :
		// le diagnostic ne peut pas servir à interroger un autre service du serveur.
		$valid = is_array($parts) && is_array($home)
			&& $host !== '' && $host === Config::host()
			&& in_array($parts['scheme'] ?? '', ['http', 'https'], true)
			&& ($parts['port'] ?? null) === ($home['port'] ?? null)
			&& !isset($parts['user'], $parts['pass']) && !isset($parts['user']);

		if (!$valid) {
			return [
				'url'     => $url,
				'verdict' => 'error',
				'checks'  => [[
					'state'  => 'ko',
					'label'  => __('Invalid URL', 'celeris-cache'),
					'detail' => __('Enter a page address of this site.', 'celeris-cache'),
				]],
			];
		}

		$config = Config::build();
		$https  = ($parts['scheme'] ?? 'http') === 'https';
		$path   = (string) ($parts['path'] ?? '/');
		$query  = (string) ($parts['query'] ?? '');

		// 1. Règles d'exclusion, pour un visiteur anonyme sans cookie.
		if (!$config['enabled']) {
			$checks[] = self::check('ko', __('Page cache', 'celeris-cache'), __('The page cache is disabled in the Cache section.', 'celeris-cache'));
		}

		$request = new Request(
			[
				'REQUEST_METHOD' => 'GET',
				'HTTP_HOST'      => $host,
				'REQUEST_URI'    => $path . ($query !== '' ? '?' . $query : ''),
				'QUERY_STRING'   => $query,
				'HTTPS'          => $https ? 'on' : '',
			],
			[],
			$config
		);

		$bypass = $request->bypassReason();
		if ($bypass !== null) {
			$checks[] = self::check('ko', __('Cache rules', 'celeris-cache'), self::reasonText($bypass));
		} else {
			$checks[] = self::check('ok', __('Cache rules', 'celeris-cache'), __('No rule excludes this URL for an anonymous visitor.', 'celeris-cache'));
		}

		// 2. Fichier en cache.
		$file = $request->cacheFile($config['cache_dir']);
		$file = $file !== null ? PageCache::storedFile($file) : null;
		if ($file !== null) {
			$age = time() - (int) filemtime($file);
			$expired = $config['lifespan'] > 0 && $age > $config['lifespan'];
			$checks[] = self::check(
				$expired ? 'warn' : 'ok',
				__('Cached copy', 'celeris-cache'),
				sprintf(
					/* translators: 1: human-readable duration, 2: file size. */
					$expired ? __('Expired copy, generated %1$s ago (%2$s). It will be regenerated on the next visit.', 'celeris-cache') : __('Generated %1$s ago (%2$s).', 'celeris-cache'),
					human_time_diff(time() - $age),
					size_format((int) filesize($file))
				)
			);
		} else {
			$checks[] = self::check('info', __('Cached copy', 'celeris-cache'), __('This page is not in the cache yet.', 'celeris-cache'));
		}

		// Version mobile séparée (réglage du même nom).
		if (!empty($config['mobile_separate']) && $bypass === null) {
			$mobile = new Request(
				[
					'REQUEST_METHOD'  => 'GET',
					'HTTP_HOST'       => $host,
					'REQUEST_URI'     => $path . ($query !== '' ? '?' . $query : ''),
					'QUERY_STRING'    => $query,
					'HTTPS'           => $https ? 'on' : '',
					'HTTP_USER_AGENT' => Request::MOBILE_USER_AGENT,
				],
				[],
				$config
			);
			$mobileFile = $mobile->cacheFile($config['cache_dir']);
			$mobileFile = $mobileFile !== null ? PageCache::storedFile($mobileFile) : null;
			// Mêmes états que la copie principale : présente, expirée ou absente.
			if ($mobileFile !== null) {
				$mobileAge     = time() - (int) filemtime($mobileFile);
				$mobileExpired = $config['lifespan'] > 0 && $mobileAge > $config['lifespan'];
				$checks[]      = self::check(
					$mobileExpired ? 'warn' : 'ok',
					__('Mobile copy', 'celeris-cache'),
					sprintf(
						/* translators: 1: human-readable duration, 2: file size. */
						$mobileExpired ? __('Expired copy, generated %1$s ago (%2$s). It will be regenerated on the next visit.', 'celeris-cache') : __('Generated %1$s ago (%2$s).', 'celeris-cache'),
						human_time_diff(time() - $mobileAge),
						size_format((int) filesize($mobileFile))
					)
				);
			} else {
				$checks[] = self::check('info', __('Mobile copy', 'celeris-cache'), __('The mobile version of this page is not in the cache yet.', 'celeris-cache'));
			}
		}

		// 3. Test réel : deux requêtes anonymes (la première peut remplir le cache).
		$verdict = 'excluded';
		if ($bypass === null && $config['enabled']) {
			$first = self::fetch($url);

			if ($first['error'] !== '') {
				$checks[] = self::check('warn', __('Live test', 'celeris-cache'), sprintf(
					/* translators: %s: error message. */
					__('The site could not request itself: %s. The rules above remain valid.', 'celeris-cache'),
					$first['error']
				));
				$verdict = 'unknown';
			} elseif ($first['status'] >= 300 && $first['status'] < 400) {
				$checks[] = self::check('ko', __('Live test', 'celeris-cache'), sprintf(
					/* translators: 1: HTTP status code, 2: target URL. */
					__('Anonymous visitors are redirected (HTTP %1$d) to %2$s. Redirections are never cached; this is normal for pages reserved to logged-in users.', 'celeris-cache'),
					$first['status'],
					$first['location']
				));
			} elseif ($first['status'] !== 200) {
				$checks[] = self::check('ko', __('Live test', 'celeris-cache'), sprintf(
					/* translators: %d: HTTP status code. */
					__('The page answers with HTTP %d. Only pages answering 200 are cached.', 'celeris-cache'),
					$first['status']
				));
			} else {
				// STALE : copie expirée servie en attendant sa régénération (réglage du cache).
				$served = ['HIT', 'STALE'];
				$second = in_array($first['state'], $served, true) ? $first : self::fetch($url);

				if (in_array($second['state'], $served, true)) {
					$verdict = 'cached';

					// Temps sans cache : la première requête si elle a généré la page, sinon une requête
					// qui contourne le cache (paramètre d'URL inconnu : page générée, jamais enregistrée).
					$uncached = $first;
					if (in_array($first['state'], $served, true)) {
						$uncached = self::fetch(add_query_arg('celeris-diagnostic', (string) wp_rand(), $url));
					}
					$generated = $uncached['error'] === '' && $uncached['status'] === 200 && !in_array($uncached['state'], $served, true);

					$checks[] = self::check('ok', __('Live test', 'celeris-cache'), ($generated
						? sprintf(
							/* translators: 1: response time without cache, 2: response time with cache. */
							__('The page is served from the cache. Response time: %1$s without cache, %2$s with cache.', 'celeris-cache'),
							self::duration($uncached['time']),
							self::duration($second['time'])
						)
						: sprintf(
							/* translators: %s: response time with cache. */
							__('The page is served from the cache. Response time with cache: %s.', 'celeris-cache'),
							self::duration($second['time'])
						)
					) . ($second['state'] === 'STALE' ? ' ' . __('The copy served has expired: it is served while preloading regenerates it.', 'celeris-cache') : ''));

					$pathFile = $request->cacheFile($config['cache_dir']);
					$checks[] = self::responsePath($url, $query, $pathFile !== null ? PageCache::storedFile($pathFile) : null, $config);
				} elseif ($second['reason'] !== '') {
					$checks[] = self::check('ko', __('Live test', 'celeris-cache'), self::reasonText($second['reason']));
				} elseif ($second['state'] === '' && !empty($config['debug_header']) && $file !== null) {
					// En-tête activé mais absent alors qu'une copie existe : réponse envoyée sans passer par PHP,
					// ni par les règles Apache de Celeris (qui l'ajoutent).
					$checks[] = self::check('info', __('Live test', 'celeris-cache'), sprintf(
						/* translators: %s: response time. */
						__('The page was answered without going through PHP (%s, measured from the server itself): probably sent directly by nginx with the rules of the Tools section, or by a cache placed in front of the site (host proxy, CDN). Neither can add the diagnostic header, so this cannot be confirmed.', 'celeris-cache'),
						self::duration($second['time'])
					));
					$verdict = 'unknown';
				} elseif ($second['state'] === '') {
					$checks[] = self::check('warn', __('Live test', 'celeris-cache'), __('The diagnostic header is disabled (Cache section): the result of the live test cannot be read.', 'celeris-cache'));
					$verdict = 'unknown';
				} else {
					$checks[] = self::check('ko', __('Live test', 'celeris-cache'), __('The page was not stored in the cache, for an unknown reason.', 'celeris-cache'));
				}
			}
		}

		// 4. Jetons de sécurité dans la copie en cache (formulaires, API REST…).
		$stored = $request->cacheFile($config['cache_dir']);
		$stored = $stored !== null ? PageCache::storedFile($stored) : null;
		$nonces = $stored !== null ? PageCache::pageNonces($stored) : [];
		if ($nonces !== []) {
			$limit    = Nonces::safeLifespan();
			$lifespan = (int) $config['lifespan'];
			$checks[] = self::check('info', __('Security tokens', 'celeris-cache'), sprintf(
				/* translators: 1: list of nonce actions, 2: duration. */
				__('The page contains security tokens (nonces: %1$s), valid for a limited time only. So that forms and actions keep working, this page is regenerated at least every %2$s, whatever the cache lifespan.', 'celeris-cache'),
				implode(', ', $nonces),
				human_time_diff(time() - $limit)
			) . ($lifespan > 0 && $lifespan <= $limit ? ' ' . __('The cache lifespan set is already shorter: nothing changes for this page.', 'celeris-cache') : ''));
		}

		return ['url' => $url, 'verdict' => $verdict, 'checks' => $checks];
	}

	/**
	 * Explication en clair d'un code de contournement ou de refus.
	 */
	public static function reasonText(string $code): string
	{
		if (str_starts_with($code, 'status-')) {
			/* translators: %s: HTTP status code. */
			return sprintf(__('The page answers with HTTP %s. Only pages answering 200 are cached.', 'celeris-cache'), substr($code, 7));
		}

		$texts = [
			'method'            => __('Only GET and HEAD requests are cached.', 'celeris-cache'),
			'invalid-path'      => __('The address contains invalid characters.', 'celeris-cache'),
			'outside-site'      => __('The address is outside the WordPress site.', 'celeris-cache'),
			'excluded-area'     => __('Administration, REST API and wp-content files are never cached.', 'celeris-cache'),
			'non-canonical'     => __('The address differs from the real address of the page (dot or space at the end of a segment, different letter case): WordPress shows the same page, but each variant would create its own copy. Only the real address is cached.', 'celeris-cache'),
			'excluded-file'     => __('PHP, XML, TXT and JSON files are never cached.', 'celeris-cache'),
			'feed'              => __('RSS feeds are never cached.', 'celeris-cache'),
			'excluded-uri'      => __('The URL matches an exclusion (Advanced rules, or pages excluded by a compatibility module: cart, checkout, account…).', 'celeris-cache'),
			'query-string'      => __('The URL contains a query parameter that is not in the ignored parameters list (Advanced rules).', 'celeris-cache'),
			'cookie'            => __('A cookie prevents caching (logged-in user, cart…).', 'celeris-cache'),
			'not-html-document' => __('The response is not a complete HTML page.', 'celeris-cache'),
			'donotcachepage'    => __('A plugin or the theme asked not to cache this page (DONOTCACHEPAGE constant).', 'celeris-cache'),
			'session-data'      => __('The PHP session contains data specific to the visitor.', 'celeris-cache'),
			'logged-in'         => __('The visitor was logged in during the request.', 'celeris-cache'),
			'is_404'            => __('“Page not found” (404) pages are never cached.', 'celeris-cache'),
			'is_search'         => __('Search results are never cached.', 'celeris-cache'),
			'is_feed'           => __('RSS feeds are never cached.', 'celeris-cache'),
			'is_preview'        => __('Previews are never cached.', 'celeris-cache'),
			'content-type'      => __('The response is not an HTML page.', 'celeris-cache'),
			'no-store'          => __('The response forbids caching (Cache-Control: no-store or private header), as online shops do on cart and account pages.', 'celeris-cache'),
			'redirect'          => __('The response is a redirection.', 'celeris-cache'),
			'request-cookies'   => __('The request sends cookies and “Cache only pages generated without cookies” is enabled: the page will be saved by preloading or by a visit without cookies.', 'celeris-cache'),
			'ignored-param'     => __('The address has a tracking parameter ignored by the cache (utm_source…) with a value: the existing copy is served, but a page generated for this request is not saved, as it may show the value to every visitor. It will be saved on a visit without this parameter, or by the preload.', 'celeris-cache'),
			'personal-nonce'    => __('The page contains a security token created for this visitor only (session of a shop or an extension): a cached copy would give it to every visitor.', 'celeris-cache'),
			'vary-personal'     => __('The response varies for each request or each visitor (Vary: *, Authorization, or Cookie with cookies sent, or User-Agent for a mobile without a separate mobile cache): one copy cannot suit every visitor.', 'celeris-cache'),
			'authorization'     => __('The visitor is identified by an HTTP authentication (protected site or staging): the page may be specific to them and is not cached.', 'celeris-cache'),
			'mobile-page'       => __('The page was generated for a mobile and asked WordPress whether the visitor uses a mobile (wp_is_mobile()): it may differ from the computer version, and without the separate mobile cache it would be served to everyone. Enable “Separate cache for mobiles” if the theme shows different content on mobiles.', 'celeris-cache'),
			'vary-unknown'      => __('The response varies according to a request header that the cache does not take into account (Vary): the saved copy would be served to visitors who should get another version. If this header does not change the page, add it with the celeris_cache_vary_allowed filter.', 'celeris-cache'),
			'security-headers'  =>__('A security header of the page is too long, or there are too many of them, to be kept with a cached copy: the page is not cached rather than served without this protection.', 'celeris-cache'),
			'csp-nonce'         =>__('The page sends a Content-Security-Policy with a single-use token (nonce): a cached copy would give the same token to every visitor and the policy would no longer protect anything.', 'celeris-cache'),
			'vary-language'     => __('The page changes with the language of the browser (Vary: Accept-Language header): one copy cannot suit every visitor.', 'celeris-cache'),
			'language-mismatch' => __('The page is displayed in another language than the one its language links (hreflang) declare for its address, probably chosen from the language of the browser: it is not cached, so that it is never served to everyone in this language.', 'celeris-cache'),
			'noindex'           => __('The page asks not to be indexed by search engines (X-Robots-Tag header): it is not cached, so that this instruction is kept.', 'celeris-cache'),
			'protocol'          => __('The protocol of the request (http or https) does not match the one detected by WordPress. Behind a proxy, check that WordPress recognises HTTPS.', 'celeris-cache'),
			'set-cookie'        => __('The response sets a login or cart cookie.', 'celeris-cache'),
			'form-cookie'       => __('The page contains a form and the response sets a cookie that only the server can set (HttpOnly): a cached copy would not set it and the form would fail.', 'celeris-cache'),
			'filter'            => __('An integration or an optimisation in progress excluded this page (form protected against spam, Google Fonts being downloaded…). Try again in a moment.', 'celeris-cache'),
		];

		/* translators: %s: technical reason code. */
		return $texts[$code] ?? sprintf(__('Not cached (reason: %s).', 'celeris-cache'), $code);
	}

	/**
	 * Requête anonyme vers le site.
	 *
	 * @return array{status: int, state: string, reason: string, location: string, server: string, php: ?float, time: float, error: string}
	 */
	private static function fetch(string $url): array
	{
		$start = microtime(true);
		// Chaque requête attend au plus 10 s, et jamais au-delà de la fin du diagnostic.
		$left = self::$deadline > 0 ? self::$deadline - $start : 10.0;
		if ($left < 1) {
			return ['status' => 0, 'state' => '', 'reason' => '', 'location' => '', 'server' => '', 'php' => null, 'time' => 0.0, 'error' => __('The diagnostic took too long (the site answers slowly): this check was skipped.', 'celeris-cache')];
		}
		$response = wp_remote_get(
			$url,
			[
				'timeout'     => min(10.0, $left),
				'redirection' => 0,
				'sslverify'   => \Celeris\Urls::verifyLocalSsl(),
				'cookies'     => [],
				'user-agent'  => 'Celeris diagnostic',
				// En-têtes de diagnostic demandés avec la clé du site, même si le réglage est désactivé ;
				// clé envoyée seulement au site lui-même, avec son schéma.
				'headers'     => \Celeris\Urls::isOwnUrl($url, true) ? [PageCache::DEBUG_HEADER => \Celeris\Config::internalKey()] : [],
			]
		);
		$time = microtime(true) - $start;

		if (is_wp_error($response)) {
			return ['status' => 0, 'state' => '', 'reason' => '', 'location' => '', 'server' => '', 'php' => null, 'time' => $time, 'error' => $response->get_error_message()];
		}

		return [
			'status'   => (int) wp_remote_retrieve_response_code($response),
			'state'    => strtoupper((string) wp_remote_retrieve_header($response, PageCache::HEADER)),
			'reason'   => (string) wp_remote_retrieve_header($response, PageCache::REASON_HEADER),
			'location' => (string) wp_remote_retrieve_header($response, 'location'),
			'server'   => strtolower(trim((string) wp_remote_retrieve_header($response, PageCache::SERVER_HEADER))),
			'php'      => self::hitTiming($response),
			'time'     => $time,
			'error'    => '',
		];
	}

	/**
	 * Durée PHP d'une page servie depuis le cache (en-tête Server-Timing), en secondes, ou null.
	 *
	 * @param array<string, mixed> $response
	 */
	private static function hitTiming(array $response): ?float
	{
		$header = wp_remote_retrieve_header($response, 'server-timing');
		$header = is_array($header) ? implode(',', $header) : (string) $header;

		if (preg_match('/(?:^|,)\s*' . preg_quote(PageCache::HIT_TIMING, '/') . ';dur=([0-9.]+)/', $header, $match) !== 1) {
			return null;
		}

		return (float) $match[1] / 1000;
	}

	/**
	 * Chemin de réponse d'une page servie depuis le cache : programme qui
	 * l'envoie (Apache sans PHP, ou PHP), temps de réponse médian mesuré
	 * depuis le serveur lui-même, et comparaison avec le même fichier envoyé
	 * directement par le serveur web quand PHP le sert.
	 *
	 * Mesure locale (le site s'interroge lui-même) : le réseau entre le
	 * visiteur et le serveur n'y figure pas.
	 *
	 * @param array<string, mixed> $config
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function responsePath(string $url, string $query, ?string $stored, array $config): array
	{
		$label   = __('Response path', 'celeris-cache');
		$samples = [];
		for ($i = 0; $i < self::PATH_SAMPLES; $i++) {
			$sample = self::fetch($url);
			if ($sample['error'] === '' && $sample['status'] === 200 && in_array($sample['state'], ['HIT', 'STALE'], true)) {
				$samples[] = $sample;
			}
		}

		if ($samples === []) {
			return self::check('warn', $label, __('The page was not served from the cache during the measurement: try again in a moment.', 'celeris-cache'));
		}

		$times  = array_column($samples, 'time');
		$median = self::median($times);
		$count  = count($samples);
		$last   = end($samples);

		// Règles du .htaccess (ApacheServe) : envoyée par Apache, sans PHP.
		if ($last['server'] === 'apache') {
			return self::check('ok', $label, sprintf(
				/* translators: 1: response time, 2: number of requests. */
				__('Served directly by Apache, without starting PHP: %1$s (median of %2$d requests made from the server itself). This is the fastest path offered by Celeris.', 'celeris-cache'),
				self::duration($median),
				$count
			));
		}

		// Sans en-tête X-Celeris-Server, les versions précédentes du moteur servaient aussi par PHP.
		$phpTimes = array_values(array_filter(array_column($samples, 'php'), 'is_float'));
		$detail   = sprintf(
			/* translators: 1: response time, 2: number of requests. */
			__('Served by PHP (file advanced-cache.php, without loading WordPress): %1$s (median of %2$d requests made from the server itself).', 'celeris-cache'),
			self::duration($median),
			$count
		);
		if ($phpTimes !== []) {
			$detail .= ' ' . sprintf(
				/* translators: %s: duration. */
				__('PHP itself reports %s from the start of the request: the rest is spent by the web server, before PHP starts or while it waits for a free PHP process.', 'celeris-cache'),
				self::duration(self::median($phpTimes))
			);
		}

		// Paramètres d'URL ignorés, page « noindex » : toujours servies par PHP, par construction.
		if ($query !== '') {
			return self::check('info', $label, $detail . ' ' . __('Addresses with parameters are always served by PHP, which removes the ignored parameters.', 'celeris-cache'));
		}
		if ($stored === null || preg_match('/^index(-https)?(-mobile)?\.html$/', basename($stored)) !== 1) {
			return self::check('info', $label, $detail . ' ' . __('This page sends an X-Robots-Tag header: it is always served by PHP, which sends this header again.', 'celeris-cache'));
		}

		// Même fichier demandé à son adresse publique : ce que coûterait un envoi par le serveur web.
		$direct = self::directTime($url, $stored, $config);
		$gain   = $direct !== null ? $median - $direct : null;
		if ($direct !== null) {
			$detail .= ' ' . sprintf(
				/* translators: %s: response time. */
				__('The same file sent directly by the web server answers in %s.', 'celeris-cache'),
				self::duration($direct)
			);
		}

		$worth = $gain === null || $gain >= 0.005;
		$saved = $gain !== null && $gain >= 0.005
			? ' ' . sprintf(
				/* translators: %s: duration. */
				__('Estimated gain: about %s less for each page served from the cache.', 'celeris-cache'),
				self::duration($gain)
			)
			: '';

		if (\Celeris\BrowserCache::isApache()) {
			if (\Celeris\ApacheServe::isEnabled()) {
				return self::check('warn', $label, $detail . ' ' . __('Serving by Apache is enabled, but its rules were not applied: the .htaccess file may not be read (AllowOverride), mod_rewrite may be missing, or a server placed in front of Apache (nginx, proxy) may answer itself. Check the Celeris block at the top of the .htaccess file.', 'celeris-cache'));
			}
			if (!$worth) {
				return self::check('info', $label, $detail . ' ' . __('The difference with a direct sending by Apache is negligible on this server.', 'celeris-cache'));
			}

			return self::check('warn', $label, $detail . ' ' . __('Enable “Serve cached pages with Apache, without PHP” in the Cache section, so that Apache sends cached pages itself.', 'celeris-cache') . $saved);
		}

		if (!empty($GLOBALS['is_nginx'])) {
			// Interrupteur actif mais page servie par PHP : règles absentes de la configuration, ou nginx non rechargé.
			if (\Celeris\NginxServe::isEnabled()) {
				return self::check('warn', $label, $detail . ' ' . __('Serving by nginx is enabled, but its rules were not applied: the two extracts of the Cache section are probably missing from the nginx configuration of the site, or nginx was not reloaded after adding them. Use “Check the nginx rules” in the Cache section.', 'celeris-cache'));
			}
			if (!$worth) {
				return self::check('info', $label, $detail . ' ' . __('The difference with a direct sending by nginx is negligible on this server.', 'celeris-cache'));
			}

			// Les règles restent inactives tant que l'interrupteur (fichier témoin NginxServe::FLAG) est désactivé.
			return self::check('warn', $label, $detail . ' ' . __('Add the two nginx extracts of the Cache section to the configuration of the site (once, then reload nginx), then enable “Serve cached pages with nginx, without PHP”: the rules stay inactive while this switch is disabled.', 'celeris-cache') . $saved);
		}

		return self::check('info', $label, $detail . $saved);
	}

	/**
	 * Temps de réponse médian du fichier en cache demandé directement à son
	 * adresse publique (envoyé par le serveur web, sans PHP), ou null si cette
	 * adresse ne répond pas (accès interdit par le serveur, dossier ailleurs).
	 *
	 * @param array<string, mixed> $config
	 */
	private static function directTime(string $url, string $stored, array $config): ?float
	{
		$root = wp_normalize_path(trailingslashit((string) $config['cache_dir']));
		$file = wp_normalize_path($stored);
		if (!str_starts_with($file, $root)) {
			return null;
		}

		$scheme = (string) wp_parse_url($url, PHP_URL_SCHEME);
		$home   = wp_parse_url(home_url());
		$port   = is_array($home) && isset($home['port']) ? ':' . (int) $home['port'] : '';
		$host   = is_array($home) ? (string) ($home['host'] ?? '') : '';
		$public = $scheme . '://' . $host . $port . \Celeris\Nginx::cacheUrlPath() . '/' . implode('/', array_map('rawurlencode', explode('/', substr($file, strlen($root)))));

		$times = [];
		for ($i = 0; $i < self::PATH_SAMPLES; $i++) {
			$sample = self::fetch($public);
			if ($sample['error'] !== '' || $sample['status'] !== 200) {
				return null;
			}
			$times[] = $sample['time'];
		}

		return self::median($times);
	}

	/**
	 * @param list<float> $values Liste non vide.
	 */
	private static function median(array $values): float
	{
		sort($values);
		$count  = count($values);
		$middle = intdiv($count, 2);

		return $count % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
	}

	private static function duration(float $seconds): string
	{
		return $seconds < 1
			? sprintf('%d ms', (int) round($seconds * 1000))
			: sprintf('%s s', number_format_i18n($seconds, 2));
	}

	/**
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function check(string $state, string $label, string $detail): array
	{
		return ['state' => $state, 'label' => $label, 'detail' => $detail];
	}
}
