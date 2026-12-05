<?php
/**
 * Format des images générées par WordPress (WebP, AVIF).
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Les tailles d'image créées par WordPress à l'envoi d'une photo JPEG
 * (miniatures, tailles moyennes et grandes, copie réduite des très grandes
 * images) sont enregistrées en WebP ou en AVIF : 25 à 50 % plus légères à
 * qualité visuelle égale.
 *
 * Repose entièrement sur WordPress (filtre image_editor_output_format,
 * disponible depuis WordPress 5.8, AVIF depuis 6.5) et sur la bibliothèque
 * d'images du serveur (Imagick ou GD) : aucun service externe, aucune
 * réécriture du HTML. Les pages utilisent ces fichiers d'elles-mêmes, par
 * les attributs src et srcset que WordPress écrit.
 *
 * Précautions :
 * - seules les photos JPEG sont converties : un PNG (logo, capture d'écran,
 *   texte) perdrait en netteté avec une compression avec pertes ; le filtre
 *   celeris_image_format_sources permet d'ajouter d'autres types ;
 * - un format que le serveur ne sait pas produire n'est jamais demandé ;
 * - un choix déjà fait par une autre extension pour un type d'image est respecté ;
 * - les images déjà envoyées ne changent pas (régénération des miniatures
 *   nécessaire) ; revenir au format d'origine n'affecte pas les fichiers créés.
 */
final class ImageFormats
{
	/** Choix possibles du réglage « image_format ». */
	public const CHOICES = ['original', 'webp', 'avif'];

	public static function register(): void
	{
		add_filter('image_editor_output_format', [self::class, 'outputFormat'], 20);
	}

	/**
	 * Format de sortie demandé à WordPress pour chaque type d'image source.
	 *
	 * @param array<string, string> $formats Type d'origine => type produit.
	 * @return array<string, string>
	 */
	public static function outputFormat(mixed $formats): array
	{
		$formats = is_array($formats) ? $formats : [];
		$format  = (string) Settings::get()['image_format'];

		if ($format === 'original' || !in_array($format, self::CHOICES, true) || !self::isSupported($format)) {
			return $formats;
		}

		/**
		 * Types d'image convertis au format choisi.
		 *
		 * @param list<string> $sources Types MIME (image/jpeg par défaut).
		 */
		$sources = (array) apply_filters('celeris_image_format_sources', ['image/jpeg']);

		foreach ($sources as $source) {
			$source = (string) $source;
			// Choix déjà fait par une autre extension : respecté.
			if ($source !== '' && $source !== 'image/' . $format && !isset($formats[$source])) {
				$formats[$source] = 'image/' . $format;
			}
		}

		return $formats;
	}

	/**
	 * Le serveur sait produire ce format (Imagick ou GD).
	 */
	public static function isSupported(string $format): bool
	{
		static $memo = [];

		if ($format === 'original') {
			return true;
		}

		if (!isset($memo[$format])) {
			$memo[$format] = function_exists('wp_image_editor_supports')
				&& in_array($format, self::CHOICES, true)
				&& wp_image_editor_supports(['mime_type' => 'image/' . $format]);
		}

		return $memo[$format];
	}
}
