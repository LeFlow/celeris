<?php
/**
 * Image principale (LCP) devinée, faute de mesures des visiteurs.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

defined('ABSPATH') || exit;

/**
 * Sans mesures Core Web Vitals pour une page, l'image principale est devinée
 * dans le « premier écran » : du début du contenu (<main>) jusqu'au premier
 * sous-titre <h2>. Le premier candidat, dans l'ordre du document, est retenu :
 * - une image <img> significative (ni SVG, ni image intégrée, ni pictogramme) ;
 * - une image de fond déclarée dans un attribut style ;
 * - une image de fond déclarée dans une feuille de style écrite dans la page
 *   (<style>), pour une classe ou un identifiant porté par un élément du
 *   premier écran (constructeurs de pages qui écrivent les réglages de chaque
 *   section dans la page) ;
 * - une image de fond fournie par le filtre celeris_lcp_backgrounds.
 *
 * Rien n'est deviné si la page désigne déjà une ressource prioritaire dans
 * le premier écran (préchargement d'image ou balise <img> avec
 * fetchpriority="high" : le thème ou une extension s'en charge).
 *
 * WordPress donne aussi fetchpriority="high" à la première grande image du
 * contenu, même placée plus bas quand la bannière est une image de fond :
 * cette priorité mal placée est alors retirée (champ « demote »), pour ne
 * pas concurrencer l'image principale.
 */
final class LcpGuess
{
	/** Longueur maximale du premier écran sans sous-titre (caractères de HTML). */
	private const MAX_SCREEN = 40000;

	/** En dessous de cette taille (largeur et hauteur), une image est un pictogramme. */
	private const MIN_SIZE = 100;

	/**
	 * Candidat retenu : type (img ou background), URL telle qu'écrite dans la page,
	 * et images plus bas dans la page dont la priorité doit être retirée ; ou null.
	 *
	 * @return array{type: string, url: string, demote: list<string>}|null
	 */
	public static function guess(string $html): ?array
	{
		$screen = self::firstScreen($html);
		if ($screen === null) {
			return null;
		}

		[$start, $segment] = $screen;
		$end               = $start + strlen($segment);

		// Image déjà préchargée en priorité dans le <head> : on ne contredit pas.
		$head = stripos($html, '</head>');
		if ($head !== false && preg_match('/<link\b[^>]*\bas\s*=\s*["\']?image\b[^>]*>/i', substr($html, 0, $head), $link) === 1 && preg_match('/\bfetchpriority\s*=\s*["\']?high\b/i', $link[0]) === 1) {
			return null;
		}

		// Balises <img> prioritaires : dans le premier écran, on ne contredit pas ; plus bas, la priorité sera retirée.
		$demote = [];
		if (preg_match_all('/<img\b[^>]*\bfetchpriority\s*=\s*["\']?high\b[^>]*>/i', $html, $prioritized, PREG_OFFSET_CAPTURE) > 0) {
			foreach ($prioritized[0] as [$tag, $offset]) {
				if ($offset >= $start && $offset < $end) {
					return null;
				}
				if ($offset >= $end && preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $tag, $src) === 1) {
					$demote[] = html_entity_decode($src[1], ENT_QUOTES);
				}
			}
		}

		$candidates = [];

		$image = self::firstImage($segment);
		if ($image !== null) {
			$candidates[] = ['offset' => $image[0], 'type' => 'img', 'url' => $image[1]];
		}

		$inline = self::firstInlineBackground($segment);
		if ($inline !== null) {
			$candidates[] = ['offset' => $inline[0], 'type' => 'background', 'url' => $inline[1]];
		}

		$styled = self::firstStylesheetBackground($segment, $html);
		if ($styled !== null) {
			$candidates[] = ['offset' => $styled[0], 'type' => 'background', 'url' => $styled[1]];
		}

