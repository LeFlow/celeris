<?php
/**
 * Copies WebP des images JPEG déjà envoyées, servies aux navigateurs qui les acceptent.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Pour chaque photo JPEG de la médiathèque (dossier uploads, originaux et
 * tailles), une copie WebP est créée à côté : « photo.jpg » → « photo.jpg.webp ».
 * Le serveur envoie la copie, à la même adresse, aux navigateurs qui annoncent
 * le WebP (en-tête Accept), le JPEG aux autres (en-tête Vary: Accept).
 *
 * Aucune réécriture du HTML : pages en cache, mise en page, attributs srcset,
 * images de fond déclarées en CSS et préchargements restent inchangés, et
 * tout revient au JPEG dès que les règles sont retirées. Les règles sont dans
 * le bloc Celeris du .htaccess (Apache, LiteSpeed) ou à copier (nginx).
 *
 * Précautions :
 * - conversion en arrière-plan, par lots limités dans le temps (tâche planifiée) ;
 * - orientation EXIF appliquée (sinon une photo prise de côté serait tournée) ;
 * - copie gardée seulement si elle est au moins 5 % plus légère ;
 * - image de plus de 25 mégapixels ignorée (mémoire du serveur) ;
 * - copie écrite sous un nom temporaire puis renommée : jamais servie à moitié ;
 * - copie supprimée avec son image (suppression dans la médiathèque) ;
 * - PNG non converti (logos, textes : netteté), comme pour les nouvelles tailles.
 */
final class WebpCopies
{
	/** Tâche planifiée des lots de conversion. */
	public const CRON_HOOK = 'celeris_webp_copies';

	/** Option : images à ne pas convertir (copie pas assez légère, illisible…), empreintes des chemins. */
	private const SKIPPED_OPTION = 'celeris_webp_skipped';

	/** Option : fin de la dernière conversion complète. */
	private const FINISHED_OPTION = 'celeris_webp_finished';

	/** Suffixe des copies. */
	public const SUFFIX = '.webp';

	/** Gain minimal pour garder une copie (part de la taille du JPEG). */
	private const MIN_SAVING = 0.05;

	/** Taille maximale d'une image convertie (pixels). */
	private const MAX_PIXELS = 25000000;

	/** Durée d'un lot lancé par la tâche planifiée (secondes). */
	private const CRON_BUDGET = 20.0;

	/** Nombre maximal d'images mémorisées comme non convertibles. */
	private const MAX_SKIPPED = 50000;

	public static function register(): void
	{
		add_action(self::CRON_HOOK, [self::class, 'runCron']);
		// Image supprimée de la médiathèque : sa copie aussi.
		add_filter('wp_delete_file', [self::class, 'onDeleteFile']);
		// Nouvelle image envoyée : convertie au lot suivant.
		add_filter('wp_generate_attachment_metadata', [self::class, 'onNewImage']);
		// Image remplacée (extension de remplacement, régénération) : copie refaite au lot suivant.
		add_filter('wp_update_attachment_metadata', [self::class, 'onNewImage']);
		// Fichier envoyé nommé comme une copie (« photo.jpg.webp ») : renommé, pour qu'aucun utilisateur
		// ne puisse remplacer l'image d'un autre auprès des navigateurs qui acceptent le WebP.
		add_filter('wp_handle_upload_prefilter', [self::class, 'onUpload']);
		add_filter('wp_handle_sideload_prefilter', [self::class, 'onUpload']);
		// Nom final, après nettoyage par WordPress (« photo.jpg%.webp » devient « photo.jpg.webp ») :
		// sanitize_file_name est appliqué au début de wp_unique_filename(), pour tous les envois
		// (formulaire, import par adresse, wp_upload_bits), avant le contrôle des noms déjà pris.
		add_filter('sanitize_file_name', [self::class, 'onFileName']);
		// Contrôle quotidien : une image remplacée sous le même nom (FTP) est reconvertie.
		add_action(\Celeris\Lifecycle::CRON_HOOK, [self::class, 'dailyCheck']);
	}

	/** Dernier contrôle quotidien des copies. */
	private const CHECKED_OPTION = 'celeris_webp_checked';

