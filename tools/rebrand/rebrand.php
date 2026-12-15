<?php

/**
 * Moteur de rebranding reproductible.
 *
 * Usage : php tools/rebrand/rebrand.php <répertoire web d'un iTop d'origine>
 *
 * - À exécuter sur une arborescence iTop d'origine (le répertoire est modifié en place).
 * - Ne touche jamais aux commentaires, en-têtes de copyright ni licences tierces (AGPL-3.0, art. 4 et 5).
 * - Ne renomme pas les identifiants techniques (classes, modules, XML, config-itop.php) : les renommer
 *   casserait les extensions, l'API REST et la mise à niveau des bases existantes.
 * - Tout correctif ciblé introuvable arrête le traitement : une évolution amont ne passe pas inaperçue.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	exit(1);
}
$sApp = realpath($argv[1] ?? '') ?: '';
if ($sApp === '' || !is_file("$sApp/core/config.class.inc.php")) {
	fwrite(STDERR, "Usage : php rebrand.php <répertoire web iTop>\n");
	exit(2);
}

$sRoot = dirname(__DIR__, 2);
$aBrand = json_decode(file_get_contents("$sRoot/branding/brand.json"), true, 512, JSON_THROW_ON_ERROR);
$sName = $aBrand['name'];
$sRepo = $aBrand['repository'];

function Fail(string $sMessage): never
{
	fwrite(STDERR, "ERREUR : $sMessage\n");
	exit(1);
}

if (!str_contains(file_get_contents("$sApp/core/config.class.inc.php"), "define('ITOP_APPLICATION', 'iTop');")) {
	Fail('arborescence déjà rebrandée ou version amont non reconnue');
}

/** Remplace le mot « iTop » isolé ; ignore espaces de noms, chemins, clés « x:iTop » et noms des services Combodo. */
function ReplaceBrand(string $sText, string $sName): string
{
	return preg_replace('/(?<![\w\\\\\/.:-])iTop(?![\w\\\\\/]|::| (?:Hub|Designer)\b)/', $sName, $sText);
}

/** Réécrit les littéraux d'un fichier PHP, jamais ses commentaires ni ses clés de tableau. */
function RebrandPhp(string $sCode, string $sName): string
{
	$aTokens = token_get_all($sCode);
	$sOut = '';
	foreach ($aTokens as $i => $token) {
		if (!is_array($token)) {
			$sOut .= $token;
			continue;
		}
		[$iType, $sText] = $token;
		if (in_array($iType, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true) && str_contains($sText, 'iTop')) {
			$j = $i + 1;
			while (isset($aTokens[$j]) && is_array($aTokens[$j]) && $aTokens[$j][0] === T_WHITESPACE) {
				$j++;
			}
			$bIsKey = isset($aTokens[$j]) && is_array($aTokens[$j]) && $aTokens[$j][0] === T_DOUBLE_ARROW;
			$sOut .= $bIsKey ? $sText : ReplaceBrand($sText, $sName);
		} else {
			$sOut .= $sText;
		}
	}

	return $sOut;
}

/** Réécrit un XML en préservant ses commentaires. */
function RebrandXml(string $sXml, string $sName): string
{
	$aParts = preg_split('/(<!--.*?-->)/s', $sXml, -1, PREG_SPLIT_DELIM_CAPTURE);
	foreach ($aParts as $i => $sPart) {
		if (!str_starts_with($sPart, '<!--')) {
			$aParts[$i] = ReplaceBrand($sPart, $sName);
		}
	}

	return implode('', $aParts);
}

/** Applique un correctif ciblé : $sSearch doit être présent exactement $iCount fois. */
function Patch(string $sFile, string $sSearch, string $sReplace, int $iCount = 1): void
{
	global $sApp;
	$sContent = file_get_contents("$sApp/$sFile");
	$iFound = $sContent === false ? -1 : substr_count($sContent, $sSearch);
	if ($iFound !== $iCount) {
		Fail("$sFile : motif attendu $iCount fois, trouvé $iFound fois : ".substr($sSearch, 0, 90));
	}
	file_put_contents("$sApp/$sFile", str_replace($sSearch, $sReplace, $sContent));
}

