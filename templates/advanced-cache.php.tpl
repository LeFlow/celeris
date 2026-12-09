<?php
/**
 * Drop-in Celeris Cache — fichier généré automatiquement, ne pas modifier.
 *
 * Marqueur de reconnaissance : CELERIS_CACHE_DROPIN
 *
 * @package Celeris
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('CELERIS_CACHE_DROPIN', '{{VERSION}}');

(static function (): void {
	$engineDir = {{ENGINE_DIR}};
	$configDir = {{CONFIG_DIR}};

	// Pas de cache en ligne de commande (WP-CLI, tâches planifiées système).
	if (PHP_SAPI === 'cli' || PHP_VERSION_ID < 80100) {
		return;
	}

	// Plugin supprimé sans désactivation : on laisse WordPress fonctionner normalement.
	if (!is_file($engineDir . 'Request.php') || !is_file($engineDir . 'PageCache.php')) {
		return;
	}

	try {
	require_once $engineDir . 'Request.php';
	require_once $engineDir . 'PageCache.php';

	$host = \Celeris\Engine\Request::normalizeHost(isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '');
	if ($host === '') {
		return;
	}

	// Seuls les hôtes connus du site ont une configuration : un en-tête Host
	// forgé ne peut donc ni lire ni remplir le cache.
	$configFile = $configDir . $host . '.php';
	if (!is_file($configFile)) {
		return;
	}

	$config = include $configFile;
	if (!is_array($config)) {
		return;
	}

	(new \Celeris\Engine\PageCache($config, \Celeris\Engine\Request::fromGlobals($config)))->run();
	} catch (\Throwable $error) {
		// Configuration ou moteur abîmé (mise à jour par FTP interrompue, fichier tronqué) :
		// WordPress génère la page normalement plutôt que d'afficher une erreur à tous.
		return;
	}
})();
