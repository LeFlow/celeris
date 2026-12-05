<?php
/**
 * Compatibilité TranslatePress (multilingue).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

use Celeris\Purger;

defined('ABSPATH') || exit;

/**
 * TranslatePress 3.4.1 : un même contenu est servi dans chaque langue sous
 * une adresse propre (/en/…), traduite à l'affichage à partir de ses tables.
 * Sans ce module, modifier un contenu ne vidait que l'adresse de la langue
 * par défaut ; les traductions gardaient l'ancienne version (constaté sur
 * le site de test).
 *
 * - Vidage et préchargement : chaque adresse calculée est ajoutée dans
 *   chaque langue publiée (url_converter::get_url_for_language, l'API dont
 *   se sert le sélecteur de langue de TranslatePress).
 * - Traductions enregistrées dans l'éditeur de TranslatePress (actions AJAX
 *   trp_save_translations_regular et trp_save_translations_gettext, sans
 *   action propre après l'enregistrement) : un texte peut figurer sur toutes
 *   les pages, toutes les pages des langues traduites sont vidées (dossier
 *   de la langue, ex. /en/, avec Purger::queueTree) ; la langue par défaut
 *   n'est pas touchée. Tout le cache n'est vidé que si une langue n'a pas
 *   de dossier propre (langue par défaut sans sous-dossier, adresse hors du
 *   site) ou si la demande n'est pas reconnue.
 */
final class TranslatePress implements Integration
{
	public static function isAvailable(): bool
	{
		return class_exists('TRP_Translate_Press');
	}

	public static function label(): string
	{
		return 'TranslatePress';
	}

	public static function register(): void
	{
		add_filter('celeris_cache_localized_urls', [self::class, 'localize']);

		foreach (['wp_ajax_trp_save_translations_regular', 'wp_ajax_trp_save_translations_gettext'] as $action) {
			// Avant le gestionnaire de TranslatePress, qui termine la requête ; le vidage a lieu à la fin.
			add_action($action, [self::class, 'onTranslationsSaved'], 1);
		}
	}

	/**
	 * @param list<string> $urls
	 * @return list<string>
	 */
	public static function localize(array $urls): array
	{
		$converter = self::converter();
		$languages = self::otherLanguages();
		if ($converter === null || $languages === []) {
			return $urls;
		}

		$home = home_url();
		foreach ($urls as $url) {
			// Seules les adresses du site ont des traductions.
			if (!str_starts_with((string) $url, $home)) {
				continue;
			}
			foreach ($languages as $language) {
				$translated = (string) $converter->get_url_for_language($language, (string) $url, '');
				if ($translated !== '' && $translated !== $url) {
					$urls[] = $translated;
				}
			}
		}

		return $urls;
	}

	public static function onTranslationsSaved(): void
	{
		if (!current_user_can((string) apply_filters('trp_translating_capability', 'manage_options'))) {
			return;
		}

		// Même jeton que celui vérifié ensuite par TranslatePress.
		$nonceAction = current_action() === 'wp_ajax_trp_save_translations_gettext' ? 'gettext_save_translations' : 'save_translations';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- jeton comparé, jamais affiché.
		$nonce = isset($_POST['security']) && is_string($_POST['security']) ? wp_unslash($_POST['security']) : '';
		if (wp_verify_nonce($nonce, $nonceAction) === false) {
			return;
		}

		$urls = self::languageHomeUrls(self::savedLanguages());
		if ($urls === null) {
			Purger::queueAll();
			return;
		}

		foreach ($urls as $url) {
			Purger::queueTree($url);
		}
	}

	/**
	 * Langues dont des traductions sont enregistrées (clés de « strings »,
	 * tableau JSON envoyé par l'éditeur de TranslatePress).
	 *
	 * @return list<string>
	 */
	private static function savedLanguages(): array
	{
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- jeton vérifié par onTranslationsSaved ; seules les clés sont lues et comparées aux langues du site.
		$raw     = isset($_POST['strings']) && is_string($_POST['strings']) ? wp_unslash($_POST['strings']) : '';
		$strings = json_decode($raw, true);
		if (!is_array($strings)) {
			return [];
		}

		$settings  = (array) get_option('trp_settings', []);
		$languages = array_map('strval', (array) ($settings['translation-languages'] ?? []));

		return array_values(array_intersect(array_map('strval', array_keys($strings)), $languages));
	}

	/**
	 * Accueil de chaque langue (ex. https://exemple.com/en/), pour vider
	 * toutes ses pages. null : tout le site doit être vidé (aucune langue
	 * reconnue, langue servie sans dossier propre, comme la langue par défaut
	 * sans « /fr/ », ou adresse hors du site).
	 *
	 * @param list<string> $languages
	 * @return list<string>|null
	 */
	private static function languageHomeUrls(array $languages): ?array
	{
		$converter = self::converter();
		if ($converter === null || $languages === []) {
			return null;
		}

		$home = trailingslashit(home_url('/'));
		$urls = [];

		foreach ($languages as $language) {
			try {
				$url = trailingslashit((string) $converter->get_url_for_language($language, $home, ''));
			} catch (\Throwable $error) {
				return null;
			}

			// Un dossier propre à la langue, sous l'accueil du site : sinon tout le site.
			if ($url === $home || !str_starts_with($url, $home)) {
				return null;
			}

			$urls[] = $url;
		}

		return array_values(array_unique($urls));
	}

	/**
	 * Langues publiées autres que la langue par défaut.
	 *
	 * @return list<string>
	 */
	private static function otherLanguages(): array
	{
		$settings  = (array) get_option('trp_settings', []);
		$default   = (string) ($settings['default-language'] ?? '');
		$published = array_map('strval', (array) ($settings['publish-languages'] ?? []));

		return array_values(array_filter($published, static fn(string $language): bool => $language !== '' && $language !== $default));
	}

	/**
	 * Convertisseur d'adresses de TranslatePress, ou null.
	 */
	private static function converter(): ?object
	{
		try {
			$converter = \TRP_Translate_Press::get_trp_instance()->get_component('url_converter');
		} catch (\Throwable $error) {
			return null;
		}

		return is_object($converter) && method_exists($converter, 'get_url_for_language') ? $converter : null;
	}
}
