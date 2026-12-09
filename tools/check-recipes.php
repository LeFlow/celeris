<?php
/**
 * Contrôle des recettes de compatibilité (développement, hors archive livrée).
 *
 * Usage : php tools/check-recipes.php
 * Code de sortie 1 si une recette est invalide.
 *
 * @package Celeris
 */

declare(strict_types=1);

// Ligne de commande seulement : jamais exécuté par une adresse web si le dossier est copié sur un site.
if (PHP_SAPI !== 'cli') {
	exit;
}

define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/src/Recipes/Catalog.php';

$files  = glob(dirname(__DIR__) . '/recipes/*.json') ?: [];
$ids    = [];
$failed = 0;

foreach ($files as $file) {
	$name = basename($file);
	$data = json_decode((string) file_get_contents($file), true);

	$errors = is_array($data) ? \Celeris\Recipes\Catalog::validate($data) : ['invalid JSON: ' . json_last_error_msg()];

	if (is_array($data) && isset($data['id']) && is_string($data['id'])) {
		if (isset($ids[$data['id']])) {
			$errors[] = 'duplicate id ' . $data['id'] . ' (also in ' . $ids[$data['id']] . ')';
		}
		$ids[$data['id']] = $name;

		// Recettes livrées : ce que change l'activation doit être compréhensible.
		foreach (['without', 'speed'] as $key) {
			if (!isset($data[$key])) {
				$errors[] = $key . ': required for a shipped recipe (what happens when disabled, effect on speed)';
			}
		}

		if ($name !== $data['id'] . '.json') {
			$errors[] = 'file name must be ' . $data['id'] . '.json';
		}
	}

	if ($errors === []) {
		echo "OK    {$name}\n";
		continue;
	}

	++$failed;
	echo "ERROR {$name}\n";
	foreach ($errors as $error) {
		echo "      - {$error}\n";
	}
}

echo "\n" . count($files) . ' recipe(s), ' . $failed . " invalid\n";
exit($failed > 0 ? 1 : 0);
