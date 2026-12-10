<?php
/**
 * Assistant de compatibilité : trouve, sur le site lui-même, les scripts
 * qui ne doivent pas être retardés.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Recipes;

use Celeris\Optimizer\Scripts;

defined('ABSPATH') || exit;

/**
 * L'assistant compare, dans le navigateur de l'administrateur (assets/assistant.js),
 * l'affichage d'une page sans geste du visiteur : sans retardement des scripts
 * (référence), puis avec. Si des éléments manquent, bougent ou si des erreurs
 * JavaScript apparaissent, il cherche par élimination les scripts à ne pas
 * retarder, et propose le résultat comme « recette du site ».
 *
 * Côté serveur, une page demandée avec un jeton d'analyse valable (mode sonde) :
 * - est rendue comme pour un visiteur non connecté, jamais mise en cache ;
 * - suit les réglages du site, sauf le retardement, imposé par l'analyse
 *   (désactivé, ou activé sans délai automatique, avec les scripts à garder) ;
 * - porte sur chaque script retardé son mot-clé (data-celeris-probe) ;
 * - enregistre les erreurs JavaScript dès le début de la page.
 *
 * Rien n'est appliqué au site tant que l'administrateur n'a pas activé la
 * recette proposée ; elle complète alors « Scripts jamais retardés », comme
 * une recette livrée, sans toucher aux valeurs saisies à la main.
 */
final class Assistant
{
	/** Identifiant de la recette du site (réglage recipes_enabled). */
	public const RECIPE_ID = 'site-assistant';

	/** Option : recette proposée par l'assistant (mots-clés et compte rendu). */
	public const OPTION = 'celeris_site_recipe';

	/** Paramètres d'URL du mode sonde. */
	public const PARAM      = 'celeris-probe';
	public const PARAM_MODE = 'celeris-probe-mode';
	public const PARAM_KEEP = 'celeris-probe-keep';
	public const PARAM_BARE = 'celeris-probe-bare';

	/** Jeton d'analyse : préfixe du transitoire, durée de validité. */
	private const TOKEN_PREFIX = 'celeris_probe_';

	/** Jeton d'analyse en cours de l'utilisateur (métadonnée), pour le retirer en fin d'analyse. */
	public const TOKEN_META = 'celeris_probe_token';

	/** Durée maximale d'une analyse, et durée sans page analysée après laquelle le jeton tombe. */
	private const TOKEN_TTL  = 2 * HOUR_IN_SECONDS;
	private const TOKEN_IDLE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Cookie lié au jeton, posé dans le navigateur de l'administrateur au début de l'analyse :
	 * l'adresse d'analyse seule (journal du serveur, statistiques, historique) ne suffit pas.
	 */
	public const TOKEN_COOKIE = 'celeris_probe';

	/** Nombre maximal de mots-clés d'une recette du site. */
	private const MAX_KEYWORDS = 60;

	/** Mode de la requête en cours : 'ref' (sans retardement), 'delay', ou null (requête normale). */
	private static ?string $mode = null;

	/** @var list<string> Empreintes des scripts à ne pas retarder pendant l'analyse. */
	private static array $keep = [];

	/** Analyse sans les « scripts jamais retardés » ajoutés par les recettes activées. */
	private static bool $bare = false;

