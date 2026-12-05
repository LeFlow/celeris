<?php
/**
 * Compatibilité Complianz (consentement aux cookies).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * La bannière de consentement doit s'afficher dès l'arrivée du visiteur
 * (RGPD) :
 *
 * - ses scripts ne sont jamais retardés ;
 * - son script passe en tête des scripts différés. Complianz l'ajoute en bas
 *   de page, après ceux du thème : la bannière, souvent le plus grand bloc
 *   du premier écran sur mobile (élément LCP), attendait qu'ils soient tous
 *   exécutés. Les scripts différés s'exécutent dans l'ordre du document : la
 *   balise est déplacée dans le HTML final de la page, juste après jQuery si
 *   jQuery est différé (Complianz le teste au démarrage et réactive, après
 *   consentement, des scripts qui peuvent en dépendre), sinon avant le
 *   premier script différé. Le déplacement se fait sur la page complète :
 *   il ne dépend ni du thème ni du moment où chaque script est imprimé. Le
 *   script reste en « defer » (il a besoin du code HTML de la bannière) ;
 * - sa feuille de style n'est jamais intégrée dans la page : Complianz la
 *   cherche par son élément <link> et la chargerait une seconde fois.
 */
final class Complianz implements Integration
{
	/**
	 * Module facultatif : peut être désactivé dans la section Compatibilité,
	 * pour comparer le site avec et sans lui (Registry::isOptional()).
	 */
	public const OPTIONAL = true;

	/** Script de la bannière, précédé de ses réglages (extra, before) et suivi de son code en ligne (after). */
	private const BLOCK = '#(?:<script\b[^>]*\bid=["\']cmplz-cookiebanner-js-(?:extra|before)["\'][^>]*>.*?</script>\s*)*'
		. '(<script\b[^>]*\bid=["\']cmplz-cookiebanner-js["\'][^>]*>)\s*</script>'
		. '(?:\s*<script\b[^>]*\bid=["\']cmplz-cookiebanner-js-after["\'][^>]*>.*?</script>)?#is';

	/** jQuery et son éventuel code en ligne (after). */
	private const JQUERY = '#(<script\b[^>]*\bid=["\']jquery-core-js["\'][^>]*>)\s*</script>'
		. '(?:\s*<script\b[^>]*\bid=["\']jquery-core-js-after["\'][^>]*>.*?</script>)?#is';

	public static function isAvailable(): bool
	{
		return defined('CMPLZ_VERSION');
	}

	public static function label(): string
	{
		return 'Complianz';
	}

	public static function register(): void
	{
		// Bannière de consentement (RGPD) : jamais retardée, même sans les exclusions automatiques de confort.
		add_filter('celeris_delay_js_required_exclusions', [self::class, 'exclusions']);
		add_filter('celeris_css_inline_exclusions', [self::class, 'inlineExclusions']);
		// Bannière construite et modifiée par son script : sa feuille reste entière.
		add_filter('celeris_rucss_exclusions', [self::class, 'inlineExclusions']);
		add_filter('celeris_optimized_html', [self::class, 'prioritize']);
	}

	/**
	 * @param list<string> $exclusions
	 * @return list<string>
	 */
	public static function exclusions(array $exclusions): array
	{
		return array_merge($exclusions, ['complianz', 'cmplz']);
	}

	/**
	 * Feuille de la bannière (identifiant cmplz-banner-…-css, fichier uploads/complianz/css/).
	 *
	 * @param list<string> $exclusions
	 * @return list<string>
	 */
	public static function inlineExclusions(array $exclusions): array
	{
		return array_merge($exclusions, ['cmplz-banner', '/complianz/css/']);
	}

	/**
	 * Place le script de la bannière en tête des scripts différés de la page.
	 */
	public static function prioritize(string $html): string
	{
		/**
		 * Permet de laisser le script de la bannière Complianz à sa place d'origine.
		 *
		 * @param bool $prioritize
		 */
		if (!str_contains($html, 'cmplz-cookiebanner-js') || !apply_filters('celeris_complianz_priority', true)) {
			return $html;
		}

		// Dépendances propres à Complianz (TCF, Instagram) : leur ordre est laissé tel quel.
		if (preg_match('#<script\b[^>]*\bid=["\']cmplz-(?:tcf|postscribe)-js["\']#i', $html) === 1) {
			return $html;
		}

		if (preg_match(self::BLOCK, $html, $block, PREG_OFFSET_CAPTURE) !== 1 || !self::isDeferred($block[1][0])) {
			return $html;
		}

		[$code, $start] = $block[0];
		$rest           = substr_replace($html, '', $start, strlen($code));
		$target         = self::target($rest);

		// Déjà en tête (ou aucune place plus tôt) : rien à changer.
		if ($target === null || $target >= $start) {
			return $html;
		}

		return substr_replace($rest, $code, $target, 0);
	}

	/**
	 * Position où insérer le script : juste après jQuery si jQuery est différé,
	 * sinon avant le premier script différé de la page.
	 */
	private static function target(string $html): ?int
	{
		if (preg_match(self::JQUERY, $html, $jquery, PREG_OFFSET_CAPTURE) === 1 && self::isDeferred($jquery[1][0])) {
			return $jquery[0][1] + strlen($jquery[0][0]);
		}

		if (preg_match_all('#<script\b[^>]*>#i', $html, $tags, PREG_OFFSET_CAPTURE) > 0) {
			foreach ($tags[0] as [$tag, $offset]) {
				if (self::isDeferred($tag)) {
					return $offset;
				}
			}
		}

		return null;
	}

	/**
	 * Balise <script> d'un fichier exécuté en « defer » (ni asynchrone, ni module, ni retardé).
	 */
	private static function isDeferred(string $tag): bool
	{
		if (preg_match('#\ssrc\s*=#i', $tag) !== 1 || preg_match('#\sdefer(?:[\s>=/]|$)#i', $tag) !== 1 || preg_match('#\sasync(?:[\s>=/]|$)#i', $tag) === 1) {
			return false;
		}

		// Type absent ou JavaScript classique (un script retardé par Celeris a le type celeris/delay et plus de src).
		if (preg_match('#\stype\s*=\s*["\']?([^"\'\s>]+)#i', $tag, $type) === 1) {
			return in_array(strtolower($type[1]), ['text/javascript', 'application/javascript'], true);
		}

		return true;
	}
}
