<?php
/**
 * Installation du drop-in advanced-cache.php et de la constante WP_CACHE.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Gère wp-content/advanced-cache.php et la constante WP_CACHE de wp-config.php.
 */
final class DropIn
{
	/** Marqueur présent dans notre drop-in. */
	private const MARKER = 'CELERIS_CACHE_DROPIN';

	/** Commentaire ajouté à la ligne WP_CACHE de wp-config.php. */
	private const WP_CONFIG_COMMENT = '// Celeris Cache';

	/**
	 * Chemin du drop-in.
	 */
	public static function path(): string
	{
		return trailingslashit(WP_CONTENT_DIR) . 'advanced-cache.php';
	}

	/**
	 * Le drop-in en place est le nôtre.
	 */
	public static function isOurs(): bool
	{
		$path = self::path();

		if (!is_file($path)) {
			return false;
		}

		$content = file_get_contents($path);

		return $content !== false && str_contains($content, self::MARKER);
	}

	/**
	 * Un drop-in d'un autre plugin de cache occupe la place.
	 */
	public static function hasConflict(): bool
	{
		$path = self::path();

		// Un fichier vide (laissé par un ancien plugin ou par Duplicator) n'est pas un conflit.
		return is_file($path) && filesize($path) > 0 && !self::isOurs();
	}

	/**
	 * Le drop-in installé correspond à la version du plugin.
	 */
	public static function isUpToDate(): bool
	{
		$content = is_file(self::path()) ? file_get_contents(self::path()) : false;

		return $content !== false && $content === self::render();
	}

	/**
	 * Installe ou met à jour le drop-in.
	 */
	public static function install(): bool
	{
		if (self::hasConflict()) {
			return false;
		}

		if (self::isUpToDate()) {
			return true;
		}

		$ok = Engine\PageCache::writeAtomic(self::path(), self::render());
		Config::invalidateOpcache(self::path());

		return $ok;
	}

	/**
	 * Supprime le drop-in s'il est le nôtre.
	 */
	public static function remove(): void
	{
		if (self::isOurs()) {
			unlink(self::path());
		}
	}

	/**
	 * Contenu du drop-in à partir du modèle.
	 */
	private static function render(): string
	{
		$template = (string) file_get_contents(CELERIS_CACHE_PATH . 'templates/advanced-cache.php.tpl');

		return strtr(
			$template,
			[
				'{{VERSION}}'    => VERSION,
				'{{ENGINE_DIR}}' => var_export(wp_normalize_path(Config::engineDir()), true),
				'{{CONFIG_DIR}}' => var_export(wp_normalize_path(Config::configDir()), true),
			]
		);
	}

	/**
	 * Chemin de wp-config.php (à la racine ou un niveau au-dessus), ou null.
	 */
	public static function wpConfigPath(): ?string
	{
		if (is_file(ABSPATH . 'wp-config.php')) {
			return ABSPATH . 'wp-config.php';
		}

		$parent = dirname(ABSPATH) . '/wp-config.php';
		if (is_file($parent) && !is_file(dirname(ABSPATH) . '/wp-settings.php')) {
			return $parent;
		}

		return null;
	}

	/**
	 * Valeur de WP_CACHE telle qu'écrite dans wp-config.php (null si absente).
	 *
	 * La constante en mémoire ne suffit pas : elle reflète le fichier au
	 * début de la requête, pas après une modification.
	 */
	public static function wpCacheInFile(): ?bool
	{
		$path = self::wpConfigPath();
		if ($path === null) {
			return null;
		}

		$content = (string) file_get_contents($path);
		if (preg_match('/^\s*define\(\s*[\'"]WP_CACHE[\'"]\s*,\s*(\w+)\s*\)\s*;/mi', $content, $matches) !== 1) {
			return null;
		}

		return strtolower($matches[1]) === 'true';
	}