	public static function register(): void
	{
		// phpcs:disable WordPress.Security.NonceVerification -- jeton d'analyse vérifié ci-dessous.
		if (!isset($_GET[self::PARAM]) || is_admin()) {
			return;
		}

		// Paramètres attendus sous forme de texte : un tableau (« ?celeris-probe[]=… ») est ignoré.
		$text  = static fn(string $name): string => isset($_GET[$name]) && is_string($_GET[$name]) ? (string) wp_unslash($_GET[$name]) : '';
		$token = sanitize_key($text(self::PARAM));
		$mode  = sanitize_key($text(self::PARAM_MODE));
		$keep  = $text(self::PARAM_KEEP);
		// phpcs:enable

		if ($token === '' || !in_array($mode, ['ref', 'delay'], true) || !self::isValidToken($token)) {
			return;
		}

		self::$mode = $mode;
		self::$keep = array_values(array_filter(explode(',', $keep), static fn(string $hash): bool => preg_match('/^[a-f0-9]{8}$/', $hash) === 1));
		self::$bare = !empty($_GET[self::PARAM_BARE]); // phpcs:ignore WordPress.Security.NonceVerification -- jeton vérifié ci-dessus.

		// Page vue comme par un visiteur non connecté (barre d'administration, contenus réservés…).
		add_filter('determine_current_user', '__return_zero', PHP_INT_MAX);
		add_action('init', static fn() => wp_set_current_user(0), -PHP_INT_MAX);
		add_filter('show_admin_bar', '__return_false', PHP_INT_MAX);

		// Jamais mise en cache (l'adresse porte déjà un paramètre, qui contourne le cache), et affichable
		// dans le cadre de l'écran de Celeris. Pas de DONOTCACHEPAGE : l'optimiseur y verrait une page
		// personnelle et ne retarderait plus aucun script, l'analyse ne comparerait alors rien. Une page
		// réellement personnelle (panier…) le définit elle-même, comme pour un visiteur.
		add_filter('celeris_cache_store_page', '__return_false', PHP_INT_MAX);
		add_action('send_headers', [self::class, 'allowFrame'], PHP_INT_MAX);
		add_filter('wp_headers', [self::class, 'filterHeaders'], PHP_INT_MAX);

		add_filter('celeris_optimizer_settings', [self::class, 'settings'], PHP_INT_MAX);
		add_filter('celeris_optimized_html', [self::class, 'injectRecorder'], PHP_INT_MAX);
	}

	/**
	 * Analyse en cours sur cette requête (mode sonde).
	 */
	public static function isProbing(): bool
	{
		return self::$mode !== null;
	}

	/**
	 * Le script doit rester non retardé pendant l'analyse (mot-clé gardé).
	 */
	public static function keeps(string $keyword): bool
	{
		return in_array(self::hash($keyword), self::$keep, true);
	}

	/**
	 * Empreinte courte d'un mot-clé, transmise dans l'URL de la sonde.
	 */
	public static function hash(string $keyword): string
	{
		return substr(md5($keyword), 0, 8);
	}

	/**
	 * Réglages de la page analysée : ceux du site, sauf le retardement.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	public static function settings(array $settings): array
	{
		$settings['delay_js']         = self::$mode === 'delay';
		// Sans les recettes : seuls les mots-clés saisis à la main (pour remplacer une recette large par le strict nécessaire).
		if (self::$bare) {
			$settings['delay_js_exclusions'] = (array) \Celeris\Settings::get()['delay_js_exclusions'];
		}
		// Sans exécution automatique au bout d'un délai : l'état observé est celui d'avant tout geste.
		$settings['delay_js_timeout'] = 0;

		return $settings;
	}

	/**
	 * Enregistreur des erreurs JavaScript, placé en tête de page (jamais retardé).
	 */
	public static function injectRecorder(string $html): string
	{
		$script = '<script ' . Scripts::NO_DELAY_ATTRIBUTE . '>window.__celerisProbe={mode:' . wp_json_encode(self::$mode) . ',errors:[]};'
			. 'addEventListener("error",function(e){if(e.message)window.__celerisProbe.errors.push(String(e.message).slice(0,200));});'
			. 'addEventListener("unhandledrejection",function(e){window.__celerisProbe.errors.push("Promise: "+String(e.reason&&e.reason.message||e.reason).slice(0,200));});</script>';

		$count = 0;
		$html  = (string) preg_replace('#<head\b[^>]*>#i', '$0' . $script, $html, 1, $count);

		return $count > 0 ? $html : $script . $html;
	}

