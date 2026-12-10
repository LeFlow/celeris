<?php
/**
 * Cache navigateur des fichiers statiques.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Demande aux navigateurs de garder longtemps les fichiers statiques (CSS,
 * JS, polices, images, vidéos) : une visite suivante ne les télécharge plus.
 *
 * - Apache / LiteSpeed : règles écrites dans le .htaccess du site, entre
 *   « # BEGIN Celeris » et « # END Celeris ». Rien n'est modifié en dehors de
 *   ces marqueurs ; le bloc est retiré à la désactivation et à la suppression.
 * - nginx : bloc à copier dans la configuration du serveur (écran Outils).
 *
 * Seuls les fichiers réels sont concernés (règles par extension) : une
 * réponse générée par PHP (feuille de style dynamique, page HTML) ne l'est
 * jamais. Les pages servies depuis le cache portent « Cache-Control: no-cache ».
 *
 * Durées : un an pour CSS, JS et polices (WordPress ajoute un numéro de
 * version à leur adresse, ?ver=, qui change à chaque mise à jour), six mois
 * pour les images et les médias (un fichier remplacé sous le même nom
 * resterait affiché jusqu'à expiration ; la médiathèque crée toujours un
 * nouveau nom).
 */
final class BrowserCache
{
	/** Marqueur du bloc dans .htaccess. */
	private const MARKER = 'Celeris';

	/** Résultat du dernier contrôle des en-têtes réellement servis. */
	private const CHECK_TRANSIENT = 'celeris_browser_cache_check';

	private const YEAR = 31536000;

	private const HALF_YEAR = 15552000;

	/** Durée en dessous de laquelle un en-tête est jugé trop court (7 jours). */
	private const MIN_AGE = 604800;

	/**
	 * Familles de fichiers : extensions, durée (secondes).
	 *
	 * @var array<string, array{0: list<string>, 1: int}>
	 */
	private const TYPES = [
		'code'   => [['css', 'js', 'mjs'], self::YEAR],
		'fonts'  => [['woff2', 'woff', 'ttf', 'otf', 'eot'], self::YEAR],
		'images' => [['avif', 'webp', 'jpg', 'jpeg', 'png', 'gif', 'svg', 'ico', 'bmp'], self::HALF_YEAR],
		'media'  => [['mp4', 'webm', 'ogv', 'mp3', 'ogg', 'wav', 'm4a'], self::HALF_YEAR],
	];

	public static function isEnabled(): bool
	{
		return (bool) Settings::get()['browser_cache'];
	}

	/**
	 * Serveur qui lit les fichiers .htaccess (Apache, LiteSpeed).
	 */
	public static function isApache(): bool
	{
		global $is_apache;

		return !empty($is_apache);
	}

	/**
	 * Écrit ou retire les règles selon le réglage (enregistrement des réglages,
	 * activation, mise à jour).
	 *
	 * @return string written, removed, unchanged, not-writable ou not-apache.
	 */
	public static function sync(): string
	{
		delete_transient(self::CHECK_TRANSIENT);

		// Bloc commun : cache navigateur et livraison des copies WebP (Optimizer\WebpCopies).
		if (!self::isEnabled() && !Optimizer\WebpCopies::rulesWanted() && !ApacheServe::isEnabled()) {
			return self::remove();
		}

		if (!self::isApache()) {
			return 'not-apache';
		}

		return self::update(self::apacheRules(self::servingWanted()));
	}

	/**
	 * Règles de service par Apache à écrire : pas quand le site était injoignable depuis lui-même
	 * au dernier essai (transitoire d'un jour, voir update()).
	 */
	private static function servingWanted(): bool
	{
		return get_transient(self::UNREACHABLE_TRANSIENT) !== 'apache';
	}

	/**
	 * Retire le bloc de .htaccess (désactivation, suppression).
	 */
	public static function remove(): string
	{
		return self::update('');
	}

	/**
	 * Les règles attendues sont présentes dans .htaccess.
	 */
	public static function isWritten(): bool
	{
		$file = self::htaccessPath();

		// Fins de ligne Windows (CRLF) : le bloc y est écrit avec \r\n.
		return is_file($file) && str_contains(str_replace("\r\n", "\n", (string) file_get_contents($file)), self::apacheRules(self::servingWanted()));
	}

