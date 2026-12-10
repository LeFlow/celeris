<?php
/**
 * Chargement des scripts : différé et retardé.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Deux techniques complémentaires :
 *
 * - Différer (defer) : les scripts se téléchargent sans bloquer l'affichage
 *   et s'exécutent une fois la page analysée. On passe par l'API de
 *   WordPress (stratégie « defer »), qui ne diffère un script que si tous
 *   ceux qui en dépendent peuvent l'être aussi : l'ordre est respecté.
 *
 * - Retarder : les scripts ne sont exécutés qu'à la première interaction
 *   du visiteur. Gain maximal sur les scores de vitesse, mais certains
 *   scripts doivent tourner tout de suite : des exclusions sont prévues.
 */
final class Scripts
{
	/** Poignées de jQuery, exclues du différé sauf demande explicite. */
	private const JQUERY_HANDLES = ['jquery', 'jquery-core', 'jquery-migrate'];

	/** Types de scripts exécutables (les autres — JSON, modèles… — ne sont pas touchés). */
	private const JS_TYPES = ['', 'text/javascript', 'application/javascript', 'text/ecmascript', 'application/ecmascript'];

	/** Attribut par lequel un script demande à ne jamais être retardé. */
	public const NO_DELAY_ATTRIBUTE = 'data-celeris-nodelay';

	/**
	 * Attributs par lesquels l'auteur d'un script demande aux outils de
	 * performance de ne pas le retarder ni le différer, reconnus à leur nom
	 * seul : un nom qui se termine par « no-delay », « nodelay », « no-defer »,
	 * « no-optimize », « nooptimize » ou « noptimize » (après un tiret ou en
	 * début de nom), par exemple data-no-delay, data-no-optimize ou
	 * data-<outil>-nooptimize. Posés notamment par des bannières de
	 * consentement sur les scripts qui doivent tourner dès l'arrivée.
	 * Aucune liste de noms d'outils : la règle vaut pour tout outil qui suit
	 * cette convention.
	 */
	private const NO_DELAY_NAME = '/(?:^|-)(?:no-?|n)(?:delay|defer|optimi[sz]e)$/i';

	/** Exemples affichés dans l'administration (« Toujours respectés »). */
	public const NO_DELAY_ATTRIBUTES = [
		self::NO_DELAY_ATTRIBUTE,
		'data-no-delay',
		'data-no-defer',
		'data-no-optimize',
		'data-noptimize',
		'data-…-nooptimize',
	];

	public static function register(): void
	{
		// Après tous les enregistrements de scripts du thème et des plugins.
		add_action('wp_enqueue_scripts', [self::class, 'applyDefer'], PHP_INT_MAX);
		// Scripts ajoutés pendant l'affichage (shortcodes, blocs) : avant l'impression du pied de page.
		add_action('wp_print_footer_scripts', [self::class, 'applyDefer'], 1);
		// Après les filtres des plugins qui ajoutent eux-mêmes async à leurs balises.
		add_filter('script_loader_tag', [self::class, 'keepAfterDeferredJquery'], PHP_INT_MAX, 2);
	}

	/** jQuery a été imprimé différé sur cette page. */
	private static bool $jqueryDeferred = false;

	/**
	 * jQuery différé : un script qui en dépend ne doit pas être « async ».
	 *
	 * Un script async s'exécute dès qu'il est téléchargé, sans attendre les
	 * scripts différés : quand jQuery est différé, un script async qui dépend
	 * de jQuery peut s'exécuter avant lui et échouer (« jQuery is not
	 * defined »). WordPress évite ce cas pour sa propre stratégie async, mais
	 * pas quand un plugin ajoute async lui-même à la balise (filtre
	 * script_loader_tag). L'attribut async est alors retiré et defer gardé :
	 * le script s'exécute dans l'ordre du document, après jQuery. Sans jQuery
	 * différé (jQuery bloquant), rien ne change.
	 *
	 * Seules les dépendances déclarées à WordPress sont prises en compte.
	 */
	public static function keepAfterDeferredJquery(mixed $tag, mixed $handle): mixed
	{
		if (!is_string($tag) || !is_string($handle)) {
			return $tag;
		}

		$opening = '#<script\b(?=[^>]*\bid=["\']' . preg_quote($handle, '#') . '-js["\'])[^>]*>#i';

		if ($handle === 'jquery-core') {
			self::$jqueryDeferred = preg_match($opening, $tag, $found) === 1 && preg_match('#(?<![\w-])defer(?![\w-])#i', $found[0]) === 1;
			return $tag;
		}

		if (!self::$jqueryDeferred || stripos($tag, 'async') === false || !self::dependsOnJquery($handle)) {
			return $tag;
		}

		return (string) preg_replace_callback(
			$opening,
			static function (array $match): string {
				$open = (string) preg_replace('#\s+async(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?(?=[\s>/])#i', '', $match[0]);
				return preg_match('#(?<![\w-])defer(?![\w-])#i', $open) === 1 ? $open : (string) preg_replace('#^<script\b#i', '<script defer', $open);
			},
			$tag,
			1
		);
	}

