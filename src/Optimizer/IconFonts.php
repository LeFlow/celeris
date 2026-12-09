<?php
/**
 * Polices d'icônes invisibles jusqu'à leur arrivée (font-display: block).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

defined('ABSPATH') || exit;

/**
 * Une police d'icônes déclarée en font-display: swap (ou fallback) est
 * affichée avec une police ordinaire tant qu'elle n'est pas arrivée : ses
 * caractères, réservés aux icônes (zone à usage privé d'Unicode), y
 * apparaissent comme des carrés ou des lettres. En font-display: block, le
 * navigateur les garde invisibles le temps du chargement (3 s au plus), puis
 * les affiche directement.
 *
 * Une police est reconnue comme police d'icônes d'après les règles CSS de la
 * page, sans dépendre de son nom :
 * - une règle qui en fait la police principale insère aussi un caractère de
 *   la zone à usage privé (content, ou variable CSS qui en contient un) ;
 * - ou, dans le HTML, un même élément vide porte une classe d'une règle qui
 *   en fait la police principale et une classe d'une règle qui insère un tel
 *   caractère (<i class="icone icone-fleche"></i>) ;
 * - et jamais quand une règle l'applique au texte d'un élément sans classe
 *   (body, h1, p, input…) : c'est alors une police de texte, laissée telle quelle.
 *
 * Feuilles lues : blocs <style> de la page (réécrits sur place) et feuilles
 * locales liées (redéclaration de la police en fin d'en-tête, en
 * font-display: block, avec les mêmes fichiers).
 */
final class IconFonts
{
	/** Valeurs de font-display remplacées par block. */
	private const REPLACED = ['swap', 'fallback'];

	/** Taille maximale d'une feuille locale lue (octets). */
	private const MAX_SHEET = 2097152;

	/** Nombre maximal de feuilles liées lues par page. */
	private const MAX_SHEETS = 20;

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function process(string $html, array $settings): string
	{
		if (empty($settings['icon_fonts_block']) || stripos($html, 'font-display') === false && stripos($html, 'stylesheet') === false) {
			return $html;
		}

		$inline = self::inlineCss($html);
		$sheets = self::localSheets($html);
		$all    = $inline . "\n" . implode("\n", $sheets);

		$candidates = [];
		foreach (self::faces($all) as $face) {
			if (in_array($face['display'], self::REPLACED, true)) {
				$candidates[$face['family']] = true;
			}
		}
		if ($candidates === []) {
			return $html;
		}

		$icons = self::iconFamilies($all, $html, array_keys($candidates));
		if ($icons === []) {
			return $html;
		}

		// Blocs <style> de la page : font-display réécrit sur place.
		$html = (string) preg_replace_callback(
			'#(<style\b[^>]*>)(.*?)(</style>)#is',
			static fn(array $m): string => $m[1] . self::rewriteFaces($m[2], $icons) . $m[3],
			$html
		);

		// Feuilles locales liées : la même police redéclarée en font-display: block, après elles.
		$override = '';
		foreach ($sheets as $url => $css) {
			foreach (self::faces($css) as $face) {
				if (isset($icons[$face['family']]) && in_array($face['display'], self::REPLACED, true)) {
					$override .= self::blockFace($face['rule'], $url);
				}
			}
		}
		if ($override !== '') {
			$head = stripos($html, '</head>');
			if ($head !== false) {
				$html = substr_replace($html, '<style id="celeris-icon-fonts">' . $override . '</style>', $head, 0);
			}
		}

		return $html;
	}

	/**
	 * Familles reconnues comme polices d'icônes, parmi les candidates.
	 *
	 * @param list<string> $candidates Familles en minuscules.
	 * @return array<string, true>
	 */
	public static function iconFamilies(string $css, string $html, array $candidates): array
	{
		$candidates  = array_fill_keys($candidates, true);
		$familyClass = [];
		$strong      = [];
		$text        = [];
		$puaClasses  = [];

		$css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
		$css = (string) preg_replace('#@font-face\s*\{[^}]*\}#i', '', $css);

		if (preg_match_all('#([^{}]+)\{([^{}]*)\}#', $css, $rules, PREG_SET_ORDER) === 0) {
			return [];
		}

		foreach ($rules as [, $selectors, $declarations]) {
			$family = self::primaryFamily($declarations);
			$pua    = self::hasPrivateUseContent($declarations);
			if ($family === null && !$pua) {
				continue;
			}

			foreach (self::splitSelectors($selectors) as $selector) {
				[$classes, $pseudo] = self::subject($selector);

				if ($pua) {
					foreach ($classes as $class) {
						$puaClasses[$class] = true;
					}
				}

				if ($family === null || !isset($candidates[$family])) {
					continue;
				}
				if ($pua) {
					$strong[$family] = true;
				}
				if ($classes === [] && !$pseudo) {
					// Police appliquée au texte d'un élément sans classe (body, h1, input…).
					$text[$family] = true;
				}
				foreach ($classes as $class) {
					$familyClass[$family][$class] = true;
				}
			}
		}

		$icons = [];
		foreach (array_keys($candidates) as $family) {
			if (isset($text[$family])) {
				continue;
			}
			if (isset($strong[$family]) || ($puaClasses !== [] && self::usedTogether($html, $familyClass[$family] ?? [], $puaClasses))) {
				$icons[$family] = true;
			}
		}

		return $icons;
	}