function PatchRegex(string $sFile, string $sPattern, string $sReplace, int $iCount = 1): void
{
	global $sApp;
	$sContent = preg_replace($sPattern, $sReplace, file_get_contents("$sApp/$sFile"), -1, $iFound);
	if ($iFound !== $iCount) {
		Fail("$sFile : motif attendu $iCount fois, trouvé $iFound fois : $sPattern");
	}
	file_put_contents("$sApp/$sFile", $sContent);
}

function DeleteTree(string $sDir): void
{
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $oFile) {
		$oFile->isDir() ? rmdir($oFile->getPathname()) : unlink($oFile->getPathname());
	}
	rmdir($sDir);
}

// ---------------------------------------------------------------------------------------------
// 1. Retrait du connecteur iTop Hub : service Combodo, réservé au produit d'origine, qui transmet
//    des informations d'instance à un tiers.
// ---------------------------------------------------------------------------------------------
DeleteTree("$sApp/datamodels/2.x/itop-hub-connector");
PatchRegex('datamodels/2.x/installation.xml', '#\s*<module>itop-hub-connector</module>#', '');

// ---------------------------------------------------------------------------------------------
// 2. Correctifs ciblés (avant le remplacement général, sur le texte d'origine)
// ---------------------------------------------------------------------------------------------
$sCreditUrl = 'https://github.com/Combodo/iTop';

// Le nom du produit d'origine reste reconnu : une base iTop existante se met à niveau sans avertissement.
Patch(
	'setup/wizardsteps/WizStepDetectedInfo.php',
	"} elseif (strcasecmp(\$aInstalledInfo['product_name'], ITOP_APPLICATION) != 0) {",
	"} elseif (!in_array(strtolower(\$aInstalledInfo['product_name']), [strtolower(ITOP_APPLICATION), 'itop'], true)) {"
);
// Identifiants des e-mails (Message-ID, References) : format machine lu par les extensions de collecte.
Patch(
	'core/action.class.inc.php',
	'$sAppName = utils::Sanitize(ITOP_APPLICATION_SHORT, \'\', utils::ENUM_SANITIZATION_FILTER_VARIABLE_NAME);',
	'$sAppName = \'iTop\'.\'\'; // Identifiant technique volontairement conservé : fils de discussion et collecte d\'e-mails'
);
Patch('core/config.class.inc.php', "'default' => 'iTop',", "'default' => '{$aBrand['slug']}',");
Patch('core/config.class.inc.php', 'http://www.combodo.com/itop-help', $aBrand['documentation']);
Patch('core/config.class.inc.php', "'http://www.combodo.com/itop'", "'$sRepo'");
Patch('setup/itopextension.class.inc.php', "(ITOP_APPLICATION == 'iTop') ? 'iTop Hub' : 'iTop Designer'", "'Remote package'");

// Assistant d'installation
Patch('setup/setuputils.class.inc.php', 'is not yet validated by Combodo.', 'is not yet validated.');
Patch('setup/setuputils.class.inc.php', 'Combodo does not support this type of infrastructure.', 'This type of infrastructure is not supported.', 2);
Patch('setup/setuputils.class.inc.php', "on Combodo\\'s Wiki", 'on the upstream wiki');
Patch('setup/wizardsteps/WizStepModulesChoice.php', 'please contact Combodo support.', 'please contact your administrator.');
PatchRegex(
	'setup/wizardsteps/WizStepLicense.php',
	'#\'\.ITOP_APPLICATION\.\' software is compliant with.*?Data privacy section\.</a></p><br></div>#s',
	'Your organization is the controller of the personal data stored in this \'.ITOP_APPLICATION.\' instance. The iTop Hub connector, which transmits instance information to Combodo, is not part of this distribution.</div>'
);
PatchRegex('setup/wizardsteps/WizStepDone.php', '#\t\t\$oPage->add\("<div><a class=\\\\"ibo-svg-illustration--container\\\\" title=\\\\"Subscribe to Combodo Newsletter.*?\n#', '');
PatchRegex('setup/wizardsteps/WizStepDone.php', '#\t\t\$oPage->add\("<div><a class=\\\\"ibo-svg-illustration--container\\\\" title=\\\\"Get Professional Training from Combodo.*?\n#', '');
Patch('setup/wizardsteps/WizStepDone.php', 'title=\"Get Professional Support from Combodo\" href=\"https://support.combodo.com\"', 'title=\"Documentation\" href=\"'.$aBrand['documentation'].'\"');
Patch('setup/wizardsteps/WizStepDone.php', 'Get professional support</a>', 'Documentation</a>');
Patch('setup/setup.js', '</span> iTop is bundled', "</span> $sName is bundled");

