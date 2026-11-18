<?php
/**
 * Optimisation des images et des iframes.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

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

		if (!$lazyImages && !$lazyFrames && !$dimensions) {
			return $html;
		}

		$processor  = new \WP_HTML_Tag_Processor($html);
		$images     = 0;
		$inNoscript = false;

		while ($processor->next_tag(['tag_closers' => 'visit'])) {
			$tag = $processor->get_tag();

			// Les images de <noscript> sont des copies de secours : on n'y touche pas.
			if ($tag === 'NOSCRIPT') {
				$inNoscript = !$processor->is_tag_closer();
				continue;
			}

			if ($inNoscript || $processor->is_tag_closer()) {
				continue;
			}

			if ($tag === 'IMG') {
				++$images;

				if ($dimensions) {
					self::addDimensions($processor);
				}

				if ($lazyImages && !self::isExcluded($processor, $exclusions)) {
					self::lazyImage($processor, $images <= $skip);
				}
			} elseif ($tag === 'IFRAME' && $lazyFrames && !self::isExcluded($processor, $exclusions)) {
				if ($processor->get_attribute('loading') === null && $processor->get_attribute('src') !== null) {
					$processor->set_attribute('loading', 'lazy');
				}
			}
		}

		return $processor->get_updated_html();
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
		if ($path === null) {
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