	/**
	 * Remplace le bloc Celeris de .htaccess (ou l'ajoute en tête, ou le retire si $block est vide).
	 *
	 * @param list<int>|null $measured Codes de l'accueil déjà relevés pour cette écriture.
	 */
	private static function update(string $block, ?array $measured = null): string
	{
		$file = self::htaccessPath();

		if (is_file($file)) {
			$content = file_get_contents($file);
			if ($content === false) {
				return 'not-writable';
			}
			$current = $content;
		} else {
			if ($block === '') {
				return 'unchanged';
			}
			$current = '';
		}

		// Marque d'ordre des octets (BOM) en tête : gardée en tête, jamais déplacée au milieu du
		// fichier (Apache l'y prendrait pour une directive inconnue : erreur 500).
		$bom  = str_starts_with($current, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
		$body = substr($current, strlen($bom));

		// Retrait de l'ancien bloc. Bloc ouvert sans fin (fichier coupé, modifié à la main) : rien n'est
		// touché, plutôt que de risquer d'effacer les règles qui suivent (WordPress, protections).
		$without = self::withoutBlock($body);
		if ($without === null) {
			return 'not-writable';
		}

		$newline = str_contains($current, "\r\n") ? "\r\n" : "\n";
		if ($block === '') {
			$updated = $bom . $without;
		} else {
			// Juste avant le bloc de WordPress : les règles du site écrites avant lui (accès refusé par
			// adresse ou par IP, maintenance) s'appliquent avant que Celeris serve une page en cache.
			// Sans bloc WordPress, en tête du fichier, comme avant.
			$text   = str_replace("\n", $newline, $block) . $newline . $newline;
			$anchor = preg_match('/^# BEGIN WordPress[ \t]*\r?$/m', $without, $found, PREG_OFFSET_CAPTURE) === 1 ? (int) $found[0][1] : -1;
			$updated = $bom . ($anchor > 0
				? substr($without, 0, $anchor) . $text . substr($without, $anchor)
				: $text . ltrim($without, "\r\n"));
		}

		if ($updated === $current) {
			return 'unchanged';
		}

		$writable = is_file($file) ? wp_is_writable($file) : wp_is_writable(dirname($file));
		if (!$writable) {
			return 'not-writable';
		}

		// Accueil déjà en erreur avant l'écriture (maintenance, accès filtré par adresse IP, panne) :
		// une erreur après l'écriture ne dirait rien des règles, le garde-fou ne s'applique pas.
		// Mesure faite seulement quand le bloc change : un bloc identique ne coûte aucune requête.
		$before      = $block !== '' ? ($measured ?? self::homeCodes()) : [];
		$unreachable = $before !== [] && array_filter($before) === [];

		// Site injoignable depuis son propre serveur (pare-feu, DNS interne, conteneur ; les deux
		// demandes en échec, pas une seule lente) : le garde-fou ne verrait pas une erreur après
		// l'écriture. Les règles qui servent les pages par Apache, les plus exigeantes, ne sont pas
		// écrites (les pages restent servies par PHP) ; le reste est écrit sans contrôle, avec un message.
		if ($unreachable) {
			if (str_contains($block, 'CELERIS_HTTPS')) {
				set_transient(self::UNREACHABLE_TRANSIENT, 'apache', DAY_IN_SECONDS);

				return self::update(self::apacheRules(false), $before);
			}
			if (!get_transient(self::UNREACHABLE_TRANSIENT)) {
				set_transient(self::UNREACHABLE_TRANSIENT, 'blind', DAY_IN_SECONDS);
			}
		} elseif ($before !== [] && get_transient(self::UNREACHABLE_TRANSIENT) === 'blind') {
			delete_transient(self::UNREACHABLE_TRANSIENT);
		}
		$healthyBefore = $before !== [] && !$unreachable && !self::anyError($before);

		if (!self::writeFile($file, $updated)) {
			return 'not-writable';
		}

		// Garde-fou : une règle que ce serveur refuse rend tout le site inaccessible (erreur 500).
		// Après toute écriture du bloc (service par Apache, cache navigateur seul : un hébergeur peut
		// interdire les directives Header), l'accueil est demandé tout de suite ; en cas d'erreur,
		// l'ancien .htaccess est remis et le réglage en cause désactivé.
		if ($healthyBefore && self::breaks($before, self::homeCodes())) {
			if (!self::writeFile($file, $current)) {
				file_put_contents($file, $current, LOCK_EX);
			}
			// Partie en cause : la plus exigeante présente dans le bloc (service par Apache, puis
			// copies WebP, puis cache navigateur). Seul un réglage actif est désactivé : l'enregistrement
			// des réglages réécrit aussitôt le bloc sans lui (Admin::onSettingsSaved), et le garde-fou
			// passe à la partie suivante si le serveur refuse encore. Avant, la présence d'un RewriteCond
			// (aussi dans les règles WebP) désactivait le service par Apache même inactif : le même bloc
			// refusé était réécrit à chaque enregistrement.
			$settings = Settings::get();
			if (str_contains($block, 'CELERIS_HTTPS')) {
				$settings['apache_direct'] = false;
				$reason                    = 'apache';
			} elseif (str_contains($block, 'T=image/webp')) {
				$settings['image_webp_existing'] = false;
				$reason                          = 'webp';
			} elseif (!empty($settings['browser_cache'])) {
				$settings['browser_cache'] = false;
				$reason                    = 'browser';
			} else {
				// Ni service, ni WebP, ni cache navigateur : seule reste la règle qui protège les
				// fichiers de travail du cache, écrite pour le service par Apache.
				$settings['apache_direct'] = false;
				$reason                    = 'apache';
			}
			$previous = get_transient(self::REVERTED_TRANSIENT);
			$reasons  = array_values(array_unique(array_merge(is_string($previous) && $previous !== '' ? explode(',', $previous) : [], [$reason])));
			set_transient(self::REVERTED_TRANSIENT, implode(',', $reasons), DAY_IN_SECONDS);
			update_option(Settings::OPTION, $settings);

			return 'reverted';
		}

		return $block === '' ? 'removed' : 'written';
	}

	/**
	 * Contenu sans le ou les blocs Celeris (et la ligne vide qui suit chacun), ou null si un
	 * bloc est ouvert sans être fermé. Recherche ligne par ligne, sans expression régulière :
	 * un fichier très long ne peut pas faire échouer le retrait.
	 */
	private static function withoutBlock(string $content): ?string
	{
		$begin = '# BEGIN ' . self::MARKER;
		$end   = '# END ' . self::MARKER;
		$lines = preg_split('/(?<=\n)/', $content);
		if (!is_array($lines)) {
			return null;
		}

		$kept    = [];
		$inside  = false;
		$skipGap = false;
		foreach ($lines as $line) {
			$text = rtrim($line, " \t\r\n");
			if (!$inside && $text === $begin) {
				$inside = true;
				continue;
			}
			if ($inside) {
				if ($text === $end) {
					$inside  = false;
					$skipGap = true;
				}
				continue;
			}
			if ($skipGap) {
				$skipGap = false;
				if ($text === '') {
					continue;
				}
			}
			$kept[] = $line;
		}

		return $inside ? null : implode('', $kept);
	}

	/**
	 * Écriture du .htaccess par un fichier temporaire renommé : Apache, qui le lit sans verrou à
	 * chaque requête, ne voit jamais un fichier vide ou à moitié écrit. Le temporaire commence par
	 * « .ht » : Apache refuse de le servir. Repli sur une écriture directe si le renommage échoue.
	 */
	private static function writeFile(string $file, string $content): bool
	{
		// Lien symbolique (configuration partagée d'un déploiement) : sa cible est modifiée,
		// le lien n'est pas remplacé par un fichier ordinaire.
		if (is_link($file)) {
			$target = realpath($file);
			if ($target === false) {
				return false;
			}
			$file = $target;
		}

		$tmp = $file . '.celeris-' . bin2hex(random_bytes(8)) . '.tmp';

		if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink($tmp); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false;
		}

		if (is_file($file)) {
			$mode = @fileperms($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ($mode !== false) {
				@chmod($tmp, $mode & 0777); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		} else {
			// Nouveau fichier : jamais modifiable par tous (directives lues par Apache).
			@chmod($tmp, Engine\PageCache::filePerms() & ~0022); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		if (@rename($tmp, $file)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return true;
		}

		@unlink($tmp); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		return file_put_contents($file, $content, LOCK_EX) === strlen($content);
	}

	/** Règles retirées par le garde-fou (message d'administration). */
	public const REVERTED_TRANSIENT = 'celeris_htaccess_reverted';

	/** Site injoignable depuis son serveur : règles écrites sans contrôle, service par Apache non écrit. */
	public const UNREACHABLE_TRANSIENT = 'celeris_htaccess_unverified';

	/**
	 * Codes de réponse de l'accueil, demandé tel qu'un visiteur le demande (sans paramètre),
	 * pour passer par les règles de service, puis avec un paramètre (page générée par
	 * WordPress). 0 : site injoignable depuis lui-même.
	 *
	 * @return list<int>
	 */
	private static function homeCodes(): array
	{
		$codes = [];
		foreach ([home_url('/'), add_query_arg('celeris-htaccess-check', (string) time(), home_url('/'))] as $url) {
			$response = wp_remote_get(
				$url,
				['timeout' => 15, 'redirection' => 0, 'sslverify' => Urls::verifyLocalSsl(), 'cookies' => [], 'headers' => ['Cache-Control' => 'no-cache']]
			);
			$codes[] = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
		}

		return $codes;
	}

	/**
	 * Erreur due à une règle : 500 (directive refusée) ou 403 (réécriture interdite).
	 * 503 : maintenance ou surcharge, jamais une règle refusée.
	 *
	 * @param list<int> $codes
	 */
	private static function anyError(array $codes): bool
	{
		foreach ($codes as $code) {
			if (($code >= 500 && $code !== 503) || $code === 403) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Les règles écrites ont cassé l'accueil : erreur ci-dessus, ou accueil qui répondait 200 et
	 * répond 404 (réécriture vers une copie introuvable, chemin mal interprété par le serveur).
	 *
	 * @param list<int> $before Codes avant l'écriture.
	 * @param list<int> $after  Codes après l'écriture, dans le même ordre.
	 */
	private static function breaks(array $before, array $after): bool
	{
		if (self::anyError($after)) {
			return true;
		}

		foreach ($after as $i => $code) {
			if ($code === 404 && ($before[$i] ?? 0) === 200) {
				return true;
			}
		}

		return false;
	}

	public static function htaccessPath(): string
	{
		if (!function_exists('get_home_path')) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		return get_home_path() . '.htaccess';
	}

	/**
	 * Règles Apache (mod_headers ; sans ce module, elles sont ignorées sans erreur).
	 */
	public static function apacheRules(bool $serving = true): string
	{
		$lines = [
			'# BEGIN ' . self::MARKER,
			"# Celeris Cache : pages en cache, cache navigateur des fichiers statiques et images WebP. Bloc géré par l'extension :",
			'# il est réécrit à chaque enregistrement des réglages et retiré à la désactivation.',
		];

		// Fichiers de travail du cache, lus seulement par PHP (en-têtes enregistrés, jetons, pages
		// à servir par PHP) : jamais servis directement, quelle que soit la casse (Windows). Depuis la
		// 1.67.0, ils se terminent par « .php » et ne renvoient rien même sans cette règle. Règle de
		// réécriture seulement avec des adresses réécrites par WordPress, qui exigent déjà le module
		// et l'option FollowSymLinks : sans elle, toute règle de réécriture vaut 403 sur tout le site.
		if ((string) get_option('permalink_structure') !== '' || ApacheServe::isEnabled()) {
			$lines[] = '<IfModule mod_rewrite.c>';
			$lines[] = "\tRewriteEngine On";
			$lines[] = "\tRewriteRule (^|/)cache/celeris/.+(\\.headers|\\.nonces|\\.noindex\\.html)(\\.php)?$ - [F,NC]";
			$lines[] = '</IfModule>';
		}

		// Pages en cache servies par Apache : en premier, avant les règles de WordPress.
		if ($serving) {
			$lines = array_merge($lines, ApacheServe::apacheLines());
		}

		if (Optimizer\WebpCopies::rulesWanted()) {
			$lines = array_merge($lines, Optimizer\WebpCopies::apacheRules());
		}

		if (self::isEnabled()) {
			$lines[] = '<IfModule mod_headers.c>';
			foreach (self::TYPES as [$extensions, $age]) {
				$lines[] = "\t<FilesMatch \"\\.(" . implode('|', $extensions) . ')$">';
				// Sans « public » : une réponse protégée par une authentification HTTP ne doit pas être
				// gardée par un cache partagé (proxy, CDN) pour d'autres visiteurs.
				$lines[] = "\t\tHeader set Cache-Control \"max-age=" . $age . '"';
				$lines[] = "\t</FilesMatch>";
			}
			$lines[] = '</IfModule>';
		}

		$lines[] = '# END ' . self::MARKER;

		return implode("\n", $lines);
	}

	/**
	 * Lignes nginx qui donnent à une variable la durée du cache navigateur selon l'extension.
	 *
	 * @return list<string>
	 */
	public static function nginxTypeLines(string $variable): array
	{
		$lines = [];
		foreach (self::TYPES as [$extensions, $age]) {
			$lines[] = 'if ($uri ~* "\.(' . implode('|', $extensions) . ')$") { set ' . $variable . ' ' . $age . 's; }';
		}

		return $lines;
	}

	/**
	 * Bloc nginx, à placer dans server { }.
	 *
	 * « expires » plutôt que « add_header » : un add_header ferait perdre les
	 * en-têtes définis au niveau du serveur (HSTS…). Durée choisie par une
	 * variable au niveau du serveur, sans location : une location par
	 * expression l'emporterait sur les locations par préfixe du site
	 * (« location /dossier-privé/ { deny all; } »), quel que soit leur ordre,
	 * et servirait les fichiers qu'elles protègent. La variable est recalculée
	 * à chaque redirection interne : une adresse en .css ou .js passée à PHP
	 * (try_files … /index.php) n'en reçoit pas la durée.
	 */
	public static function nginxRules(): string
	{
		$lines = [
			'# BEGIN Celeris : cache navigateur des fichiers statiques et images WebP',
		];

		if (Optimizer\WebpCopies::rulesWanted()) {
			$lines = array_merge($lines, Optimizer\WebpCopies::nginxRules(self::isEnabled() ? self::HALF_YEAR : 0));
		}

		if (self::isEnabled()) {
			$lines[] = '# Durée du cache navigateur selon l\'extension, sans location : les règles d\'accès du site';
			$lines[] = '# (deny, internal) restent appliquées. Une location du site qui a sa propre directive';
			$lines[] = '# « expires » garde la sienne ; une directive « expires » déjà présente dans ce bloc server';
			$lines[] = '# est à retirer (nginx refuse deux « expires » au même niveau). Les pages servies par nginx';
			$lines[] = '# (règles des pages de Celeris) ont leur « expires » dans location / depuis la 1.70.8.';
			$lines[] = 'set $celeris_expires off;';
			$lines   = array_merge($lines, self::nginxTypeLines('$celeris_expires'));
			$lines[] = 'expires $celeris_expires;';
		}

		$lines[] = '# END Celeris';

		return implode("\n", $lines);
	}

	/**
	 * Contrôle des en-têtes réellement servis : une feuille de style de
	 * l'extension et une image de WordPress sont demandées au site.
	 *
	 * @return array{enabled: bool, server: string, written: bool, ok: bool, checked: int, files: list<array{url: string, max_age: int, ok: bool, error: string}>}
	 */
	public static function check(bool $fresh = false): array
	{
		$cached = $fresh ? false : get_transient(self::CHECK_TRANSIENT);
		if (is_array($cached)) {
			return $cached;
		}

		$files = [];
		foreach ([plugins_url('assets/admin.css', PLUGIN_FILE), includes_url('images/w-logo-blue.png')] as $url) {
			$files[] = self::probe($url);
		}

		$result = [
			'enabled' => self::isEnabled(),
			'server'  => self::isApache() ? 'apache' : 'other',
			'written' => self::isApache() && self::isWritten(),
			'ok'      => array_reduce($files, static fn(bool $carry, array $file): bool => $carry && $file['ok'], true),
			'checked' => time(),
			'files'   => $files,
		];

		set_transient(self::CHECK_TRANSIENT, $result, HOUR_IN_SECONDS);

		return $result;
	}

	/**
	 * @return array{url: string, max_age: int, ok: bool, error: string}
	 */
	private static function probe(string $url): array
	{
		$response = wp_remote_head(
			$url,
			[
				'timeout'     => 5,
				'redirection' => 2,
				/** Filtre de WordPress : vérification du certificat pour les requêtes vers le site lui-même. */
				'sslverify'   => Urls::verifyLocalSsl(),
			]
		);

		$path = (string) wp_parse_url($url, PHP_URL_PATH);

		if (is_wp_error($response)) {
			return ['url' => $path, 'max_age' => 0, 'ok' => false, 'error' => $response->get_error_message()];
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code !== 200) {
			return ['url' => $path, 'max_age' => 0, 'ok' => false, 'error' => 'HTTP ' . $code];
		}

		$maxAge = self::maxAge(
			(string) wp_remote_retrieve_header($response, 'cache-control'),
			(string) wp_remote_retrieve_header($response, 'expires'),
			(string) wp_remote_retrieve_header($response, 'date')
		);

		return ['url' => $path, 'max_age' => $maxAge, 'ok' => $maxAge >= self::MIN_AGE, 'error' => ''];
	}

	/**
	 * Durée de cache annoncée (secondes) : max-age, sinon Expires - Date.
	 */
	public static function maxAge(string $cacheControl, string $expires, string $date): int
	{
		if (preg_match('/(?:^|,)\s*(?:no-store|no-cache)\b/i', $cacheControl) === 1) {
			return 0;
		}

		if (preg_match('/(?:^|,)\s*max-age\s*=\s*(\d+)/i', $cacheControl, $match) === 1) {
			return (int) $match[1];
		}

		$expiresAt = $expires !== '' ? strtotime($expires) : false;
		if ($expiresAt === false) {
			return 0;
		}

		$now = $date !== '' ? strtotime($date) : false;

		return max(0, $expiresAt - ($now === false ? time() : $now));
	}
}
