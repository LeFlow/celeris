<?php
/**
 * Feuilles de style minifiées.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Config;
use Celeris\Engine\PageCache;
use Celeris\Filesystem;

defined('ABSPATH') || exit;

/**
 * Remplace chaque feuille de style locale par sa copie minifiée, stockée
 * dans le cache (cache/celeris/_assets/). La copie est recréée dès que le
 * fichier d'origine change.
 *
 * Les petites feuilles (réglage « css_inline_max ») sont intégrées dans la
 * page, à la place exacte de leur balise <link> : autant de requêtes
 * bloquantes en moins avant le premier affichage, comme WordPress le fait
 * pour les styles des blocs.
 */
final class Styles
{
	/**
	 * Attribut de balise : une valeur entre guillemets est lue d'un bloc, un « > » qu'elle contient ne ferme
	 * pas la balise. Jamais au-delà d'un « < » : un guillemet orphelin (balise mal écrite) ne fait pas
	 * parcourir toute la page (échec de PCRE sur une grosse page, optimisations perdues), et une valeur
	 * contenant une balise n'est pas remplacée (balise laissée telle quelle).
	 */
	private const ATTRS = '(?:[^>"\'<]|"[^"<]*+"|\'[^\'<]*+\')';

	/**
	 * Jeton aléatoire de la requête, placé dans les marqueurs posés par Celeris sur les balises
	 * à remplacer. Les remplacements se font par expression régulière sur le HTML : un texte
	 * de la page (valeur d'attribut) qui imiterait un marqueur ne peut pas en connaître le jeton,
	 * et n'est donc jamais pris pour une balise.
	 */
	private static function token(): string
	{
		static $token = null;

		return $token ??= bin2hex(random_bytes(8));
	}

	private const DIR = '_assets';

	/** À incrémenter à chaque changement du minifieur. */
	private const MINIFIER_VERSION = '3';

	/** Une copie inutilisée depuis ce délai est supprimée (secondes). */
	private const UNUSED_LIFETIME = 30 * DAY_IN_SECONDS;

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function process(string $html, array $settings): string
	{
		// Feuilles chargées sans bloquer l'affichage (réglage « css_async »), après les autres traitements.
		return self::loadAsync(self::optimizeSheets($html, $settings), (array) ($settings['css_async'] ?? []));
	}

