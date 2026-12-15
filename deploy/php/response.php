<?php

/** Produit le fichier de réponses de l'installation automatisée à partir de l'environnement. */

declare(strict_types=1);

$sMode = getenv('SETUP_MODE') === 'upgrade' ? 'upgrade' : 'install';

// Périmètre ITIL complet à l'installation ; codes définis dans datamodels/2.x/installation.xml
$sChoices = getenv('ITIL_MODULES') ?: 'itop-config-mgmt-core,itop-config-mgmt-datacenter,itop-config-mgmt-end-user,itop-flow-map,'
	.'itop-config-mgmt-storage,itop-config-mgmt-virtualization,itop-container-mgmt,itop-service-mgmt-enterprise,'
	.'itop-ticket-mgmt-itil,itop-ticket-mgmt-itil-user-request,itop-ticket-mgmt-itil-incident,itop-ticket-mgmt-itil-enhanced-portal,'
	.'itop-change-mgmt-itil,itop-kown-error-mgmt,itop-problem-mgmt';
$aChoices = array_filter(array_map('trim', explode(',', $sChoices)));

[$sHost, $sPort] = array_pad(explode(':', getenv('DB_HOST'), 2), 2, null);
$sPrefix = getenv('DB_PREFIX') ?: '';

if ($sMode === 'upgrade') {
	// Une mise à niveau reprend les choix enregistrés en base : changer de périmètre supprimerait des données.
	define('SETUP_CONFIG', '/var/www/itil/conf/production/config-itop.php');
	$sPrefix = (static function (): string {
		$MySettings = [];
		include SETUP_CONFIG;

		return $MySettings['db_subname'] ?? '';
	})();
	mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
	$oDb = mysqli_init();
	if (getenv('DB_TLS') === '1') {
		$oDb->ssl_set(null, null, getenv('DB_TLS_CA') ?: null, null, null);
	}
	$oDb->real_connect($sHost, getenv('DB_USER'), getenv('DB_PASSWORD'), getenv('DB_NAME'), $sPort === null ? null : (int) $sPort, null, getenv('DB_TLS') === '1' ? MYSQLI_CLIENT_SSL : 0);
	$sTable = '`'.str_replace('`', '', $sPrefix).'priv_extension_install`';
	$aInstalled = array_column($oDb->query("SELECT DISTINCT code FROM $sTable WHERE installed = (SELECT MAX(installed) FROM $sTable)")->fetch_all(MYSQLI_ASSOC), 'code');
	if ($aInstalled === []) {
		fwrite(STDERR, "Aucun choix d'installation enregistré en base : mise à niveau automatique impossible.\n");
		exit(1);
	}
	$aChoices = $aInstalled;
}

$sLanguage = getenv('APP_LANGUAGE') ?: 'FR FR';
$oDoc = new DOMDocument('1.0', 'UTF-8');
$oDoc->formatOutput = true;
$oRoot = $oDoc->appendChild($oDoc->createElement('installation'));

$fnAdd = static function (DOMElement $oParent, string $sTag, array|string $value) use (&$fnAdd, $oDoc): void {
	$oNode = $oParent->appendChild($oDoc->createElement($sTag));
	if (!is_array($value)) {
		$oNode->appendChild($oDoc->createTextNode($value));
	} elseif (array_is_list($value)) {
		$oNode->setAttribute('type', 'array');
		foreach ($value as $sItem) {
			$fnAdd($oNode, 'item', $sItem);
		}
	} else {
		foreach ($value as $sKey => $child) {
			$fnAdd($oNode, $sKey, $child);
		}
	}
};

foreach ([
	'mode' => $sMode,
	'optional_steps' => ['log-parameters' => '0', 'migrate-before' => '1', 'migrate-after' => '1', 'copy' => '1'],
	'source_dir' => 'datamodels/2.x/',
	'datamodel_version' => (string) simplexml_load_file('/var/www/itil/datamodels/2.x/version.xml')->version,
	'extensions_dir' => 'extensions',
	'target_env' => 'production',
	'workspace_dir' => '',
	'database' => [
		'server' => getenv('DB_HOST'), 'user' => getenv('DB_USER'), 'pwd' => getenv('DB_PASSWORD'),
		'name' => getenv('DB_NAME'), 'prefix' => $sPrefix,
		'db_tls_enabled' => getenv('DB_TLS') === '1' ? '1' : '', 'db_tls_ca' => getenv('DB_TLS_CA') ?: '',
	],
	'url' => getenv('PUBLIC_URL').'/',
	'graphviz_path' => '/usr/bin/dot',
	'admin_account' => ['user' => getenv('ADMIN_USER') ?: 'admin', 'pwd' => getenv('ADMIN_PASSWORD') ?: '', 'language' => $sLanguage],
	'language' => $sLanguage,
	'selected_modules' => [],
	'selected_extensions' => array_values($aChoices),
	'sample_data' => getenv('SAMPLE_DATA') === '1' ? '1' : '0',
	'old_addon' => '',
	'options' => [],
	'mysql_bindir' => '',
	'use_symbolic_links' => 'off',
] as $sTag => $value) {
	$fnAdd($oRoot, $sTag, $value);
}
echo $oDoc->saveXML();
