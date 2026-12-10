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
		// Parcours sans expression sur tout le document : un très gros élément ou une balise mal
		// fermée ne fait pas échouer PCRE (limites de retour arrière).
		$length = strlen($html);
		$offset = 0;
		while (($offset = strpos($html, '<', $offset)) !== false) {
			if (substr_compare($html, '<!--', $offset, 4) === 0) {
				// « <!--> » et « <!---> » : commentaires vides.
				if (substr_compare($html, '<!-->', $offset, 5) === 0 || substr_compare($html, '<!--->', $offset, 6) === 0) {
					$offset += 5;
					continue;
				}
				$end = strpos($html, '-->', $offset + 4);
				if ($end === false) {
					break;
				}
				$offset = $end + 3;
				continue;
			}
			if (preg_match('#\G</head\s*>#i', $html, $match, 0, $offset) === 1) {
				return $offset;
			}
			if (preg_match('#\G<(script|style|title|textarea|template)(?=[\s/>])#i', $html, $match, 0, $offset) === 1) {
				$close = stripos($html, '</' . $match[1], $offset + 1);
				if ($close === false) {
					break;
				}
				$offset = $close + 2;
				continue;
			}
			if (++$offset >= $length) {
				break;
			}
		}

		// Document mal formé (script ou commentaire jamais fermé) : première balise </head> écrite,
		// comme avant la 1.69.0, plutôt qu'aucune (le code serait sinon placé avant le doctype).
		return stripos($html, '</head>');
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
