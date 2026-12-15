<?php

/**
 * Contrôle de marque : échoue si une chaîne visible cite encore la marque d'origine hors des cas prévus.
 * Usage : php tools/rebrand/verify.php app
 */

declare(strict_types=1);

$sApp = realpath($argv[1] ?? 'app');
if ($sApp === false) {
	fwrite(STDERR, "Répertoire introuvable\n");
	exit(2);
}
// Mentions volontaires : attribution AGPL, identifiants machine, type d'application distante.
$aAllowed = [
	'sources/Controller/AjaxRenderController.php' => '/Modified version of|GetAbsoluteUrlAppRoot|iTopVersion/',
	'core/action.class.inc.php' => "/^'iTop'$/",
	'setup/wizardsteps/WizStepLicense.php' => '/iTop Hub connector, which transmits/',
	'core/expressioncache.class.inc.php' => '/Copyright/',
	'setup/compiler.class.inc.php' => '/Copyright/',
];
$sBrandRegex = '/(?<![\w\\\\\/.:])iTop(?![\w\\\\\/]|::)|Combodo(?![\w\\\\-])|combodo\.com(?!\/itop-schema)/';
$aErrors = [];
$oFilter = new RecursiveCallbackFilterIterator(
	new RecursiveDirectoryIterator($sApp, FilesystemIterator::SKIP_DOTS),
	fn ($oFile) => !($oFile->isDir() && in_array($oFile->getFilename(), ['lib', 'vendor', 'node_modules', 'licenses'], true))
		&& !preg_match('#^(env-|data/|log/|conf/)#', substr($oFile->getPathname(), strlen($sApp) + 1).'/')
);
$iScanned = 0;
foreach (new RecursiveIteratorIterator($oFilter) as $oFile) {
	$iScanned++;
	$sPath = $oFile->getPathname();
	$sRel = substr($sPath, strlen($sApp) + 1);
	$aTexts = [];
	switch ($oFile->getExtension()) {
		case 'php':
			foreach (token_get_all(file_get_contents($sPath)) as $token) {
				if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
					$aTexts[] = [$token[2], $token[1]];
				}
			}
			break;
		case 'xml':
			if ($sRel !== 'manifest.xml' && !str_ends_with($sRel, 'data.struct.remote_application_type.xml')) {
				$aTexts[] = [0, preg_replace(['/<!--.*?-->/s', '#/\*.*?\*/#s', '#^\s*//.*$#m'], '', file_get_contents($sPath))];
			}
			break;
		case 'twig':
			$aTexts[] = [0, preg_replace(['/\{#.*?#\}/s', '/<!--.*?-->/s', '#/\*.*?\*/#s', '#//.*$#m'], '', file_get_contents($sPath))];
			break;
	}
	foreach ($aTexts as [$iLine, $sText]) {
		// Attribution du pied de page de connexion
		$sText = str_replace('href="https://github.com/Combodo/iTop" target="_blank">iTop</a>', '', $sText);
		if (preg_match($sBrandRegex, $sText, $aMatch, PREG_OFFSET_CAPTURE) && !(isset($aAllowed[$sRel]) && preg_match($aAllowed[$sRel], $sText))) {
			$aErrors[] = "$sRel:$iLine: …".trim(preg_replace('/\s+/', ' ', substr($sText, max(0, $aMatch[0][1] - 50), 130))).'…';
		}
	}
}

// Le manifeste doit correspondre aux fichiers livrés
$oManifest = new DOMDocument();
if (!is_file("$sApp/manifest.xml") || !$oManifest->load("$sApp/manifest.xml", LIBXML_PARSEHUGE) || $iScanned < 1000 || $oManifest->getElementsByTagName('file')->length < 1000) {
	fwrite(STDERR, "Contrôle impossible : application ou manifeste incomplet\n");
	exit(1);
}
foreach ($oManifest->getElementsByTagName('file') as $oNode) {
	$sRel = $oNode->getElementsByTagName('path')->item(0)->textContent;
	if (!is_file("$sApp/$sRel") || md5_file("$sApp/$sRel") !== $oNode->getElementsByTagName('md5')->item(0)->textContent) {
		$aErrors[] = "manifest.xml : empreinte incorrecte pour $sRel";
	}
}

if ($aErrors !== []) {
	echo implode("\n", $aErrors), "\n", count($aErrors), " anomalie(s)\n";
	exit(1);
}
echo "Marque et manifeste conformes.\n";
