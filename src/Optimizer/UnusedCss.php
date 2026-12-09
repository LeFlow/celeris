<?php
/**
 * Retrait du CSS inutilisé, calculé sur le serveur.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

defined('ABSPATH') || exit;

/**
 * Ne garde d'une feuille de style que les règles qui peuvent s'appliquer à la
 * page : celles dont les classes, identifiants et balises figurent dans son
 * HTML (ou dans la liste de sécurité).
 *
 * Le calcul est volontairement prudent : une règle n'est retirée que si un de
 * ses éléments est absent de la page. Les pseudo-classes (:hover, :not()…) et
 * les attributs ([type=…]) sont ignorés, ce qui conserve plus de règles qu'il
 * n'en faut ; les polices, animations et règles imbriquées sont toujours
 * conservées.
 *
 * Les règles retenues sont écrites dans la page ; la feuille complète reste
 * chargée, sans bloquer l'affichage (voir Styles). Une classe ajoutée plus
 * tard par un script trouve ainsi toujours ses règles.
 */
final class UnusedCss
{
	/** Taille maximale d'une feuille traitée (octets, une fois minifiée). */
	private const MAX_SIZE = 1048576;

	/**
	 * Classes d'état courantes, ajoutées par les scripts après l'affichage
	 * (menu ouvert, en-tête collant, animation lancée…) : leurs règles sont
	 * gardées dès le départ. « * » final : tout ce qui commence ainsi.
	 */
	private const DEFAULT_SAFELIST = [
		'active', 'current', 'open', 'opened', 'show', 'shown', 'showing', 'visible', 'hidden', 'hide',
		'sticky', 'fixed', 'scrolled', 'start', 'started', 'loaded', 'loading', 'focus', 'focused',
		'selected', 'expanded', 'collapsed', 'animated', 'animate', 'in', 'out', 'on', 'off', 'disabled',
		'toggled', 'touch', 'no-touch', 'js', 'no-js', 'is-*', 'has-*', 'js-*',
	];

	/** At-rules dont le contenu est une liste de règles à trier. */
	private const GROUPS = ['media', 'supports', 'layer', 'container', 'document', '-moz-document', 'scope'];

	/**
	 * Classes, identifiants et balises présents dans la page.
	 *
	 * Null si une expression échoue (limite de PCRE sur une page très lourde) : la page
	 * paraîtrait sans classes, et presque tout le CSS serait retiré.
	 *
	 * @return array{class: array<string, true>, id: array<string, true>, tag: array<string, true>, prefix: array<string, true>}|null
	 */
	public static function tokens(string $html): ?array
	{
		$tokens = ['class' => [], 'id' => [], 'tag' => []];

		// Attributs class, y compris dans du code en ligne (modèles HTML écrits dans un script : class=\"…\").
		if (($count = preg_match_all('#\bclass\s*=\s*\\\\?(["\'])(.*?)\\\\?\1#is', $html, $matches)) === false) {
			return null;
		}
		if ($count > 0) {
			foreach ($matches[2] as $value) {
				foreach (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
					$tokens['class'][$class] = true;
				}
			}
		}

		// Classes ajoutées par le code en ligne : classList.add('x'), addClass('x y'), toggleClass('x').
		if (preg_match_all('#(?:classList\.(?:add|toggle|replace)|(?:add|toggle)Class)\(\s*(["\'])([^"\']+)\1#', $html, $matches) > 0) {
			foreach ($matches[2] as $value) {
				foreach (preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $class) {
					$tokens['class'][$class] = true;
				}
			}
		}

		if (($count = preg_match_all('#\bid\s*=\s*\\\\?(["\'])(.*?)\\\\?\1#is', $html, $matches)) === false) {
			return null;
		}
		if ($count > 0) {
			foreach ($matches[2] as $id) {
				$tokens['id'][trim($id)] = true;
			}
		}

		if (preg_match_all('#<([a-zA-Z][a-zA-Z0-9-]*)#', $html, $matches) > 0) {
			foreach ($matches[1] as $tag) {
				$tokens['tag'][strtolower($tag)] = true;
			}
		}

		// Scripts locaux de la page : les classes qu'ils ajoutent ou les éléments qu'ils créent
		// (onglets transformés en accordéon, barres, fenêtres…) y sont écrits entre guillemets.
		$tokens['prefix'] = [];
		if (preg_match_all('#<script\b[^>]*\b(?:data-celeris-src|src)\s*=\s*["\']([^"\']+)["\']#i', $html, $matches) > 0) {
			foreach (array_unique($matches[1]) as $src) {
				[$names, $prefixes] = self::scriptTokens(html_entity_decode($src, ENT_QUOTES));
				$tokens['class'] += $names;
				$tokens['id']    += $names;
				// Éléments créés par le script (createElement('table'), '<table>'…).
				foreach ($names as $name => $true) {
					$tokens['tag'][strtolower((string) $name)] = true;
				}
				$tokens['prefix'] += $prefixes;
			}
		}

		return $tokens;
	}

