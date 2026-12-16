<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-inventory/1.0.0',
	[
		'label' => 'Suite : parc logiciel, failles et licences',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itil-discovery/1.0.0', 'itop-request-mgmt-itil/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Inventory.php', 'src/Vulnerabilities.php', 'src/Licences.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => ['report.php', 'agent.php'], // jeton de l'agent ; scripts sans secret
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