		/**
		 * Images de fond du premier écran déclarées ailleurs que dans un attribut style
		 * ou un bloc <style> de la page (feuille de style externe d'un thème, par exemple).
		 *
		 * @param list<array{offset: int, url: string}> $backgrounds Position dans $segment et URL.
		 * @param string                                $segment     HTML du premier écran.
		 * @param string                                $html        Page complète.
		 */
		$backgrounds = (array) apply_filters('celeris_lcp_backgrounds', [], $segment, $html);
		foreach ($backgrounds as $background) {
			if (is_array($background) && isset($background['offset'], $background['url']) && is_string($background['url']) && $background['url'] !== '') {
				$candidates[] = ['offset' => (int) $background['offset'], 'type' => 'background', 'url' => $background['url']];
			}
		}

		if ($candidates === []) {
			return null;
		}

		usort($candidates, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);

		return ['type' => $candidates[0]['type'], 'url' => $candidates[0]['url'], 'demote' => $demote];
	}

	/**
	 * Le premier écran contient un élément principal possible : image significative,
	 * image déjà prioritaire (fetchpriority="high") ou image de fond (attribut style,
	 * feuille de style écrite dans la page, ou filtre celeris_lcp_backgrounds).
	 */
	public static function hasCandidate(string $segment, string $html): bool
	{
		if (self::firstImage($segment) !== null || self::firstInlineBackground($segment) !== null || self::firstStylesheetBackground($segment, $html) !== null) {
			return true;
		}

		if (preg_match('/<img\b[^>]*\bfetchpriority\s*=\s*["\']?high\b/i', $segment) === 1) {
			return true;
		}

		/** Ce filtre est documenté dans guess(). */
		$backgrounds = (array) apply_filters('celeris_lcp_backgrounds', [], $segment, $html);
		foreach ($backgrounds as $background) {
			if (is_array($background) && !empty($background['url'])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Premier écran : position de départ et HTML.
	 *
	 * @return array{0: int, 1: string}|null
	 */
	public static function firstScreen(string $html): ?array
	{
		$start = null;

		if (preg_match('/<main\b|<[a-z]+\b[^>]*\brole=["\']main["\']/i', $html, $match, PREG_OFFSET_CAPTURE) === 1) {
			$start = (int) $match[0][1];
		} else {
			$header = stripos($html, '</header>');
			$body   = stripos($html, '<body');
			$start  = $header !== false ? $header : ($body !== false ? $body : null);
		}

		if ($start === null) {
			return null;
		}

		$end = stripos($html, '<h2', $start);
		$end = $end === false ? $start + self::MAX_SCREEN : min($end, $start + self::MAX_SCREEN);

		return [$start, substr($html, $start, $end - $start)];
	}

	/**
	 * Première image significative du segment : [position, URL].
	 *
	 * @return array{0: int, 1: string}|null
	 */
	private static function firstImage(string $segment): ?array
	{
		$segment = self::maskInert($segment);

		if (preg_match_all('/<img\b[^>]*>/i', $segment, $tags, PREG_OFFSET_CAPTURE) === 0) {
			return null;
		}

		foreach ($tags[0] as [$tag, $offset]) {
			$processor = new \WP_HTML_Tag_Processor($tag);
			if (!$processor->next_tag('img') || !self::isSignificant($processor)) {
				continue;
			}

			$src = $processor->get_attribute('src');
			if (is_string($src) && $src !== '') {
				return [(int) $offset, $src];
			}
		}

		return null;
	}

	/**
	 * Image qui peut être l'élément principal : ni SVG, ni image intégrée (data:),
	 * ni pictogramme (largeur et hauteur connues et inférieures à 100 px).
	 */
	public static function isSignificant(\WP_HTML_Tag_Processor $processor): bool
	{
		$src = $processor->get_attribute('src');
		if (!is_string($src) || $src === '' || str_starts_with($src, 'data:')) {
			return false;
		}

		$path = (string) wp_parse_url($src, PHP_URL_PATH);
		if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg') {
			return false;
		}

		$width  = (int) $processor->get_attribute('width');
		$height = (int) $processor->get_attribute('height');

		return !($width > 0 && $height > 0 && $width < self::MIN_SIZE && $height < self::MIN_SIZE);
	}

	/**
	 * Première image de fond déclarée dans un attribut style : [position, URL].
	 *
	 * @return array{0: int, 1: string}|null
	 */
	private static function firstInlineBackground(string $segment): ?array
	{
		$segment = self::maskInert($segment);
		$pattern = '/<[a-z][a-z0-9-]*\b[^>]*\bstyle\s*=\s*("[^"]*"|\'[^\']*\')/i';
		if (preg_match_all($pattern, $segment, $tags, PREG_OFFSET_CAPTURE) === 0) {
			return null;
		}

		foreach ($tags[1] as $index => [$style]) {
			$url = self::backgroundUrl(html_entity_decode($style, ENT_QUOTES));
			if ($url !== null) {
				return [(int) $tags[0][$index][1], $url];
			}
		}

		return null;
	}

	/**
	 * Premier élément du segment dont l'image de fond est déclarée dans une
	 * feuille de style écrite dans la page : [position, URL].
	 *
	 * @return array{0: int, 1: string}|null
	 */
	private static function firstStylesheetBackground(string $segment, string $html): ?array
	{
		$rules = self::stylesheetBackgrounds($html);
		if ($rules === [] || preg_match_all('/<([a-z][a-z0-9-]*)\b[^>]*\b(?:class|id)\s*=[^>]*>/i', $segment, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
			return null;
		}

		foreach ($tags as $tag) {
			$processor = new \WP_HTML_Tag_Processor($tag[0][0]);
			if (!$processor->next_tag()) {
				continue;
			}

			$name    = strtolower($tag[1][0]);
			$id      = (string) $processor->get_attribute('id');
			$classes = preg_split('/\s+/', trim((string) $processor->get_attribute('class'))) ?: [];

			foreach ($rules as $rule) {
				if (($rule['tag'] === '' || $rule['tag'] === $name)
					&& ($rule['id'] === '' || $rule['id'] === $id)
					&& array_diff($rule['classes'], $classes) === []) {
					return [(int) $tag[0][1], $rule['url']];
				}
			}
		}

		return null;
	}

	/**
	 * Images de fond des feuilles de style écrites dans la page.
	 *
	 * Prudence : seules les règles valables pour tous les écrans sont lues
	 * (hors @media, @supports…), dans les blocs <style> du site (pas ceux
	 * produits par Celeris, pour un résultat identique quels que soient les
	 * réglages CSS) ; seul le dernier élément de chaque sélecteur est comparé,
	 * et seulement s'il ne contient que des classes, un identifiant et
	 * éventuellement un nom de balise (pas de :hover, ::before, [attribut]…).
	 *
	 * @return list<array{tag: string, id: string, classes: list<string>, url: string}>
	 */
	private static function stylesheetBackgrounds(string $html): array
	{
		static $cache = ['key' => '', 'rules' => []];

		$key = md5($html);
		if ($cache['key'] === $key) {
			return $cache['rules'];
		}

		$rules = [];
		if (stripos($html, 'url(') !== false && preg_match_all('#<style\b([^>]*)>(.*?)</style>#is', $html, $blocks, PREG_SET_ORDER) > 0) {
			foreach ($blocks as [, $attributes, $css]) {
				// Styles générés par Celeris (id « celeris-… » : fonds différés, rendu différé…) : ignorés.
				// Les feuilles du site qu'il a seulement placées dans la page (data-celeris-inline,
				// CSS réduit data-celeris-used) contiennent les règles du site : elles sont lues.
				if (stripos($css, 'url(') === false || preg_match('/\bid\s*=\s*["\']?celeris-/i', $attributes) === 1) {
					continue;
				}
				if (preg_match('/\bmedia\s*=\s*["\']?([^"\'>]*)/i', $attributes, $media) === 1 && !in_array(strtolower(trim($media[1])), ['', 'all', 'screen'], true)) {
					continue;
				}

				array_push($rules, ...self::parseBackgroundRules((string) preg_replace('#/\*.*?\*/#s', '', $css)));
			}
		}

		$cache = ['key' => $key, 'rules' => $rules];

		return $rules;
	}

	/**
	 * Règles de premier niveau avec une image de fond, d'une feuille de style.
	 *
	 * @return list<array{tag: string, id: string, classes: list<string>, url: string}>
	 */
	private static function parseBackgroundRules(string $css): array
	{
		$rules  = [];
		$length = strlen($css);
		$offset = 0;

		while ($offset < $length) {
			$open = strpos($css, '{', $offset);
			if ($open === false) {
				break;
			}

			// Fin du bloc, blocs imbriqués compris.
			$depth = 1;
			$end   = $open + 1;
			while ($depth > 0 && $end < $length) {
				$end += strcspn($css, '{}', $end);
				if ($end >= $length) {
					break;
				}
				$depth += $css[$end] === '{' ? 1 : -1;
				++$end;
			}

			$prelude = trim(substr($css, $offset, $open - $offset));
			$body    = substr($css, $open + 1, max(0, $end - $open - 2));
			$offset  = $end;

			if ($prelude === '' || $prelude[0] === '@' || str_contains($body, '{')) {
				continue;
			}

			$url = self::backgroundUrl($body);
			if ($url === null) {
				continue;
			}

			foreach (explode(',', $prelude) as $selector) {
				$parts = preg_split('/\s*[>+~]\s*|\s+/', trim($selector)) ?: [];
				$last  = (string) end($parts);
				if (preg_match('/^([a-z][a-z0-9-]*)?((?:[.#][a-z0-9_-]+)+)$/i', $last, $match) !== 1) {
					continue;
				}

				preg_match_all('/([.#])([a-z0-9_-]+)/i', $match[2], $names, PREG_SET_ORDER);
				$rule = ['tag' => strtolower($match[1]), 'id' => '', 'classes' => [], 'url' => $url];
				foreach ($names as [, $kind, $name]) {
					if ($kind === '#') {
						$rule['id'] = $name;
					} else {
						$rule['classes'][] = $name;
					}
				}
				$rules[] = $rule;
			}
		}

		return $rules;
	}

	/**
	 * URL de l'image de fond d'une déclaration CSS (background ou background-image), ou null.
	 */
	public static function backgroundUrl(string $css): ?string
	{
		if (preg_match('/background(?:-image)?\s*:[^;}]*?url\(\s*(["\']?)([^"\')]+)\1\s*\)/i', $css, $match) !== 1) {
			return null;
		}

		$url = trim($match[2]);

		return $url === '' || str_starts_with($url, 'data:') ? null : $url;
	}

	/**
	 * Remplace par des espaces (positions conservées) le contenu qui n'est jamais
	 * affiché comme balises : commentaires, <textarea>, <noscript>, <script>,
	 * <template>, <title>. Une balise <img> écrite dans une zone de texte ou un
	 * commentaire n'est pas une image de la page et ne doit pas être préchargée.
	 * Un bloc non fermé est masqué jusqu'à la fin du segment (une seule passe).
	 */
	private static function maskInert(string $segment): string
	{
		$masked = preg_replace_callback(
			'#<!--.*?(?:-->|\z)|<(textarea|noscript|script|template|title)\b[^>]*>.*?(?:</\1\s*>|\z)#is',
			static fn(array $match): string => str_repeat(' ', strlen($match[0])),
			$segment
		);

		// Échec PCRE : rien n'est deviné plutôt qu'une balise inerte prise pour une image.
		return is_string($masked) ? $masked : '';
	}

	/**
	 * Forme utilisée par LcpPriority : chemin pour une image du site, //domaine/chemin sinon.
	 */
	public static function source(string $url): ?string
	{
		$url = html_entity_decode($url, ENT_QUOTES);

		if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
			return $url;
		}

		$parts = wp_parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url);
		if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
			return null;
		}

		$siteHost = (string) wp_parse_url(home_url(), PHP_URL_HOST);

		return strcasecmp((string) $parts['host'], $siteHost) === 0 ? (string) $parts['path'] : '//' . $parts['host'] . $parts['path'];
	}
}
