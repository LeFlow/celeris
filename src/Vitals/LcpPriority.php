<?php
/**
 * Priorité de chargement de l'image principale (LCP) observée chez les visiteurs.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Vitals;

use Celeris\Config;
use Celeris\Optimizer\LcpGuess;
use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * L'image réellement mesurée comme plus grand élément affiché (LCP) chez les
 * visiteurs est chargée en priorité :
 * - balise <img> : fetchpriority="high", jamais de chargement différé ;
 * - image de fond (rangée, bandeau) : <link rel="preload" as="image" fetchpriority="high">
 *   dans le <head>, sauf si la page la précharge déjà.
 *
 * Retenue seulement si elle est l'élément LCP d'au moins la moitié des visites
 * d'un appareil (5 mesures minimum) sur les 28 derniers jours ; deux images au plus
 * (une pour mobile, une pour ordinateur, si elles diffèrent).
 *
 * Les mesures arrivent par une route publique et peuvent être falsifiées : une image
 * mesurée n'est utilisée que si la page générée la contient déjà (même adresse, à
 * l'identique), et seulement sur le domaine du site ou un domaine déclaré par
 * l'administrateur. Une fausse mesure ne peut donc ni ajouter une image à la page ni
 * faire contacter un autre domaine par les visiteurs.
 */
final class LcpPriority
{
	/**
	 * Images LCP de la page en cours de génération.
	 *
	 * @return list<string> Chemins (images du site) ou //domaine/chemin.
	 */
	public static function sources(): array
	{
		static $sources = null;

		if ($sources !== null) {
			return $sources;
		}

		$settings = Settings::get();
		if (empty($settings['vitals_enabled']) || empty($settings['lcp_priority'])) {
			return $sources = [];
		}

		$path = (string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '/', PHP_URL_PATH);

		// Mesures enregistrées avant ces contrôles : soumises aux mêmes règles que les nouvelles.
		return $sources = $path === '' ? [] : array_values(array_filter(Store::lcpSources($path), [self::class, 'allowed']));
	}

	/** Extensions des fichiers qui peuvent être préchargés comme image principale. */
	private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp'];

	/**
	 * Image utilisable comme image principale (mesurée ou devinée) : fichier image
	 * (d'après son extension) du site ou d'un domaine déclaré, jamais un dossier.
	 *
	 * Sans contrôle d'extension, une fausse mesure ou une balise écrite dans un texte
	 * pouvait faire précharger par chaque visiteur n'importe quelle adresse présente
	 * dans la page : vidéo lourde, archive, ou script PHP jamais mis en cache
	 * (xmlrpc.php, API REST) qui démarre WordPress à chaque visite.
	 */
	public static function allowed(string $source): bool
	{
		if ($source === '' || str_ends_with($source, '/') || !self::isImage($source)) {
			return false;
		}

		if (str_starts_with($source, '//')) {
			return Beacon::allowedHost((string) wp_parse_url('https:' . $source, PHP_URL_HOST));
		}

		return str_starts_with($source, '/') && strlen($source) > 1;
	}

	/**
	 * Adresse (chemin, //domaine/chemin ou URL complète) d'un fichier image, d'après
	 * l'extension de son dernier segment ; paramètres et ancre ignorés.
	 */
	public static function isImage(string $url): bool
	{
		$path = (string) preg_replace('/[?#].*$/s', '', $url);
		$path = rawurldecode((string) (str_contains($path, '://') || str_starts_with($path, '//') ? wp_parse_url(str_starts_with($path, '//') ? 'https:' . $path : $path, PHP_URL_PATH) : $path));
		$name = substr($path, (int) strrpos($path, '/') + 1);
		$dot  = strrpos($name, '.');

		return $dot !== false && in_array(strtolower(substr($name, $dot + 1)), self::IMAGE_EXTENSIONS, true);
	}

