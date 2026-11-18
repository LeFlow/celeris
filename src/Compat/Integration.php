<?php
/**
 * Contrat des modules de compatibilité.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * Un module de compatibilité ne s'active que si le thème ou le plugin qu'il
 * vise est présent sur le site.
 */
interface Integration
{
	/**
	 * Le thème ou le plugin visé est présent.
	 */
	public static function isAvailable(): bool;

	/**
	 * Nom affiché dans le tableau de bord (nom du produit).
	 */
	public static function label(): string;

	/**
	 * Branche les hooks du module.
	 */
	public static function register(): void;
}
