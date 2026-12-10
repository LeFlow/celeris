<?php
/**
 * Plugin Name:          Celeris Cache
 * Description:          Page cache, preloading and front-end optimisations for WordPress and WooCommerce, without any external service.
 * Version:              1.70.10
 * Author:               DSI - Florent PRIEUR
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          celeris-cache
 * Domain Path:          /languages
 * WC requires at least: 8.0
 * WC tested up to:      11.2
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

const VERSION = '1.70.10';
const PLUGIN_FILE = __FILE__;

define('CELERIS_CACHE_PATH', plugin_dir_path(__FILE__));

// Chargement automatique des classes du namespace Celeris\ depuis src/.
spl_autoload_register(
	static function (string $class): void {
		if (!str_starts_with($class, __NAMESPACE__ . '\\')) {
			return;
		}

		$relative = substr($class, strlen(__NAMESPACE__) + 1);
		$file     = CELERIS_CACHE_PATH . 'src/' . str_replace('\\', '/', $relative) . '.php';

		if (is_file($file)) {
			require_once $file;
		}
	}
);

register_activation_hook(__FILE__, [Lifecycle::class, 'activate']);
register_deactivation_hook(__FILE__, [Lifecycle::class, 'deactivate']);

// Le plugin ne touche pas aux commandes : il est compatible HPOS par construction.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
		}
	}
);

add_action('plugins_loaded', [Plugin::class, 'boot']);
