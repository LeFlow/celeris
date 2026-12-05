<?php
/**
 * Démarrage du plugin.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Point d'entrée : enregistre les hooks une seule fois.
 */
final class Plugin
{
	private static bool $booted = false;

	public static function boot(): void
	{
		if (self::$booted) {
			return;
		}
		self::$booted = true;

		// WordPress 6.7+ exige le chargement des traductions à init ou plus tard.
		add_action(
			'init',
			static function (): void {
				load_plugin_textdomain('celeris-cache', false, dirname(plugin_basename(PLUGIN_FILE)) . '/languages');
			}
		);

		Hooks::register();
		Nonces::register();
		Vitals\Beacon::register();
		Preload\Preloader::register();
		Preload\LinkPreload::register();
		Maintenance\Heartbeat::register();
		Maintenance\DatabaseCleaner::register();
		Optimizer\Optimizer::register();
		// Hors de l'optimiseur : les images sont créées dans l'administration et par l'API REST.
		Optimizer\ImageFormats::register();
		Optimizer\WebpCopies::register();
		Recipes\Recipes::register();
		Recipes\Assistant::register();
		Recipes\UpdateWatch::register();
		Admin\Admin::register();

		// Modules de compatibilité : le thème doit être chargé pour être détecté.
		// Pendant la requête d'activation, after_setup_theme est déjà passé.
		if (did_action('after_setup_theme') > 0) {
			Compat\Registry::boot();
		} else {
			add_action('after_setup_theme', [Compat\Registry::class, 'boot'], 99);
		}

		add_action('admin_init', [Lifecycle::class, 'maybeUpgrade']);
	}
}
