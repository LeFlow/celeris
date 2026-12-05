<?php
/**
 * Compatibilité thème Impreza / Zephyr (UpSolution Core).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * En-têtes, blocs réutilisables, modèles de contenu et grilles du thème
 * s'affichent sur de nombreuses pages : leur modification vide tout le
 * cache, comme celle des options du thème.
 *
 * Vérifié sur Impreza 8.40.1 et UpSolution Core 8.40.1, dans le code du thème
 * (pas seulement sur des pages observées). Zephyr partage UpSolution Core mais
 * n'a pas été vérifié séparément. Chaque règle cite ce qui la justifie dans le
 * thème : une règle qui ne s'y retrouve plus doit être retirée (règles des
 * modules, README).
 *
 * Exclusions du retardement des scripts :
 * - toujours appliquées : les deux scripts qu'UpSolution Core déclare lui-même
 *   indispensables (plugins-support/wp_rocket.php) ;
 * - de confort, désactivables (réglage delay_js_module_exclusions) : tout le
 *   reste, dont le JavaScript du thème, exclu seulement sur les pages qui
 *   contiennent des éléments animés ou des compteurs.
 */
final class Impreza implements Integration
{
	/** Version d'Impreza et d'UpSolution Core sur laquelle ce module a été vérifié. */
	public const VERIFIED_VERSION = '8.40.1';

	/**
	 * Scripts qu'UpSolution Core exclut lui-même du retardement de WP Rocket
	 * (plugins-support/wp_rocket.php) : classe no-touch posée sur <html>
	 * (functions/header.php) et script d'en-tête header.no-cache
	 * (functions/enqueue.php : « needed to be exluded for JS delay execution »).
	 */
	private const REQUIRED_DELAY_EXCLUSIONS = ['us_add_no_touch', 'us-header-no-cache'];

	/**
	 * Éléments affichés incorrectement tant que le JavaScript du thème n'a pas
	 * tourné : [class*="us_animate_"] reste à opacity:0 jusqu'à la classe start
	 * (common/css/base/animation.css) ; un compteur (w-counter) affiche sa valeur
	 * de départ au lieu de sa valeur finale (config/elements/counter.php).
	 */
	private const SCRIPT_DEPENDENT_MARKERS = '/\bclass\s*=\s*["\'][^"\']*(?:\bus_animate_|(?<![\w-])w-counter(?![\w-]))/i';

	/** Types de contenus du thème affichés sur tout le site (register_post_type dans UpSolution Core). */
	private const POST_TYPES = [
		'us_header',
		'us_page_block',
		'us_content_template',
		'us_grid_layout',
	];

	public static function isAvailable(): bool
	{
		return defined('US_CORE_VERSION') || function_exists('us_get_option');
	}

	public static function label(): string
	{
		return 'Impreza / UpSolution Core';
	}

	public static function register(): void
	{
		add_filter('celeris_cache_global_post_types', [self::class, 'globalPostTypes']);
		add_filter('celeris_cache_global_option_prefixes', [self::class, 'globalOptionPrefixes']);
		add_filter('celeris_lcp_backgrounds', [self::class, 'lcpBackgrounds'], 10, 3);
		add_filter('celeris_delay_js_required_exclusions', [self::class, 'requiredDelayExclusions']);
		add_filter('celeris_delay_js_exclusions', [self::class, 'delayExclusions'], 10, 2);
		add_filter('celeris_lazy_render_skip_markers', [self::class, 'lazyRenderMarkers']);
		add_filter('celeris_rucss_safelist', [self::class, 'unusedCssSafelist']);
	}

	/**
	 * Classes ajoutées par les scripts d'Impreza après l'affichage (relevées dans
	 * son code public, hors administration : menus, en-tête collant, animations,
	 * fenêtres, filtres, onglets ; header_ver / header_hor : templates d'en-tête)
	 * et par les bibliothèques qu'il embarque (Magnific Popup, Owl Carousel) :
	 * leurs règles sont gardées lors du retrait du CSS inutilisé.
	 *
	 * @param list<string> $safelist
	 * @return list<string>
	 */
	public static function unusedCssSafelist(array $safelist): array
	{
		return array_merge($safelist, [
			'opened', 'expand', 'notransition', 'hover', 'has_value', 'with_dots', 'us_filter_open', 'scrollable',
			'open_for_mobile', 'not-empty', 'is-updating', 'autoheight', 'wpb_start_animation', 'w-nav-open',
			'us_popup_is_opened', 'us-color-scheme-on', 'togglable', 'sticky_first_section', 'sticky_auto_hide',
			'show_content', 'ripple-out', 'ripple-on', 'overlay-out', 'overlay-on', 'measure',
			'is_sticky', 'ios-touch', 'initialized', 'inited', 'header_ver', 'header_hor',
			'header-show', 'filtering', 'down', 'done', 'disable_effects', 'closing', 'change_process', 'added',
			'check_wrong', 'accordion', 'empty', 'expired',
			'state_*', 'type_*', 'animated_*', 'us_animate*', 'used_by_*', 'w-nav*', 'mfp-*', 'owl-*',
		]);
	}

	/**
	 * Éléments d'Impreza déclenchés à l'arrivée dans l'écran : animations
	 * d'apparition (us_animate_*) et compteurs. Leur section garde un rendu normal.
	 *
	 * @param list<string> $markers
	 * @return list<string>
	 */
	public static function lazyRenderMarkers(array $markers): array
	{
		return array_merge($markers, ['us_animate', 'w-counter']);
	}

