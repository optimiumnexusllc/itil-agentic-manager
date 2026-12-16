<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-journeys/1.0.0',
	[
		'label' => 'Suite : arrivées et départs',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itil-automation/1.0.0', 'itop-request-mgmt-itil/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Journeys.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