	/**
	 * Un élément vide de la page (<i class="…"></i>) porte à la fois une
	 * classe de chaque ensemble. Vide : un bouton ou un lien avec du texte
	 * et une icône ne compte pas (sa police est celle du texte).
	 *
	 * @param array<string, true> $familyClasses
	 * @param array<string, true> $puaClasses
	 */
	private static function usedTogether(string $html, array $familyClasses, array $puaClasses): bool
	{
		if ($familyClasses === []) {
			return false;
		}

		foreach (self::emptyElementClasses($html) as $list) {
			$classes = preg_split('/\s+/', trim($list)) ?: [];
			$family  = false;
			$pua     = false;
			foreach ($classes as $class) {
				$family = $family || isset($familyClasses[$class]);
				$pua    = $pua || isset($puaClasses[$class]);
			}
			if ($family && $pua) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Classes des éléments vides de la page (<i class="…"></i>, espaces seulement entre les deux
	 * balises), lues par le processeur HTML de WordPress : temps proportionnel à la taille de la
	 * page, quel que soit son contenu. Calculées une fois par page.
	 *
	 * @return list<string>
	 */
	private static function emptyElementClasses(string $html): array
	{
		static $memo = ['key' => '', 'lists' => []];
		$key = md5($html);
		if ($memo['key'] === $key) {
			return $memo['lists'];
		}

		$lists     = [];
		$pending   = null;
		$processor = new \WP_HTML_Tag_Processor($html);
		while ($processor->next_token()) {
			$type = $processor->get_token_type();
			if ($type === '#tag') {
				$name = (string) $processor->get_tag();
				if ($processor->is_tag_closer()) {
					if ($pending !== null && $pending[0] === $name) {
						$lists[] = $pending[1];
					}
					$pending = null;
				} else {
					$class   = $processor->get_attribute('class');
					$pending = is_string($class) && $class !== '' ? [$name, $class] : null;
				}
			} elseif ($type === '#text') {
				if ($pending !== null && trim((string) $processor->get_modifiable_text()) !== '') {
					$pending = null;
				}
			} else {
				$pending = null;
			}
		}

		$memo = ['key' => $key, 'lists' => $lists];

		return $lists;
	}

	/**
	 * Police principale d'une liste de déclarations (première de font-family,
	 * valeur de repli d'une variable), en minuscules, ou null.
	 */
	public static function primaryFamily(string $declarations): ?string
	{
		if (preg_match('#(?:^|[;\s{])font-family\s*:\s*([^;}]+)#i', $declarations, $match) !== 1) {
			return null;
		}

		$value = trim(str_ireplace('!important', '', $match[1]));
		// var(--nom, "Famille") : la valeur de repli.
		if (preg_match('#^var\(\s*--[\w-]+\s*,\s*(.+)\)$#is', $value, $fallback) === 1) {
			$value = trim($fallback[1]);
		}
		$first = trim(explode(',', $value)[0], " \t\n\r\"'");

		return $first !== '' && !str_starts_with($first, 'var(') ? strtolower($first) : null;
	}

	/**
	 * Les déclarations insèrent (content) ou définissent (variable CSS) un
	 * caractère de la zone à usage privé d'Unicode.
	 */
	public static function hasPrivateUseContent(string $declarations): bool
	{
		if (preg_match_all('#(?:^|[;\s{])(?:content|--[\w-]+)\s*:\s*(["\'])(.*?)\1#is', $declarations, $values) === 0) {
			return false;
		}

		foreach ($values[2] as $value) {
			// Caractères échappés : \f078, \e900, \f0001.
			if (preg_match_all('#\\\\([0-9a-fA-F]{1,6})#', $value, $codes) > 0) {
				foreach ($codes[1] as $hex) {
					if (self::isPrivateUse((int) hexdec($hex))) {
						return true;
					}
				}
			}
			// Caractères écrits tels quels.
			if (preg_match_all('#[\x{E000}-\x{F8FF}\x{F0000}-\x{10FFFD}]#u', $value) > 0) {
				return true;
			}
		}

		return false;
	}

	private static function isPrivateUse(int $code): bool
	{
		return ($code >= 0xE000 && $code <= 0xF8FF) || ($code >= 0xF0000 && $code <= 0x10FFFD);
	}

	/**
	 * Sélecteurs d'une liste (virgules hors parenthèses).
	 *
	 * @return list<string>
	 */
	private static function splitSelectors(string $selectors): array
	{
		$list  = [];
		$depth = 0;
		$part  = '';
		foreach (str_split($selectors) as $char) {
			if ($char === '(') {
				++$depth;
			} elseif ($char === ')') {
				$depth = max(0, $depth - 1);
			} elseif ($char === ',' && $depth === 0) {
				$list[] = trim($part);
				$part   = '';
				continue;
			}
			$part .= $char;
		}
		$list[] = trim($part);

		return array_values(array_filter($list, static fn(string $s): bool => $s !== '' && $s[0] !== '@'));
	}

	/**
	 * Classes de l'élément visé par un sélecteur (dernier composé) et
	 * présence d'un pseudo-élément (contenu généré).
	 *
	 * @return array{0: list<string>, 1: bool}
	 */
	private static function subject(string $selector): array
	{
		$selector = (string) preg_replace('#\([^()]*\)#', '', $selector);
		$parts    = preg_split('#\s*[>+~]\s*|\s+#', trim($selector)) ?: [];
		$last     = (string) end($parts);

		$pseudo = preg_match('#::?(?:before|after|marker)\b#i', $last) === 1;
		preg_match_all('#\.((?:[\w-]|\\\\.)+)#', (string) preg_replace('#::?[\w-]+#', '', $last), $classes);

		return [array_values(array_unique(array_map(static fn(string $c): string => stripslashes($c), $classes[1]))), $pseudo];
	}

	/**
	 * Règles @font-face : famille (minuscules), font-display, texte de la règle.
	 *
	 * @return list<array{family: string, display: string, rule: string}>
	 */
	private static function faces(string $css): array
	{
		if (preg_match_all('#@font-face\s*\{[^}]*\}#i', $css, $rules) === 0) {
			return [];
		}

		$faces = [];
		foreach ($rules[0] as $rule) {
			$family = self::primaryFamily($rule);
			if ($family === null) {
				continue;
			}
			$display = preg_match('#font-display\s*:\s*([a-z]+)#i', $rule, $match) === 1 ? strtolower($match[1]) : '';
			$faces[] = ['family' => $family, 'display' => $display, 'rule' => $rule];
		}

		return $faces;
	}

	/**
	 * @param array<string, true> $icons
	 */
	private static function rewriteFaces(string $css, array $icons): string
	{
		if (stripos($css, '@font-face') === false) {
			return $css;
		}

		return (string) preg_replace_callback(
			'#@font-face\s*\{[^}]*\}#i',
			static function (array $m) use ($icons): string {
				$family = self::primaryFamily($m[0]);
				if ($family === null || !isset($icons[$family])) {
					return $m[0];
				}

				return (string) preg_replace('#font-display\s*:\s*(?:' . implode('|', self::REPLACED) . ')\b#i', 'font-display:block', $m[0]);
			},
			$css
		);
	}

	/**
	 * Règle @font-face d'une feuille liée, en font-display: block, adresses
	 * des fichiers rendues absolues (la règle est déplacée dans la page).
	 */
	private static function blockFace(string $rule, string $sheetUrl): string
	{
		// Règle recopiée dans un bloc <style> de la page : jamais de « < » (fermeture du bloc,
		// balise), comme pour les autres CSS intégrés à la page.
		if (str_contains($rule, '<')) {
			return '';
		}

		$rule = (string) preg_replace('#font-display\s*:\s*[a-z]+#i', 'font-display:block', $rule);

		return (string) preg_replace_callback(
			'#url\(\s*(["\']?)([^"\')]+)\1\s*\)#i',
			static function (array $m) use ($sheetUrl): string {
				$url = trim($m[2]);
				if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|/)#i', $url) !== 1) {
					$url = \WP_Http::make_absolute_url($url, $sheetUrl);
				}

				return 'url("' . str_replace('"', '%22', $url) . '")';
			},
			$rule
		);
	}

	/**
	 * Contenu des blocs <style> de la page.
	 */
	private static function inlineCss(string $html): string
	{
		return preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $html, $blocks) > 0 ? implode("\n", $blocks[1]) : '';
	}

	/**
	 * Feuilles locales liées par la page (adresse => contenu).
	 *
	 * @return array<string, string>
	 */
	private static function localSheets(string $html): array
	{
		$sheets    = [];
		$processor = new \WP_HTML_Tag_Processor($html);
		while ($processor->next_tag('link')) {
			$rel  = strtolower((string) $processor->get_attribute('rel'));
			$href = $processor->get_attribute('href');
			if (!str_contains($rel, 'stylesheet') || !is_string($href) || $href === '') {
				continue;
			}
			// Feuilles de style seulement (.css) : jamais un autre fichier du site lu et recopié dans la page.
			$path = LocalFile::pathFromUrl($href);
			if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'css' || !is_readable($path) || (int) filesize($path) > self::MAX_SHEET) {
				continue;
			}
			$sheets[$href] = (string) file_get_contents($path);
			if (count($sheets) >= self::MAX_SHEETS) {
				break;
			}
		}

		return $sheets;
	}
}
