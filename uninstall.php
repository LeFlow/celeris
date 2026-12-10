<?php
/**
 * Désinstallation : suppression des réglages.
 *
 * Le drop-in, le cache et la configuration sont déjà retirés à la
 * désactivation (obligatoire avant la suppression).
 *
 * @package Celeris
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('celeris_cache_settings');
delete_option('celeris_cache_version');
delete_option('celeris_cache_last_purge');
delete_option('celeris_cache_last_auto_purge');
delete_option('celeris_cache_conflict_seen');
delete_option('celeris_config_refresh');
delete_option('celeris_recipes_compiled');
delete_option('celeris_site_recipe');
delete_option('celeris_recipes_checked');
delete_option('celeris_recipes_kept');
delete_option('celeris_local_ssl_seen');
delete_option('celeris_update_watch');
delete_option('celeris_ram_secret');
delete_option('celeris_internal_key');
delete_option('celeris_keys_rotated');
delete_option('celeris_nginx_outdated');
delete_option('celeris_nginx_legacy_webp');
delete_option('celeris_nginx_legacy_browser');
delete_option('celeris_nginx_image_headers');
delete_option('celeris_nginx_legacy_pages');
delete_transient('celeris_nginx_audit');
delete_option('celeris_preload_duration');
delete_transient('celeris_htaccess_reverted');
delete_transient('celeris_htaccess_unverified');
delete_transient('celeris_conflicts_detected');
delete_metadata('user', 0, 'celeris_probe_token', '', true);
wp_clear_scheduled_hook('celeris_update_watch');
wp_clear_scheduled_hook('celeris_update_watch', ['soon']);
wp_clear_scheduled_hook('celeris_update_watch', ['baseline']);
delete_option('celeris_webp_skipped');
delete_option('celeris_webp_finished');
delete_option('celeris_webp_checked');
delete_transient('celeris_cache_setup_notice');
wp_clear_scheduled_hook('celeris_cache_purge_expired');
wp_clear_scheduled_hook('celeris_cache_deferred_purge');
wp_clear_scheduled_hook('celeris_preload_batch');
wp_clear_scheduled_hook('celeris_db_cleanup');
wp_clear_scheduled_hook('celeris_webp_copies');
delete_option('celeris_db_last_cleanup');
delete_option('celeris_preload_sync');
delete_option('celeris_preload_lock');
// Règles du cache navigateur retirées de .htaccess (normalement déjà fait à la désactivation).
require_once __DIR__ . '/src/BrowserCache.php';
\Celeris\BrowserCache::remove();

// Configuration et cache recréés après la désactivation (vidage d'une autre extension désactivée
// dans la même requête par une version précédente) : retirés aussi.
require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Filesystem.php';
\Celeris\Filesystem::deleteTree(\Celeris\Config::cacheDir());
\Celeris\Filesystem::deleteTree(\Celeris\Config::configDir());
delete_transient('celeris_browser_cache_check');

delete_option('celeris_preload_finished');
delete_option('celeris_preload_full');
delete_option('celeris_preload_key');
delete_option('celeris_preload_kick');
delete_option('celeris_preload_beat');
delete_option('celeris_preload_stalled');
delete_option('celeris_preload_schema');
delete_option('celeris_vitals_schema');
delete_option('celeris_vitals_quota');

// File d'attente du préchargement.
global $wpdb;
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'celeris_preload'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Mesures Core Web Vitals.
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'celeris_vitals'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Transients à nom variable : jetons d'analyse, scripts relus par le CSS inutilisé, polices Google.
foreach (['celeris_probe_', 'celeris_local_ssl', 'celeris_vb_', 'celeris_sec_headers_', 'celeris_rucss_js_', 'celeris_gf_', 'celeris_gff_'] as $celerisPrefix) {
	foreach (['_transient_', '_transient_timeout_'] as $celerisKind) {
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($celerisKind . $celerisPrefix) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
// Compteurs des mesures par adresse (1.70.8) et par adresse et par page (1.70.10) : options à nom variable.
foreach (['celeris_vb_', 'celeris_vp_'] as $celerisPrefix) {
	$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($celerisPrefix) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

// Copies WebP des images (« image.jpg.webp ») : sans Celeris pour les tenir à jour, une règle
// serveur restée en place servirait l'ancienne version d'une image remplacée sous le même nom.
require_once __DIR__ . '/src/Optimizer/WebpCopies.php';
try {
	\Celeris\Optimizer\WebpCopies::deleteAll();
} catch (\Throwable $celerisError) {
	// Dossier illisible : copies restantes laissées en place.
	unset($celerisError);
}
