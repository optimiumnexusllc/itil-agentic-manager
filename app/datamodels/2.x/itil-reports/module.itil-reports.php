<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-reports/1.0.0',
	[
		'label' => 'Suite : rapports, coûts, prévisions',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itil-services/1.0.0', 'itil-inventory/1.0.0', 'itop-request-mgmt-itil/3.3.0', 'itop-incident-mgmt-itil/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Report.php', 'src/Forecast.php', 'src/ReportProcess.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