	/**
	 * Le script dépend de jQuery, directement ou par ses dépendances.
	 *
	 * @param array<string, true> $seen
	 */
	private static function dependsOnJquery(string $handle, array &$seen = []): bool
	{
		if (isset($seen[$handle])) {
			return false;
		}
		$seen[$handle] = true;

		$script = wp_scripts()->registered[$handle] ?? null;
		if ($script === null) {
			return false;
		}

		foreach ((array) $script->deps as $dependency) {
			if (in_array($dependency, self::JQUERY_HANDLES, true) || self::dependsOnJquery((string) $dependency, $seen)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Demande la stratégie « defer » pour les scripts éligibles.
	 */
	public static function applyDefer(): void
	{
		$settings = \Celeris\Recipes\Recipes::apply(Settings::get());

		if (empty($settings['defer_js']) || !Optimizer::isFrontRequest() || !Optimizer::optimizesScripts()) {
			return;
		}

		$scripts    = wp_scripts();
		$exclusions = (array) $settings['js_exclusions'];
		// jQuery différé et déjà demandé par la page : les scripts qui l'utilisent sans le déclarer sont placés après lui.
		$jqueryOnPage = !empty($settings['defer_jquery']) && wp_script_is('jquery', 'enqueued');

		foreach ($scripts->registered as $handle => $script) {
			// Alias (sans fichier) ou stratégie déjà choisie par l'auteur : on n'y touche pas.
			if (!is_string($script->src) || $script->src === '' || $scripts->get_data($handle, 'strategy')) {
				continue;
			}

			if (!$settings['defer_jquery'] && in_array($handle, self::JQUERY_HANDLES, true)) {
				continue;
			}

			if (self::matches($handle . ' ' . $script->src, $exclusions)) {
				continue;
			}

			// Outil de consentement : jamais différé, comme pour le retardement. Sinon une balise
			// de mesure asynchrone pourrait s'exécuter avant lui et partir sans consentement.
			if (\Celeris\Consent::isConsentScript((string) $script->src, $handle . '-js')) {
				continue;
			}

			if ($jqueryOnPage && self::usesUndeclaredJquery($handle, $script, $scripts)) {
				$script->deps[] = 'jquery';
			}

			$scripts->add_data($handle, 'strategy', 'defer');
		}
	}

	/** Taille maximale d'un fichier lu pour y chercher jQuery (octets). */
	private const MAX_SCAN_SIZE = 524288;

	/**
	 * Script du site qui utilise jQuery sans le déclarer comme dépendance.
	 *
	 * Un oubli fréquent dans les thèmes enfants et les extensions maison
	 * (wp_enqueue_script(…, array(), …) au lieu de array('jquery')) : sans
	 * conséquence tant que jQuery est chargé de façon bloquante, mais avec
	 * « Différer aussi jQuery », un tel script placé avant jQuery s'exécute
	 * avant lui et échoue (« jQuery is not defined »). jQuery est alors ajouté
	 * à ses dépendances : WordPress l'imprime après jQuery, ses propres
	 * dépendants restant après lui. Comme pour le code jQuery écrit dans la
	 * page (deferInline()).
	 *
	 * Prudence : seulement pour un fichier local qui nomme jQuery, et
	 * seulement si la page charge déjà jQuery (jamais de jQuery ajouté à une
	 * page qui ne l'utilisait pas).
	 */
	private static function usesUndeclaredJquery(string $handle, \_WP_Dependency $script, \WP_Scripts $scripts): bool
	{
		if (in_array($handle, self::JQUERY_HANDLES, true) || self::dependsOnJquery($handle)) {
			return false;
		}

		// Adresse complète, comme WordPress l'imprimera (WP_Scripts::do_item()).
		$src = (string) $script->src;
		if (preg_match('#^(https?:)?//#i', $src) !== 1 && !($scripts->content_url && str_starts_with($src, $scripts->content_url))) {
			$src = $scripts->base_url . $src;
		}

		$path = LocalFile::pathFromUrl($src);
		if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'js') {
			return false;
		}

		static $memo = [];
		$key = $path . '|' . (int) @filemtime($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if (!isset($memo[$key])) {
			$size        = (int) @filesize($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$code        = $size > 0 && $size <= self::MAX_SCAN_SIZE ? file_get_contents($path) : false;
			$memo[$key]  = is_string($code) && preg_match('/(?<![\w$.])jQuery\b/', $code) === 1;
		}

		return $memo[$key];
	}

	/**
	 * Retarde les scripts de la page jusqu'à la première interaction.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function delay(string $html, array $settings): string
	{
		if (empty($settings['delay_js']) || stripos($html, '<script') === false || !Optimizer::optimizesScripts()) {
			return $html;
		}

		$exclusions = array_merge(
			(array) $settings['delay_js_exclusions'],
			self::requiredDelayExclusions(),
			// Exclusions de confort des modules (thèmes…) : désactivables pour retarder davantage.
			!empty($settings['delay_js_module_exclusions']) ? self::automaticDelayExclusions($html) : []
		);
		// Scripts de consentement déclarés à WordPress : leurs réglages et leur code en ligne ne sont pas retardés non plus.
		$consentHandles = \Celeris\Consent::handles($html);
		$processor  = new \WP_HTML_Tag_Processor($html);
		$delayed    = 0;
		// Analyse de l'assistant de compatibilité : scripts repérés, certains gardés non retardés.
		$probe      = \Celeris\Recipes\Assistant::isProbing();

		$nested = 0;

		while ($processor->next_tag(['tag_closers' => 'visit'])) {
			$tag = $processor->get_tag();

			// Scripts d'un <template> (cloné plus tard par un script) ou d'un <svg> : on n'y touche pas.
			if ($tag === 'TEMPLATE' || $tag === 'SVG') {
				$nested += $processor->is_tag_closer() ? -1 : 1;
				$nested  = max(0, $nested);
				continue;
			}

			if ($tag !== 'SCRIPT' || $processor->is_tag_closer() || $nested > 0) {
				continue;
			}

			$type = strtolower(trim((string) $processor->get_attribute('type')));

			if (!in_array($type, self::JS_TYPES, true)) {
				continue; // JSON, module, speculationrules, modèles…
			}

			// nomodule : un navigateur récent ne l'exécute pas et ne signale jamais sa fin, ce qui bloquerait la suite.
			if ($processor->get_attribute('nomodule') !== null || self::asksNoDelay($processor)) {
				continue;
			}

			$src  = $processor->get_attribute('src');
			$src  = is_string($src) ? $src : '';
			$id   = (string) $processor->get_attribute('id');
			$code = $src === '' ? $processor->get_modifiable_text() : '';

			if (self::matches($src . ' ' . $id . ' ' . $code, $exclusions)) {
				continue;
			}

			// Bannière de consentement (RGPD) : jamais retardée, quelle que soit l'extension.
			if (\Celeris\Consent::isConsentScript($src, $id, $code)) {
				continue;
			}

			// Réglages et code en ligne d'un script de consentement (<handle>-js-extra, -before, -after).
			if ($consentHandles !== [] && preg_match('/^(.+)-js-(?:extra|before|after)$/', $id, $handle) === 1 && isset($consentHandles[$handle[1]])) {
				continue;
			}

			// Script vide écrit dans la page : sans effet, jamais proposé par l'assistant.
			$probing = $probe && ($src !== '' || trim($code) !== '');
			$keyword = $probing ? self::probeKeyword($src, $id, $code) : '';
			if ($probing && \Celeris\Recipes\Assistant::keeps($keyword)) {
				continue;
			}

			$processor->set_attribute('type', 'celeris/delay');
			$processor->set_attribute('data-celeris-delay', self::delayToken());
			if ($probing) {
				$processor->set_attribute('data-celeris-probe', \Celeris\Recipes\Assistant::hash($keyword));
				$processor->set_attribute('data-celeris-probe-keyword', $keyword);
			}
			if ($type !== '') {
				$processor->set_attribute('data-celeris-type', $type);
			}

			if ($src !== '') {
				$processor->set_attribute('data-celeris-src', $src);
				$processor->remove_attribute('src');
			}

			++$delayed;
		}

		if ($delayed === 0) {
			return $html;
		}

		return self::injectLoader($processor->get_updated_html(), (int) $settings['delay_js_timeout']);
	}

	/** Noms trop courants pour désigner un script écrit dans la page. */
	private const COMMON_NAMES = [
		'function', 'document', 'window', 'undefined', 'addEventListener', 'removeEventListener', 'DOMContentLoaded',
		'getElementById', 'getElementsByClassName', 'getElementsByTagName', 'querySelector', 'querySelectorAll',
		'createElement', 'appendChild', 'insertBefore', 'setAttribute', 'getAttribute', 'removeAttribute', 'classList',
		'prototype', 'navigator', 'userAgent', 'localStorage', 'sessionStorage', 'location', 'parentNode', 'innerHTML',
		'textContent', 'setTimeout', 'setInterval', 'className', 'readyState', 'documentElement', 'stringify', 'hasOwnProperty',
		'Object', 'return', 'typeof', 'instanceof', 'length', 'jQuery', 'replace', 'indexOf', 'forEach', 'push',
	];

	/**
	 * Mot-clé qui désigne un script dans « Scripts jamais retardés » (assistant de
	 * compatibilité) : chemin du fichier (avec le domaine s'il vient d'un autre site),
	 * sinon identifiant de la balise, sinon le nom le plus long et le plus
	 * particulier du code écrit dans la page. Toujours le même pour un même script.
	 */
	public static function probeKeyword(string $src, string $id, string $code): string
	{
		if ($src !== '') {
			$parts   = wp_parse_url(html_entity_decode($src));
			$path    = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
			$host    = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
			$site    = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
			$keyword = ($host !== '' && $host !== $site ? $host : '') . $path;

			return self::cleanKeyword($keyword !== '' ? $keyword : strtok($src, '?'));
		}

		if ($id !== '') {
			return self::cleanKeyword($id);
		}

		$best = '';
		if (preg_match_all('/[A-Za-z_$][\w$]{5,40}/', substr($code, 0, 4000), $names) > 0) {
			foreach ($names[0] as $name) {
				if (strlen($name) > strlen($best) && !in_array($name, self::COMMON_NAMES, true)) {
					$best = $name;
				}
			}
		}

		if ($best === '') {
			$best = (string) strtok(trim($code), "\r\n");
		}

		return self::cleanKeyword($best !== '' ? substr($best, 0, 60) : 'inline');
	}

	/**
	 * Mot-clé utilisable dans les réglages (sans < > ", 200 caractères au plus).
	 */
	private static function cleanKeyword(string|false $keyword): string
	{
		$keyword = trim(str_replace(['<', '>', '"'], '', (string) $keyword));

		return $keyword === '' ? 'script' : substr($keyword, 0, 200);
	}

	/**
	 * Le script demande à ne pas être retardé (attribut dont le nom suit la
	 * convention de NO_DELAY_NAME).
	 */
	/**
	 * Même convention qu'asksNoDelay() pour des attributs lus en texte (étape des scripts en ligne,
	 * faite par expression régulière) : nom selon NO_DELAY_NAME, valeur autre que « 0 » / « false »,
	 * ou nomodule.
	 */
	private static function attributesAskNoDelay(string $attributes): bool
	{
		if (preg_match_all('#(?<=[\s"\'])([^\s=/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?#', ' ' . $attributes, $found, PREG_SET_ORDER) === false) {
			return true;
		}

		foreach ($found as $attribute) {
			$name = strtolower($attribute[1]);
			if ($name === 'nomodule') {
				return true;
			}
			if (preg_match(self::NO_DELAY_NAME, $name) !== 1) {
				continue;
			}
			$value = strtolower(trim(($attribute[2] ?? '') . ($attribute[3] ?? '') . ($attribute[4] ?? '')));
			if (!in_array($value, ['0', 'false'], true)) {
				return true;
			}
		}

		return false;
	}

	private static function asksNoDelay(\WP_HTML_Tag_Processor $processor): bool
	{
		foreach ($processor->get_attribute_names_with_prefix('') ?? [] as $name) {
			if (preg_match(self::NO_DELAY_NAME, (string) $name) !== 1) {
				continue;
			}

			$value = $processor->get_attribute((string) $name);
			// Présent (valeur vide ou true), sauf valeur explicite « 0 » / « false ».
			if ($value !== null && !in_array(strtolower(trim(is_string($value) ? $value : '')), ['0', 'false'], true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Scripts en ligne qui utilisent jQuery, quand jQuery est différé.
	 *
	 * Un script en ligne s'exécute à sa place, pendant la lecture de la page :
	 * avant jQuery différé, il échouerait (« jQuery is not defined »). C'est
	 * le cas de code écrit par des thèmes et des plugins, et de WordPress lui-
	 * même (« jQuery.uiBackCompat », avant jQuery UI). Ces scripts deviennent
	 * des scripts différés au même endroit (adresse data:) : les scripts
	 * différés s'exécutent dans l'ordre du document, donc après jQuery et
	 * avant les scripts différés qui les suivent, comme prévu par leur auteur.
	 *
	 * Seulement si jQuery est réellement différé sur la page.
	 *
	 * jQuery lui-même retardé (scripts retardés jusqu'au premier geste) : le
	 * chargeur exécute d'abord les scripts ordinaires, puis ceux marqués
	 * « defer », comme le navigateur. Un script en ligne retardé qui utilise
	 * jQuery reçoit donc l'attribut defer : il garde sa place, après jQuery.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function deferInline(string $html, array $settings): string
	{
		if (empty($settings['defer_js']) || empty($settings['defer_jquery']) || !Optimizer::optimizesScripts()) {
			return $html;
		}

		// jQuery différé sur cette page (balise de WordPress, id « jquery-core-js »).
		if (preg_match('#<script\b(?=[^>]*\bid=["\']jquery-core-js["\'])(?=[^>]*\bdefer\b)[^>]*>#i', $html, $jquery) !== 1) {
			return $html;
		}
		$jqueryDelayed = stripos($jquery[0], 'celeris/delay') !== false;

		// Commentaires et zones de texte reconnus en premier et laissés tels quels : un « <script »
		// écrit dedans n'est jamais pris pour une balise (il absorberait la suite de la page).
		return preg_replace_callback(
			'#<!--.*?(?:-->|\z)|<textarea\b.*?(?:</textarea\s*>|\z)|<script\b((?:[^>"\'<]|"[^"<]*+"|\'[^\'<]*+\')*)>(.*?)</script>#is',
			static function (array $match) use ($jqueryDelayed): string {
				if (!isset($match[2])) {
					return $match[0];
				}
				[$tag, $attributes, $code] = $match;

				// Script externe, vide, ou demandant à rester tel quel.
				if (
					trim($code) === ''
					|| preg_match('#\b(?:data-celeris-)?src\s*=#i', $attributes) === 1
					|| self::attributesAskNoDelay($attributes)
				) {
					return $tag;
				}

				// Script d'une bannière de consentement : jamais déplacé ni transformé.
				$id = preg_match('#(?<![\w-])id\s*=\s*(["\']?)([^"\'\s>]*)\1#i', $attributes, $idFound) === 1 ? $idFound[2] : '';
				if (\Celeris\Consent::isConsentScript('', $id, $code)) {
					return $tag;
				}

				// Code qui utilise jQuery : jQuery( jQuery. $( $.
				if (preg_match('#\bjQuery\s*[(.]|(?<![\w$])\$\s*[(.]#', $code) !== 1) {
					return $tag;
				}

				// « type » seul (pas data-celeris-type, posé par le retardement).
				$type = preg_match('#(?<![\w-])type\s*=\s*(["\']?)([^"\'\s>]*)\1#i', $attributes, $found) === 1 ? strtolower(trim($found[2])) : '';

				// Script retardé : placé après jQuery par le chargeur (attribut defer).
				if ($type === 'celeris/delay') {
					return $jqueryDelayed && preg_match('#(?<![\w-])defer(?![\w-])#i', $attributes) !== 1
						? '<script' . rtrim($attributes) . ' defer>' . $code . '</script>'
						: $tag;
				}

				// jQuery retardé et ce script non : rien ne peut le placer après jQuery.
				if ($jqueryDelayed || !in_array($type, self::JS_TYPES, true)) {
					return $tag;
				}

				return '<script' . rtrim($attributes) . ' defer src="data:text/javascript;base64,' . base64_encode($code) . '"></script>';
			},
			$html
		) ?? $html;
	}

	/**
	 * Exclusions du retardement ajoutées par les modules de compatibilité pour
	 * garder un affichage normal sans interaction (scripts d'un thème qui
	 * placent ou révèlent le haut de page…). Elles peuvent être désactivées
	 * (réglage « delay_js_module_exclusions ») : plus de scripts retardés,
	 * au prix d'éléments inactifs jusqu'au premier geste du visiteur.
	 *
	 * @param string $html Page en cours de traitement : un module peut limiter ses
	 *                     exclusions aux pages qui en ont besoin. Vide (administration) :
	 *                     toutes les exclusions possibles sont renvoyées.
	 * @return list<string>
	 */
	public static function automaticDelayExclusions(string $html = ''): array
	{
		/**
		 * Mots-clés des scripts jamais retardés (exclusions désactivables).
		 *
		 * @param list<string> $exclusions
		 * @param string       $html       Page traitée, ou chaîne vide (liste affichée dans l'administration).
		 */
		return array_values(array_map('strval', (array) apply_filters('celeris_delay_js_exclusions', [], $html)));
	}

	/**
	 * Exclusions du retardement toujours appliquées : obligations légales ou
	 * fonctionnement indispensable (bannière de consentement…).
	 *
	 * @return list<string>
	 */
	public static function requiredDelayExclusions(): array
	{
		/**
		 * Mots-clés des scripts jamais retardés, quel que soit le réglage des exclusions automatiques.
		 *
		 * @param list<string> $exclusions
		 */
		return array_values(array_map('strval', (array) apply_filters('celeris_delay_js_required_exclusions', [])));
	}

	/**
	 * Ajoute le chargeur juste avant </head>.
	 */
	/**
	 * Jeton des scripts retardés, tiré au hasard pour chaque page générée : delay.js n'exécute que
	 * les scripts qui le portent. Un texte injecté dans la page (commentaire mal filtré par une
	 * extension…) sous la forme <script type="celeris/delay"> ne peut pas le connaître : il reste
	 * inerte au lieu d'être exécuté au premier geste.
	 */
	private static function delayToken(): string
	{
		static $token = null;

		return $token ??= bin2hex(random_bytes(8));
	}

	private static function injectLoader(string $html, int $timeout): string
	{
		static $loader = null;

		// Inséré dans chaque page : commentaires et indentation retirés (le fichier source reste lisible).
		// delay.js ne contient aucune chaîne ressemblant à un commentaire.
		$loader ??= (string) preg_replace(
			['#/\*.*?\*/#s', '#^\s*//.*\R#m', '#^[ \t]+#m', '#\R{2,}#'],
			['', '', '', "\n"],
			(string) file_get_contents(CELERIS_CACHE_PATH . 'assets/delay.js')
		);

		$tag = sprintf(
			'<script id="celeris-delay-js" %s data-timeout="%d" data-token="%s">%s</script>',
			self::NO_DELAY_ATTRIBUTE,
			$timeout,
			self::delayToken(),
			$loader
		);

		$withLoader = Html::beforeHeadEnd($html, $tag);
		if ($withLoader !== null) {
			return $withLoader;
		}

		// Sans </head> (balise facultative en HTML) : après l'ouverture de <head> ou après le doctype,
		// jamais avant lui (la page passerait en mode de compatibilité, mise en page changée).
		if (preg_match('#<head[^>]*>|<!doctype[^>]*>#i', $html, $match, PREG_OFFSET_CAPTURE) === 1) {
			return substr_replace($html, $tag, (int) $match[0][1] + strlen($match[0][0]), 0);
		}

		return $tag . $html;
	}

	/**
	 * Le texte contient l'un des mots-clés.
	 *
	 * @param list<string> $keywords
	 */
	private static function matches(string $haystack, array $keywords): bool
	{
		foreach ($keywords as $keyword) {
			if ($keyword !== '' && stripos($haystack, $keyword) !== false) {
				return true;
			}
		}

		return false;
	}
}
