<?php
/**
 * Optimisation du HTML des pages publiques.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Engine\PageCache;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Capture le HTML de chaque page publique et lui applique les optimisations
 * (polices, médias), pour tous les visiteurs, connectés ou non.
 *
 * Le tampon est ouvert après celui du cache de pages : il est vidé en
 * premier, si bien que les pages enregistrées en cache sont déjà optimisées.
 */
final class Optimizer
{
	/** Paramètre d'URL permettant aux administrateurs d'afficher une page sans optimisation. */
	public const BYPASS_PARAM = 'celeris-no-optimize';

	/** Contenu reçu lors de vidages intermédiaires du tampon. */
	private static string $pending = '';

	/** Réponse transmise sans optimisation (pas du HTML). */
	private static bool $passthrough = false;

	/** Taille de bloc du tampon (octets). */
	private const CHUNK_SIZE = 1048576;

	public static function register(): void
	{
		// Au tout début de template_redirect : un mode maintenance ou une page d'attente affiche
		// souvent sa page sur ce crochet puis arrête PHP, parfois dès la priorité 11. Ouvert plus tard,
		// le tampon ne démarrerait jamais et la page serait mise en cache sans optimisation.
		add_action('template_redirect', [self::class, 'start'], -PHP_INT_MAX);

		Fonts::register();
		GoogleFonts::register();
		Scripts::register();
		Emojis::register();
	}

	/**
	 * Ouvre le tampon de sortie. La décision d'optimiser (isFrontRequest) est prise
	 * une fois la page complète : les filtres et réglages posés plus tard sur
	 * template_redirect (modules de compatibilité, thème) sont alors tous connus.
	 */
	public static function start(): void
	{
		if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
			return;
		}

