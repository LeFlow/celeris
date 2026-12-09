<?php
/**
 * Recettes de compatibilité : détection, calcul et application.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Recipes;

use Celeris\Purger;
use Celeris\Settings;

use const Celeris\VERSION;

defined('ABSPATH') || exit;

/**
 * Les ajouts des recettes activées par l'utilisateur (réglage
 * recipes_enabled) et dont le plugin ou le thème est présent sont calculés
 * une fois, dans l'administration (enregistrement des réglages, mise à jour,
 * plugin activé ou désactivé, thème changé), et enregistrés dans une option.
 * Le site public ne fait que lire cette option : coût nul pour les visiteurs.
 *
 * Les ajouts complètent les réglages au moment de l'optimisation (apply) :
 * les valeurs saisies à la main ne sont jamais modifiées, et désactiver une
 * recette retire exactement ce qu'elle avait ajouté.
 */
final class Recipes
{
	public const COMPILED_OPTION = 'celeris_recipes_compiled';

	/** Dernière analyse réussie de l'assistant : date et version de chaque recette appliquée. */
	public const CHECKED_OPTION = 'celeris_recipes_checked';

	/**
	 * Ajouts de recettes appliquées puis retirées du catalogue livré, conservés
	 * tels quels pour que le site ne change pas à la mise à jour (jusqu'à leur
	 * suppression par l'utilisateur, après une analyse de l'assistant).
	 */
	public const KEPT_OPTION = 'celeris_recipes_kept';

	/** Champs complétés dans les réglages ; lazy_render_markers passe par son filtre. */
	private const SETTING_FIELDS = ['delay_js_exclusions', 'js_exclusions', 'css_exclusions', 'css_async', 'lazyload_exclusions', 'rucss_safelist'];

	public static function register(): void
	{
		add_filter('celeris_lazy_render_skip_markers', [self::class, 'lazyRenderMarkers']);
		add_action('admin_init', [self::class, 'maybeCompile']);
	}

	/**
	 * Réglages complétés par les ajouts des recettes (pour l'optimisation seulement).
	 *
	 * Les recettes limitées à certaines pages (pages_containing) ne s'appliquent
	 * que si la page contient l'un de leurs textes ; sans page (scripts différés,
	 * décidés avant l'écriture de la page), elles ne s'appliquent pas.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	public static function apply(array $settings, string $html = ''): array
	{
		$compiled = self::compiled();
		$kept     = self::kept();
		$groups   = [$compiled['adds'], $kept['adds']];

		if ($html !== '') {
			foreach (array_merge($compiled['conditional'], $kept['conditional']) as $conditional) {
				foreach ($conditional['markers'] as $marker) {
					if (str_contains($html, $marker)) {
						$groups[] = $conditional['adds'];
						break;
					}
				}
			}
		}

		foreach ($groups as $adds) {
			foreach (self::SETTING_FIELDS as $field) {
				if (!empty($adds[$field])) {
					$settings[$field] = array_values(array_unique(array_merge((array) ($settings[$field] ?? []), $adds[$field])));
				}
			}
		}

		return $settings;
	}

	/**
	 * @param list<string> $markers
	 * @return list<string>
	 */
	public static function lazyRenderMarkers(array $markers): array
	{
		return array_merge($markers, self::added('lazy_render_markers'));
	}

	/**
	 * Valeurs ajoutées par les recettes à un champ, sur toutes les pages
	 * ou, avec $conditional, seulement sur certaines pages.
	 *
	 * @return list<string>
	 */
	public static function added(string $field, bool $conditional = false): array
	{
		$compiled = self::compiled();
		$kept     = self::kept();

		if (!$conditional) {
			return array_values(array_unique(array_merge((array) ($compiled['adds'][$field] ?? []), (array) ($kept['adds'][$field] ?? []))));
		}

		$values = [];
		foreach (array_merge($compiled['conditional'], $kept['conditional']) as $entry) {
			$values = array_merge($values, (array) ($entry['adds'][$field] ?? []));
		}

		return array_values(array_unique($values));
	}

	/**
	 * Ajouts conservés des recettes retirées du catalogue.
	 *
	 * @return array{recipes: list<string>, adds: array<string, list<string>>, conditional: list<array{markers: list<string>, adds: array<string, list<string>>}>}
	 */
	public static function kept(): array
	{
		$stored = get_option(self::KEPT_OPTION);

		return [
			'recipes'     => is_array($stored) && is_array($stored['recipes'] ?? null) ? array_values($stored['recipes']) : [],
			'adds'        => is_array($stored) && is_array($stored['adds'] ?? null) ? $stored['adds'] : [],
			'conditional' => is_array($stored) && is_array($stored['conditional'] ?? null) ? array_values($stored['conditional']) : [],
		];
	}

	/**
	 * Supprime les ajouts conservés (le site est vérifié ou couvert par la recette du site).
	 */
	public static function deleteKept(): void
	{
		if (get_option(self::KEPT_OPTION) !== false) {
			delete_option(self::KEPT_OPTION);
			Purger::queueAll();
		}
	}