	/**
	 * Feuilles chargées sans bloquer l'affichage : celles dont l'adresse ou
	 * l'identifiant contient un mot-clé du réglage « css_async ». La balise
	 * reste en place, avec son identifiant (un script peut la chercher), mais
	 * media="print" puis le média d'origine à son chargement : le navigateur
	 * affiche la page sans l'attendre. Copie normale dans <noscript>.
	 *
	 * Seulement pour les feuilles d'éléments cachés jusqu'à une action du
	 * visiteur (fenêtres, menus). Jamais pour un élément qu'un script affiche
	 * de lui-même au chargement : entre le téléchargement de la feuille et
	 * son onload, link.sheet existe alors que media vaut encore « print » ;
	 * un script qui teste link.sheet croit la feuille appliquée et affiche
	 * l'élément sans ses styles (constaté avec une bannière de consentement :
	 * bannière de 531 px en haut de page pendant environ 50 ms, CLS 0,82).
	 *
	 * @param list<string> $keywords
	 */
	public static function loadAsync(string $html, array $keywords): string
	{
		$keywords = array_values(array_filter(array_map('strval', $keywords), static fn(string $keyword): bool => trim($keyword) !== ''));
		if ($keywords === [] || stripos($html, 'stylesheet') === false) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor($html);
		$changed   = 0;

		while ($processor->next_tag('link')) {
			$rel  = strtolower((string) $processor->get_attribute('rel'));
			$href = $processor->get_attribute('href');
			if (!str_contains($rel, 'stylesheet') || !is_string($href) || $href === '' || $processor->get_attribute('onload') !== null) {
				continue;
			}
			// Empreinte d'intégrité (SRI) : laissée telle quelle, la copie <noscript> ne la garderait pas.
			if ($processor->get_attribute('integrity') !== null) {
				continue;
			}

			$media = trim((string) $processor->get_attribute('media'));
			if (strtolower($media) === 'print' || preg_match('/^[a-zA-Z0-9 (),:.\-]*$/', $media) !== 1 || !self::isExcluded($href, (string) $processor->get_attribute('id'), $keywords)) {
				continue;
			}

			$media = $media !== '' ? $media : 'all';
			$processor->set_attribute('media', 'print');
			$processor->set_attribute('onload', "this.onload=null;this.media='" . $media . "'");
			$processor->set_attribute('data-celeris-async', self::token() . ':' . $media);
			++$changed;
		}

		if ($changed === 0) {
			return $html;
		}

		$html = $processor->get_updated_html();

		// Copie normale pour les navigateurs sans JavaScript.
		return preg_replace_callback(
			'#<link\b' . self::ATTRS . '*?\sdata-celeris-async="' . self::token() . ':([^"]*)"' . self::ATTRS . '*>#i',
			static function (array $match): string {
				$tag  = (string) preg_replace('#\sdata-celeris-async="[^"]*"#i', '', $match[0]);
				$href = preg_match('#\shref=(["\'])(.*?)\1#i', $tag, $found) === 1 ? $found[2] : '';
				$attr = strtolower($match[1]) !== 'all' ? ' media="' . esc_attr(html_entity_decode($match[1])) . '"' : '';

				return $tag . ($href !== '' ? '<noscript><link rel="stylesheet" href="' . esc_url(html_entity_decode($href, ENT_QUOTES)) . '"' . $attr . '></noscript>' : '');
			},
			$html
		) ?? $html;
	}