	/**
	 * Active WP_CACHE dans wp-config.php, ou retire notre ligne.
	 *
	 * - Activation : la ligne existante est remplacée (y compris celle laissée
	 *   par un ancien plugin de cache), sinon une ligne est ajoutée juste
	 *   après la balise d'ouverture PHP.
	 * - Désactivation : seule NOTRE ligne (marquée « // Celeris Cache ») est
	 *   retirée ; celle d'un autre plugin de cache n'est jamais touchée.
	 */
	public static function setWpCache(bool $enabled): bool
	{
		$path = self::wpConfigPath();
		if ($path === null) {
			return !$enabled;
		}

		// Site qui interdit les modifications de fichiers : wp-config.php n'est jamais modifié ;
		// la ligne est à ajouter à la main (avis de l'administration).
		if (defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS) {
			return self::wpCacheInFile() === $enabled;
		}

		$content = file_get_contents($path);
		if ($content === false || $content === '') {
			return false;
		}

		// Fins de ligne Windows (CRLF) ou Unix : la ligne s'arrête avant \r.
		$anyLine = '/^[ \t]*define\(\s*[\'"]WP_CACHE[\'"]\s*,\s*\w+\s*\)\s*;[^\r\n]*(?=\r?$)/mi';

		if ($enabled) {
			if (self::wpCacheInFile() === true) {
				return true;
			}

			$line = "define( 'WP_CACHE', true ); " . self::WP_CONFIG_COMMENT;

			if (preg_match($anyLine, $content) === 1) {
				$updated = (string) preg_replace($anyLine, $line, $content, 1);
			} elseif (preg_match('/define\(\s*[\'"]WP_CACHE[\'"]/i', $content) === 1) {
				// WP_CACHE défini autrement (valeur calculée, getenv()…) : une seconde définition
				// provoquerait une alerte de PHP ; la ligne est laissée à la main de l'administrateur.
				return false;
			} else {
				// Après la balise d'ouverture et les éventuels declare(strict_types=1) : PHP exige
				// qu'ils soient les premières instructions du fichier (sinon erreur fatale du site).
				$updated = self::insertWpCacheLine($content, $line);
				if ($updated === null) {
					return false;
				}
			}
		} else {
			// Notre ligne et sa fin de ligne.
			$ours    = '/^[ \t]*define\(\s*[\'"]WP_CACHE[\'"]\s*,\s*\w+\s*\)\s*;[ \t]*' . preg_quote(self::WP_CONFIG_COMMENT, '/') . '[^\r\n]*\r?\n/mi';
			$updated = (string) preg_replace($ours, '', $content, 1, $count);
			if ($count === 0) {
				return true; // Rien à nous dans ce fichier.
			}
		}

		// Garde-fou : on ne réécrit le fichier que si seule la ligne WP_CACHE a changé.
		if ($updated === '' || abs(strlen($updated) - strlen($content)) > 200) {
			return false;
		}

		return self::writeWpConfig($path, $updated);
	}

	/**
	 * Insère la ligne WP_CACHE après la balise d'ouverture et les instructions declare, en lisant
	 * les jetons de PHP (lignes vides, commentaires, plusieurs declare). Le résultat est relu : la
	 * ligne doit être la première instruction du fichier, sinon rien n'est écrit (null) et la ligne
	 * reste à ajouter à la main.
	 */
	private static function insertWpCacheLine(string $content, string $line): ?string
	{
		$scan = self::leadingStatements($content);
		if ($scan === null) {
			return null;
		}

		$at  = $scan['after'];
		$eol = str_contains($content, "\r\n") ? "\r\n" : "\n";

		if ($at > 0 && $content[$at - 1] === "\n") {
			// Début de ligne (balise d'ouverture suivie d'un retour).
			$insert = $line . $eol;
		} elseif (preg_match('/\G[ \t]*\r?\n/', $content, $m, 0, $at) === 1) {
			// Fin d'un declare suivie d'un retour : la ligne va au début de la ligne suivante.
			$at    += strlen($m[0]);
			$insert = $line . $eol;
		} else {
			// Suite sur la même ligne (code, commentaire) : la ligne est isolée sur la sienne.
			$insert = $eol . $line . $eol;
		}

		$updated = substr($content, 0, $at) . $insert . substr($content, $at);

		$check = self::leadingStatements($updated);
		if ($check === null || $check['first'] !== strpos($updated, $line, $at)) {
			return null;
		}

		return $updated;
	}