	/**
	 * Fichier envoyé dont le nom se termine comme une copie de Celeris : « .jpg.webp » devient
	 * « -jpg.webp ». Toujours appliqué, même réglage désactivé : l'activer plus tard reste sûr.
	 *
	 * @param mixed $file Fichier envoyé (tableau de $_FILES).
	 * @return mixed
	 */
	public static function onUpload(mixed $file): mixed
	{
		if (is_array($file) && is_string($file['name'] ?? null)) {
			$file['name'] = self::safeName($file['name']);
		}

		return $file;
	}

	/**
	 * Même règle sur le nom nettoyé par WordPress (filtre sanitize_file_name).
	 *
	 * @param mixed $name
	 * @return mixed
	 */
	public static function onFileName(mixed $name): mixed
	{
		return is_string($name) ? self::safeName($name) : $name;
	}

	/**
	 * « photo.jpg.webp » devient « photo-jpg.webp » : jamais pris pour la copie de « photo.jpg ».
	 */
	private static function safeName(string $name): string
	{
		return (string) preg_replace('/\.(jpe?g)(' . preg_quote(self::SUFFIX, '/') . ')$/i', '-$1$2', $name);
	}

	/**
	 * Une fois par jour : lot de conversion programmé, qui refait les copies plus anciennes
	 * que leur image (hasCopy()).
	 */
	public static function dailyCheck(): void
	{
		$last = (int) get_option(self::CHECKED_OPTION, 0);
		if ($last > time() - DAY_IN_SECONDS || !self::isEnabled()) {
			return;
		}

		update_option(self::CHECKED_OPTION, time(), false);
		self::schedule();
	}

	/**
	 * Réglage actif et serveur capable de produire du WebP.
	 */
	public static function isEnabled(): bool
	{
		return !empty(Settings::get()['image_webp_existing']) && ImageFormats::isSupported('webp');
	}

	/**
	 * Règles de livraison voulues (réglage seul : sans copie, elles n'ont aucun effet).
	 */
	public static function rulesWanted(): bool
	{
		return !empty(Settings::get()['image_webp_existing']);
	}

	/**
	 * Programme un lot s'il en reste à faire.
	 */
	public static function schedule(int $delay = 30): void
	{
		if (self::isEnabled() && !wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_single_event(time() + $delay, self::CRON_HOOK);
		}
	}

	public static function runCron(): void
	{
		if (!self::isEnabled()) {
			return;
		}

		$result = self::batch(self::CRON_BUDGET);
		if (!$result['finished']) {
			// Pause d'une minute entre deux lots : le serveur reste disponible pour les visiteurs.
			self::schedule(60);
		}
	}

	/**
	 * @param mixed $metadata
	 * @return mixed
	 */
	public static function onNewImage(mixed $metadata): mixed
	{
		self::schedule();

		return $metadata;
	}

