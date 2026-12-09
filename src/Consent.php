<?php
/**
 * Base générique « consentement » : reconnaître une bannière de consentement
 * sans connaître l'extension qui l'affiche.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Une bannière de consentement doit s'afficher dès l'arrivée du visiteur
 * (RGPD) : ses scripts ne sont jamais retardés, ses feuilles de style restent
 * entières et son script passe en tête des scripts différés. Elle est
 * reconnue par ce qu'elle est, pas par son nom :
 *
 * - vocabulaire du consentement dans le chemin du fichier, son domaine ou
 *   l'identifiant de la balise (cookie, consent, gdpr, rgpd…, ou le mot
 *   entier « cmp ») ; jamais dans le code écrit dans la page, où
 *   « document.cookie » est courant ;
 * - normes du consentement dans le code écrit dans la page : interface IAB
 *   TCF (__tcfapi), GPP (__gpp), valeurs par défaut du mode consentement de
 *   Google (gtag('consent', 'default', …)), qui doivent précéder les balises
 *   Google ;
 * - conventions de WordPress pour un script reconnu, déclaré sous un nom
 *   (balise id="<nom>-js") : ses réglages et son code en ligne
 *   (<nom>-js-extra, -before, -after), et les feuilles de style dont le nom
 *   commence par le même préfixe (ex. script « xyz-banner », feuille
 *   « xyz-banner-style ») ; les préfixes trop courts ou trop courants sont
 *   ignorés.
 *
 * Une détection en trop garde un script non retardé ou une feuille entière :
 * un peu de vitesse perdue, jamais de bannière manquante. Les marqueurs « ne
 * pas optimiser » posés par les extensions (data-no-defer, nooptimize…) sont
 * respectés ailleurs (Optimizer\Scripts).
 */
final class Consent
{
	/** Mots du consentement cherchés dans les chemins et les identifiants. */
	private const WORDS = ['cookie', 'consent', 'gdpr', 'rgpd', 'dsgvo', 'lgpd', 'ccpa', 'privacy-banner'];

	/** Mots entiers (entre séparateurs) : trop courts pour être cherchés seuls. */
	private const TOKENS = ['cmp'];

	/** Normes du consentement dans le code écrit dans la page. */
	private const CODE_PATTERN = '/__tcfapi|__gpp\b|[\'"]consent[\'"]\s*,\s*[\'"]default[\'"]/i';

	/** Préfixes de noms trop courants pour désigner une seule extension. */
	private const COMMON_PREFIXES = ['wp', 'wc', 'js', 'css', 'jquery', 'wordpress', 'woocommerce', 'theme', 'main', 'style', 'script', 'plugin', 'global', 'custom', 'front', 'frontend', 'admin', 'core', 'site', 'google'];

	/** Scripts dont le déplacement en tête ne pose pas de problème d'ordre. */
	private const JQUERY_HANDLES = ['jquery', 'jquery-core', 'jquery-migrate'];

	/**
	 * Script d'une bannière de consentement.
	 *
	 * @param string $src  Adresse du fichier (vide pour un script écrit dans la page).
	 * @param string $id   Identifiant de la balise.
	 * @param string $code Code écrit dans la page.
	 */
	public static function isConsentScript(string $src, string $id, string $code = ''): bool
	{
		$path = $src === '' ? '' : (string) wp_parse_url($src, PHP_URL_PATH) . ' ' . (string) wp_parse_url($src, PHP_URL_HOST);

		if (self::hasWord($path . ' ' . $id)) {
			$consent = true;
		} else {
			$consent = $code !== '' && preg_match(self::CODE_PATTERN, $code) === 1;
		}

		/**
		 * Script reconnu comme celui d'une bannière de consentement (jamais retardé).
		 *
		 * @param bool   $consent
		 * @param string $src
		 * @param string $id
		 */
		return (bool) apply_filters('celeris_consent_script', $consent, $src, $id);
	}

	/**
	 * Noms (handles WordPress) des scripts de consentement de la page : balises
	 * id="<nom>-js" avec un fichier reconnu.
	 *
	 * @return array<string, true>
	 */
	public static function handles(string $html): array
	{
		$handles = [];

		if (preg_match_all('#<script\b[^>]*>#i', $html, $tags) > 0) {
			foreach ($tags[0] as $tag) {
				if (preg_match('#\sid=["\']([^"\']+)-js["\']#i', $tag, $id) !== 1) {
					continue;
				}
				if (preg_match('#\s(?:data-celeris-src|src)=["\']([^"\']+)["\']#i', $tag, $src) !== 1) {
					continue;
				}
				if (self::isConsentScript(html_entity_decode($src[1]), $id[1] . '-js')) {
					$handles[$id[1]] = true;
				}
			}
		}

		return $handles;
	}