	/** En-têtes de la page analysée. */
	private const PROBE_HEADERS = [
		// Affichable dans le cadre de l'écran de Celeris (même site), jamais dans celui d'un autre site,
		// même si le site interdit habituellement tout cadre (DENY).
		'X-Frame-Options'         => 'SAMEORIGIN',
		'Content-Security-Policy' => "frame-ancestors 'self'",
		// Le jeton d'analyse est dans l'adresse : jamais transmis aux sites appelés par la page.
		'Referrer-Policy'         => 'no-referrer',
		// Jamais gardée par un proxy ou un CDN placé devant le site. Sans « private » : l'optimiseur
		// y verrait une page personnelle et ne retarderait plus aucun script (Optimizer::isPersonalPage()).
		'Cache-Control'           => 'no-store',
	];

	/**
	 * En-têtes de la page analysée, posés au dernier moment (après le thème et les extensions).
	 */
	public static function allowFrame(): void
	{
		if (headers_sent()) {
			return;
		}

		// Politiques de sécurité du site posées en PHP : chacune complétée (frame-ancestors), jamais
		// remplacée ni perdue quand le site en envoie plusieurs (le navigateur les applique toutes).
		$policies = [];
		foreach (headers_list() as $header) {
			if (stripos($header, 'content-security-policy:') === 0) {
				$policies[] = trim(substr($header, strlen('content-security-policy:')));
			}
		}
		if ($policies === []) {
			$policies[] = '';
		}

		foreach (self::PROBE_HEADERS as $name => $value) {
			if ($name !== 'Content-Security-Policy') {
				header($name . ': ' . $value);
				continue;
			}
			foreach ($policies as $index => $policy) {
				header($name . ': ' . self::withFrameAncestors($policy), $index === 0);
			}
		}
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	public static function filterHeaders(array $headers): array
	{
		$policy = '';
		foreach ($headers as $name => $value) {
			if (strcasecmp((string) $name, 'Content-Security-Policy') === 0) {
				$policy = (string) $value;
				unset($headers[$name]);
			}
		}

		return ['Content-Security-Policy' => self::withFrameAncestors($policy)] + self::PROBE_HEADERS + $headers;
	}

	/**
	 * Politique de sécurité du site, dont seule la directive frame-ancestors est remplacée par
	 * « 'self' » (cadre de l'écran de Celeris) : ses autres protections (script-src…) restent
	 * actives pendant l'analyse.
	 */
	private static function withFrameAncestors(string $policy): string
	{
		$directives = array_filter(
			array_map('trim', explode(';', $policy)),
			static fn(string $directive): bool => $directive !== '' && stripos($directive, 'frame-ancestors') !== 0
		);
		$directives[] = "frame-ancestors 'self'";

		return implode('; ', $directives);
	}

	/**
	 * Crée un jeton d'analyse pour l'utilisateur courant.
	 */
	public static function createToken(): string
	{
		// Un seul jeton valable par utilisateur : celui d'une analyse précédente est retiré.
		self::revokeToken();

		$token  = strtolower(wp_generate_password(24, false));
		$secret = bin2hex(random_bytes(16));
		set_transient(
			self::TOKEN_PREFIX . $token,
			['user' => get_current_user_id(), 'secret' => hash('sha256', $secret), 'until' => time() + self::TOKEN_TTL],
			self::TOKEN_IDLE
		);
		update_user_meta(get_current_user_id(), self::TOKEN_META, $token);
		self::setCookie($secret, time() + self::TOKEN_TTL);

		return $token;
	}

	/**
	 * Retire le jeton d'analyse de l'utilisateur courant (fin d'analyse, nouvelle analyse) :
	 * une adresse d'analyse relevée dans un journal ou un historique ne sert plus.
	 */
	public static function revokeToken(): void
	{
		$user  = get_current_user_id();
		$token = $user > 0 ? get_user_meta($user, self::TOKEN_META, true) : '';

		if (is_string($token) && preg_match('/^[a-z0-9]{24}$/', $token) === 1) {
			delete_transient(self::TOKEN_PREFIX . $token);
		}
		if ($user > 0) {
			delete_user_meta($user, self::TOKEN_META);
		}
		if (isset($_COOKIE[self::TOKEN_COOKIE])) {
			self::setCookie('', time() - YEAR_IN_SECONDS);
		}
	}

	/**
	 * Cookie de l'analyse : réservé au serveur (HttpOnly), jamais envoyé depuis un autre site
	 * (SameSite=Strict), limité au chemin du site.
	 */
	private static function setCookie(string $value, int $expires): void
	{
		if (headers_sent()) {
			return;
		}
		setcookie(self::TOKEN_COOKIE, $value, [
			'expires'  => $expires,
			'path'     => defined('COOKIEPATH') && COOKIEPATH !== '' ? COOKIEPATH : '/',
			'domain'   => defined('COOKIE_DOMAIN') && is_string(COOKIE_DOMAIN) ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Strict',
		]);
	}

	private static function isValidToken(string $token): bool
	{
		if (preg_match('/^[a-z0-9]{24}$/', $token) !== 1) {
			return false;
		}

		$data   = get_transient(self::TOKEN_PREFIX . $token);
		$cookie = isset($_COOKIE[self::TOKEN_COOKIE]) && is_string($_COOKIE[self::TOKEN_COOKIE]) ? (string) $_COOKIE[self::TOKEN_COOKIE] : '';
		if (!is_array($data) || $cookie === '' || !hash_equals((string) ($data['secret'] ?? ''), hash('sha256', $cookie))) {
			return false;
		}

		// Durée maximale dépassée : jeton retiré. Sinon, délai sans page analysée renouvelé.
		$until = (int) ($data['until'] ?? 0);
		if ($until <= time()) {
			delete_transient(self::TOKEN_PREFIX . $token);
			return false;
		}
		set_transient(self::TOKEN_PREFIX . $token, $data, min(self::TOKEN_IDLE, $until - time()));

		$user = (int) ($data['user'] ?? 0);

		return $user > 0 && user_can($user, \Celeris\Admin\Admin::CAPABILITY) && user_can($user, \Celeris\Admin\Admin::capability());
	}

	/** Nombre maximal de pages proposées. */
	private const MAX_SUGGESTIONS = 12;

	/** Nombre de contenus récents examinés pour trouver des éléments différents. */
	private const SCAN_LIMIT = 300;

	/** Blocs courants de l'éditeur : présents partout, ils ne distinguent pas une page. */
	private const COMMON_BLOCKS = [
		'paragraph', 'heading', 'image', 'list', 'list-item', 'group', 'columns', 'column', 'spacer', 'separator',
		'buttons', 'button', 'quote', 'html', 'shortcode', 'freeform', 'block', 'post-content', 'media-text', 'cover', 'table',
	];

	/**
	 * Pages proposées pour l'analyse, avec la raison de chaque proposition :
	 * l'accueil, le dernier contenu de chaque type public (article, page, produit…),
	 * les archives des types qui en ont, puis des pages qui couvrent les éléments
	 * différents du site (codes courts, blocs, formulaires, contenus intégrés),
	 * choisies pour en couvrir le plus avec le moins de pages. Lu dans le contenu
	 * des pages : aucun thème ni aucune extension n'est connu ici.
	 *
	 * @return list<array{url: string, label: string}>
	 */
	public static function suggestedPages(): array
	{
		$pages = [];
		$add   = static function (string $url, string $label) use (&$pages): void {
			$key = untrailingslashit(strtok($url, '#') ?: $url);
			// Pages de ce site seulement : le jeton d'analyse est transmis dans l'adresse.
			if ($url !== '' && \Celeris\Urls::isOwnUrl($url, true) && !isset($pages[$key]) && count($pages) < self::MAX_SUGGESTIONS) {
				$pages[$key] = ['url' => $url, 'label' => $label];
			}
		};

		$add(home_url('/'), __('Home page', 'celeris-cache'));

		// Types consultables par les visiteurs (les types internes d'un thème ou d'une extension ne le sont pas).
		$types = array_filter(get_post_types(['public' => true], 'objects'), 'is_post_type_viewable');
		unset($types['attachment']);

		// Dernier contenu publié de chaque type, puis son archive.
		foreach ($types as $type) {
			$ids = get_posts(['post_type' => $type->name, 'post_status' => 'publish', 'numberposts' => 2, 'orderby' => 'date', 'order' => 'DESC', 'has_password' => false, 'fields' => 'ids', 'suppress_filters' => false]);
			foreach ($ids as $id) {
				$url = (string) get_permalink((int) $id);
				if ($url !== '' && untrailingslashit($url) !== untrailingslashit(home_url('/'))) {
					/* translators: %s: content type (Post, Page, Product…). */
					$add($url, sprintf(__('Latest content: %s', 'celeris-cache'), (string) $type->labels->singular_name));
					break;
				}
			}
		}
		foreach ($types as $type) {
			$archive = $type->has_archive ? get_post_type_archive_link($type->name) : false;
			if (is_string($archive)) {
				/* translators: %s: content type (Posts, Products…). */
				$add($archive, sprintf(__('List: %s', 'celeris-cache'), (string) $type->labels->name));
			}
		}

		// Pages qui couvrent les éléments différents du site.
		// Contenus déjà proposés : leurs éléments comptent comme déjà couverts.
		$listed = array_filter(array_map(static fn(array $page): int => url_to_postid($page['url']), $pages));
		if ((int) get_option('page_on_front') > 0) {
			$listed[] = (int) get_option('page_on_front');
		}

		foreach (self::varietyPages(array_keys($types), self::MAX_SUGGESTIONS - count($pages), array_values($listed)) as [$url, $features]) {
			/* translators: %s: elements found in the page (shortcodes, blocks, forms…). */
			$add($url, sprintf(__('Contains: %s', 'celeris-cache'), implode(', ', array_slice($features, 0, 3))));
		}

		return array_values($pages);
	}

	/**
	 * Contenus récents choisis pour couvrir le plus d'éléments différents
	 * (couverture gloutonne : à chaque tour, le contenu qui apporte le plus
	 * d'éléments encore jamais vus).
	 *
	 * @param list<string> $types
	 * @param list<int>    $listed Contenus déjà proposés (éléments déjà couverts).
	 * @return list<array{0: string, 1: list<string>}> Adresse, éléments nouveaux.
	 */
	private static function varietyPages(array $types, int $limit, array $listed = []): array
	{
		if ($limit <= 0) {
			return [];
		}

		$posts = get_posts(['post_type' => $types, 'post_status' => 'publish', 'numberposts' => self::SCAN_LIMIT, 'orderby' => 'modified', 'order' => 'DESC', 'has_password' => false, 'suppress_filters' => false]);

		$candidates = [];
		$seen       = [];
		foreach ($posts as $post) {
			$features = self::features((string) $post->post_content);
			if (in_array((int) $post->ID, $listed, true)) {
				$seen = array_merge($seen, $features);
			} elseif ($features !== []) {
				$candidates[(int) $post->ID] = $features;
			}
		}
		foreach ($listed as $id) {
			if (!in_array($id, array_map(static fn(\WP_Post $post): int => (int) $post->ID, $posts), true)) {
				$seen = array_merge($seen, self::features((string) get_post_field('post_content', $id)));
			}
		}

		$chosen = [];
		while (count($chosen) < $limit && $candidates !== []) {
			$bestId  = 0;
			$bestNew = [];
			foreach ($candidates as $id => $features) {
				$new = array_values(array_diff($features, $seen));
				if (count($new) > count($bestNew)) {
					$bestId  = $id;
					$bestNew = $new;
				}
			}
			if ($bestNew === []) {
				break;
			}
			unset($candidates[$bestId]);
			$seen = array_merge($seen, $bestNew);
			$url  = (string) get_permalink($bestId);
			if ($url !== '') {
				$chosen[] = [$url, $bestNew];
			}
		}

		return $chosen;
	}

	/**
	 * Éléments d'un contenu qui peuvent dépendre de scripts : codes courts,
	 * blocs (hors blocs courants de l'éditeur), formulaires, contenus intégrés.
	 *
	 * @return list<string>
	 */
	private static function features(string $content): array
	{
		$features = [];

		if (preg_match_all('/\[([a-zA-Z][a-zA-Z0-9_-]{1,40})(?=[\s\]\/])/', $content, $codes) > 0) {
			foreach ($codes[1] as $code) {
				$features[] = '[' . strtolower($code) . ']';
			}
		}

		if (preg_match_all('#<!--\s+wp:([a-z0-9-]+(?:/[a-z0-9-]+)?)#', $content, $blocks) > 0) {
			foreach ($blocks[1] as $block) {
				if (!in_array(preg_replace('#^core/#', '', $block), self::COMMON_BLOCKS, true)) {
					$features[] = 'wp:' . $block;
				}
			}
		}

		if (stripos($content, '<form') !== false) {
			$features[] = __('form', 'celeris-cache');
		}
		if (stripos($content, '<iframe') !== false) {
			$features[] = __('embedded content (iframe)', 'celeris-cache');
		}

		return array_values(array_unique($features));
	}

	/**
	 * Recette du site enregistrée.
	 *
	 * @return array{keywords: list<string>, report: array<string, mixed>, date: int}|null
	 */
	public static function recipe(): ?array
	{
		$stored = get_option(self::OPTION);
		if (!is_array($stored) || !is_array($stored['keywords'] ?? null)) {
			return null;
		}

		return [
			'keywords' => array_values(array_map('strval', $stored['keywords'])),
			'report'   => is_array($stored['report'] ?? null) ? $stored['report'] : [],
			'date'     => (int) ($stored['date'] ?? 0),
		];
	}

	/**
	 * Enregistre la recette proposée par l'assistant (pas encore activée).
	 *
	 * @param mixed $keywords
	 * @param mixed $report
	 * @return array{keywords: list<string>, report: array<string, mixed>, date: int}
	 */
	public static function save(mixed $keywords, mixed $report): array
	{
		$clean = [];
		foreach (is_array($keywords) ? $keywords : [] as $keyword) {
			$keyword = trim(is_string($keyword) ? $keyword : '');
			if (Catalog::valueError('delay_js_exclusions', $keyword) === null && strlen($keyword) >= 4) {
				$clean[] = $keyword;
			}
		}

		$recipe = [
			'keywords' => array_slice(array_values(array_unique($clean)), 0, self::MAX_KEYWORDS),
			'report'   => self::cleanReport($report),
			'date'     => time(),
		];

		update_option(self::OPTION, $recipe, false);
		self::recompile();

		return $recipe;
	}

	/**
	 * Supprime la recette du site.
	 */
	public static function delete(): void
	{
		delete_option(self::OPTION);
		self::recompile();
	}

	/**
	 * Recalcule les ajouts des recettes ; s'ils changent, le cache est vidé.
	 */
	private static function recompile(): void
	{
		if (Recipes::compile()) {
			\Celeris\Purger::queueAll();
		}
	}

	/**
	 * Compte rendu de l'analyse, réduit à des textes courts (affiché dans l'administration).
	 *
	 * @return array<string, mixed>
	 */
	private static function cleanReport(mixed $report): array
	{
		$pages = [];

		foreach (is_array($report) && is_array($report['pages'] ?? null) ? array_slice($report['pages'], 0, 20) : [] as $page) {
			if (!is_array($page)) {
				continue;
			}

			$pages[] = [
				'url'      => esc_url_raw((string) ($page['url'] ?? '')),
				'status'   => sanitize_key((string) ($page['status'] ?? '')),
				'details'  => array_slice(array_map(static fn($line): string => sanitize_text_field(is_string($line) ? $line : ''), is_array($page['details'] ?? null) ? $page['details'] : []), 0, 20),
				'keywords' => array_slice(array_map(static fn($keyword): string => sanitize_text_field(is_string($keyword) ? $keyword : ''), is_array($page['keywords'] ?? null) ? $page['keywords'] : []), 0, self::MAX_KEYWORDS),
			];
		}

		return ['pages' => $pages];
	}
}