Patch('datamodels/2.x/itop-backup/restore.php', 'iTop - iTop Restore', 'iTop - Database Restore');

// Boîte « À propos » : logo du produit, et mention de l'œuvre d'origine (AGPL-3.0, art. 5 d).
Patch(
	'sources/Controller/AjaxRenderController.php',
	'<div><a href="http://www.combodo.com" title="www.combodo.com" target="_blank"><img src="\'.utils::GetAbsoluteUrlAppRoot().\'images/logos/logo-combodo-dark.svg?t=\'.utils::GetCacheBusterTimestamp().\'"/></a></div>',
	'<div><a href="'.$sRepo.'" title="'.$sName.'" target="_blank"><img style="max-height: 90px" alt="'.$sName.'" src="\'.utils::GetAbsoluteUrlAppRoot().\'images/logos/logo-itop-simple-dark.svg?t=\'.utils::GetCacheBusterTimestamp().\'"/></a></div>',
	2
);
Patch(
	'sources/Controller/AjaxRenderController.php',
	'self::DisplayAboutLicenses($oPage);',
	'$oPage->add(\'<p>Modified version of <a href="'.$sCreditUrl.'" target="_blank">iTop</a>, copyright Combodo SAS. Free software under the GNU AGPL v3, without any warranty. <a href="'.$sRepo.'" target="_blank">Source code</a></p>\');'."\n\t\t".'self::DisplayAboutLicenses($oPage);',
	2
);
// Pied de page du portail
Patch(
	'datamodels/2.x/itop-portal-base/portal/templates/layout.html.twig',
	'<a href="http://www.combodo.com" class="ipb-copyright">iTop &copy; {{ "now"|date(\'Y\') }}</a>',
	'<a href="'.$sRepo.'" class="ipb-copyright">'.$sName.'</a>'
);
Patch('templates/pages/backoffice/webpage/layout.html.twig', 'title="iTop"', "title=\"$sName\"");
Patch('pages/opensearch.xml.php', "<Contact>webmaster@itop.com</Contact>\n", '');

// Pied de la page de connexion, toutes langues : offre de code source (AGPL-3.0, art. 13) et attribution.
$sFooter = "'<a href=\"$sRepo\" target=\"_blank\">'.ITOP_APPLICATION.'</a> &middot; AGPL-3.0 &middot; based on <a href=\"$sCreditUrl\" target=\"_blank\">iTop</a>'";
$aLoginDicts = glob("$sApp/dictionaries/ui/pages/login/*.dictionary.itop.login.php");
$aCreditDone = [];
foreach ($aLoginDicts as $sFile) {
	$sContent = preg_replace_callback("/^(\s*'UI:Login:About'\s*=>\s*)(.+?),\s*$/m", fn ($m) => $m[1].str_replace('>iTop<', '>@@UPSTREAM@@<', $sFooter).',', file_get_contents($sFile), -1, $iFound);
	if ($iFound > 1) {
		Fail("$sFile : UI:Login:About en double");
	}
	file_put_contents($sFile, $sContent);
	$iFound === 1 && $aCreditDone[] = $sFile;
}
if (count($aCreditDone) < 10) {
	Fail('pied de page de connexion introuvable dans les dictionnaires');
}

