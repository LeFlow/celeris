<?php
/**
 * Compatibilité des bannières de consentement aux cookies.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

defined('ABSPATH') || exit;

/**
 * Une bannière de consentement doit s'afficher dès l'arrivée du visiteur
 * (RGPD). Ses scripts ne sont donc jamais retardés, même sans les exclusions
 * automatiques de confort (filtre celeris_delay_js_required_exclusions).
 *
 * Un plugin par entrée, chacune vérifiée dans le code du plugin (version
 * notée) ; Complianz a son propre module (ordre de ses scripts).
 *
 * - CookieYes 3.5.9 (lite/frontend/class-frontend.php) : script
 *   lite/frontend/js/script.min.js et ses réglages en ligne
 *   (cookie-law-info-js-extra) ; compte connecté : script de
 *   cdn-cookieyes.com. Constaté sur le site de test : sans exclusion,
 *   aucune bannière tant que le visiteur ne bouge pas.
 * - Cookie Notice 3.1.21 (includes/frontend.php) : script js/front.min.js
 *   et ses réglages en ligne (cookie-notice-front-js-before) ; mode
 *   Compliance : hu-banner-options et hu-banner-js (cdn.hu-manity.co).
 *   Constaté : bannière masquée (cookie-notice-hidden) sans exclusion.
 * - tarteaucitron.js 1.35.0 (tarteaucitron.php) : chargeur
 *   cdntag.tarteaucitron.io/load.js écrit dans l'en-tête. Non affiché sur
 *   le site de test (compte tarteaucitron.io nécessaire).
 * - Real Cookie Banner 5.4.3 : ses fichiers ont des chemins aléatoires
 *   (wp-content/uploads/<clé>/dist/…) ; le plugin les fournit lui-même aux
 *   outils de performance (Core::getExcludeAssets()->getAllUrlPath(), comme
 *   pour Perfmatters dans vendor/devowl-wp/cache-invalidate). Ses scripts en
 *   ligne portent data-no-defer, respecté par le moteur (convention de nom « no-defer »).
 *   Non affiché sur le site de test (bannière à configurer).
 * - Axeptio 2.6.5 (includes/classes/frontend/class-axeptio-sdk.php) :
 *   script axeptio/sdk-script et ses scripts en ligne, qui chargent le SDK
 *   (static.axept.io ou adresse relais du site) ; Google Consent Mode
 *   (templates/frontend/google-consent-mode.php, developer_id.dNGFkYj) :
 *   doit précéder les balises Google. Non affiché sur le site de test
 *   (compte Axeptio nécessaire).
 */
final class ConsentBanners implements Integration
{
	public static function isAvailable(): bool
	{
		return self::present() !== [];
	}

	public static function label(): string
	{
		return implode(', ', array_keys(self::present()));
	}

	public static function register(): void
	{
		add_filter('celeris_delay_js_required_exclusions', [self::class, 'exclusions']);
		add_filter('celeris_rucss_exclusions', [self::class, 'stylesheetExclusions']);
		add_filter('celeris_css_inline_exclusions', [self::class, 'stylesheetExclusions']);
	}

	/**
	 * @param list<string> $exclusions
	 * @return list<string>
	 */
	public static function exclusions(array $exclusions): array
	{
		foreach (self::present() as $keywords) {
			$exclusions = array_merge($exclusions, $keywords());
		}

		return $exclusions;
	}

	/**
	 * Feuilles de Real Cookie Banner : construites pour sa bannière, gardées entières.
	 *
	 * @param list<string> $exclusions
	 * @return list<string>
	 */
	public static function stylesheetExclusions(array $exclusions): array
	{
		return array_merge($exclusions, self::realCookieBannerPaths('css'));
	}

	/**
	 * Plugins présents : nom => mots-clés des scripts à ne jamais retarder.
	 *
	 * @return array<string, callable(): list<string>>
	 */
	private static function present(): array
	{
		$present = [];

		if (defined('CLI_VERSION') && defined('CLI_PLUGIN_BASENAME') && str_starts_with((string) CLI_PLUGIN_BASENAME, 'cookie-law-info/')) {
			$present['CookieYes'] = static fn(): array => ['/cookie-law-info/lite/frontend/js/', 'cookie-law-info-js-extra', 'cdn-cookieyes.com'];
		}

		if (class_exists('Cookie_Notice')) {
			$present['Cookie Notice'] = static fn(): array => ['/cookie-notice/js/front', 'cookie-notice-front-js', 'hu-banner'];
		}

		if (function_exists('tarteaucitronForceLocale')) {
			$present['tarteaucitron.js'] = static fn(): array => ['cdntag.tarteaucitron.io'];
		}

		if (class_exists('\DevOwl\RealCookieBanner\Core')) {
			$present['Real Cookie Banner'] = static fn(): array => self::realCookieBannerPaths('js');
		}

		if (defined('XPWP_VERSION')) {
			$present['Axeptio'] = static fn(): array => ['axeptio/sdk-script', 'static.axept.io', 'developer_id.dNGFkYj'];
		}

		return $present;
	}

	/**
	 * Chemins des fichiers de Real Cookie Banner, fournis par le plugin.
	 *
	 * @return list<string>
	 */
	private static function realCookieBannerPaths(string $type): array
	{
		if (!class_exists('\DevOwl\RealCookieBanner\Core')) {
			return [];
		}

		try {
			$core = \DevOwl\RealCookieBanner\Core::getInstance();
			if (!is_object($core) || !method_exists($core, 'getExcludeAssets')) {
				return [];
			}
			$assets = $core->getExcludeAssets();
			$paths  = is_object($assets) && method_exists($assets, 'getAllUrlPath') ? (array) $assets->getAllUrlPath($type) : [];
		} catch (\Throwable $error) {
			return [];
		}

		return array_values(array_filter(array_map('strval', $paths), static fn(string $path): bool => strlen($path) > 3));
	}
}
