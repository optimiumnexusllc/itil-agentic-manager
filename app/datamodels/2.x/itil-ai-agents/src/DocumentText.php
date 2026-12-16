<?php

namespace ItilSuite\AI;

/** Texte d'un fichier joint à un document : PDF, Word, Excel, PowerPoint, OpenDocument, texte. Les images ne sont pas lues */
class DocumentText
{
	private const MAX_FILE = 30000000;
	private const MAX_TEXT = 2000000;

	public static function Extract(string $sData, string $sName): string
	{
		if ($sData === '' || strlen($sData) > self::MAX_FILE) {
			return '';
		}
		$sExtension = strtolower(pathinfo($sName, PATHINFO_EXTENSION));
		$s = match (true) {
			str_starts_with($sData, '%PDF') => self::Pdf($sData),
			str_starts_with($sData, "PK\x03\x04") => self::Office($sData),
			in_array($sExtension, ['html', 'htm'], true) => Knowledge::PlainText($sData),
			in_array($sExtension, ['txt', 'md', 'csv', 'log', 'rst', 'adoc'], true) => $sData,
			default => '',
		};
		$s = mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');

		return trim(mb_substr(preg_replace('/[^\P{C}\n\t]+/u', ' ', $s) ?? '', 0, self::MAX_TEXT));
	}

	/** Convertisseur borné en temps et en mémoire : le fichier vient d'un utilisateur */
	private static function Pdf(string $sData): string
	{
		$sIn = tempnam(sys_get_temp_dir(), 'pdf');
		$sOut = $sIn.'.txt';
		try {
			file_put_contents($sIn, $sData);
			$r = proc_open(['sh', '-c', 'ulimit -v 1500000 -f 20000; exec timeout 60 pdftotext -q -enc UTF-8 "$1" "$2"', 'sh', $sIn, $sOut], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $aPipes);
			is_resource($r) && proc_close($r);

			return (string) @file_get_contents($sOut, false, null, 0, 4 * self::MAX_TEXT);
		} finally {
			@unlink($sIn);
			@unlink($sOut);
		}
	}

	private static function Office(string $sData): string
	{
		$sIn = tempnam(sys_get_temp_dir(), 'doc');
		$oZip = new \ZipArchive();
		try {
			file_put_contents($sIn, $sData);
			if ($oZip->open($sIn, \ZipArchive::RDONLY) !== true) {
				return '';
			}
			$sText = '';
			for ($i = 0; $i < min($oZip->numFiles, 5000) && strlen($sText) < 4 * self::MAX_TEXT; $i++) {
				$a = $oZip->statIndex($i);
				if ($a === false || $a['size'] > self::MAX_FILE || !preg_match('#^(word/(document|footnotes)\.xml|xl/sharedStrings\.xml|ppt/slides/slide\d+\.xml|content\.xml)$#', $a['name'])) {
					continue; // la taille annoncée écarte les archives piégées
				}
				// Simple retrait de balises : aucun analyseur XML, donc aucune entité externe
				$sXml = (string) $oZip->getFromIndex($i, self::MAX_FILE);
				$sText .= html_entity_decode(strip_tags(preg_replace(['#</(w:p|a:p|text:p|text:h|si|w:tr|table:table-row)>#', '#<(w:tab|w:br|text:tab|text:line-break)[^>]*/>#'], ["\n", ' '], $sXml) ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8')."\n";
			}
			$oZip->close();

			return $sText;
		} finally {
			@unlink($sIn);
		}
	}
}
