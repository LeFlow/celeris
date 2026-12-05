<?php
/**
 * Compatibilité « Spam protection without captcha ».
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * Ce plugin protège les formulaires avec un cookie posé par le serveur
 * (spwc_cookie2) et des jetons datés intégrés à la page. Une page servie
 * depuis le cache ne pose pas le cookie : l'envoi du formulaire échouerait.
 * Les pages qui contiennent un formulaire protégé ne sont donc pas mises
 * en cache.
 */
final class SpamProtection implements Integration
{
	public static function isAvailable(): bool
	{
		return defined('SPWC_PLUGIN_VERSION');
	}

	public static function label(): string
	{
		return 'Spam protection without captcha';
	}

	public static function register(): void
	{
		add_filter('celeris_cache_store_page', [self::class, 'canStore']);
	}

	public static function canStore(bool $store): bool
	{
		if (!$store || !function_exists('wp_script_is')) {
			return $store;
		}

		// Le script n'est chargé que sur les pages qui affichent un formulaire protégé.
		return !wp_script_is('spwc_script', 'enqueued') && !wp_script_is('spwc_script', 'done');
	}
}
