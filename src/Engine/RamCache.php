<?php
/**
 * Cache mémoire (RAM) des pages servies par PHP : niveau 1 devant les
 * fichiers du cache (niveau 2).
 *
 * Facultatif (réglage ram_cache, désactivé par défaut). Chargé par
 * PageCache seulement quand le réglage est actif : sans lui, ce fichier
 * n'est jamais lu et le service des pages est inchangé.
 *
 * Utilisable sans WordPress (drop-in) : aucune fonction WordPress ici.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Engine;

/**
 * Copie en mémoire partagée (APCu) des pages les plus demandées.
 *
 * Sûreté : le fichier sur le disque reste la seule référence. Une copie
 * en mémoire n'est servie que si le fichier existe toujours, avec la même
 * signature (taille, date, inode, date de changement) que lors de sa mise
 * en mémoire : vidage, expiration, régénération ou suppression d'une page
 * la rendent aussitôt caduque, sans que le reste du plugin ait à s'en
 * occuper. Une page n'est mise en mémoire qu'au moins MIN_AGE secondes
 * après son écriture : une réécriture ultérieure a forcément une autre
 * date, même là où l'inode n'est pas fourni (Windows).
 *
 * Mémoire partagée : APCu sert aussi à d'autres extensions (cache d'objets…)
 * et, réglé par défaut (apc.ttl=0), se vide entièrement quand il est plein.
 * Le budget est donc plafonné à SHM_SHARE de apc.shm_size. Les copies
 * dont le fichier a disparu (vidage d'une page) sont retirées par prune().
 *
 * Ce cache ne concerne que les pages servies par PHP (advanced-cache.php) :
 * les pages envoyées directement par Apache ou nginx ne passent jamais ici.
 *
 * Intégrité : APCu peut être partagé avec d'autres sites du même groupe de
 * processus PHP, qui peuvent lire et écrire ses clés (open_basedir protège
 * les fichiers, pas cette mémoire). Chaque copie est donc signée (HMAC
 * SHA-256 du fichier, de sa signature, des en-têtes et du contenu) avec un
 * secret aléatoire rangé dans le fichier de configuration du domaine, jamais
 * dans APCu : une copie modifiée ou fabriquée ailleurs est refusée, et la
 * page est servie depuis le disque. Sans secret, le cache mémoire reste inactif.
 */
final class RamCache
{
	/** Visites servies depuis le disque avant la mise en mémoire d'une page. */
	public const MIN_HITS = 2;

	/** Âge minimal du fichier (secondes) avant sa mise en mémoire. */
	private const MIN_AGE = 2;

	/** Taille maximale d'une page mise en mémoire (octets). */
	public const MAX_ENTRY = 2097152;

	/** Durée de vie d'une copie en mémoire (secondes) : la mémoire se libère d'elle-même. */
	private const TTL = 86400;

	/** Durée du compteur de visites d'une page pas encore en mémoire (secondes). */
	private const COUNT_TTL = 3600;

	/** Durée maximale du verrou de l'index (secondes), au cas où un processus s'arrête en le tenant. */
	private const LOCK_TTL = 5;

	/** Part maximale de la mémoire APCu (apc.shm_size) utilisée par les pages d'une installation. */
	public const SHM_SHARE = 0.5;

	/** Bornes du budget mémoire (Mo), reprises par les réglages. */
	public const MIN_MB = 8;

	public const MAX_MB = 1024;

	/** Compteurs des statistiques. */
	private const STATS = ['ram' => 's:ram', 'disk' => 's:disk', 'stored' => 's:stored', 'evicted' => 's:evicted'];

	/** Longueur minimale du secret de signature (caractères). */
	private const MIN_SECRET = 32;

	private function __construct(
		private readonly string $prefix,
		private readonly int $budget,
		#[\SensitiveParameter]
		private readonly string $secret,
	) {
	}

	/**
	 * APCu chargé et actif pour cette requête (apc.enabled, et apc.enable_cli en ligne de commande).
	 */
	public static function available(): bool
	{
		return function_exists('apcu_enabled') && function_exists('apcu_fetch') && apcu_enabled();
	}