	/**
	 * Forme comparable d'une adresse d'image : chemin seul pour le site, //domaine/chemin
	 * sinon (domaine en minuscules), sans paramètres, caractères encodés décodés.
	 */
	private static function normalize(string $url): ?string
	{
		$url = trim(html_entity_decode($url, ENT_QUOTES));
		if ($url === '' || (!str_starts_with($url, '/') && preg_match('#^https?://#i', $url) !== 1)) {
			return null;
		}

		$source = LcpGuess::source($url);
		if ($source === null) {
			return null;
		}

		$source = (string) preg_replace('/[?#].*$/s', '', $source);
		if (str_starts_with($source, '//')) {
			$slash  = strpos($source, '/', 2);
			$source = $slash === false ? strtolower($source) : strtolower(substr($source, 0, $slash)) . substr($source, $slash);
		}

		return rawurldecode($source);
	}

	/**
	 * Image LCP affichée par la balise <img> (src, srcset ou data-src), ou null.
	 *
	 * @param list<string> $sources
	 */
	public static function match(\WP_HTML_Tag_Processor $processor, array $sources): ?string
	{
		$urls = [];
		foreach (['src', 'data-src'] as $attribute) {
			$value = $processor->get_attribute($attribute);
			if (is_string($value)) {
				$urls[] = $value;
			}
		}
		foreach (['srcset', 'data-srcset'] as $attribute) {
			$value = $processor->get_attribute($attribute);
			if (is_string($value)) {
				// Candidats séparés par des virgules : adresse, puis largeur ou densité éventuelle.
				foreach (explode(',', $value) as $candidate) {
					$urls[] = (string) strtok(trim($candidate), " \t\n\r\f");
				}
			}
		}

		$found = [];
		foreach ($urls as $url) {
			$normalized = self::normalize($url);
			if ($normalized !== null) {
				$found[$normalized] = true;
			}
		}

		// Même adresse, à l'identique : un morceau d'adresse (« /wp-content/ ») ne désigne pas une image.
		foreach ($sources as $source) {
			if ($source !== '' && isset($found[rawurldecode($source)])) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * Chargement prioritaire, jamais différé.
	 */
	public static function prioritize(\WP_HTML_Tag_Processor $processor): void
	{
		$processor->set_attribute('fetchpriority', 'high');

		$loading = $processor->get_attribute('loading');
		if (is_string($loading) && strtolower($loading) === 'lazy') {
			$processor->remove_attribute('loading');
		}
	}

	/**
	 * Images LCP sans balise <img> (images de fond) : préchargées depuis le <head>.
	 *
	 * @param list<string> $sources Images non trouvées dans une balise <img>.
	 */
	public static function preloadBackgrounds(string $html, array $sources): string
	{
		$head = \Celeris\Optimizer\Html::headEnd($html);
		if ($sources === [] || $head === false) {
			return $html;
		}

		$links = '';
		foreach ($sources as $source) {
			// Seulement une image du site ou d'un domaine déclaré : jamais un autre type de fichier.
			if (!self::allowed($source)) {
				continue;
			}

			// Déjà préchargée par le thème ou une extension : rien à ajouter.
			if (preg_match('#<link\b[^>]*\brel=["\']?preload\b[^>]*' . preg_quote($source, '#') . '#i', substr($html, 0, $head)) === 1) {
				continue;
			}

			// Image absente de la page : jamais ajoutée d'après les seules mesures, qui peuvent être falsifiées.
			if (!self::inPage($html, $source)) {
				continue;
			}

			$links .= sprintf('<link rel="preload" as="image" href="%s" fetchpriority="high" data-celeris="lcp">', esc_url(self::absolute($source))) . "\n";
		}

		return $links === '' ? $html : substr_replace($html, $links, $head, 0);
	}

	/**
	 * L'image figure dans la page à un endroit où elle est affichée : attribut d'image
	 * (src, srcset, data-src…, poster), url() d'un style, ou données d'un script (barres
	 * obliques échappées « \/ », seulement dans un bloc <script>). Une adresse citée
	 * ailleurs (lien, balise <meta>, texte d'un commentaire) ne compte pas : de fausses
	 * mesures pourraient sinon faire précharger par tous une image lourde ou absente.
	 * Une image du site doit aussi exister sur le disque.
	 */
	private static function inPage(string $html, string $source): bool
	{
		if (!str_starts_with($source, '//')) {
			$path = \Celeris\Optimizer\LocalFile::pathFromUrl(self::absolute($source));
			if ($path === null || !is_file($path)) {
				return false;
			}
		}

		// Avant l'adresse : pas d'autre caractère de chemin, sauf le domaine du site pour un chemin.
		$before = ['(?<![\w%.~/-])'];
		if (!str_starts_with($source, '//')) {
			$home = (string) wp_parse_url(home_url(), PHP_URL_HOST);
			$port = wp_parse_url(home_url(), PHP_URL_PORT);
			foreach (array_unique(array_filter([Config::host(), strtolower($home)])) as $host) {
				$before[] = '(?<=' . preg_quote($host . ($port ? ':' . $port : ''), '#') . ')';
			}
		}

		foreach (array_unique([$source, rawurldecode($source)]) as $form) {
			foreach ([false, true] as $escaped) {
				$needle  = $escaped ? str_replace('/', '\/', $form) : $form;
				$pattern = '#(?:' . implode('|', $before) . ')' . preg_quote($needle, '#') . '(?![\w%.~/-])#';
				if (preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE) < 1) {
					continue;
				}
				foreach ($matches[0] as [, $offset]) {
					if ($escaped ? self::insideScript($html, (int) $offset) : self::imageContext($html, (int) $offset)) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * L'adresse qui commence à $offset est la valeur d'un attribut d'image ou d'un url() de style.
	 */
	private static function imageContext(string $html, int $offset): bool
	{
		$before = substr($html, max(0, $offset - 2000), min($offset, 2000));

		// url( … ) d'un style : seulement l'adresse elle-même avant (domaine, schéma), dans un bloc
		// <style> ou dans l'attribut style d'une balise. Jamais dans le texte de la page.
		if (preg_match('#url\(\s*["\']?[^)"\'\s<>]*$#i', $before) === 1) {
			$open  = strripos($before, '<style');
			$close = strripos($before, '</style');
			if ($open !== false && ($close === false || $close < $open)) {
				return true;
			}

			return self::inAttribute($before, 'style');
		}

		// Attribut d'image d'une vraie balise : la valeur commence après « = », éventuellement après
		// d'autres candidats (srcset). Le texte d'un commentaire, ou la valeur d'un autre attribut
		// (alt="… src=/image.png"), ne compte pas.
		return self::inAttribute($before, 'src|srcset|data-src|data-srcset|data-lazy-src|data-lazy-srcset|data-bg|data-background|data-background-image|poster');
	}

	/**
	 * La fin de $before est la valeur de l'un des attributs $names de la balise ouverte en dernier :
	 * les attributs qui précèdent sont parcourus un par un (valeurs entre guillemets comprises).
	 */
	private static function inAttribute(string $before, string $names): bool
	{
		$start = strrpos($before, '<');
		if ($start === false) {
			return false;
		}

		$attributes = '(?:\s+[^\s"\'>/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*';
		$pattern    = '#^<[a-z][a-z0-9:-]*' . $attributes . '\s+(?:' . $names . ')\s*=\s*(?:"[^"<>]*|\'[^\'<>]*|[^\s"\'<>]*)$#i';

		return preg_match($pattern, substr($before, $start)) === 1;
	}

	/**
	 * La position $offset se trouve à l'intérieur d'un bloc <script> (données d'un script).
	 */
	private static function insideScript(string $html, int $offset): bool
	{
		$head  = substr($html, 0, $offset);
		$open  = strripos($head, '<script');
		$close = strripos($head, '</script');

		return $open !== false && ($close === false || $close < $open);
	}

	/**
	 * URL complète d'une image enregistrée sous forme de chemin ou de //domaine/chemin.
	 */
	private static function absolute(string $source): string
	{
		if (str_starts_with($source, '//')) {
			return 'https:' . $source;
		}

		$origin = (string) wp_parse_url(home_url(), PHP_URL_SCHEME) . '://' . (string) wp_parse_url(home_url(), PHP_URL_HOST);
		$port   = wp_parse_url(home_url(), PHP_URL_PORT);

		return $origin . ($port ? ':' . $port : '') . $source;
	}
}