// ---------------------------------------------------------------------------------------------
// 3. Remplacement général de la marque dans les textes
// ---------------------------------------------------------------------------------------------
$aSkipDirs = ['lib', 'vendor', 'node_modules', 'licenses'];
$oFilter = new RecursiveCallbackFilterIterator(
	new RecursiveDirectoryIterator($sApp, FilesystemIterator::SKIP_DOTS),
	fn ($oFile) => !($oFile->isDir() && in_array($oFile->getFilename(), $aSkipDirs, true))
);
$iChanged = 0;
foreach (new RecursiveIteratorIterator($oFilter) as $oFile) {
	$sPath = $oFile->getPathname();
	$sExt = $oFile->getExtension();
	if (!in_array($sExt, ['php', 'xml'], true) || $oFile->getFilename() === 'manifest.xml') {
		continue;
	}
	$sOld = file_get_contents($sPath);
	// La mention d'origine dans « À propos » et l'avis sur iTop Hub sont conservés tels quels.
	$sNew = str_replace('>iTop</a>, copyright Combodo', '>@@UPSTREAM@@</a>, copyright Combodo', $sOld);
	$sNew = str_replace("'iTop'.''", "'@@UPSTREAM@@'", $sNew);
	$sNew = preg_replace('/(?<=[a-z])-iTop(?=[-)])/', "-$sName", $sNew); // composés allemands : « Remote-iTop-Verbindung »
	if (str_contains($sPath, 'dictionar')) {
		$sNew = preg_replace("/(\bat |\bche |l\\\\')itop(?= )/", '$1'.$sName, $sNew); // quelques libellés amont en minuscules
	}
	$sNew = $sExt === 'php' ? RebrandPhp($sNew, $sName) : RebrandXml($sNew, $sName);
	$sNew = str_replace('@@UPSTREAM@@', 'iTop', $sNew);
	if ($sNew !== $sOld) {
		file_put_contents($sPath, $sNew);
		$iChanged++;
	}
}
// Le type d'application distante « iTop » désigne le produit tiers appelé par webhook.
Patch('datamodels/2.x/combodo-webhook-integration/data.struct.remote_application_type.xml', "<name>$sName</name>", '<name>iTop</name>');

// Libellés des dictionnaires qui citent encore le Hub
foreach (glob("$sApp/dictionaries/*.php") as $sFile) {
	$sContent = str_replace('iTopon', $sName, file_get_contents($sFile)); // suffixe hongrois
	$sNew = preg_replace("/('UI:About:RemoteExtensionSource'\s*=>\s*)'[^']*'/", "$1'Remote package'", $sContent);
	file_put_contents($sFile, $sNew);
}

// ---------------------------------------------------------------------------------------------
// 4. Identité visuelle : logos (noms de fichiers conservés, référencés par les extensions) et palette
// ---------------------------------------------------------------------------------------------
$aAssets = [
	'images/itop-logo.png' => 'logo-on-dark.png',
	'images/itop-logo-external.png' => 'logo-on-light.png',
	'images/itop-logo-square.png' => 'logo-square.png',
	'images/itop-logo-square-64.png' => 'logo-square-64.png',
	'images/iTop-icon.png' => 'logo-square-64.png',
	'images/iTop-icon.ico' => 'favicon.ico',
	'images/favicon.ico' => 'favicon.ico',
	'setup/favicon.ico' => 'favicon.ico',
	'images/logo-itop-dark-bg.svg' => 'logo-on-dark.svg',
	'images/logos/logo-itop-simple-dark.svg' => 'logo-on-light.svg',
	'images/logos/logo-itop-simple-light.svg' => 'logo-on-dark.svg',
	'images/logos/logo-itop-baseline-dark.svg' => 'logo-inline-on-light.svg',
	'images/logos/logo-itop-baseline-light.svg' => 'logo-inline-on-dark.svg',
	'images/logos/logo-itop-compact-dark.svg' => 'logo-square.svg',
	'images/logos/logo-itop-compact-light.svg' => 'logo-square.svg',
	'images/logos/logo-itop-compact-orange.svg' => 'logo-square.svg',
];
foreach ($aAssets as $sTarget => $sSource) {
	if (!is_file("$sApp/$sTarget")) {
		Fail("image amont introuvable : $sTarget");
	}
	copy("$sRoot/branding/assets/$sSource", "$sApp/$sTarget");
}
foreach (['images/logo-combodo.png', 'images/logos/logo-combodo-dark.svg', 'images/logos/logo-combodo-light.svg'] as $sFile) {
	unlink("$sApp/$sFile");
}