	/**
	 * Début d'un fichier PHP : position après la balise d'ouverture et le dernier declare
	 * (« after »), et position de la première autre instruction (« first »). null si le fichier ne
	 * commence pas par <?php ou utilise une forme de declare à bloc.
	 *
	 * @return array{after:int, first:int}|null
	 */
	private static function leadingStatements(string $content): ?array
	{
		try {
			$tokens = token_get_all($content);
		} catch (\Throwable) {
			return null;
		}

		if (!isset($tokens[0]) || !is_array($tokens[0]) || $tokens[0][0] !== T_OPEN_TAG) {
			return null;
		}

		$offset = strlen($tokens[0][1]);
		$after  = $offset;
		$count  = count($tokens);

		for ($i = 1; $i < $count; $i++) {
			$token = $tokens[$i];
			$id    = is_array($token) ? $token[0] : null;

			if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
				$offset += strlen($token[1]);
				continue;
			}

			if ($id === T_DECLARE) {
				// declare( … ) ; jusqu'au point-virgule ; la forme à bloc n'est pas gérée.
				for (; $i < $count; $i++) {
					$part    = $tokens[$i];
					$offset += strlen(is_array($part) ? $part[1] : $part);
					if ($part === ';') {
						break;
					}
					if ($part === '{' || $part === ':') {
						return null;
					}
				}
				if ($i >= $count) {
					return null;
				}
				$after = $offset;
				continue;
			}

			return ['after' => $after, 'first' => $offset];
		}

		return null;
	}

	/**
	 * Réécrit wp-config.php sans risque : fichier temporaire dans le même
	 * dossier, mêmes droits, puis renommage. Une requête simultanée ne lit
	 * jamais un fichier vide ou à moitié écrit, et une écriture interrompue
	 * (disque plein) laisse l'original intact.
	 */
	private static function writeWpConfig(string $path, string $content): bool
	{
		// Lien symbolique (configuration partagée d'un déploiement) : c'est le fichier pointé qui est
		// modifié ; le renommage remplacerait sinon le lien par une copie.
		if (is_link($path)) {
			$target = realpath($path);
			if ($target === false) {
				return false;
			}
			$path = $target;
		}

		$dir = dirname($path);

		// Fichier protégé en écriture (durcissement du serveur) : jamais remplacé par renommage.
		if (is_file($path) && !is_writable($path)) {
			return false;
		}

		if (is_writable($dir)) {
			// Nom imprévisible terminé par .php : s'il restait, le serveur l'exécuterait (sortie vide)
			// au lieu d'en afficher le texte, qui contient les identifiants de la base.
			$tmp = $dir . '/.wp-config.celeris-' . bin2hex(random_bytes(16)) . '.tmp.php';

			$mask    = umask(0077);
			$written = file_put_contents($tmp, $content, LOCK_EX);
			umask($mask);

			if ($written === strlen($content)) {
				$perms = fileperms($path);

				if (@rename($tmp, $path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
					// Droits d'origine remis après le renommage : un temporaire en lecture seule
					// ne pourrait plus être supprimé si le renommage échouait (Windows).
					if ($perms !== false) {
						@chmod($path, $perms & 0777); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					}
					Config::invalidateOpcache($path);
					return true;
				}
			}

			if (is_file($tmp)) {
				@chmod($tmp, 0600); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				@unlink($tmp); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}

			// Dossier inscriptible mais écriture ou renommage impossible (disque plein, fichier
			// verrouillé) : pas d'écriture directe, qui pourrait tronquer wp-config.php.
			return false;
		}

		// Dossier non inscriptible mais fichier modifiable : écriture directe, relue, et l'original
		// remis si le contenu écrit ne correspond pas.
		if (!is_writable($path)) {
			return false;
		}

		$original = (string) file_get_contents($path);
		$ok       = file_put_contents($path, $content, LOCK_EX) === strlen($content) && file_get_contents($path) === $content;
		if (!$ok && $original !== '') {
			file_put_contents($path, $original, LOCK_EX);
		}
		Config::invalidateOpcache($path);

		return $ok;
	}

	/**
	 * État complet, pour l'écran d'administration.
	 *
	 * @return array{dropin: bool, conflict: bool, up_to_date: bool, wp_cache: bool, wp_config_writable: bool}
	 */
	public static function status(): array
	{
		$wpConfig = self::wpConfigPath();

		return [
			'dropin'             => self::isOurs(),
			'conflict'           => self::hasConflict(),
			'up_to_date'         => self::isUpToDate(),
			'wp_cache'           => self::wpCacheInFile() === true,
			'wp_config_writable' => $wpConfig !== null && is_writable($wpConfig),
		];
	}
}
