<?php
/**
 * Mesure des Core Web Vitals chez les visiteurs (script et réception).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Vitals;

use Celeris\Config;
use Celeris\Optimizer\Optimizer;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Un petit script mesure le LCP, l'INP et le CLS de la visite (API Performance du
 * navigateur) et les envoie au site lui-même quand le visiteur quitte la page.
 *
 * Ni cookie, ni identifiant, ni adresse IP enregistrée : seulement le chemin de la
 * page, mobile ou ordinateur, les trois valeurs et l'adresse de l'image LCP.
 * Les navigateurs qui ne mesurent pas le LCP (Safari) n'envoient rien.
 */
final class Beacon
{
	public const ROUTE = '/vitals/collect';

	/** Valeurs maximales acceptées (au-delà : mesure aberrante). */
	private const MAX_MS = 60000;

	private const MAX_CLS = 10000;

	public static function register(): void
	{
		add_action('rest_api_init', [self::class, 'routes']);
		add_action('wp_footer', [self::class, 'printScript'], 1000);
		add_action('admin_init', [self::class, 'privacyText']);
	}

	public static function enabled(): bool
	{
		return (bool) Settings::get()['vitals_enabled'];
	}

	public static function routes(): void
	{
		// Mesure désactivée : route absente (404), rien à recevoir.
		if (!self::enabled()) {
			return;
		}

		// Route publique : les pages en cache ne peuvent pas contenir de jeton valable.
		register_rest_route(
			\Celeris\Admin\RestController::NAMESPACE,
			self::ROUTE,
			[
				'methods'             => 'POST',
				'callback'            => [self::class, 'collect'],
				'permission_callback' => '__return_true',
				// Absente de la liste publique /wp-json/ : ne révèle pas l'extension.
				'show_in_index'       => false,
			]
		);
	}