	/**
	 * Minification, intégration des petites feuilles et retrait du CSS inutilisé.
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function optimizeSheets(string $html, array $settings): string
	{
		$minify    = !empty($settings['minify_css']);
		$inlineMax = max(0, (int) ($settings['css_inline_max'] ?? 0)) * 1024;
		$unused    = !empty($settings['remove_unused_css']);

		if ((!$minify && $inlineMax === 0 && !$unused) || stripos($html, 'stylesheet') === false) {
			return $html;
		}

		$exclusions       = (array) $settings['css_exclusions'];
		// Bannière de consentement : vocabulaire et préfixes de ses scripts (Consent).
		$consent          = \Celeris\Consent::stylesheetKeywords($html);
		$inlineExclusions = array_merge($exclusions, $consent, self::automaticInlineExclusions());
		$unusedExclusions = array_merge($exclusions, $consent, self::automaticUnusedExclusions());
		$processor        = new \WP_HTML_Tag_Processor($html);
		$inline           = [];
		$reduced          = [];
		// Classes, identifiants et balises de la page : calculés une fois, à la première feuille concernée.
		$tokens   = null;
		$noTokens = false;
		$safelist = $unused ? UnusedCss::safelist((array) ($settings['rucss_safelist'] ?? [])) : [];
		$source   = $html;

		while ($processor->next_tag('link')) {
			$rel  = strtolower((string) $processor->get_attribute('rel'));
			$href = $processor->get_attribute('href');

			if (!str_contains($rel, 'stylesheet') || !is_string($href) || $href === '') {
				continue;
			}

			$id = (string) $processor->get_attribute('id');

			if (self::isExcluded($href, $id, $exclusions)) {
				continue;
			}

			// Empreinte d'intégrité (SRI) : une copie modifiée serait bloquée par le navigateur.
			if ($processor->get_attribute('integrity') !== null) {
				continue;
			}

			// Fichiers déjà produits par Celeris (polices locales, copies minifiées).
			if (str_contains($href, '/cache/celeris/')) {
				continue;
			}

			// Petite feuille intégrée dans la page : une requête bloquante de moins.
			if ($inlineMax > 0 && self::canInline($processor, $rel, $href, $id, $inlineExclusions)) {
				$css = self::inlineCss($href, $inlineMax);
				if ($css !== null) {
					$marker          = (string) count($inline);
					$inline[$marker] = ['css' => $css, 'media' => trim((string) $processor->get_attribute('media')), 'source' => $id !== '' ? $id : basename((string) wp_parse_url($href, PHP_URL_PATH))];
					$processor->set_attribute('data-celeris-inline', self::token() . '-' . $marker);
					continue;
				}
			}

			$full = $minify ? (self::minifiedUrl($href) ?? $href) : $href;

			// CSS inutilisé retiré : les règles utiles à la page sont écrites dans la page,
			// la feuille complète est chargée sans bloquer l'affichage.
			if ($unused && self::canInline($processor, $rel, $href, $id, $unusedExclusions)) {
				$media = trim((string) $processor->get_attribute('media'));
				if (preg_match('/^[a-zA-Z0-9 (),:.\-]*$/', $media) === 1) {
					// Relevé des classes impossible (page trop lourde pour PCRE) : feuilles laissées entières.
					if ($tokens === null && !$noTokens) {
						$tokens   = UnusedCss::tokens($source);
						$noTokens = $tokens === null;
					}
					$css = $tokens === null ? null : self::usedCss($href, $tokens, $safelist);
					if ($css !== null) {
						$marker           = (string) count($reduced);
						$reduced[$marker] = ['css' => $css, 'media' => $media, 'id' => $id, 'href' => $full, 'source' => $id !== '' ? $id : basename((string) wp_parse_url($href, PHP_URL_PATH))];
						$processor->set_attribute('data-celeris-used', self::token() . '-' . $marker);
						continue;
					}
				}
			}

			if ($full !== $href) {
				$processor->set_attribute('href', $full);
			}
		}

		$html = $processor->get_updated_html();

		if ($reduced !== []) {
			// Feuille complète demandée seulement à la première interaction (réglage), sinon à la fin du chargement.
			$deferFull = !empty($settings['rucss_defer_full']);
			$html      = preg_replace_callback(
				'#<link\b' . self::ATTRS . '*?\sdata-celeris-used="' . self::token() . '-(\d+)"' . self::ATTRS . '*>#i',
				static function (array $match) use ($reduced, $deferFull): string {
					$item = $reduced[$match[1]] ?? null;
					if ($item === null) {
						return $match[0];
					}

					$media = $item['media'] !== '' ? $item['media'] : 'all';
					$attr  = strtolower($media) !== 'all' ? ' media="' . esc_attr($media) . '"' : '';
					$id    = $item['id'] !== '' ? ' id="' . esc_attr($item['id']) . '"' : '';

					$used = '<style data-celeris-used="' . esc_attr($item['source']) . '"' . $attr . '>' . $item['css'] . '</style>';
					$full = $deferFull
						// Balise inerte (ni rel ni href) : activée sur place par le chargeur, l'ordre des feuilles est conservé.
						? '<link' . $id . ' data-celeris-href="' . esc_url($item['href']) . '" data-celeris-media="' . esc_attr($media) . '">'
						: '<link rel="stylesheet"' . $id . ' href="' . esc_url($item['href']) . '" media="print" onload="this.onload=null;this.media=\'' . esc_attr($media) . '\'">';

					return $used . $full . '<noscript><link rel="stylesheet" href="' . esc_url($item['href']) . '"' . $attr . '></noscript>';
				},
				$html
			) ?? $html;

			if ($deferFull) {
				$html = self::injectFullCssLoader($html);
			}
		}

		if ($inline === []) {
			return $html;
		}

		// Remplacement des balises marquées : le bloc <style> prend la place exacte du <link>, l'ordre des règles est conservé.
		return preg_replace_callback(
			'#<link\b' . self::ATTRS . '*?\sdata-celeris-inline="' . self::token() . '-(\d+)"' . self::ATTRS . '*>#i',
			static function (array $match) use ($inline): string {
				$item = $inline[$match[1]] ?? null;
				if ($item === null) {
					return $match[0];
				}

				$media = $item['media'] !== '' && strtolower($item['media']) !== 'all' ? ' media="' . esc_attr($item['media']) . '"' : '';

				return '<style data-celeris-inline="' . esc_attr($item['source']) . '"' . $media . '>' . $item['css'] . '</style>';
			},
			$html
		) ?? $html;
	}

	/**
	 * Chargeur des feuilles complètes différées (CSS inutilisé retiré) : elles
	 * sont activées à la première interaction du visiteur (mêmes gestes que les
	 * scripts retardés), à la fin de l'exécution des scripts retardés ou avant
	 * une impression. La page s'affiche avec les seules règles utiles ; la
	 * feuille complète sert aux éléments ajoutés ensuite par les scripts
	 * (menus ouverts, fenêtres…). Un décalage provoqué par son arrivée suit
	 * une action du visiteur : il n'est pas compté dans le CLS.
	 */
	private static function injectFullCssLoader(string $html): string
	{
		$script = '<script id="celeris-full-css" ' . Scripts::NO_DELAY_ATTRIBUTE . '>'
			. '(function(){var e=["keydown","mousedown","mousemove","touchstart","touchmove","wheel","scroll"],o={passive:true},d=0;'
			. 'function g(){if(d)return;d=1;e.forEach(function(n){removeEventListener(n,g,o)});'
			. 'Array.prototype.forEach.call(document.querySelectorAll("link[data-celeris-href]"),function(l){'
			. 'l.media=l.getAttribute("data-celeris-media")||"all";l.rel="stylesheet";l.href=l.getAttribute("data-celeris-href");l.removeAttribute("data-celeris-href")})}'
			. 'e.forEach(function(n){addEventListener(n,g,o)});addEventListener("beforeprint",g);'
			. 'document.addEventListener("celeris:scripts-loaded",g)})();'
			. '</script>';

		$position = strripos($html, '</body>');

		return $position === false ? $html . $script : substr_replace($html, $script, $position, 0);
	}

