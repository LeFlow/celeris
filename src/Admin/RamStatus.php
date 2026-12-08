<?php
/**
 * État et statistiques du cache mémoire facultatif (section Cache).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\Config;
use Celeris\Engine\RamCache;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Lignes d'état affichées sous le réglage « Cache mémoire (RAM) ».
 *
 * Lecture seule : rien n'est modifié, sauf par clear() à la demande de
 * l'administrateur.
 */
final class RamStatus
{
	/**
	 * @return array{checks: list<array{state: string, label: string, detail: string}>, measured: int}
	 */
	public static function collect(): array
	{
		$settings = Settings::get();
		$stats    = RamCache::stats(Config::cacheDir());
		$checks   = [self::availability()];

		if (!$stats['available']) {
			return ['checks' => $checks, 'measured' => time()];
		}

		$checks[] = self::state($settings);
		$checks[] = self::usage($stats, $settings);
		$checks[] = self::traffic($stats);

		return ['checks' => $checks, 'measured' => time()];
	}

	/**
	 * Retire toutes les pages de la mémoire et remet les compteurs à zéro.
	 */
	public static function clear(): int
	{
		return RamCache::clear(Config::cacheDir(), true);
	}

	/**
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function availability(): array
	{
		$label = __('Shared memory (APCu)', 'celeris-cache');

		if (!RamCache::available()) {
			return self::check('warn', $label, __('APCu is not active for PHP on this server: the memory cache cannot be enabled. The disk cache keeps working normally. To use it, ask your host to enable the PHP extension APCu.', 'celeris-cache'));
		}

		$detail = sprintf(
			/* translators: 1: size of the APCu memory (e.g. 32M), 2: PHP SAPI (e.g. fpm-fcgi). */
			__('APCu active (shared memory: %1$s, PHP: %2$s).', 'celeris-cache'),
			(string) ini_get('apc.shm_size'),
			PHP_SAPI
		);

		// PHP en CGI : selon la configuration, chaque processus peut avoir sa propre mémoire.
		if (in_array(PHP_SAPI, ['cgi', 'cgi-fcgi'], true)) {
			return self::check('warn', $label, $detail . ' ' . __('PHP runs as CGI: depending on the configuration, each PHP process may keep its own memory, which makes the memory cache much less effective. Check the share of pages served from memory below.', 'celeris-cache'));
		}

		return self::check('ok', $label, $detail);
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function state(array $settings): array
	{
		$label = __('State', 'celeris-cache');

		if (empty($settings['ram_cache'])) {
			return self::check('info', $label, __('Disabled: cached pages are read from the disk, as usual.', 'celeris-cache'));
		}
		if (empty($settings['enabled'])) {
			return self::check('info', $label, __('Enabled, but the page cache is disabled: nothing is kept in memory.', 'celeris-cache'));
		}

		$direct = (\Celeris\BrowserCache::isApache() && \Celeris\ApacheServe::isEnabled()) || \Celeris\NginxServe::isEnabled();
		if ($direct) {
			return self::check('info', $label, __('Enabled. Cached pages are sent directly by the web server, without PHP: the memory cache only serves the pages that still go through PHP (addresses with ignored parameters, pages with an X-Robots-Tag header, or when the rules of the web server are not applied).', 'celeris-cache'));
		}

		/* translators: %d: number of visits. */
		return self::check('ok', $label, sprintf(__('Enabled: a cached page visited at least %d times is kept in memory, within the budget, and served from there as long as its file on the disk is unchanged.', 'celeris-cache'), RamCache::MIN_HITS));
	}

	/**
	 * @param array<string, mixed> $stats
	 * @param array<string, mixed> $settings
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function usage(array $stats, array $settings): array
	{
		$wanted = (int) $settings['ram_cache_mb'] * MB_IN_BYTES;
		$budget = RamCache::effectiveBudget($wanted);
		$detail = sprintf(
			/* translators: 1: number of pages, 2: memory used, 3: budget. */
			_n('%1$d page in memory, %2$s used of a budget of %3$s.', '%1$d pages in memory, %2$s used of a budget of %3$s.', (int) $stats['pages'], 'celeris-cache'),
			(int) $stats['pages'],
			size_format((int) $stats['bytes'], 1) ?: '0 B',
			size_format($budget)
		);

		// Budget plafonné : APCu est partagé et se vide entièrement quand il est plein.
		if ($budget < $wanted) {
			$detail .= ' ' . sprintf(
				/* translators: 1: budget set, 2: size of the APCu memory. */
				__('The budget set (%1$s) is reduced to half of the APCu memory (%2$s), which is shared with other extensions and is emptied entirely when it is full.', 'celeris-cache'),
				size_format($wanted),
				size_format(RamCache::shmBytes())
			);
		}

		return self::check('info', __('Memory used', 'celeris-cache'), $detail);
	}

	/**
	 * @param array<string, mixed> $stats
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function traffic(array $stats): array
	{
		$label = __('Pages served by PHP from the cache', 'celeris-cache');
		$ram   = (int) $stats['ram'];
		$disk  = (int) $stats['disk'];

		if ($ram + $disk === 0) {
			return self::check('info', $label, __('No page served by PHP from the cache since the counters started.', 'celeris-cache'));
		}

		$detail = sprintf(
			/* translators: 1: pages served from memory, 2: pages served from the disk, 3: percentage, 4: date. */
			__('%1$s from memory, %2$s from the disk (%3$s %% from memory), since %4$s.', 'celeris-cache'),
			number_format_i18n($ram),
			number_format_i18n($disk),
			number_format_i18n(100 * $ram / ($ram + $disk), 1),
			$stats['since'] > 0 ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $stats['since']) : '—'
		);
		$detail .= ' ' . sprintf(
			/* translators: 1: pages put in memory, 2: pages removed. */
			__('Pages put in memory: %1$s; removed to respect the budget: %2$s.', 'celeris-cache'),
			number_format_i18n((int) $stats['stored']),
			number_format_i18n((int) $stats['evicted'])
		);
		$detail .= ' ' . __('Figures of the PHP processes that answered this request.', 'celeris-cache');

		return self::check('info', $label, $detail);
	}

	/**
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function check(string $state, string $label, string $detail): array
	{
		return ['state' => $state, 'label' => $label, 'detail' => $detail];
	}
}
