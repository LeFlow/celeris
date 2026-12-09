<?php
/**
 * Chargement différé des images de fond.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Vitals\LcpPriority;

defined('ABSPATH') || exit;

/**
 * Les images de fond déclarées dans l'attribut style d'un élément placé
 * après le premier écran (constructeurs de pages, rangées, bandeaux) sont
 * téléchargées seulement à l'approche de l'écran.
 *
 * Fonctionnement, sans modifier l'attribut style :
 * - l'élément reçoit l'attribut data-celeris-bg ;
 * - une règle `.celeris-bg [data-celeris-bg]{background-image:none!important}`
 *   empêche le téléchargement ; la classe celeris-bg est posée sur <html> par
 *   une ligne de script dans le <head> : sans JavaScript, la règle ne
 *   s'applique pas et les fonds s'affichent normalement ;
 * - en bas de page, un IntersectionObserver (marge de 300 px) retire
 *   l'attribut quand l'élément approche de l'écran. Les éléments ajoutés
 *   ensuite (copies faites par un carrousel) sont suivis aussi. Navigateur
 *   sans IntersectionObserver ou impression : tous les fonds sont rétablis.
 *
 * Jamais concernés : le premier écran (même découpage que la recherche de
 * l'image principale), l'image LCP mesurée chez les visiteurs, les
 * déclarations !important, les éléments exclus du chargement différé
 * (data-no-lazy, no-lazy, mots-clés), le contenu de <noscript> et <template>.
 */
final class Backgrounds
{
	/** Attribut posé sur les éléments dont le fond est différé. */
	public const ATTRIBUTE = 'data-celeris-bg';

	/** Classes par lesquelles un thème ou un plugin demande de ne pas différer. */
	private const SKIP_CLASSES = ['no-lazy', 'skip-lazy', 'nolazy'];

	/** Éléments dont le contenu brut ne doit pas être coupé. */
	private const RAW_TAGS = ['script', 'style', 'template', 'textarea', 'noscript', 'title'];

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function process(string $html, array $settings): string
	{
		if (empty($settings['lazyload_backgrounds']) || stripos($html, 'url(') === false) {
			return $html;
		}

		$screen = LcpGuess::firstScreen($html);
		$body   = strripos($html, '</body>');
		if ($screen === null || $body === false) {
			return $html;
		}

		$cut = $screen[0] + strlen($screen[1]);
		if ($cut >= $body || self::insideRawText($html, $cut) || !self::cleanCut($html, $cut)) {
			return $html;
		}

		$tail   = substr($html, $cut, $body - $cut);
		$marked = 0;
		$tail   = self::mark($tail, (array) $settings['lazyload_exclusions'], LcpPriority::sources(), $marked);

		if ($marked === 0) {
			return $html;
		}

		$html = substr($html, 0, $cut) . $tail . substr($html, $body);

		return self::injectAssets($html);
	}

	/**
	 * Marque les éléments du fragment dont le fond peut être différé.
	 *
	 * @param list<string> $exclusions Mots-clés recherchés dans style, class et id.
	 * @param list<string> $lcp        Images LCP mesurées (jamais différées).
	 */
	private static function mark(string $fragment, array $exclusions, array $lcp, int &$marked): string
	{
		$processor = new \WP_HTML_Tag_Processor($fragment);
		$nested    = 0;

		while ($processor->next_tag(['tag_closers' => 'visit'])) {
			$tag = $processor->get_tag();

			// Copies de secours et modèles clonés par un script : laissés tels quels.
			if ($tag === 'NOSCRIPT' || $tag === 'TEMPLATE') {
				$nested = max(0, $nested + ($processor->is_tag_closer() ? -1 : 1));
				continue;
			}

			if ($nested > 0 || $processor->is_tag_closer()) {
				continue;
			}

			$style = $processor->get_attribute('style');
			if (!is_string($style) || stripos($style, 'url(') === false) {
				continue;
			}

			$url = self::lazyBackground($style);
			if ($url === null || self::isExcluded($processor, $style, $exclusions) || self::isLcp($url, $lcp)) {
				continue;
			}

			$processor->set_attribute(self::ATTRIBUTE, '');
			++$marked;
		}

		return $processor->get_updated_html();
	}

	/**
	 * URL de l'image de fond d'un attribut style, si elle peut être différée.
	 */
	private static function lazyBackground(string $style): ?string
	{
		// La règle de masquage ne l'emporte pas sur une déclaration !important.
		if (preg_match('/background(?:-image)?\s*:[^;]*!\s*important/i', $style) === 1) {
			return null;
		}

		// Variables et image-set : valeur calculée hors de portée d'une lecture simple.
		if (preg_match('/background(?:-image)?\s*:[^;]*(?:var\(|image-set\()/i', $style) === 1) {
			return null;
		}

		return LcpGuess::backgroundUrl($style);
	}

