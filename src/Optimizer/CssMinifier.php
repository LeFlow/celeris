<?php
/**
 * Réduction de taille des feuilles de style.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

defined('ABSPATH') || exit;

/**
 * Minification CSS prudente : commentaires et espaces superflus seulement.
 *
 * Le texte est lu en une seule passe, de gauche à droite : un commentaire,
 * une chaîne ou un url() est reconnu dans l'ordre où il apparaît. Une
 * apostrophe dans un commentaire (« l'élément ») ne peut donc pas ouvrir
 * une fausse chaîne. Les espaces qui ont un sens ne sont jamais touchés :
 * avant « : » (sélecteur « a :hover »), autour de « + » et « - » (calc()).
 */
final class CssMinifier
{
	/** Commentaire | chaîne "…" | chaîne '…' | url(…), dans l'ordre du texte. */
	private const TOKENS = '~
		(?<comment>/\*.*?(?:\*/|$))
		| (?<url>\burl\(\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^)]*?)\s*\))
		| (?<string>"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\')
	~sxi';

	/**
	 * Minifie une feuille de style et réécrit ses chemins relatifs.
	 *
	 * @param string $css     Contenu de la feuille.
	 * @param string $baseUrl URL du dossier de la feuille d'origine (avec / final).
	 * @return string|null Feuille minifiée, ou null si le résultat n'est pas sûr.
	 */
	public static function minify(string $css, string $baseUrl): ?string
	{
		$protected = [];
		$protect   = static function (string $value) use (&$protected): string {
			$key             = "\x01" . count($protected) . "\x01";
			$protected[$key] = $value;
			return $key;
		};

		// Le marqueur interne ne doit pas exister dans la feuille.
		if (str_contains($css, "\x01")) {
			return null;
		}

		// 1. Commentaires, chaînes et url(), dans l'ordre du texte.
		$result = preg_replace_callback(
			self::TOKENS,
			static function (array $match) use ($protect, $baseUrl): string {
				if (($match['comment'] ?? '') !== '') {
					// Licences (/*! … */) conservées ; les autres remplacés par un espace
					// pour ne pas coller deux mots (« 0/**/auto » → « 0 auto »).
					return str_starts_with($match['comment'], '/*!') ? $protect($match['comment']) : ' ';
				}

				if (($match['url'] ?? '') !== '') {
					$inner = trim(substr($match['url'], 4, -1));
					if ($inner !== '' && ($inner[0] === '"' || $inner[0] === "'")) {
						$inner = self::unescape(substr($inner, 1, -1));
					}
					return $protect('url("' . self::rewriteUrl($inner, $baseUrl) . '")');
				}

				return $protect($match['string']);
			},
			$css
		);

		if ($result === null) {
			return null;
		}

		// 2. @import "fichier.css" (chaîne simple, sans url()) : chemin réécrit aussi.
		$result = preg_replace_callback(
			'/@import\s+(\x01\d+\x01)/i',
			static function (array $match) use (&$protected, $protect, $baseUrl): string {
				$value = $protected[$match[1]];
				if ($value === '' || ($value[0] !== '"' && $value[0] !== "'")) {
					return $match[0]; // Déjà un url(), traité à l'étape 1.
				}
				return '@import ' . $protect('url("' . self::rewriteUrl(substr($value, 1, -1), $baseUrl) . '")');
			},
			$result
		);

		if ($result === null) {
			return null;
		}

		// 3. Espaces.
		$result = (string) preg_replace('/\s+/', ' ', $result);
		$result = (string) preg_replace('/\s*([{};,>])\s*/', '$1', $result);
		$result = (string) preg_replace('/:\s+/', ':', $result);
		$result = str_replace(';}', '}', $result);
		$result = trim($result);

		// 4. Remise en place des parties protégées.
		return strtr($result, $protected);
	}

	/**
	 * Adresse d'une chaîne CSS : échappements CSS décodés (« \31 0 », « \" »), puis caractères
	 * qui n'ont rien à faire dans une adresse encodés (contrôles, « < », « > »). Les échappements
	 * du C (stripcslashes) donnaient d'autres résultats (« \074 » devenait « < »).
	 */
	private static function unescape(string $value): string
	{
		$decoded = (string) preg_replace_callback(
			'/\\\\(?:([0-9a-fA-F]{1,6})[ \t\r\n\f]?|(\r\n|[\r\n\f])|(.))/s',
			static function (array $m): string {
				if (($m[1] ?? '') !== '') {
					$code = hexdec($m[1]);
					return self::utf8((int) $code);
				}
				return ($m[2] ?? '') !== '' ? '' : ($m[3] ?? '');
			},
			$value
		);

		return (string) preg_replace_callback('/[\x00-\x1F\x7F<>]/', static fn(array $m): string => rawurlencode($m[0]), $decoded);
	}

	/**
	 * Caractère UTF-8 d'un point de code (U+FFFD s'il est nul ou hors de l'Unicode), sans mbstring.
	 */
	private static function utf8(int $code): string
	{
		if ($code <= 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
			$code = 0xFFFD;
		}
		if ($code < 0x80) {
			return chr($code);
		}
		if ($code < 0x800) {
			return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
		}
		if ($code < 0x10000) {
			return chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
		}

		return chr(0xF0 | ($code >> 18)) . chr(0x80 | (($code >> 12) & 0x3F)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
	}

	/**
	 * Chemin d'une ressource référencée dans une feuille de style déplacée.
	 *
	 * Les chemins relatifs deviennent relatifs à la racine du domaine
	 * (/wp-content/…) : pas de nom de domaine figé, la copie reste valable
	 * quel que soit le domaine par lequel on accède au site.
	 */
	private static function rewriteUrl(string $url, string $baseUrl): string
	{
		$url = trim($url);

		// Déjà absolue, racine du domaine, données en ligne, ancre (SVG) : inchangée.
		if ($url === '' || preg_match('#^([a-z][a-z0-9+.-]*:|//|/|\#)#i', $url) === 1) {
			return str_replace('"', '%22', $url);
		}

		$path = (string) wp_parse_url($baseUrl, PHP_URL_PATH);

		// Résolution des « ./ » et « ../ ».
		$segments = explode('/', rtrim($path, '/') . '/' . $url);
		$resolved = [];
		foreach ($segments as $segment) {
			if ($segment === '..') {
				if (count($resolved) > 1) {
					array_pop($resolved);
				}
			} elseif ($segment !== '.') {
				$resolved[] = $segment;
			}
		}

		$resolvedPath = implode('/', $resolved);

		return str_replace('"', '%22', str_starts_with($resolvedPath, '/') ? $resolvedPath : '/' . $resolvedPath);
	}
}
