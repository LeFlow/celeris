<?php
/**
 * Diagnostic de l'environnement serveur.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\Config;

defined('ABSPATH') || exit;

/**
 * Informations sur le serveur, lues depuis le serveur lui-même (aucun service
 * externe) : type d'hébergement estimé, serveur web, PHP, mémoire, limites du
 * compte ou du conteneur, stockage en mémoire (tmpfs) et caches d'objets.
 *
 * Lecture seule : rien n'est écrit, aucun fichier de test n'est créé. Une
 * information inaccessible (open_basedir, /proc masqué) est affichée comme
 * telle, jamais estimée. La mémoire totale du serveur n'est pas celle dont
 * dispose le site : sur un hébergement mutualisé, elle est partagée entre
 * tous les comptes.
 */
final class Environment
{
	/** Taille maximale lue d'un fichier système (/proc, /sys). */
	private const MAX_READ = 262144;

	/** Au-delà, une limite cgroup est considérée comme « aucune limite » (valeur par défaut du noyau). */
	private const UNLIMITED = 0x7FFFFFFFFFFFF000;

	/** Fabricants des machines virtuelles (/sys/class/dmi/id/sys_vendor). */
	private const VM_VENDORS = '/QEMU|KVM|VMware|Xen|innotek|VirtualBox|Microsoft Corporation|Amazon|Google|OpenStack|DigitalOcean|Hetzner|Scaleway|Bochs|Parallels|Red Hat/i';

	/**
	 * Lignes du diagnostic (même forme que celles du diagnostic d'URL).
	 *
	 * @return array{checks: list<array{state: string, label: string, detail: string}>, measured: int}
	 */
	public static function collect(): array
	{
		$meminfo = self::meminfo();
		$cgroup  = self::cgroupMemory();
		$mounts  = self::mounts();
		$type    = self::hostingType($meminfo, $cgroup);
		$shm     = self::memoryStorage($mounts);

		$checks = [
			self::check($type['type'] === 'local' ? 'warn' : 'info', __('Hosting type (estimate)', 'celeris-cache'), $type['text']),
			self::check('info', __('Operating system', 'celeris-cache'), self::os()),
			self::check('info', __('Web server', 'celeris-cache'), self::webServer()),
			self::apacheModules(),
			self::php(),
			self::database(),
			self::memory($meminfo),
			self::accountLimit($cgroup, $meminfo),
			self::processors(),
			self::diskCache($mounts),
			$shm['check'],
			self::objectCaches(),
			self::ramVerdict($type, $cgroup, $shm),
		];

		return ['checks' => $checks, 'measured' => time()];
	}

	/* ------------------------------------------------------------------ */
	/* Type d'hébergement                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Type d'hébergement estimé, avec un niveau de confiance et les indices relevés.
	 *
	 * @param array<string, int>                     $meminfo
	 * @param array{limit: ?int, usage: ?int}|null   $cgroup
	 * @return array{type: string, confidence: string, text: string}
	 */
	private static function hostingType(array $meminfo, ?array $cgroup): array
	{
		$clues = [];

		// Poste de développement : adresse locale, ou type d'environnement déclaré par WordPress.
		$host = Config::host();
		if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || preg_match('/\.(test|local|localhost|lan|invalid|example)$/', $host) === 1) {
			$clues[] = sprintf(
				/* translators: %s: host name of the site. */
				__('local address (%s)', 'celeris-cache'),
				$host
			);
		}
		if (function_exists('wp_get_environment_type') && in_array(wp_get_environment_type(), ['local', 'development'], true)) {
			$clues[] = sprintf(
				/* translators: %s: environment type (local, development). */
				__('WordPress environment type “%s”', 'celeris-cache'),
				wp_get_environment_type()
			);
		}
		if ($clues !== []) {
			return self::typeResult('local', 'high', $clues);
		}

		if (PHP_OS_FAMILY !== 'Linux') {
			return self::typeResult('unknown', 'low', [sprintf(
				/* translators: %s: operating system name. */
				__('%s system: the detection is only possible on Linux', 'celeris-cache'),
				PHP_OS_FAMILY
			)]);
		}