	/**
	 * Élément exclu du chargement différé.
	 *
	 * @param list<string> $exclusions
	 */
	private static function isExcluded(\WP_HTML_Tag_Processor $processor, string $style, array $exclusions): bool
	{
		if ($processor->get_attribute('data-no-lazy') !== null || $processor->get_attribute('data-skip-lazy') !== null) {
			return true;
		}

		foreach (self::SKIP_CLASSES as $class) {
			if ($processor->has_class($class)) {
				return true;
			}
		}

		$haystack = $style . ' ' . (string) $processor->get_attribute('class') . ' ' . (string) $processor->get_attribute('id');
		foreach ($exclusions as $keyword) {
			if ($keyword !== '' && stripos($haystack, $keyword) !== false) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Image LCP mesurée chez les visiteurs.
	 *
	 * @param list<string> $lcp
	 */
	private static function isLcp(string $url, array $lcp): bool
	{
		$source = LcpGuess::source($url);

		return $source !== null && in_array($source, $lcp, true);
	}

	/**
	 * La page peut être coupée à cette position sans changer la lecture de la suite.
	 */
	private static function cleanCut(string $html, int $position): bool
	{
		// Le début de la page, lu par le processeur HTML de WordPress, s'arrête entre deux
		// éléments : jamais au milieu d'une balise, d'une valeur d'attribut (« <h2 » écrit dans
		// un attribut) ou d'un commentaire. Sinon, marquer la suite à part pourrait transformer
		// du texte en balise et rendre actifs des attributs qui ne l'étaient pas.
		if (!method_exists(\WP_HTML_Tag_Processor::class, 'paused_at_incomplete_token')) {
			return false;
		}

		$processor = new \WP_HTML_Tag_Processor(substr($html, 0, $position));
		while ($processor->next_token()) {
			// Lecture jusqu'à la fin du début de la page.
		}

		return !$processor->paused_at_incomplete_token();
	}

	/**
	 * La position tombe à l'intérieur d'un élément à contenu brut (script, style…) :
	 * le découpage y serait dangereux.
	 */
	private static function insideRawText(string $html, int $position): bool
	{
		$before = substr($html, 0, $position);

		foreach (self::RAW_TAGS as $tag) {
			$open = strripos($before, '<' . $tag);
			if ($open === false) {
				continue;
			}

			$close = strripos($before, '</' . $tag);
			if ($close === false || $close < $open) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Règle de masquage et classe dans le <head>, observateur en bas de page.
	 */
	private static function injectAssets(string $html): string
	{
		$attribute = self::ATTRIBUTE;
		$head      = '<script id="celeris-lazy-bg-flag" ' . Scripts::NO_DELAY_ATTRIBUTE . '>document.documentElement.classList.add("celeris-bg")</script>'
			. '<style id="celeris-lazy-bg">.celeris-bg [' . $attribute . ']{background-image:none!important}</style>';

		$footer = '<script id="celeris-lazy-bg" ' . Scripts::NO_DELAY_ATTRIBUTE . '>'
			. '(function(){var a="' . $attribute . '",s="["+a+"]",d=document,io=null;'
			. 'function show(e){e.removeAttribute(a);if(io)io.unobserve(e)}'
			. 'function all(){Array.prototype.forEach.call(d.querySelectorAll(s),show)}'
			. 'if(!("IntersectionObserver" in window)){all();return}'
			. 'io=new IntersectionObserver(function(l){l.forEach(function(x){if(x.isIntersecting)show(x.target)})},{rootMargin:"300px"});'
			. 'function watch(r){if(r.matches&&r.matches(s))io.observe(r);if(r.querySelectorAll)Array.prototype.forEach.call(r.querySelectorAll(s),function(e){io.observe(e)})}'
			. 'watch(d.documentElement);'
			. 'if("MutationObserver" in window)new MutationObserver(function(m){m.forEach(function(r){Array.prototype.forEach.call(r.addedNodes,function(n){if(n.nodeType===1)watch(n)})})}).observe(d.documentElement,{childList:true,subtree:true});'
			. 'addEventListener("beforeprint",all)})();'
			. '</script>';

		$position = stripos($html, '</head>');
		if ($position === false) {
			return $html;
		}
		$html = substr_replace($html, $head, $position, 0);

		$position = strripos($html, '</body>');

		return $position === false ? $html : substr_replace($html, $footer, $position, 0);
	}
}
