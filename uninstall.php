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
delete_transient('celeris_cache_setup_notice');
wp_clear_scheduled_hook('celeris_cache_purge_expired');
wp_clear_scheduled_hook('celeris_preload_batch');
wp_clear_scheduled_hook('celeris_db_cleanup');
delete_option('celeris_db_last_cleanup');
delete_option('celeris_preload_sync');
delete_option('celeris_preload_lock');
delete_option('celeris_preload_finished');
delete_option('celeris_preload_schema');

// File d'attente du préchargement.
global $wpdb;
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'celeris_preload'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
