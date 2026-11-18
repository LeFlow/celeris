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
 * Exclusions des pages panier / commande / compte et vidage du cache sur
 * les changements de produit ou de stock.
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

	/** Options WooCommerce qui changent l'affichage des prix ou les pages exclues. */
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
	];

	/** Pages WooCommerce dont le chemin change les exclusions. */
	private const PAGE_OPTIONS = [
		'woocommerce_cart_page_id',
		'woocommerce_checkout_page_id',
		'woocommerce_myaccount_page_id',
	];

	public static function register(): void
	{
		add_filter('celeris_cache_excluded_paths', [self::class, 'excludedPaths']);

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

		// La page boutique doit être relue si un produit apparaît ou disparaît.
		add_filter('celeris_cache_post_urls', [self::class, 'addShopUrl'], 10, 2);

		// Cookies lus par WooCommerce pour personnaliser la page (produits récemment consultés, session client).
		add_filter('celeris_cache_rejected_cookies', [self::class, 'rejectedCookies']);

		// Panier, commande, compte : passerelles de paiement sensibles, scripts chargés normalement.
		add_filter('celeris_scripts_optimize_page', [self::class, 'optimizeScripts']);
	}

	/**
	 * @param list<string> $cookies
	 * @return list<string>
	 */
	public static function rejectedCookies(array $cookies): array
	{
		return array_merge($cookies, ['woocommerce_recently_viewed', 'wp_woocommerce_session_']);
	}

	/**
	 * Pas de scripts différés ou retardés sur les pages de commande.
	 */
	public static function optimizeScripts(bool $enabled): bool
	{
		if (!$enabled) {
			return false;
		}

		return !((function_exists('is_cart') && is_cart()) || (function_exists('is_checkout') && is_checkout()) || (function_exists('is_account_page') && is_account_page()));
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
				$path = (string) wp_parse_url($url, PHP_URL_PATH);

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
	 * Une page WooCommerce a été réaffectée : les exclusions changent.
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
	 * Ajoute la page boutique aux URL vidées pour un produit.
	 *
	 * @param list<string> $urls
	 * @return list<string>
	 */
	public static function addShopUrl(array $urls, \WP_Post $post): array
	{
		if ($post->post_type === 'product') {
			$shop = wc_get_page_permalink('shop');
			if ($shop !== '') {
				$urls[] = $shop;
			}
		}

		return $urls;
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