$aPalette = $aBrand['palette'];
foreach ($aPalette as $iShade => $sHex) {
	Patch('css/common/utils/variables/colors/_semantic-palette.scss', "\$common-color-primary-$iShade: \$common-color-orange-$iShade !default;", "\$common-color-primary-$iShade: $sHex !default;");
}
// Page de connexion : titre aux couleurs de la marque, sur une largeur adaptée au nom du produit
Patch('css/login.css', "h1 {\n\tcolor: #1C94C4;\n\tfont-size: 1.83rem;", "h1 {\n\tcolor: {$aPalette['700']};\n\tfont-size: 1.35rem;");
Patch('css/login.css', "#login-title {\n\twidth: 70%;\n\tmargin-left: 15%;", "#login-title {\n\twidth: 96%;\n\tmargin-left: 2%;");
Patch('css/login.css', "color: #1c94c4;\n\tfont-family: Tahoma", "color: {$aPalette['600']};\n\tfont-family: Tahoma");
// Feuilles livrées avec des couleurs en dur (orange amont -> même rang de la palette)
$aHexMap = ['EA7D1E' => '500', 'DD6C20' => '600', 'C25F1C' => '700', 'C05621' => '700', '9C4221' => '800', '7B341E' => '900'];
[$r, $g, $b] = sscanf($aPalette['500'], '#%02x%02x%02x');
$sPortalCss = "$sApp/datamodels/2.x/itop-portal-base/portal/public/css";
$aSheets = ["$sApp/css/login.css", "$sApp/css/setup.css", "$sApp/css/setup.scss"];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sPortalCss, FilesystemIterator::SKIP_DOTS)) as $oFile) {
	in_array($oFile->getExtension(), ['css', 'scss'], true) && $aSheets[] = $oFile->getPathname();
}
foreach ($aSheets as $sFile) {
	$sOld = $sNew = file_get_contents($sFile);
	foreach ($aHexMap as $sFrom => $iShade) {
		if ($sFrom === 'C05621' && str_ends_with($sFile, 'setup.scss')) {
			continue; // couleur sémantique d'avertissement, pas de marque
		}
		$sNew = str_ireplace("#$sFrom", $aPalette[$iShade], $sNew);
	}
	$sNew = preg_replace('/234,\s*125,\s*30/', "$r, $g, $b", $sNew);
	$sNew !== $sOld && file_put_contents($sFile, $sNew);
}

// ---------------------------------------------------------------------------------------------
// 5. Manifeste d'intégrité (contrôlé par le module itop-files-information)
// ---------------------------------------------------------------------------------------------
$oManifest = new DOMDocument();
$oManifest->load("$sApp/manifest.xml", LIBXML_PARSEHUGE) || Fail('manifest.xml illisible');
foreach (iterator_to_array($oManifest->getElementsByTagName('file')) as $oNode) {
	$sPath = "$sApp/".$oNode->getElementsByTagName('path')->item(0)->textContent;
	if (!is_file($sPath)) {
		$oNode->parentNode->removeChild($oNode);
		continue;
	}
	$oNode->getElementsByTagName('md5')->item(0)->textContent = md5_file($sPath);
	$oNode->getElementsByTagName('size')->item(0)->textContent = (string) filesize($sPath);
}
$oManifest->save("$sApp/manifest.xml");

echo "$sName : $iChanged fichiers de texte réécrits, ".count($aAssets).' images remplacées, manifeste '.$oManifest->getElementsByTagName('file')->length." fichiers.\n";
