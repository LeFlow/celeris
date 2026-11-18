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
		Sublanguage::class,
		Impreza::class,
		SpamProtection::class,
		Complianz::class,
	];

	/** @var list<class-string<Integration>> */
	private static array $active = [];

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

		foreach (self::MODULES as $module) {
			if ($module::isAvailable()) {
				$module::register();
				self::$active[] = $module;
			}
		}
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