	/** Taille maximale d'un script lu pour y relever les classes (octets). */
	private const MAX_SCRIPT = 2097152;

	/**
	 * Noms de classes écrits entre guillemets dans un script local, et préfixes
	 * (chaîne terminée par « _ » ou « - », complétée par le script : 'state_' + état).
	 * Mémorisés par fichier et par version du fichier.
	 *
	 * @return array{0: array<string, true>, 1: array<string, true>}
	 */
	private static function scriptTokens(string $src): array
	{
		static $memo = [];

		$path = LocalFile::pathFromUrl($src);
		if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'js') {
			return [[], []];
		}

		$size = (int) filesize($path);
		$key  = 'celeris_rucss_js_' . md5($path . '|' . (int) filemtime($path) . '|' . $size);
		if (isset($memo[$key])) {
			return $memo[$key];
		}

		$cached = get_transient($key);
		if (is_array($cached) && count($cached) === 2) {
			return $memo[$key] = $cached;
		}

		$names    = [];
		$prefixes = [];
		$code     = $size > 0 && $size <= self::MAX_SCRIPT ? (string) file_get_contents($path) : '';

		if ($code !== '' && preg_match_all('#(["\'])([a-zA-Z_][a-zA-Z0-9_ -]{0,80})\1#', $code, $matches) > 0) {
			foreach ($matches[2] as $literal) {
				foreach (preg_split('/\s+/', $literal, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
					if (preg_match('/[_-]$/', $word) === 1 && strlen($word) >= 3) {
						$prefixes[$word] = true;
					} else {
						$names[$word] = true;
					}
				}
			}
		}

		$result = [$names, $prefixes];
		set_transient($key, $result, WEEK_IN_SECONDS);

		return $memo[$key] = $result;
	}

	/**
	 * Liste de sécurité complète : valeurs par défaut, réglage et modules de compatibilité.
	 *
	 * @param list<string> $custom
	 * @return list<string>
	 */
	public static function safelist(array $custom = []): array
	{
		/**
		 * Classes et identifiants dont les règles sont toujours gardées (« * » final : préfixe).
		 *
		 * @param list<string> $safelist
		 */
		$automatic = array_map('strval', (array) apply_filters('celeris_rucss_safelist', self::DEFAULT_SAFELIST));

		$list = [];
		foreach (array_merge($automatic, $custom) as $entry) {
			$entry = ltrim(trim($entry), '.#');
			if ($entry !== '') {
				$list[] = $entry;
			}
		}

		return array_values(array_unique($list));
	}

	/**
	 * Valeurs de la liste de sécurité ajoutées automatiquement (pour l'administration).
	 *
	 * @return list<string>
	 */
	public static function automaticSafelist(): array
	{
		return self::safelist();
	}

	/**
	 * Règles de la feuille utiles à la page, ou null (feuille trop grande ou illisible).
	 *
	 * @param array{class: array<string, true>, id: array<string, true>, tag: array<string, true>} $tokens
	 * @param list<string> $safelist
	 */
	public static function reduce(string $css, array $tokens, array $safelist): ?string
	{
		if (strlen($css) > self::MAX_SIZE) {
			return null;
		}

		$position = 0;
		$nodes    = self::parse($css, $position, false);
		if ($nodes === null) {
			return null;
		}

		$exact  = [];
		// Préfixes relevés dans les scripts de la page ('state_' + état…).
		$prefix = array_map('strval', array_keys($tokens['prefix'] ?? []));
		foreach ($safelist as $entry) {
			if (str_ends_with($entry, '*')) {
				$prefix[] = substr($entry, 0, -1);
			} else {
				$exact[$entry] = true;
			}
		}

		$used = self::render($nodes, $tokens, $exact, $prefix);

		// Garde-fou : accolades équilibrées, rien qui ferme le bloc <style>.
		if (substr_count($used, '{') !== substr_count($used, '}') || stripos($used, '</style') !== false) {
			return null;
		}

		return $used;
	}

