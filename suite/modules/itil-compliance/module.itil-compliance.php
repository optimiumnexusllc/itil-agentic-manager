<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-compliance/1.0.0',
	[
		'label' => 'Suite : risques, ISO 27001, NIS2',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itil-reports/1.0.0', 'itil-inventory/1.0.0', 'itop-change-mgmt-itil/3.3.0', 'itop-incident-mgmt-itil/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Controls.php', 'src/Compliance.php', 'src/ComplianceProcess.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