	/**
	 * Mots-clés des feuilles de style d'une bannière de consentement (jamais
	 * intégrées dans la page ni réduites) : vocabulaire du consentement, puis
	 * préfixes des scripts de consentement de la page.
	 *
	 * @param string $html Page traitée (vide : vocabulaire seul).
	 * @return list<string>
	 */
	public static function stylesheetKeywords(string $html = ''): array
	{
		$keywords = self::WORDS;

		foreach (array_keys($html === '' ? [] : self::handles($html)) as $handle) {
			$prefix = self::prefix((string) $handle);
			if ($prefix !== '') {
				$keywords[] = $prefix;
			}
		}

		return array_values(array_unique($keywords));
	}

	/**
	 * Place les scripts de consentement en tête des scripts différés de la
	 * page : la bannière s'affiche sans attendre l'exécution des scripts du
	 * thème et des extensions. Chaque script part avec ses réglages et son code
	 * en ligne (<nom>-js-extra, -before, -after), juste après jQuery si jQuery
	 * est différé, sinon avant le premier script différé. Un script dont les
	 * dépendances déclarées à WordPress ne sont pas toutes jQuery ou d'autres
	 * scripts de consentement reste à sa place.
	 */
	public static function prioritize(string $html): string
	{
		/**
		 * Permet de laisser les scripts de consentement à leur place d'origine.
		 *
		 * @param bool $prioritize
		 */
		if (stripos($html, '<script') === false || !apply_filters('celeris_consent_priority', true)) {
			return $html;
		}

		// Recherches faites sur une copie où commentaires et contenus inertes sont masqués (même
		// longueur, positions identiques) : une balise écrite dans un commentaire, une chaîne JS ou un
		// <template> n'est jamais prise pour une vraie balise (bannière insérée dans un commentaire).
		$mask = self::mask($html);
		if ($mask === null) {
			return $html;
		}

		$handles = self::handles($mask);
		if ($handles === []) {
			return $html;
		}

		$movable = self::movableHandles(array_keys($handles));
		$blocks  = [];

		foreach ($movable as $handle) {
			$block = self::block($mask, $handle);
			if ($block !== null && self::isDeferred($block[2])) {
				$blocks[] = $block;
			}
		}

		if ($blocks === []) {
			return $html;
		}

		usort($blocks, static fn(array $a, array $b): int => $a[1] <=> $b[1]);
		$first = $blocks[0][1];

		// Retrait des blocs, du dernier au premier (les positions restent justes), dans la page et
		// dans sa copie masquée.
		$rest     = $html;
		$restMask = $mask;
		$codes    = [];
		foreach (array_reverse($blocks) as [$code, $start]) {
			$codes[]  = substr($html, $start, strlen($code));
			$rest     = substr_replace($rest, '', $start, strlen($code));
			$restMask = substr_replace($restMask, '', $start, strlen($code));
		}

		$target = self::target($restMask);

		// Déjà en tête (ou aucune place plus tôt) : rien à changer.
		if ($target === null || $target >= $first) {
			return $html;
		}

		return substr_replace($rest, implode('', array_reverse($codes)), $target, 0);
	}

	/**
	 * Copie de la page où les commentaires et le contenu des éléments inertes ou de texte brut
	 * (script, style, textarea, title, template, noscript) sont remplacés par des espaces : mêmes
	 * positions, seules les vraies balises restent lisibles. null si PCRE abandonne.
	 */
	private static function mask(string $html): ?string
	{
		$masked = preg_replace_callback(
			'#<!--.*?(?:-->|$)|(<(script|style|textarea|title|template|noscript)\b[^>]*>)(.*?)(</\2\s*>|$)#is',
			static function (array $m): string {
				if (!isset($m[1]) || $m[1] === '') {
					return str_repeat(' ', strlen($m[0]));
				}

				return $m[1] . str_repeat(' ', strlen($m[3])) . $m[4];
			},
			$html
		);

		return is_string($masked) && strlen($masked) === strlen($html) ? $masked : null;
	}

