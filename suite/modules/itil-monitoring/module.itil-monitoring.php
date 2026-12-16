<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-monitoring/1.0.0',
	[
		'label' => 'Suite : supervision vers incidents',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itop-incident-mgmt-itil/3.3.0', 'itop-config-mgmt/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Monitoring.php', 'src/Payload.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => ['receive.php'], // protégé par le jeton de la source
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
