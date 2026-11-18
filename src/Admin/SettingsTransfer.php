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
		update_option(Settings::OPTION, $clean);

		return $clean;
	}
}