	/**
	 * Conserve ce qu'apportaient les recettes appliquées qui ne sont plus dans le
	 * catalogue : différence entre les ajouts d'avant et ceux recalculés sans elles.
	 *
	 * @param array{adds: array<string, list<string>>, conditional: list<array<string, mixed>>, applied: list<string>} $before
	 * @param array<string, list<string>>                                                                         $adds
	 * @param list<array<string, mixed>>                                                                          $conditional
	 */
	private static function keepRetired(array $before, array $adds, array $conditional): void
	{
		$retired = array_values(array_diff($before['applied'], array_keys(Catalog::all()), [Assistant::RECIPE_ID]));
		if ($retired === []) {
			return;
		}

		$kept = self::kept();

		foreach ($before['adds'] as $field => $values) {
			$lost = array_values(array_diff((array) $values, (array) ($adds[$field] ?? [])));
			if ($lost !== []) {
				$kept['adds'][$field] = array_values(array_unique(array_merge($kept['adds'][$field] ?? [], $lost)));
			}
		}

		foreach ($before['conditional'] as $entry) {
			if (!in_array($entry, $conditional, true) && !in_array($entry, $kept['conditional'], true)) {
				$kept['conditional'][] = $entry;
			}
		}

		$kept['recipes'] = array_values(array_unique(array_merge($kept['recipes'], $retired)));

		if ($kept['adds'] !== [] || $kept['conditional'] !== []) {
			update_option(self::KEPT_OPTION, $kept, true);
		}
	}

	/**
	 * Note les recettes appliquées pendant une analyse de l'assistant de
	 * compatibilité réussie sur ce site (pages identiques avec et sans
	 * retardement, ou écarts restants enregistrés dans la recette du site),
	 * avec la version installée de leur plugin ou thème.
	 */
	public static function recordSiteCheck(): void
	{
		self::maybeCompile();

		$catalog  = Catalog::all();
		$versions = [];

		foreach (self::compiled()['applied'] as $id) {
			$recipe  = $catalog[$id] ?? null;
			$version = is_array($recipe) ? self::installedVersion($recipe) : '';
			if ($version !== '') {
				$versions[(string) $id] = $version;
			}
		}

		update_option(self::CHECKED_OPTION, ['date' => time(), 'versions' => $versions], false);
	}

	/**
	 * Date de la dernière analyse réussie de l'assistant faite avec cette
	 * recette appliquée et la version aujourd'hui installée, ou null.
	 *
	 * @param array<string, mixed> $recipe
	 */
	public static function checkedOnSite(array $recipe): ?int
	{
		$checked = get_option(self::CHECKED_OPTION);
		if (!is_array($checked) || !is_array($checked['versions'] ?? null)) {
			return null;
		}

		$version = self::installedVersion($recipe);

		return $version !== '' && ($checked['versions'][(string) $recipe['id']] ?? null) === $version ? (int) ($checked['date'] ?? 0) : null;
	}

	/**
	 * Ajouts enregistrés.
	 *
	 * @return array{signature: string, adds: array<string, list<string>>, conditional: list<array{markers: list<string>, adds: array<string, list<string>>}>, applied: list<string>}
	 */
	public static function compiled(): array
	{
		$stored = get_option(self::COMPILED_OPTION);

		return [
			'signature'   => is_array($stored) ? (string) ($stored['signature'] ?? '') : '',
			'adds'        => is_array($stored) && is_array($stored['adds'] ?? null) ? $stored['adds'] : [],
			'conditional' => is_array($stored) && is_array($stored['conditional'] ?? null) ? array_values($stored['conditional']) : [],
			'applied'     => is_array($stored) && is_array($stored['applied'] ?? null) ? array_values($stored['applied']) : [],
		];
	}

	/**
	 * Recalcule les ajouts si la situation a changé (réglage, version, plugins, thème).
	 * Ajouts différents : tout le cache est vidé (les pages changent).
	 */
	public static function maybeCompile(): void
	{
		// admin_init est aussi déclenché par admin-ajax.php et admin-post.php, y compris pour un
		// visiteur anonyme : la compilation (et le vidage complet qui peut suivre) reste réservée
		// aux pages d'administration d'un administrateur.
		if (wp_doing_ajax() || !current_user_can(\Celeris\Admin\Admin::capability())) {
			return;
		}

		if (self::compiled()['signature'] === self::signature()) {
			return;
		}

		if (self::compile()) {
			Purger::queueAll();
		}
	}

