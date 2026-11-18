<?php
/**
 * Réglage de l'API Heartbeat de WordPress.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Maintenance;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Heartbeat interroge le serveur à intervalle régulier tant qu'une page est
 * ouverte (15 s dans l'éditeur, 60 s ailleurs). Chaque appel charge
 * WordPress en entier : on peut le ralentir ou le couper selon le contexte.
 */
final class Heartbeat
{
	/** Valeurs possibles par contexte. */
	public const MODES = ['default', 'reduce', 'disable'];

	/**
	 * Intervalle ralenti (secondes). 120 s au plus : dans l'éditeur, les
	 * verrous de modification expirent au bout de 150 s.
	 */
	private const REDUCED_INTERVAL = 120;

	public static function register(): void
	{
		add_filter('heartbeat_settings', [self::class, 'settings'], PHP_INT_MAX);
		add_action('wp_enqueue_scripts', [self::class, 'maybeDisable'], PHP_INT_MAX);
		add_action('admin_enqueue_scripts', [self::class, 'maybeDisable'], PHP_INT_MAX);
	}

	/**
	 * Contexte de la page : éditeur de contenu, administration ou site public.
	 */
	public static function context(): string
	{
		global $pagenow;

		if (!is_admin()) {
			return 'front';
		}

		if (in_array($pagenow, ['post.php', 'post-new.php'], true)) {
			return 'editor';
		}

		// Commande WooCommerce (HPOS) en modification : le verrou anti-modification
		// simultanée passe par Heartbeat, comme dans l'éditeur.
		// phpcs:ignore WordPress.Security.NonceVerification -- simple lecture du contexte.
		$page   = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
		$action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';
		if ($pagenow === 'admin.php' && $page === 'wc-orders' && in_array($action, ['edit', 'new'], true)) {
			return 'editor';
		}

		return 'admin';
	}

	/**
	 * Mode choisi pour le contexte courant.
	 */
	private static function mode(): string
	{
		$settings = Settings::get();
		$mode     = (string) ($settings['heartbeat_' . self::context()] ?? 'default');

		// L'éditeur ne peut pas être privé de Heartbeat (sauvegarde automatique, verrous).
		if (self::context() === 'editor' && $mode === 'disable') {
			return 'reduce';
		}

		// Site public : les constructeurs de pages visuels qui y tournent (sauvegarde,
		// verrous, renouvellement des jetons) en ont besoin pour les rédacteurs.
		if (self::context() === 'front' && $mode === 'disable' && current_user_can('edit_posts')) {
			return 'reduce';
		}

		return in_array($mode, self::MODES, true) ? $mode : 'default';
	}

	/**
	 * Ralentit Heartbeat.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	public static function settings(array $settings): array
	{
		if (self::mode() === 'reduce') {
			$settings['interval']        = self::REDUCED_INTERVAL;
			$settings['minimalInterval'] = self::REDUCED_INTERVAL;
		}

		return $settings;
	}

	/**
	 * Coupe Heartbeat (et les scripts qui en dépendent).
	 */
	public static function maybeDisable(): void
	{
		if (self::mode() === 'disable') {
			wp_deregister_script('heartbeat');
		}
	}
}
