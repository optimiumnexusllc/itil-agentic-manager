<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-expiry/1.0.0',
	[
		'label' => 'Suite : échéances et rappels par e-mail',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itop-service-mgmt/3.3.0||itop-service-mgmt-provider/3.3.0'],
		'installer' => 'ItilExpiryInstaller',
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/ExpiryEngine.php', 'src/ExpiryProcess.php', 'src/CertificateProbe.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [
			'enabled' => true,
			'send_hour' => 7,
			'fallback_emails' => '',
		],
	]
);

/** Installe les règles d'échéance par défaut au premier déploiement */
class ItilExpiryInstaller extends ModuleInstallerAPI
{
	public static function AfterDataLoad(Config $oConfiguration, $sPreviousVersion, $sCurrentVersion)
	{
		if ((new DBObjectSet(new DBObjectSearch('ExpiryRule')))->Count() > 0) {
			return;
		}
		$aRules = [
			['Licences logicielles', "SELECT Licence WHERE perpetual = 'no'", 'Licence', 'end_date', '90,60,30,15,7,1,0'],
			['Contrats clients', 'SELECT CustomerContract', 'CustomerContract', 'end_date', '120,90,60,30,15,0'],
			['Contrats fournisseurs', 'SELECT ProviderContract', 'ProviderContract', 'end_date', '120,90,60,30,15,0'],
			['Garanties du matériel', 'SELECT PhysicalDevice', 'PhysicalDevice', 'end_of_warranty', '60,30,7,0'],
			['Certificats, domaines et abonnements', 'SELECT TrackedExpiry', 'TrackedExpiry', 'end_date', '60,30,15,7,3,1,0'],
			['Jetons d\'accès personnels', 'SELECT PersonalToken', 'PersonalToken', 'expiration_date', '15,7,1,0'],
			['Fin de support des systèmes', 'SELECT OSVersion', 'OSVersion', 'end_of_support', '180,90,30,0'],
			['Fin de support des logiciels', 'SELECT Software', 'Software', 'end_of_support', '180,90,30,0'],
			['Fin de support du matériel', 'SELECT Model', 'Model', 'end_of_support', '180,90,30,0'],
		];
		foreach ($aRules as [$sName, $sOql, $sClass, $sAtt, $sMilestones]) {
			if (!MetaModel::IsValidClass($sClass) || !MetaModel::IsValidAttCode($sClass, $sAtt)) {
				continue;
			}
			MetaModel::NewObject('ExpiryRule', [
				'name' => $sName, 'scope_oql' => $sOql, 'date_attcode' => $sAtt, 'milestones' => $sMilestones,
			])->DBInsert();
		}
	}
}
