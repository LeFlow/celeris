<?php
/**
 * Optimisation du HTML des pages publiques.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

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

	public static function register(): void
	{
		add_action('template_redirect', [self::class, 'start'], PHP_INT_MAX);

		Fonts::register();
		GoogleFonts::register();
		Scripts::register();
		Emojis::register();
	}

	/**
	 * Ouvre le tampon de sortie si la page doit être optimisée.
	 */
	public static function start(): void
	{
		if (self::isFrontRequest()) {
			ob_start([self::class, 'process']);
		}
	}

	/**
	 * Gestionnaire du tampon : optimise la page complète.
	 */
	public static function process(string $buffer, int $phase): string
	{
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
			return self::optimize($html, Settings::get());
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
		$html = GoogleFonts::process($html, $settings);
		$html = Styles::process($html, $settings);
		$html = YouTube::process($html, $settings);
		$html = Scripts::delay($html, $settings);
		$html = Media::process($html, $settings);

		/**
		 * HTML optimisé de la page, avant envoi et mise en cache.
		 *
		 * @param string $html
		 */
		$html = (string) apply_filters('celeris_optimized_html', $html);

		// Garde-fou : une étape qui aurait échoué (expression régulière, filtre) ne doit
		// jamais produire une page vide ou tronquée, qui serait ensuite mise en cache.
		if (strlen($html) < strlen($original) / 2 || stripos($html, '</html>') === false) {
			return $original;
		}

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