	/**
	 * Calcule et enregistre les ajouts. Renvoie true s'ils ont changé.
	 */
	public static function compile(): bool
	{
		$before      = self::compiled();
		$enabled     = (array) (Settings::get()['recipes_enabled'] ?? []);
		$adds        = [];
		$conditional = [];
		$applied     = [];

		foreach (Catalog::all() as $id => $recipe) {
			if (!in_array($id, $enabled, true) || !self::isDetected($recipe)) {
				continue;
			}

			$applied[] = $id;

			// Recette limitée aux pages qui contiennent l'un de ses textes.
			if ($recipe['pages_containing'] !== []) {
				$conditional[] = ['markers' => $recipe['pages_containing'], 'adds' => $recipe['adds']];
				continue;
			}

			foreach ($recipe['adds'] as $field => $values) {
				$adds[$field] = array_values(array_unique(array_merge($adds[$field] ?? [], $values)));
			}
		}

		// Recette du site, proposée par l'assistant de compatibilité et activée par l'utilisateur.
		$site = Assistant::recipe();
		if ($site !== null && $site['keywords'] !== [] && in_array(Assistant::RECIPE_ID, $enabled, true)) {
			$applied[]                   = Assistant::RECIPE_ID;
			$adds['delay_js_exclusions'] = array_values(array_unique(array_merge($adds['delay_js_exclusions'] ?? [], $site['keywords'])));
		}

		ksort($adds);
		self::keepRetired($before, $adds, $conditional);
		update_option(self::COMPILED_OPTION, ['signature' => self::signature(), 'adds' => $adds, 'conditional' => $conditional, 'applied' => $applied], true);

		return $before['adds'] !== $adds || $before['conditional'] !== $conditional;
	}

	/**
	 * Empreinte de ce qui décide des ajouts : version de Celeris (catalogue
	 * livré), recettes activées, plugins actifs, thème.
	 */
	public static function signature(): string
	{
		$enabled = (array) (Settings::get()['recipes_enabled'] ?? []);
		sort($enabled);

		$site = Assistant::recipe();

		return md5((string) wp_json_encode([VERSION, $enabled, self::activePlugins(), get_template(), get_stylesheet(), $site['keywords'] ?? []]));
	}

	/**
	 * Le plugin ou le thème de la recette est présent (toujours vrai pour un service).
	 *
	 * @param array<string, mixed> $recipe
	 */
	public static function isDetected(array $recipe): bool
	{
		$detect = (array) $recipe['detect'];

		if (isset($detect['plugin'])) {
			return in_array(strtolower((string) $detect['plugin']), array_map('strtolower', self::activePlugins()), true);
		}

		if (isset($detect['theme'])) {
			$theme = strtolower((string) $detect['theme']);
			return $theme === strtolower(get_template()) || $theme === strtolower(get_stylesheet());
		}

		return $recipe['type'] === 'service';
	}

	/**
	 * Version installée du plugin ou du thème de la recette (administration), ou ''.
	 *
	 * @param array<string, mixed> $recipe
	 */
	public static function installedVersion(array $recipe): string
	{
		$detect = (array) $recipe['detect'];

		if (isset($detect['plugin'])) {
			if (!function_exists('get_plugins')) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$plugins = get_plugins();
			foreach ($plugins as $file => $data) {
				if (strtolower($file) === strtolower((string) $detect['plugin'])) {
					return (string) ($data['Version'] ?? '');
				}
			}
			return '';
		}

		if (isset($detect['theme'])) {
			$theme = wp_get_theme((string) $detect['theme']);
			return $theme->exists() ? (string) $theme->get('Version') : '';
		}

		return '';
	}

	/**
	 * Version installée plus récente que la version vérifiée.
	 *
	 * @param array<string, mixed> $recipe
	 */
	public static function isNewerThanVerified(array $recipe): bool
	{
		$installed = self::installedVersion($recipe);
		$verified  = (string) ($recipe['verified']['version'] ?? '');

		return $installed !== '' && $verified !== '' && version_compare($installed, $verified, '>');
	}

	/**
	 * Recettes correspondant à des exclusions « en un clic » de WP Rocket.
	 *
	 * @param list<string> $rocketIds
	 * @return array{ids: list<string>, covered: list<string>}
	 */
	public static function fromWpRocket(array $rocketIds): array
	{
		$ids     = [];
		$covered = [];

		foreach (Catalog::all() as $id => $recipe) {
			$match = array_values(array_intersect($recipe['wp_rocket'], $rocketIds));
			if ($match !== []) {
				$ids[]   = $id;
				$covered = array_merge($covered, $match);
			}
		}

		return ['ids' => $ids, 'covered' => array_values(array_unique($covered))];
	}

	/**
	 * Plugins actifs (fichiers principaux), y compris activés pour tout le réseau.
	 *
	 * @return list<string>
	 */
	private static function activePlugins(): array
	{
		$plugins = array_map('strval', (array) get_option('active_plugins', []));

		if (is_multisite()) {
			$plugins = array_merge($plugins, array_map('strval', array_keys((array) get_site_option('active_sitewide_plugins', []))));
		}

		$plugins = array_values(array_unique($plugins));
		sort($plugins);

		return $plugins;
	}
}
