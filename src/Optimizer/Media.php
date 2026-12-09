<?php
/**
 * Optimisation des images et des iframes.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Vitals\LcpPriority;

defined('ABSPATH') || exit;

/**
 * Chargement différé natif (loading="lazy") et dimensions manquantes.
 *
 * Utilise WP_HTML_Tag_Processor : les attributs sont modifiés sans risque
 * d'abîmer le HTML, et le contenu des scripts est ignoré.
 */
final class Media
{
	/** Classes et attributs par lesquels un thème ou un plugin demande de ne pas différer. */
	private const SKIP_CLASSES = ['no-lazy', 'skip-lazy', 'nolazy'];

	/** Repère temporaire placé à la fin du premier écran (retiré avant l'envoi). */
	private const FOLD_MARKER = '<celeris-fold></celeris-fold>';

	/** Nom de la balise du repère, tel que le renvoie WP_HTML_Tag_Processor. */
	private const FOLD_TAG = 'CELERIS-FOLD';

	/**
	 * Place le repère de fin du premier écran, ou renvoie null si cette limite
	 * n'est pas sûre. Elle ne l'est que si le premier écran se termine sur un
	 * sous-titre <h2> et contient l'élément principal de la page (image ou image
	 * de fond) : sinon l'image principale pourrait se trouver plus bas, et seul
	 * le nombre d'images chargées immédiatement s'applique, comme avant.
	 *
	 * Sans cette limite, une page dont la bannière est une image de fond
	 * chargeait immédiatement les premières images du contenu, pourtant hors de
	 * l'écran (téléchargées avant même que le visiteur ne défile).
	 */
	private static function markFold(string $html): ?string
	{
		/**
		 * Permet de désactiver la limite du premier écran pour le chargement différé.
		 *
		 * @param bool $enabled
		 */
		if (!apply_filters('celeris_lazyload_fold', true)) {
			return null;
		}

		$screen = LcpGuess::firstScreen($html);
		if ($screen === null) {
			return null;
		}

		$end = $screen[0] + strlen($screen[1]);
		if (strncasecmp(substr($html, $end, 3), '<h2', 3) !== 0 || !LcpGuess::hasCandidate($screen[1], $html)) {
			return null;
		}

		// Repère déjà présent (page déjà traitée, contenu copié) : on ne prend aucun risque.
		if (str_contains($html, self::FOLD_MARKER)) {
			return null;
		}

		return substr_replace($html, self::FOLD_MARKER, $end, 0);
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function process(string $html, array $settings): string
	{
		$lazyImages  = (bool) $settings['lazyload_images'];
		$lazyFrames  = (bool) $settings['lazyload_iframes'];
		$dimensions  = (bool) $settings['image_dimensions'];
		$skip        = (int) $settings['lazyload_skip'];
		$exclusions  = (array) $settings['lazyload_exclusions'];
		// Images LCP mesurées chez les visiteurs (Core Web Vitals) : chargées en priorité.
		$lcp         = LcpPriority::sources();

		// Sans mesures pour cette page : image principale devinée dans le premier écran.
		$demote = [];
		if ($lcp === [] && !empty($settings['lcp_priority'])) {
			$guess  = LcpGuess::guess($html);
			$source = $guess !== null ? LcpGuess::source($guess['url']) : null;
			if ($source !== null) {
				$lcp    = [$source];
				$demote = $guess['demote'];
			}
		}

		if (!$lazyImages && !$lazyFrames && !$dimensions && $lcp === [] && $demote === []) {
			return $html;
		}

		// Limite du premier écran : les images placées après sont toujours différées,
		// même si le nombre d'images chargées immédiatement n'est pas atteint.
		$folded = $lazyImages && $skip > 0 ? self::markFold($html) : null;
		if ($folded !== null) {
			$html = $folded;
		}

		$processor   = new \WP_HTML_Tag_Processor($html);
		$images      = 0;
		$prioritized = [];
		$inNoscript  = false;
		$pastFold    = false;

		while ($processor->next_tag(['tag_closers' => 'visit'])) {
			$tag = $processor->get_tag();

			if ($tag === self::FOLD_TAG) {
				$pastFold = true;
				continue;
			}

			// Les images de <noscript> sont des copies de secours : on n'y touche pas.
			if ($tag === 'NOSCRIPT') {
				$inNoscript = !$processor->is_tag_closer();
				continue;
			}

			if ($inNoscript || $processor->is_tag_closer()) {
				continue;
			}

			if ($tag === 'IMG') {
				if ($dimensions) {
					self::addDimensions($processor);
				}

				// Seules les images significatives comptent parmi les premières chargées immédiatement :
				// un logo SVG, une image intégrée ou un pictogramme ne prennent pas la place de la bannière.
				$significant = LcpGuess::isSignificant($processor);
				if ($significant) {
					++$images;
				}

				// Priorité donnée par WordPress à une image placée sous le premier écran : retirée.
				if ($demote !== [] && $processor->get_attribute('fetchpriority') === 'high' && in_array(html_entity_decode((string) $processor->get_attribute('src'), ENT_QUOTES), $demote, true)) {
					$processor->remove_attribute('fetchpriority');
				}

				$lcpSource = $lcp !== [] && count($prioritized) < count($lcp) ? LcpPriority::match($processor, $lcp) : null;
				if ($lcpSource !== null) {
					LcpPriority::prioritize($processor);
					$prioritized[$lcpSource] = true;
					continue;
				}

				if ($lazyImages && !self::isExcluded($processor, $exclusions)) {
					self::lazyImage($processor, !$pastFold && ($significant ? $images <= $skip : $images < $skip));
				}
			} elseif ($tag === 'IFRAME' && $lazyFrames && !self::isExcluded($processor, $exclusions)) {
				if ($processor->get_attribute('loading') === null && $processor->get_attribute('src') !== null) {
					$processor->set_attribute('loading', 'lazy');
				}
			}
		}

		$html = $processor->get_updated_html();

		if ($folded !== null) {
			// Le repère est retiré partout, y compris s'il est tombé dans un script ou un commentaire.
			$html = str_replace(self::FOLD_MARKER, '', $html);
		}

		// Images LCP sans balise <img> (images de fond) : préchargées depuis le <head>.
		return LcpPriority::preloadBackgrounds($html, array_values(array_diff($lcp, array_keys($prioritized))));
	}

	/**
	 * Différé pour les images suivantes, chargement immédiat pour les
	 * premières (visibles sans défiler : logo, bannière).
	 */
	private static function lazyImage(\WP_HTML_Tag_Processor $processor, bool $aboveTheFold): void
	{
		$loading = $processor->get_attribute('loading');

		if ($aboveTheFold) {
			// Une image visible d'emblée ne doit pas être différée, même si le thème l'a demandé.
			if (is_string($loading) && strtolower($loading) === 'lazy') {
				$processor->remove_attribute('loading');
			}
			return;
		}

		if ($loading !== null || $processor->get_attribute('fetchpriority') === 'high') {
			return;
		}

		$processor->set_attribute('loading', 'lazy');

		if ($processor->get_attribute('decoding') === null) {
			$processor->set_attribute('decoding', 'async');
		}
	}

	/**
	 * Image ou iframe exclue du chargement différé.
	 *
	 * @param list<string> $exclusions Mots-clés recherchés dans src, srcset, class et id.
	 */
	private static function isExcluded(\WP_HTML_Tag_Processor $processor, array $exclusions): bool
	{
		if ($processor->get_attribute('data-no-lazy') !== null || $processor->get_attribute('data-skip-lazy') !== null) {
			return true;
		}

		foreach (self::SKIP_CLASSES as $class) {
			if ($processor->has_class($class)) {
				return true;
			}
		}

		if ($exclusions === []) {
			return false;
		}

		$haystack = '';
		foreach (['src', 'srcset', 'data-src', 'class', 'id'] as $attribute) {
			$value = $processor->get_attribute($attribute);
			if (is_string($value)) {
				$haystack .= ' ' . $value;
			}
		}

		foreach ($exclusions as $keyword) {
			if ($keyword !== '' && stripos($haystack, $keyword) !== false) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Ajoute width et height aux images locales qui n'en ont pas, pour que
	 * le navigateur réserve la place et que la page ne « saute » pas.
	 */
	private static function addDimensions(\WP_HTML_Tag_Processor $processor): void
	{
		if ($processor->get_attribute('width') !== null || $processor->get_attribute('height') !== null) {
			return;
		}

		$src = $processor->get_attribute('src');
		if (!is_string($src) || $src === '' || str_starts_with($src, 'data:')) {
			return;
		}

		$size = self::imageSize($src);
		if ($size !== null) {
			$processor->set_attribute('width', (string) $size[0]);
			$processor->set_attribute('height', (string) $size[1]);
		}
	}

	/**
	 * Dimensions d'une image locale, ou null.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private static function imageSize(string $src): ?array
	{
		static $memo = [];

		if (array_key_exists($src, $memo)) {
			return $memo[$src];
		}

		$memo[$src] = null;

		$path = LocalFile::pathFromUrl($src);
		// Fichiers d'image seulement : jamais un autre fichier du site interrogé d'après une balise <img>.
		if ($path === null || !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif', 'bmp', 'svg'], true)) {
			return null;
		}

		if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg') {
			return $memo[$src] = self::svgSize($path);
		}

		$size = wp_getimagesize($path);
		if (is_array($size) && $size[0] > 0 && $size[1] > 0) {
			$memo[$src] = [(int) $size[0], (int) $size[1]];
		}

		return $memo[$src];
	}

	/**
	 * Dimensions d'un SVG (attributs width / height, sinon viewBox).
	 *
	 * @return array{0: int, 1: int}|null
	 */
	private static function svgSize(string $path): ?array
	{
		$head = file_get_contents($path, false, null, 0, 4096);
		if ($head === false || preg_match('/<svg\b[^>]*>/i', $head, $tag) !== 1) {
			return null;
		}

		$width  = preg_match('/\bwidth=["\']([\d.]+)(px)?["\']/i', $tag[0], $w) === 1 ? (float) $w[1] : 0.0;
		$height = preg_match('/\bheight=["\']([\d.]+)(px)?["\']/i', $tag[0], $h) === 1 ? (float) $h[1] : 0.0;

		if (($width <= 0 || $height <= 0) && preg_match('/\bviewBox=["\'][\d.\-]+[\s,]+[\d.\-]+[\s,]+([\d.]+)[\s,]+([\d.]+)["\']/i', $tag[0], $box) === 1) {
			$width  = (float) $box[1];
			$height = (float) $box[2];
		}

		return $width > 0 && $height > 0 ? [(int) round($width), (int) round($height)] : null;
	}
}
