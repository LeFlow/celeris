<?php
/**
 * Catalogue des recettes de compatibilité.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Recipes;

defined('ABSPATH') || exit;

/**
 * Une recette est une liste de mots-clés livrée dans le plugin (dossier
 * recipes/, un fichier JSON par recette), proposée dans l'administration
 * quand le plugin ou le thème concerné est présent, et activée par
 * l'utilisateur. Elle ne contient que des données : elle complète des
 * réglages existants, jamais le cache des pages ni les cookies (sécurité :
 * modules de compatibilité, src/Compat/).
 *
 * Le catalogue n'est lu que dans l'administration et lors du calcul des
 * ajouts (Recipes::compile) : le site public ne lit jamais ces fichiers.
 */
final class Catalog
{
	/** Champs qu'une recette peut compléter, et motif de chaque valeur. */
	public const FIELDS = [
		'delay_js_exclusions' => '/^[^<>"]{1,200}$/',
		'js_exclusions'       => '/^[^<>"]{1,200}$/',
		'css_exclusions'      => '/^[^<>"]{1,200}$/',
		'css_async'           => '/^[^<>"]{1,200}$/',
		'lazyload_exclusions' => '/^[^<>"]{1,200}$/',
		'rucss_safelist'      => '/^[.#]?[A-Za-z0-9_\-:\/]{1,100}\*?$/',
		'lazy_render_markers' => '/^[^<>]{3,100}$/',
	];

	public const TYPES = ['plugin', 'theme', 'service'];

	/**
	 * Effet de la recette sur la vitesse, affiché à côté de son nom :
	 * faster (la page s'affiche plus tôt), light (coût négligeable),
	 * slower (des scripts s'exécutent pendant le chargement : moins de gain).
	 */
	public const SPEEDS = ['faster', 'light', 'slower'];

	/**
	 * Champs qui ne peuvent pas dépendre du contenu de la page : ils servent
	 * avant que la page soit écrite (scripts différés) ou par un filtre sans page.
	 */
	public const PAGE_INDEPENDENT_FIELDS = ['js_exclusions', 'lazy_render_markers'];

	/** Mots-clés trop larges : ils excluraient presque tout. */
	private const TOO_BROAD = ['jquery', 'js', 'css', 'wp-content', 'wp-includes', 'script', 'min', '.js', '.css', '/'];

	/** @var array<string, array<string, mixed>>|null */
	private static ?array $recipes = null;

	/** @var array<string, list<string>> Fichier => erreurs. */
	private static array $errors = [];

	/**
	 * Recettes valides, par identifiant.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array
	{
		if (self::$recipes !== null) {
			return self::$recipes;
		}

		self::$errors = [];
		$raw          = [];

		foreach (glob(self::directory() . '*.json') ?: [] as $file) {
			$data = json_decode((string) file_get_contents($file), true);
			if (!is_array($data)) {
				self::$errors[basename($file)] = ['invalid JSON'];
				continue;
			}
			$raw[basename($file)] = $data;
		}

		/**
		 * Recettes ajoutées par un développeur (même format que les fichiers JSON).
		 *
		 * @param list<array<string, mixed>> $recipes
		 */
		foreach ((array) apply_filters('celeris_recipes', []) as $index => $data) {
			if (is_array($data)) {
				$raw['filter#' . $index] = $data;
			}
		}

		$recipes = [];
		foreach ($raw as $source => $data) {
			$errors = self::validate($data);
			if ($errors === [] && isset($recipes[$data['id']])) {
				$errors = ['duplicate id ' . $data['id']];
			}
			if ($errors !== []) {
				self::$errors[$source] = $errors;
				continue;
			}
			$recipes[$data['id']] = self::normalize($data);
		}

		uasort($recipes, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

		return self::$recipes = $recipes;
	}

	/**
	 * Recettes refusées (fichier => erreurs), pour l'administration.
	 *
	 * @return array<string, list<string>>
	 */
	public static function errors(): array
	{
		self::all();

		return self::$errors;
	}

	/**
	 * Oublie le catalogue lu (tests, filtre ajouté après coup).
	 */
	public static function reset(): void
	{
		self::$recipes = null;
		self::$errors  = [];
	}

	public static function directory(): string
	{
		return dirname(__DIR__, 2) . '/recipes/';
	}