	/**
	 * Feuille candidate à l'intégration dans la page.
	 *
	 * @param list<string> $exclusions
	 */
	private static function canInline(\WP_HTML_Tag_Processor $processor, string $rel, string $href, string $id, array $exclusions): bool
	{
		// Feuille alternative, désactivée ou chargée en différé par un script (onload) : elle reste un fichier.
		if ($rel !== 'stylesheet' || $processor->get_attribute('disabled') !== null || $processor->get_attribute('onload') !== null) {
			return false;
		}

		return !self::isExcluded($href, $id, $exclusions);
	}

	/**
	 * Feuilles jamais intégrées dans la page : bannières de consentement
	 * (Consent), puis ajouts des modules de compatibilité (feuille recherchée
	 * par un script grâce à son élément <link>…).
	 *
	 * @return list<string>
	 */
	private static function automaticInlineExclusions(): array
	{
		/**
		 * Mots-clés (adresse ou identifiant) des feuilles jamais intégrées dans la page.
		 *
		 * @param list<string> $exclusions
		 */
		return array_values(array_map('strval', (array) apply_filters('celeris_css_inline_exclusions', \Celeris\Consent::stylesheetKeywords())));
	}

	/**
	 * Feuilles dont le CSS inutilisé n'est jamais retiré : bannières de
	 * consentement (Consent), puis ajouts des modules de compatibilité
	 * (interface entièrement construite par un script…).
	 *
	 * @return list<string>
	 */
	public static function automaticUnusedExclusions(): array
	{
		/**
		 * Mots-clés (adresse ou identifiant) des feuilles laissées entières.
		 *
		 * @param list<string> $exclusions
		 */
		return array_values(array_map('strval', (array) apply_filters('celeris_rucss_exclusions', \Celeris\Consent::stylesheetKeywords())));
	}

	/**
	 * Règles d'une feuille locale utiles à la page, ou null (feuille externe,
	 * illisible, trop grande…).
	 *
	 * @param array{class: array<string, true>, id: array<string, true>, tag: array<string, true>} $tokens
	 * @param list<string> $safelist
	 */
	private static function usedCss(string $href, array $tokens, array $safelist): ?string
	{
		$path = LocalFile::pathFromUrl($href);
		if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'css') {
			return null;
		}