	/**
	 * Scripts de consentement dont les dépendances déclarées à WordPress sont
	 * jQuery ou d'autres scripts de consentement déplaçables. Sans
	 * information (script non déclaré), le script est déplaçable.
	 *
	 * @param list<string> $handles
	 * @return list<string>
	 */
	private static function movableHandles(array $handles): array
	{
		$scripts = function_exists('wp_scripts') && did_action('init') ? wp_scripts() : null;
		$movable = $handles;

		do {
			$before = count($movable);
			$movable = array_values(array_filter($movable, static function (string $handle) use ($scripts, $movable): bool {
				$deps = $scripts !== null && isset($scripts->registered[$handle]) ? (array) $scripts->registered[$handle]->deps : [];
				foreach ($deps as $dep) {
					if (!in_array($dep, self::JQUERY_HANDLES, true) && !in_array($dep, $movable, true)) {
						return false;
					}
				}

				return true;
			}));
		} while (count($movable) !== $before);

		return $movable;
	}

	/**
	 * Bloc d'un script : réglages et code avant, balise du fichier, code après.
	 *
	 * @return array{0: string, 1: int, 2: string}|null Code du bloc, position, balise du fichier.
	 */
	private static function block(string $html, string $handle): ?array
	{
		$name    = preg_quote($handle, '#');
		$pattern = '#(?:<script\b[^>]*\bid=["\']' . $name . '-js-(?:extra|before)["\'][^>]*>.*?</script>\s*)*'
			. '(<script\b[^>]*\bid=["\']' . $name . '-js["\'][^>]*>)\s*</script>'
			. '(?:\s*<script\b[^>]*\bid=["\']' . $name . '-js-after["\'][^>]*>.*?</script>)?#is';

		$found = preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE);
		if ($found === false && defined('WP_DEBUG') && WP_DEBUG) {
			// Page trop lourde pour PCRE : l'outil de consentement n'est pas remis en tête pour cette page.
			error_log('Celeris : remise en ordre du consentement abandonnée — ' . preg_last_error_msg()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		if ($found !== 1) {
			return null;
		}

		return [$match[0][0], $match[0][1], $match[1][0]];
	}

	/**
	 * Position où insérer les scripts : juste après jQuery si jQuery est
	 * différé, sinon avant le premier script différé de la page.
	 */
	private static function target(string $html): ?int
	{
		$jquery = '#(<script\b[^>]*\bid=["\']jquery-core-js["\'][^>]*>)\s*</script>'
			. '(?:\s*<script\b[^>]*\bid=["\']jquery-core-js-after["\'][^>]*>.*?</script>)?#is';

		if (preg_match($jquery, $html, $match, PREG_OFFSET_CAPTURE) === 1 && self::isDeferred($match[1][0])) {
			return $match[0][1] + strlen($match[0][0]);
		}

		if (preg_match_all('#<script\b[^>]*>#i', $html, $tags, PREG_OFFSET_CAPTURE) > 0) {
			foreach ($tags[0] as [$tag, $offset]) {
				if (self::isDeferred($tag)) {
					return $offset;
				}
			}
		}

		return null;
	}

	/**
	 * Balise <script> d'un fichier exécuté en « defer » (ni asynchrone, ni module, ni retardé).
	 */
	private static function isDeferred(string $tag): bool
	{
		if (preg_match('#\ssrc\s*=#i', $tag) !== 1 || preg_match('#\sdefer(?:[\s>=/]|$)#i', $tag) !== 1 || preg_match('#\sasync(?:[\s>=/]|$)#i', $tag) === 1) {
			return false;
		}

		// Type absent ou JavaScript classique (un script retardé par Celeris a le type celeris/delay et plus de src).
		if (preg_match('#\stype\s*=\s*["\']?([^"\'\s>]+)#i', $tag, $type) === 1) {
			return in_array(strtolower($type[1]), ['text/javascript', 'application/javascript'], true);
		}

		return true;
	}

	/**
	 * Préfixe d'un nom de script (avant le premier tiret ou souligné), avec
	 * son séparateur ; vide s'il est trop court ou trop courant.
	 */
	private static function prefix(string $handle): string
	{
		if (preg_match('/^([a-z0-9]+)([-_])/i', $handle, $match) !== 1) {
			return '';
		}

		$word = strtolower($match[1]);

		return strlen($word) < 4 || in_array($word, self::COMMON_PREFIXES, true) ? '' : $word . $match[2];
	}

	private static function hasWord(string $text): bool
	{
		$text = strtolower($text);

		if (trim($text) === '') {
			return false;
		}

		foreach (self::WORDS as $word) {
			if (str_contains($text, $word)) {
				return true;
			}
		}

		$tokens = preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

		return array_intersect(self::TOKENS, $tokens) !== [];
	}
}