	/**
	 * Script de mesure, pour les visiteurs non connectés (ceux dont les pages sont mises en cache).
	 */
	public static function printScript(): void
	{
		// Ni pour les connectés, ni sur une page personnelle (panier, commande, compte : le chemin peut
		// contenir un numéro de commande), ni pendant une analyse de l'assistant (fausses visites).
		// Ni sur les résultats de recherche ni sur les pages introuvables : leur adresse peut contenir
		// ce que le visiteur a tapé (termes recherchés, adresse erronée).
		if (!self::enabled() || is_user_logged_in() || !Optimizer::isFrontRequest() || Optimizer::isPersonalPage() || \Celeris\Recipes\Assistant::isProbing() || is_search() || is_404()) {
			return;
		}

		$config = [
			'u' => rest_url(\Celeris\Admin\RestController::NAMESPACE . self::ROUTE),
			'r' => (int) Settings::get()['vitals_sample'],
			// Marque de la page affichée : une archive (catégorie, boutique…) non mise en cache est
			// reconnue comme une vraie page sans chercher son contenu.
			'k' => self::pathKey(explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''), 2)[0]),
		];

		$script = '(function(c){'
			. 'var P=window.PerformanceObserver;if(!P||!navigator.sendBeacon||Math.random()*100>=c.r)return;'
			. 'var t=P.supportedEntryTypes||[],v={lcp:0,src:"",cls:t.indexOf("layout-shift")<0?null:0,inp:t.indexOf("event")<0?null:0},w=0,ws=0,wl=0,sent=0,'
			// Appareil déterminé au chargement de la page.
			. 'm=navigator.userAgentData&&typeof navigator.userAgentData.mobile==="boolean"?navigator.userAgentData.mobile:matchMedia("(max-width: 767px)").matches;'
			. 'function o(n,f,x){if(t.indexOf(n)<0)return;try{var q=new P(function(l){l.getEntries().forEach(f)});x=x||{};x.type=n;x.buffered=true;q.observe(x)}catch(e){}}'
			// Plus grand élément affiché : adresse de l'image (<img> ou image de fond), vide pour un texte.
			. 'o("largest-contentful-paint",function(e){v.lcp=e.startTime;v.src=e.url||(e.element&&e.element.tagName==="IMG"?e.element.currentSrc||"":"");});'
			// CLS : plus grande fenêtre de décalages (1 s entre deux, 5 s au plus), hors décalages dus à une action.
			. 'o("layout-shift",function(e){if(e.hadRecentInput)return;if(w&&e.startTime-wl<1000&&e.startTime-ws<5000){w+=e.value}else{w=e.value;ws=e.startTime}wl=e.startTime;if(w>v.cls)v.cls=w;});'
			// INP : interaction la plus lente de la visite. Les interactions de moins de 40 ms ne sont
			// pas rapportées par « event » : « first-input » garantit qu'une interaction rapide compte.
			. 'o("event",function(e){if(e.interactionId){v.i=1;if(e.duration>v.inp)v.inp=e.duration;}},{durationThreshold:40});'
			. 'o("first-input",function(e){v.i=1;if(e.duration>v.inp)v.inp=e.duration;});'
			. 'function s(){if(sent||!v.lcp)return;sent=1;'
			. 'navigator.sendBeacon(c.u,new Blob([JSON.stringify({p:location.pathname,m:m?1:0,lcp:Math.round(v.lcp),cls:v.cls===null?null:Math.round(v.cls*1000),inp:v.i&&v.inp!==null?Math.round(v.inp):null,src:v.src.split("?")[0],k:c.k})],{type:"text/plain"}));}'
			. 'addEventListener("visibilitychange",function(){if(document.visibilityState==="hidden")s();});addEventListener("pagehide",s);'
			. '})(' . wp_json_encode($config) . ');';

		// data-no-delay : jamais retardé par l'option « Retarder les scripts ».
		wp_print_inline_script_tag($script, ['id' => 'celeris-vitals', 'data-no-delay' => true]);
	}

	/**
	 * Réception d'une mesure (envoyée en text/plain par navigator.sendBeacon).
	 */
	public static function collect(\WP_REST_Request $request): \WP_REST_Response
	{
		if (!self::enabled() || !self::sameOrigin($request) || !Store::exists()) {
			return new \WP_REST_Response(null, 204);
		}

		// Une mesure fait moins de 1 Ko : un corps plus gros n'est pas décodé.
		$body = (string) $request->get_body();
		if (strlen($body) > 4096) {
			return new \WP_REST_Response(null, 204);
		}

		$data   = json_decode($body, true, 4);
		$sample = is_array($data) ? self::sample($data) : null;

		// Quota du jour atteint : refus avant toute écriture (compteurs par adresse compris), sinon
		// chaque adresse d'un envoi en masse créerait encore une ligne dans la table des options.
		if ($sample === null || Store::quotaReached($sample['path'])) {
			return new \WP_REST_Response(null, 204);
		}

		$key = is_string($data['k'] ?? null) ? $data['k'] : '';
		if ((($key !== '' && hash_equals(self::pathKey($sample['path']), $key)) || self::knownPath($sample['path'])) && self::withinAddressLimit()) {
			// Au-delà de 2 mesures d'une même adresse pour cette page sur la période : mesure gardée,
			// mais sans image principale (une seule adresse ne choisit pas l'image préchargée pour tous).
			if ($sample['lcp_src'] !== '' && !self::withinPathLimit($sample['path'])) {
				$sample['lcp_src'] = '';
			}
			Store::add($sample);
		}

		return new \WP_REST_Response(null, 204);
	}

	/**
	 * Limite des mesures reçues d'une même adresse IP (30 par tranche de 10 minutes par défaut, soit
	 * 4 320 par jour, sous le quota du jour) : un seul poste ne peut plus remplir le quota du jour.
	 * L'adresse n'est jamais enregistrée : seule son empreinte (clé secrète du site) sert de nom à un
	 * compteur temporaire, effacé au bout de 10 minutes. Derrière un proxy qui ne transmet pas
	 * l'adresse des visiteurs, toutes les visites semblent venir de la même adresse : filtre
	 * « celeris_vitals_address_limit » (0 : sans limite).
	 */
	private static function withinAddressLimit(): bool
	{
		$limit   = (int) apply_filters('celeris_vitals_address_limit', 30);
		$address = self::addressId();
		if ($limit <= 0 || $address === '') {
			return true;
		}

		$hash = substr(hash_hmac('sha256', $address, wp_salt('nonce')), 0, 24);

		return self::countUnder(self::ADDRESS_PREFIX, self::addressWindow(), $hash, $limit, 10 * MINUTE_IN_SECONDS);
	}

	/**
	 * Limite des images principales rapportées par une même adresse pour une même page, par tranche
	 * de 28 jours (2 par défaut) : l'image préchargée est choisie sur 28 jours avec au moins
	 * Store::LCP_MIN_SAMPLES mesures (5). Tranches fixes : sur 28 jours glissants, une adresse en
	 * fournit au plus 4 (fin d'une tranche et début de la suivante), moins de 5 : il faut plusieurs
	 * adresses pour choisir l'image (1.70.11 ; limite par jour en 1.70.10, contournée en deux jours).
	 * Au-delà, la mesure est gardée sans son image : derrière un proxy qui ne transmet pas l'adresse
	 * des visiteurs, les mesures continuent d'arriver, mais l'image n'est plus choisie. Filtre
	 * « celeris_vitals_address_path_limit » (0 : sans limite) ; sans effet si la limite par adresse
	 * est désactivée (filtre celeris_vitals_address_limit à 0).
	 */
	private static function withinPathLimit(string $path): bool
	{
		$limit   = (int) apply_filters('celeris_vitals_address_path_limit', 2);
		$address = self::addressId();
		if ($limit <= 0 || $address === '' || (int) apply_filters('celeris_vitals_address_limit', 30) <= 0) {
			return true;
		}

		$hash = substr(hash_hmac('sha256', $address . '|' . Store::pathHash($path), wp_salt('nonce')), 0, 24);

		return self::countUnder(self::PATH_PREFIX, self::pathWindow(), $hash, $limit, Store::DAYS * DAY_IN_SECONDS);
	}

	/**
	 * Adresse du visiteur servant aux limites (jamais enregistrée : seule son empreinte sert de nom
	 * à un compteur temporaire). IPv6 : un poste dispose en général de tout un bloc /64 ; compté
	 * comme une seule adresse. Adresse IPv4 vue sous forme IPv6 (« ::ffff:a.b.c.d », serveur à
	 * double pile) ou passée par NAT64 (« 64:ff9b::/96 ») : ramenée à l'IPv4, sinon tous les
	 * visiteurs IPv4 partageraient le même bloc /64 et donc les mêmes limites (1.70.11).
	 */
	private static function addressId(): string
	{
		$address = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- jamais affichée ni enregistrée, seulement son empreinte.
		if ($address === '') {
			return '';
		}

		$packed = @inet_pton($address); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if (is_string($packed) && strlen($packed) === 16) {
			$prefix = substr($packed, 0, 12);
			if (in_array(bin2hex($prefix), ['00000000000000000000ffff', '0064ff9b0000000000000000'], true)) {
				return (string) inet_ntop(substr($packed, 12));
			}
			$address = bin2hex(substr($packed, 0, 8)) . '::/64';
		}

		return $address;
	}

	/**
	 * Augmente un compteur et indique s'il reste dans la limite. Compteur augmenté en une seule
	 * opération (cache d'objets ou base) : des envois simultanés ne lisent pas tous la même valeur,
	 * la limite tient. Tranche dans le nom (nettoyage par comparaison des noms).
	 */
	private static function countUnder(string $prefix, string $window, string $hash, int $limit, int $ttl): bool
	{
		if (wp_using_ext_object_cache()) {
			$key = substr($prefix, strlen('celeris_')) . $hash . '_' . $window;
			wp_cache_add($key, 0, 'celeris_vitals', $ttl);
			$count = wp_cache_incr($key, 1, 'celeris_vitals');

			return $count !== false && $count <= $limit;
		}

		global $wpdb;
		// 1 : ligne créée, 2 : compteur augmenté, 0 : limite atteinte (valeur inchangée).
		$changed = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off')"
				. ' ON DUPLICATE KEY UPDATE option_value = IF(CAST(option_value AS UNSIGNED) < %d, CAST(option_value AS UNSIGNED) + 1, option_value)',
				$prefix . $window . '_' . $hash,
				$limit
			)
		);

		return is_int($changed) && $changed > 0;
	}

	/** Compteurs par adresse dans la table des options : préfixe, tranche (10 chiffres), empreinte. */
	public const ADDRESS_PREFIX = 'celeris_vb_';

	/** Compteurs par adresse et par page (tranche de 28 jours). */
	public const PATH_PREFIX = 'celeris_vp_';

	/** Tranche de 10 minutes en cours, sur 10 chiffres : les noms se comparent dans l'ordre. */
	private static function addressWindow(?int $time = null): string
	{
		return sprintf('%010d', intdiv($time ?? time(), 10 * MINUTE_IN_SECONDS));
	}

	/** Tranche de 28 jours en cours, sur 10 chiffres (période du choix de l'image principale). */
	private static function pathWindow(?int $time = null): string
	{
		return sprintf('%010d', intdiv($time ?? time(), Store::DAYS * DAY_IN_SECONDS));
	}

	/**
	 * Compteurs des tranches terminées (tâche horaire) : par adresse (10 minutes) et par adresse et
	 * par page (28 jours). Les transitoires des versions antérieures à 1.70.8 expirent seuls.
	 */
	public static function cleanupAddressCounters(): void
	{
		global $wpdb;

		foreach ([self::ADDRESS_PREFIX => self::addressWindow(), self::PATH_PREFIX => self::pathWindow()] as $prefix => $window) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s",
					$wpdb->esc_like($prefix) . '%',
					$prefix . $window
				)
			);
		}
	}

	/**
	 * Marque d'un chemin, écrite dans la page affichée et renvoyée avec la mesure (vide si le
	 * chemin n'est pas valide).
	 */
	private static function pathKey(string $path): string
	{
		$normalized = \Celeris\Engine\Request::normalizePath($path);

		return $normalized === null ? '' : substr(hash_hmac('sha256', 'vitals|' . rtrim($normalized, '/'), wp_salt('nonce')), 0, 20);
	}

	/**
	 * Chemin d'une vraie page du site : copie présente dans le cache, accueil, ou contenu
	 * reconnu par WordPress. Un envoi forgé avec des chemins inventés ne remplit ni le
	 * quota du jour ni le rapport.
	 */
	private static function knownPath(string $path): bool
	{
		$normalized = \Celeris\Engine\Request::normalizePath($path);
		if ($normalized === null) {
			return false;
		}

		$base = untrailingslashit(Config::homePath());
		$rest = substr($normalized, strlen($base));
		if (trim($rest, '/') === '') {
			return true;
		}

		$dir = rtrim(Config::hostCacheDir(), '/') . rtrim($normalized, '/') . '/index';
		foreach (['', '-https'] as $https) {
			foreach (['', '-mobile'] as $mobile) {
				if (is_file($dir . $https . $mobile . '.html') || is_file($dir . $https . $mobile . '.noindex.html.php')) {
					return true;
				}
			}
		}

		return url_to_postid(home_url($rest)) > 0;
	}

	/**
	 * Mesure validée, ou null si elle est invalide ou ne concerne pas ce site.
	 *
	 * @param array<string, mixed> $data
	 * @return array{path: string, device: int, lcp: ?int, inp: ?int, cls: ?int, lcp_src: string}|null
	 */
	public static function sample(array $data): ?array
	{
		$path = is_string($data['p'] ?? null) ? $data['p'] : '';
		$base = untrailingslashit(Config::homePath());

		if ($path === '' || strlen($path) > 191 || preg_match('~^/[^\s<>"\'\\\\?#]*$~D', $path) !== 1 || ($base !== '' && !str_starts_with($path, $base . '/') && $path !== $base)) {
			return null;
		}

		$lcp = self::int($data['lcp'] ?? null, self::MAX_MS);
		if ($lcp === null || $lcp === 0) {
			return null;
		}

		// Forme normalisée (barres doublées retirées) : les variantes d'un chemin comptent ensemble.
		$normalized = \Celeris\Engine\Request::normalizePath($path);
		if ($normalized === null) {
			return null;
		}
		$path = (string) preg_replace('#/{2,}#', '/', $path);

		return [
			'path'    => $path,
			'device'  => (int) ($data['m'] ?? 0) === 1 ? 1 : 0,
			'lcp'     => $lcp,
			'inp'     => self::int($data['inp'] ?? null, self::MAX_MS),
			'cls'     => self::int($data['cls'] ?? null, self::MAX_CLS),
			'lcp_src' => self::source($data['src'] ?? ''),
		];
	}

	/**
	 * Mesure envoyée par une page du site : les navigateurs indiquent l'origine d'un
	 * envoi (Origin, Sec-Fetch-Site). Sans ce contrôle, un autre site pourrait faire
	 * envoyer de fausses mesures par les navigateurs de ses propres visiteurs (requête
	 * « simple » en text/plain, sans autorisation préalable du navigateur). Une requête
	 * sans ces en-têtes (outil, ancien navigateur) n'est pas refusée pour autant.
	 */
	private static function sameOrigin(\WP_REST_Request $request): bool
	{
		$site = strtolower((string) $request->get_header('sec_fetch_site'));
		if ($site !== '' && !in_array($site, ['same-origin', 'none'], true)) {
			return false;
		}

		$origin = trim((string) $request->get_header('origin'));
		if ($origin === '') {
			return true;
		}

		$from = wp_parse_url($origin);
		if (!is_array($from) || empty($from['host'])) {
			return false;
		}

		foreach (array_unique([home_url(), site_url()]) as $url) {
			$own = wp_parse_url($url);
			if (is_array($own) && strcasecmp((string) ($own['host'] ?? ''), (string) $from['host']) === 0
				&& self::port($own) === self::port($from)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Port d'une adresse analysée, explicite ou déduit du schéma.
	 *
	 * @param array<string, mixed> $parts
	 */
	private static function port(array $parts): int
	{
		if (isset($parts['port'])) {
			return (int) $parts['port'];
		}

		return strtolower((string) ($parts['scheme'] ?? '')) === 'http' ? 80 : 443;
	}

	private static function int(mixed $value, int $max): ?int
	{
		if (!is_int($value) && !is_float($value)) {
			return null;
		}

		$value = (int) round($value);

		return $value >= 0 && $value <= $max ? $value : null;
	}

	/**
	 * Adresse de l'image LCP : chemin seul pour une image du site, //domaine/chemin pour
	 * un domaine déclaré dans « Se connecter en avance à ces domaines », vide sinon.
	 *
	 * La route est publique : n'importe qui peut envoyer une fausse mesure. Une image d'un
	 * domaine inconnu n'est donc jamais retenue (elle ferait contacter ce domaine par chaque
	 * visiteur), ni un dossier (« / », « /wp-content/ ») qui désignerait n'importe quelle image.
	 */
	private static function source(mixed $src): string
	{
		if (!is_string($src) || $src === '' || strlen($src) > 2000) {
			return '';
		}

		$parts = wp_parse_url($src);
		if (!is_array($parts) || !isset($parts['host'], $parts['path']) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
			return '';
		}

		$path = (string) $parts['path'];
		if (preg_match('#^/[^\s<>"\'\\\\]*$#', $path) !== 1) {
			return '';
		}

		// Fichier image seulement : une fausse mesure ne doit pas désigner une vidéo, une archive
		// ou un script PHP (xmlrpc.php, API REST) que chaque visiteur demanderait en priorité.
		if (str_ends_with($path, '/') || !LcpPriority::isImage($path)) {
			return '';
		}

		$host = strtolower((string) $parts['host']);
		if (!self::allowedHost($host)) {
			return '';
		}

		$result = $host === strtolower(Config::host()) ? $path : '//' . $host . $path;

		return strlen($result) <= 191 ? $result : '';
	}

	/**
	 * Domaine dont une image peut être retenue comme image LCP : celui du site, ou un
	 * domaine déclaré par l'administrateur dans « Se connecter en avance à ces domaines ».
	 */
	public static function allowedHost(string $host): bool
	{
		$host = strtolower($host);
		if ($host === '') {
			return false;
		}

		if ($host === strtolower(Config::host())) {
			return true;
		}

		foreach ((array) Settings::get()['preconnect_domains'] as $origin) {
			if (strtolower((string) wp_parse_url((string) $origin, PHP_URL_HOST)) === $host) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Texte proposé pour la politique de confidentialité (Réglages › Confidentialité).
	 */
	public static function privacyText(): void
	{
		if (!function_exists('wp_add_privacy_policy_content') || !self::enabled()) {
			return;
		}

		wp_add_privacy_policy_content(
			'Celeris Cache',
			'<p>' . esc_html__('To measure the loading speed of the site (Core Web Vitals), some visits send the following measurements to this site, when the page is closed: address of the page visited (without its parameters), type of device (mobile or computer), display and response times, layout stability and address of the main image. No cookie is used, no IP address or identifier is recorded, and no data is sent to a third party: to limit abuse, only irreversible fingerprints of the IP address are kept, to count the measurements sent: alone for 10 minutes, and with the page visited for 28 days at most. Measurements are deleted after 28 days.', 'celeris-cache') . '</p>'
		);
	}
}
