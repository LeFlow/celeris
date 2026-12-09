<?php
/**
 * Compatibilité WooCommerce.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Compat;

use Celeris\Config;
use Celeris\Purger;
use Celeris\Urls;

defined('ABSPATH') || exit;

/**
 * Seule exception à la règle « aucun code propre à une extension » (décision
 * du 2026-12-01) : écrit uniquement sur ce que WooCommerce rend public et
 * stable, pour ne pas revoir Celeris à chaque mise à jour (vérifié sur
 * WooCommerce 11.3.1) :
 *
 * - fonctions : is_cart(), is_checkout(), is_account_page(), wc_get_page_id(),
 *   wc_get_order_types(), has_block() avec les noms de blocs publics ;
 * - actions documentées : woocommerce_product_set_stock(_status),
 *   woocommerce_variation_set_stock(_status), woocommerce_save_product_variation ;
 * - réglages de la boutique (API des réglages, noms stables) et cookies du
 *   panier et de la session, documentés pour les extensions de cache.
 *
 * Ce qui vaut pour toute boutique est dans le moteur, sans nom : page
 * personnelle (DONOTCACHEPAGE, en-tête « private ») jamais en cache, sans
 * scripts différés ni retardés, refusée par le préchargement
 * (Optimizer::isPersonalPage()) ; page boutique vidée avec les produits
 * (archive du type de contenu, Urls::forPost()) ; adresses de compte client
 * reconnues dans le diagnostic.
 */
final class WooCommerce implements Integration
{
	public static function isAvailable(): bool
	{
		return class_exists('WooCommerce');
	}

	public static function label(): string
	{
		return 'WooCommerce';
	}

	/**
	 * Réglages de la boutique qui changent l'affichage des prix, les pages
	 * exclues ou la visibilité du site : mode « Bientôt disponible » (tout le
	 * site ou la boutique seulement) et lien de prévisualisation privé.
	 * WooCommerce ne republie que la page panier à l'ouverture de la
	 * boutique : sans vidage complet, les autres pages resteraient
	 * « Bientôt disponible ».
	 */
	private const OPTIONS = [
		'woocommerce_shop_page_id',
		'woocommerce_cart_page_id',
		'woocommerce_checkout_page_id',
		'woocommerce_myaccount_page_id',
		'woocommerce_terms_page_id',
		'woocommerce_currency',
		'woocommerce_currency_pos',
		'woocommerce_price_thousand_sep',
		'woocommerce_price_decimal_sep',
		'woocommerce_price_num_decimals',
		'woocommerce_tax_display_shop',
		'woocommerce_calc_taxes',
		'woocommerce_prices_include_tax',
		'woocommerce_coming_soon',
		'woocommerce_store_pages_only',
		'woocommerce_private_link',
		'woocommerce_share_key',
		// Emplacement du client par défaut (géolocalisation) : change les prix et taxes affichés.
		'woocommerce_default_customer_address',
	];

	/** Pages de la boutique dont le chemin change les exclusions. */
	private const PAGE_OPTIONS = [
		'woocommerce_cart_page_id',
		'woocommerce_checkout_page_id',
		'woocommerce_myaccount_page_id',
	];

	/** Blocs publics du panier, de la commande et du compte client. */
	private const ORDER_BLOCKS = ['woocommerce/cart', 'woocommerce/checkout', 'woocommerce/customer-account'];

	/**
	 * Cookies du panier non vide, de la session client et des produits
	 * récemment consultés : la page serait propre au visiteur. Lien de
	 * prévisualisation privé (woo-share) : pendant le mode « Bientôt
	 * disponible », ce visiteur voit le vrai site ; sa page ne doit ni être
	 * enregistrée ni venir du cache.
	 */
	private const COOKIES = ['woocommerce_items_in_cart', 'woocommerce_cart_hash', 'woocommerce_recently_viewed', 'wp_woocommerce_session_', 'woo-share'];

	/**
	 * @param mixed $checks
	 * @return mixed
	 */
	public static function statusChecks(mixed $checks): mixed
	{
		if (is_array($checks) && get_option('woocommerce_default_customer_address') === 'geolocation') {
			$checks[] = [
				'key'   => 'woocommerce_geolocation',
				'label' => __('WooCommerce: geolocation not compatible with the page cache', 'celeris-cache'),
				'ok'    => false,
				'help'  => __('“Default customer location” is set to “Geolocate”: prices and taxes calculated for the country of the first visitor would be shown to everyone. Choose “Geolocate (with page caching support)” in WooCommerce › Settings › General.', 'celeris-cache'),
			];
		}

		return $checks;
	}

