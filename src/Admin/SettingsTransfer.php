<?php
/**
 * Export et import des réglages.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Admin;

use Celeris\Settings;

use const Celeris\VERSION;

defined('ABSPATH') || exit;

/**
 * Permet de reproduire la configuration d'un site sur un autre.
 */
final class SettingsTransfer
{
	/** Réglages jamais repris d'un fichier importé (nettoyage automatique de la base). */
	public const KEPT_ON_IMPORT = ['db_auto', 'db_auto_items', 'db_revisions_keep'];

	/** Identifiant du format de fichier. */
	public const FORMAT = 'celeris-settings';

	/**
	 * Contenu du fichier d'export.
	 *
	 * @return array{format: string, version: string, site: string, date: string, settings: array<string, mixed>}
	 */
	public static function exportData(): array
	{
		return [
			'format'   => self::FORMAT,
			'version'  => VERSION,
			'site'     => home_url('/'),
			'date'     => gmdate('c'),
			'settings' => Settings::get(),
		];
	}

	/**
	 * Nom proposé pour le fichier d'export.
	 */
	public static function fileName(): string
	{
		$host = (string) wp_parse_url(home_url(), PHP_URL_HOST);

		return 'celeris-' . sanitize_file_name($host) . '-' . gmdate('Y-m-d') . '.json';
	}

	/**
	 * Importe le contenu d'un fichier d'export.
	 *
	 * Les valeurs passent par la même validation que les formulaires.
	 *
	 * @param mixed $data Contenu JSON décodé.
	 * @return array<string, mixed>|null Réglages enregistrés, ou null si le fichier est invalide.
	 */
	public static function import(mixed $data): ?array
	{
		if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT || !is_array($data['settings'] ?? null)) {
			return null;
		}

		// Sans section : tous les champs sont validés et remplacés.
		$settings = $data['settings'];
		unset($settings[Settings::SECTION_FIELD]);

		$clean = Settings::sanitize($settings);

		// Nettoyage automatique de la base (suppressions définitives, chaque nuit) : jamais activé ni
		// élargi par un fichier importé, qui peut venir d'un tiers. Les valeurs actuelles sont gardées ;
		// ces réglages se changent dans la section Base de données, avec leur confirmation.
		$current = Settings::get();
		foreach (self::KEPT_ON_IMPORT as $key) {
			if (array_key_exists($key, $current)) {
				$clean[$key] = $current[$key];
			}
		}

		// Même règle qu'à l'enregistrement : service par Apache seulement sous Apache, par nginx
		// seulement sous nginx (un fichier venu d'un autre serveur ne l'active pas ici). Appliquée
		// avant l'écriture : une seule mise à jour de l'option, un seul vidage.
		if (!\Celeris\BrowserCache::isApache()) {
			$clean['apache_direct'] = false;
		}
		if (empty($GLOBALS['is_nginx'])) {
			$clean['nginx_direct'] = false;
		}

		update_option(Settings::OPTION, $clean);

		return $clean;
	}
}