	/**
	 * Scripts jamais retardés, même sans les exclusions de confort : ceux
	 * qu'UpSolution Core déclare indispensables, et les réglages d'en-tête écrits
	 * en ligne (us-header-settings) que le script header.no-cache lit
	 * ($us.headerSettings) : sans eux, ce script échouerait.
	 *
	 * @param list<string> $exclusions
	 * @return list<string>
	 */
	public static function requiredDelayExclusions(array $exclusions): array
	{
		return array_merge($exclusions, self::REQUIRED_DELAY_EXCLUSIONS, ['us-header-settings']);
	}

	/**
	 * Exclusions de confort (désactivables).
	 *
	 * Toujours : classe du sélecteur de couleurs (us_color_scheme_switch_class,
	 * functions/header.php : sans elle, un visiteur qui a choisi l'autre jeu de
	 * couleurs verrait d'abord le mauvais) et Google Maps (exclu aussi par
	 * UpSolution Core pour WP Rocket).
	 *
	 * Seulement si la page contient des éléments animés ou des compteurs
	 * (SCRIPT_DEPENDENT_MARKERS) : le JavaScript du thème, jQuery dont il dépend
	 * et ses réglages écrits en ligne. Retardés, ces éléments resteraient
	 * invisibles ou faux jusqu'au premier geste du visiteur. Sur les autres
	 * pages, ils sont retardés comme le fait UpSolution Core avec WP Rocket.
	 * Les scripts des extensions (formulaires, statistiques…) restent retardés.
	 *
	 * @param list<string> $exclusions
	 * @param string       $html Page traitée ; vide (administration) : toutes les exclusions possibles.
	 * @return list<string>
	 */
	public static function delayExclusions(array $exclusions, string $html = ''): array
	{
		$keywords = ['us_color_scheme_switch_class', 'maps.googleapis.com'];

		if ($html !== '' && preg_match(self::SCRIPT_DEPENDENT_MARKERS, $html) !== 1) {
			return array_merge($exclusions, $keywords);
		}

		$keywords = array_merge($keywords, [
			// jQuery de WordPress (et jQuery Migrate), dont dépend le script du thème.
			'/wp-includes/js/jquery/jquery',
			// Fichier regroupé du thème (réglage « Optimiser la taille des JS et CSS » : uploads/us-assets/).
			'/us-assets/',
			// Réglages globaux du thème écrits en ligne (us-global-settings : $us.canvasOptions…).
			'$us.',
			'$us =',
		]);

		// Dossiers du thème parent et du thème enfant (leur nom varie d'un site à l'autre).
		foreach ([get_template_directory_uri(), get_stylesheet_directory_uri()] as $uri) {
			$path = (string) wp_parse_url($uri, PHP_URL_PATH);
			if ($path !== '') {
				$keywords[] = trailingslashit($path);
			}
		}

		return array_merge($exclusions, array_values(array_unique($keywords)));
	}

	/**
	 * Images de fond des rangées du premier écran : Impreza les déclare dans la
	 * feuille « us-design-options-css » (.us_custom_xxx{background:url(…)}),
	 * pas dans un attribut style.
	 *
	 * Seules les règles valables pour tous les écrans sont lues (hors @media) ;
	 * une rangée masquée sur un format d'écran (hide_on_*) est ignorée.
	 *
	 * @param list<array{offset: int, url: string}> $backgrounds
	 * @return list<array{offset: int, url: string}>
	 */
	public static function lcpBackgrounds(array $backgrounds, string $segment, string $html): array
	{
		if (preg_match('#<style\b[^>]*\bid=["\']us-design-options-css["\'][^>]*>(.*?)</style>#is', $html, $style) !== 1) {
			return $backgrounds;
		}

		// Règles hors @media seulement.
		$css = (string) preg_replace('/@media[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/', '', $style[1]);

		$images = [];
		if (preg_match_all('/\.(us_custom_[a-z0-9]+)\s*\{([^}]*)\}/i', $css, $rules, PREG_SET_ORDER) > 0) {
			foreach ($rules as [, $class, $declarations]) {
				$url = \Celeris\Optimizer\LcpGuess::backgroundUrl($declarations);
				if ($url !== null && !isset($images[$class])) {
					$images[$class] = $url;
				}
			}
		}

		if ($images === [] || preg_match_all('/<[a-z][a-z0-9-]*\b[^>]*\bclass\s*=\s*["\']([^"\']*)["\']/i', $segment, $tags, PREG_OFFSET_CAPTURE) === 0) {
			return $backgrounds;
		}

		foreach ($tags[1] as $index => [$classes]) {
			if (str_contains($classes, 'hide_on_')) {
				continue;
			}

			foreach (preg_split('/\s+/', $classes) ?: [] as $class) {
				if (isset($images[$class])) {
					$backgrounds[] = ['offset' => (int) $tags[0][$index][1], 'url' => $images[$class]];
					return $backgrounds;
				}
			}
		}

		return $backgrounds;
	}

	/**
	 * @param list<string> $types
	 * @return list<string>
	 */
	public static function globalPostTypes(array $types): array
	{
		return array_merge($types, self::POST_TYPES);
	}

	/**
	 * Options du thème (usof_options_<thème>, functions/theme-options.php).
	 *
	 * @param list<string> $prefixes
	 * @return list<string>
	 */
	public static function globalOptionPrefixes(array $prefixes): array
	{
		return array_merge($prefixes, ['usof_options_']);
	}
}