	/**
	 * Instance pour la configuration du drop-in, ou null si le réglage est
	 * désactivé ou APCu indisponible (le service reste alors celui du disque).
	 *
	 * @param array<string, mixed> $config
	 */
	public static function fromConfig(array $config): ?self
	{
		if (empty($config['ram_cache']) || !self::available()) {
			return null;
		}

		// Sans secret (configuration écrite par une version antérieure), aucune copie ne pourrait être vérifiée.
		$secret = (string) ($config['ram_secret'] ?? '');
		$budget = self::effectiveBudget((int) ($config['ram_cache_bytes'] ?? 0));
		if ($budget <= 0 || strlen($secret) < self::MIN_SECRET) {
			return null;
		}

		return new self(self::prefix((string) ($config['cache_dir'] ?? '')), $budget, $secret);
	}

	/**
	 * Budget réellement appliqué (octets) : le réglage, plafonné à
	 * SHM_SHARE de la mémoire APCu quand sa taille est connue.
	 */
	public static function effectiveBudget(int $budget): int
	{
		$shm = self::shmBytes();

		return $shm > 0 ? min($budget, (int) ($shm * self::SHM_SHARE)) : $budget;
	}

	/**
	 * Taille de la mémoire APCu (apc.shm_size, « 32M » par défaut), en octets ; 0 si inconnue.
	 */
	public static function shmBytes(): int
	{
		$value = trim((string) ini_get('apc.shm_size'));
		if (!preg_match('/^(\d+)\s*([KMG]?)/i', $value, $match)) {
			return 0;
		}

		$factor = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper($match[2])];