		// Conteneur (Docker, Podman, Kubernetes, LXC).
		$init = self::read('/proc/1/cgroup');
		if (@file_exists('/.dockerenv') || @file_exists('/run/.containerenv')) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir.
			return self::typeResult('container', 'high', [__('container marker file present', 'celeris-cache')]);
		}
		if (getenv('KUBERNETES_SERVICE_HOST') !== false) {
			return self::typeResult('container', 'high', [__('Kubernetes environment variables', 'celeris-cache')]);
		}
		if ($init !== null && preg_match('/docker|kubepods|containerd|lxc|libpod/i', $init) === 1) {
			return self::typeResult('container', 'medium', [__('process 1 runs in a container group', 'celeris-cache')]);
		}

		// Hébergement mutualisé : indices cumulés (chacun pris seul est faible).
		$shared  = 0;
		$release = function_exists('php_uname') ? php_uname('r') : '';
		if (str_contains($release, 'lve') || preg_match('#:/lve/?\d*#', (string) self::read('/proc/self/cgroup')) === 1) {
			$shared += 3;
			$clues[] = __('CloudLinux kernel (resources limited per account)', 'celeris-cache');
		}
		if ($meminfo === []) {
			$shared += 2;
			$clues[] = __('system information hidden by the host', 'celeris-cache');
		}
		if ((string) ini_get('open_basedir') !== '') {
			++$shared;
			$clues[] = __('PHP restricted to the folders of the site (open_basedir)', 'celeris-cache');
		}
		$disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
		if (array_intersect(['exec', 'shell_exec', 'proc_open', 'system', 'passthru'], $disabled) !== []) {
			++$shared;
			$clues[] = __('command execution disabled in PHP', 'celeris-cache');
		}
		if (($meminfo['MemTotal'] ?? 0) > 128 * GB_IN_BYTES && ($cgroup === null || $cgroup['limit'] === null)) {
			++$shared;
			$clues[] = __('very large server memory', 'celeris-cache');
		}

		if ($shared >= 3) {
			return self::typeResult('shared', $shared >= 4 ? 'high' : 'medium', $clues);
		}

		// Machine virtuelle (VPS) ou physique (dédié).
		$vendor = trim((string) self::read('/sys/class/dmi/id/sys_vendor'));
		$cpu    = (string) self::read('/proc/cpuinfo');
		if (($vendor !== '' && preg_match(self::VM_VENDORS, $vendor) === 1) || preg_match('/^flags\s*:.*\bhypervisor\b/m', $cpu) === 1) {
			$clues[] = __('virtual machine (hypervisor detected)', 'celeris-cache');

			return self::typeResult('vps', $shared === 0 ? 'medium' : 'low', $clues);
		}

		if ($cpu !== '' && $meminfo !== []) {
			$clues[] = __('no hypervisor detected', 'celeris-cache');

			return self::typeResult('dedicated', 'low', $clues);
		}

		return self::typeResult('unknown', 'low', $clues !== [] ? $clues : [__('not enough information readable', 'celeris-cache')]);
	}

	/**
	 * @param list<string> $clues
	 * @return array{type: string, confidence: string, text: string}
	 */
	private static function typeResult(string $type, string $confidence, array $clues): array
	{
		$types = [
			'shared'    => __('Shared hosting', 'celeris-cache'),
			'vps'       => __('Virtual private server (VPS) or cloud instance', 'celeris-cache'),
			'dedicated' => __('Dedicated server', 'celeris-cache'),
			'container' => __('Container', 'celeris-cache'),
			'local'     => __('Local development environment: the measurements do not reflect the production server', 'celeris-cache'),
			'unknown'   => __('Unknown', 'celeris-cache'),
		];
		$levels = [
			'high'   => __('high confidence', 'celeris-cache'),
			'medium' => __('medium confidence', 'celeris-cache'),
			'low'    => __('low confidence', 'celeris-cache'),
		];

		return [
			'type'       => $type,
			'confidence' => $confidence,
			'text'       => sprintf(
				/* translators: 1: hosting type, 2: confidence level, 3: list of clues. */
				__('%1$s (%2$s). Clues: %3$s.', 'celeris-cache'),
				$types[$type],
				$levels[$confidence],
				implode(', ', $clues)
			),
		];
	}

	/* ------------------------------------------------------------------ */
	/* Système, serveur web, PHP                                           */
	/* ------------------------------------------------------------------ */

	private static function os(): string
	{
		$machine = function_exists('php_uname') ? php_uname('m') : '';

		return PHP_OS_FAMILY . ($machine !== '' ? ' (' . $machine . ')' : '');
	}

	/**
	 * Nom du serveur web, sans numéro de version détaillé ni modules.
	 */
	private static function webServer(): string
	{
		$software = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash((string) $_SERVER['SERVER_SOFTWARE'])) : '';

		foreach (['OpenLiteSpeed', 'LiteSpeed', 'nginx', 'Apache', 'Caddy', 'Microsoft-IIS'] as $name) {
			if (stripos($software, $name) !== false) {
				return $name . (\Celeris\BrowserCache::isApache() ? ' — ' . __('reads the .htaccess files', 'celeris-cache') : '');
			}
		}

		// Serveur inconnu : son nom seul, sans version ni modules.
		$name = trim((string) strtok($software, '/ ('));

		return $name !== '' ? $name : __('Not detected', 'celeris-cache');
	}

	/**
	 * Modules Apache utiles à Celeris (visibles seulement quand PHP tourne
	 * comme module d'Apache : avec PHP-FPM, Apache ne les communique pas).
	 *
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function apacheModules(): array
	{
		$label = __('Apache modules', 'celeris-cache');

		if (!\Celeris\BrowserCache::isApache()) {
			return self::check('info', $label, __('Not applicable: the web server is not Apache.', 'celeris-cache'));
		}
		if (!function_exists('apache_get_modules')) {
			return self::check('info', $label, __('Not visible from PHP (PHP runs separately from Apache, for example with PHP-FPM). The Diagnostic of a page shows whether the rules of Celeris are applied.', 'celeris-cache'));
		}

		$modules = apache_get_modules();
		$wanted  = [
			'mod_rewrite' => __('serving cached pages without PHP', 'celeris-cache'),
			'mod_headers' => __('headers of the cached pages and browser cache', 'celeris-cache'),
			'mod_deflate' => __('compression', 'celeris-cache'),
			'mod_brotli'  => __('Brotli compression', 'celeris-cache'),
			'mod_http2'   => __('HTTP/2', 'celeris-cache'),
			'mod_expires' => __('expiry dates', 'celeris-cache'),
		];

		$present = [];
		$missing = [];
		foreach ($wanted as $module => $role) {
			if (in_array($module, $modules, true)) {
				$present[] = $module;
			} else {
				$missing[] = $module . ' (' . $role . ')';
			}
		}

		$detail = sprintf(
			/* translators: %s: list of Apache modules. */
			__('Present: %s.', 'celeris-cache'),
			$present !== [] ? implode(', ', $present) : __('none', 'celeris-cache')
		);
		if ($missing !== []) {
			$detail .= ' ' . sprintf(
				/* translators: %s: list of Apache modules with their role. */
				__('Missing: %s.', 'celeris-cache'),
				implode(', ', $missing)
			);
		}

		$essential = in_array('mod_rewrite', $modules, true) && in_array('mod_headers', $modules, true);

		return self::check($essential ? 'ok' : 'warn', $label, $detail . ($essential ? '' : ' ' . __('mod_rewrite and mod_headers are needed to serve cached pages with Apache, without PHP.', 'celeris-cache')));
	}

	/**
	 * Serveur de base de données (MySQL ou MariaDB) et version.
	 *
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function database(): array
	{
		global $wpdb;

		$label  = __('Database', 'celeris-cache');
		$server = is_object($wpdb) && method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : '';
		if ($server === '') {
			return self::check('info', $label, __('Not detected', 'celeris-cache'));
		}

		// Ex. « 5.5.5-10.11.6-MariaDB-log » : préfixe de compatibilité retiré.
		$server = (string) preg_replace('/^5\.5\.5-/', '', $server);
		$name   = stripos($server, 'mariadb') !== false ? 'MariaDB' : 'MySQL';
		$version = preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $server, $match) === 1 ? $match[1] : $server;

		return self::check('info', $label, sprintf(
			/* translators: 1: database software, 2: version. */
			__('%1$s %2$s. Not used to serve cached pages: only generated pages query it.', 'celeris-cache'),
			$name,
			$version
		));
	}

	/**
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function php(): array
	{
		$detail = sprintf(
			/* translators: 1: PHP version, 2: PHP interface (fpm-fcgi, apache2handler…), 3: memory limit. */
			__('PHP %1$s, interface %2$s. Memory limit of one PHP request: %3$s (this is not the memory available for a cache).', 'celeris-cache'),
			PHP_VERSION,
			PHP_SAPI,
			(string) ini_get('memory_limit')
		);

		$opcache = function_exists('opcache_get_status') ? @opcache_get_status(false) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- opcache.restrict_api.
		if (is_array($opcache) && !empty($opcache['opcache_enabled'])) {
			$rate = (float) ($opcache['opcache_statistics']['opcache_hit_rate'] ?? 0);

			return self::check('ok', __('PHP', 'celeris-cache'), $detail . ' ' . sprintf(
				/* translators: %s: percentage. */
				__('OPcache enabled (%s of scripts served from memory).', 'celeris-cache'),
				number_format_i18n($rate, 1) . ' %'
			));
		}

		if (filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) {
			return self::check('info', __('PHP', 'celeris-cache'), $detail . ' ' . __('OPcache enabled; its statistics are not accessible.', 'celeris-cache'));
		}

		return self::check('warn', __('PHP', 'celeris-cache'), $detail . ' ' . __('OPcache is disabled: PHP compiles its files again at each request. Ask your host to enable it.', 'celeris-cache'));
	}

	/* ------------------------------------------------------------------ */
	/* Mémoire                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Valeurs de /proc/meminfo en octets (vide si illisible).
	 *
	 * @return array<string, int>
	 */
	private static function meminfo(): array
	{
		$content = self::read('/proc/meminfo');
		if ($content === null || preg_match_all('/^(\w+):\s+(\d+)\s*kB$/m', $content, $matches, PREG_SET_ORDER) === 0) {
			return [];
		}

		$values = [];
		foreach ($matches as $match) {
			$values[$match[1]] = (int) $match[2] * 1024;
		}

		return $values;
	}

	/**
	 * @param array<string, int> $meminfo
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function memory(array $meminfo): array
	{
		$label = __('Server memory', 'celeris-cache');
		if (!isset($meminfo['MemTotal'])) {
			return self::check('info', $label, self::unreadable());
		}

		$detail = sprintf(
			/* translators: 1: total memory, 2: available memory. */
			__('%1$s in total, %2$s available.', 'celeris-cache'),
			size_format($meminfo['MemTotal'], 1),
			isset($meminfo['MemAvailable']) ? size_format($meminfo['MemAvailable'], 1) : __('unknown', 'celeris-cache')
		);
		$detail .= ' ' . (($meminfo['SwapTotal'] ?? 0) > 0
			? sprintf(
				/* translators: 1: swap size, 2: free swap. */
				__('Swap: %1$s (%2$s free).', 'celeris-cache'),
				size_format($meminfo['SwapTotal'], 1),
				size_format($meminfo['SwapFree'] ?? 0, 1)
			)
			: __('No swap.', 'celeris-cache'));
		$detail .= ' ' . __('Memory of the whole machine, shared with all the services and accounts it hosts.', 'celeris-cache');

		$low = isset($meminfo['MemAvailable']) && $meminfo['MemAvailable'] < 0.1 * $meminfo['MemTotal'];

		return self::check($low ? 'warn' : 'info', $label, $detail . ($low ? ' ' . __('Less than 10 % of the memory is available: the server is under memory pressure.', 'celeris-cache') : ''));
	}

	/**
	 * Limite mémoire du groupe de processus de PHP (cgroups v2, puis v1).
	 *
	 * @return array{limit: ?int, usage: ?int}|null null : non mesurable.
	 */
	private static function cgroupMemory(): ?array
	{
		$self = self::read('/proc/self/cgroup');
		if ($self === null) {
			return null;
		}

		// cgroups v2 : ligne « 0::/chemin ».
		if (preg_match('/^0::(\/.*)$/m', $self, $match) === 1) {
			$base = '/sys/fs/cgroup' . rtrim($match[1], '/');
			foreach ([$base, '/sys/fs/cgroup'] as $dir) {
				$max = self::read($dir . '/memory.max');
				if ($max !== null) {
					$max   = trim($max);
					$usage = self::read($dir . '/memory.current');

					return [
						'limit' => $max === 'max' || !ctype_digit($max) || (int) $max >= self::UNLIMITED ? null : (int) $max,
						'usage' => $usage !== null && ctype_digit(trim($usage)) ? (int) trim($usage) : null,
					];
				}
			}
		}

		// cgroups v1 : contrôleur « memory ».
		if (preg_match('/^\d+:[^:]*\bmemory\b[^:]*:(\/.*)$/m', $self, $match) === 1) {
			foreach (['/sys/fs/cgroup/memory' . rtrim($match[1], '/'), '/sys/fs/cgroup/memory'] as $dir) {
				$max = self::read($dir . '/memory.limit_in_bytes');
				if ($max !== null && ctype_digit(trim($max))) {
					$usage = self::read($dir . '/memory.usage_in_bytes');

					return [
						'limit' => (int) trim($max) >= self::UNLIMITED ? null : (int) trim($max),
						'usage' => $usage !== null && ctype_digit(trim($usage)) ? (int) trim($usage) : null,
					];
				}
			}
		}

		return null;
	}

	/**
	 * @param array{limit: ?int, usage: ?int}|null $cgroup
	 * @param array<string, int>                   $meminfo
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function accountLimit(?array $cgroup, array $meminfo): array
	{
		$label = __('Memory limit of the account or container', 'celeris-cache');

		if ($cgroup === null) {
			return self::check('info', $label, PHP_OS_FAMILY === 'Linux'
				? __('Not verifiable: the host does not give access to the limits of the account (cgroups).', 'celeris-cache')
				: self::unreadable());
		}

		if ($cgroup['limit'] === null || (isset($meminfo['MemTotal']) && $cgroup['limit'] >= $meminfo['MemTotal'])) {
			return self::check('info', $label, __('No specific limit: PHP may use the memory of the whole machine.', 'celeris-cache'));
		}

		$detail = sprintf(
			/* translators: %s: memory size. */
			__('Limited to %s.', 'celeris-cache'),
			size_format($cgroup['limit'], 1)
		);
		if ($cgroup['usage'] !== null) {
			$detail .= ' ' . sprintf(
				/* translators: 1: memory used, 2: percentage. */
				__('In use: %1$s (%2$s).', 'celeris-cache'),
				size_format($cgroup['usage'], 1),
				number_format_i18n(100 * $cgroup['usage'] / $cgroup['limit'], 0) . ' %'
			);
		}

		$high = $cgroup['usage'] !== null && $cgroup['usage'] > 0.9 * $cgroup['limit'];

		return self::check($high ? 'warn' : 'info', $label, $detail . ($high ? ' ' . __('The limit is almost reached.', 'celeris-cache') : ''));
	}

	/**
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function processors(): array
	{
		$label = __('Processors', 'celeris-cache');

		$cpu   = self::read('/proc/cpuinfo');
		$count = $cpu !== null ? preg_match_all('/^processor\s*:/m', $cpu) : 0;
		$load  = function_exists('sys_getloadavg') ? @sys_getloadavg() : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors

		if ($count === 0 && !is_array($load)) {
			return self::check('info', $label, self::unreadable());
		}

		$parts = [];
		if ($count > 0) {
			/* translators: %d: number of processors. */
			$parts[] = sprintf(_n('%d processor visible.', '%d processors visible.', $count, 'celeris-cache'), $count);
		}
		if (is_array($load)) {
			$parts[] = sprintf(
				/* translators: 1, 2, 3: load averages over 1, 5 and 15 minutes. */
				__('Load average: %1$s, %2$s, %3$s (1, 5 and 15 minutes).', 'celeris-cache'),
				number_format_i18n((float) $load[0], 2),
				number_format_i18n((float) $load[1], 2),
				number_format_i18n((float) $load[2], 2)
			);
		}

		// Charge supérieure au nombre de processeurs : des processus attendent leur tour.
		$busy = $count > 0 && is_array($load) && (float) $load[1] > $count;

		return self::check($busy ? 'warn' : 'info', $label, implode(' ', $parts) . ($busy ? ' ' . __('The load exceeds the number of processors: requests wait for their turn.', 'celeris-cache') : ''));
	}

	/* ------------------------------------------------------------------ */
	/* Stockage                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Points de montage : chemin => type de système de fichiers.
	 *
	 * @return array<string, string>
	 */
	private static function mounts(): array
	{
		$content = self::read('/proc/self/mounts') ?? self::read('/proc/mounts');
		if ($content === null) {
			return [];
		}

		$mounts = [];
		foreach (explode("\n", $content) as $line) {
			$fields = explode(' ', $line);
			if (count($fields) >= 3) {
				// Les espaces des chemins sont encodés en octal (\040).
				$mounts[stripcslashes($fields[1])] = $fields[2];
			}
		}

		return $mounts;
	}

	/**
	 * Type de système de fichiers d'un chemin (point de montage le plus long qui le contient).
	 *
	 * @param array<string, string> $mounts
	 */
	private static function fsType(string $path, array $mounts): ?string
	{
		$path  = rtrim(wp_normalize_path($path), '/') . '/';
		$found = null;
		$best  = -1;

		foreach ($mounts as $point => $type) {
			$prefix = rtrim($point, '/') . '/';
			if (str_starts_with($path, $prefix) && strlen($prefix) > $best) {
				$best  = strlen($prefix);
				$found = $type;
			}
		}

		return $found;
	}

	/**
	 * @param array<string, string> $mounts
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function diskCache(array $mounts): array
	{
		$dir  = is_dir(Config::cacheDir()) ? Config::cacheDir() : WP_CONTENT_DIR;
		$type = self::fsType($dir, $mounts);
		$free  = @disk_free_space($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$total = @disk_total_space($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$parts = [];
		if ($type !== null) {
			/* translators: %s: file system type (ext4, xfs…). */
			$parts[] = sprintf(__('File system: %s.', 'celeris-cache'), $type);
		}
		if ($free !== false && $total !== false && $total > 0) {
			$parts[] = sprintf(
				/* translators: 1: free disk space, 2: disk size. */
				__('Free space: %1$s of %2$s.', 'celeris-cache'),
				size_format((float) $free, 1),
				size_format((float) $total, 1)
			);
		} elseif ($free !== false) {
			/* translators: %s: disk space. */
			$parts[] = sprintf(__('Free space: %s.', 'celeris-cache'), size_format((float) $free, 1));
		}
		$parts[] = __('Pages read often stay in the memory of the system (page cache): they are not read from the disk at each visit.', 'celeris-cache');

		return self::check('info', __('Storage of the page cache', 'celeris-cache'), implode(' ', $parts));
	}

	/**
	 * Stockage en mémoire /dev/shm : présence, type réel, taille, droits.
	 *
	 * @param array<string, string> $mounts
	 * @return array{check: array{state: string, label: string, detail: string}, usable: ?bool, free: ?float}
	 */
	private static function memoryStorage(array $mounts): array
	{
		$label = __('Memory storage (tmpfs)', 'celeris-cache');
		$path  = '/dev/shm';

		if (PHP_OS_FAMILY !== 'Linux') {
			return ['check' => self::check('info', $label, __('Not available on this system.', 'celeris-cache')), 'usable' => false, 'free' => null];
		}

		$exists = @is_dir($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir.
		if (!$exists) {
			$restricted = (string) ini_get('open_basedir') !== '';

			return [
				'check'  => self::check('info', $label, $restricted
					? __('Not verifiable: PHP cannot reach /dev/shm (open_basedir restriction).', 'celeris-cache')
					: __('/dev/shm is not available.', 'celeris-cache')),
				'usable' => $restricted ? null : false,
				'free'   => null,
			];
		}

		$type     = $mounts[$path] ?? null;
		$total    = @disk_total_space($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$free     = @disk_free_space($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$writable = @is_writable($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$perms    = @fileperms($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$parts = [];
		/* translators: %s: file system type. */
		$parts[] = sprintf(__('Type: %s.', 'celeris-cache'), $type ?? __('unknown', 'celeris-cache'));
		if ($total !== false && $free !== false) {
			$parts[] = sprintf(
				/* translators: 1: size, 2: free size. */
				__('Size: %1$s (%2$s free).', 'celeris-cache'),
				size_format((float) $total, 1),
				size_format((float) $free, 1)
			);
		}
		$parts[] = $writable ? __('Writable by PHP.', 'celeris-cache') : __('Not writable by PHP.', 'celeris-cache');
		// Droits 1777 : dossier commun à tous les comptes du serveur, séparés seulement par les droits des fichiers.
		if ($perms !== false && ($perms & 01777) === 01777) {
			$parts[] = __('Shared by all the users of the server.', 'celeris-cache');
		}

		$usable = $type === 'tmpfs' && $writable && $free !== false && $free > 0;
		if ($type !== null && $type !== 'tmpfs') {
			$parts[] = __('This is not a memory file system: it cannot be used as a memory cache.', 'celeris-cache');
		}

		return [
			'check'  => self::check('info', $label, implode(' ', $parts)),
			'usable' => $type === null ? null : $usable,
			'free'   => $free !== false ? (float) $free : null,
		];
	}

	/* ------------------------------------------------------------------ */
	/* Caches d'objets                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function objectCaches(): array
	{
		$found = [];
		if (extension_loaded('apcu') && function_exists('apcu_enabled') && apcu_enabled()) {
			$found[] = sprintf('APCu (%s)', (string) ini_get('apc.shm_size'));
		}
		if (extension_loaded('redis')) {
			$found[] = __('Redis PHP extension', 'celeris-cache');
		}
		if (extension_loaded('memcached')) {
			$found[] = __('Memcached PHP extension', 'celeris-cache');
		}

		$detail = $found !== []
			? sprintf(
				/* translators: %s: list of PHP extensions. */
				__('Available: %s. Celeris does not use them; no connection is attempted.', 'celeris-cache'),
				implode(', ', $found)
			)
			: __('None (APCu, Redis, Memcached).', 'celeris-cache');

		return self::check('info', __('Object caches', 'celeris-cache'), $detail);
	}

	/* ------------------------------------------------------------------ */
	/* Synthèse                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Possibilité d'un cache en mémoire vive (information seulement).
	 *
	 * @param array{type: string, confidence: string, text: string}                            $type
	 * @param array{limit: ?int, usage: ?int}|null                                              $cgroup
	 * @param array{check: array{state: string, label: string, detail: string}, usable: ?bool, free: ?float} $shm
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function ramVerdict(array $type, ?array $cgroup, array $shm): array
	{
		$label = __('Memory cache (RAM)', 'celeris-cache');
		$note  = ' ' . __('Before considering it, check the response path of a page above: when cached pages are served by PHP, serving them directly by the web server saves far more time than storing them in memory.', 'celeris-cache');

		if ($shm['usable'] === false) {
			return self::check('info', $label, __('No memory storage usable: the disk cache remains the right choice.', 'celeris-cache') . $note);
		}
		if ($shm['usable'] === null) {
			return self::check('info', $label, __('Memory storage not verifiable on this server: the disk cache remains the safe choice.', 'celeris-cache') . $note);
		}
		if ($type['type'] === 'shared' || ($cgroup === null && $type['type'] !== 'dedicated' && $type['type'] !== 'vps')) {
			return self::check('info', $label, __('Memory storage present, but the memory quota of the account cannot be verified: a memory cache would not be safe here.', 'celeris-cache') . $note);
		}

		return self::check('info', $label, __('Memory storage available (tmpfs).', 'celeris-cache') . $note);
	}

	/* ------------------------------------------------------------------ */
	/* Utilitaires                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Explication d'une information système illisible.
	 */
	private static function unreadable(): string
	{
		return PHP_OS_FAMILY === 'Linux'
			? __('Not measurable: the host does not give access to this information.', 'celeris-cache')
			: __('Not measurable on this operating system (Linux only).', 'celeris-cache');
	}

	/**
	 * Contenu d'un fichier système, ou null s'il est illisible (absent, open_basedir).
	 */
	private static function read(string $path): ?string
	{
		if (PHP_OS_FAMILY !== 'Linux' || !@is_readable($path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir.
			return null;
		}

		$content = @file_get_contents($path, false, null, 0, self::MAX_READ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions

		return is_string($content) && $content !== '' ? $content : null;
	}

	/**
	 * @return array{state: string, label: string, detail: string}
	 */
	private static function check(string $state, string $label, string $detail): array
	{
		return ['state' => $state, 'label' => $label, 'detail' => $detail];
	}
}