		$css = self::minifiedContent($path, $href);
		if ($css === null || stripos($css, '@import') !== false) {
			return null;
		}

		return UnusedCss::reduce($css, $tokens, $safelist);
	}

	/**
	 * Contenu minifié d'une feuille : copie déjà en cache si elle existe (évite de
	 * minifier la feuille à chaque page), sinon minification en mémoire.
	 */
	private static function minifiedContent(string $path, string $href): ?string
	{
		static $memo = [];

		$key = md5($path . '|' . (int) filemtime($path) . '|' . (int) filesize($path) . '|' . self::MINIFIER_VERSION);
		if (isset($memo[$key])) {
			return $memo[$key];
		}

		$file = self::dir() . $key . '.css';
		if (is_file($file)) {
			$css = (string) file_get_contents($file);
			// Mention ajoutée en fin de copie (voir build()).
			$css = (string) preg_replace('#\n/\* Celeris : [^*]*\*/\n$#', '', $css);
		} else {
			$css = self::minifyFile($path, $href);
		}

		return $memo[$key] = $css;
	}

	/**
	 * Contenu minifié d'une petite feuille locale, prêt à être placé dans un
	 * bloc <style>, ou null (feuille externe, trop grande, avec @import…).
	 */
	private static function inlineCss(string $href, int $max): ?string
	{
		$path = LocalFile::pathFromUrl($href);
		if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'css') {
			return null;
		}

		// Fichier nettement trop grand : inutile de le minifier pour le mesurer.
		$size = (int) filesize($path);
		if ($size === 0 || $size > $max * 4) {
			return null;
		}

		$css = self::minifyFile($path, $href);
		if ($css === null || $css === '' || strlen($css) > $max) {
			return null;
		}

		// @import : ses chemins relatifs et sa place en tête de feuille ne survivraient pas à l'intégration.
		// « </style » fermerait le bloc avant la fin.
		if (stripos($css, '@import') !== false || stripos($css, '</style') !== false) {
			return null;
		}

		// @charset n'a de sens que dans un fichier.
		return trim((string) preg_replace('/^@charset\s+[^;]+;/i', '', $css));
	}

	/**
	 * Supprime toutes les copies minifiées.
	 */
	public static function clear(): void
	{
		Filesystem::deleteTree(self::dir());
	}

	/**
	 * Supprime les copies inutilisées depuis longtemps (tâche horaire).
	 */
	public static function cleanup(): void
	{
		// Une copie n'est « rajeunie » que lorsqu'une page qui l'utilise est régénérée :
		// le délai doit dépasser la durée de vie des pages en cache (0 = jamais de nettoyage).
		$lifespan = (int) \Celeris\Settings::get()['lifespan_hours'] * HOUR_IN_SECONDS;
		if ($lifespan <= 0) {
			return;
		}

		Filesystem::deleteOlderThan(self::dir(), max(self::UNUSED_LIFETIME, $lifespan + 7 * DAY_IN_SECONDS));
	}

	/**
	 * Nombre et taille des copies, pour l'administration.
	 *
	 * @return array{files: int, bytes: int}
	 */
	public static function stats(): array
	{
		$stats = ['files' => 0, 'bytes' => 0];

		foreach (glob(self::dir() . '*.css') ?: [] as $file) {
			++$stats['files'];
			$stats['bytes'] += (int) filesize($file);
		}

		return $stats;
	}

	/**
	 * URL de la copie minifiée d'une feuille locale, ou null (feuille externe,
	 * déjà minifiée, illisible…).
	 */
	private static function minifiedUrl(string $href): ?string
	{
		$path = LocalFile::pathFromUrl($href);
		if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'css') {
			return null;
		}

		// Fichier déjà minifié par son auteur : rien à gagner, sauf s'il déclare des polices
		// fonts.gstatic.com à héberger sur le site (copie nécessaire pour changer leurs adresses).
		if (str_ends_with(strtolower($path), '.min.css') && !self::hasGoogleFontFiles($path)) {
			return null;
		}

		$mtime = (int) filemtime($path);
		// La version du minifieur fait partie de la clé : une correction régénère toutes les copies.
		$key   = md5($path . '|' . $mtime . '|' . filesize($path) . '|' . self::MINIFIER_VERSION);
		$file  = self::dir() . $key . '.css';

		if (!is_file($file)) {
			if (!self::build($path, $href, $file)) {
				return null;
			}
		} elseif ((int) filemtime($file) < time() - DAY_IN_SECONDS) {
			// Copie toujours utilisée : on la rajeunit pour que le nettoyage ne la supprime pas.
			touch($file);
		}

		return content_url('cache/celeris/' . self::DIR . '/' . $key . '.css');
	}

	/**
	 * La feuille déclare des polices fonts.gstatic.com et elles doivent être hébergées sur le site.
	 */
	private static function hasGoogleFontFiles(string $path): bool
	{
		if (empty(\Celeris\Settings::get()['google_fonts_local'])) {
			return false;
		}

		$css = file_get_contents($path);

		return is_string($css) && stripos($css, 'fonts.gstatic.com') !== false;
	}

	/**
	 * Crée la copie minifiée.
	 *
	 * Pas de copie tant qu'une police Google qu'elle déclare n'est pas encore
	 * hébergée sur le site : la page garde la feuille d'origine (et n'est pas
	 * mise en cache), la copie sera créée à une prochaine visite.
	 */
	private static function build(string $path, string $href, string $target): bool
	{
		$complete = true;
		$minified = self::minifyFile($path, $href, $complete);
		if ($minified === null || !$complete) {
			return false;
		}

		// Mention en fin de fichier : un éventuel @charset doit rester en tête.
		return PageCache::makeDir(dirname($target))
			&& PageCache::writeAtomic($target, $minified . "\n/* Celeris : " . basename($path) . " */\n");
	}

	/**
	 * Contenu minifié d'une feuille locale, chemins relatifs réécrits, ou null
	 * si le résultat ne passe pas les contrôles de sécurité.
	 */
	private static function minifyFile(string $path, string $href, bool &$complete = true): ?string
	{
		$css = file_get_contents($path);
		if ($css === false || trim($css) === '') {
			return null;
		}

		// Dossier d'origine de la feuille (seul son chemin compte pour réécrire les chemins relatifs).
		$basePath = (string) wp_parse_url((string) preg_replace('#[?\#].*$#', '', $href), PHP_URL_PATH);
		$base     = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);

		$minified = CssMinifier::minify($css, $base);
		if ($minified === null) {
			return null;
		}

		// Garde-fou : un résultat vide ou aux accolades déséquilibrées n'est pas utilisé.
		if ($minified === '' && trim((string) preg_replace('#/\*.*?\*/#s', '', $css)) !== '') {
			return null;
		}
		if (substr_count($minified, '{') !== substr_count($minified, '}')) {
			return null;
		}

		// Autant de blocs qu'à l'origine (hors commentaires), sinon la copie n'est pas utilisée.
		$originalBlocks = substr_count((string) preg_replace('#/\*.*?\*/#s', '', $css), '{');
		if (substr_count($minified, '{') < $originalBlocks) {
			return null;
		}

		// Polices fonts.gstatic.com déclarées dans la feuille : copie sur le site (réglage Google Fonts).
		return GoogleFonts::localizeFontUrls($minified, $complete);
	}

	/**
	 * @param list<string> $exclusions
	 */
	private static function isExcluded(string $href, string $id, array $exclusions): bool
	{
		foreach ($exclusions as $keyword) {
			if ($keyword !== '' && (stripos($href, $keyword) !== false || stripos($id, $keyword) !== false)) {
				return true;
			}
		}

		return false;
	}

	private static function dir(): string
	{
		return Config::cacheDir() . self::DIR . '/';
	}
}