	/**
	 * Découpe une feuille (déjà minifiée, sans commentaires) en nœuds :
	 * ['rule', sélecteurs, déclarations], ['group', prélude, enfants] ou ['raw', texte].
	 *
	 * @return list<array{0: string, 1: mixed, 2?: mixed}>|null
	 */
	private static function parse(string $css, int &$i, bool $nested): ?array
	{
		$nodes  = [];
		$length = strlen($css);

		while ($i < $length) {
			// Espaces et points-virgules isolés.
			while ($i < $length && (ctype_space($css[$i]) || $css[$i] === ';')) {
				++$i;
			}
			if ($i >= $length) {
				break;
			}

			if ($css[$i] === '}') {
				if (!$nested) {
					return null; // Accolade fermante orpheline : feuille mal formée.
				}
				++$i;
				return $nodes;
			}

			$start = $i;
			$end   = self::scanUntil($css, $i, ['{', ';', '}']);
			if ($end === null) {
				// Dernière déclaration sans fin : conservée telle quelle.
				$nodes[] = ['raw', substr($css, $start)];
				$i       = $length;
				break;
			}

			$prelude = trim(substr($css, $start, $end - $start));

			if ($css[$end] !== '{') {
				// At-rule sans bloc (@import, @charset, @layer a, b;) : conservée.
				$nodes[] = ['raw', $prelude . ';'];
				$i       = $css[$end] === ';' ? $end + 1 : $end;
				continue;
			}

			$i = $end + 1;

			if ($prelude !== '' && $prelude[0] === '@') {
				$name = strtolower((string) preg_replace('/^@([a-zA-Z-]+).*$/s', '$1', $prelude));
				if (in_array($name, self::GROUPS, true)) {
					$children = self::parse($css, $i, true);
					if ($children === null) {
						return null;
					}
					$nodes[] = ['group', $prelude, $children];
					continue;
				}
			}

			// Bloc à garder entier (@font-face, @keyframes…) ou règle : jusqu'à l'accolade correspondante.
			$close = self::blockEnd($css, $i);
			if ($close === null) {
				return null;
			}

			$body = substr($css, $i, $close - $i);
			$i    = $close + 1;

			if (($prelude !== '' && $prelude[0] === '@') || str_contains($body, '{')) {
				// At-rule de contenu ou règle imbriquée (CSS nesting) : conservée telle quelle.
				$nodes[] = ['raw', $prelude . '{' . $body . '}'];
			} else {
				$nodes[] = ['rule', $prelude, $body];
			}
		}

		return $nested ? null : $nodes;
	}