		// Taille de bloc : une réponse qui n'est pas du HTML (fichier envoyé par une extension) est
		// transmise au fil de l'eau au lieu d'être gardée entière en mémoire.
		ob_start([self::class, 'process'], self::CHUNK_SIZE);
	}

	/**
	 * La réponse annonce un type de contenu autre que HTML (PDF, export,
	 * fichier à télécharger, JSON…). Sans en-tête Content-Type, PHP envoie du HTML.
	 */
	private static function isNonHtmlResponse(): bool
	{
		foreach (headers_list() as $header) {
			if (stripos($header, 'content-type:') === 0) {
				$type = strtolower(trim(substr($header, 13)));

				return !str_starts_with($type, 'text/html') && !str_starts_with($type, 'application/xhtml+xml');
			}
		}

		return false;
	}

	/**
	 * Gestionnaire du tampon : optimise la page complète.
	 */
	public static function process(string $buffer, int $phase): string
	{
		// Fichier, export, JSON… : transmis tel quel, bloc par bloc, avec ce qui avait été retenu.
		if (self::$passthrough || (($phase & PHP_OUTPUT_HANDLER_CLEAN) === 0 && self::isNonHtmlResponse())) {
			self::$passthrough = true;
			$output            = self::$pending . $buffer;
			self::$pending     = '';

			return $output;
		}

		// Contenu effacé par un tiers (ob_clean) : ce qui a été retenu est perdu aussi.
		if (($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
			self::$pending = '';

			// ob_end_clean / ob_get_clean : le tampon est fermé, rien à optimiser.
			// ob_clean seul : le contenu est jeté, le tampon continue.
			return ($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0 ? $buffer : '';
		}

		// Vidage intermédiaire (flush) : on attend la page complète.
		if (($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
			self::$pending .= $buffer;
			return '';
		}

		$html          = self::$pending . $buffer;
		self::$pending = '';

		if (stripos($html, '<html') === false || stripos($html, '</html>') === false) {
			return $html;
		}

		try {
			if (!self::isFrontRequest()) {
				return $html;
			}
		} catch (\Throwable $error) {
			return $html;
		}

		if (PageCache::timingEnabled()) {
			PageCache::timing('wp', PageCache::elapsed(), 'WordPress');
		}

		try {
			// Réglages complétés par les recettes de compatibilité activées.
			$settings = \Celeris\Recipes\Recipes::apply(Settings::get(), $html);

			/**
			 * Réglages appliqués à cette page (après les recettes).
			 *
			 * @param array<string, mixed> $settings
			 * @param string               $html     Page à optimiser.
			 */
			$settings = (array) apply_filters('celeris_optimizer_settings', $settings, $html);

			return self::optimize($html, $settings);
		} catch (\Throwable $error) {
			// Une optimisation ne doit jamais casser la page : on renvoie l'original.
			if (defined('WP_DEBUG') && WP_DEBUG) {
				error_log('Celeris : optimisation abandonnée — ' . $error->getMessage());
			}
			return $html;
		}
	}

	/**
	 * Applique les optimisations actives à un document HTML complet.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function optimize(string $html, array $settings): string
	{
		$original = $html;
		$html = self::step('fonts', 'Google Fonts', static fn(): string => GoogleFonts::process($html, $settings));
		$html = self::step('css', 'CSS', static fn(): string => Styles::process($html, $settings));
		// Après l'étape CSS : polices Google déclarées dans les feuilles du site, devenues locales.
		$html = self::step('fontpreload', 'Font preload', static fn(): string => GoogleFonts::preloadStylesheetFonts($html, $settings));
		// Après l'étape CSS : les règles des feuilles intégrées ou réduites sont dans la page.
		$html = self::step('iconfonts', 'Icon fonts', static fn(): string => IconFonts::process($html, $settings));
		$html = self::step('youtube', 'YouTube', static fn(): string => YouTube::process($html, $settings));
		$html = self::step('delay', 'Delay JS', static fn(): string => Scripts::delay($html, $settings));
		// Après le retardement : seuls les scripts encore exécutés au chargement sont concernés.
		$html = self::step('inline', 'Inline jQuery', static fn(): string => Scripts::deferInline($html, $settings));
		$html = self::step('media', 'Images', static fn(): string => Media::process($html, $settings));
		$html = self::step('backgrounds', 'Backgrounds', static fn(): string => Backgrounds::process($html, $settings));
		$html = self::step('render', 'Lazy render', static fn(): string => LazyRender::process($html, $settings));
		// Après le retardement et le report de jQuery : bannière de consentement en tête des scripts différés.
		$html = self::step('consent', 'Consent', static fn(): string => \Celeris\Consent::prioritize($html));

		/**
		 * HTML optimisé de la page, avant envoi et mise en cache.
		 *
		 * @param string $html
		 */
		$html = self::step('filters', 'Filters', static fn(): string => (string) apply_filters('celeris_optimized_html', $html));

		// Garde-fou : une étape qui aurait échoué (expression régulière, filtre) ne doit
		// jamais produire une page vide ou tronquée, qui serait ensuite mise en cache.
		if (strlen($html) < strlen($original) / 2 || stripos($html, '</html>') === false) {
			return $original;
		}

		return $html;
	}

	/**
	 * Exécute une étape d'optimisation, en mesurant sa durée si l'en-tête
	 * Server-Timing est actif.
	 *
	 * @param callable(): string $step
	 */
	private static function step(string $name, string $label, callable $step): string
	{
		if (!PageCache::timingEnabled()) {
			return $step();
		}

		$began = microtime(true);
		$html  = $step();
		PageCache::timing($name, (microtime(true) - $began) * 1000, $label);

		return $html;
	}

	/**
	 * L'adresse demandée correspond à une exclusion des optimisations.
	 */
	private static function isExcludedPath(): bool
	{
		static $excluded = null;

		if ($excluded !== null) {
			return $excluded;
		}

		$regex = \Celeris\Config::combinePatterns(Settings::get()['optimize_excluded_paths']);
		if ($regex === '') {
			return $excluded = false;
		}

		// Chemin relatif à la racine du site, comme pour les exclusions du cache.
		$path = (string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/', PHP_URL_PATH);
		$base = untrailingslashit(\Celeris\Config::homePath());
		if ($base !== '' && str_starts_with($path, $base)) {
			$path = substr($path, strlen($base));
		}

		// Erreur de l'expression : par prudence, pas d'optimisation.
		return $excluded = preg_match($regex, $path === '' ? '/' : $path) !== 0;
	}

	/**
	 * Page personnelle : page qui demande à ne pas être mise en cache.
	 *
	 * Panier, commande, compte client, espace membre, réservation… Les
	 * boutiques et les extensions d'adhésion le signalent toutes de la même
	 * façon : constante DONOTCACHEPAGE, ou en-tête Cache-Control « private »
	 * envoyé par nocache_headers() (l'en-tête d'une session PHP vide, sans
	 * « private », n'en est pas un). Ces pages ne sont jamais en cache, leurs
	 * scripts ne sont ni différés ni retardés : paiement, champs de carte et
	 * redirections automatiques fonctionnent du premier coup. L'en-tête n'est
	 * lu que pour un visiteur anonyme (WordPress peut l'envoyer aux
	 * utilisateurs connectés sur toutes les pages).
	 */
	public static function isPersonalPage(): bool
	{
		if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
			return true;
		}

		if (is_user_logged_in()) {
			return false;
		}

		foreach (headers_list() as $header) {
			if (stripos($header, 'cache-control:') === 0 && (stripos($header, 'private') !== false || \Celeris\Engine\PageCache::isNoCacheHeader(trim(substr($header, 14))))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Scripts de la page à différer ou retarder : jamais sur une page
	 * personnelle, puis filtre celeris_scripts_optimize_page.
	 */
	public static function optimizesScripts(): bool
	{
		if (self::isPersonalPage()) {
			return false;
		}

		/**
		 * Permet de ne pas optimiser les scripts sur certaines pages.
		 *
		 * @param bool $enabled
		 */
		return (bool) apply_filters('celeris_scripts_optimize_page', true);
	}

	/**
	 * La requête concerne une page publique HTML à optimiser.
	 */
	public static function isFrontRequest(): bool
	{
		if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
			return false;
		}

		if (is_feed() || is_embed() || is_robots() || is_trackback() || is_customize_preview()) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification -- simple affichage, réservé aux administrateurs.
		if (isset($_GET[self::BYPASS_PARAM]) && current_user_can('manage_options')) {
			return false;
		}

		// Pages exclues des optimisations (règles avancées) : ex. pages qui envoient un formulaire automatiquement.
		if (self::isExcludedPath()) {
			return false;
		}

		/**
		 * Permet de désactiver les optimisations sur une page.
		 *
		 * @param bool $optimize
		 */
		return (bool) apply_filters('celeris_optimize_page', true);
	}
}
