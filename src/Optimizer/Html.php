<?php
/**
 * Repères du document HTML pour les insertions des optimisations.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

defined('ABSPATH') || exit;

final class Html
{
	/**
	 * Position de la vraie balise </head> : la première hors d'un commentaire, d'un script, d'un
	 * style, d'un titre, d'une zone de texte ou d'un modèle. Un texte « </head> » écrit dans un
	 * script (données JSON, chaîne) n'est pas la fin de l'en-tête : y insérer une balise couperait
	 * le script et rendrait actives les données qui le suivent.
	 */
	public static function headEnd(string $html): int|false
	{
		$offset = 0;
		while (preg_match('#<!--.*?(?:-->|\z)|<(script|style|title|textarea|template)\b.*?(?:</\1\s*>|\z)|</head\s*>#is', $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
			$start = (int) $match[0][1];
			if (strncasecmp($match[0][0], '</head', 6) === 0) {
				return $start;
			}
			$offset = $start + max(1, strlen($match[0][0]));
			if ($offset >= strlen($html)) {
				break;
			}
		}

		return false;
	}

	/**
	 * Insère du code juste avant la vraie balise </head> ; null si elle est introuvable.
	 */
	public static function beforeHeadEnd(string $html, string $code): ?string
	{
		$position = self::headEnd($html);

		return $position === false ? null : substr_replace($html, $code, $position, 0);
	}
}
