<?php
/**
 * Compatibilité Complianz (consentement aux cookies).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * La bannière de consentement doit s'afficher dès l'arrivée du visiteur
 * (RGPD) : ses scripts ne sont jamais retardés.
 */
final class Complianz implements Integration
{
	public static function isAvailable(): bool
	{
		return defined('CMPLZ_VERSION');
	}

	public static function label(): string
	{
		return 'Complianz';
	}

	public static function register(): void
	{
		add_filter('celeris_delay_js_exclusions', [self::class, 'exclusions']);
	}

	/**
	 * @param list<string> $exclusions
	 * @return list<string>
	 */
	public static function exclusions(array $exclusions): array
	{
		return array_merge($exclusions, ['complianz', 'cmplz']);
	}
}