		return (int) $match[1] * $factor;
	}

	/**
	 * Préfixe des clés : APCu est partagé par tous les sites d'un même groupe
	 * de processus PHP, chaque installation a donc ses propres clés.
	 */
	public static function prefix(string $cacheDir): string
	{
		return 'celeris:' . substr(md5(rtrim(str_replace('\\', '/', $cacheDir), '/')), 0, 12) . ':';
	}

	/**
	 * Copie en mémoire du fichier ouvert, si elle correspond toujours au disque.
	 *
	 * @param array<int|string, int> $stat Résultat de fstat() sur le fichier ouvert.
	 * @return array{headers: list<string>, body: string}|null
	 */
	public function fetch(string $file, array $stat): ?array
	{
		$key   = $this->prefix . 'p:' . md5($file);
		$entry = apcu_fetch($key);

		if (!is_array($entry)) {
			return null;
		}

		$sig = self::signature($stat);
		if (($entry['sig'] ?? null) !== $sig || !is_string($entry['b'] ?? null) || !is_array($entry['h'] ?? null) || !is_string($entry['m'] ?? null)) {
			// Fichier réécrit ou remplacé depuis, ou copie d'une version sans signature : copie caduque.
			apcu_delete($key);
			return null;
		}

		$headers = $entry['h'];
		if (!array_is_list($headers) || count($headers) !== count(array_filter($headers, 'is_string'))) {
			apcu_delete($key);
			return null;
		}

		// Copie modifiée ou fabriquée hors de cette installation : refusée, la page est servie depuis le disque.
		if (!hash_equals($this->mac($file, $sig, $headers, $entry['b']), $entry['m'])) {
			apcu_delete($key);
			return null;
		}

		return ['headers' => $headers, 'body' => $entry['b']];
	}

	/**
	 * Page envoyée depuis la mémoire : compte la visite. Appelé seulement
	 * quand la page est réellement envoyée (ni HEAD ni 304), comme wants()
	 * pour le disque, pour que la part servie depuis la mémoire soit juste.
	 */
	public function served(): void
	{
		$this->count('ram');
	}

	/**
	 * Page envoyée depuis le disque : compte la visite et indique si la page
	 * doit être mise en mémoire à cette occasion.
	 *
	 * @param array<int|string, int> $stat
	 */
	public function wants(string $file, array $stat): bool
	{
		$this->count('disk');

		$size = (int) ($stat['size'] ?? 0);
		if ($size <= 0 || $size > self::MAX_ENTRY || $size > $this->budget) {
			return false;
		}

		// Fichier trop récent : une réécriture dans la même seconde aurait la même date.
		if ((int) ($stat['mtime'] ?? 0) > time() - self::MIN_AGE) {
			return false;
		}

		$key = $this->prefix . 'n:' . md5($file);
		apcu_add($key, 0, self::COUNT_TTL);
		$hits = apcu_inc($key);

		return is_int($hits) && $hits >= self::MIN_HITS;
	}

	/**
	 * Met une page en mémoire, dans la limite du budget : les pages mises en
	 * mémoire le plus anciennement sont retirées en premier.
	 *
	 * L'index est modifié sous verrou : sans lui, deux mises en mémoire
	 * simultanées pourraient en perdre une, qui échapperait au budget. Verrou
	 * déjà pris : la page n'est pas mise en mémoire cette fois-ci (elle le
	 * sera à une prochaine visite).
	 *
	 * @param array<int|string, int> $stat    Signature du fichier dont le contenu a été lu.
	 * @param list<string>           $headers En-têtes conservés avec la page (page « noindex »).
	 * @param int                    $offset  Position du début de la page dans le fichier.
	 */
	public function store(string $file, array $stat, array $headers, string $body, int $offset): void
	{
		// Lecture incomplète (fichier tronqué, remplacé pendant la lecture) : rien n'est mis en mémoire.
		if ($body === '' || $offset + strlen($body) !== (int) ($stat['size'] ?? -1)) {
			return;
		}

		if (!self::lock($this->prefix)) {
			return;
		}

		try {
			$hash  = md5($file);
			$bytes = strlen($body);
			$index = self::liveIndex($this->prefix);
			unset($index[$hash]);

			// Budget : les plus anciennes copies sortent d'abord (ordre d'insertion de l'index).
			$total = self::total($index);
			while ($index !== [] && $total + $bytes > $this->budget) {
				$oldest = (string) array_key_first($index);
				$total -= $index[$oldest]['b'];
				unset($index[$oldest]);
				apcu_delete($this->prefix . 'p:' . $oldest);
				$this->count('evicted');
			}

			// Mémoire APCu pleine (apc.shm_size) : apcu_store échoue, la page reste servie depuis le disque.
			$sig = self::signature($stat);
			$mac = $this->mac($file, $sig, $headers, $body);
			if (apcu_store($this->prefix . 'p:' . $hash, ['sig' => $sig, 'h' => $headers, 'b' => $body, 'm' => $mac], self::TTL)) {
				$index[$hash] = ['b' => $bytes, 'f' => $file];
				apcu_delete($this->prefix . 'n:' . $hash);
				$this->count('stored');
			}

			apcu_store($this->prefix . 'idx', $index);
		} finally {
			self::unlock($this->prefix);
		}
	}

	/**
	 * Statistiques du cache mémoire d'une installation, telles que les voient
	 * les processus PHP de la requête en cours.
	 *
	 * @return array{available: bool, pages: int, bytes: int, ram: int, disk: int, stored: int, evicted: int, since: int}
	 */
	public static function stats(string $cacheDir): array
	{
		$stats = ['available' => self::available(), 'pages' => 0, 'bytes' => 0, 'ram' => 0, 'disk' => 0, 'stored' => 0, 'evicted' => 0, 'since' => 0];
		if (!$stats['available']) {
			return $stats;
		}

		$prefix = self::prefix($cacheDir);
		$index  = self::liveIndex($prefix);

		$stats['pages'] = count($index);
		$stats['bytes'] = self::total($index);
		foreach (self::STATS as $name => $key) {
			$value         = apcu_fetch($prefix . $key);
			$stats[$name]  = is_int($value) ? $value : 0;
		}
		$since          = apcu_fetch($prefix . 's:since');
		$stats['since'] = is_int($since) ? $since : 0;

		return $stats;
	}

	/**
	 * Retire de la mémoire toutes les pages d'une installation (et remet les
	 * statistiques à zéro si demandé). Sans effet si APCu est indisponible.
	 *
	 * Toutes les clés de pages de l'installation sont retirées, y compris
	 * celles absentes de l'index (index perdu, mémoire vidée en partie).
	 *
	 * @return int Nombre de pages retirées.
	 */
	public static function clear(string $cacheDir, bool $resetStats = false): int
	{
		if (!self::available()) {
			return 0;
		}

		$prefix = self::prefix($cacheDir);
		$count  = 0;

		if (class_exists('APCUIterator')) {
			$pages = new \APCUIterator('/^' . preg_quote($prefix . 'p:', '/') . '/', APC_ITER_KEY);
			$count = $pages->getTotalCount();
			apcu_delete($pages);
			apcu_delete(new \APCUIterator('/^' . preg_quote($prefix . 'n:', '/') . '/', APC_ITER_KEY));
		} else {
			$index = apcu_fetch($prefix . 'idx');
			foreach (is_array($index) ? array_keys($index) : [] as $hash) {
				if (apcu_delete($prefix . 'p:' . $hash)) {
					$count++;
				}
			}
		}
		apcu_delete($prefix . 'idx');

		if ($resetStats) {
			foreach (self::STATS as $key) {
				apcu_delete($prefix . $key);
			}
			apcu_delete($prefix . 's:since');
		}

		return $count;
	}

	/**
	 * Retire de la mémoire les copies dont le fichier n'existe plus (page
	 * vidée seule, pages expirées supprimées) : elles ne seraient jamais
	 * servies, mais occuperaient le budget jusqu'à leur éviction.
	 *
	 * @return int Nombre de pages retirées.
	 */
	public static function prune(string $cacheDir): int
	{
		if (!self::available()) {
			return 0;
		}

		$prefix = self::prefix($cacheDir);
		if (!self::lock($prefix)) {
			return 0;
		}

		try {
			$index   = self::liveIndex($prefix);
			$removed = 0;

			clearstatcache();
			foreach ($index as $hash => $entry) {
				if (!is_file($entry['f'])) {
					apcu_delete($prefix . 'p:' . $hash);
					unset($index[$hash]);
					$removed++;
				}
			}

			if ($removed > 0) {
				apcu_store($prefix . 'idx', $index);
			}

			return $removed;
		} finally {
			self::unlock($prefix);
		}
	}

	/**
	 * Index des pages en mémoire (empreinte => octets et fichier), sans
	 * celles déjà retirées par APCu (durée de vie écoulée, mémoire pleine).
	 *
	 * @return array<string, array{b: int, f: string}>
	 */
	private static function liveIndex(string $prefix): array
	{
		$index = apcu_fetch($prefix . 'idx');
		if (!is_array($index)) {
			return [];
		}

		$live = [];
		foreach ($index as $hash => $entry) {
			if (is_string($hash) && is_array($entry) && is_int($entry['b'] ?? null) && is_string($entry['f'] ?? null) && apcu_exists($prefix . 'p:' . $hash)) {
				$live[$hash] = ['b' => $entry['b'], 'f' => $entry['f']];
			}
		}

		return $live;
	}

	/**
	 * @param array<string, array{b: int, f: string}> $index
	 */
	private static function total(array $index): int
	{
		return (int) array_sum(array_column($index, 'b'));
	}

	private static function lock(string $prefix): bool
	{
		return apcu_add($prefix . 'lock', 1, self::LOCK_TTL);
	}

	private static function unlock(string $prefix): void
	{
		apcu_delete($prefix . 'lock');
	}

	/**
	 * Incrémente un compteur des statistiques.
	 */
	private function count(string $name): void
	{
		$key = $this->prefix . self::STATS[$name];
		if (apcu_add($key, 1, 0)) {
			apcu_add($this->prefix . 's:since', time(), 0);
			return;
		}
		apcu_inc($key);
	}

	/**
	 * Code d'authentification d'une copie : lie le contenu et les en-têtes au
	 * fichier et à son état sur le disque. Calculé par morceaux, sans copier
	 * la page en mémoire.
	 *
	 * @param list<string> $headers
	 */
	private function mac(string $file, string $sig, array $headers, string $body): string
	{
		$context = hash_init('sha256', HASH_HMAC, $this->secret);
		hash_update($context, strlen($file) . ':' . $file . "\n" . $sig . "\n" . count($headers) . "\n");
		foreach ($headers as $line) {
			hash_update($context, strlen($line) . ':' . $line . "\n");
		}
		hash_update($context, $body);

		return hash_final($context);
	}

	/**
	 * Signature d'un fichier : change à chaque réécriture (renommage atomique),
	 * suppression ou remplacement.
	 *
	 * @param array<int|string, int> $stat
	 */
	private static function signature(array $stat): string
	{
		return implode(':', [(int) ($stat['size'] ?? 0), (int) ($stat['mtime'] ?? 0), (int) ($stat['ino'] ?? 0), (int) ($stat['ctime'] ?? 0), (int) ($stat['dev'] ?? 0)]);
	}
}
