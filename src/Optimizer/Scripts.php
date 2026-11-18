<?php
/**
 * Chargement des scripts : différé et retardé.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Deux techniques complémentaires :
 *
 * - Différer (defer) : les scripts se téléchargent sans bloquer l'affichage
 *   et s'exécutent une fois la page analysée. On passe par l'API de
 *   WordPress (stratégie « defer »), qui ne diffère un script que si tous
 *   ceux qui en dépendent peuvent l'être aussi : l'ordre est respecté.
 *
 * - Retarder : les scripts ne sont exécutés qu'à la première interaction
 *   du visiteur. Gain maximal sur les scores de vitesse, mais certains
 *   scripts doivent tourner tout de suite : des exclusions sont prévues.
 */
final class Scripts
{
	/** Poignées de jQuery, exclues du différé sauf demande explicite. */
	private const JQUERY_HANDLES = ['jquery', 'jquery-core', 'jquery-migrate'];

	/** Types de scripts exécutables (les autres — JSON, modèles… — ne sont pas touchés). */
	private const JS_TYPES = ['', 'text/javascript', 'application/javascript', 'text/ecmascript', 'application/ecmascript'];

	/** Attribut par lequel un script demande à ne jamais être retardé. */
	public const NO_DELAY_ATTRIBUTE = 'data-celeris-nodelay';

	public static function register(): void
	{
		// Après tous les enregistrements de scripts du thème et des plugins.
		add_action('wp_enqueue_scripts', [self::class, 'applyDefer'], PHP_INT_MAX);
		// Scripts ajoutés pendant l'affichage (shortcodes, blocs) : avant l'impression du pied de page.
		add_action('wp_print_footer_scripts', [self::class, 'applyDefer'], 1);
	}

	/**
	 * Demande la stratégie « defer » pour les scripts éligibles.
	 */
	public static function applyDefer(): void
	{
		$settings = Settings::get();

		/**
		 * Permet de ne pas différer les scripts sur certaines pages (ex. paiement).
		 *
		 * @param bool $enabled
		 */
		if (empty($settings['defer_js']) || !Optimizer::isFrontRequest() || !apply_filters('celeris_scripts_optimize_page', true)) {
			return;
		}

		$scripts    = wp_scripts();
		$exclusions = (array) $settings['js_exclusions'];

		foreach ($scripts->registered as $handle => $script) {
			// Alias (sans fichier) ou stratégie déjà choisie par l'auteur : on n'y touche pas.
			if (!is_string($script->src) || $script->src === '' || $scripts->get_data($handle, 'strategy')) {
				continue;
			}

			if (!$settings['defer_jquery'] && in_array($handle, self::JQUERY_HANDLES, true)) {
				continue;
			}

			if (self::matches($handle . ' ' . $script->src, $exclusions)) {
				continue;
			}

			$scripts->add_data($handle, 'strategy', 'defer');
		}
	}

	/**
	 * Retarde les scripts de la page jusqu'à la première interaction.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function delay(string $html, array $settings): string
	{
		if (empty($settings['delay_js']) || stripos($html, '<script') === false || !apply_filters('celeris_scripts_optimize_page', true)) {
			return $html;
		}

		$exclusions = array_merge((array) $settings['delay_js_exclusions'], self::automaticDelayExclusions());
		$processor  = new \WP_HTML_Tag_Processor($html);
		$delayed    = 0;

		$nested = 0;

		while ($processor->next_tag(['tag_closers' => 'visit'])) {
			$tag = $processor->get_tag();

			// Scripts d'un <template> (cloné plus tard par un script) ou d'un <svg> : on n'y touche pas.
			if ($tag === 'TEMPLATE' || $tag === 'SVG') {
				$nested += $processor->is_tag_closer() ? -1 : 1;
				$nested  = max(0, $nested);
				continue;
			}

			if ($tag !== 'SCRIPT' || $processor->is_tag_closer() || $nested > 0) {
				continue;
			}

			$type = strtolower(trim((string) $processor->get_attribute('type')));

			if (!in_array($type, self::JS_TYPES, true)) {
				continue; // JSON, module, speculationrules, modèles…
			}

			// nomodule : un navigateur récent ne l'exécute pas et ne signale jamais sa fin, ce qui bloquerait la suite.
			if ($processor->get_attribute(self::NO_DELAY_ATTRIBUTE) !== null || $processor->get_attribute('data-no-delay') !== null || $processor->get_attribute('nomodule') !== null) {
				continue;
			}

			$src  = $processor->get_attribute('src');
			$src  = is_string($src) ? $src : '';
			$id   = (string) $processor->get_attribute('id');
			$code = $src === '' ? $processor->get_modifiable_text() : '';

			if (self::matches($src . ' ' . $id . ' ' . $code, $exclusions)) {
				continue;
			}

			$processor->set_attribute('type', 'celeris/delay');
			if ($type !== '') {
				$processor->set_attribute('data-celeris-type', $type);
			}

			if ($src !== '') {
				$processor->set_attribute('data-celeris-src', $src);
				$processor->remove_attribute('src');
			}

			++$delayed;
		}

		if ($delayed === 0) {
			return $html;
		}

		return self::injectLoader($processor->get_updated_html(), (int) $settings['delay_js_timeout']);
	}

	/**
	 * Exclusions du retardement ajoutées par les modules de compatibilité
	 * (bannière de consentement…).
	 *
	 * @return list<string>
	 */
	public static function automaticDelayExclusions(): array
	{
		/**
		 * Mots-clés des scripts jamais retardés.
		 *
		 * @param list<string> $exclusions
		 */
		return array_values(array_map('strval', (array) apply_filters('celeris_delay_js_exclusions', [])));
	}

	/**
	 * Ajoute le chargeur juste avant </head>.
	 */
	private static function injectLoader(string $html, int $timeout): string
	{
		static $loader = null;

		$loader ??= (string) file_get_contents(CELERIS_CACHE_PATH . 'assets/delay.js');

		$tag = sprintf(
			'<script id="celeris-delay-js" %s data-timeout="%d">%s</script>',
			self::NO_DELAY_ATTRIBUTE,
			$timeout,
			$loader
		);

		$position = stripos($html, '</head>');

		return $position === false ? $tag . $html : substr_replace($html, $tag, $position, 0);
	}

	/**
	 * Le texte contient l'un des mots-clés.
	 *
	 * @param list<string> $keywords
	 */
	private static function matches(string $haystack, array $keywords): bool
	{
		foreach ($keywords as $keyword) {
			if ($keyword !== '' && stripos($haystack, $keyword) !== false) {
				return true;
			}
		}

		return false;
	}
}
