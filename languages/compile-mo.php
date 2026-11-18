<?php
/**
 * Compile les fichiers .po du dossier en fichiers .mo.
 *
 * Implémentation autonome (msgfmt n'est pas disponible sous Windows).
 * Usage : php compile-mo.php
 *
 * @package Celeris
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	exit;
}

/**
 * Décode une chaîne entre guillemets d'un fichier .po.
 */
function celeris_po_unquote(string $value): string
{
	// Toutes les séquences d'échappement C (\n, \t, \r, \", \\, octal, \x…), comme msgfmt.
	return stripcslashes(substr(trim($value), 1, -1));
}

/**
 * Lit un fichier .po et renvoie les traductions non vides (msgid => msgstr).
 *
 * @return array<string, string>
 */
function celeris_po_parse(string $path): array
{
	$entries = [];
	$current = [];
	$key     = null;

	$fuzzy = false;

	$flush = static function () use (&$current, &$entries, &$fuzzy): void {
		$context = isset($current['msgctxt']) ? $current['msgctxt'] . "\x04" : '';

		// Traduction marquée « fuzzy » (à revoir) : ignorée, comme le fait msgfmt. L'en-tête est gardé.
		if ($fuzzy && ($current['msgid'] ?? '') !== '') {
			$current = [];
			$fuzzy   = false;
			return;
		}
		$fuzzy = false;

		if (isset($current['msgid'], $current['msgid_plural'])) {
			// Pluriel : msgid\0msgid_plural => msgstr[0]\0msgstr[1]…
			$forms = [];
			for ($i = 0; isset($current['msgstr[' . $i . ']']); ++$i) {
				$forms[] = $current['msgstr[' . $i . ']'];
			}
			if ($forms !== [] && implode('', $forms) !== '') {
				$entries[$context . $current['msgid'] . "\0" . $current['msgid_plural']] = implode("\0", $forms);
			}
		} elseif (isset($current['msgid'], $current['msgstr']) && $current['msgstr'] !== '') {
			$entries[$context . $current['msgid']] = $current['msgstr'];
		}
		$current = [];
	};

	foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
		$line = trim($line);

		if ($line === '' || str_starts_with($line, '#')) {
			// Les drapeaux (#, fuzzy) précèdent l'entrée suivante : on termine d'abord la précédente.
			if (str_starts_with($line, '#,') && str_contains($line, 'fuzzy')) {
				if (isset($current['msgstr']) || isset($current['msgstr[0]'])) {
					$flush();
				}
				$fuzzy = true;
			}
			continue;
		}

		if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr\[\d+\]|msgstr)\s+(".*")$/', $line, $m) === 1) {
			$started = isset($current['msgstr']) || isset($current['msgstr[0]']);
			if ($m[1] === 'msgctxt' || ($m[1] === 'msgid' && $started)) {
				$flush();
			}
			$key           = $m[1];
			$current[$key] = celeris_po_unquote($m[2]);
		} elseif ($key !== null && str_starts_with($line, '"')) {
			$current[$key] .= celeris_po_unquote($line);
		}
	}
	$flush();

	return $entries;
}

/**
 * Écrit un fichier .mo (format GNU gettext, little-endian).
 *
 * @param array<string, string> $entries
 */
function celeris_mo_write(string $path, array $entries): void
{
	ksort($entries, SORT_STRING);

	$count     = count($entries);
	$idsOffset = 28;
	$strOffset = $idsOffset + $count * 8;
	$dataStart = $strOffset + $count * 8;

	$ids   = '';
	$strs  = '';
	$table = ['ids' => [], 'strs' => []];

	foreach ($entries as $id => $str) {
		$table['ids'][] = [strlen((string) $id), strlen($ids)];
		$ids           .= $id . "\0";
	}
	foreach ($entries as $str) {
		$table['strs'][] = [strlen($str), strlen($strs)];
		$strs           .= $str . "\0";
	}

	$out = pack('V7', 0x950412de, 0, $count, $idsOffset, $strOffset, 0, $dataStart);
	foreach ($table['ids'] as [$len, $off]) {
		$out .= pack('V2', $len, $dataStart + $off);
	}
	foreach ($table['strs'] as [$len, $off]) {
		$out .= pack('V2', $len, $dataStart + strlen($ids) + $off);
	}

	if (file_put_contents($path, $out . $ids . $strs) === false) {
		fwrite(STDERR, basename($path) . " : écriture impossible\n");
		exit(1);
	}
}

foreach (glob(__DIR__ . '/*.po') ?: [] as $po) {
	$entries = celeris_po_parse($po);
	$mo      = substr($po, 0, -3) . '.mo';

	// Fichier illisible ou vide : on ne remplace pas un .mo existant par un .mo vide.
	if (count($entries) < 2) {
		fwrite(STDERR, basename($po) . " : aucune traduction lue, .mo non modifié\n");
		continue;
	}

	celeris_mo_write($mo, $entries);
	echo basename($mo) . ' : ' . count($entries) . " traductions\n";
}
