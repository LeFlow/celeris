<?php
/**
 * Registre des modules de compatibilité.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * Détecte et active les modules de compatibilité utiles au site.
 */
final class Registry
{
	/** @var list<class-string<Integration>> */
	private const MODULES = [
		WooCommerce::class,
	];

	/** @var list<class-string<Integration>> */
	private static array $active = [];

	/** @var list<class-string<Integration>> Modules facultatifs présents mais désactivés dans les réglages. */
	private static array $disabled = [];

	/**
	 * Active les modules dont le thème ou le plugin est présent.
	 *
	 * Appelé sur after_setup_theme : les plugins et le thème sont chargés.
	 */
	public static function boot(): void
	{
		if (self::$active !== []) {
			return;
		}

		$off = (array) (\Celeris\Settings::get()['compat_disabled'] ?? []);

		foreach (self::MODULES as $module) {
			if (!$module::isAvailable()) {
				continue;
			}

			// Module facultatif désactivé dans la section Compatibilité (essais avec et sans lui).
			if (self::isOptional($module) && in_array(self::id($module), $off, true)) {
				self::$disabled[] = $module;
				continue;
			}

			$module::register();
			self::$active[] = $module;
		}
	}

	/**
	 * Identifiant d'un module (nom de sa classe en minuscules), utilisé par le réglage compat_disabled.
	 *
	 * @param class-string<Integration> $module
	 */
	public static function id(string $module): string
	{
		$position = strrpos($module, '\\');

		return strtolower($position === false ? $module : substr($module, $position + 1));
	}

	/**
	 * Module que l'utilisateur peut désactiver (constante OPTIONAL de sa classe).
	 *
	 * @param class-string<Integration> $module
	 */
	public static function isOptional(string $module): bool
	{
		return defined($module . '::OPTIONAL') && constant($module . '::OPTIONAL') === true;
	}

	/**
	 * Modules dont le plugin ou le thème est présent, actifs ou désactivés.
	 *
	 * @return list<array{id: string, label: string, optional: bool, active: bool}>
	 */
	public static function detected(): array
	{
		$modules = [];

		foreach (array_merge(self::$active, self::$disabled) as $module) {
			$modules[] = [
				'id'       => self::id($module),
				'label'    => $module::label(),
				'optional' => self::isOptional($module),
				'active'   => in_array($module, self::$active, true),
			];
		}

		return $modules;
	}

	/**
	 * Noms des modules actifs.
	 *
	 * @return list<string>
	 */
	public static function activeLabels(): array
	{
		return array_map(static fn(string $module): string => $module::label(), self::$active);
	}
}
