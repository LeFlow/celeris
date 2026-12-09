<?php
/**
 * Jetons de sécurité (nonces) présents dans les pages mises en cache.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Repère les jetons créés pour un visiteur anonyme et réellement écrits dans
 * la page (formulaires, API REST, panier…).
 *
 * Un jeton n'est valable que 12 à 24 h (nonce_life) : une page en cache qui en
 * contient ne doit pas être servie plus longtemps, sinon le formulaire ou
 * l'action échoue en silence. Ces pages reçoivent une durée de vie plus courte ;
 * les autres gardent la durée réglée, qui peut donc être allongée sans risque.
 */
final class Nonces
{
	/** Nombre maximal d'actions mémorisées par page. */
	private const MAX_ACTIONS = 20;

	/** @var array<string, true> Actions des jetons créés pendant la requête. */
	private static array $actions = [];

	private static bool $computing = false;

	/** Un jeton propre à un visiteur anonyme identifié a été créé pendant la requête. */
	private static bool $personal = false;

	public static function hasPersonal(): bool
	{
		return self::$personal;
	}

	public static function register(): void
	{
		// Appelé par wp_create_nonce() uniquement pour un visiteur non connecté.
		add_filter('nonce_user_logged_out', [self::class, 'track'], PHP_INT_MAX, 2);
		add_filter('celeris_cache_page_nonces', [self::class, 'inPage'], 10, 2);
	}

	/**
	 * Mémorise l'action d'un jeton créé pour un visiteur anonyme.
	 *
	 * @param int        $uid
	 * @param string|int $action
	 * @return int
	 */
	public static function track($uid, $action = -1)
	{
		// Identifiant non nul pour un visiteur non connecté (session d'une extension) : jeton personnel.
		if (!self::$computing && $uid !== 0 && $uid !== '0' && $uid !== '' && $uid !== null && $uid !== false) {
			self::$personal = true;
		}

		if (!self::$computing && count(self::$actions) < 100) {
			self::$actions[(string) $action] = true;
		}

		return $uid;
	}

	/**
	 * Actions dont le jeton figure dans le HTML de la page.
	 *
	 * @param list<string> $found
	 * @return list<string>
	 */
	public static function inPage(array $found, string $html): array
	{
		if (self::$actions === [] || is_user_logged_in()) {
			return $found;
		}

		self::$computing = true;

		try {
			foreach (array_keys(self::$actions) as $action) {
				// Même valeur que lors de la création : même utilisateur (anonyme), même période.
				$nonce = wp_create_nonce($action === '-1' ? -1 : $action);
				if ($nonce !== '' && str_contains($html, $nonce)) {
					$found[] = substr((string) preg_replace('/[^A-Za-z0-9_\-.:\/ ]/', '', (string) $action), 0, 64);
				}

				if (count($found) >= self::MAX_ACTIONS) {
					break;
				}
			}
		} finally {
			self::$computing = false;
		}

		return array_values(array_unique(array_filter($found, static fn(string $action): bool => $action !== '')));
	}

	/**
	 * Durée de vie maximale (secondes) d'une page contenant des jetons :
	 * un jeton reste valable au moins la moitié de nonce_life (12 h par défaut),
	 * moins une marge pour la suppression horaire des pages expirées.
	 */
	public static function safeLifespan(): int
	{
		$life = (int) apply_filters('nonce_life', DAY_IN_SECONDS, -1);

		return max(HOUR_IN_SECONDS, intdiv(max(0, $life), 2) - 2 * HOUR_IN_SECONDS);
	}
}
