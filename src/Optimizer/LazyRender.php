<?php
/**
 * Rendu différé des sections hors du haut de page.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

defined('ABSPATH') || exit;

/**
 * Les sections de premier niveau du contenu (<section> enfants de <main>),
 * à partir de la quatrième, reçoivent content-visibility: auto : le
 * navigateur ne calcule leur mise en page et leur affichage qu'à
 * l'approche du défilement. Moins de travail au chargement, surtout sur
 * mobile et sur les pages longues.
 *
 * Précautions :
 * - les trois premières sections (haut de page sur ordinateur comme sur
 *   mobile) ne sont jamais concernées ;
 * - une hauteur d'attente est réservée (contain-intrinsic-size: auto 600px,
 *   puis la hauteur réelle mémorisée par le navigateur) : la barre de
 *   défilement ne saute pas ;
 * - les sections collantes (sticky) sont laissées telles quelles ;
 * - les sections qui contiennent des animations au défilement ou des
 *   compteurs sont laissées telles quelles : leur déclenchement dépend de
 *   leur position, calculée par un script (marqueurs : filtre
 *   celeris_lazy_render_skip_markers, complété par les modules de compatibilité) ;
 * - le contenu reste lisible par les lecteurs d'écran et la recherche
 *   dans la page (propriété « auto », pas « hidden ») ;
 * - positions recalculées : beaucoup de scripts d'animation au défilement
 *   (compteurs, apparitions) mémorisent au chargement la position des
 *   éléments, faussée par les hauteurs d'attente des sections au-dessus ;
 *   le déclenchement arrive alors trop tard (élément vide tant qu'on ne
 *   l'a pas dépassé). Quand une section différée est dessinée et que sa
 *   hauteur change, un événement « resize » est envoyé à la fenêtre (une
 *   fois les changements terminés, et seulement après un défilement d'au
 *   moins un écran, jamais pendant le chargement) : ces scripts
 *   recalculent leurs positions, comme après un redimensionnement.
 */
final class LazyRender
{
	/** Sections du haut de page jamais concernées. */
	private const SKIP = 3;

	/**
	 * Marqueurs par défaut des éléments animés au défilement ou des compteurs :
	 * mots courants des noms de classes et d'attributs de ces effets (animation,
	 * compteur, apparition, parallaxe, effets « fade », « zoom-in »,
	 * « slide-in », « flip-»), sans nom de thème, d'extension ni de
	 * bibliothèque. Une section qui en contient un est laissée telle quelle :
	 * une détection en trop retire seulement le gain de cette section.
	 */
	private const DEFAULT_SKIP_MARKERS = ['animat', 'counter', 'data-scroll', 'reveal', 'parallax', 'fade', 'zoom-in', 'slide-in', 'flip-'];

	/** Attribut posé sur les sections concernées. */
	private const ATTRIBUTE = 'data-celeris-render';

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function process(string $html, array $settings): string
	{
		if (empty($settings['lazy_render']) || stripos($html, '<main') === false || stripos($html, '<section') === false) {
			return $html;
		}

		$animated  = self::animatedSections($html);
		$processor = new \WP_HTML_Tag_Processor($html);
		$inMain    = false;
		$depth     = 0;
		$index     = 0;
		$marked    = 0;

		while ($processor->next_tag(['tag_closers' => 'visit'])) {
			$tag = $processor->get_tag();

			if ($tag === 'MAIN') {
				$inMain = !$processor->is_tag_closer();
				continue;
			}

			if (!$inMain || $tag !== 'SECTION') {
				continue;
			}

			if ($processor->is_tag_closer()) {
				$depth = max(0, $depth - 1);
				continue;
			}

			++$depth;
			if ($depth !== 1) {
				continue; // Section imbriquée : seule la section de premier niveau compte.
			}

			++$index;
			if ($index <= self::SKIP || self::isSticky($processor) || !empty($animated[$index])) {
				continue;
			}

			$processor->set_attribute(self::ATTRIBUTE, 'lazy');
			++$marked;
		}

		if ($marked === 0) {
			return $html;
		}

		$html = $processor->get_updated_html();
		$css  = '<style id="celeris-lazy-render">[' . self::ATTRIBUTE . '="lazy"]{content-visibility:auto;contain-intrinsic-size:auto 600px}</style>';
		$head = stripos($html, '</head>');
		if ($head === false) {
			return $html;
		}
		$html = substr_replace($html, $css, $head, 0);

		$body = strripos($html, '</body>');

		return $body === false ? $html : substr_replace($html, self::refreshScript(), $body, 0);
	}