	/**
	 * @param mixed $file
	 * @return mixed
	 */
	public static function onDeleteFile(mixed $file): mixed
	{
		if (is_string($file) && self::isJpeg($file) && is_file($file . self::SUFFIX)) {
			@unlink($file . self::SUFFIX); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		return $file;
	}

	/**
	 * Convertit des images jusqu'à épuisement du temps imparti.
	 *
	 * @return array{converted: int, finished: bool}
	 */
	public static function batch(float $budget): array
	{
		if (!self::isEnabled()) {
			return ['converted' => 0, 'finished' => true];
		}

		if (function_exists('set_time_limit')) {
			@set_time_limit((int) ceil($budget) + 60); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$start     = microtime(true);
		$skipped   = self::skipped();
		$changed   = false;
		$converted = 0;
		$finished  = true;

		foreach (self::jpegFiles() as $path) {
			if (microtime(true) - $start >= $budget) {
				$finished = false;
				break;
			}

			$key = self::key($path);
			if (isset($skipped[$key]) || self::hasCopy($path)) {
				continue;
			}

			if (self::convert($path)) {
				++$converted;
			} elseif (count($skipped) < self::MAX_SKIPPED) {
				$skipped[$key] = 1;
				$changed       = true;
			}
		}

		if ($changed) {
			update_option(self::SKIPPED_OPTION, $skipped, false);
		}
		if ($finished) {
			update_option(self::FINISHED_OPTION, time(), false);
		}

		return ['converted' => $converted, 'finished' => $finished];
	}

	/**
	 * Crée la copie WebP d'une image. Faux si elle n'est pas créée (illisible,
	 * trop grande, pas assez légère).
	 */
	public static function convert(string $path): bool
	{
		$size = @getimagesize($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if (!is_array($size) || ($size[2] ?? 0) !== IMAGETYPE_JPEG || $size[0] * $size[1] > self::MAX_PIXELS) {
			return false;
		}

		$editor = wp_get_image_editor($path);
		if (is_wp_error($editor)) {
			return false;
		}

		// Orientation enregistrée par l'appareil photo : appliquée, la copie n'ayant plus de données EXIF.
		if (method_exists($editor, 'maybe_exif_rotate')) {
			$editor->maybe_exif_rotate();
		}

		$temporary = $path . '.' . wp_generate_password(6, false) . '.tmp' . self::SUFFIX;
		$saved     = $editor->save($temporary, 'image/webp');
		if (is_wp_error($saved) || !is_file((string) ($saved['path'] ?? ''))) {
			return false;
		}

		$temporary = (string) $saved['path'];
		clearstatcache();
		$original = (int) filesize($path);
		$copy     = (int) filesize($temporary);

		if ($copy <= 0 || $copy > $original * (1 - self::MIN_SAVING) || !rename($temporary, $path . self::SUFFIX)) {
			@unlink($temporary); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false;
		}

		return true;
	}

	/**
	 * La copie existe et date d'après l'image (une image remplacée sous le même nom est reconvertie).
	 */
	private static function hasCopy(string $path): bool
	{
		$copy = $path . self::SUFFIX;

		return is_file($copy) && (int) filemtime($copy) >= (int) filemtime($path);
	}

	/**
	 * État pour l'administration.
	 *
	 * @param bool $check Contrôler aussi la livraison par le serveur (deux requêtes).
	 * @return array{enabled: bool, supported: bool, total: int, converted: int, skipped: int, original_bytes: int, copy_bytes: int, finished: int, running: bool, server: array<string, mixed>|null}
	 */
	public static function status(bool $check = true): array
	{
		$total    = 0;
		$done     = 0;
		$original = 0;
		$copies   = 0;

		foreach (self::jpegFiles() as $path) {
			++$total;
			if (self::hasCopy($path)) {
				++$done;
				$original += (int) filesize($path);
				$copies   += (int) filesize($path . self::SUFFIX);
			}
		}

		return [
			'enabled'        => self::isEnabled(),
			'supported'      => ImageFormats::isSupported('webp'),
			'total'          => $total,
			'converted'      => $done,
			'skipped'        => count(self::skipped()),
			'original_bytes' => $original,
			'copy_bytes'     => $copies,
			'finished'       => (int) get_option(self::FINISHED_OPTION, 0),
			'running'        => (bool) wp_next_scheduled(self::CRON_HOOK),
			'server'         => $check ? self::check() : null,
		];
	}

	/**
	 * Supprime toutes les copies (bouton de l'administration, désinstallation).
	 */
	public static function deleteAll(): int
	{
		$deleted = 0;

		foreach (self::jpegFiles() as $path) {
			if (is_file($path . self::SUFFIX) && @unlink($path . self::SUFFIX)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				++$deleted;
			}
		}

		delete_option(self::SKIPPED_OPTION);
		delete_option(self::FINISHED_OPTION);
		wp_clear_scheduled_hook(self::CRON_HOOK);

		return $deleted;
	}

	/**
	 * Contrôle de la livraison : une image convertie est demandée au site
	 * par un navigateur qui accepte le WebP, puis par un autre.
	 *
	 * @return array{tested: bool, ok: bool, url: string, webp_type: string, jpeg_type: string, vary: bool, error: string}
	 */
	public static function check(): array
	{
		$result = ['tested' => false, 'ok' => false, 'url' => '', 'webp_type' => '', 'jpeg_type' => '', 'vary' => false, 'error' => ''];

		$sample = null;
		foreach (self::jpegFiles() as $path) {
			if (self::hasCopy($path)) {
				$sample = $path;
				break;
			}
		}
		if ($sample === null) {
			return $result;
		}

		$uploads = wp_get_upload_dir();
		$base    = wp_normalize_path((string) $uploads['basedir']);
		$url     = (string) $uploads['baseurl'] . '/' . str_replace('%2F', '/', rawurlencode(ltrim(substr(wp_normalize_path($sample), strlen($base)), '/')));

		$request = static fn(string $accept): array|\WP_Error => wp_remote_get(add_query_arg('celeris-check', (string) time(), $url), [
			'timeout'   => 10,
			'sslverify' => \Celeris\Urls::verifyLocalSsl(),
			'headers'   => ['Accept' => $accept],
		]);

		$webp = $request('image/avif,image/webp,image/apng,image/*,*/*;q=0.8');
		$jpeg = $request('image/jpeg,image/*;q=0.8');

		$result['tested'] = true;
		$result['url']    = $url;

		if (is_wp_error($webp) || is_wp_error($jpeg)) {
			$result['error'] = is_wp_error($webp) ? $webp->get_error_message() : $jpeg->get_error_message();
			return $result;
		}

		$result['webp_type'] = strtolower((string) wp_remote_retrieve_header($webp, 'content-type'));
		$result['jpeg_type'] = strtolower((string) wp_remote_retrieve_header($jpeg, 'content-type'));
		$result['vary']      = stripos((string) wp_remote_retrieve_header($webp, 'vary'), 'accept') !== false;
		$result['ok']        = str_starts_with($result['webp_type'], 'image/webp') && str_starts_with($result['jpeg_type'], 'image/jpeg') && $result['vary'];

		return $result;
	}

	/**
	 * Règles Apache / LiteSpeed (bloc Celeris du .htaccess).
	 *
	 * @return list<string>
	 */
	public static function apacheRules(): array
	{
		$path = self::uploadsPath();

		return [
			'# Images JPEG de la médiathèque envoyées en WebP aux navigateurs qui l\'acceptent (copie « .jpg.webp »).',
			'<IfModule mod_rewrite.c>',
			"\tRewriteEngine On",
			"\tRewriteCond %{HTTP_ACCEPT} image/webp",
			"\tRewriteCond %{REQUEST_URI} ^" . preg_quote($path, ' ') . ' [NC]',
			// JPEG encore présent : jamais la copie d'une image supprimée ou remplacée par un autre type.
			"\tRewriteCond %{REQUEST_FILENAME} -f",
			"\tRewriteCond %{REQUEST_FILENAME}" . self::SUFFIX . ' -s',
			"\tRewriteRule \\.jpe?g$ %{REQUEST_URI}" . self::SUFFIX . ' [NC,T=image/webp,L]',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			"\t<FilesMatch \"(?i)\\.jpe?g(\\.webp)?$\">",
			"\t\tHeader merge Vary Accept",
			"\t</FilesMatch>",
			'</IfModule>',
			'<IfModule mod_mime.c>',
			"\tAddType image/webp .webp",
			'</IfModule>',
		];
	}

	/**
	 * Règles nginx, à placer dans server { } après les interdictions d'accès (deny, internal)
	 * et avant les autres règles des images.
	 *
	 * Location limitée aux dossiers convertis (racine d'uploads, année/mois) : un sous-dossier
	 * protégé d'uploads (fichiers privés d'une boutique…) n'est jamais concerné.
	 *
	 * @return list<string>
	 */
	public static function nginxRules(int $maxAge): array
	{
		$lines = [
			'# Images JPEG de la médiathèque envoyées en WebP aux navigateurs qui l\'acceptent.',
			'# Choix du WebP fait ici : un « if » dans la location crée un contexte sans try_files, où',
			'# nginx servait toujours le JPEG.',
			'set $celeris_webp "";',
			'if ($http_accept ~* "image/webp") { set $celeris_webp "' . self::SUFFIX . '"; }',
			// Expression entre guillemets : ses accolades ({4}) ouvriraient sinon un bloc.
			'location ~* "^' . str_replace(['"', ';', '{', '}', ' '], '', preg_quote(self::uploadsPath(), '')) . '(?:[0-9]{4}/[0-9]{2}/)?[^/]+\.jpe?g$" {',
			"\t# Vary: Accept indispensable : un cache intermédiaire ne doit pas servir le WebP à tous.",
			"\t# Cet add_header masque, pour ces seules images, ceux des blocs server et http : les",
			"\t# en-têtes de sécurité relevés sur les pages par le contrôle des règles sont repris ici.",
			"\tadd_header Vary Accept;",
		];
		$headers = get_option(\Celeris\NginxServe::IMAGE_HEADERS_OPTION, []);
		foreach (is_array($headers) ? $headers : [] as $name => $value) {
			// Valeurs filtrées par le contrôle, filtrées de nouveau ici (option modifiable ailleurs).
			if (in_array($name, \Celeris\NginxServe::IMAGE_HEADERS, true) && is_string($value) && \Celeris\NginxServe::nginxSafeValue($value)) {
				$lines[] = "\tadd_header " . implode('-', array_map('ucfirst', explode('-', $name))) . ' "' . $value . '" always;';
			}
		}
		if ($maxAge > 0) {
			$lines[] = "\texpires " . $maxAge . 's;';
		}

		return array_merge($lines, [
			// Original absent : 404, jamais sa copie WebP seule (return est sûr dans un « if »).
			"\tif (!-f \$request_filename) { return 404; }",
			"\ttry_files \$uri\$celeris_webp \$uri =404;",
			'}',
		]);
	}

	/**
	 * Chemin d'adresse du dossier uploads (ex. /wp-content/uploads/).
	 */
	private static function uploadsPath(): string
	{
		$path = (string) wp_parse_url((string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH);

		return trailingslashit($path === '' ? '/wp-content/uploads' : $path);
	}

	/**
	 * Photos JPEG de la médiathèque (originaux et tailles), d'après la façon
	 * dont WordPress range les fichiers envoyés : dossiers année/mois
	 * (uploads/2026/11/) et racine du dossier uploads (réglage « Organiser
	 * mes fichiers par mois et année » désactivé). Les autres dossiers
	 * (cache, sauvegardes, fichiers créés par une extension ou un thème) ne
	 * sont jamais parcourus, sans avoir à connaître leur nom.
	 *
	 * @return \Generator<int, string>
	 */
	private static function jpegFiles(): \Generator
	{
		$base = (string) wp_get_upload_dir()['basedir'];
		if ($base === '' || !is_dir($base)) {
			return;
		}

		$base = untrailingslashit(wp_normalize_path($base));

		// Racine : fichiers seulement.
		yield from self::jpegFilesIn($base);

		foreach (glob($base . '/[0-9][0-9][0-9][0-9]', GLOB_ONLYDIR) ?: [] as $year) {
			if (is_link($year)) {
				continue;
			}
			foreach (glob($year . '/[0-9][0-9]', GLOB_ONLYDIR) ?: [] as $month) {
				if (!is_link($month)) {
					yield from self::jpegFilesIn($month);
				}
			}
		}
	}

	/**
	 * Photos JPEG d'un dossier, sans ses sous-dossiers.
	 *
	 * @return \Generator<int, string>
	 */
	private static function jpegFilesIn(string $dir): \Generator
	{
		foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO) as $item) {
			/** @var \SplFileInfo $item */
			if ($item->isFile() && !$item->isLink() && self::isJpeg($item->getFilename())) {
				yield $item->getPathname();
			}
		}
	}

	private static function isJpeg(string $file): bool
	{
		return preg_match('/\.jpe?g$/i', $file) === 1;
	}

	/**
	 * Empreinte d'un chemin, relative au dossier uploads (les copies du site restent valables après un déménagement).
	 */
	private static function key(string $path): string
	{
		$base = wp_normalize_path((string) wp_get_upload_dir()['basedir']);

		return substr(md5(substr(wp_normalize_path($path), strlen($base))), 0, 12);
	}

	/**
	 * @return array<string, int>
	 */
	private static function skipped(): array
	{
		$skipped = get_option(self::SKIPPED_OPTION, []);

		return is_array($skipped) ? $skipped : [];
	}
}
