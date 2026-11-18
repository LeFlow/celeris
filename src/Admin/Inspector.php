<?php
/**
 * Inspection du cache : liste des pages et diagnostic d'une URL.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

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
			if (!$item->isFile() || ($name !== 'index.html' && $name !== 'index-https.html')) {
				continue;
			}

			// Chemin du dossier relatif à la racine de l'hôte = chemin de l'URL.
			$dir  = wp_normalize_path($item->getPath());
			$path = substr($dir, strlen(wp_normalize_path(untrailingslashit($root))));
			$url  = ($name === 'index-https.html' ? 'https://' : 'http://') . $host . rtrim($path, '/') . '/';

			if ($search !== '' && stripos($url, $search) === false) {
				continue;
			}

			$modified = $item->getMTime();
			$pages[]  = [
				'url'      => $url,
				'size'     => $item->getSize(),
				'modified' => $modified,
				'expired'  => $lifespan > 0 && $modified + $lifespan < time(),
			];
		}

		usort($pages, static fn(array $a, array $b): int => $b['modified'] <=> $a['modified']);

		return [
			'pages'     => array_slice($pages, 0, self::MAX_PAGES),
			'truncated' => count($pages) > self::MAX_PAGES,
		];
	}

	/**
	 * Diagnostic d'une URL : règles appliquées, présence en cache et test réel.
	 *
	 * @return array{url: string, verdict: string, checks: list<array{state: string, label: string, detail: string}>}
	 */
	public static function diagnose(string $url): array
	{
		$checks = [];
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
		if ($file !== null && is_file($file)) {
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
				$second = $first['state'] === 'HIT' ? $first : self::fetch($url);

				if ($second['state'] === 'HIT') {
					$verdict  = 'cached';
					$checks[] = self::check('ok', __('Live test', 'celeris-cache'), sprintf(
						/* translators: 1: response time without cache, 2: response time with cache. */
						__('The page is served from the cache. Response time: %1$s without cache, %2$s with cache.', 'celeris-cache'),
						self::duration($first['time']),
						self::duration($second['time'])
					));
				} elseif ($second['reason'] !== '') {
					$checks[] = self::check('ko', __('Live test', 'celeris-cache'), self::reasonText($second['reason']));
				} elseif ($second['state'] === '') {
					$checks[] = self::check('warn', __('Live test', 'celeris-cache'), __('The diagnostic header is disabled (Cache section): the result of the live test cannot be read.', 'celeris-cache'));
					$verdict = 'unknown';
				} else {
					$checks[] = self::check('ko', __('Live test', 'celeris-cache'), __('The page was not stored in the cache, for an unknown reason.', 'celeris-cache'));
				}
			}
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
			'excluded-file'     => __('PHP, XML, TXT and JSON files are never cached.', 'celeris-cache'),
			'feed'              => __('RSS feeds are never cached.', 'celeris-cache'),
			'excluded-uri'      => __('The URL matches an exclusion (Advanced rules, or WooCommerce cart, checkout and account pages).', 'celeris-cache'),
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
			'no-store'          => __('The response forbids caching (Cache-Control: no-store or private header), as WooCommerce does on cart and account pages.', 'celeris-cache'),
			'redirect'          => __('The response is a redirection.', 'celeris-cache'),
			'noindex'           => __('The page asks not to be indexed by search engines (X-Robots-Tag header): it is not cached, so that this instruction is kept.', 'celeris-cache'),
			'protocol'          => __('The protocol of the request (http or https) does not match the one detected by WordPress. Behind a proxy, check that WordPress recognises HTTPS.', 'celeris-cache'),
			'set-cookie'        => __('The response sets a login or cart cookie.', 'celeris-cache'),
			'filter'            => __('An integration or an optimisation in progress excluded this page (form protected against spam, Google Fonts being downloaded…). Try again in a moment.', 'celeris-cache'),
		];

		/* translators: %s: technical reason code. */
		return $texts[$code] ?? sprintf(__('Not cached (reason: %s).', 'celeris-cache'), $code);
	}

	/**
	 * Requête anonyme vers le site.
	 *
	 * @return array{status: int, state: string, reason: string, location: string, time: float, error: string}
	 */
	private static function fetch(string $url): array
	{
		$start    = microtime(true);
		$response = wp_remote_get(
			$url,
			[
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => false,
				'cookies'     => [],
				'user-agent'  => 'Celeris diagnostic',
			]
		);
		$time = microtime(true) - $start;

		if (is_wp_error($response)) {
			return ['status' => 0, 'state' => '', 'reason' => '', 'location' => '', 'time' => $time, 'error' => $response->get_error_message()];
		}

		return [
			'status'   => (int) wp_remote_retrieve_response_code($response),
			'state'    => strtoupper((string) wp_remote_retrieve_header($response, PageCache::HEADER)),
			'reason'   => (string) wp_remote_retrieve_header($response, PageCache::REASON_HEADER),
			'location' => (string) wp_remote_retrieve_header($response, 'location'),
			'time'     => $time,
			'error'    => '',
		];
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