	/**
	 * Position du premier caractère cherché hors chaînes, parenthèses et crochets.
	 *
	 * @param list<string> $stops
	 */
	private static function scanUntil(string $css, int $i, array $stops): ?int
	{
		$length = strlen($css);
		$depth  = 0;

		for (; $i < $length; ++$i) {
			$char = $css[$i];

			if ($char === '\\') {
				++$i;
				continue;
			}
			if ($char === '"' || $char === "'") {
				$i = self::stringEnd($css, $i);
				continue;
			}
			if ($char === '(' || $char === '[') {
				++$depth;
				continue;
			}
			if (($char === ')' || $char === ']') && $depth > 0) {
				--$depth;
				continue;
			}
			if ($depth === 0 && in_array($char, $stops, true)) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * Position de l'accolade fermant le bloc ouvert juste avant $i.
	 */
	private static function blockEnd(string $css, int $i): ?int
	{
		$length = strlen($css);
		$depth  = 1;

		for (; $i < $length; ++$i) {
			$char = $css[$i];

			if ($char === '\\') {
				++$i;
			} elseif ($char === '"' || $char === "'") {
				$i = self::stringEnd($css, $i);
			} elseif ($char === '{') {
				++$depth;
			} elseif ($char === '}' && --$depth === 0) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * Position du guillemet fermant la chaîne ouverte en $i.
	 */
	private static function stringEnd(string $css, int $i): int
	{
		$quote  = $css[$i];
		$length = strlen($css);

		for (++$i; $i < $length; ++$i) {
			if ($css[$i] === '\\') {
				++$i;
			} elseif ($css[$i] === $quote) {
				return $i;
			}
		}

		return $length;
	}

	/**
	 * @param list<array{0: string, 1: mixed, 2?: mixed}> $nodes
	 * @param array{class: array<string, true>, id: array<string, true>, tag: array<string, true>} $tokens
	 * @param array<string, true> $exact
	 * @param list<string> $prefix
	 */
	private static function render(array $nodes, array $tokens, array $exact, array $prefix): string
	{
		$out = '';

		foreach ($nodes as $node) {
			if ($node[0] === 'raw') {
				$out .= $node[1];
			} elseif ($node[0] === 'group') {
				$inner = self::render($node[2], $tokens, $exact, $prefix);
				if ($inner !== '') {
					$out .= $node[1] . '{' . $inner . '}';
				}
			} elseif (self::ruleUsed((string) $node[1], $tokens, $exact, $prefix)) {
				$out .= $node[1] . '{' . $node[2] . '}';
			}
		}

		return $out;
	}

	/**
	 * Au moins un sélecteur de la liste peut s'appliquer à la page.
	 *
	 * @param array{class: array<string, true>, id: array<string, true>, tag: array<string, true>} $tokens
	 * @param array<string, true> $exact
	 * @param list<string> $prefix
	 */
	private static function ruleUsed(string $selectors, array $tokens, array $exact, array $prefix): bool
	{
		foreach (self::splitSelectors($selectors) as $selector) {
			if (self::selectorUsed($selector, $tokens, $exact, $prefix)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sélecteurs séparés par les virgules de premier niveau.
	 *
	 * @return list<string>
	 */
	private static function splitSelectors(string $selectors): array
	{
		$list  = [];
		$start = 0;
		$i     = 0;

		while (($comma = self::scanUntil($selectors, $i, [','])) !== null) {
			$list[] = substr($selectors, $start, $comma - $start);
			$start  = $comma + 1;
			$i      = $start;
		}
		$list[] = substr($selectors, $start);

		return $list;
	}

	/**
	 * @param array{class: array<string, true>, id: array<string, true>, tag: array<string, true>} $tokens
	 * @param array<string, true> $exact
	 * @param list<string> $prefix
	 */
	private static function selectorUsed(string $selector, array $tokens, array $exact, array $prefix): bool
	{
		$selector = trim($selector);
		if ($selector === '') {
			return true;
		}

		// Échappement numérique (\31 0…) : trop rare pour être décodé, la règle est gardée.
		if (preg_match('/\\\\[0-9a-fA-F]/', $selector) === 1) {
			return true;
		}

		// Caractères échappés (.md\:flex, .w-1\/2) : protégés, pour ne pas être pris pour une
		// pseudo-classe ou un combinateur ; rendus à la lecture des noms de classes.
		$selector = (string) preg_replace_callback('/\\\\(.)/su', static fn(array $m): string => "\x01" . bin2hex($m[1]) . "\x02", $selector);

		// Attributs ([type=…]) et pseudo-classes : ignorés, la règle est jugée sur le reste (prudent).
		$selector = (string) preg_replace('/\[[^\]]*\]/', '', $selector);
		do {
			$before   = $selector;
			$selector = (string) preg_replace('/::?[a-zA-Z-]+\([^()]*\)/', '', $selector);
		} while ($selector !== $before);
		$selector = (string) preg_replace('/::?[a-zA-Z-]+/', '', $selector);

		$name   = '((?:[a-zA-Z0-9_-]|[^\x00-\x7F]|\x01[0-9a-f]+\x02)+)';
		$decode = static fn(string $value): string => (string) preg_replace_callback('/\x01([0-9a-f]+)\x02/', static fn(array $m): string => (string) hex2bin($m[1]), $value);

		if (preg_match_all('/\.' . $name . '/', $selector, $matches) > 0) {
			foreach ($matches[1] as $class) {
				$class = $decode($class);
				if (!isset($tokens['class'][$class]) && !self::safe($class, $exact, $prefix)) {
					return false;
				}
			}
		}

		if (preg_match_all('/#' . $name . '/', $selector, $matches) > 0) {
			foreach ($matches[1] as $id) {
				$id = $decode($id);
				if (!isset($tokens['id'][$id]) && !self::safe($id, $exact, $prefix)) {
					return false;
				}
			}
		}

		// Balises : ce qui reste de chaque élément du sélecteur, une fois classes et identifiants retirés.
		$rest = (string) preg_replace('/[.#]' . $name . '/', '', $selector);
		foreach (preg_split('/[\s>+~]+/', $rest, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tag) {
			if (preg_match('/^[a-zA-Z][a-zA-Z0-9-]*$/', $tag) !== 1) {
				continue;
			}
			$tag = strtolower($tag);
			if (!isset($tokens['tag'][$tag]) && $tag !== 'html' && $tag !== 'body') {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, true> $exact
	 * @param list<string> $prefix
	 */
	private static function safe(string $name, array $exact, array $prefix): bool
	{
		if (isset($exact[$name])) {
			return true;
		}

		foreach ($prefix as $start) {
			if ($start === '' || str_starts_with($name, $start)) {
				return true;
			}
		}

		return false;
	}
}