	/**
	 * Erreurs d'une recette (liste vide : recette valide). Sans fonction de
	 * WordPress : utilisée aussi par tools/check-recipes.php.
	 *
	 * @param array<string, mixed> $data
	 * @return list<string>
	 */
	public static function validate(array $data): array
	{
		$errors  = [];
		$allowed = ['id', 'type', 'name', 'detect', 'verified', 'summary', 'without', 'speed', 'adds', 'wp_rocket', 'pages_containing'];

		foreach (array_diff(array_keys($data), $allowed) as $key) {
			$errors[] = 'unknown key ' . $key;
		}

		$id = $data['id'] ?? null;
		if (!is_string($id) || preg_match('/^[a-z0-9][a-z0-9-]{1,63}$/', $id) !== 1) {
			$errors[] = 'id: lowercase letters, digits and dashes';
		}

		$type = $data['type'] ?? null;
		if (!in_array($type, self::TYPES, true)) {
			$errors[] = 'type: ' . implode(', ', self::TYPES);
		}

		foreach (['name' => 80, 'summary' => 300] as $key => $max) {
			$value = $data[$key] ?? null;
			if (!is_string($value) || trim($value) === '' || strlen($value) > $max) {
				$errors[] = $key . ': text of 1 to ' . $max . ' characters';
			}
		}

		// Facultatifs pour les recettes d'un développeur, exigés pour les recettes livrées (tools/check-recipes.php).
		$without = $data['without'] ?? null;
		if ($without !== null && (!is_string($without) || trim($without) === '' || strlen($without) > 300)) {
			$errors[] = 'without: text of 1 to 300 characters';
		}
		if (isset($data['speed']) && !in_array($data['speed'], self::SPEEDS, true)) {
			$errors[] = 'speed: ' . implode(', ', self::SPEEDS);
		}

		$detect = $data['detect'] ?? null;
		if ($type === 'service') {
			if ($detect !== null) {
				$errors[] = 'detect: not allowed for a service';
			}
		} elseif (!is_array($detect) || count($detect) !== 1) {
			$errors[] = 'detect: exactly one of plugin, theme';
		} elseif ($type === 'plugin' && (!is_string($detect['plugin'] ?? null) || preg_match('#^[a-z0-9_.-]+/[a-z0-9_.-]+\.php$#i', $detect['plugin']) !== 1)) {
			$errors[] = 'detect.plugin: folder/main-file.php';
		} elseif ($type === 'theme' && (!is_string($detect['theme'] ?? null) || preg_match('/^[a-z0-9_.-]+$/i', $detect['theme']) !== 1)) {
			$errors[] = 'detect.theme: theme folder name';
		}

		$verified = $data['verified'] ?? null;
		if (
			!is_array($verified)
			|| !is_string($verified['date'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $verified['date']) !== 1
			|| !is_string($verified['source'] ?? null) || trim($verified['source']) === ''
			|| ($type !== 'service' && (!is_string($verified['version'] ?? null) || preg_match('/^\d+(\.\d+)*$/', $verified['version']) !== 1))
		) {
			$errors[] = 'verified: date (YYYY-MM-DD), source, and version for a plugin or theme';
		}

		$adds = $data['adds'] ?? null;
		if (!is_array($adds) || $adds === []) {
			$errors[] = 'adds: at least one field';
		} else {
			foreach ($adds as $field => $values) {
				if (!isset(self::FIELDS[$field])) {
					$errors[] = 'adds: field not allowed ' . $field;
					continue;
				}
				if (!is_array($values) || $values === [] || !array_is_list($values)) {
					$errors[] = 'adds.' . $field . ': non-empty list';
					continue;
				}
				foreach ($values as $value) {
					$error = self::valueError((string) $field, $value);
					if ($error !== null) {
						$errors[] = 'adds.' . $field . ': ' . $error;
					}
				}
			}
		}

		$markers = $data['pages_containing'] ?? null;
		if ($markers !== null) {
			if (!is_array($markers) || $markers === [] || !array_is_list($markers)) {
				$errors[] = 'pages_containing: non-empty list of texts';
			} else {
				foreach ($markers as $marker) {
					if (!is_string($marker) || strlen($marker) < 4 || strlen($marker) > 100) {
						$errors[] = 'pages_containing: text of 4 to 100 characters';
					}
				}
			}
			if (is_array($adds)) {
				foreach (array_intersect(array_keys($adds), self::PAGE_INDEPENDENT_FIELDS) as $field) {
					$errors[] = 'adds.' . $field . ': not allowed with pages_containing (used before the page is written)';
				}
			}
		}

		$rocket = $data['wp_rocket'] ?? [];
		if (!is_array($rocket) || !array_is_list($rocket)) {
			$errors[] = 'wp_rocket: list of identifiers';
		} else {
			foreach ($rocket as $value) {
				if (!is_string($value) || preg_match('/^[a-f0-9-]{36}$/', $value) !== 1) {
					$errors[] = 'wp_rocket: identifier expected, got ' . (is_string($value) ? $value : gettype($value));
				}
			}
		}

		return $errors;
	}

	/**
	 * Erreur d'une valeur ajoutée, ou null.
	 */
	private static function valueError(string $field, mixed $value): ?string
	{
		if (!is_string($value) || preg_match(self::FIELDS[$field], $value) !== 1) {
			return 'invalid value ' . (is_string($value) ? $value : gettype($value));
		}

		if (in_array(strtolower(trim($value, '.#* ')), self::TOO_BROAD, true)) {
			return 'too broad ' . $value;
		}

		// Jamais propre à un site : adresse complète, fichier généré dans uploads/ pour un site.
		if (str_contains($value, '://') || str_starts_with($value, '//')) {
			return 'full address ' . $value;
		}
		if (preg_match('#/uploads/.*[a-z0-9-]+\.[a-z]{2,}[^/]*\.(js|css)#i', $value) === 1) {
			return 'file generated for one site ' . $value;
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private static function normalize(array $data): array
	{
		$adds = [];
		foreach ($data['adds'] as $field => $values) {
			$adds[$field] = array_values(array_unique(array_map('strval', $values)));
		}

		return [
			'id'        => $data['id'],
			'type'      => $data['type'],
			'name'      => $data['name'],
			'detect'    => is_array($data['detect'] ?? null) ? $data['detect'] : [],
			'verified'  => $data['verified'],
			'summary'   => $data['summary'],
			'without'   => (string) ($data['without'] ?? ''),
			'speed'     => (string) ($data['speed'] ?? ''),
			'adds'      => $adds,
			'wp_rocket' => array_values($data['wp_rocket'] ?? []),
			'pages_containing' => array_values(array_map('strval', $data['pages_containing'] ?? [])),
		];
	}
}
