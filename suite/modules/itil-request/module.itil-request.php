<?php

SetupWebPage::AddModule(
	__FILE__,
	'itil-request/1.0.0',
	[
		'label' => 'Suite : page de demande des utilisateurs',
		'category' => 'business',
		'dependencies' => ['itil-suite-base/1.0.0', 'itop-tickets/3.3.0', 'itop-service-mgmt/3.3.0||itop-service-mgmt-provider/3.3.0'],
		'mandatory' => false,
		'visible' => true,
		'datamodel' => ['src/Catalog.php', 'src/Submission.php', 'src/PortalLink.php'],
		'webservice' => [],
		'data.struct' => [],
		'data.sample' => [],
		'delegated_authentication_endpoints' => [],
		'doc.manual_setup' => '',
		'doc.more_information' => '',
		'settings' => [],
	]
);