	/**
	 * Envoie « resize » à la fenêtre quand des sections différées ont changé
	 * de hauteur (hauteur d'attente remplacée par la vraie), 150 ms après le
	 * dernier changement.
	 *
	 * Jamais pendant le chargement : seulement une fois que le visiteur a
	 * défilé d'au moins un écran (le haut de page n'est plus visible). Un
	 * script de thème qui recalcule son en-tête ou sa bannière au
	 * redimensionnement pourrait sinon la faire bouger sous les yeux du
	 * visiteur (décalage de mise en page, CLS). Les changements survenus
	 * avant sont pris en compte à ce moment-là, en un seul envoi. La première
	 * mesure de chaque section (à l'observation) ne compte pas. Jamais
	 * retardé ni différé.
	 */
	private static function refreshScript(): string
	{
		return '<script id="celeris-lazy-render-refresh" ' . Scripts::NO_DELAY_ATTRIBUTE . '>'
			. '(function(){if(!("ResizeObserver" in window))return;'
			. 'var w=window,h=new WeakMap(),t=0,go=0,due=0;'
			. 'function send(){due=0;clearTimeout(t);t=setTimeout(function(){w.dispatchEvent(new Event("resize"))},150)}'
			. 'var ro=new ResizeObserver(function(l){l.forEach(function(e){var n=Math.round(e.contentRect.height),p=h.get(e.target);h.set(e.target,n);if(p!==undefined&&p!==n)due=1});if(due&&go)send()});'
			. 'w.addEventListener("scroll",function f(){if(w.scrollY>w.innerHeight){go=1;w.removeEventListener("scroll",f);if(due)send()}},{passive:true});'
			. 'Array.prototype.forEach.call(document.querySelectorAll("[' . self::ATTRIBUTE . '=\"lazy\"]"),function(s){ro.observe(s)})})();'
			. '</script>';
	}

	/**
	 * Sections de premier niveau de <main> (numérotées à partir de 1) qui
	 * contiennent un marqueur d'animation au défilement ou de compteur.
	 *
	 * @return array<int, true>
	 */
	private static function animatedSections(string $html): array
	{
		/**
		 * Marqueurs (texte recherché dans le HTML d'une section) des éléments dont
		 * le déclenchement dépend de la position au défilement.
		 *
		 * @param list<string> $markers
		 */
		$markers = array_values(array_filter(array_map('strval', (array) apply_filters('celeris_lazy_render_skip_markers', self::DEFAULT_SKIP_MARKERS))));

		$start = stripos($html, '<main');
		$end   = $start === false ? false : stripos($html, '</main>', $start);
		if ($markers === [] || $start === false || $end === false) {
			return [];
		}

		$main = substr($html, $start, $end - $start);
		if (preg_match_all('#<(/?)section\b#i', $main, $tags, PREG_OFFSET_CAPTURE) === 0) {
			return [];
		}

		$result = [];
		$depth  = 0;
		$index  = 0;
		$open   = 0;

		foreach ($tags[1] as $i => [$slash]) {
			$offset = (int) $tags[0][$i][1];

			if ($slash === '') {
				if (++$depth === 1) {
					++$index;
					$open = $offset;
				}
				continue;
			}

			if ($depth > 0 && --$depth === 0) {
				$content = substr($main, $open, $offset - $open);
				foreach ($markers as $marker) {
					if ($marker !== '' && stripos($content, $marker) !== false) {
						$result[$index] = true;
						break;
					}
				}
			}
		}

		return $result;
	}

	/**
	 * Section collante : sa position dépend de son affichage permanent.
	 */
	private static function isSticky(\WP_HTML_Tag_Processor $processor): bool
	{
		$class = (string) $processor->get_attribute('class');
		$style = (string) $processor->get_attribute('style');

		return stripos($class, 'sticky') !== false || stripos($style, 'sticky') !== false;
	}
}