	public static function register(): void
	{
		// Géolocalisation sans prise en charge du cache : signalée dans l'état de l'installation.
		add_filter('celeris_status_checks', [self::class, 'statusChecks']);
		// Panier, commande et compte : refusés dès le drop-in, avant le chargement de WordPress.
		add_filter('celeris_cache_excluded_paths', [self::class, 'excludedPaths']);

		// Stock : la page du produit est vidée.
		foreach (['woocommerce_product_set_stock', 'woocommerce_variation_set_stock'] as $hook) {
			add_action($hook, [self::class, 'onStockChange']);
		}
		foreach (['woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status'] as $hook) {
			add_action($hook, [self::class, 'onStockStatusChange'], 10, 3);
		}
		add_action('woocommerce_save_product_variation', [self::class, 'onVariationSaved']);

		add_filter('celeris_cache_global_options', [self::class, 'globalOptions']);
		foreach (self::PAGE_OPTIONS as $option) {
			add_action('update_option_' . $option, [self::class, 'onPageOptionChanged']);
		}

		add_filter('celeris_cache_rejected_cookies', [self::class, 'rejectedCookies']);

		// Commandes : jamais supprimées par le nettoyage de la base.
		add_filter('celeris_db_protected_post_types', [self::class, 'protectedPostTypes']);

		// Modification d'une commande (tables de commandes) : verrou anti-modification simultanée par Heartbeat.
		add_filter('celeris_heartbeat_is_editor', [self::class, 'isOrderEditor']);

		// Autres pages de panier, de commande ou de compte que celles des réglages (anciennes
		// pages, doublons d'une autre langue) : signalées comme personnelles, comme WooCommerce
		// le fait pour les siennes (le moteur ne les enregistre pas et n'optimise pas leurs scripts).
		add_action('template_redirect', [self::class, 'markOrderPage'], 0);
	}

	/**
	 * Signale une page de commande comme personnelle (DONOTCACHEPAGE).
	 */
	public static function markOrderPage(): void
	{
		if (self::isOrderPage() && !defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true);
		}
	}

	/**
	 * Page de panier, de commande ou de compte, reconnue par WooCommerce
	 * (page des réglages, shortcode) ou par la présence du bloc correspondant.
	 */
	private static function isOrderPage(): bool
	{
		if ((function_exists('is_cart') && is_cart())
			|| (function_exists('is_checkout') && is_checkout())
			|| (function_exists('is_account_page') && is_account_page())
		) {
			return true;
		}

		if (!is_singular()) {
			return false;
		}

		$post = get_queried_object();
		if (!$post instanceof \WP_Post) {
			return false;
		}

		foreach (self::ORDER_BLOCKS as $block) {
			if (has_block($block, $post)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $cookies
	 * @return list<string>
	 */
	public static function rejectedCookies(array $cookies): array
	{
		return array_merge($cookies, self::COOKIES);
	}

	/**
	 * Commandes, remboursements et abonnements, sous toutes leurs formes.
	 *
	 * @param list<string> $types
	 * @return list<string>
	 */
	public static function protectedPostTypes(array $types): array
	{
		if (function_exists('wc_get_order_types')) {
			$types = array_merge($types, array_map('strval', wc_get_order_types()));
		}

		return $types;
	}

	/**
	 * Écran de modification d'une commande, quand les commandes sont stockées
	 * dans leurs propres tables : admin.php?page=wc-orders&action=edit|new.
	 */
	public static function isOrderEditor(bool $editor): bool
	{
		global $pagenow;

		if ($editor) {
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification -- simple lecture du contexte.
		$page   = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
		// phpcs:ignore WordPress.Security.NonceVerification -- simple lecture du contexte.
		$action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';

		return $pagenow === 'admin.php' && $page === 'wc-orders' && in_array($action, ['edit', 'new'], true);
	}

	/**
	 * Ajoute panier, commande et mon compte (avec leurs sous-pages et
	 * toutes leurs traductions) aux chemins exclus.
	 *
	 * @param list<string> $paths
	 * @return list<string>
	 */
	public static function excludedPaths(array $paths): array
	{
		$home = untrailingslashit(Config::homePath());

		foreach (['cart', 'checkout', 'myaccount'] as $page) {
			foreach (Urls::forPage(wc_get_page_id($page)) as $url) {
				// Chemin décodé : le moteur compare les adresses décodées (slug accentué « panier-é »).
				$path = rawurldecode((string) wp_parse_url($url, PHP_URL_PATH));

				if ($home !== '' && str_starts_with($path, $home . '/')) {
					$path = substr($path, strlen($home));
				}

				$path = untrailingslashit($path);
				if ($path === '') {
					continue; // Jamais l'accueil.
				}

				$paths[] = preg_quote($path, '#') . '(/.*)?';
			}
		}

		$paths[] = '/wc-api/.*';

		return $paths;
	}

	/**
	 * Changement de stock d'un produit ou d'une variation.
	 */
	public static function onStockChange(mixed $product): void
	{
		if ($product instanceof \WC_Product) {
			self::queueProduct($product);
		}
	}

	/**
	 * Changement de statut de stock (en stock / rupture).
	 */
	public static function onStockStatusChange(int $productId, string $status, mixed $product): void
	{
		if ($product instanceof \WC_Product) {
			self::queueProduct($product);
		} else {
			Purger::queuePost($productId);
		}
	}

	/**
	 * Enregistrement d'une variation depuis l'écran produit.
	 */
	public static function onVariationSaved(int $variationId): void
	{
		$parentId = wp_get_post_parent_id($variationId);
		Purger::queuePost($parentId !== false && $parentId > 0 ? $parentId : $variationId);
	}

	/**
	 * Une page de la boutique a été réaffectée : les exclusions changent.
	 */
	public static function onPageOptionChanged(): void
	{
		Purger::queueAll(true);
	}

	/**
	 * @param list<string> $options
	 * @return list<string>
	 */
	public static function globalOptions(array $options): array
	{
		return array_merge($options, self::OPTIONS);
	}

	/**
	 * Vide le produit (ou le produit parent d'une variation).
	 */
	private static function queueProduct(\WC_Product $product): void
	{
		$id = $product->get_parent_id() > 0 ? $product->get_parent_id() : $product->get_id();
		Purger::queuePost($id);
	}
}
